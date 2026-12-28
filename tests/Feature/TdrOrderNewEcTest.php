<?php

namespace Tests\Feature;

use App\Models\{EcRegisterEntry, Necessary, Process, ProcessName, Tdr, TdrProcess, Workorder};
use App\Services\EcTdrReconciliation;
use Illuminate\Support\Str;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Testing\TestResponse;
use Tests\{BuildsDomainData, TestCase};

class TdrOrderNewEcTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_order_new_archives_a_blank_standalone_ec_with_an_audit_event(): void
    {
        $actor = $this->createUserWithRole('Admin');
        $this->actingAs($actor);
        $order = $this->createWorkorder(['user_id' => $actor->id]);
        $tdr = $this->repair($order);
        $ec = $this->addProcess($tdr, 'EC');
        $card = $ec->ecRegisterEntry()->sole();

        $this->orderNew($tdr)->assertOk()->assertJsonPath('success', true);

        $this->assertTrue($tdr->fresh()->isOrderNew());
        $this->assertDatabaseMissing('tdr_processes', ['id' => $ec->id]);
        $this->assertSoftDeleted($card);
        $deletion = $card->events()->where('action', 'Deleted')->sole();
        $this->assertSame($actor->id, $deletion->user_id);
        $this->assertSame($ec->id, $deletion->details['tdr_process_id']);
    }

    public function test_order_new_requires_cancelling_a_machining_request_in_the_machining_editor(): void
    {
        $actor = $this->createUserWithRole('Technician');
        $this->actingAs($actor);
        $order = $this->createWorkorder(['user_id' => $actor->id, 'new_parts' => false]);
        $tdr = $this->repair($order);
        $this->ecProcessName();
        $machining = $this->addProcess($tdr, 'Machining');
        $repairs = TdrProcess::normalizeStoredProcessIds($machining->processes);
        $edit = fn (array $requests) => $this->putJson(route('tdr-processes.update', $machining), [
            'tdrs_id' => $tdr->id,
            'edit_ec_requests' => true,
            'ec_request_specs' => $requests,
            'processes' => [['process_names_id' => $machining->process_names_id, 'process' => $repairs]],
        ]);
        $edit($repairs)->assertOk();
        $ec = $machining->machiningEcRequests()->sole();
        $card = $ec->ecRegisterEntry()->sole();

        $this->orderNew($tdr)->assertUnprocessable()->assertJsonValidationErrors('rows')
            ->assertJsonPath('errors.rows.0', 'To cancel this request, open Edit Machining for the repair.');
        $this->assertFalse($tdr->fresh()->isOrderNew());
        $this->assertFalse((bool) $order->fresh()->new_parts);
        $this->assertSame($ec->id, $machining->machiningEcRequests()->sole()->id);
        $this->assertNotSoftDeleted($card);

        $edit([])->assertOk();
        $this->assertSoftDeleted($card);
        $this->orderNew($tdr)->assertOk();
        $this->assertTrue($tdr->fresh()->isOrderNew());
        $this->assertDatabaseMissing('tdr_processes', ['id' => $machining->id]);
    }

    public function test_order_new_rolls_back_the_whole_route_if_an_ec_has_documents(): void
    {
        Storage::fake('private');
        $actor = $this->createUserWithRole('Admin');
        $this->actingAs($actor);
        $order = $this->createWorkorder(['user_id' => $actor->id, 'new_parts' => false]);
        $tdr = $this->repair($order);
        $draft = $this->addProcess($tdr, 'EC');
        $prepared = $this->addProcess($tdr, 'EC');
        $draftCard = $draft->ecRegisterEntry()->sole();
        $preparedCard = $prepared->ecRegisterEntry()->sole();
        $this->assertNotSame($draftCard->id, $preparedCard->id);
        $pdf = $this->attachPdf($preparedCard, 'preparation');

        $this->orderNew($tdr)->assertUnprocessable()->assertJsonValidationErrors('rows');

        $this->assertFalse($tdr->fresh()->isOrderNew());
        $this->assertFalse((bool) $order->fresh()->new_parts);
        $this->assertSame($draft->id, $draftCard->fresh()->tdr_process_id);
        $this->assertNotSoftDeleted($draftCard);
        $this->assertFalse($draftCard->events()->where('action', 'Deleted')->exists());
        $this->assertSame($prepared->id, $preparedCard->fresh()->tdr_process_id);
        $this->assertNotSoftDeleted($preparedCard);
        $this->assertSame($pdf, $preparedCard->documents()->sole()->id);
        $this->assertSame(2, $tdr->tdrProcesses()->count());
    }

    public function test_order_new_retains_the_answered_request_original_and_revision_without_relinking(): void
    {
        Storage::fake('private');
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin);
        $order = $this->createWorkorder(['user_id' => $admin->id, 'new_parts' => false]);
        $tdr = $this->repair($order);
        $this->ecProcessName();
        $machining = $this->addProcess($tdr, 'Machining');
        $repairs = TdrProcess::normalizeStoredProcessIds($machining->processes);
        $edit = fn (array $requests) => $this->putJson(route('tdr-processes.update', $machining), [
            'tdrs_id' => $tdr->id, 'edit_ec_requests' => true, 'ec_request_specs' => $requests,
            'processes' => [['process_names_id' => $machining->process_names_id, 'process' => $repairs]],
        ]);
        $edit($repairs)->assertOk();
        $ec = $machining->machiningEcRequests()->sole();
        $card = $ec->ecRegisterEntry()->sole();
        $tdr->update(['serial_number' => 'ORIGINAL-SN']);
        $this->patchJson(route('ec.register.update', $card), [
            'inline' => true, 'version' => $card->version, 'sent_on' => '2026-12-08',
            'issue_date' => '2026-12-09', 'approval_number' => 'EC-ORIGINAL', 'notes' => 'Measure again',
        ])->assertOk();
        $ids = [];
        foreach (['preparation', 'send', 'received'] as $direction) {
            $ids[] = $this->attachPdf($card, $direction);
        }
        $this->post(route('ec.register.revisions.store', $card), [
            'creation_token' => (string) Str::uuid(), 'sent_on' => '2026-12-10',
        ])->assertOk();
        $revision = $card->revisions()->sole();
        $this->orderNew($tdr)->assertUnprocessable()->assertJsonValidationErrors('rows');
        $this->post(route('ec.register.revisions.update', [$card, $revision]), [
            '_method' => 'PATCH', 'version' => $revision->version, 'approval_number' => 'OEM-REPLACE',
            'received_on' => '2026-12-11', 'notes' => 'Scrap and replace',
            'received' => [UploadedFile::fake()->createWithContent('replace.pdf', "%PDF-1.4\n% Replace\n")],
        ])->assertOk();
        $edit([])->assertUnprocessable();
        $technician = $this->createUserWithRole('Technician');
        $this->flushSession()->actingAs($technician);
        $this->assertFalse($technician->can('ec.access'));
        $this->assertSame($ec->id, $card->fresh()->tdr_process_id);
        $this->assertFalse((bool) $order->fresh()->new_parts);
        $this->orderNew($tdr)->assertOk();
        $this->assertTrue($tdr->fresh()->isOrderNew());
        $this->assertTrue((bool) $order->fresh()->new_parts);
        $this->assertTrue(Tdr::prlParts($order->id, $tdr->fresh()->necessaries_id)->whereKey($tdr->id)->exists());
        $this->assertFalse(Tdr::visibleInActiveTable()->whereKey($tdr->id)->exists());
        $this->assertFalse($tdr->tdrProcesses()->exists());
        $closed = EcRegisterEntry::visible()->findOrFail($card->id);
        $this->assertSame($card->form_line, $closed->form_line);
        $this->assertSame($card->workorder_id, $closed->workorder_id);
        $this->assertSame($card->affected_part_number, $closed->affected_part_number);
        $this->assertSame('ORIGINAL-SN', $closed->affected_serial_number);
        $this->assertSame('Measure again', $closed->notes);
        $this->assertSame('EC-ORIGINAL', $closed->approval_number);
        $this->assertSame('approved', $closed->status);
        $this->assertNull($closed->tdr_process_id);
        $this->assertSame($technician->id, $closed->orderNewEvent->user_id);
        $this->assertSame($ec->id, $closed->orderNewEvent->details['tdr_process_id']);
        $this->assertSame($revision->id, $closed->revisions()->sole()->id);
        $this->assertSame($ids, $closed->documents()->pluck('id')->all());
        $revisionPdf = $closed->revisionDocuments()->where('custom_properties->ec_register_revision_id', $revision->id)->sole();
        foreach ($closed->documents()->get()->push($revisionPdf) as $document) {
            Storage::disk('private')->assertExists($document->getPathRelativeToRoot());
        }
        $this->get(route('ec.register.edit', $closed))->assertForbidden();
        $this->flushSession()->actingAs($admin);
        $this->get(route('ec.register.index'))->assertOk()->assertSee('EC-ORIGINAL')
            ->assertViewHas('worksheetRows', fn ($rows) => $rows->sole()['orderNew'] === true);
        $this->get(route('ec.register.edit', $closed))->assertOk()->assertSee('Repair closed · Order New')
            ->assertSee('Repair specification')->assertSee('ORIGINAL-SN')->assertDontSee('+ Add revision');
        $this->get(route('ec.register.edit', ['entry' => $closed, 'revision' => $revision->id]))
            ->assertOk()->assertSee('OEM-REPLACE')->assertSee('Scrap and replace')->assertSee('replace.pdf');
        $this->orderNew($tdr)->assertOk();
        $this->assertSame(1, $closed->orderNewEvent()->count());
        $other = $this->repair($order);
        $other->update(['component_id' => $tdr->component_id, 'serial_number' => 'ORIGINAL-SN']);
        $otherEc = $other->tdrProcesses()->create(['process_names_id' => $ec->process_names_id,
            'processes' => [], 'standalone_ec_only' => true, 'ec' => true]);
        $row = app(EcTdrReconciliation::class)->rows()->firstWhere('candidate_id', $otherEc->id);
        $this->assertSame('Missing', $row['status']);
        $this->assertTrue($row['linkable']->isEmpty());
    }

    public function test_only_a_received_pdf_counts_as_a_reply_and_the_closed_card_cannot_be_removed(): void
    {
        Storage::fake('private');
        $actor = $this->createUserWithRole('Admin');
        $this->actingAs($actor);
        $order = $this->createWorkorder(['user_id' => $actor->id]);
        $part = $this->repair($order);
        $card = $this->addProcess($part, 'EC')->ecRegisterEntry()->sole();
        $card->update(['approval_number' => 'OEM-123', 'sent_on' => '2026-12-10', 'status' => 'sent']);
        $this->attachPdf($card, 'send');
        $this->orderNew($part)->assertUnprocessable();
        $this->attachPdf($card, 'received');
        $this->orderNew($part)->assertOk();
        $this->deleteJson(route('ec.register.destroy', $card), ['version' => $card->fresh()->version])
            ->assertUnprocessable()->assertJsonValidationErrors('entry');
        $this->assertNotSoftDeleted($card);
        $this->assertSame(2, $card->documents()->count());
    }

    public static function answeredDecisions(): array
    {
        return ['approval' => ['approved', 'OEM-101'], 'denial' => ['rejected', 'Denied by OEM']];
    }

    /** @dataProvider answeredDecisions */
    public function test_order_new_closes_only_the_answered_part_and_keeps_another_part_active(string $status, string $number): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin);
        $order = $this->createWorkorder(['user_id' => $admin->id]);
        $part = $this->repair($order);
        $part->update(['serial_number' => 'BEFORE']);
        $card = $this->addProcess($part, 'EC')->ecRegisterEntry()->sole();
        if ($status !== 'rejected') {
            $card->update(['status' => $status, 'approval_number' => $number]);
            $part->update(['serial_number' => 'AFTER']);
        }
        $second = $this->addProcess($part, 'EC')->ecRegisterEntry()->sole();
        $this->assertNotSame($card->id, $second->id);
        if ($status === 'rejected') {
            $card->update(['status' => $status, 'approval_number' => $number]);
            try {
                $part->update(['serial_number' => 'AFTER']);
                $this->fail('Changing the serial cannot bypass an OEM denial.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertStringContainsString('SCRAP REQUIRED', $e->getMessage());
            }
            $this->assertSame('BEFORE', $part->refresh()->serial_number);
        }
        $second->update(['status' => 'sent', 'sent_on' => '2026-12-10']);
        $other = $this->addProcess($this->repair($order), 'EC');
        $this->orderNew($part)->assertUnprocessable();
        $this->assertFalse($card->orderNewEvent()->exists());
        $this->assertSame($card->tdr_process_id, $card->fresh()->tdr_process_id);
        $second->update(['received_on' => '2026-12-12']);
        if ($status === 'rejected') {
            $this->orderNew($part)->assertUnprocessable();
            $this->assertFalse($part->fresh()->isOrderNew());
            $this->assertSame($card->tdr_process_id, $card->fresh()->tdr_process_id);
            $this->assertFalse($second->orderNewEvent()->exists());
            $this->assertSame(3, EcRegisterEntry::whereBelongsTo($order)->forActiveRoutes()->count());
            return;
        }
        $this->orderNew($part)->assertOk();
        $this->assertSame('BEFORE', $card->fresh()->affected_serial_number);
        $this->assertSame('approved', $card->fresh()->status);
        $this->assertTrue($second->orderNewEvent()->exists());
        $this->assertSame(3, EcRegisterEntry::whereBelongsTo($order)->count());
        $this->assertSame($other->id, EcRegisterEntry::whereBelongsTo($order)->forActiveRoutes()->sole()->tdr_process_id);
    }

    public function test_order_new_keeps_the_legacy_card_visible_after_the_last_machining_ec_route_is_removed(): void
    {
        Storage::fake('private');
        $actor = $this->createUserWithRole('Admin');
        $this->actingAs($actor);
        $order = $this->createWorkorder(['user_id' => $actor->id]);
        $first = $this->repair($order);
        $second = $this->repair($order);
        $first->forceFill(['standalone_ec_workflow' => false])->save();
        $second->forceFill(['standalone_ec_workflow' => false])->save();
        $this->ecProcessName();
        $this->addProcess($first, 'Machining (EC)');
        $this->addProcess($second, 'Machining (EC)');
        // Run queued after-commit callbacks without committing the test transaction.
        $flushCallbacks = fn () => app('db.transactions')->commit(DB::connection()->getName());
        $flushCallbacks();
        $card = EcRegisterEntry::whereBelongsTo($order)->managedByMachining()->sole();
        $this->patchJson(route('ec.register.update', $card), [
            'inline' => true,
            'version' => $card->version,
            'sent_on' => '2026-12-08',
            'issue_date' => '2026-12-09',
            'approval_number' => 'EC-LEGACY-1',
        ])->assertOk();
        $pdf = $this->attachPdf($card, 'received');

        $this->deleteJson(route('tdrs.destroy', $first))->assertUnprocessable();
        $this->assertTrue($first->tdrProcesses()->exists());
        $this->orderNew($first)->assertOk();
        $flushCallbacks();
        $this->assertTrue($first->fresh()->isOrderNew());
        $this->assertFalse($first->tdrProcesses()->exists());
        $this->assertTrue($second->tdrProcesses()->exists());
        $this->assertNotSoftDeleted($card);

        $this->orderNew($second)->assertOk();
        $flushCallbacks();
        $this->assertTrue($second->fresh()->isOrderNew());
        $this->assertFalse($second->tdrProcesses()->exists());
        $this->assertNotSoftDeleted($card);
        $closed = $card->fresh();
        $this->assertTrue($closed->orderNewEvent()->exists());
        $this->assertSame('EC-LEGACY-1', $closed->approval_number);
        $this->assertSame('2026-12-09', $closed->issue_date->toDateString());
        $document = $closed->documents()->sole();
        $this->assertSame($pdf, $document->id);
        Storage::disk('private')->assertExists($document->getPathRelativeToRoot());
    }

    private function repair(Workorder $order): Tdr
    {
        return Tdr::create([
            'workorder_id' => $order->id,
            'component_id' => $this->createComponent($order->unit->manual)->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Repair'])->id,
            'qty' => 1,
            'use_process_forms' => true,
        ]);
    }

    private function orderNew(Tdr $tdr): TestResponse
    {
        return $this->putJson(route('tdrs.update', $tdr), [
            'workorder_id' => $tdr->workorder_id,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Order New'])->id,
        ]);
    }

    private function ecProcessName(): ProcessName
    {
        return ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC', 'form_number' => 'EC']);
    }

    private function addProcess(Tdr $tdr, string $identity): TdrProcess
    {
        $name = match ($identity) {
            'EC' => $this->ecProcessName(),
            'Machining' => ProcessName::whereIdentityName('Machining')->firstOrFail(),
            'Machining (EC)' => ProcessName::firstOrCreate(['name' => $identity], ['process_sheet_name' => 'MACHINING']),
        };
        $repair = Process::create(['process_names_id' => $name->id, 'process' => 'Repair specification']);
        $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $tdr->id, 'processes' => [[
            'process_names_id' => $name->id, 'processes' => [$repair->id], 'ec' => $identity === 'Machining (EC)',
        ]]])->assertOk();

        return $tdr->tdrProcesses()->where('process_names_id', $name->id)->reorder('id', 'desc')->firstOrFail();
    }

    private function attachPdf(EcRegisterEntry $card, string $direction): int
    {
        return $this->postJson(route('ec.register.upload', $card), [
            'direction' => $direction,
            'pdf' => UploadedFile::fake()->createWithContent('concession.pdf', "%PDF-1.4\n% Test concession\n"),
        ])->assertOk()->json('id');
    }
}
