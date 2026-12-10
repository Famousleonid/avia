<?php

namespace Tests\Feature;

use App\Models\PrintMark;
use App\Models\Workorder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\BuildsDomainData;
use Tests\TestCase;

class ScanImportTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    private const URL = 'https://aviatechnik.ca/p/ABCD2345EFGH';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        config()->set('scan_imports.token', 'scan-test-key');
    }

    public function test_replay_returns_the_original_attachment_and_a_second_import_keeps_both(): void
    {
        $workorder = $this->createPrintMark();
        $firstImportId = (string) Str::uuid();
        $first = $this->upload($firstImportId)->assertCreated()
            ->assertJsonPath('workorder_id', $workorder->id)
            ->assertJsonPath('process_name', 'MACHINING')
            ->assertJsonPath('original_name', '=first.pdf')
            ->assertJsonPath('replayed', false);

        $this->upload($firstImportId)->assertOk()
            ->assertJsonPath('media_id', $first->json('media_id'))
            ->assertJsonPath('replayed', true);

        $second = $this->upload((string) Str::uuid(), '=second.pdf')->assertCreated()
            ->assertJsonPath('workorder_id', $workorder->id)
            ->assertJsonPath('process_name', 'MACHINING');
        $this->assertNotSame($first->json('media_id'), $second->json('media_id'));

        $media = $workorder->getMedia('quality');
        $this->assertCount(2, $media);
        $this->assertSame(['=first.pdf', '=second.pdf'], $media->map->getCustomProperty('original_name')->all());
        foreach ($media as $file) {
            $this->assertSame('MACHINING', $file->name);
            $this->assertSame('private', $file->disk);
            Storage::disk('private')->assertExists($file->getPathRelativeToRoot());
        }

        DB::table('workorder_scan_imports')->insert([
            'id' => (string) Str::uuid(), 'fingerprint' => str_repeat('0', 64),
        ]);
        $this->actingAs($this->createUserWithRole('Admin'));
        $this->getJson(route('admin.scan-reviews.status'))->assertOk()->assertJsonPath('uploaded_count', 2);
    }

    public function test_reused_id_with_changed_payload_is_a_conflict(): void
    {
        $workorder = $this->createPrintMark();
        $importId = (string) Str::uuid();
        $this->upload($importId)->assertCreated();

        $this->upload($importId, '=different.pdf')->assertConflict();

        $this->assertCount(1, $workorder->getMedia('quality'));
    }

    public function test_only_authenticated_prefixed_uploads_with_a_known_avia_qr_are_accepted(): void
    {
        $importId = (string) Str::uuid();
        $this->postJson('/api/scan-imports')->assertUnauthorized();
        $this->upload($importId, 'no-prefix.pdf')->assertUnprocessable();
        $this->upload($importId, '=first.pdf', 'https://example.com/p/ABCD2345EFGH')
            ->assertUnprocessable()->assertJsonPath('code', 'invalid_print_qr');
        $this->upload($importId)->assertUnprocessable()->assertJsonPath('code', 'unresolved_print_mark');
        $this->assertDatabaseMissing('workorder_scan_imports', ['id' => $importId]);

        $this->createPrintMark();
        $this->upload($importId)->assertCreated();
    }

    public function test_replay_after_attachment_deletion_does_not_resurrect_it(): void
    {
        $workorder = $this->createPrintMark();
        $importId = (string) Str::uuid();
        $this->upload($importId)->assertCreated();
        $workorder->getMedia('quality')->sole()->delete();

        $this->upload($importId)->assertStatus(410);
        $this->assertCount(0, $workorder->fresh()->getMedia('quality'));
    }

    private function createPrintMark(): Workorder
    {
        $workorder = $this->createWorkorder();
        PrintMark::query()->create([
            'token' => 'ABCD2345EFGH',
            'workorder_id' => $workorder->id,
            'workorder_number' => 'W' . $workorder->number,
            'form_name' => 'MACHINING',
            'printed_by_name' => 'Test technician',
            'printed_at' => now(),
        ]);

        return $workorder;
    }

    private function upload(string $importId, string $fileName = '=first.pdf', string $qr = self::URL)
    {
        return $this->withToken('scan-test-key')->post('/api/scan-imports', [
            'import_id' => $importId,
            'qr' => $qr,
            'pdf' => UploadedFile::fake()->createWithContent($fileName, "%PDF-1.4\n%%EOF"),
            'workorder_id' => 0,
            'process_name' => 'Ignored client data',
        ], ['Accept' => 'application/json']);
    }
}
