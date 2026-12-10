<?php

namespace Tests\Feature;

use App\Models\Workorder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\BuildsDomainData;
use Tests\TestCase;

class WorkorderScanDocumentsTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_workorder_documents_list_separate_imported_scans_and_open_the_original_pdf(): void
    {
        Storage::fake('private');
        $workorder = $this->createWorkorder();
        $first = $this->makeScan($workorder, '=qwert.pdf');
        $second = $this->makeScan($workorder, '=qwert-second.pdf');
        $qualityOnly = $workorder->addMedia($this->pdf('quality.pdf'))->toMediaCollection('quality', 'private');

        $this->actingAs($this->createUserWithRole('Technician'));
        $list = $this->getJson(route('workorders.pdfs', $workorder))->assertOk()->assertJsonPath('count', 2);
        $list->assertJsonFragment(['key' => 'scans', 'name' => 'Scans']);
        $this->assertNotContains('scans', array_column($list->json('upload_categories'), 'key'));
        $rows = collect($list->json('pdfs'))->keyBy('id');
        $this->assertSame('MACHINING', $rows[$first->id]['name']);
        $this->assertSame('=qwert.pdf', $rows[$first->id]['file_name']);
        $this->assertSame('=qwert-second.pdf', $rows[$second->id]['file_name']);
        $this->assertTrue($rows[$first->id]['read_only']);
        $this->assertFalse($rows->has($qualityOnly->id));

        $view = $this->get($rows[$first->id]['url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('%PDF-1.4', substr(file_get_contents($view->baseResponse->getFile()->getPathname()), 0, 8));
        $this->assertStringStartsWith('inline;', $view->headers->get('Content-Disposition'));
        $download = $this->get($rows[$first->id]['download_url'])->assertOk();
        $this->assertStringContainsString('=qwert.pdf', rawurldecode($download->headers->get('Content-Disposition')));
        $this->assertStringStartsWith('attachment;', $download->headers->get('Content-Disposition'));
        $this->get(route('workorders.scans.show', ['workorder' => $workorder, 'mediaId' => $qualityOnly->id]))->assertNotFound();
        $this->get(route('workorders.scans.show', ['workorder' => $this->createWorkorder(), 'mediaId' => $first->id]))->assertNotFound();
    }

    public function test_scan_list_and_direct_url_respect_workorder_view_permissions(): void
    {
        Storage::fake('private');
        $workorder = $this->createWorkorder();
        $scan = $this->makeScan($workorder, '=qwert.pdf');

        $this->actingAs($this->createUserWithRole('Shipping'));
        $this->getJson(route('workorders.pdfs', $workorder))->assertOk()
            ->assertJsonPath('count', 0)->assertJsonMissing(['key' => 'scans', 'name' => 'Scans']);
        $this->get(route('workorders.scans.show', ['workorder' => $workorder, 'mediaId' => $scan->id]))->assertForbidden();
    }

    private function makeScan(Workorder $workorder, string $originalName): Media
    {
        return $workorder->addMedia($this->pdf('stored.pdf'))->usingName('MACHINING')
            ->withCustomProperties(['scan_import_id' => (string) Str::uuid(), 'original_name' => $originalName])
            ->toMediaCollection('quality', 'private');
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n%%EOF");
    }
}
