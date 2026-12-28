<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\GeneralTask;
use App\Models\LogCard;
use App\Models\Main;
use App\Models\Task;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\BuildsDomainData;
use Tests\TestCase;

class AndroidLogCardWorkflowTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_android_can_restore_web_draft_read_confirm_and_create_a_card(): void
    {
        Bus::fake();
        config(['services.openai.api_key' => 'test-key', 'services.openai.retry_attempts' => 1]);
        Http::fake(['https://api.openai.com/v1/responses' => Http::response(['output' => [[
            'type' => 'function_call', 'name' => 'extract_nameplate_identifiers',
            'arguments' => json_encode(['part_numbers' => ['ANDROID-QA-PART'], 'serial_numbers' => ['ANDROID-QA-SN'],
                'other_identifiers' => [], 'confidence' => 'high', 'notes' => 'Synthetic test response']),
        ]]])]);
        $user = $this->createUserWithRole('Technician');
        $wo = $this->createWorkorder(['user_id' => $user->id]);
        $part = Component::query()->create(['manual_id' => $wo->unit->manual_id, 'name' => 'QA part',
            'part_number' => 'ANDROID-QA-PART', 'ipl_num' => '3-100', 'log_card' => true]);
        $headers = $this->androidLogin($user);
        $this->getJson(route('api.android.workorders.log-card.show', $wo->id), $headers)
            ->assertOk()->assertJsonPath('data.exists', false);
        $template = $this->getJson(route('api.android.workorders.log-card.template', $wo->id), $headers)
            ->assertOk()->assertJsonPath('data.read_only', false)->json('data');
        $this->assertSame($part->id, $template['groups'][0]['variants'][0]['component_id']);
        $key = 'manual-'.$part->manual_id.'-'.$template['groups'][0]['ipl_group'];
        $draft = ['version' => 1, 'rows' => [['key' => $key, 'included' => true,
            'componentId' => $part->id, 'serial' => 'WEB-DRAFT-SN', 'assemblies' => []]]];
        // Same web storage request used by PWA, followed by the Android draft endpoint.
        $this->actingAs($user)->postJson(route('user-ui-settings.store'), [
            'scope' => 'mobile.log-card.draft', 'key' => 'wo:'.$wo->id, 'value' => $draft,
        ])->assertOk();
        $draftUrl = route('api.android.workorders.log-card.draft.store', $wo->id);
        $this->getJson(route('api.android.workorders.log-card.draft.show', $wo->id), $headers)
            ->assertOk()->assertJsonPath('data.draft.rows.0.serial', 'WEB-DRAFT-SN');
        $source = UploadedFile::fake()->image('neutral.jpg', 160, 100);
        $bytes = file_get_contents($source->getPathname());
        $photo = fn () => UploadedFile::fake()->createWithContent('neutral.jpg', $bytes);
        $photoUrl = route('api.android.workorders.log-card.photo.store', $wo->id);
        try {
            $this->post($photoUrl, ['photo' => $photo(), 'recognize' => 1, 'expected_part_number' => $part->part_number], $headers)
                ->assertOk()->assertJsonPath('data.recognition.serial_numbers.0', 'ANDROID-QA-SN')
                ->assertJsonPath('data.pending_confirmation', true)->assertJsonPath('data.photo_count', 0);
            $this->assertCount(0, $wo->fresh()->getMedia('logs'));
            $confirmation = ['recognize' => 0, 'upload_id' => str_repeat('d', 64)];
            foreach ([1, 2] as $attempt) {
                $this->post($photoUrl, $confirmation + ['photo' => $photo()], $headers)
                    ->assertOk()->assertJsonPath('data.photo_count', 1)->assertJsonPath('data.pending_confirmation', false);
            }
            $draft['rows'][0]['serial'] = 'ANDROID-QA-SN';
            $this->putJson($draftUrl, ['value' => $draft], $headers)->assertOk();
            $rows = [['component_id' => $part->id, 'manual_id' => $part->manual_id, 'ipl_group' => $key,
                'included' => true, 'serial_number' => 'ANDROID-QA-SN']];
            $this->postJson(route('api.android.workorders.log-card.store', $wo->id), ['rows' => $rows], $headers)
                ->assertOk()->assertJsonPath('data.rows_count', 1);
            $this->putJson($draftUrl, ['value' => null], $headers)->assertOk();
            $this->getJson(route('api.android.workorders.log-card.draft.show', $wo->id), $headers)
                ->assertOk()->assertJsonPath('data.draft', null);
            $fresh = $this->getJson(route('api.android.workorders.log-card.show', $wo->id), $headers)
                ->assertOk()->assertJsonPath('data.exists', true)->json('data');
            $row = collect($fresh['rows'])->firstWhere('kind', 'component');
            $this->assertSame('ANDROID-QA-SN', $row['serial_number']);
            $this->assertSame('ANDROID-QA-PART', $row['component']['part_number']);
            $this->assertCount(1, $wo->fresh()->getMedia('logs'));
            $this->assertSame(1, LogCard::query()->where('workorder_id', $wo->id)->count());
            Http::assertSentCount(1);
        } finally {
            $wo->fresh()->getMedia('logs')->each->delete();
        }
    }

    public function test_review_scope_and_inspection_lock_match_the_android_workflow(): void
    {
        Bus::fake();
        Http::fake();
        $user = $this->createUserWithRole('Manager', ['must_change_password' => false, 'is_admin' => false]);
        config(['mobile_review.accounts' => [$user->email => ['workorder_numbers' => [100500]]]]);
        $wo = $this->createWorkorder(['number' => 100500, 'user_id' => $user->id]);
        $other = $this->createWorkorder(['number' => 100501, 'user_id' => $user->id]);
        $headers = $this->androidLogin($user);
        $this->getJson(route('api.android.workorders.log-card.draft.show', $wo->id), $headers)
            ->assertOk()->assertJsonPath('data.draft', null);
        $this->getJson(route('api.android.workorders.log-card.draft.show', $other->id), $headers)->assertNotFound();
        $this->putJson(route('api.android.workorders.log-card.draft.store', $other->id), ['value' => null], $headers)->assertNotFound();
        $this->post(route('api.android.workorders.log-card.photo.store', $other->id), [], $headers)->assertNotFound();
        $general = GeneralTask::query()->create(['name' => 'Android QA lock', 'sort_order' => 1]);
        $task = Task::query()->create(['name' => 'Post Disassembly inspection', 'general_task_id' => $general->id, 'task_has_start_date' => 0]);
        Main::query()->create(['workorder_id' => $wo->id, 'general_task_id' => $general->id, 'task_id' => $task->id, 'date_finish' => '2026-11-10']);
        $this->getJson(route('api.android.workorders.log-card.template', $wo->id), $headers)
            ->assertOk()->assertJsonPath('data.read_only', true);
        $this->getJson(route('api.android.workorders.log-card.draft.show', $wo->id), $headers)->assertOk();
        $this->post(route('api.android.workorders.log-card.photo.store', $wo->id), [], $headers)->assertStatus(423);
        $this->postJson(route('api.android.workorders.log-card.store', $wo->id), ['rows' => []], $headers)->assertStatus(423);
        Http::assertNothingSent();
    }

    private function androidLogin($user): array
    {
        $token = $this->postJson(route('api.android.auth.login'), ['email' => $user->email, 'password' => 'password'])
            ->assertOk()->json('data.token');
        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }
}
