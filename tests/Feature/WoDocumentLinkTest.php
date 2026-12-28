<?php

namespace Tests\Feature;

use App\Models\EcRegisterEntry;
use App\Services\EcDocumentLibrary;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\BuildsDomainData;
use Tests\TestCase;

class WoDocumentLinkTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_reuploading_a_wo_pdf_does_not_change_its_name_or_add_another_file(): void
    {
        Storage::fake('private');
        $wo = $this->createWorkorder();
        $this->actingAs($this->createUserWithRole('Technician'));
        $upload = fn ($name) => $this->postJson(route('workorders.pdf.store', $wo), [
            'document_name' => $name,
            'pdf' => UploadedFile::fake()->createWithContent("$name.pdf", "%PDF-1.4\n%one scan\n"),
        ])->assertOk()->assertJsonPath('pdf_count', 1);
        $upload('Dimensions')->assertJsonPath('duplicate', false);
        $upload('New scan')->assertJsonPath('duplicate', true);
        $this->assertSame('Dimensions', $wo->media()->sole()->getCustomProperty('document_name'));
    }

    public function test_links_are_independent_but_share_one_wo_file(): void
    {
        Storage::fake('private');
        $wo = $this->createWorkorder();
        $this->actingAs($this->createUserWithRole('Manager', ['ec_access' => true]));
        $make = fn () => EcRegisterEntry::create(['workorder_id' => $wo->id, 'description' => 'Cylinder', 'type' => 'CONC']);
        $first = $make();
        $second = $make();
        $pdf = fn () => UploadedFile::fake()->createWithContent('scan.pdf', "%PDF-1.4\n%measurements\n");
        $source = $wo->addMedia($pdf())->withCustomProperties(['document_name' => 'ID measurements'])
            ->toMediaCollection('pdfs', 'private');
        $input = ['library_pdf_id' => $source->id, 'direction' => 'preparation'];
        $link = $this->postJson(route('ec.register.upload', $first), $input)->assertOk()->assertJsonPath('linked', true)->json('id');
        $this->postJson(route('ec.register.upload', $first), $input)->assertOk()->assertJsonPath('duplicate', true);
        $this->postJson(route('ec.register.upload', $second), ['pdf' => $pdf(), 'direction' => 'send'])->assertOk();
        $this->getJson(route('ec.register.library', $second))->assertOk()->assertJsonCount(1, 'documents')
            ->assertJsonCount(2, 'documents.0.links')->assertJsonPath('documents.0.name', 'ID measurements');
        $this->assertCount(1, Storage::disk('private')->allFiles());
        $this->deleteJson(route('workorders.pdf.delete', $source))->assertConflict();
        $this->deleteJson(route('ec.register.documents.destroy', [$first, $link]))->assertOk();
        $this->assertSame($source->getPath(), app(EcDocumentLibrary::class)->filePath($second->documents()->sole()));
        $this->getJson(route('workorders.pdfs', $wo))->assertOk()->assertJsonCount(1, 'pdfs')
            ->assertJsonPath('show_filename_in_title', true)
            ->assertJsonPath('pdfs.0.id', $source->id);
        Storage::disk('private')->assertExists($source->getPathRelativeToRoot());
    }

    public function test_technician_can_read_the_response_but_not_the_sent_package(): void
    {
        Storage::fake('private');
        $wo = $this->createWorkorder();
        $entry = EcRegisterEntry::create(['workorder_id' => $wo->id, 'description' => 'Cylinder',
            'type' => 'CONC', 'approval_number' => 'OEM-1']);
        $this->actingAs($this->createUserWithRole('Manager', ['ec_access' => true]));
        $upload = fn ($direction) => $this->postJson(route('ec.register.upload', $entry), [
            'direction' => $direction,
            'pdf' => UploadedFile::fake()->createWithContent("$direction.pdf", "%PDF-1.4\n%$direction\n"),
        ])->assertOk()->json();
        $sent = $upload('send');
        $received = $upload('received');
        $this->get($sent['url'])->assertOk();
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Technician', ['ec_access' => false]));
        $this->getJson(route('ec.register.library', $entry))->assertForbidden();
        $this->getJson(route('workorders.pdfs', $wo))->assertOk()->assertJsonCount(1, 'pdfs')
            ->assertJsonPath('show_filename_in_title', false)
            ->assertJsonPath('pdfs.0.name', 'received.pdf')->assertJsonPath('pdfs.0.read_only', true)
            ->assertJsonPath('pdfs.0.working_folder', 'Received Response')->assertJsonMissingPath('pdfs.0.links');
        $this->get($received['url'])->assertOk();
        $this->get(route('workorders.pdf.download', [$wo, $received['id']]))->assertOk();
        $this->get($sent['url'])->assertNotFound();
        $this->get(route('workorders.pdf.download', [$wo, $sent['id']]))->assertNotFound();
        $this->deleteJson(route('workorders.pdf.delete', $received['id']))->assertForbidden();
    }
}
