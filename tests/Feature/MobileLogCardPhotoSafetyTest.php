<?php

namespace Tests\Feature;

use App\Models\GeneralTask;
use App\Models\Main;
use App\Models\Task;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\BuildsDomainData;
use Tests\TestCase;

class MobileLogCardPhotoSafetyTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public static function restrictedRoles(): array
    {
        return [['Technician'], ['Manager']];
    }

    /** @dataProvider restrictedRoles */
    public function test_web_read_and_confirm_obey_the_inspection_lock(string $role): void
    {
        Bus::fake();
        Http::fake();
        $user = $this->createUserWithRole($role);
        $wo = $this->createWorkorder(['user_id' => $user->id]);
        $this->lockWorkorder($wo);
        foreach ([1, 0] as $recognize) {
            $this->actingAs($user)->post(route('mobile.log-card.photo.store', $wo), [
                'photo' => UploadedFile::fake()->image('locked.jpg', 120, 80),
                'recognize' => $recognize,
            ], ['Accept' => 'application/json'])->assertStatus(423);
        }
        $this->assertCount(0, $wo->fresh()->getMedia('logs'));
        Http::assertNothingSent();
    }

    public function test_qa_retains_authorized_photo_confirmation_after_inspection(): void
    {
        Bus::fake();
        Http::fake();
        $qa = $this->createUserWithRole('Manager', ['qa_access' => true]);
        $wo = $this->createWorkorder(['user_id' => $qa->id]);
        $this->lockWorkorder($wo);
        try {
            $this->actingAs($qa)->post(route('mobile.log-card.photo.store', $wo), [
                'photo' => UploadedFile::fake()->image('qa-confirm.jpg', 120, 80), 'recognize' => 0,
            ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('photo_count', 1);
            Http::assertNothingSent();
        } finally {
            $wo->fresh()->getMedia('logs')->each->delete();
        }
    }

    public function test_web_confirmation_retry_keeps_one_photo_and_rejects_changed_content(): void
    {
        Bus::fake();
        Http::fake();
        $user = $this->createUserWithRole('Technician');
        $wo = $this->createWorkorder(['user_id' => $user->id]);
        $source = UploadedFile::fake()->image('frame.jpg', 120, 80);
        $bytes = file_get_contents($source->getPathname());
        $body = ['recognize' => 0, 'row_index' => 3, 'upload_id' => str_repeat('c', 64)];
        $url = route('mobile.log-card.photo.store', $wo);
        $upload = fn () => UploadedFile::fake()->createWithContent('frame.jpg', $bytes);
        try {
            $first = $this->actingAs($user)->post($url, $body + ['photo' => $upload()], ['Accept' => 'application/json'])
                ->assertOk()->assertJsonPath('photo_count', 1)->json('photo.id');
            $this->post($url, $body + ['photo' => $upload()], ['Accept' => 'application/json'])
                ->assertOk()->assertJsonPath('photo_count', 1)->assertJsonPath('photo.id', $first);
            $this->assertDatabaseHas('workorder_media_sequences', [
                'workorder_id' => $wo->id, 'collection_name' => 'logs', 'last_sequence' => 1,
            ]);
            $this->post($url, $body + ['photo' => UploadedFile::fake()->image('changed.jpg', 121, 80)], ['Accept' => 'application/json'])
                ->assertStatus(409);
            $this->post($url, array_merge($body, ['row_index' => 4, 'photo' => $upload()]), ['Accept' => 'application/json'])
                ->assertOk()->assertJsonPath('photo_count', 2);
            $this->post($url, array_merge($body, ['upload_id' => 'bad', 'photo' => $upload()]), ['Accept' => 'application/json'])
                ->assertUnprocessable()->assertJsonValidationErrors('upload_id');
            // Legacy clients keep explicit uploads; only clients with a stable key get retries deduplicated.
            $this->post($url, ['recognize' => 0, 'photo' => $upload()], ['Accept' => 'application/json'])
                ->assertOk()->assertJsonPath('photo_count', 3);
            Http::assertNothingSent();
        } finally {
            $wo->fresh()->getMedia('logs')->each->delete();
        }
    }

    public function test_workorder_images_are_not_cacheable_in_web_or_android(): void
    {
        Bus::fake();
        Http::fake();
        $user = $this->createUserWithRole('Technician');
        $wo = $this->createWorkorder(['user_id' => $user->id]);
        $media = $wo->addMedia(UploadedFile::fake()->image('private.jpg', 240, 160))->toMediaCollection('logs');
        $generated = [];
        try {
            foreach (['image.show.big', 'image.show.thumb'] as $route) {
                $url = route($route, ['mediaId' => $media->id, 'modelId' => $wo->id, 'mediaName' => 'logs']);
                foreach (['', '?size=192'] as $query) {
                    $response = $this->actingAs($user)->get($url.$query, ['If-None-Match' => 'previous-cache-tag'])->assertOk();
                    $this->assertNoStore($response);
                    $file = $response->baseResponse->getFile()->getPathname();
                    if ($file !== $media->getPath()) $generated[] = $file;
                }
            }
            $token = $this->postJson(route('api.android.auth.login'), ['email' => $user->email, 'password' => 'password'])
                ->assertOk()->json('data.token');
            foreach (['api.android.media.file', 'api.android.media.thumb'] as $route) {
                $this->assertNoStore($this->get(route($route, $media), ['Authorization' => 'Bearer '.$token])->assertOk());
            }
            Http::assertNothingSent();
        } finally {
            $root = realpath(storage_path('app/generated-thumbnails')).DIRECTORY_SEPARATOR;
            foreach (array_unique($generated) as $file) {
                if (str_starts_with((string) realpath($file), $root)) @unlink($file);
            }
            $media->delete();
        }
    }

    private function assertNoStore($response): void
    {
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertFalse($response->headers->has('ETag'));
        $this->assertFalse($response->headers->has('Last-Modified'));
    }

    private function lockWorkorder($wo): void
    {
        $general = GeneralTask::query()->create(['name' => 'Photo safety lock', 'sort_order' => 1]);
        $task = Task::query()->create(['name' => 'Post Disassembly inspection', 'general_task_id' => $general->id, 'task_has_start_date' => 0]);
        Main::query()->create(['workorder_id' => $wo->id, 'general_task_id' => $general->id, 'task_id' => $task->id, 'date_finish' => '2026-11-10']);
    }
}
