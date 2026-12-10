<?php

namespace Tests\Feature;

use App\Models\PaintAircraft;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\BuildsDomainData;
use Tests\TestCase;

class PaintDocumentsTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_paint_access_allows_aircraft_create_rename_upload_and_private_view(): void
    {
        Storage::fake('private');
        $user = $this->createUserWithRole('Technician');
        $this->grantFeatureAccess($user, 'paint');
        $this->actingAs($user);
        $aircraft = $this->postJson(route('paint.documents.aircraft.store'), ['name' => 'E190'])->assertCreated()->json();
        $id = $aircraft['id'];
        $this->postJson(route('paint.documents.aircraft.store'), ['name' => 'E190'])->assertUnprocessable();
        $upload = $this->postJson(route('paint.documents.store', $id), [
            'file' => UploadedFile::fake()->image('Paint scan.png'),
        ])->assertCreated();
        $media = Media::findOrFail($upload->json('id'));
        $this->assertSame('private', $media->disk);
        $this->assertFileExists($media->getPath());
        $this->get($upload->json('url'))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->patchJson(route('paint.documents.aircraft.update', $id), ['name' => 'Embraer E190'])->assertOk();
        $this->getJson(route('paint.documents.index', $id))->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.name', 'Paint scan.png');
        $this->getJson(route('paint.documents.aircraft'))->assertOk()->assertJsonPath('items.0.name', 'Embraer E190')
            ->assertJsonPath('documents_count', 1);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'paint_documents', 'event' => 'uploaded', 'causer_id' => $user->id]);
        $this->deleteJson($upload->json('delete_url'))->assertOk();
        $this->assertFileDoesNotExist($media->getPath());
        $this->getJson(route('paint.documents.index', $id))->assertJsonCount(0, 'items')->assertJsonPath('documents_count', 0);
    }

    public function test_pdf_is_supported_and_invalid_uploads_and_names_are_rejected(): void
    {
        Storage::fake('private');
        $this->actingAs($this->createUserWithRole('Admin'));
        $aircraft = PaintAircraft::create(['name' => 'CRJ 900']);
        $pdf = UploadedFile::fake()->createWithContent('Paint.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF");
        $this->postJson(route('paint.documents.store', $aircraft), ['file' => $pdf])
            ->assertCreated()->assertJsonPath('mime', 'application/pdf');
        $this->postJson(route('paint.documents.store', $aircraft), [
            'file' => UploadedFile::fake()->createWithContent('fake.pdf', '<script>alert(1)</script>')->mimeType('text/html'),
        ])->assertUnprocessable();
        $this->postJson(route('paint.documents.store', $aircraft), [
            'file' => UploadedFile::fake()->image('large.jpg')->size(20481),
        ])->assertUnprocessable();
        $this->postJson(route('paint.documents.aircraft.store'), ['name' => '  '])->assertUnprocessable();
        $this->postJson(route('paint.documents.aircraft.store'), ['name' => str_repeat('a', 121)])->assertUnprocessable();
    }

    public function test_files_cannot_be_read_or_deleted_through_another_aircraft(): void
    {
        Storage::fake('private');
        $this->actingAs($this->createUserWithRole('Admin'));
        $a = PaintAircraft::create(['name' => 'A']);
        $b = PaintAircraft::create(['name' => 'B']);
        $media = $a->addMedia(UploadedFile::fake()->image('scan.png'))->toMediaCollection('paint_documents', 'private');
        $this->get(route('paint.documents.show', [$b, $media]))->assertNotFound();
        $this->deleteJson(route('paint.documents.destroy', [$b, $media]))->assertNotFound();
        $this->assertFileExists($media->getPath());
        $other = $a->addMedia(UploadedFile::fake()->image('other.png'))->toMediaCollection('other', 'private');
        $this->get(route('paint.documents.show', [$a, $other]))->assertNotFound();
    }

    public function test_every_endpoint_requires_paint_access_even_for_direct_file_urls(): void
    {
        Storage::fake('private');
        $aircraft = PaintAircraft::create(['name' => 'E170']);
        $media = $aircraft->addMedia(UploadedFile::fake()->image('scan.png'))->toMediaCollection('paint_documents', 'private');
        $user = $this->createUserWithRole('Technician');
        $this->actingAs($user);
        $this->getJson(route('paint.documents.aircraft'))->assertForbidden();
        $this->postJson(route('paint.documents.aircraft.store'), ['name' => 'A'])->assertForbidden();
        $this->patchJson(route('paint.documents.aircraft.update', $aircraft), ['name' => 'A'])->assertForbidden();
        $this->getJson(route('paint.documents.index', $aircraft))->assertForbidden();
        $this->postJson(route('paint.documents.store', $aircraft), ['file' => UploadedFile::fake()->image('x.png')])->assertForbidden();
        $this->get(route('paint.documents.show', [$aircraft, $media]))->assertForbidden();
        $this->deleteJson(route('paint.documents.destroy', [$aircraft, $media]))->assertForbidden();
        $this->assertFileExists($media->getPath());
    }
}
