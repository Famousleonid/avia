<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\EcRegisterEntry;
use App\Models\Process;
use App\Models\ProcessName;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\UserUiSetting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Tests\BuildsDomainData;
use Tests\TestCase;

class EcRegisterTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_original_card_can_save_before_navigation_and_rejects_invalid_or_stale_edits(): void
    {
        $this->actingAs($this->createUserWithRole('Manager', ['ec_access' => true]));
        $entry = EcRegisterEntry::create(['workorder_id' => $this->createWorkorder()->id,
            'description' => 'Cylinder', 'type' => 'CONC', 'status' => 'draft'])->fresh();
        $card = route('ec.register.edit', ['entry' => $entry, 'card_window' => 1]);
        $this->get($card)->assertOk()->assertSee('data-ec-unsaved', false)->assertSee('data-ec-card-context', false);
        $update = route('ec.register.update', $entry);
        $input = ['card_continue' => 1, 'card_window' => 1, 'version' => $entry->version,
            'description' => 'Cylinder', 'type' => 'CONC', 'status' => 'draft', 'notes' => 'Checked'];
        $this->patchJson($update, $input + ['ec_fee' => '-1'])->assertJsonValidationErrors('ec_fee');
        $this->patchJson($update, $input + ['ec_fee' => '125.42'])
            ->assertOk()->assertJson(['saved' => true, 'url' => $card]);
        $this->patchJson($update, $input + ['ec_fee' => '800'])->assertJsonValidationErrors('version');
        $this->assertSame('125.42', $entry->fresh()->ec_fee);
        $this->assertSame('Checked', $entry->fresh()->notes);
    }

    public function test_ec_fees_are_separate_and_total_only_active_correspondence(): void
    {
        $this->actingAs($this->createUserWithRole('Admin', ['ec_access' => true]));
        $order = $this->createWorkorder();
        $part = $this->createComponent($order->unit->manual);
        $tdr = Tdr::create(['workorder_id' => $order->id, 'component_id' => $part->id]);
        $ec = ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC']);
        $spec = Process::create(['process_names_id' => $ec->id, 'process' => 'Concession fee']);
        $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $tdr->id,
            'processes' => [['process_names_id' => $ec->id, 'processes' => [$spec->id]]]])->assertOk();
        $entry = EcRegisterEntry::query()->whereBelongsTo($order)->sole();
        $card = route('ec.register.edit', ['entry' => $entry, 'card_window' => 1]);
        $update = route('ec.register.update', $entry);
        $save = fn ($fee) => $this->patch($update, ['version' => $entry->fresh()->version,
            'description' => $entry->description, 'type' => 'CONC', 'status' => 'draft', 'ec_fee' => $fee]);
        $this->assertNull($entry->totalEcFeeCents());
        $save('0')->assertSessionHasNoErrors()->assertRedirect();
        $this->get($card)->assertOk()->assertSee('Total EC Fee (USD)')->assertSee('$0.00');
        $save('1250.10')->assertSessionHasNoErrors()->assertRedirect();
        $store = route('ec.register.revisions.store', $entry);
        foreach (['350.20', '250.00'] as $fee) {
            $this->post($store, ['creation_token' => (string) Str::uuid(), 'card' => 1, 'ec_fee' => $fee])
                ->assertSessionHasNoErrors()->assertRedirect();
        }
        [$first, $second] = $entry->revisions()->orderBy('number')->get()->all();
        $this->get($card.'&revision='.$first->id)->assertOk()->assertSee('$1,850.30')->assertSee('value="350.20"', false);
        $this->get($card)->assertOk()->assertSee('$1,850.30')->assertSee('value="1250.10"', false);
        $edit = route('ec.register.revisions.update', [$entry, $first]);
        $this->patchJson($edit, ['version' => 1, 'ec_fee' => '-1'])->assertJsonValidationErrors('ec_fee');
        $save('10.999')->assertSessionHasErrors('ec_fee');
        $this->patchJson($edit, ['version' => 1, 'ec_fee' => '0.20'])->assertOk();
        $this->patchJson($edit, ['version' => 2, 'notes' => 'Keep the fee'])->assertOk();
        $this->assertSame('0.20', $first->fresh()->ec_fee);
        $this->deleteJson(route('ec.register.revisions.destroy', [$entry, $second]), ['version' => 1, 'pdf_count' => 0])->assertOk();
        $this->assertSame(125030, $entry->fresh()->totalEcFeeCents());
        $save('')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(20, $entry->fresh()->totalEcFeeCents());
        $this->patchJson($edit, ['version' => 3, 'ec_fee' => ''])->assertOk();
        $this->assertNull($entry->fresh()->totalEcFeeCents());
    }

    public function test_ec_card_keeps_revision_dates_and_uses_only_the_linked_workorder_library(): void
    {
        Storage::fake('private');
        $this->actingAs($this->createUserWithRole('Admin', ['ec_access' => true]));
        $order = $this->createWorkorder();
        $other = $this->createWorkorder();
        $part = $this->createComponent($order->unit->manual);
        $tdr = Tdr::create(['workorder_id' => $order->id, 'component_id' => $part->id, 'serial_number' => 'EC-CARD-SN']);
        $ec = ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC']);
        $spec = Process::create(['process_names_id' => $ec->id, 'process' => 'Card dimensions']);
        $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $tdr->id,
            'processes' => [['process_names_id' => $ec->id, 'processes' => [$spec->id]]]])->assertOk();
        $entry = EcRegisterEntry::query()->whereBelongsTo($order)->sole();
        $pdf = fn (string $name) => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n%".$name."\n");
        $drawing = $order->addMedia($pdf('original-drawing.pdf'))->toMediaCollection('pdfs', 'private');
        $scan = $order->addMedia($pdf('oem-scan.pdf'))->withCustomProperties(['scan_import_id' => (string) Str::uuid()])
            ->toMediaCollection('quality', 'private');
        $foreign = $other->addMedia($pdf('other-order.pdf'))->toMediaCollection('pdfs', 'private');

        $ids = array_column($this->getJson(route('ec.register.library', $entry))->assertOk()->json('documents'), 'id');
        $this->assertEqualsCanonicalizing([$drawing->id, $scan->id], $ids);
        $this->get(route('ec.register.edit', $entry))->assertOk()
            ->assertSeeInOrder(['Case details', 'EC-CARD-SN', 'Original', 'Submission and result', 'Issue Date (OEM)', 'Received on',
                'EC documents', 'Choose from WO Documents', 'Preparation', 'Sent Package', 'Received Response'])
            ->assertDontSee('name="card_window"', false);
        $window = route('ec.register.edit', ['entry' => $entry, 'card_window' => 1]);
        $this->get($window)->assertOk()->assertSee('name="card_window" value="1"', false)
            ->assertDontSee('data-ec-revision-delete=', false)
            ->assertSee('revision=new&amp;card_window=1', false)->assertDontSee('id="sidebarColumn"', false);
        $this->get($window.'&revision=new')->assertOk()->assertDontSee('data-ec-revision-delete=', false)
            ->assertSee('Not saved')->assertSee('Save this revision first')->assertSee('data-ec-draft-library', false);
        $this->patch(route('ec.register.update', $entry), ['card_window' => 1, 'version' => $entry->version,
            'description' => $entry->description, 'type' => 'CONC', 'status' => 'draft',
            'sent_on' => '2026-12-02', 'issue_date' => '2026-12-04', 'received_on' => '2026-12-06'])
            ->assertRedirect($window);
        $this->assertSame('2026-12-06', $entry->fresh()->received_on->toDateString());

        $originalUpload = route('ec.register.upload', $entry);
        $this->postJson($originalUpload, ['direction' => 'preparation', 'library_pdf_id' => $foreign->id])
            ->assertUnprocessable()->assertJsonValidationErrors('library_pdf_id');
        $copyId = $this->postJson($originalUpload, ['direction' => 'preparation', 'library_pdf_id' => $drawing->id])
            ->assertOk()->assertJsonPath('direction', 'preparation')->assertJsonPath('originalName', 'original-drawing.pdf')->json('id');
        $this->assertSame($drawing->id, $entry->documents()->sole()->getCustomProperty('library_media_id'));

        $saved = $this->post(route('ec.register.revisions.store', $entry), ['card' => '1', 'card_window' => '1',
            'creation_token' => (string) Str::uuid(), 'sent_on' => '2026-12-08', 'issue_date' => '2026-12-10',
            'received_on' => '2026-12-12', 'approval_number' => 'OEM-R1']);
        $revision = $entry->revisions()->sole();
        $saved->assertRedirect(route('ec.register.edit', ['entry' => $entry, 'revision' => $revision->id, 'card_window' => 1]));
        $row = $this->getJson(route('ec.register.row', $entry))->assertOk()->json('row');
        $this->assertStringContainsString('data-ec-revision-count="1"', $row);
        $this->assertStringContainsString('original-drawing.pdf', $row);
        $revisionRoute = route('ec.register.revisions.update', [$entry, $revision]);
        $revisionCard = route('ec.register.edit', ['entry' => $entry, 'revision' => $revision->id]);
        $this->get($revisionCard)->assertOk()->assertSee('OEM-R1')
            ->assertSee('data-ec-revision-delete="'.route('ec.register.revisions.destroy', [$entry, $revision]).'"', false)
            ->assertSee('aria-label="Delete Rev. 1"', false)->assertSee('data-ec-original', false)
            ->assertDontSeeText('Delete Rev. 1')->assertDontSee('data-ec-draft-library', false)
            ->assertSee('2026-12-10')->assertSee('2026-12-12')->assertDontSee('original-drawing.pdf');
        $this->get($revisionCard.'&card_window=1')->assertOk()->assertSee('Delete Rev. 1')
            ->assertSee('method="dialog" data-no-spinner', false);
        $this->get(route('ec.register.revisions.index', $entry))->assertOk()
            ->assertSee('data-ec-revision-form data-no-spinner', false);
        $this->patchJson($revisionRoute, ['card_attachment' => true, 'version' => 1,
            'direction' => 'preparation', 'library_pdf_id' => $foreign->id])->assertUnprocessable();
        $this->patchJson($revisionRoute, ['card_attachment' => true, 'version' => 1,
            'direction' => 'received', 'library_pdf_id' => $scan->id])->assertOk()
            ->assertJsonPath('version', 2)->assertJsonPath('documents.0.originalName', 'oem-scan.pdf')
            ->assertJsonPath('documents.0.direction', 'received');
        $this->patchJson($revisionRoute, ['card_attachment' => true, 'version' => 2,
            'direction' => 'send', 'library_pdf_id' => $drawing->id])->assertOk()
            ->assertJsonPath('documents.0.direction', 'send');
        $this->get($revisionCard)->assertOk()->assertSee('oem-scan.pdf')->assertSee('original-drawing.pdf')
            ->assertSee('Revision created')
            ->assertSee('data-ec-card-pdf=', false)->assertSee('data-ec-card-pdf-preview', false)
            ->assertSee('data-ec-card-choice=', false);
        $this->get(route('ec.register.edit', $entry))->assertOk()->assertSee('original-drawing.pdf')->assertDontSee('oem-scan.pdf');
        $this->assertSame('2026-12-04', $entry->fresh()->issue_date->toDateString());
        $this->assertSame('2026-12-10', $revision->fresh()->issue_date->toDateString());
        $this->assertSame($copyId, $entry->documents()->sole()->id);
        Storage::disk('private')->assertExists($drawing->getPathRelativeToRoot());
        Storage::disk('private')->assertExists($scan->getPathRelativeToRoot());
        $this->assertSame(1, $tdr->tdrProcesses()->count());

        $this->post(route('ec.register.revisions.store', $entry), [
            'creation_token' => (string) Str::uuid(), 'library_pdf_id' => $drawing->id, 'direction' => 'preparation',
        ])->assertOk();
        $second = $entry->revisions()->where('number', 2)->sole();
        $secondCopy = $entry->revisionDocuments()->where('custom_properties->ec_register_revision_id', $second->id)->sole();
        $sentCopy = $entry->revisionDocuments()->where('custom_properties->ec_register_revision_id', $revision->id)
            ->where('custom_properties->direction', 'send')->sole();
        $delete = fn ($document) => route('ec.register.revisions.documents.destroy', [$entry, $revision, $document]);
        $this->deleteJson($delete($copyId), ['version' => 3])->assertNotFound();
        $this->deleteJson($delete($secondCopy->id), ['version' => 3])->assertNotFound();
        $this->deleteJson($delete($sentCopy->id), ['version' => 2])->assertConflict();
        Storage::disk('private')->assertMissing($sentCopy->getPathRelativeToRoot());
        $this->assertSame($drawing->getPath(), app(\App\Services\EcDocumentLibrary::class)->filePath($sentCopy));
        $this->deleteJson($delete($sentCopy->id), ['version' => 3])->assertOk()->assertJsonPath('version', 4);
        $this->assertDatabaseMissing('media', ['id' => $sentCopy->id]);
        Storage::disk('private')->assertMissing($sentCopy->getPathRelativeToRoot());
        Storage::disk('private')->assertExists($drawing->getPathRelativeToRoot());
        Storage::disk('private')->assertMissing($secondCopy->getPathRelativeToRoot());
        $this->assertSame($drawing->getPath(), app(\App\Services\EcDocumentLibrary::class)->filePath($secondCopy));
        $this->assertSame($copyId, $entry->documents()->sole()->id);
        $this->assertSame('2026-12-12', $revision->fresh()->received_on->toDateString());
        $this->assertSame('OEM-R1', $revision->fresh()->approval_number);
        $this->assertSame(1, $second->fresh()->version);
        $this->assertSame($sentCopy->id, $entry->events()->where('action', 'Revision PDF detached')->sole()->details['media_id']);
        $this->get($revisionCard)->assertOk()->assertSee('oem-scan.pdf')
            ->assertDontSee('data-media-id="'.$sentCopy->id.'"', false);

        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Manager', ['ec_access' => true]));
        $this->get($revisionCard.'&card_window=1')->assertOk()->assertSee('OEM-R1')->assertSee('oem-scan.pdf')
            ->assertDontSee('Revision created')->assertDontSee('aria-label="EC activity"', false);

        $draft = ['card' => 1, 'card_continue' => 1, 'card_window' => 1, 'creation_token' => (string) Str::uuid(), 'notes' => 'Draft'];
        $store = route('ec.register.revisions.store', $entry);
        $this->postJson($store, $draft + ['sent_on' => '2026-12-10', 'received_on' => '2026-12-01'])->assertUnprocessable();
        $this->assertSame(2, $entry->revisions()->count());
        $result = $this->postJson($store, $draft)->assertOk()->assertJsonPath('saved', true);
        $third = $entry->revisions()->where('number', 3)->sole();
        $result->assertJsonPath('url', route('ec.register.edit', ['entry' => $entry, 'revision' => $third, 'card_window' => 1]));
        $this->assertNull($third->sent_on);
        $this->postJson($store, $draft)->assertOk()->assertJsonPath('url', $result->json('url'));
        $this->assertSame(3, $entry->revisions()->count());
    }

    public function test_form_120_revisions_stay_with_their_concession_and_appear_in_ro_envelope_only(): void
    {
        Storage::fake('private');
        $this->actingAs($this->createUserWithRole('Admin', ['ec_access' => true]));
        $order = $this->createWorkorder();
        $part = $this->createComponent($order->unit->manual);
        $tdr = Tdr::create(['workorder_id' => $order->id, 'component_id' => $part->id, 'serial_number' => 'EC-SN']);
        $ec = ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC']);
        $spec = Process::create(['process_names_id' => $ec->id, 'process' => 'Follow-up dimensions']);
        $step = ['process_names_id' => $ec->id, 'processes' => [$spec->id]];
        $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $tdr->id, 'processes' => [$step, $step]])->assertOk();
        [$first, $second] = EcRegisterEntry::query()->whereBelongsTo($order)->orderBy('id')->get()->all();
        $first->update(['approval_number' => 'ORIGINAL-A', 'sent_on' => '2026-12-01', 'issue_date' => '2026-12-02']);
        $second->update(['approval_number' => 'ORIGINAL-B', 'sent_on' => '2026-12-03', 'issue_date' => '2026-12-04']);

        $store = route('ec.register.revisions.store', $first);
        $draftFragment = $this->get(route('ec.register.revisions.index', $first))->assertOk()
            ->assertSee('data-ec-revision-draft hidden', false)->assertSee('colspan="7"', false)
            ->assertSeeInOrder(['Rev. 1', 'Sent Date', 'Approval No.', 'Received Date', 'data-ec-revision-pdf',
                'name="preparation[]"', 'name="send[]"', 'name="received[]"', 'Notes'], false)
            ->assertDontSee('+ Add Revision')->getContent();
        $this->assertMatchesRegularExpression('/aria-label="Save Rev\. 1"\s*>Save<\/button>/', $draftFragment);
        $this->assertMatchesRegularExpression('/data-ec-revision-saved\s+hidden/', $draftFragment);
        $data = ['creation_token' => (string) Str::uuid(), 'approval_number' => 'OEM-NEW-NUMBER', 'sent_on' => '2026-12-05'];
        $this->post($store, $data + ['received_on' => '2026-12-04'], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post($store, $data + ['send' => [UploadedFile::fake()->createWithContent('dimensions.pdf', "%PDF-1.4\n%EC\n")]])
            ->assertOk()->assertSeeInOrder(['Sent, awaiting reply', 'Rev. 1', 'OEM-NEW-NUMBER', 'dimensions.pdf']);
        $this->post($store, $data)->assertOk()->assertSee('data-count="1"', false);
        $savedFragment = $this->post($store, ['creation_token' => (string) Str::uuid(), 'notes' => 'EC-only revision notes'])
            ->assertOk()->assertSee('Rev. 2')
            ->getContent();
        $this->assertMatchesRegularExpression('/aria-label="Save Rev\. 2"\s+hidden\s*>Save<\/button>/', $savedFragment);
        $this->assertMatchesRegularExpression('/data-ec-revision-saved\s*>\s*<i[^>]+><\/i><span class="visually-hidden">Rev\. 2 saved<\/span>/', $savedFragment);
        $revision = $first->revisions()->where('number', 1)->sole();
        $this->assertSame('ORIGINAL-A', $first->fresh()->approval_number);
        $this->assertSame(0, $first->documents()->count());
        $this->assertSame(0, $second->revisions()->count());
        $this->assertSame(2, $tdr->tdrProcesses()->count());

        $this->get(route('ec.register.index', ['waiting' => '1']))->assertOk()
            ->assertViewHas('worksheetRows', fn ($rows) => $rows->firstWhere('id', (string) $first->id)['visible']
                && !$rows->firstWhere('id', (string) $second->id)['visible']);
        $this->get(route('ec.register.revisions.index', $second))->assertOk()->assertDontSee('OEM-NEW-NUMBER');
        $this->patchJson(route('ec.register.revisions.update', [$second, $revision]), ['version' => 1])->assertNotFound();
        $this->deleteJson(route('ec.register.destroy', $first), ['version' => $first->version])->assertUnprocessable();

        $html = $this->getJson(route('mains.quantum-ro-lines', $order))->assertOk()->json('html');
        $this->assertMatchesRegularExpression('/<th scope="row">EC<\/th>.*?main-ro-ec main-ro-returned.*?ORIGINAL-A.*?main-ro-ec main-ro-ec-sent.*?Details for EC Rev\. 1 — Sent, awaiting reply.*?OEM-NEW-NUMBER(?:(?!<\/td>).)*<\/td>.*?<th scope="row">EC 2<\/th>.*?ORIGINAL-B/s', $html);
        $this->assertSame(3, substr_count($html, 'main-ro-number main-ro-ec'));
        $this->assertStringNotContainsString('Details for EC Rev. 2', $html);
        $this->assertStringNotContainsString('main-ro-part-complete', $html);

        $update = route('ec.register.revisions.update', [$first, $revision]);
        $this->post($update, ['_method' => 'PATCH', 'version' => 1, 'received_on' => '2026-12-07',
            'received' => [UploadedFile::fake()->createWithContent('reply.pdf', "%PDF-1.4\n%OEM reply\n")]])
            ->assertOk()->assertSeeInOrder(['Rev. 1', 'OEM-NEW-NUMBER', '2026-12-07', 'dimensions.pdf', 'reply.pdf']);
        $this->patchJson($update, ['version' => 1, 'approval_number' => 'STALE'])->assertConflict();
        $this->assertSame('2026-12-07', $revision->fresh()->received_on->toDateString());
        $this->assertSame(2, $order->media()->where('custom_properties->ec_register_revision_id', $revision->id)->count());
        $otherRevision = $first->revisions()->where('number', 2)->sole();
        $this->patchJson(route('ec.register.revisions.update', [$first, $otherRevision]), ['version' => 1, 'sent_on' => '2026-12-08'])->assertOk();
        $html = $this->getJson(route('mains.quantum-ro-lines', $order))->assertOk()->json('html');
        $this->assertMatchesRegularExpression('/main-ro-ec main-ro-returned[^>]+Details for EC Rev\. 1 — Received(?:(?!<\/td>).)*main-ro-ec main-ro-ec-sent[^>]+Details for EC Rev\. 2 — Sent, awaiting reply/s', $html);
        $this->assertSame(4, substr_count($html, 'main-ro-number main-ro-ec'));

        $routeBefore = $tdr->tdrProcesses()->get()->map->getAttributes()->all();
        $originalBefore = $first->fresh()->getAttributes();
        $secondBefore = $second->fresh()->getAttributes();
        $pdf = fn (string $name) => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n%EC attachment\n");
        $this->postJson(route('ec.register.upload', $first), ['direction' => 'send', 'pdf' => $pdf('original.pdf')])->assertOk();
        $this->post(route('ec.register.revisions.update', [$first, $otherRevision]), [
            '_method' => 'PATCH', 'version' => $otherRevision->fresh()->version, 'send' => [$pdf('other-revision.pdf')],
        ])->assertOk();
        $documents = $order->media()->where('collection_name', 'pdfs')->get();
        $targetFiles = $documents->filter(fn ($media) => (int) $media->getCustomProperty('ec_register_revision_id') === $revision->id);
        $retainedFiles = $documents->diff($targetFiles);
        $this->assertCount(2, $targetFiles);
        $this->assertCount(2, $retainedFiles);
        $library = collect($this->getJson(route('workorders.pdfs', $order))->assertOk()->json('pdfs'))->keyBy('id');
        // Only the reply belongs in the WO library. Outgoing packages remain in Form 120.
        $this->assertCount(1, $library);
        $this->assertSame('Received Response', $library->sole()['working_folder']);
        $this->assertTrue($library->sole()['read_only']);
        foreach ($documents as $media) {
            $this->assertFileExists(app(\App\Services\EcDocumentLibrary::class)->filePath($media));
            $this->assertSame($media->getCustomProperty('direction') === 'received', $library->has($media->id));
        }

        $destroy = route('ec.register.revisions.destroy', [$first, $revision]);
        $confirmation = ['version' => $revision->fresh()->version, 'pdf_count' => 2];
        $this->deleteJson(route('ec.register.revisions.destroy', [$second, $revision]), $confirmation)->assertNotFound();
        $this->deleteJson($destroy, ['version' => 1, 'pdf_count' => 2])->assertConflict();
        $this->deleteJson($destroy, ['version' => $confirmation['version'], 'pdf_count' => 1])->assertConflict();
        $this->deleteJson($destroy, $confirmation)->assertOk()->assertDontSee('OEM-NEW-NUMBER')
            ->assertSee('Rev. 2')->assertSee('other-revision.pdf');
        $this->deleteJson($destroy, $confirmation)->assertOk();
        $this->assertSoftDeleted($revision);
        $event = $first->events()->where('action', 'Revision deleted')->sole();
        $this->assertEqualsCanonicalizing($targetFiles->modelKeys(), $event->details['media_ids']);
        foreach ($targetFiles as $media) {
            Storage::disk('private')->assertMissing($media->getPathRelativeToRoot());
            $this->assertDatabaseMissing('media', ['id' => $media->id]);
            $this->get(route('workorders.pdf.show', ['workorderId' => $order->id, 'mediaId' => $media->id]))->assertNotFound();
        }
        foreach ($retainedFiles as $media) {
            $this->assertFileExists(app(\App\Services\EcDocumentLibrary::class)->filePath($media));
            $this->assertDatabaseHas('media', ['id' => $media->id]);
        }
        $this->getJson(route('workorders.pdfs', $order))->assertOk()->assertJsonCount(0, 'pdfs');

        $this->assertSame($routeBefore, $tdr->tdrProcesses()->get()->map->getAttributes()->all());
        $this->assertSame($originalBefore, $first->fresh()->getAttributes());
        $this->assertSame($secondBefore, $second->fresh()->getAttributes());
        $html = $this->getJson(route('mains.quantum-ro-lines', $order))->assertOk()->json('html');
        $this->assertStringNotContainsString('Details for EC Rev. 1', $html);
        $this->assertStringContainsString('Details for EC Rev. 2 — Sent, awaiting reply', $html);
        $this->assertStringContainsString('ORIGINAL-A', $html);
        $this->assertStringContainsString('ORIGINAL-B', $html);

        $this->post($store, $data)->assertOk()->assertSee('data-count="1"', false);
        $draftToken = (string) Str::uuid();
        $this->post($store, ['creation_token' => $draftToken, 'preparation' => [$pdf('draft-preparation.pdf')]])->assertOk();
        $latest = $first->revisions()->where('number', 3)->sole();
        $draftFile = $first->revisionDocuments()->where('custom_properties->ec_register_revision_id', $latest->id)->sole();
        $deleteDraft = route('ec.register.revisions.destroy', [$first, $latest]);
        $this->deleteJson($deleteDraft, ['version' => 1, 'pdf_count' => 1])
            ->assertOk()->assertViewHas('nextNumber', 3);
        $this->assertSoftDeleted($latest);
        $this->assertDatabaseHas('ec_register_revisions', ['id' => $latest->id, 'number' => 3, 'number_released' => true, 'reserved_number' => null]);
        Storage::disk('private')->assertMissing($draftFile->getPathRelativeToRoot());
        $this->post($store, ['creation_token' => $draftToken])->assertOk()->assertSee('data-count="1"', false);
        $this->post($store, ['creation_token' => (string) Str::uuid()])->assertOk();
        $replacement = $first->revisions()->where('number', 3)->sole();
        $this->assertNotSame($latest->id, $replacement->id);
        $this->deleteJson($deleteDraft, ['version' => 1, 'pdf_count' => 1])->assertOk();
        $this->assertSame([2, 3], $first->revisions()->orderBy('number')->pluck('number')->all());

        foreach (['tdrs.specProcessForm', 'tdrs.specProcessFormEmp'] as $route) {
            $this->get(route($route, $order))->assertOk()->assertDontSee('OEM-NEW-NUMBER')->assertDontSee('EC-only revision notes');
        }
    }

    public function test_ec_revision_numbers_of_nonlatest_or_previously_sent_records_stay_reserved(): void
    {
        $this->actingAs($this->createUserWithRole('Admin', ['ec_access' => true]));
        $order = $this->createWorkorder();
        $part = $this->createComponent($order->unit->manual);
        $tdr = Tdr::create(['workorder_id' => $order->id, 'component_id' => $part->id]);
        $ec = ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC']);
        $spec = Process::create(['process_names_id' => $ec->id, 'process' => 'Revision history']);
        $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $tdr->id,
            'processes' => [['process_names_id' => $ec->id, 'processes' => [$spec->id]]]])->assertOk();
        $entry = EcRegisterEntry::query()->whereBelongsTo($order)->sole();
        $store = route('ec.register.revisions.store', $entry);

        $this->post($store, ['creation_token' => (string) Str::uuid()])->assertOk();
        $this->post($store, ['creation_token' => (string) Str::uuid(), 'sent_on' => '2026-12-18'])->assertOk();
        [$older, $previouslySent] = $entry->revisions()->orderBy('number')->get()->all();
        $this->deleteJson(route('ec.register.revisions.destroy', [$entry, $older]), ['version' => 1, 'pdf_count' => 0])
            ->assertOk()->assertViewHas('nextNumber', 3);
        $this->assertDatabaseHas('ec_register_revisions', ['id' => $older->id, 'reserved_number' => 1]);

        $this->patchJson(route('ec.register.revisions.update', [$entry, $previouslySent]), ['version' => 1, 'sent_on' => null])->assertOk();
        $this->deleteJson(route('ec.register.revisions.destroy', [$entry, $previouslySent]), ['version' => 2, 'pdf_count' => 0])
            ->assertOk()->assertViewHas('nextNumber', 3);
        $this->assertDatabaseHas('ec_register_revisions', ['id' => $previouslySent->id, 'reserved_number' => 2]);

        $this->post($store, ['creation_token' => (string) Str::uuid(), 'received_on' => '2026-12-19'])->assertOk();
        $received = $entry->revisions()->sole();
        $this->deleteJson(route('ec.register.revisions.destroy', [$entry, $received]), ['version' => 1, 'pdf_count' => 0])
            ->assertOk()->assertViewHas('nextNumber', 4);
        $this->assertDatabaseHas('ec_register_revisions', ['id' => $received->id, 'reserved_number' => 3]);
    }

    public function test_revisions_use_shared_approval_choices_without_overwriting_oem_numbers_or_the_parent(): void
    {
        $this->actingAs($this->createUserWithRole('Admin', ['ec_access' => true]));
        $order = $this->createWorkorder();
        $part = $this->createComponent($order->unit->manual);
        $tdr = Tdr::create(['workorder_id' => $order->id, 'component_id' => $part->id]);
        $ec = ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC']);
        $spec = Process::create(['process_names_id' => $ec->id, 'process' => 'OEM follow-up']);
        $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $tdr->id,
            'processes' => [['process_names_id' => $ec->id, 'processes' => [$spec->id]]]])->assertOk();
        $entry = EcRegisterEntry::query()->whereBelongsTo($order)->sole();
        $before = $entry->getAttributes();

        $presetsUrl = route('ec.register.approval-presets.update');
        $options = [['label' => 'Customer declined', 'action' => 'rejected'],
            ['label' => 'OEM accepted revision', 'action' => 'approved']];
        $this->patchJson($presetsUrl, ['revision' => 0, 'options' => $options])->assertOk()->assertJsonPath('revision', 1);
        $this->get(route('ec.register.index'))->assertOk()->assertSee('Customer declined');

        $store = route('ec.register.revisions.store', $entry);
        $values = ['creation_token' => (string) Str::uuid(), 'approval_number' => 'OEM-REV-17',
            'sent_on' => '2026-12-05', 'approval_choice' => 'Customer declined'];
        $this->postJson($store, $values + ['approval_choices_revision' => 0])->assertUnprocessable()
            ->assertJsonValidationErrors('approval_choice');
        $this->postJson($store, $values + ['approval_choices_revision' => 1])->assertOk()
            ->assertSee('data-ec-revision-approval-picker', false)->assertSee('Customer declined')->assertSee('OEM-REV-17');
        $revision = $entry->revisions()->sole();
        $this->assertSame($options[0], $revision->approval_choice);
        $this->assertSame('OEM-REV-17', $revision->approval_number);
        $this->assertNull($revision->received_on);
        $html = $this->getJson(route('mains.quantum-ro-lines', $order))->assertOk()->json('html');
        $this->assertStringContainsString('Customer declined', $html);

        $update = route('ec.register.revisions.update', [$entry, $revision]);
        $approved = ['version' => 1, 'approval_choice' => 'OEM accepted revision', 'approval_choices_revision' => 1];
        $this->patchJson($update, $approved)->assertUnprocessable()->assertJsonValidationErrors('received_on');
        $this->patchJson($update, $approved + ['received_on' => '2026-12-07'])->assertOk();
        $this->assertSame($options[1], $revision->fresh()->approval_choice);
        $this->patchJson($presetsUrl, ['revision' => 1, 'options' => [$options[0]]])->assertOk()->assertJsonPath('revision', 2);
        $this->patchJson($update, ['version' => 2, 'approval_number' => 'OEM-REV-18'])->assertOk()
            ->assertSee('OEM accepted revision')->assertSee('OEM-REV-18');
        $this->patchJson($update, ['version' => 3, 'clear_approval_choice' => true])->assertOk()
            ->assertDontSee('OEM accepted revision');
        $this->assertNull($revision->fresh()->approval_choice);
        $this->assertSame('OEM-REV-18', $revision->fresh()->approval_number);
        $this->assertSame($before, $entry->fresh()->getAttributes());
    }

    public function test_approval_presets_are_shared_editable_and_preserve_existing_record_values(): void
    {
        $actor = $this->createUserWithRole('Team Leader', ['ec_access' => true]);
        $other = $this->createUserWithRole('Team Leader', ['ec_access' => true]);
        $this->actingAs($actor);
        $record = EcRegisterEntry::create([
            'description' => 'Existing approval', 'type' => 'CONC', 'approval_number' => 'Denied by customer',
        ]);
        $url = route('ec.register.approval-presets.update');
        \App\Models\ProjectSetting::query()->create([
            'key' => 'ec.approval_presets', 'value' => ['revision' => 0, 'options' => ['Declined by customer']],
        ]);
        $this->get(route('ec.register.index'))->assertOk()->assertViewHas('approvalPresets', [
            'revision' => 0, 'options' => [['label' => 'Declined by customer', 'action' => 'rejected']],
        ])->assertSee('Denied by customer');
        $choices = [['label' => 'Pending operator response', 'action' => 'text'], ['label' => 'Waived', 'action' => 'not_required']];
        $this->patchJson($url, ['revision' => 0, 'options' => [$choices[0], $choices[1]]])
            ->assertOk()->assertExactJson(['revision' => 1, 'options' => $choices]);

        $this->flushSession();
        $this->actingAs($other);
        $this->get(route('ec.register.index'))->assertOk()->assertSee('Pending operator response');
        $this->get(route('ec.register.edit', $record))->assertOk()
            ->assertSee('data-ec-card-choice="Waived"', false)
            ->assertSee('Denied by customer');
        $numbered = EcRegisterEntry::create(['description' => 'OEM answer', 'type' => 'CONC', 'approval_number' => 'OEM-2525']);
        $this->patch(route('ec.register.update', $numbered), [
            'version' => $numbered->fresh()->version, 'description' => $numbered->description, 'type' => 'CONC', 'status' => 'draft',
            'approval_number' => 'OEM-2525', 'approval_choice' => 'Waived', 'approval_choices_revision' => 1,
        ])->assertRedirect(route('ec.register.edit', $numbered));
        $this->assertSame('not_required', $numbered->fresh()->status);
        $this->assertSame('OEM-2525', $numbered->fresh()->approval_number);
        $this->patchJson($url, ['revision' => 0, 'options' => ['Stale edit']])
            ->assertStatus(409)->assertJsonPath('current.options.0.label', 'Pending operator response');
        $this->patchJson($url, ['revision' => 1, 'options' => ['Submitted', 'submitted']])
            ->assertUnprocessable()->assertJsonValidationErrors('options.0.label');
        $this->patchJson($url, ['revision' => 1, 'options' => []])
            ->assertOk()->assertExactJson(['revision' => 2, 'options' => []]);
        $this->assertSame('Denied by customer', $record->fresh()->approval_number);

        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Team Leader'));
        $this->patchJson($url, ['revision' => 2, 'options' => ['Unauthorized edit']])->assertForbidden();
    }

    public function test_worksheet_keeps_reply_number_separate_from_the_decision_and_derives_status_from_dates(): void
    {
        $this->actingAs($this->createUserWithRole('Team Leader', ['ec_access' => true]));
        $entry = EcRegisterEntry::create(['description' => 'Concession for a cylinder']);
        $save = fn (array $fields) => $this->patchJson(route('ec.register.update', $entry),
            ['inline' => 1, 'version' => $entry->fresh()->version] + $fields);
        $select = fn (string $label, int $revision = 0) => ['approval_choice' => $label, 'approval_choices_revision' => $revision];

        $save(['sent_on' => '01/Dec/2026'])->assertOk()->assertJsonPath('row', fn ($html) => str_contains($html, 'Submitted'));
        $this->assertSame('sent', $entry->fresh()->status);
        $this->assertNull($entry->fresh()->approval_number);

        $save(['approval_number' => 'Letter EC-1234'])->assertOk();
        $this->assertSame('sent', $entry->fresh()->status);
        $save(['issue_date' => '02/Dec/2026'])->assertOk();
        $this->assertSame('approved', $entry->fresh()->status);
        $this->assertNull($entry->fresh()->approval_choice);

        $save($select('Denied by customer') + ['approval_number' => 'Customer letter EC-2345'])
            ->assertOk()->assertJsonPath('row', fn ($html) => str_contains($html, 'Denied by customer') && str_contains($html, 'Customer letter EC-2345'));
        $this->assertSame('rejected', $entry->fresh()->status);
        $this->assertSame('Customer letter EC-2345', $entry->fresh()->approval_number);
        $this->assertSame('Denied by customer', $entry->fresh()->approval_choice['label']);
        $save(['approval_number' => 'Customer letter EC-2346', 'issue_date' => '03/Dec/2026'])->assertOk();
        $this->assertSame('rejected', $entry->fresh()->status);
        $this->assertSame('Customer letter EC-2346', $entry->fresh()->approval_number);

        $renamed = [['label' => 'Customer declined', 'action' => 'rejected'], ['label' => 'Approval waived', 'action' => 'not_required']];
        $this->patchJson(route('ec.register.approval-presets.update'), ['revision' => 0, 'options' => $renamed])->assertOk();
        $save($select('Denied by customer'))->assertUnprocessable();
        $this->assertSame('Denied by customer', $entry->fresh()->approval_choice['label']);
        $save($select('Customer declined', 1))->assertOk();
        $this->getJson(route('ec.register.index', ['text' => ['H' => 'Customer declined']]))->assertOk()->assertJsonPath('total', 1);
        $save($select('Approval waived', 1))->assertOk();
        $this->assertTrue($entry->fresh()->approvalNotRequired());
        $this->assertSame('Customer letter EC-2346', $entry->fresh()->approval_number);
        $this->assertSame('not_required', $entry->fresh()->status);
    }

    public function test_clearing_sent_date_removes_submitted_and_returns_an_unanswered_record_to_draft(): void
    {
        $this->actingAs($this->createUserWithRole('Team Leader', ['ec_access' => true]));
        $entry = EcRegisterEntry::create(['description' => 'Concession awaiting reply', 'approval_number' => 'Letter EC-123']);
        $save = fn (EcRegisterEntry $record, array $fields) => $this->patchJson(route('ec.register.update', $record),
            ['inline' => 1, 'version' => $record->fresh()->version] + $fields);

        $save($entry, ['sent_on' => '01/Dec/2026'])->assertOk()->assertJsonPath('row', fn ($html) => str_contains($html, 'Submitted'));
        $save($entry, ['sent_on' => ''])->assertOk()->assertJsonPath('row', fn ($html) => !str_contains($html, 'Submitted'));
        $this->assertSame('draft', $entry->fresh()->status);
        $this->assertNull($entry->fresh()->approval_choice);
        $this->assertNull($entry->fresh()->sent_on);
        $this->assertSame('Letter EC-123', $entry->fresh()->approval_number);

        $legacy = EcRegisterEntry::create(['description' => 'Imported submission', 'approval_number' => 'Submitted', 'sent_on' => '2026-12-01']);
        $save($legacy, ['sent_on' => ''])->assertOk();
        $this->assertSame('Submitted', $legacy->fresh()->approval_number);
        $this->assertSame('sent', $legacy->fresh()->status);

        foreach (['approved', 'rejected', 'not_required'] as $status) {
            $closed = EcRegisterEntry::create(['description' => 'Concession decided', 'status' => $status,
                'sent_on' => '2026-12-01', 'issue_date' => '2026-12-02', 'approval_number' => 'Letter EC-456']);
            $save($closed, ['sent_on' => ''])->assertOk();
            $this->assertSame($status, $closed->fresh()->status);
        }
    }

    public function test_manual_submitted_survives_a_blank_sent_date_and_both_screens_share_the_date(): void
    {
        $this->actingAs($this->createUserWithRole('Team Leader', ['ec_access' => true]));
        $entry = EcRegisterEntry::create(['description' => 'Manual submission']);
        $save = fn (EcRegisterEntry $record, array $fields) => $this->patchJson(route('ec.register.update', $record),
            ['inline' => 1, 'version' => $record->fresh()->version] + $fields);

        $save($entry, ['approval_choice' => 'Submitted', 'approval_choices_revision' => 0])->assertOk();
        $this->assertSame('sent', $entry->fresh()->status);
        $this->assertNull($entry->fresh()->sent_on);
        $save($entry, ['sent_on' => '01/Dec/2026'])->assertOk();
        $edit = route('ec.register.edit', $entry);
        $this->get($edit)->assertOk()->assertSee('value="01/Dec/2026"', false);
        $this->patch(route('ec.register.update', $entry), [
            'version' => $entry->fresh()->version, 'type' => 'CONC', 'description' => $entry->description,
            'status' => 'sent', 'sent_on' => '03/Dec/2026',
        ])->assertRedirect($edit);
        $this->getJson(route('ec.register.index', ['q' => $entry->description]))->assertOk()
            ->assertJsonPath('rows.CONC', fn ($html) => str_contains($html, '03/Dec/2026'));
        $save($entry, ['sent_on' => ''])->assertOk()->assertJsonPath('row', fn ($html) => str_contains($html, 'Submitted'));
        $this->assertSame('sent', $entry->fresh()->status);
        $this->assertNull($entry->fresh()->sent_on);

        $typed = EcRegisterEntry::create(['description' => 'Typed submission']);
        $save($typed, ['approval_number' => 'Submitted'])->assertOk();
        $this->assertSame('sent', $typed->fresh()->status);
        $this->assertSame('Submitted', $typed->fresh()->approval_number);
        $this->assertNull($typed->fresh()->sent_on);

        $previous = EcRegisterEntry::create(['description' => 'Earlier automatic submission', 'status' => 'sent',
            'sent_on' => '2026-12-01', 'approval_choice' => ['label' => 'Submitted', 'action' => 'sent']]);
        $previous->recordEvent('Updated', ['after' => $previous->only(['approval_choice', 'sent_on', 'status'])]);
        $save($previous, ['sent_on' => ''])->assertOk();
        $this->assertSame('draft', $previous->fresh()->status);
        $this->assertNull($previous->fresh()->approval_choice);
    }

    public function test_card_clear_keeps_the_number_and_does_not_bypass_refusal_history(): void
    {
        $this->actingAs($this->createUserWithRole('Team Leader', ['ec_access' => true]));
        $entry = EcRegisterEntry::create(['description' => 'EC decision', 'type' => 'CONC',
            'approval_number' => 'EC-12345', 'status' => 'not_required',
            'approval_choice' => ['label' => 'Not required', 'action' => 'not_required']]);
        $url = route('ec.register.update', $entry);
        $clear = fn () => $this->patchJson($url, ['version' => $entry->fresh()->version, 'inline' => 1,
            'clear_approval_choice' => true]);
        $this->get(route('ec.register.edit', $entry))->assertOk()->assertSee('data-ec-clear-choice', false);
        $clear()->assertOk();
        $this->assertSame('draft', $entry->refresh()->status);
        $this->assertNull($entry->approval_choice);
        $this->assertSame('EC-12345', $entry->approval_number);
        $this->patchJson($url, ['version' => $entry->version, 'inline' => 1,
            'approval_choice' => 'Submitted', 'approval_choices_revision' => 0])->assertOk();
        $clear()->assertOk();
        $this->assertSame('draft', $entry->refresh()->status);
        $this->assertNull($entry->approval_choice);
        $this->patchJson($url, ['version' => $entry->version, 'inline' => 1,
            'approval_choice' => 'Denied by customer', 'approval_choices_revision' => 0])->assertOk();
        $clear()->assertUnprocessable()->assertJsonValidationErrors('approval_choice');
        $this->assertSame('rejected', $entry->refresh()->status);
        $this->patch($url, ['version' => $entry->version, 'description' => $entry->description,
            'type' => 'CONC', 'status' => 'rejected', 'clear_approval_rejection' => '1',
            'approval_number' => 'EC-12345'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('draft', $entry->refresh()->status);
        $this->assertSame('EC-12345', $entry->approval_number);
    }

    public function test_clearing_a_selected_rejection_restores_the_previous_status_and_preserves_correspondence(): void
    {
        $this->actingAs($this->createUserWithRole('Team Leader', ['ec_access' => true]));
        $save = fn (EcRegisterEntry $entry, array $fields) => $this->patchJson(route('ec.register.update', $entry),
            ['inline' => 1, 'version' => $entry->fresh()->version] + $fields);
        $select = fn (string $label) => ['approval_choice' => $label, 'approval_choices_revision' => 0];
        $clear = ['clear_approval_rejection' => true];

        $sent = EcRegisterEntry::create(['description' => 'Sent concession']);
        $save($sent, ['sent_on' => '01/Dec/2026'])->assertOk();
        $save($sent, $select('Denied by OEM') + ['approval_number' => 'Letter EC-123', 'issue_date' => '02/Dec/2026'])->assertOk();
        $save($sent, $select('Denied by customer'))->assertOk();
        $save($sent, $clear)->assertOk()->assertJsonPath('row', fn ($html) => str_contains($html, 'Submitted') && !str_contains($html, 'Denied'));
        $this->assertSame('sent', $sent->fresh()->status);
        $this->assertSame('Submitted', $sent->fresh()->approval_choice['label']);
        $this->assertSame('Letter EC-123', $sent->fresh()->approval_number);
        $this->assertSame('2026-12-01', $sent->fresh()->sent_on->toDateString());
        $this->assertSame('2026-12-02', $sent->fresh()->issue_date->toDateString());
        $save($sent, $clear)->assertUnprocessable();

        $draft = EcRegisterEntry::create(['description' => 'Draft concession']);
        $save($draft, $select('Denied by OEM') + ['approval_number' => 'Wrong line'])->assertOk();
        $save($draft, $clear + ['approval_number' => ''])->assertOk();
        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertNull($draft->fresh()->approval_number);
        $this->assertNull($draft->fresh()->approval_choice);

        $legacy = EcRegisterEntry::create(['description' => 'Legacy refusal', 'status' => 'rejected',
            'approval_number' => 'Denied', 'sent_on' => '2026-12-01']);
        $save($legacy, $clear)->assertOk();
        $this->assertSame('sent', $legacy->fresh()->status);
        $this->assertNull($legacy->fresh()->approval_number);
    }

    public function test_record_activity_starts_with_two_events_and_keeps_the_earlier_history_available(): void
    {
        $user = $this->createUserWithRole('Admin', ['ec_access' => true]);
        $this->actingAs($user);
        $entry = EcRegisterEntry::create(['description' => 'EC activity']);
        for ($event = 1; $event <= 27; $event++) {
            $entry->recordEvent('Activity '.$event, ['notes' => 'Change '.$event], $user);
        }
        $entry->recordEvent('Updated', ['notes' => 'Color import trace'], null, 'Form #120 colors import');

        $response = $this->get(route('ec.register.edit', $entry))->assertOk()->assertDontSee('Color import trace');
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $activity = '//details[@aria-label="EC activity"]';
        $recent = $activity.'/div/ol/li';
        $older = '//details[@class="ec-history-more"]';

        $this->assertSame(1, $xpath->query($activity.'[not(@open)]')->length);
        $this->assertSame(2, $xpath->query($recent)->length);
        $this->assertSame('Activity 27', $xpath->evaluate('string(('.$recent.')[1]//strong)'));
        $this->assertSame('Activity 26', $xpath->evaluate('string(('.$recent.')[2]//strong)'));
        $this->assertSame($user->name, $xpath->evaluate('string(('.$recent.')[1]//span[@class="ec-history-actor"])'));
        $this->assertSame(2, $xpath->query($recent.'//span[@class="ec-history-line"]/time[@datetime]')->length);
        $this->assertSame(1, $xpath->query($older.'[not(@open)]')->length);
        $this->assertSame(25, $xpath->query($older.'/ol/li')->length);
        $this->assertSame('Activity 1', $xpath->evaluate('string('.$older.'/ol/li[last()]//strong)'));

        $new = EcRegisterEntry::create(['description' => 'New EC record']);
        $new->recordEvent('Created', [], $user);
        $this->get(route('ec.register.edit', $new))->assertOk()->assertDontSee('Show all activity');

        foreach (['Manager', 'Team Leader'] as $role) {
            $this->flushSession();
            $this->actingAs($this->createUserWithRole($role, ['ec_access' => true]));
            foreach ([null, 1] as $window) {
                $this->get(route('ec.register.edit', ['entry' => $entry, 'card_window' => $window]))
                    ->assertOk()->assertSee('Submission and result')
                    ->assertDontSee('aria-label="EC activity"', false)->assertDontSee('Activity 27');
            }
        }
        $this->assertSame(28, $entry->events()->count());
    }

    public function test_machining_ec_lifecycle_is_shared_per_workorder_and_retains_its_documents(): void
    {
        Storage::fake('private');
        $actor = $this->createUserWithRole('Admin', ['ec_access' => true]);
        $this->actingAs($actor);
        $order = $this->createWorkorder(['user_id' => $actor->id]);
        $otherOrder = $this->createWorkorder();
        $name = ProcessName::firstOrCreate(['name' => 'Machining (EC)'], [
            'process_sheet_name' => 'MACHINING', 'form_number' => 'QA',
        ]);
        $specification = Process::create(['process_names_id' => $name->id, 'process' => 'Machining to concession']);
        $first = Tdr::create(['workorder_id' => $order->id, 'component_id' => $this->createComponent($order->unit->manual)->id]);
        $second = Tdr::create(['workorder_id' => $order->id, 'component_id' => $this->createComponent($order->unit->manual)->id]);
        $first->forceFill(['standalone_ec_workflow' => false])->save();
        $second->forceFill(['standalone_ec_workflow' => false])->save();
        // Deliver the commit callbacks while retaining the outer test rollback.
        $flushCallbacks = fn () => app('db.transactions')->commit(DB::connection()->getName());
        $store = function (Tdr $tdr) use ($name, $specification, $flushCallbacks): TdrProcess {
            $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $tdr->id, 'processes' => [[
                'process_names_id' => $name->id, 'processes' => [$specification->id], 'ec' => true,
            ]]])->assertOk();
            $flushCallbacks();

            return $tdr->tdrProcesses()->where('process_names_id', $name->id)->sole();
        };
        $firstProcess = $store($first);
        $secondProcess = $store($second);
        $rows = EcRegisterEntry::query()->whereBelongsTo($order);
        $entry = $rows->sole();
        $this->assertSame($first->component->part_number, $entry->affected_part_number);
        $this->assertNull($entry->tdr_process_id);
        $this->assertSame($actor->id, $entry->events()->sole()->user_id);
        $this->patchJson(route('ec.register.update', $entry), [
            'inline' => 1, 'version' => $entry->version, 'workorder_number' => (string) $otherOrder->number,
        ])->assertUnprocessable()->assertJsonValidationErrors('workorder_number');

        $this->patchJson(route('ec.register.update', $entry), [
            'inline' => 1, 'version' => $entry->version, 'sent_on' => '2026-12-08',
            'issue_date' => '2026-12-09', 'approval_number' => 'EC-QA-5',
        ])->assertOk();
        foreach (['place-1.pdf', 'place-2.pdf'] as $filename) {
            $this->postJson(route('ec.register.upload', $entry), [
                'direction' => 'received',
                'pdf' => UploadedFile::fake()->createWithContent($filename, "%PDF-1.4\n% $filename\n"),
            ])->assertOk();
        }

        $remove = function (TdrProcess $process) use ($flushCallbacks): void {
            $companionIds = $process->tdr->tdrProcesses()
                ->whereHas('processName', fn ($query) => $query->whereIdentityName('EC'))->pluck('id')->all();
            $this->deleteJson(route('tdr-processes.destroy-selected', $process->tdrs_id), [
                'rows' => array_map(fn ($id) => ['tdr_process_id' => $id], [$process->id, ...$companionIds]),
            ])->assertNoContent();
            $flushCallbacks();
        };
        $remove($firstProcess);
        $this->assertNotSoftDeleted($entry);
        $remove($secondProcess);
        $this->assertSoftDeleted($entry);
        $this->assertSame(0, $rows->count());
        $this->assertSame(2, $entry->documents()->count());

        // A newly entered row can reuse a number released by the soft deletion.
        $manual = EcRegisterEntry::create(['workorder_id' => $otherOrder->id, 'description' => 'Manual concession', 'form_line' => $entry->form_line]);
        $newProcess = $store($first);
        $restored = $rows->sole();
        $this->assertSame($entry->id, $restored->id);
        $this->assertNotSame($manual->form_line, $restored->form_line);
        $this->assertSame('2026-12-09', $restored->issue_date->toDateString());
        $this->assertSame(2, $restored->documents()->count());
        $this->getJson(route('workorders.pdfs', $order))->assertOk()->assertJsonCount(2, 'pdfs');
        $this->assertSame(['Deleted', 'Restored'], $restored->events()->whereIn('action', ['Deleted', 'Restored'])
            ->oldest('id')->pluck('action')->all());

        // An independent register row survives the last process removal.
        $independent = EcRegisterEntry::create(['workorder_id' => $order->id, 'description' => 'Independent concession']);
        $remove($newProcess);
        $this->assertSoftDeleted($restored);
        $this->assertSame($independent->id, $rows->sole()->id);
        $store($first);
        $this->assertSame($independent->id, $rows->sole()->id);
    }

    public function test_adding_standalone_ec_creates_a_draft_for_each_process_without_replacing_machining_ec(): void
    {
        $actor = $this->createUserWithRole('Admin', ['ec_access' => true]);
        $this->actingAs($actor);
        $order = $this->createWorkorder(['user_id' => $actor->id]);
        $part = $this->createComponent($order->unit->manual);
        $tdr = Tdr::create(['workorder_id' => $order->id, 'component_id' => $part->id]);
        $ec = ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC', 'form_number' => 'EC']);
        $spec = Process::create(['process_names_id' => $ec->id, 'process' => 'Concession request']);
        $standalone = ['process_names_id' => $ec->id, 'processes' => [$spec->id]];
        $entries = EcRegisterEntry::query()->whereBelongsTo($order);
        $url = route('tdr-processes.store');

        $this->assertTrue($tdr->fresh()->usesStandaloneEc());
        $plain = ProcessName::whereIdentityName('Machining')->firstOrFail();
        $machining = ProcessName::firstOrCreate(['name' => 'Machining (EC)'], [
            'process_sheet_name' => 'MACHINING', 'form_number' => 'QA',
        ]);
        $machiningSpec = Process::create(['process_names_id' => $machining->id, 'process' => 'Machining to concession']);
        \App\Models\ManualProcess::create(['manual_id' => $part->manual_id, 'processes_id' => $machiningSpec->id]);
        $this->get(route('tdr-processes.createProcesses', $tdr))->assertOk()
            ->assertViewHas('processNames', fn ($names) => $names->firstWhere('id', $plain->id)?->name === 'Machining'
                && !$names->contains('id', $machining->id))
            ->assertDontSee('id="add-ec-only"', false);
        $this->get(route('tdr-processes.processesBody', $tdr))->assertOk()
            ->assertViewHas('processNames', fn ($names) => $names->firstWhere('id', $plain->id)?->name === 'Machining'
                && !$names->contains('id', $machining->id));
        $this->getJson(route('processes.getProcesses', [
            'processNameId' => $plain->id, 'manualId' => $part->manual_id, 'tdrId' => $tdr->id,
        ]))->assertOk()->assertJsonFragment(['id' => $machiningSpec->id]);
        $this->postJson($url, ['tdrs_id' => $tdr->id, 'processes' => [[
            'process_names_id' => $machining->id, 'processes' => [$machiningSpec->id],
        ]]])->assertUnprocessable();

        $this->postJson($url, ['tdrs_id' => $tdr->id, 'processes' => [
            $standalone, ['process_names_id' => $ec->id, 'processes' => []],
        ]])->assertUnprocessable();
        $this->assertSame(0, $entries->count());
        $this->assertSame(0, $tdr->tdrProcesses()->count());

        $ril = ProcessName::whereIdentityName('RIL')->first()
            ?? ProcessName::create(['name' => 'RIL', 'process_sheet_name' => 'RIL']);
        $rilSpec = Process::create(['process_names_id' => $ril->id, 'process' => 'RIL without automatic concession']);
        $this->postJson($url, ['tdrs_id' => $tdr->id, 'processes' => [
            ['process_names_id' => $plain->id, 'processes' => [$machiningSpec->id], 'ec' => true],
            ['process_names_id' => $ril->id, 'processes' => [$rilSpec->id], 'ec' => true],
        ]])->assertOk();
        $this->assertSame(2, $tdr->tdrProcesses()->count());
        $this->assertSame(0, $tdr->tdrProcesses()->where('ec', true)->count());
        $this->assertSame(0, $entries->count());

        $this->postJson($url, ['tdrs_id' => $tdr->id, 'processes' => [$standalone, $standalone]])->assertOk();
        $sources = $tdr->tdrProcesses()->where('standalone_ec_only', true)->orderBy('id')->pluck('id');
        $drafts = $entries->orderBy('id')->get();
        $this->assertCount(2, $drafts);
        $this->assertSame($sources->all(), $drafts->pluck('tdr_process_id')->all());
        $this->assertCount(2, $drafts->pluck('form_line')->unique());
        foreach ($drafts as $draft) {
            $this->assertSame('CONC', $draft->type);
            $this->assertSame('draft', $draft->status);
            $this->assertSame('W '.$order->number, $draft->workorder_number);
            $this->assertSame($part->part_number, $draft->affected_part_number);
            $this->assertSame($order->unit->part_number, $draft->assembly_part_number);
            $this->assertSame($actor->id, $draft->events()->sole()->user_id);
        }

        $legacy = Tdr::create(['workorder_id' => $order->id, 'component_id' => $part->id]);
        $legacy->forceFill(['standalone_ec_workflow' => false])->save();
        $this->postJson($url, ['tdrs_id' => $legacy->id, 'processes' => [[
            'process_names_id' => $machining->id, 'processes' => [$machiningSpec->id],
        ]]])->assertOk();
        app('db.transactions')->commit(DB::connection()->getName());

        $this->assertSame(3, $entries->count());
        $this->assertNull((clone $entries)->managedByMachining()->sole()->tdr_process_id);
        $this->assertSame($sources->all(), (clone $entries)->whereNotNull('tdr_process_id')->pluck('tdr_process_id')->all());
    }

    public function test_machining_repair_request_can_be_cancelled_and_restored_with_its_card(): void
    {
        Storage::fake('private');
        $technician = $this->createUserWithRole('Technician', ['ec_access' => true]);
        $manager = $this->createUserWithRole('Manager', ['ec_access' => true]);
        $this->actingAs($technician);
        $order = $this->createWorkorder(['user_id' => $technician->id]);
        $part = $this->createComponent($order->unit->manual);
        $tdr = Tdr::create(['workorder_id' => $order->id, 'component_id' => $part->id, 'serial_number' => 'ROD/EC-1']);
        $machiningName = ProcessName::whereIdentityName('Machining')->firstOrFail();
        ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC', 'form_number' => 'EC']);
        $first = Process::create(['process_names_id' => $machiningName->id, 'process' => 'Surface A']);
        $second = Process::create(['process_names_id' => $machiningName->id, 'process' => 'Surface B']);
        $machining = $tdr->tdrProcesses()->create(['process_names_id' => $machiningName->id,
            'processes' => [$first->id, $second->id], 'sort_order' => 1,
            'specification_descriptions' => [$first->id => 'Blend stop bore', $second->id => 'Measure bushing seat']]);
        $ril = ProcessName::firstOrCreate(['name' => 'RIL'], ['process_sheet_name' => 'RIL']);
        $following = $tdr->tdrProcesses()->create(['process_names_id' => $ril->id, 'sort_order' => 2]);
        $edit = fn (array $requests) => $this->putJson(route('tdr-processes.update', $machining), [
            'tdrs_id' => $tdr->id, 'edit_ec_requests' => true, 'ec_request_specs' => $requests,
            'processes' => [['process_names_id' => $machiningName->id, 'process' => [$first->id, $second->id]]],
        ]);
        $body = route('tdr-processes.processesBody', $tdr);
        $editor = route('tdr-processes.editForm', $machining);
        $this->get($editor)->assertOk()->assertSee('data-ec-repair-fields', false);
        $edit([$second->id])->assertOk();
        $edit([$second->id])->assertOk();
        $ec = $machining->machiningEcRequests()->sole();
        $card = $ec->ecRegisterEntry()->sole();
        $originalSec = $card->form_line;
        $this->assertSame($second->id, $ec->ec_source_specification_id);
        $this->assertSame("Machining repair: Surface B\nMeasure bushing seat", $ec->description);
        $this->get(route('ec.register.edit', $card))->assertOk()
            ->assertSeeInOrder(['Related Repair / Process', 'Surface B · Measure bushing seat', 'Total EC Fee (USD)']);
        $this->assertSame('ROD/EC-1', $card->affected_serial_number);
        $this->assertSame([$machining->id, $ec->id, $following->id], $tdr->tdrProcesses()->pluck('id')->all());
        $this->get($body)->assertOk()->assertSee('•')->assertSee('Surface B (EC)')->assertDontSee('Surface A (EC)')
            ->assertSee('Machining repair: Surface B');
        $this->deleteJson(route('tdr-processes.destroy-selected', $tdr), ['rows' => [['tdr_process_id' => $ec->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors('rows');

        $edit([])->assertOk();
        $this->assertDatabaseMissing('tdr_processes', ['id' => $ec->id]);
        $this->assertSoftDeleted($card);
        $this->get($body)->assertOk()->assertDontSee('Surface B (EC)');
        $card->refresh();
        $restore = fn () => $this->postJson(route('ec.check.apply'), ['actions' => [[
            'action' => 'restore', 'entry_id' => $card->id, 'version' => $card->version,
        ]]]);
        $restore()->assertForbidden();
        $this->flushSession()->actingAs($manager);
        $this->get(route('ec.check.index'))->assertOk()->assertSee('Restore EC and TDR process')->assertSee('Machining repair · Surface B');
        $restore()->assertRedirect();
        $restored = $machining->machiningEcRequests()->sole();
        $this->assertNotSame($ec->id, $restored->id);
        $this->assertSame($ec->description, $restored->description);
        $this->assertSame($card->id, $restored->ecRegisterEntry()->sole()->id);
        $this->assertSame($originalSec, $card->refresh()->form_line);
        $this->assertSame([$machining->id, $restored->id, $following->id], $tdr->tdrProcesses()->pluck('id')->all());
        $this->get($body)->assertOk()->assertSee('Surface B (EC)');

        $this->postJson(route('ec.register.upload', $card), ['direction' => 'preparation',
            'pdf' => UploadedFile::fake()->createWithContent('dimensions.pdf', "%PDF-1.4\n% dimensions\n"),
        ])->assertOk();
        $this->flushSession()->actingAs($technician);
        $this->get($editor)->assertOk()->assertSee('"locked":true', false)->assertDontSee('Sec '.$originalSec);
        $edit([])->assertUnprocessable()->assertJsonPath('message', 'To change this EC request, contact a manager or administrator.');
        $this->assertDatabaseHas('tdr_processes', ['id' => $restored->id]);
        $this->flushSession()->actingAs($manager);
        $this->deleteJson(route('ec.register.destroy', $card), ['version' => $card->refresh()->version, 'remove_process' => true])->assertNoContent();
        $this->assertSoftDeleted($card);
        $card->refresh();
        $restore()->assertRedirect();
        $this->assertSame($card->id, $machining->machiningEcRequests()->sole()->ecRegisterEntry()->sole()->id);
        $this->assertSame(1, $card->documents()->count());
        $this->get($body)->assertOk()->assertSee('Surface B (EC)');
    }

    public function test_standalone_ec_is_removed_from_the_correct_screen_and_preserves_its_documents(): void
    {
        Storage::fake('private');
        $technician = $this->createUserWithRole('Technician', ['ec_access' => true]);
        $manager = $this->createUserWithRole('Manager', ['ec_access' => true]);
        $this->actingAs($technician);
        $order = $this->createWorkorder(['user_id' => $technician->id]);
        $part = $this->createComponent($order->unit->manual);
        $tdr = Tdr::create(['workorder_id' => $order->id, 'component_id' => $part->id, 'serial_number' => 'ROD/01']);
        $ec = ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC', 'form_number' => 'EC']);
        $spec = Process::create(['process_names_id' => $ec->id, 'process' => 'Concession request']);
        $standalone = ['process_names_id' => $ec->id, 'processes' => [$spec->id]];
        $machining = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => ProcessName::whereIdentityName('Machining')->firstOrFail()->id]);

        $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $tdr->id, 'processes' => array_fill(0, 3, $standalone)])->assertOk();
        [$empty, $prepared, $sent] = EcRegisterEntry::query()->whereBelongsTo($order)->orderBy('id')->get()->all();
        $emptyProcess = $empty->tdr_process_id;
        $preparedProcess = $prepared->tdr_process_id;
        $sentProcess = $sent->tdr_process_id;
        $deleteProcess = route('tdr-processes.destroy-selected', $tdr);
        $selection = static fn (int ...$ids) => ['rows' => array_map(fn ($id) => ['tdr_process_id' => $id, 'specification_id' => null], $ids)];

        $this->postJson(route('ec.register.upload', $prepared), ['direction' => 'preparation',
            'pdf' => UploadedFile::fake()->createWithContent('measurements.pdf', "%PDF-1.4\n% measurements\n"),
        ])->assertOk();
        $prepared->refresh();
        $document = $prepared->documents()->sole();
        $this->postJson(route('ec.register.store'), ['type' => 'CONC', 'status' => 'draft', 'description' => 'Unrelated manual entry',
            'workorder_number' => (string) $order->number])->assertRedirect();

        $this->deleteJson($deleteProcess, $selection($emptyProcess, $preparedProcess))
            ->assertUnprocessable()->assertJsonValidationErrors('rows');
        $this->deleteJson(route('tdrs.destroy', $tdr))->assertUnprocessable()->assertJsonValidationErrors('rows');
        $this->assertDatabaseHas('tdr_processes', ['id' => $emptyProcess]);
        $this->assertFalse($empty->fresh()->trashed());
        $this->deleteJson($deleteProcess, $selection($emptyProcess))->assertNoContent();
        $this->assertDatabaseMissing('tdr_processes', ['id' => $emptyProcess]);
        $this->assertSoftDeleted($empty);
        $this->assertSame($emptyProcess, $empty->fresh()->latestDeletion->details['tdr_process_id']);

        $payload = ['version' => $prepared->version, 'remove_process' => true];
        $url = route('ec.register.destroy', $prepared);
        $this->deleteJson($url, $payload)->assertForbidden();
        $this->flushSession()->actingAs($manager)->deleteJson($url, ['version' => $prepared->version])
            ->assertUnprocessable()->assertJsonValidationErrors('entry');
        $this->assertDatabaseHas('tdr_processes', ['id' => $preparedProcess]);
        $this->get(route('ec.register.index'))->assertOk()->assertViewHas('worksheetRows',
            fn ($rows) => $rows->firstWhere('id', (string) $prepared->id)['removesStandaloneProcess']);

        $this->deleteJson($url, $payload)->assertNoContent();
        $this->assertSoftDeleted($prepared);
        $this->assertDatabaseMissing('tdr_processes', ['id' => $preparedProcess]);
        $this->assertDatabaseHas('tdr_processes', ['id' => $machining->id]);
        $this->assertDatabaseHas('tdr_processes', ['id' => $sentProcess]);
        $this->assertSame($document->id, $prepared->fresh()->documents()->sole()->id);
        Storage::disk('private')->assertExists($document->getPathRelativeToRoot());
        $this->assertDatabaseHas('ec_register_entries', ['description' => 'Unrelated manual entry', 'deleted_at' => null]);

        $sent->recordEvent('Updated', ['after' => ['sent_on' => '2026-12-20', 'status' => 'sent']], $manager);
        $this->deleteJson(route('ec.register.destroy', $sent), ['version' => $sent->version, 'remove_process' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('entry');
        $this->assertDatabaseHas('tdr_processes', ['id' => $sentProcess]);
        $this->assertFalse($sent->fresh()->trashed());
    }

    public function test_main_ec_shows_register_dates_with_per_field_audit_and_worksheet_links_to_main(): void
    {
        $actor = $this->createUserWithRole('Admin', ['name' => 'Sent Editor', 'ec_access' => true]);
        $other = $this->createUserWithRole('Admin', ['name' => 'Issue Editor', 'ec_access' => true]);
        $order = $this->createWorkorder(['user_id' => $actor->id]);
        $component = $this->createComponent($order->unit->manual);
        $part = Tdr::create(['workorder_id' => $order->id, 'component_id' => $component->id]);
        $processName = ProcessName::firstOrCreate(['name' => 'EC'], [
            'process_sheet_name' => 'EC', 'form_number' => 'EC', 'show_in_process_picker' => false,
        ]);
        $process = TdrProcess::create(['tdrs_id' => $part->id, 'process_names_id' => $processName->id,
            'date_start' => '2020-01-01', 'date_finish' => '2020-01-02']);
        $entry = EcRegisterEntry::create(['workorder_id' => $order->id, 'tdr_process_id' => $process->id,
            'workorder_number' => 'W '.$order->number, 'description' => 'EC Main QA', 'version' => 1]);

        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(9, 5), function () use ($actor, $entry): void {
            $this->actingAs($actor)->patchJson(route('ec.register.update', $entry), [
                'inline' => 1, 'version' => 1, 'sent_on' => '2026-12-07',
            ])->assertOk();
        });
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(11, 40), function () use ($other, $entry): void {
            $this->flushSession();
            $this->actingAs($other)->patchJson(route('ec.register.update', $entry), [
                'inline' => 1, 'version' => 2, 'issue_date' => '2026-12-08',
            ])->assertOk();
        });
        $this->flushSession();
        $this->actingAs($actor)->withSession(['auth.version' => (int) $actor->auth_version,
            'password_hash_web' => $actor->getAuthPassword()]);
        $response = $this->get(route('mains.show', $order))->assertOk()
            ->assertSee('data-main-ec-process="'.$process->id.'"', false);
        $page = new \DOMDocument;
        $page->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($page);
        $row = '//*[@data-main-ec-process="'.$process->id.'"]';
        $this->assertSame('07/Dec/2026', trim($xpath->evaluate('string('.$row.'//*[@data-main-ec-date="sent_on"])')));
        $this->assertSame('08/Dec/2026', trim($xpath->evaluate('string('.$row.'//*[@data-main-ec-date="issue_date"])')));
        $this->assertSame('Sent Editor · 10/Dec/2026 09:05', $xpath->evaluate('string('.$row.'//*[@data-main-ec-date="sent_on"]//span/@title)'));
        $this->assertSame('Issue Editor · 10/Dec/2026 11:40', $xpath->evaluate('string('.$row.'//*[@data-main-ec-date="issue_date"]//span/@title)'));
        $this->assertSame(0, $xpath->query($row.'//input|'.$row.'//form')->length);
        $this->getJson(route('ec.register.index', ['q' => $order->number]))->assertOk()
            ->assertJson(fn ($json) => $json->where('rows.CONC', fn ($html) =>
                str_contains($html, 'data-ec-workorder-link href="'.route('mains.show', $order).'"'))->etc());
    }

    public function test_ec_register_requires_the_existing_personal_permission(): void
    {
        $this->actingAs($this->createUserWithRole('Technician'));
        $this->get(route('ec.register.index'))->assertForbidden();
        $this->postJson(route('ec.register.store'))->assertForbidden();
        $this->deleteJson(route('ec.register.destroy', 1), ['version' => 1])->assertForbidden();
        $this->patchJson(route('ec.register.documents.category', [1, 1]), ['direction' => 'send'])->assertForbidden();
        $this->deleteJson(route('ec.register.documents.destroy', [1, 1]))->assertForbidden();
        $this->deleteJson(route('ec.register.revisions.documents.destroy', [1, 1, 1]), ['version' => 1])->assertForbidden();
        $this->get(route('ec.register.export'))->assertForbidden();
        $this->getJson(route('ec.register.workorder-preview', ['number' => '100000']))->assertForbidden();
    }

    public function test_a_granted_user_can_manage_and_audit_ec_documents_on_their_workorder(): void
    {
        Storage::fake('private');
        $user = $this->createUserWithRole('Technician', ['ec_access' => true]);
        $workorder = $this->createWorkorder(['number' => 230414, 'unit_id' => $this->createUnit()->id]);
        $other = $this->createWorkorder(['number' => 230415, 'unit_id' => $workorder->unit_id]);
        $record = [
            'type' => 'CONC',
            'description' => 'Cylinder inspection',
            'workorder_number' => '230414',
            'affected_part_number' => 'A110',
            'applicability' => 'ATR72',
            'status' => 'draft',
        ];

        $response = $this->actingAs($user)->postJson(route('ec.register.store'), $record);
        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
        $entry = EcRegisterEntry::query()->where('workorder_id', $workorder->id)->sole();
        $this->get(route('ec.register.index', ['q' => 'A110', 'status' => 'draft']))
            ->assertOk()->assertSee('Cylinder inspection');
        $this->get(route('ec.register.index', ['status' => 'approved']))
            ->assertOk()->assertViewHas('worksheetRows', fn ($rows) => !$rows->firstWhere('id', (string) $entry->id)['visible']);
        $this->get(route('ec.register.edit', $entry))->assertOk()->assertSee('EC documents');

        $send = fn () => UploadedFile::fake()->createWithContent('submission.pdf', "%PDF-1.4\n%EC submission\n");
        $this->postJson(route('ec.register.upload', $entry), ['pdf' => $send()])
            ->assertUnprocessable()->assertJsonValidationErrors('direction');
        $this->postJson(route('ec.register.upload', $entry), ['direction' => 'received', 'pdf' => $send()])
            ->assertUnprocessable()->assertJsonValidationErrors('pdf');
        $this->postJson(route('ec.register.upload', $entry), [
            'direction' => 'send',
            'pdf' => UploadedFile::fake()->createWithContent('not-a-pdf.txt', 'example'),
        ])->assertUnprocessable()->assertJsonValidationErrors('pdf');
        $this->postJson(route('ec.register.upload', $entry), [
            'direction' => 'send', 'workorder_id' => $other->id, 'pdf' => $send(),
        ])->assertUnprocessable()->assertJsonValidationErrors('pdf');
        $this->assertSame(0, $entry->documents()->count());
        $upload = $this->postJson(route('ec.register.upload', $entry), [
            'direction' => 'send', 'workorder_id' => $workorder->id, 'pdf' => $send(),
        ])
            ->assertOk()->assertJsonPath('name', 'Send')->assertJsonPath('direction', 'send')
            ->assertJsonPath('originalName', 'submission.pdf')->assertJsonPath('correspondence', null);
        $this->postJson(route('ec.register.upload', $entry), ['direction' => 'send', 'pdf' => $send()])
            ->assertOk()->assertJsonPath('id', $upload->json('id'));

        $sent = array_replace($record, ['version' => 1, 'status' => 'sent', 'sent_on' => '08/Dec/2026']);
        $this->patch(route('ec.register.update', $entry), $sent)->assertRedirect(route('ec.register.edit', $entry));
        $this->patchJson(route('ec.register.update', $entry), $sent)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->patchJson(route('ec.register.update', $entry), array_replace($sent, ['version' => 2, 'workorder_number' => '230415']))
            ->assertUnprocessable()->assertJsonValidationErrors('workorder_number');
        $this->patch(route('ec.register.update', $entry), array_replace($sent, [
            'version' => 2, 'status' => 'approved', 'approval_number' => '123-EC', 'issue_date' => '09/Dec/2026',
        ]))->assertRedirect(route('ec.register.edit', $entry));
        $received = $this->postJson(route('ec.register.upload', $entry), [
            'direction' => 'received', 'workorder_id' => $workorder->id,
            'pdf' => UploadedFile::fake()->createWithContent('answer.pdf', "%PDF-1.4\n%EC response\n"),
        ])->assertOk()->assertJsonPath('name', 'EC 123-EC')->assertJsonPath('direction', 'received')
            ->assertJsonPath('correspondence', 'received');

        $this->assertSame(2, $entry->documents()->count());
        $this->assertSame(['Created', 'PDF attached', 'Updated', 'Updated', 'PDF attached'], $entry->events()->oldest('id')->pluck('action')->all());
        $this->assertSame([$user->id], $entry->events()->distinct()->pluck('user_id')->all());
        $this->getJson(route('workorders.pdfs', $workorder->id))->assertOk()
            ->assertJsonCount(1, 'pdfs')->assertJsonPath('pdfs.0.kind_label', 'EC')->assertJsonPath('pdfs.0.name', 'answer.pdf')
            ->assertJsonPath('pdfs.0.read_only', true)->assertJsonPath('pdfs.0.working_folder', 'Received Response')
            ->assertJsonPath('pdfs.0.url', $received->json('url'));
        $otherEntry = EcRegisterEntry::query()->create(['workorder_id' => $workorder->id, 'description' => 'Separate EC row']);
        $this->get(route('ec.register.index'))->assertOk()->assertViewHas('worksheetRows', function ($rows) use ($entry, $otherEntry, $upload, $received): bool {
            $documents = $rows->firstWhere('id', (string) $entry->id)['documents'];

            return array_column($documents, 'id') === [$upload->json('id'), $received->json('id')]
                && array_column($documents, 'direction') === ['send', 'received']
                && $rows->firstWhere('id', (string) $otherEntry->id)['documents'] === [];
        });
        $this->patchJson(route('ec.register.update', $entry), ['inline' => 1, 'version' => $entry->fresh()->version])
            ->assertOk()->assertJsonPath('visible', true)
            ->assertJson(fn ($json) => $json->where('row', fn (string $row) => str_contains($row, 'data-ec-documents=')
                && str_contains($row, 'answer.pdf'))->etc());
        $this->get($upload->json('url'))->assertOk();
        $this->get($received->json('url'))->assertOk();
        $this->get(route('workorders.pdf.show', ['workorderId' => $other->id, 'mediaId' => $received->json('id')]))->assertNotFound();
        $this->deleteJson(route('workorders.pdf.delete', $received->json('id')))->assertForbidden();
        $this->deleteJson(route('workorders.photo.delete', $received->json('id')))->assertForbidden();
        $this->patchJson(route('workorders.media.move', $received->json('id')), [
            'workorder_id' => $workorder->id, 'to' => 'photos',
        ])->assertForbidden();

        $version = $entry->fresh()->version;
        $deleteUrl = route('ec.register.destroy', $entry);
        $this->deleteJson($deleteUrl, ['version' => $version - 1])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertNotSoftDeleted($entry);
        $this->deleteJson($deleteUrl, ['version' => $version])->assertNoContent();
        $this->deleteJson($deleteUrl, ['version' => $version])->assertNoContent();
        $this->assertSoftDeleted($entry);
        $this->assertSame($user->id, $entry->events()->where('action', 'Deleted')->sole()->user_id);
        $this->getJson(route('ec.register.index', ['q' => 'A110']))->assertOk()->assertJsonPath('total', 0);
        $this->get(route('ec.register.edit', $entry))->assertNotFound();
        $this->getJson(route('workorders.pdfs', $workorder->id))->assertOk()->assertJsonCount(1, 'pdfs');
        $this->get($received->json('url'))->assertOk();
    }

    public function test_legacy_pdfs_can_be_categorized_in_their_own_ec_row_without_reuploading(): void
    {
        Storage::fake('private');
        $user = $this->createUserWithRole('Technician', ['ec_access' => true]);
        $this->actingAs($user);
        $workorder = $this->createWorkorder();
        $entry = EcRegisterEntry::query()->create(['workorder_id' => $workorder->id, 'description' => 'Legacy EC review']);
        $other = EcRegisterEntry::query()->create(['workorder_id' => $workorder->id, 'description' => 'Separate EC review']);
        $document = fn ($filename) => $workorder
            ->addMedia(UploadedFile::fake()->createWithContent($filename, "%PDF-1.4\n%Legacy EC file\n"))
            ->withCustomProperties([
                'source' => EcRegisterEntry::DOCUMENT_SOURCE,
                'doc_kind' => EcRegisterEntry::DOCUMENT_CATEGORY,
                'ec_register_entry_id' => $entry->id, 'direction' => 'legacy',
            ])->toMediaCollection('pdfs', 'private');
        $sent = $document('request.pdf');
        $received = $document('response.pdf');
        $preparation = $document('dimensions.pdf');
        $receivedUrl = route('ec.register.documents.category', [$entry, $received]);

        $this->patchJson(route('ec.register.documents.category', [$other, $received]), ['direction' => 'received'])->assertNotFound();
        $this->patchJson($receivedUrl, ['direction' => 'legacy'])->assertUnprocessable()->assertJsonValidationErrors('direction');
        $this->patchJson(route('ec.register.documents.category', [$entry, $sent]), ['direction' => 'send'])
            ->assertOk()->assertJsonPath('id', $sent->id)->assertJsonPath('direction', 'send')->assertJsonPath('correspondence', null);
        $this->patchJson($receivedUrl, ['direction' => 'send'])->assertConflict()
            ->assertJsonPath('message', 'This PDF already exists in Sent Package.');
        $this->patchJson(route('ec.register.documents.category', [$entry, $preparation]), ['direction' => 'preparation'])
            ->assertOk()->assertJsonPath('id', $preparation->id)->assertJsonPath('direction', 'preparation')
            ->assertJsonPath('correspondence', null);

        $path = $received->getPathRelativeToRoot();
        $url = EcRegisterEntry::worksheetDocumentLink($received)['url'];
        $this->patchJson($receivedUrl, ['direction' => 'received'])->assertOk()
            ->assertJsonPath('id', $received->id)->assertJsonPath('direction', 'received')
            ->assertJsonPath('date', format_project_date($received->created_at))
            ->assertJsonPath('url', $url)->assertJsonPath('correspondence', 'received');
        $this->patchJson($receivedUrl, ['direction' => 'received'])->assertOk();
        $this->patchJson($receivedUrl, ['direction' => 'send'])->assertConflict();

        $this->assertSame('response.pdf', $received->fresh()->file_name);
        Storage::disk('private')->assertExists($path);
        $this->assertNull($entry->fresh()->sent_on);
        $this->assertNull($entry->fresh()->issue_date);
        $this->assertSame(3, $entry->documents()->count());
        $events = $entry->events()->where('action', 'PDF categorized')->oldest('id')->get();
        $this->assertSame(['send', 'preparation', 'received'], $events->pluck('details.after.direction')->all());
        $this->assertSame([$user->id, $user->id, $user->id], $events->pluck('user_id')->all());
        $this->get($url)->assertOk();
    }

    public function test_duplicate_pdfs_from_computer_and_wo_are_scoped_to_folder_and_revision(): void
    {
        Storage::fake('private');
        $this->actingAs($this->createUserWithRole('Admin', ['ec_access' => true]));
        $wo = $this->createWorkorder();
        $entry = EcRegisterEntry::create(['type' => 'CONC', 'workorder_id' => $wo->id, 'description' => 'Rod']);
        $pdf = fn ($name, $content = 'A') => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n%".$content."\n");
        $source = $wo->addMedia($pdf('scan.pdf'))->withCustomProperties(['document_name' => 'WO drawing'])
            ->toMediaCollection('pdfs', 'private');
        $library = ['library_pdf_id' => $source->id, 'direction' => 'preparation'];
        $original = route('ec.register.upload', $entry);
        $upload = fn ($name, $content = 'A') => $this->postJson($original, [
            'direction' => 'preparation', 'pdf' => $pdf($name, $content),
        ]);
        $message = 'This PDF already exists in Preparation.';
        $id = $upload('first.pdf')->assertOk()->json('id');
        foreach ([$upload('renamed.pdf'), $this->postJson($original, $library)] as $response) {
            $response->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('message', $message)
                ->assertJsonPath('id', $id)->assertJsonPath('displayName', 'first.pdf');
        }
        $this->assertSame(1, $entry->events()->where('action', 'PDF attached')->count());
        $upload('first.pdf', 'B')->assertOk();
        $this->postJson($original, ['direction' => 'send'] + $library)->assertOk();
        $this->postJson($original, ['direction' => 'send', 'pdf' => $pdf('other.pdf')])
            ->assertOk()->assertJsonPath('message', 'This PDF already exists in Sent Package.');
        $this->assertSame(3, $entry->documents()->count());

        $newRevision = function ($number) use ($entry) {
            $record = $entry->revisions()->make();
            $record->number = $number;
            $record->save();
            return route('ec.register.revisions.update', [$entry, $record]);
        };
        $first = $newRevision(1);
        $second = $newRevision(2);
        $attach = fn ($url, $version, $data) => $this->patchJson($url, [
            'card_attachment' => true, 'version' => $version,
        ] + $data);
        $pc = fn () => ['preparation' => [$pdf('different-name.pdf')]];
        $attach($first, 1, $library)->assertOk()->assertJsonPath('documents.0.displayName', 'WO drawing');
        $attach($second, 1, $pc())->assertOk()->assertJsonCount(1, 'documents');
        $events = $entry->events()->count();
        foreach ([$first, $second] as $url) {
            foreach ([$pc(), $library] as $input) {
                $attach($url, 2, $input)->assertOk()->assertJsonPath('version', 2)->assertJsonCount(0, 'documents')
                    ->assertJsonPath('duplicate', true)->assertJsonPath('message', $message);
            }
        }
        $this->assertSame($events, $entry->events()->count());
        $this->assertSame(2, $entry->revisionDocuments()->count());
        $this->assertNotNull($entry->revisionDocuments()->first()->getCustomProperty('sha256'));
        $attach($first, 2, ['direction' => 'send'] + $library)->assertOk()->assertJsonPath('version', 3)
            ->assertJsonCount(1, 'documents');
        $this->patch($first, ['version' => 3, 'notes' => 'Check fit',
            'preparation' => [$pdf('scan.pdf'), $pdf('scan.pdf', 'B'), $pdf('same-again.pdf', 'B')],
        ])->assertOk()->assertHeader('X-EC-PDF-Warning', $message);
        $this->assertSame(4, $entry->revisionDocuments()->count());
        $this->assertSame('Check fit', $entry->revisions()->where('number', 1)->firstOrFail()->notes);

        // Simulate an attachment created before revisions recorded content fingerprints.
        $old = $entry->revisionDocuments()->orderBy('id')->firstOrFail();
        $old->forgetCustomProperty('sha256')->save();
        $attach($first, 4, $pc())->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('version', 4);
        $this->assertNull($old->fresh()->getCustomProperty('sha256'));
        $this->assertSame(4, $entry->revisionDocuments()->count());
        Storage::disk('private')->assertExists($source->getPathRelativeToRoot());
    }

    public function test_pdf_actions_use_wo_titles_and_keep_original_and_revision_files_separate(): void
    {
        Storage::fake('private');
        $this->actingAs($this->createUserWithRole('Admin', ['ec_access' => true]));
        $wo = $this->createWorkorder();
        $entry = EcRegisterEntry::create(['type' => 'CONC', 'workorder_id' => $wo->id, 'description' => 'Rod']);
        $other = EcRegisterEntry::create(['type' => 'CONC', 'workorder_id' => $wo->id, 'description' => 'Pin']);
        $source = $wo->addMedia(UploadedFile::fake()->createWithContent('scan.pdf', "%PDF-1.4\n%scan\n"))
            ->toMediaCollection('pdfs', 'private');
        $this->patchJson(route('workorders.pdf.rename', $source->id), ['name' => 'EC Dimensions'])->assertOk();
        $this->getJson(route('ec.register.library', $entry))->assertOk()->assertJsonFragment(['name' => 'EC Dimensions']);
        $payload = ['direction' => 'send', 'library_pdf_id' => $source->id];
        $id = $this->postJson(route('ec.register.upload', $entry), $payload)->assertOk()
            ->assertJsonPath('displayName', 'EC Dimensions')->assertJsonPath('originalName', 'scan.pdf')->json('id');
        $copy = $entry->documents()->findOrFail($id);
        $url = route('ec.register.documents.update', [$entry, $id]);
        $this->get(route('ec.register.edit', $entry))->assertOk()->assertSee('EC Dimensions')
            ->assertSee('data-ec-pdf-menu', false)->assertSee('name="folder"', false)->assertSee('Rename PDF');
        $this->patchJson(route('ec.register.documents.update', [$other, $id]), ['name' => 'wrong'])->assertNotFound();
        $this->patchJson(route('ec.register.documents.update', [$entry, $source]), ['name' => 'wrong'])->assertNotFound();
        $this->patchJson(route('ec.register.revisions.documents.update', [$entry, 0, $id]),
            ['version' => 1, 'name' => 'wrong'])->assertNotFound();
        $this->patchJson($url, ['direction' => 'legacy'])->assertUnprocessable();
        $this->patchJson($url, ['direction' => 'received'])->assertUnprocessable();
        $this->patchJson($url, ['name' => '   '])->assertUnprocessable();
        $this->patchJson($url, ['name' => 'wrong', 'direction' => 'send'])->assertUnprocessable();
        $this->patchJson($url, ['name' => 'EC A'])->assertOk()->assertJsonPath('displayName', 'EC A');
        $this->patchJson($url, ['direction' => 'preparation'])->assertOk()->assertJsonPath('direction', 'preparation')
            ->assertJsonPath('id', $id)->assertJsonPath('displayName', 'EC A');
        $this->assertSame($copy->getPath(), $copy->fresh()->getPath());
        $this->assertNull($entry->fresh()->sent_on);
        $this->postJson(route('ec.register.upload', $entry), $payload)->assertOk();
        $this->patchJson($url, ['direction' => 'send'])->assertConflict();
        $entry->update(['approval_number' => 'GRE 44']);
        $this->patchJson($url, ['direction' => 'received'])->assertOk()->assertJsonPath('correspondence', 'received');
        $this->assertNull($entry->fresh()->received_on);

        $revision = $entry->revisions()->make();
        $revision->number = 1;
        $revision->save();
        $rId = $this->patchJson(route('ec.register.revisions.update', [$entry, $revision]),
            $payload + ['version' => 1, 'card_attachment' => true])->assertOk()
            ->assertJsonPath('documents.0.displayName', 'EC Dimensions')->json('documents.0.id');
        $revUrl = route('ec.register.revisions.documents.update', [$entry, $revision, $rId]);
        $this->patchJson(route('ec.register.revisions.documents.update', [$entry, $revision, $id]),
            ['version' => 2, 'name' => 'wrong'])->assertNotFound();
        $this->patchJson($revUrl, ['version' => 1, 'name' => 'stale'])->assertConflict();
        $this->patchJson($revUrl, ['version' => 2, 'name' => 'EC Rev 1'])->assertOk()->assertJsonPath('version', 3);
        $this->patchJson($revUrl, ['version' => 3, 'direction' => 'preparation'])->assertOk()
            ->assertJsonPath('version', 4)->assertJsonPath('displayName', 'EC Rev 1')->assertJsonPath('originalName', 'scan.pdf');
        $this->get(route('ec.register.edit', ['entry' => $entry, 'revision' => $revision->id]))->assertOk()->assertSee('EC Rev 1');
        $this->assertSame('EC A', $copy->fresh()->getCustomProperty('ec_display_name'));
        $this->assertSame('EC Dimensions', $source->fresh()->getCustomProperty('document_name'));
        $this->assertSame(1, $entry->events()->where('action', 'Revision PDF moved')->count());
        $this->deleteJson($revUrl, ['version' => 4])->assertOk()->assertJsonPath('version', 5);
        $this->deleteJson($url)->assertOk();
        $this->assertSame(1, $entry->documents()->count());
        Storage::disk('private')->assertExists($source->getPathRelativeToRoot());
        $this->assertSame(1, $entry->revisions()->count());
    }

    public function test_deleting_an_ec_pdf_removes_only_that_attachment_and_logs_it(): void
    {
        Storage::fake('private');
        $user = $this->createUserWithRole('Technician', ['ec_access' => true]);
        $this->actingAs($user);
        $workorder = $this->createWorkorder();
        $entry = EcRegisterEntry::query()->create([
            'workorder_id' => $workorder->id, 'description' => 'EC deletion',
            'approval_number' => 'GRE 125', 'sent_on' => '2026-12-06',
        ]);
        $other = EcRegisterEntry::query()->create(['workorder_id' => $workorder->id, 'description' => 'Other EC row']);
        $sent = $this->postJson(route('ec.register.upload', $entry), [
            'direction' => 'send', 'pdf' => UploadedFile::fake()->createWithContent('sent.pdf', "%PDF-1.4\n%Sent\n"),
        ])->assertOk()->json('id');
        $received = $this->postJson(route('ec.register.upload', $entry), [
            'direction' => 'received', 'pdf' => UploadedFile::fake()->createWithContent('received.pdf', "%PDF-1.4\n%Received\n"),
        ])->assertOk()->assertJsonPath('correspondence', 'received');
        $media = $entry->documents()->findOrFail($received->json('id'));
        $path = $media->getPathRelativeToRoot();
        Storage::disk('private')->assertExists($path);

        $this->deleteJson(route('ec.register.documents.destroy', [$other, $media]))->assertNotFound();
        $url = route('ec.register.documents.destroy', [$entry, $media]);
        $this->deleteJson($url)->assertOk()->assertJsonPath('correspondence', null);
        $this->deleteJson($url)->assertNotFound();
        Storage::disk('private')->assertMissing($path);
        $this->get($received->json('url'))->assertNotFound();
        $this->getJson(route('workorders.pdfs', $workorder))->assertOk()->assertJsonCount(0, 'pdfs');
        $this->assertSame([$sent], $entry->documents()->pluck('id')->all());
        $this->assertSame('2026-12-06', $entry->fresh()->sent_on->toDateString());
        $this->assertSame('GRE 125', $entry->fresh()->approval_number);
        $event = $entry->events()->where('action', 'PDF deleted')->sole();
        $this->assertSame($user->id, $event->user_id);
        $this->assertSame('received.pdf', $event->details['original_name']);
    }

    public function test_filtered_xls_uses_the_original_form_and_preserves_dates_and_cell_colors(): void
    {
        $this->actingAs($this->createUserWithRole('Technician', ['ec_access' => true]));
        config(['archive.ec_form_120_template' => null]);
        $workorder = $this->createWorkorder(['number' => 230627]);
        EcRegisterEntry::query()->create([
            'workorder_id' => $workorder->id, 'workorder_number' => 'W 230627',
            'form_line' => 19, 'description' => 'Main Fitting', 'issue_date' => '2026-12-07', 'sent_on' => '2026-12-03',
            'approval_number' => 'GRE 3028-26', 'notes' => '=literal notes',
            'cell_colors' => ['issue_date' => ['background' => '#ffff00', 'text' => '#ff0000', 'bold' => true]],
        ]);
        EcRegisterEntry::query()->create(['workorder_number' => 'W 230628', 'description' => 'Outside the filter']);
        $download = $this->get(route('ec.register.export', ['q' => 'W230627', 'sent_from' => '2026-12-03']))
            ->assertOk()->assertHeader('Content-Type', 'application/vnd.ms-excel')
            ->assertHeader('Content-Disposition', 'attachment; filename="EC Register.xls"');
        $workbook = (new Xls())->load($this->makeUploadedFile('ec.xls', $download->getContent(), 'application/vnd.ms-excel')->getPathname());
        try {
            $sheet = $workbook->getActiveSheet();
            $this->assertSame('Sheet1', $sheet->getTitle());
            $this->assertSame('NOTES', $sheet->getCell('K7')->getValue());
            $this->assertNull($sheet->getCell('L7')->getValue());
            $this->assertSame('A11', $sheet->getFreezePane());
            $this->assertCount(1, $sheet->getDrawingCollection());
            $this->assertSame('A1', $sheet->getDrawingCollection()[0]->getCoordinates());
            $this->assertArrayHasKey('C3:G4', $sheet->getMergeCells());
            $this->assertArrayHasKey('F7:G8', $sheet->getMergeCells());
            $this->assertSame('OEM APPROVED CONCESSIONS (RO/RD)', $sheet->getCell('B9')->getValue());
            $this->assertSame('Approval No.', $sheet->getCell('H7')->getValue());
            $this->assertSame('Times New Roman', $sheet->getStyle('H7')->getFont()->getName());
            $this->assertEquals(12, $sheet->getStyle('H7')->getFont()->getSize());
            foreach (range(11, 17) as $row) {
                $this->assertSame(16.5, $sheet->getRowDimension($row)->getRowHeight());
            }
            $this->assertSame('thin', $sheet->getStyle('I11')->getBorders()->getBottom()->getBorderStyle());
            $this->assertSame('Main Fitting', $sheet->getCell('C11')->getValue());
            $this->assertSame('W 230627', $sheet->getCell('J11')->getValue());
            $this->assertSame('GRE 3028-26', $sheet->getCell('H11')->getValue());
            $this->assertLessThan(18, $sheet->getColumnDimension('H')->getWidth());
            $this->assertSame('2026-12-07', Date::excelToDateTimeObject($sheet->getCell('I11')->getValue())->format('Y-m-d'));
            $this->assertSame('FFFF00', $sheet->getStyle('I11')->getFill()->getStartColor()->getRGB());
            $this->assertSame('FF0000', $sheet->getStyle('I11')->getFont()->getColor()->getRGB());
            $this->assertTrue($sheet->getStyle('I11')->getFont()->getBold());
            $this->assertSame('=literal notes', $sheet->getCell('K11')->getValue());
            $this->assertSame('s', $sheet->getCell('K11')->getDataType());
            $this->assertNull($sheet->getCell('C12')->getValue());
            $this->assertSame('FFFF00', $sheet->getStyle('H12')->getFill()->getStartColor()->getRGB());
            $this->assertSame('RDA', $sheet->getCell('B17')->getValue());
            $this->assertArrayHasKey('B17:K17', $sheet->getMergeCells());
            $this->assertNotContains('Outside the filter', array_merge(...$sheet->toArray(null, false)));
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    public function test_quick_search_and_column_text_filters_work_with_date_filters(): void
    {
        $this->actingAs($this->createUserWithRole('Technician', ['ec_access' => true]));
        EcRegisterEntry::query()->create([
            'workorder_number' => 'W108021A', 'description' => 'Cylinder Tube',
            'assembly_part_number' => '190-70500', 'affected_part_number' => '2225-0014',
            'approval_number' => 'RDA-456', 'issue_date' => '2026-12-08',
        ]);
        EcRegisterEntry::query()->create([
            'workorder_number' => 'W 123456', 'description' => 'Cylinder Tube',
            'assembly_part_number' => '260-70000', 'approval_number' => 'RDA-789', 'issue_date' => '2026-12-11',
        ]);

        foreach (['WO 108021A', '190-70500', '2225-0014', 'RDA-456', 'Cylinder Tube'] as $term) {
            $batch = $this->getJson(route('ec.register.index', ['q' => $term, 'to' => '2026-12-08']))
                ->assertOk()->assertJsonPath('total', 1);
            $this->assertStringContainsString('RDA-456', $batch->json('rows.CONC'));
        }
        $this->getJson(route('ec.register.index', ['q' => 'Cylinder', 'text' => ['H' => '789', 'J' => 'WO 123']]))
            ->assertOk()->assertJsonPath('total', 1);
        $this->getJson(route('ec.register.index', ['q' => 'Cylinder', 'text' => ['C' => '2225-0014']]))
            ->assertOk()->assertJsonPath('total', 0);
    }

    public function test_inline_entry_can_use_workorder_metadata_and_records_cell_color_changes_once(): void
    {
        $user = $this->createUserWithRole('Technician', ['ec_access' => true]);
        $plane = $this->createPlane(['type' => 'DASH-8']);
        $manual = $this->createManual(['planes_id' => $plane->id]);
        $unit = $this->createUnit(['manual_id' => $manual->id, 'part_number' => '47105-101', 'name' => 'Landing Gear']);
        $order = $this->createWorkorder(['number' => 230416, 'unit_id' => $unit->id]);
        $this->actingAs($user);

        $this->getJson(route('ec.register.workorder-preview', ['number' => 'WO'.$order->number]))
            ->assertOk()->assertJson([
                'workorder_number' => '230416', 'assembly_part_number' => '47105-101',
                'description' => 'Landing Gear', 'applicability' => 'DASH-8', 'affected_part_number' => null,
            ]);
        $record = [
            'inline' => 1, 'draft_token' => str_repeat('a', 32), 'type' => 'CONC', 'status' => 'draft',
            'description' => 'Client-supplied description', 'workorder_number' => 'W230416',
        ];
        $created = $this->postJson(route('ec.register.store'), $record)->assertOk()->assertJsonPath('visible', true);
        $this->assertStringContainsString('data-ec-version="1"', $created->json('row'));
        $this->postJson(route('ec.register.store'), $record)->assertOk()->assertJsonPath('visible', true);
        $entry = EcRegisterEntry::query()->where('workorder_id', $order->id)->sole();
        $this->assertSame('Landing Gear', $entry->description);
        $this->assertSame('47105-101', $entry->assembly_part_number);
        $updated = $this->patchJson(route('ec.register.update', $entry), $record + [
            'version' => 1, 'approval_number' => 'EC 42', 'sent_on' => '2026-12-06',
            'cell_colors' => ['description' => ['background' => '#ffff00', 'text' => '#ff0000', 'bold' => true]],
        ])->assertOk();
        $this->assertStringContainsString('font-weight: 700', $updated->json('row'));
        $this->assertStringContainsString('data-ec-sent-on="2026-12-06"', $updated->json('row'));
        $this->assertMatchesRegularExpression('/data-ec-field="sent_on"\s+data-ec-value="06\/Dec\/2026"\s+data-ec-editable/', $updated->json('row'));
        $entry->refresh();
        $saved = $entry->cell_colors;
        $this->assertSame('Landing Gear', $entry->description);
        $this->assertSame('EC 42', $entry->approval_number);
        $this->assertSame('2026-12-06', $entry->sent_on->toDateString());
        $this->assertSame('#ffff00', $saved['description']['background']);
        $this->assertSame('#ff0000', $saved['description']['text']);
        $this->assertTrue($saved['description']['bold']);
        $this->assertSame(['Created', 'Updated'], $entry->events()->oldest('id')->pluck('action')->all());
        $this->assertStringContainsString('#ffff00', $entry->events()->latest('id')->first()->details['after']['cell_colors']);
    }

    public function test_customer_and_date_filters_combine_and_include_the_endpoints(): void
    {
        $this->actingAs($this->createUserWithRole('Technician', ['ec_access' => true]));
        $customer = Customer::query()->create(['name' => 'Example Air']);
        $other = Customer::query()->create(['name' => 'Other Air']);
        $matching = $this->createWorkorder(['customer_id' => $customer->id]);
        $unmatched = $this->createWorkorder(['customer_id' => $other->id]);
        foreach ([
            [$matching->id, '2026-12-02', '2026-12-08', 'START'],
            [$matching->id, '2026-12-05', '2026-12-10', 'END'],
            [$matching->id, '2026-12-06', '2026-12-10', 'OUTSIDE'],
            [$matching->id, null, null, 'UNSENT'],
            [$unmatched->id, '2026-12-03', '2026-12-09', 'OTHER CUSTOMER'],
        ] as [$wo, $sent, $issued, $notes]) {
            EcRegisterEntry::query()->create([
                'workorder_id' => $wo, 'sent_on' => $sent, 'issue_date' => $issued, 'notes' => $notes, 'description' => 'Sample',
            ]);
        }
        $range = ['sent_from' => '2026-12-02', 'sent_to' => '2026-12-05'];
        $options = $this->getJson(route('ec.register.column-values', $range + ['column' => 'customer']))->assertOk();
        $this->assertSame(['Example Air', 'Other Air'], array_column($options->json('values'), 'label'));
        $response = $this->getJson(route('ec.register.index', $range + [
            'columns' => ['customer' => 'i'.$options->json('values.0.id')],
        ]))->assertOk()->assertJsonPath('total', 2);
        $rows = $response->json('rows.CONC');
        foreach (['Example Air', '02/Dec/2026', '05/Dec/2026', 'START', 'END'] as $content) {
            $this->assertStringContainsString($content, $rows);
        }
        foreach (['OUTSIDE', 'UNSENT', 'OTHER CUSTOMER'] as $content) {
            $this->assertStringNotContainsString($content, $rows);
        }
        $this->getJson(route('ec.register.index', ['sent_to' => '2026-12-03']))->assertOk()->assertJsonPath('total', 2);
        $this->getJson(route('ec.register.index', ['sent_from' => '2026-12-05', 'sent_to' => '2026-12-02']))
            ->assertUnprocessable()->assertJsonValidationErrors('sent_to');

        $issueRange = $range + ['from' => '2026-12-09', 'to' => '2026-12-10', 'customer' => $customer->id];
        $issued = $this->getJson(route('ec.register.index', $issueRange))->assertOk()->assertJsonPath('total', 1);
        $this->assertStringContainsString('END', $issued->json('rows.CONC'));
        $this->getJson(route('ec.register.index', ['to' => '2026-12-08']))->assertOk()->assertJsonPath('total', 1);
        $this->getJson(route('ec.register.index', ['from' => '2026-12-10', 'to' => '2026-12-08']))
            ->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_received_pdf_saves_the_number_from_the_upload_and_uses_it_as_the_file_name(): void
    {
        Storage::fake('private');
        $user = $this->createUserWithRole('Technician', ['ec_access' => true]);
        $this->actingAs($user);
        $workorder = $this->createWorkorder();
        $entry = EcRegisterEntry::query()->create([
            'workorder_id' => $workorder->id, 'approval_number' => 'Submitted', 'description' => 'EC upload',
        ]);
        $upload = fn (array $data) => $this->postJson(route('ec.register.upload', $entry), $data + [
            'direction' => 'received', 'workorder_id' => $workorder->id,
            'pdf' => UploadedFile::fake()->createWithContent('original.pdf', "%PDF-1.4\n%EC received\n"),
        ]);

        $upload([])->assertUnprocessable()->assertJsonValidationErrors('pdf');
        $upload(['approval_number' => 'Sent', 'version' => 1])->assertUnprocessable()->assertJsonValidationErrors('approval_number');
        $upload(['approval_number' => 'EC GRE 123', 'version' => 1, 'pdf' => UploadedFile::fake()->create('bad.txt')])
            ->assertUnprocessable()->assertJsonValidationErrors('pdf');
        $this->assertSame('Submitted', $entry->fresh()->approval_number);
        $this->assertFalse($entry->documents()->exists());

        $response = $upload(['approval_number' => 'EC GRE 123', 'version' => 1])->assertOk()
            ->assertJsonPath('name', 'EC GRE 123')->assertJsonPath('approval.number', 'EC GRE 123')
            ->assertJsonPath('approval.version', 2)->assertJsonPath('correspondence', 'received');
        $this->assertSame('EC GRE 123', $entry->fresh()->approval_number);
        $file = $entry->documents()->sole();
        $this->assertSame('EC-GRE-123.pdf', $file->file_name);
        $this->assertSame('original.pdf', $file->getCustomProperty('original_name'));
        Storage::disk('private')->assertExists($file->getPathRelativeToRoot());
        $this->assertSame(['Updated', 'PDF attached'], $entry->events()->oldest('id')->pluck('action')->all());
        $this->assertSame($user->id, $entry->events()->where('action', 'Updated')->sole()->user_id);

        $upload(['approval_number' => 'CONFLICT', 'version' => 1])->assertUnprocessable()->assertJsonValidationErrors('approval_number');
        $upload(['approval_number' => 'CONFLICT', 'version' => 2])->assertUnprocessable()->assertJsonValidationErrors('approval_number');
        $upload(['approval_number' => 'EC GRE 123', 'version' => 2])->assertOk()->assertJsonPath('id', $response->json('id'))
            ->assertJsonPath('duplicate', true)->assertJsonPath('message', 'This PDF already exists in Received Response.');
        $this->assertSame(1, $entry->documents()->count());
        $this->assertSame(2, $entry->fresh()->version);
    }

    public function test_waiting_and_received_filters_keep_sent_and_answered_rows_separate(): void
    {
        Storage::fake('private');
        $this->actingAs($this->createUserWithRole('Technician', ['ec_access' => true]));
        $customer = Customer::query()->create(['name' => 'Example Air']);
        $workorder = $this->createWorkorder(['customer_id' => $customer->id]);
        foreach ([
            ['EC sent date', ['sent_on' => '2026-12-06']],
            ['EC submitted status', ['status' => 'sent']],
            ['EC reply date', ['sent_on' => '2026-12-06', 'issue_date' => '2026-12-08']],
            ['EC rejected status', ['sent_on' => '2026-12-06', 'status' => 'rejected']],
            ['EC issue date note', ['sent_on' => '2026-12-06', 'issue_date_text' => 'Not required']],
            ['EC unsubmitted', []],
        ] as [$description, $details]) {
            EcRegisterEntry::query()->create($details + ['description' => $description, 'workorder_id' => $workorder->id]);
        }
        $pdfEntry = EcRegisterEntry::query()->create([
            'description' => 'EC PDF reply', 'approval_number' => 'EC 12345', 'workorder_id' => $workorder->id,
            'sent_on' => '2026-12-06',
        ]);
        $register = fn (array $filters) => $this->getJson(route('ec.register.index', $filters + ['customer' => $customer->id]))->assertOk();
        $register(['waiting' => 1, 'q' => 'PDF'])->assertJsonPath('total', 1);
        $this->postJson(route('ec.register.upload', $pdfEntry), [
            'direction' => 'received',
            'pdf' => UploadedFile::fake()->createWithContent('answer.pdf', "%PDF-1.4\n%EC response\n"),
        ])->assertOk()->assertJsonPath('correspondence', 'received');

        $waiting = $register(['waiting' => 1])->assertJsonPath('total', 1)->json('rows.CONC');
        $this->assertStringContainsString('EC sent date', $waiting);
        $this->assertStringNotContainsString('EC rejected status', $waiting);
        $this->assertStringNotContainsString('EC PDF reply', $waiting);
        $this->assertStringNotContainsString('EC submitted status', $waiting);
        $this->assertStringNotContainsString('EC issue date note', $waiting);
        $register(['received' => 1])->assertJsonPath('total', 3);
        $register(['waiting' => 1, 'received' => 1])->assertJsonPath('total', 3);
        $register(['received' => 1, 'q' => 'PDF'])->assertJsonPath('total', 1);
        $register(['waiting' => 1, 'q' => 'reply date'])->assertJsonPath('total', 0);
        $register([])->assertJsonPath('total', 7);
    }

    public function test_correspondence_checkboxes_are_restored_for_each_user(): void
    {
        $first = $this->createUserWithRole('Technician', ['ec_access' => true]);
        $second = $this->createUserWithRole('Technician', ['ec_access' => true]);
        $save = fn (bool $waiting, bool $received) => $this->postJson(route('user-ui-settings.store'), [
            'scope' => UserUiSetting::EC_FILTERS_SCOPE,
            'key' => 'correspondence',
            'value' => compact('waiting', 'received'),
        ])->assertOk();

        $this->actingAs($first);
        $save(true, false);
        $this->get(route('ec.register.index'))->assertOk()->assertViewHas('filters', ['waiting' => 1]);
        $this->get(route('ec.register.index', ['received' => 1]))->assertOk()
            ->assertViewHas('filters', ['received' => '1']);

        $this->flushSession()->actingAs($second);
        $this->get(route('ec.register.index'))->assertOk()->assertViewHas('filters', []);
        $save(false, true);
        $this->get(route('ec.register.index'))->assertOk()->assertViewHas('filters', ['received' => 1]);

        $this->flushSession()->actingAs($first);
        $this->get(route('ec.register.index'))->assertOk()->assertViewHas('filters', ['waiting' => 1]);
        $save(true, true);
        $this->get(route('ec.register.index'))->assertOk()->assertViewHas('filters', ['received' => 1]);
        $this->get(route('ec.register.index', ['waiting' => 1, 'received' => 1]))->assertOk()
            ->assertViewHas('filters', ['received' => '1']);
        $save(false, false);
        $this->get(route('ec.register.index'))->assertOk()->assertViewHas('filters', []);
    }

    public function test_worksheet_position_is_restored_for_the_current_user(): void
    {
        $first = $this->createUserWithRole('Technician', ['ec_access' => true]);
        $second = $this->createUserWithRole('Technician', ['ec_access' => true]);
        $position = ['id' => '12', 'top' => 250, 'left' => 150, 'offset' => -8];
        $this->actingAs($first)->postJson(route('user-ui-settings.store'), [
            'scope' => UserUiSetting::EC_FILTERS_SCOPE,
            'key' => 'position',
            'value' => $position,
        ])->assertOk();

        $this->get(route('ec.register.index', ['received' => 1]))->assertOk()->assertViewHas('position', $position);
        $this->flushSession()->actingAs($second);
        $this->get(route('ec.register.index'))->assertOk()->assertViewHas('position', fn ($value) => $value === null);
    }

    public function test_source_issue_date_text_is_displayed_until_a_date_is_entered(): void
    {
        $this->actingAs($this->createUserWithRole('Technician', ['ec_access' => true]));
        $entry = EcRegisterEntry::query()->create(['description' => 'EC source label', 'issue_date_text' => 'Not required']);
        $rows = $this->getJson(route('ec.register.index'))->assertOk()->json('rows.CONC');
        $this->assertStringContainsString('Not required', $rows);
        $this->getJson(route('ec.register.index', ['from' => '2000-01-01']))->assertOk()->assertJsonPath('total', 0);

        $this->patchJson(route('ec.register.update', $entry), [
            'inline' => 1, 'version' => 1, 'issue_date' => null, 'notes' => 'Local note',
        ])->assertOk();
        $this->assertSame('Not required', $entry->fresh()->issue_date_text);
        $this->patchJson(route('ec.register.update', $entry), [
            'inline' => 1, 'version' => 2, 'issue_date' => '08/Dec/2026',
        ])->assertOk();
        $this->assertNull($entry->fresh()->issue_date_text);
        $this->assertSame('2026-12-08', $entry->fresh()->issue_date->toDateString());

        $edit = $this->patchJson(route('ec.register.update', $entry), [
            'inline' => 1, 'version' => 3, 'issue_date' => '09/Dec/2026',
        ])->assertOk();
        $this->assertStringContainsString('data-ec-issue-date="2026-12-09"', $edit->json('row'));
        $this->assertSame('2026-12-09', $entry->fresh()->issue_date->toDateString());
    }

    public function test_worksheet_lists_imported_rows_in_workbook_order_before_manual_rows(): void
    {
        $this->actingAs($this->createUserWithRole('Technician', ['ec_access' => true]));
        foreach ([
            ['Sample from the end of the XLS', 'form-120:1622', '2026-12-08 09:00:00'],
            ['Later manual entry', null, '2026-12-08 11:00:00'],
            ['First manual entry', null, '2026-12-08 10:00:00'],
            ['First row from the XLS', 'form-120:11', '2026-12-08 12:00:00'],
        ] as [$description, $sampleKey, $createdAt]) {
            $entry = new EcRegisterEntry(['description' => $description, 'sample_key' => $sampleKey]);
            $entry->forceFill(['created_at' => $createdAt])->save();
        }

        $this->get(route('ec.register.index'))->assertOk()->assertViewHas('worksheetRows', fn ($rows) =>
            $rows->pluck('sourceRow')->all() === [11, 1622, null, null]
            && $rows->pluck('values.description')->all() === [
                'First row from the XLS', 'Sample from the end of the XLS', 'First manual entry', 'Later manual entry',
            ]);
    }

    public function test_new_row_numbers_continue_the_section_even_when_the_worksheet_is_filtered(): void
    {
        $this->actingAs($this->createUserWithRole('Technician', ['ec_access' => true]));
        EcRegisterEntry::query()->create([
            'type' => 'CONC', 'description' => 'Last imported concession',
            'form_line' => 1632, 'sample_key' => 'form-120:1641',
        ]);
        EcRegisterEntry::query()->create([
            'type' => 'RDA', 'description' => 'Separate section', 'form_line' => 8000,
        ]);
        $legacy = EcRegisterEntry::query()->create(['type' => 'CONC', 'description' => 'Old unnumbered row']);

        $migration = require database_path('migrations/2026_12_09_235900_number_unnumbered_ec_register_rows.php');
        $migration->up();
        $migration->up();
        $this->assertSame(1633, $legacy->refresh()->form_line);
        $this->assertSame(1633, $legacy->events()->sole()->details['after']['form_line']);

        $draft = ['inline' => 1, 'draft_token' => str_repeat('c', 32), 'notes' => 'New concession'];
        $url = route('ec.register.store', ['q' => 'not in the current results']);
        $first = $this->postJson($url, $draft)->assertOk()->assertJsonPath('visible', false)->json('row');
        $this->assertStringContainsString('data-ec-field="form_line" data-ec-value="1634"', $first);
        $this->postJson($url, $draft)->assertOk()->assertJsonPath('row', $first);

        $draft['draft_token'] = str_repeat('d', 32);
        $next = $this->postJson($url, $draft)->assertOk()->json('row');
        $this->assertStringContainsString('data-ec-field="form_line" data-ec-value="1635"', $next);

        $this->deleteJson(route('ec.register.destroy', $legacy->id), ['version' => $legacy->version])->assertNoContent();
        $draft['draft_token'] = str_repeat('e', 32);
        $afterGap = $this->postJson($url, $draft)->assertOk()->json('row');
        $this->assertStringContainsString('data-ec-field="form_line" data-ec-value="1636"', $afterGap);
        $this->assertTrue(EcRegisterEntry::query()->where('form_line', 1635)->exists());

        $last = EcRegisterEntry::query()->where('form_line', 1636)->sole();
        $this->deleteJson(route('ec.register.destroy', $last->id), ['version' => $last->version])->assertNoContent();
        $draft['draft_token'] = str_repeat('f', 32);
        $afterRemovingLast = $this->postJson($url, $draft)->assertOk()->json('row');
        $this->assertStringContainsString('data-ec-field="form_line" data-ec-value="1636"', $afterRemovingLast);
    }

    public function test_worksheet_loads_all_rows_in_entry_order_and_supports_instant_blank_selection(): void
    {
        $this->actingAs($this->createUserWithRole('Technician', ['ec_access' => true]));
        for ($index = 82; $index >= 1; $index--) {
            $entry = new EcRegisterEntry([
                'description' => 'Worksheet record '.$index, 'type' => 'CONC',
                'workorder_number' => ($index % 2 ? 'W' : 'WO').(900000 + $index).'A',
            ]);
            $entry->forceFill(['created_at' => match (true) {
                $index >= 43 => null,
                $index === 1 => '2026-12-06 09:00:00',
                default => '2026-12-08 10:00:00',
            }])->save();
        }
        $all = $this->getJson(route('ec.register.index', ['columns' => ['A' => 'i', 'B' => 'i']]))
            ->assertOk()->assertJsonPath('total', 82)->assertJsonPath('next', null);
        $readOrder = function ($response): array {
            preg_match_all('/data-ec-field="workorder_number" data-ec-value="WO?(\d+)A"/', $response->json('rows.CONC'), $sorts);
            return array_map('intval', $sorts[1]);
        };
        $this->assertSame(
            [...range(900082, 900043), 900001, ...range(900042, 900002)],
            $readOrder($all)
        );
        $this->getJson(route('ec.register.index', ['columns' => ['I' => 'i']]))->assertOk()->assertJsonPath('total', 0);
        $this->getJson(route('ec.register.index', ['columns' => ['I' => 'i'.substr(hash('sha256', ''), 0, 32)]]))
            ->assertOk()->assertJsonPath('total', 82);

        $this->travelTo(now()->setDate(2026, 12, 9)->startOfDay(), function (): void {
            $workorder = $this->createWorkorder(['number' => 120001]);
            $this->postJson(route('ec.register.store'), [
                'inline' => 1, 'draft_token' => str_repeat('b', 32), 'workorder_number' => (string) $workorder->number,
            ])->assertOk()->assertJsonPath('total', 83);

            $rows = $this->getJson(route('ec.register.index'))->assertOk()->assertJsonPath('total', 83)->json('rows.CONC');
            preg_match_all('/data-ec-field="workorder_number" data-ec-value="([^"]+)"/', $rows, $numbers);
            $this->assertSame(['W900003A', 'WO900002A', 'W 120001'], array_slice($numbers[1], -3));
        });
    }
}
