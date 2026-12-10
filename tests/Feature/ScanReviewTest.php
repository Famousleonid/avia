<?php

namespace Tests\Feature;

use App\Models\WorkorderScanReview;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\BuildsDomainData;
use Tests\TestCase;

class ScanReviewTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_unresolved_scan_can_be_reported_once_and_opened_as_the_original_pdf(): void
    {
        Storage::fake('private');
        config(['scan_imports.token' => 'test-scan-token']);
        $id = (string) Str::uuid();

        $this->withToken('test-scan-token')->postJson(route('scan-imports.store'), [
            'import_id' => $id, 'qr' => 'https://aviatechnik.ca/p/ABCDEFGHJKLM', 'pdf' => $this->pdf(),
        ])->assertUnprocessable()->assertJsonPath('code', 'unresolved_print_mark');

        $this->postReview($id)->assertCreated()->assertJson(['import_id' => $id, 'has_pdf' => true]);
        $this->postReview($id)->assertOk()->assertJsonPath('has_pdf', true);
        $this->postReview($id, "%PDF-1.4\nchanged\n%%EOF")->assertConflict();
        $this->assertDatabaseMissing('workorder_scan_imports', ['id' => $id]);
        $review = WorkorderScanReview::findOrFail($id);
        Storage::disk('private')->assertExists($review->pdfPath());
        $this->assertSame(1, WorkorderScanReview::whereKey($id)->count());

        $this->actingAs($this->createUserWithRole('Admin'));
        $this->get(route('admin.scan-reviews.index'))
            ->assertOk()
            ->assertSee('Scans for Review')
            ->assertSee('=missing-wo.pdf')
            ->assertSee('The QR code does not match a work order and process in AVIA.')
            ->assertSee(route('admin.scan-reviews.show', $review));

        $opened = $this->get(route('admin.scan-reviews.show', $review))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('inline;', $opened->headers->get('Content-Disposition'));
        $this->assertStringContainsString('=missing-wo.pdf', rawurldecode($opened->headers->get('Content-Disposition')));
        $this->assertSame("%PDF-1.4\n%%EOF", file_get_contents($opened->baseResponse->getFile()->getPathname()));
    }

    public function test_metadata_only_review_displays_the_reason_and_has_no_pdf_link(): void
    {
        config(['scan_imports.token' => 'test-scan-token']);
        $id = (string) Str::uuid();
        $this->withToken('test-scan-token')->postJson(route('scan-imports.reviews.store'), [
            'import_id' => $id, 'original_name' => '=oversize.pdf', 'reason' => 'too_large',
        ])->assertCreated()->assertJsonPath('has_pdf', false);

        $this->actingAs($this->createUserWithRole('Admin'));
        $this->get(route('admin.scan-reviews.index'))->assertOk()
            ->assertSee('=oversize.pdf')->assertSee('The PDF exceeds the 20 MiB upload limit.')
            ->assertSee('PDF unavailable in AVIA')->assertDontSee(route('admin.scan-reviews.show', $id));
        $this->get(route('admin.scan-reviews.show', $id))->assertNotFound();
        $this->postJson(route('admin.scan-reviews.assign', $id), [
            'workorder_number' => (string) $this->createWorkorder()->number, 'process_name' => 'MACHINING',
        ])->assertUnprocessable();
    }

    public function test_review_ingestion_requires_the_import_token_and_pdf_access_requires_a_system_admin(): void
    {
        Storage::fake('private');
        config(['scan_imports.token' => 'test-scan-token']);
        $id = (string) Str::uuid();
        $this->postJson(route('scan-imports.reviews.store'), [])->assertUnauthorized();
        $this->postReview($id)->assertCreated();
        $this->withToken('test-scan-token')->postJson(route('scan-imports.reviews.store'), [
            'import_id' => (string) Str::uuid(), 'original_name' => '=path\other.pdf', 'reason' => 'unknown',
        ])->assertUnprocessable()->assertJsonValidationErrors(['original_name', 'reason']);
        $this->get(route('admin.scan-reviews.show', $id))->assertRedirect(route('login'));

        $manager = $this->createUserWithRole('Manager');
        $this->grantFeatureAccess($manager, 'quality_assurance');
        $this->actingAs($manager);
        $this->get(route('admin.scan-reviews.index'))->assertForbidden();
        $this->get(route('admin.scan-reviews.show', $id))->assertForbidden();
        $this->getJson(route('admin.scan-reviews.status'))->assertForbidden();
        $this->postJson(route('admin.scan-reviews.assign', $id))->assertForbidden();
    }

    public function test_administrator_can_assign_an_existing_review_pdf_with_no_duplicate_upload(): void
    {
        Storage::fake('private');
        config(['scan_imports.token' => 'test-scan-token']);
        $id = (string) Str::uuid();
        $this->postReview($id)->assertCreated();
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin);
        $workorder = $this->createWorkorder();
        $route = route('admin.scan-reviews.assign', $id);
        $this->postJson($route, ['workorder_number' => 'W2100000000', 'process_name' => 'MACHINING'])
            ->assertUnprocessable()->assertJsonValidationErrors('workorder_number');

        $details = ['workorder_number' => 'W'.$workorder->number, 'process_name' => 'MACHINING'];
        $this->postJson($route, $details)->assertOk();
        $this->postJson($route, $details)->assertOk();
        $this->postJson($route, array_replace($details, ['process_name' => 'NDT']))->assertConflict();

        $file = $workorder->getMedia('quality')->sole();
        $this->assertSame($admin->id, $file->getCustomProperty('scan_assigned_by_user_id'));
        $this->assertSame('MACHINING', $file->getCustomProperty('process_name'));
        $this->assertSame('=missing-wo.pdf', $file->getCustomProperty('original_name'));
        $this->assertSame("%PDF-1.4\n%%EOF", Storage::disk('private')->get($file->getPathRelativeToRoot()));
        Storage::disk('private')->assertExists(WorkorderScanReview::findOrFail($id)->pdfPath());
        $this->get(route('admin.scan-reviews.index'))->assertOk()->assertDontSee('=missing-wo.pdf');
        $this->getJson(route('admin.scan-reviews.status'))->assertOk()->assertJsonPath('uploaded_count', 1);

        $this->withToken('test-scan-token')->postJson(route('scan-imports.store'), [
            'import_id' => $id, 'qr' => 'https://aviatechnik.ca/p/ABCDEFGHJKLM', 'pdf' => $this->pdf(),
        ])->assertOk()->assertJsonPath('media_id', $file->id)->assertJsonPath('replayed', true);
    }

    public function test_scan_status_uses_the_next_run_reported_by_the_bridge(): void
    {
        config(['scan_imports.token' => 'test-scan-token']);
        $this->freezeTime();
        $next = now()->addMinutes(10)->timestamp;
        $reportUrl = route('scan-imports.schedule');
        $statusUrl = route('admin.scan-reviews.status');

        $this->postJson($reportUrl, ['next_run_at' => $next])->assertUnauthorized();
        $this->getJson($statusUrl)->assertUnauthorized();
        $this->actingAs($this->createUserWithRole('Admin'));
        $this->getJson($statusUrl)->assertOk()->assertJsonPath('next_run_at', null);

        $this->withToken('test-scan-token')->postJson($reportUrl, ['next_run_at' => $next])->assertOk();
        $this->postJson($reportUrl, ['next_run_at' => $next + 3600])->assertUnprocessable();
        $this->getJson($statusUrl)->assertOk()->assertJsonPath('next_run_at', $next)
            ->assertJsonPath('server_time', now()->getTimestampMs());

        $this->travel(10)->minutes();
        $this->postJson($reportUrl, ['next_run_at' => (string) ($next + 600)])->assertOk();
        $this->getJson($statusUrl)->assertOk()->assertJsonPath('next_run_at', $next + 600);
    }

    private function postReview(string $id, string $contents = "%PDF-1.4\n%%EOF")
    {
        return $this->withToken('test-scan-token')->postJson(route('scan-imports.reviews.store'), [
            'import_id' => $id,
            'original_name' => '=missing-wo.pdf',
            'reason' => 'unresolved_print_mark',
            'pdf' => $this->pdf($contents),
        ]);
    }

    private function pdf(string $contents = "%PDF-1.4\n%%EOF"): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('=missing-wo.pdf', $contents);
    }
}
