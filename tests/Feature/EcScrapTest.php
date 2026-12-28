<?php

namespace Tests\Feature;

use App\Models\{Code, EcRegisterEntry, Necessary, ProcessName, Tdr};
use App\Services\{EcScrap, EcStandaloneRegister, WorkorderPartsList};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\{BuildsDomainData, TestCase};

class EcScrapTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    private function fixture(bool $access = true): array
    {
        $tech = $this->createUserWithRole('Technician');
        $this->actingAs($access ? $this->createUserWithRole('Manager', ['ec_access' => true]) : $tech);
        $wo = $this->createWorkorder(['user_id' => $tech->id, 'scope_type' => 'full_unit']);
        $part = $this->createComponent($wo->unit->manuals, ['ipl_num' => '1-270', 'units_assy' => 2]);
        Necessary::firstOrCreate(['name' => 'Order New']);
        $tdr = Tdr::create([
            'workorder_id' => $wo->id, 'component_id' => $part->id, 'serial_number' => 'SN-001',
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR, 'qty' => 1, 'use_tdr' => true, 'use_process_forms' => true,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Repair'])->id,
            'codes_id' => Code::firstOrCreate(['name' => 'Damage'])->id,
        ]);

        return [$tdr, $this->card($tdr), $tech];
    }

    private function card(Tdr $part): EcRegisterEntry
    {
        $register = app(EcStandaloneRegister::class);
        $ec = $register->insertProcess($part, [
            'process_names_id' => ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC'])->id,
            'processes' => [],
        ]);
        $register->createDraft($ec, $part, auth()->user());

        return EcRegisterEntry::where('tdr_process_id', $ec->id)->sole();
    }

    private function confirmData(array $prompt, string $decision): array
    {
        return ['confirmed' => 1, 'decision' => $decision, 'token' => $prompt['token'],
            'scrap_reason' => $prompt['reason'], 'revision_id' => $prompt['revision_id'], 'scrapped_on' => today()->toDateString()];
    }

    private function correctionFixture(): array
    {
        \Illuminate\Support\Facades\Storage::fake('private');
        [$part, $entry, $tech] = $this->fixture();
        $entry->update(['status' => 'rejected', 'approval_number' => 'EC-12345',
            'approval_choice' => ['label' => 'Denied by OEM', 'action' => 'rejected']]);
        $this->postJson(route('ec.register.upload', $entry), ['direction' => 'preparation',
            'pdf' => \Illuminate\Http\UploadedFile::fake()->createWithContent('evidence.pdf', "%PDF-1.4\n% EC\n")])->assertOk();
        $entry->refresh();
        $request = ['stage' => 'review', 'result' => 'withdraw', 'entry_version' => $entry->version,
            'version' => $entry->version, 'media_id' => $entry->documents()->sole()->id, 'reason' => 'Wrong work order on the letter'];

        return [$part, $entry, $tech, route('ec.register.correct-oem', $entry), $request];
    }

    public function test_oem_correction_requires_review_of_exact_decision_and_keeps_evidence(): void
    {
        [$part, $entry, $tech, $url, $request] = $this->correctionFixture();
        $this->get(route('ec.register.edit', $entry))->assertOk()->assertSee('Correct OEM Decision')
            ->assertDontSee('data-ec-clear-choice', false);
        foreach (['media_id' => 999999, 'reason' => '', 'result' => 'approved'] as $key => $value) {
            $this->postJson($url, [$key => $value] + $request)->assertUnprocessable();
        }
        $review = $this->postJson($url, $request)->assertOk()->assertJsonPath('result', 'Draft')->json();
        $this->assertSame('Denied by OEM', $entry->refresh()->approvalLabel());
        $this->assertSame('SCRAP REQUIRED', \App\Services\EcRepairHold::forPart($part->id)['label']);
        $confirm = ['stage' => 'confirm', 'token' => $review['token'], 'confirmed' => 1] + $request;
        $this->postJson($url, ['confirmed' => 0] + $confirm)->assertUnprocessable();
        $this->postJson($url, ['reason' => 'Edited after review'] + $confirm)->assertConflict();
        $this->postJson($url, ['result' => 'customer'] + $confirm)->assertConflict();
        $this->postJson($url, $confirm)->assertOk();
        $this->postJson($url, $confirm)->assertConflict();
        $this->assertNull(\App\Services\EcRepairHold::forPart($part->id));
        $this->assertSame('draft', $entry->refresh()->status);
        $this->assertSame('EC-12345', $entry->approval_number);
        $this->assertNull($entry->approval_choice);
        $this->assertFalse($part->refresh()->isScrapped());
        $this->assertEmpty(app(WorkorderPartsList::class)->rows($part->workorder));
        $event = $entry->events()->where('action', 'OEM decision corrected')->sole();
        $this->assertSame(auth()->id(), $event->user_id);
        $this->assertSame('Denied by OEM', $event->details['before']['approval_choice']['label']);
        $this->assertSame('draft', $event->details['after']['status']);
        $this->assertSame($request['reason'], $event->details['review']['reason']);
        $this->assertSame($request['media_id'], $event->details['media_id']);
        $this->assertSame('ec_oem_corrected', $tech->notifications()->sole()->data['event']);
        $this->deleteJson(route('ec.register.documents.destroy', [$entry, $request['media_id']]))
            ->assertUnprocessable()->assertJsonValidationErrors('document');
        $this->assertSame($request['media_id'], $entry->documents()->sole()->id);
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Admin', ['ec_access' => true]));
        $this->get(route('ec.register.edit', $entry))->assertOk()->assertSee($request['reason'])->assertDontSee('data-correct-oem', false);
    }

    public function test_oem_correction_rechecks_other_refusals_and_retains_sent_date(): void
    {
        [$part, $entry, , $url, $request] = $this->correctionFixture();
        $entry->update(['sent_on' => '2026-12-15']);
        $token = $this->postJson($url, $request)->assertOk()->assertJsonPath('result', 'Sent')->json('token');
        $other = $entry->revisions()->make();
        $other->forceFill(['number' => 1, 'creation_token' => (string) Str::uuid(),
            'approval_choice' => ['label' => 'Denied by OEM', 'action' => 'rejected']])->save();
        $confirm = ['stage' => 'confirm', 'confirmed' => 1] + $request;
        $this->postJson($url, ['token' => $token] + $confirm)->assertConflict();
        $preview = $this->postJson($url, $request)->assertOk()->json();
        $this->assertStringContainsString('SCRAP REQUIRED', $preview['effect']);
        $this->postJson($url, ['token' => $preview['token']] + $confirm)->assertOk();
        $this->assertSame('sent', $entry->refresh()->status);
        $this->assertSame('2026-12-15', $entry->sent_on->toDateString());
        $this->assertSame($other->id, \App\Services\EcRepairHold::forPart($part->id)['revision']);
    }

    public function test_oem_correction_permissions_staleness_and_existing_disposition(): void
    {
        [$part, $entry, $tech, $url, $request] = $this->correctionFixture();
        $actor = auth()->user();
        $this->flushSession();
        $this->actingAs($tech)->postJson($url, $request)->assertForbidden();
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Team Leader', ['ec_access' => true]));
        $this->get(route('ec.register.edit', $entry))->assertOk()->assertDontSee('data-correct-oem', false);
        $this->postJson($url, $request)->assertForbidden();
        $this->flushSession();
        $this->actingAs($actor);
        $this->postJson($url, ['version' => 999] + $request)->assertConflict();
        $part->workorder->forceFill(['done_at' => now()])->saveQuietly();
        $this->postJson($url, $request)->assertConflict();
        $part->workorder->forceFill(['done_at' => null])->saveQuietly();
        $token = $this->postJson($url, $request)->assertOk()->json('token');
        $prompt = EcScrap::prompt($entry, null);
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'scrap_only'))->assertOk();
        $this->postJson($url, ['stage' => 'confirm', 'confirmed' => 1, 'token' => $token] + $request)->assertConflict();
        $this->assertSame('Denied by OEM', $entry->refresh()->approvalLabel());
        $this->assertTrue($part->refresh()->isScrapped());
    }

    public function test_oem_correction_on_revision_keeps_original_and_requires_its_own_pdf(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private');
        [$part, $entry] = $this->fixture();
        $this->actingAs($this->createUserWithRole('Admin', ['ec_access' => true]));
        $pdf = fn () => \Illuminate\Http\UploadedFile::fake()->createWithContent('letter.pdf', "%PDF-1.4\n% EC\n");
        $this->postJson(route('ec.register.upload', $entry), ['direction' => 'preparation', 'pdf' => $pdf()])->assertOk();
        $this->postJson(route('ec.register.revisions.store', $entry), [
            'creation_token' => (string) Str::uuid(), 'received' => [$pdf()],
            'approval_choice' => 'Denied by OEM', 'approval_choices_revision' => 0,
        ])->assertOk();
        $rev = $entry->refresh()->revisions()->sole();
        $url = route('ec.register.correct-oem', $entry);
        $request = ['stage' => 'review', 'result' => 'customer', 'entry_version' => $entry->version, 'revision_id' => $rev->id,
            'version' => $rev->version, 'media_id' => $entry->revisionDocuments()->sole()->id, 'reason' => 'Customer letter, misread sender'];
        $this->get(route('ec.register.edit', ['entry' => $entry, 'revision' => $rev->id]))->assertOk()->assertSee('Correct OEM Decision');
        $this->get(route('ec.register.edit', $entry))->assertOk()->assertDontSee('data-correct-oem', false);
        $this->postJson($url, ['media_id' => $entry->documents()->sole()->id] + $request)->assertUnprocessable();
        $token = $this->postJson($url, $request)->assertOk()->assertJsonPath('result', 'Declined by customer')->json('token');
        $this->postJson($url, ['stage' => 'confirm', 'confirmed' => 1, 'token' => $token] + $request)->assertOk();
        $this->assertSame('REPAIR ON HOLD', \App\Services\EcRepairHold::forPart($part->id)['label']);
        $this->assertSame('Declined by customer', $rev->refresh()->approval_choice['label']);
        $this->assertSame('draft', $entry->refresh()->status);
        $this->assertSame($rev->id, $entry->events()->where('action', 'OEM decision corrected')->sole()->details['revision_id']);
        $this->deleteJson(route('ec.register.revisions.destroy', [$entry, $rev]),
            ['version' => $rev->version, 'pdf_count' => 1])->assertUnprocessable();
    }

    public function test_ec_part_processes_show_only_linked_route_and_distinguish_sending_from_performance(): void
    {
        [$part, $entry, $tech] = $this->fixture();
        $url = route('ec.register.part-processes', $entry);
        $this->get(route('ec.register.edit', $entry))->assertOk()->assertSee('data-part-processes="'.$url.'"', false);
        $this->get($url)->assertOk()->assertDontSee('Traveler #')->assertDontSee('Scrapped');
        $vendor = \App\Models\Vendor::create(['name' => 'QA Plating']);
        $add = function ($name, $position, $attributes) use ($part) {
            return $part->tdrProcesses()->create($attributes + [
                'process_names_id' => ProcessName::firstOrCreate(['name' => $name], ['process_sheet_name' => $name])->id,
                'processes' => [], 'sort_order' => $position,
            ]);
        };
        $dispatch = ['vendor_id' => $vendor->id, 'in_traveler' => true, 'traveler_group' => 2, 'repair_order' => 'R9710'];
        $a = $add('Shot peening', 2, $dispatch);
        $b = $add('Passivation', 3, $dispatch);
        $add('Paint', 4, ['repair_order' => 'AT', 'date_start' => '2026-01-03', 'date_finish' => '2026-01-04']);
        $add('NDT-4', 5, ['ignore_row' => true, 'repair_order' => 'HIDDEN-RO']);
        $other = $part->replicate();
        $other->serial_number = 'OTHER-SERIAL';
        $other->save();
        $other->tdrProcesses()->create(['process_names_id' => $a->process_names_id, 'processes' => [], 'repair_order' => 'OTHER-RO']);
        $this->get(route('ec.register.part-processes', [$entry, $other]))->assertNotFound();
        $this->get($url)->assertOk()->assertSee('Not sent')->assertSee('Completed')->assertSee('04/Jan/2026')
            ->assertDontSee('OTHER-RO')->assertDontSee('HIDDEN-RO')->assertDontSee('No return recorded');
        foreach ([$a, $b] as $step) $step->update(['date_start' => '2026-01-05']);
        $this->get($url)->assertOk()->assertSee('Traveler #2')->assertSee('QA Plating')->assertSee('R9710')
            ->assertSee('aria-expanded="false" data-traveler-toggle="2"', false)
            ->assertSee('data-traveler-member="2" hidden', false)
            ->assertSee('05/Jan/2026')->assertSee('No return recorded')->assertDontSee('Not performed');
        $a->update(['date_finish' => '2026-01-06']);
        $this->get($url)->assertOk()->assertSee('Check dates / RO')->assertSee('No return recorded');
        $b->update(['date_finish' => '2026-01-06']);
        $this->get($url)->assertOk()->assertSee('>Returned<', false)->assertDontSee('No return recorded')
            ->assertDontSee('Not performed')->assertDontSee('<input', false);
        $entry->update(['status' => 'rejected', 'approval_number' => 'Declined by customer']);
        $prompt = EcScrap::prompt($entry->fresh());
        $this->get($url)->assertOk()->assertSee('REPAIR ON HOLD');
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'scrap_only') + [
            'traveler_performed' => [2 => [$a->id => 1, $b->id => 0]],
        ])->assertOk();
        $this->get($url)->assertOk()->assertSee('Scrapped')->assertSee('1/2 performed')
            ->assertSee('>Returned<', false)->assertSee('>Performed<', false)->assertSee('Not performed')
            ->assertSee('Scrap basis')->assertSee('Declined by customer');
        $this->assertSame('2026-01-06', $b->fresh()->date_finish->toDateString());
        $this->flushSession();
        $this->actingAs($tech)->getJson($url)->assertForbidden();
    }

    public function test_process_view_identifies_the_scrap_operation_inside_its_returned_traveler(): void
    {
        [$part, $entry] = $this->fixture();
        $make = fn ($name, $order, $group) => $part->tdrProcesses()->create([
            'process_names_id' => ProcessName::firstOrCreate(['name' => $name], ['process_sheet_name' => $name])->id,
            'processes' => [], 'sort_order' => $order, 'in_traveler' => true, 'traveler_group' => $group,
            'date_start' => today()->subDay(), 'date_finish' => today(), 'repair_order' => 'T'.$group,
        ]);
        $ndt = $make('NDT-1', 2, 1);
        $shot = $make('Shot peening', 3, 1);
        $pass = $make('Passivation', 4, 1);
        $make('Silver plating', 5, 2);
        $url = route('ec.register.part-processes', $entry);
        $this->get($url)->assertOk()->assertSee('Returned')->assertDontSee('Scrap basis')->assertDontSee('>Performed<', false);
        $input = ['basis' => 'process', 'process_id' => $shot->id, 'scrap_reason' => 'Damage during shot peening',
            'traveler_performed' => [1 => [$ndt->id => 1, $shot->id => 1, $pass->id => 0]]];
        $this->patchJson(route('tdrs.scrap', $part), $input)->assertOk();
        $page = $this->get($url)->assertOk()
            ->assertSeeInOrder(['Traveler #1', '2/3 performed', 'Scrap basis · Shot peening', 'Returned',
                'NDT-1', 'Performed', 'Shot peening', 'Scrap basis', 'Performed', 'Passivation', 'Not performed', 'Traveler #2']);
        $this->assertSame(1, substr_count($page->getContent(), 'data-traveler-basis'));
        $this->assertSame(1, substr_count($page->getContent(), 'Scrap basis ·'));
        $scrapId = DB::table('tdr_scraps')->where('tdr_id', $part->id)->value('id');
        $this->patchJson(route('tdrs.edit-scrap', $part), [
            'scrap_id' => $scrapId, 'version' => 0, 'process_id' => $ndt->id,
            'scrap_reason' => 'Failed NDT', 'traveler_performed' => [1 => [$ndt->id => 1, $shot->id => 0, $pass->id => 0]],
        ] + $input)->assertOk();
        $this->get($url)->assertSee('1/3 performed')->assertSee('Scrap basis · NDT-1')->assertDontSee('Scrap basis · Shot peening');
        $this->patchJson(route('tdrs.undo-scrap', $part), ['scrap_id' => $scrapId, 'undo_reason' => 'Test'])->assertOk();
        $this->get($url)->assertSee('Returned')->assertDontSee('Scrap basis')->assertDontSee('1/3 performed');
    }

    public function test_worksheet_and_card_share_process_history_for_both_concessions(): void
    {
        [$part, $first] = $this->fixture();
        $second = $this->card($part);
        $first->update(['sent_on' => '2026-03-24', 'issue_date' => '2026-04-13', 'approval_number' => 'EDE-TD 2026-00393697']);
        $second->update(['sent_on' => '2026-04-28', 'issue_date' => '2026-11-17', 'approval_number' => 'EDE-TD 2026-00464058']);
        $this->get(route('ec.register.index'))->assertOk()->assertSee('data-ec-row-processes=', false)
            ->assertSee('data-part-route', false);
        foreach ([$first, $second] as $key => $entry) {
            $page = $this->get(route('ec.register.part-processes', $entry))->assertOk()
                ->assertSee('Concession #'.($key + 1).' · Selected')
                ->assertSeeInOrder(['EDE-TD 2026-00393697', 'Sec '.$first->form_line, 'EDE-TD 2026-00464058', 'Sec '.$second->form_line])
                ->assertSee('Sec '.$first->form_line.' · Original')->assertSee('Sec '.$second->form_line.' · Original')
                ->assertSee('24/Mar/2026')->assertSee('13/Apr/2026')->assertSee('28/Apr/2026')->assertSee('17/Nov/2026');
            $this->assertSame(1, substr_count($page->getContent(), 'data-current-ec'));
        }
        $second->update(['affected_serial_number' => 'OTHER']);
        $this->get(route('ec.register.part-processes', $first))->assertDontSee('Sec '.$second->form_line.' · Original');
    }

    public function test_process_view_explains_missing_links_without_guessing_by_part_number(): void
    {
        [$part, $entry] = $this->fixture();
        $url = route('ec.register.part-processes', $entry);
        $part->tdrProcesses()->update(['ignore_row' => true]);
        $this->get($url)->assertOk()->assertSee('No repair processes recorded');
        $part->tdrProcesses()->update(['ignore_row' => false]);
        $entry->update(['tdr_process_id' => null]);
        $this->get(route('ec.register.edit', $entry))->assertOk()->assertSee('data-part-processes="'.$url.'"', false);
        $this->get($url)->assertOk()->assertSee('No part linked to this concession')->assertDontSee('Part process history');
        $entry->update(['workorder_id' => null, 'workorder_number' => 'W '.$part->workorder->number]);
        $this->get($url)->assertOk()->assertSee('No work order linked to this concession')->assertDontSee('Part process history');
        $entry->update(['workorder_number' => 'W 99999999']);
        $this->get($url)->assertOk()->assertSee('Work order not found in AVIA')->assertDontSee('Part process history');
        $this->assertNull($entry->fresh()->tdr_process_id);
    }

    private function legacyRow(EcRegisterEntry $entry): array
    {
        return app(\App\Services\EcLegacyDecisions::class)->rows()
            ->sole(fn ($row) => $row['entry']->id === $entry->id);
    }

    public function test_legacy_denial_requires_explicit_evidence_and_does_not_order_or_scrap(): void
    {
        [$part, $entry, $tech] = $this->fixture();
        $entry->update(['status' => 'rejected', 'approval_number' => 'Denied']);
        $page = route('ec.check.index', ['source' => 'legacy']);
        $this->get($page)->assertOk()->assertSee('Review Legacy Decisions')->assertSee('Source needed');
        $this->assertNull(\App\Services\EcRepairHold::forPart($part->id));
        $this->assertSame(0, $tech->notifications()->count());
        $url = route('ec.check.legacy', $entry);
        $payload = ['token' => $this->legacyRow($entry)['token'], 'result' => 'oem', 'confirmed' => 1, 'reference' => 'OEM letter 42'];
        $this->postJson($url, ['confirmed' => 0] + $payload)->assertUnprocessable();
        $this->postJson($url, ['reference' => '  '] + $payload)->assertUnprocessable();
        $this->postJson($url, ['result' => 'historical'] + $payload)->assertUnprocessable();
        $this->post($url, $payload)->assertRedirect($page);
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->assertSame('Denied by OEM', $entry->refresh()->approvalLabel());
        $this->assertSame('SCRAP REQUIRED', $this->legacyRow($entry)['status']);
        $this->assertSame('ec_repair_hold', $tech->notifications()->sole()->data['event']);
        $this->assertFalse($entry->canAddRevision());
        $this->assertFalse($part->fresh()->isScrapped());
        $this->assertEmpty(app(WorkorderPartsList::class)->rows($part->workorder));
        $audit = $entry->events()->where('action', 'Legacy decision reviewed')->sole();
        $this->assertSame('Denied', $audit->details['before']['approval_number']);
        $this->assertSame(auth()->id(), $audit->user_id);
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Admin', ['ec_access' => true]));
        $this->get(route('ec.register.edit', $entry))->assertOk()->assertSee('OEM letter 42')->assertSee('Scrap Part');
    }

    public function test_legacy_review_checks_link_version_permissions_and_closed_work_order(): void
    {
        [$part, $entry, $tech] = $this->fixture();
        $entry->update(['status' => 'rejected', 'approval_number' => 'Denied']);
        $url = route('ec.check.legacy', $entry);
        $payload = ['token' => $this->legacyRow($entry)['token'], 'result' => 'customer', 'confirmed' => 1, 'reference' => 'Customer note'];
        $actor = auth()->user();
        $this->flushSession();
        $this->actingAs($tech)->postJson($url, $payload)->assertForbidden();
        $this->flushSession();
        $this->actingAs($actor);
        $entry->increment('version');
        $this->postJson($url, $payload)->assertUnprocessable();
        $entry->update(['affected_serial_number' => 'DIFFERENT']);
        $row = $this->legacyRow($entry);
        $this->assertSame(['review'], array_keys($row['options']));
        $this->postJson($url, ['token' => $row['token']] + $payload)->assertUnprocessable();
        $entry->update(['affected_serial_number' => $part->serial_number]);
        $part->workorder->forceFill(['done_at' => now()])->saveQuietly();
        $this->assertFalse($entry->fresh()->canAddRevision());
        $payload['token'] = $this->legacyRow($entry)['token'];
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->post($url, ['result' => 'historical'] + $payload)->assertRedirect();
        $this->assertSame('Historical record', $this->legacyRow($entry)['status']);
        $this->assertSame('Denied', $entry->fresh()->approval_number);
        $this->assertSame(0, $tech->notifications()->count());
    }

    public function test_legacy_revision_can_be_reviewed_independently_and_missing_link_is_notes_only(): void
    {
        [$part, $entry, $tech] = $this->fixture();
        $this->postJson(route('ec.register.revisions.store', $entry), [
            'creation_token' => (string) Str::uuid(), 'approval_number' => 'Denied',
        ])->assertOk();
        $rev = $entry->revisions()->sole();
        $payload = ['token' => $this->legacyRow($entry)['token'], 'result' => 'customer', 'confirmed' => 1, 'reference' => 'Quote declined'];
        $url = route('ec.check.legacy', $entry);
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->post($url, ['revision_id' => $rev->id] + $payload)->assertRedirect();
        $this->assertSame('Declined by customer', $rev->fresh()->approval_choice['label']);
        $this->assertSame('draft', $entry->fresh()->status);
        $this->assertSame('REPAIR ON HOLD', $this->legacyRow($entry)['status']);
        $this->assertSame($rev->id, EcScrap::prompt($entry->fresh(), $rev->fresh())['revision_id']);
        $this->assertSame(1, $tech->notifications()->count());
        $other = EcRegisterEntry::create(['type' => 'CONC', 'workorder_id' => $part->workorder_id,
            'status' => 'draft', 'description' => 'Old record', 'approval_number' => 'Declined by customer']);
        $row = $this->legacyRow($other);
        $this->assertSame(['review'], array_keys($row['options']));
        $this->post(route('ec.check.legacy', $other), ['token' => $row['token'], 'result' => 'review'] + $payload)->assertRedirect();
        $this->assertNull($other->refresh()->tdr_process_id);
        $this->assertSame(1, $tech->notifications()->count());
    }

    public function test_legacy_orphan_and_existing_scrap_only_allow_audited_review(): void
    {
        [$part, $entry, $tech] = $this->fixture();
        $orphan = EcRegisterEntry::create(['type' => 'CONC', 'status' => 'rejected',
            'workorder_number' => 'W 900000', 'description' => 'Historical record', 'approval_number' => 'Denied']);
        $row = $this->legacyRow($orphan);
        $payload = ['token' => $row['token'], 'result' => 'oem', 'reference' => 'Historical file', 'confirmed' => 1];
        $this->postJson(route('ec.check.legacy', $orphan), $payload)->assertUnprocessable();
        $this->post(route('ec.check.legacy', $orphan), ['result' => 'historical'] + $payload)->assertRedirect();
        $this->assertNull($orphan->refresh()->workorder_id);
        $this->assertSame('Historical record', $this->legacyRow($orphan)['status']);
        $entry->update(['status' => 'rejected', 'approval_number' => 'Denied by customer']);
        $prompt = EcScrap::prompt($entry->refresh());
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'scrap_only'))->assertOk();
        $row = $this->legacyRow($entry);
        $this->assertNotNull($row['scrapId']);
        $this->post(route('ec.check.legacy', $entry), ['token' => $row['token'], 'result' => 'scrapped'] + $payload)->assertRedirect();
        $this->assertSame('Already scrapped', $this->legacyRow($entry)['status']);
        $this->assertSame(1, DB::table('tdr_scraps')->where('tdr_id', $part->id)->count());
        $this->assertCount(1, $tech->notifications);
    }

    public function test_scrap_reason_edits_preserve_the_ec_decision_and_previous_scrap_text(): void
    {
        [$part, $card] = $this->fixture();
        $this->get(route('ec.register.edit', ['entry' => $card, 'card_window' => 1]))->assertOk()
            ->assertSee('data-scrap-reasons', false)->assertSee('data-reason-edit', false)->assertSee('scrap-reasons.js');
        $this->patchJson(route('scrap-reasons.update'), ['revision' => 0, 'options' => ['Crack detected']])->assertOk();
        $card->update(['status' => 'rejected', 'approval_number' => 'Denied by customer']);
        $prompt = EcScrap::prompt($card->fresh());
        $text = $prompt['reason'].' — Crack detected, see NDT report 47';
        $this->postJson($prompt['url'], ['scrap_reason' => $text] + $this->confirmData($prompt, 'scrap_only'))->assertOk();
        $this->patchJson(route('scrap-reasons.update'), ['revision' => 1, 'options' => []])->assertOk();
        $this->assertSame($text, $part->fresh()->scrap_reason);
        $this->assertDatabaseHas('tdr_scraps', ['tdr_id' => $part->id, 'reason' => $text]);
        $this->assertSame('rejected', $card->fresh()->status);
        $this->assertSame('Denied by customer', $card->fresh()->approval_number);
    }

    public function test_customer_order_requires_confirmation_and_addresses_only_one_serial(): void
    {
        [$part, $card, $tech] = $this->fixture();
        $other = $part->replicate();
        $other->serial_number = 'SN-002';
        $other->save();
        $unrelated = $this->card($other);
        $card->tdrProcess->forceFill(['description' => 'Local Blend-out Repair (Anti-rotation Key)'])->save();
        $older = $this->card($part);
        $older->update(['status' => 'approved', 'approval_number' => 'EC-101', 'ec_fee' => 125]);
        $before = $older->fresh()->getAttributes();
        $prompt = $this->patchJson(route('ec.register.update', $card), [
            'inline' => 1, 'version' => 1, 'approval_choice' => 'Denied by customer', 'approval_choices_revision' => 0,
        ])->assertOk()->assertJsonPath('scrapPrompt.source', 'customer')->json('scrapPrompt');
        $data = $this->confirmData($prompt, 'order_new');
        $this->postJson($prompt['url'], ['confirmed' => 0] + $data)->assertUnprocessable();
        $this->assertFalse($part->refresh()->isScrapped());
        $this->assertEmpty(app(WorkorderPartsList::class)->rows($part->workorder));
        $this->assertSame('ec_repair_hold', $tech->notifications()->sole()->data['event']);
        $this->deleteJson(route('tdrs.destroy', $part))->assertUnprocessable();
        $this->patchJson(route('tdrs.scrap', $part), $data)->assertUnprocessable();
        $response = $this->postJson($prompt['url'], $data)->assertOk()->assertJsonPath('notified', true);
        $this->assertEqualsCanonicalizing([$card->id, $older->id], $response->json('entries'));
        $this->postJson($prompt['url'], $data)->assertConflict();
        $this->assertTrue($part->refresh()->isScrapped());
        $this->assertFalse($other->refresh()->isScrapped());
        $this->assertFalse((bool) EcRegisterEntry::withWorksheetDocuments()->find($unrelated->id)->part_scrapped);
        $this->assertTrue((bool) EcRegisterEntry::withWorksheetDocuments()->find($older->id)->part_scrapped);
        $this->assertSame($before, $older->fresh()->getAttributes());
        $this->assertSame('rejected', $card->refresh()->status);
        $this->assertSame(2, $part->tdrProcesses()->count());
        $replacement = $part->replacedByTdr;
        $this->assertTrue($replacement->isOrderNew());
        $this->assertSame($replacement->id, $response->json('replacement_id'));
        $row = app(WorkorderPartsList::class)->rows($part->workorder)->sole();
        $this->assertSame($replacement->id, $row->tdr_id);
        $this->assertEquals(1, $row->qty);
        $this->assertDatabaseHas('tdr_scraps', ['tdr_id' => $part->id, 'ec_register_entry_id' => $card->id,
            'process_id' => $card->tdr_process_id, 'decision_source' => 'customer', 'replacement_id' => $replacement->id]);
        $this->assertSame(2, $tech->notifications()->count());
        $notice = $tech->notifications()->get()->firstWhere('data.event', 'ec_part_scrapped')->data;
        $this->assertSame('ec_part_scrapped', $notice['event']);
        $this->assertStringContainsString('SN-001', $notice['text']);
        $this->assertStringContainsString('Parts List', $notice['text']);
        $this->get(route('mains.show', $part->workorder_id))->assertOk()
            ->assertSee('data-scrap-note="'.$part->id.'"', false)
            ->assertDontSee('data-scrap-note="'.$other->id.'"', false)
            ->assertSee('Scrap & Order New')->assertSee('Concession — Local Blend-out Repair (Anti-rotation Key)')
            ->assertSee($data['scrap_reason'])->assertSee('EC Sec '.$card->form_line.' · Original')
            ->assertSee('href="'.route('ec.register.edit', $card).'"', false)
            ->assertViewHas('scrapNotes', fn ($notes) => $notes->sole()->decision_source === 'customer');
        $this->deleteJson(route('tdrs.destroy', $part))->assertUnprocessable();
        $this->deleteJson(route('tdrs.destroy', $replacement))->assertUnprocessable();
    }

    public function test_form_120_scrap_correction_requires_ec_access_and_cannot_reassign_the_decision(): void
    {
        [$part, $card] = $this->fixture();
        $manager = auth()->user();
        $card->update(['status' => 'rejected', 'approval_number' => 'Denied by Customer']);
        $prompt = EcScrap::prompt($card);
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'scrap_only'))->assertOk();
        $scrap = DB::table('tdr_scraps')->where('tdr_id', $part->id)->sole();
        $data = ['scrap_id' => $scrap->id, 'version' => 0, 'scrap_reason' => 'Corrected report'];
        $url = route('tdrs.edit-scrap', $part);
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Team Leader')->fresh());
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()->assertDontSee('Edit Scrap');
        $this->patchJson($url, $data)->assertForbidden();
        $this->flushSession();
        $this->actingAs($manager->fresh());
        $this->patchJson($url, ['basis' => 'cleaning'] + $data)->assertUnprocessable();
        $this->patchJson($url, ['decision' => 'order_new'] + $data)->assertUnprocessable();
        $this->patchJson($url, $data)->assertOk();
        $this->assertSame('Denied by Customer', $card->fresh()->approval_number);
        $this->assertSame($card->tdr_process_id, DB::table('tdr_scraps')->find($scrap->id)->process_id);
    }

    public function test_confirmation_of_the_replacement_requires_an_active_match_and_records_the_reviewer_once(): void
    {
        [$part, $card, $tech] = $this->fixture();
        $prompt = $this->patchJson(route('ec.register.update', $card), [
            'inline' => 1, 'version' => 1, 'approval_choice' => 'Denied by OEM', 'approval_choices_revision' => 0,
        ])->assertOk()->json('scrapPrompt');
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()->assertSee('SCRAP REQUIRED')->assertDontSee('data-scrap-part');
        $this->get(route('mains.show', $part->workorder_id))->assertOk()->assertSee('SCRAP REQUIRED');
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'order_new'))->assertOk();
        $this->get(route('ec.register.edit', $card))->assertOk()->assertSee('Part Processes')->assertDontSee('Scrap Details');
        $this->get(route('ec.register.part-processes', [$card, $part]))->assertOk()->assertSee('Parts List review pending');
        $url = route('tdrs.scrap-parts-list', $part);
        $data = ['scrap_id' => DB::table('tdr_scraps')->where('tdr_id', $part->id)->sole()->id,
            'replacement_id' => $part->refresh()->replaced_by_tdr_id, 'verified' => 1];
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Technician'))->patchJson($url, $data)->assertForbidden();
        $this->flushSession();
        $this->actingAs($tech)->patchJson($url, ['replacement_id' => $part->id] + $data)->assertConflict();
        $this->patchJson($url, ['verified' => 0] + $data)->assertUnprocessable();
        $this->patchJson($url, $data)->assertOk();
        $this->patchJson($url, $data)->assertOk();
        $this->assertSame($tech->id, $card->events()->where('action', 'Parts List verified')->sole()->user_id);
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()->assertSee('Parts List verified')->assertDontSee('Confirm review');
    }

    public function test_revision_scrap_only_keeps_fee_and_history_without_replacement(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private');
        [$part, $card, $tech] = $this->fixture();
        $response = $this->postJson(route('ec.register.revisions.store', $card), [
            'creation_token' => (string) Str::uuid(), 'ec_fee' => '102.50',
            'received' => [\Illuminate\Http\UploadedFile::fake()->createWithContent('reply.pdf', "%PDF-1.4\n% EC\n")],
            'approval_choice' => 'Denied by OEM', 'approval_choices_revision' => 0,
        ])->assertOk()->assertHeader('X-EC-Scrap');
        $prompt = json_decode(rawurldecode($response->headers->get('X-EC-Scrap')), true);
        $revision = $card->revisions()->sole();
        $reply = $card->revisionDocuments()->sole();
        $this->assertSame($revision->id, $prompt['revision_id']);
        $this->get(route('ec.register.edit', $card))->assertOk()->assertSee('SCRAP REQUIRED')->assertDontSee('data-ec-scrap-open', false);
        $this->get(route('ec.register.edit', ['entry' => $card, 'revision' => $revision->id]))->assertOk()
            ->assertSee('SCRAP REQUIRED')->assertSee('data-ec-scrap-open', false)->assertDontSee('data-ec-clear-choice', false);
        $this->patchJson(route('ec.register.revisions.update', [$card, $revision]), [
            'version' => $revision->version, 'clear_approval_choice' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('approval_choice');
        $data = $this->confirmData($prompt, 'scrap_only');
        $this->postJson($prompt['url'], ['revision_id' => null] + $data)->assertConflict();
        $this->postJson($prompt['url'], $data)->assertOk()->assertJsonPath('replacement_id', null);
        $this->assertTrue($part->refresh()->isScrapped());
        $this->assertNull($part->replaced_by_tdr_id);
        $this->assertEmpty(app(WorkorderPartsList::class)->rows($part->workorder));
        $this->assertNull($part->workorder->done_at);
        $this->assertSame('102.50', $revision->fresh()->ec_fee);
        $reference = 'EC Sec '.$card->form_line.' · Rev. '.$revision->number;
        $history = route('mains.scrap-processes', [$part->workorder_id,
            DB::table('tdr_scraps')->where('tdr_id', $part->id)->sole()->id]);
        $this->get($history)->assertOk()->assertSee('Rev. '.$revision->number)->assertSee('Denied by OEM');
        $target = route('ec.register.edit', ['entry' => $card, 'revision' => $revision->id]);
        $this->get(route('mains.show', $part->workorder_id))->assertOk()
            ->assertSee('<dt>Reference</dt>', false)->assertSee($reference)->assertSee('href="'.$target.'"', false)
            ->assertSee('Denied by OEM');
        $this->get($target)->assertOk()->assertViewHas('revision', fn ($selected) => $revision->is($selected));
        $this->get($target)->assertSee('data-part-processes="'.route('ec.register.part-processes', $card).'"', false);
        $this->get(route('ec.register.part-processes', [$card, $part]))->assertOk()
            ->assertSee('Rev. '.$revision->number)->assertSee('Denied by OEM')->assertSee('Scrap basis');
        $this->deleteJson(route('ec.register.revisions.destroy', [$card, $revision]),
            ['version' => $revision->version, 'pdf_count' => 1])->assertUnprocessable();
        $this->assertNotSoftDeleted($revision);
        $this->assertSame($reply->id, $card->revisionDocuments()->sole()->id);
        $this->assertFileExists($reply->getPath());
        $this->assertSame('draft', $card->fresh()->status);
        $this->assertDatabaseHas('tdr_scraps', ['tdr_id' => $part->id, 'ec_register_revision_id' => $revision->id,
            'decision_source' => 'oem', 'replacement_id' => null]);
        $this->assertSame(2, $tech->notifications()->count());
        $this->assertStringContainsString('No replacement', $tech->notifications()->get()->firstWhere('data.event', 'ec_part_scrapped')->data['text']);
        $body = route('tdr-processes.processesBody', $part);
        $undo = route('tdrs.undo-scrap', $part);
        $payload = ['scrap_id' => DB::table('tdr_scraps')->where('tdr_id', $part->id)->value('id'),
            'undo_reason' => 'Wrong serial'];
        $manager = auth()->user();
        foreach (['Team Leader', 'Technician'] as $role) {
            $this->flushSession();
            $this->actingAs($this->createUserWithRole($role, ['ec_access' => true, 'team_id' => $manager->team_id]));
            $this->get($body)->assertOk()->assertDontSee('Undo Scrap');
            $this->patchJson($undo, $payload)->assertForbidden();
        }
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Manager', ['ec_access' => false])->fresh());
        $this->get($body)->assertOk()->assertDontSee('Undo Scrap');
        $this->get(route('mains.show', $part->workorder_id))->assertOk()
            ->assertSee('Concession')->assertSee('Denied by OEM')
            ->assertSee('data-part-processes="'.$history.'"', false)->assertDontSee($reference)->assertDontSee('href="'.$target.'"', false);
        $this->get($history)->assertOk()->assertDontSee('Sec '.$card->form_line)->assertDontSee('Rev. '.$revision->number);
        $this->patchJson($undo, $payload)->assertForbidden();
        $this->flushSession();
        $this->actingAs($tech);
        $this->get(route('mains.show', $part->workorder_id))->assertOk()
            ->assertSee('data-scrap-note="'.$part->id.'"', false)->assertSee('Denied by OEM')
            ->assertSee('<dt>Reference</dt>', false)->assertSee('data-part-processes="'.$history.'"', false)
            ->assertDontSee($reference)->assertDontSee('href="'.$target.'"', false);
        $this->get($history)->assertOk()->assertSee('Denied by OEM')->assertDontSee('Sec '.$card->form_line)
            ->assertDontSee('Rev. '.$revision->number)->assertDontSee('ec/register');
        $this->get($target)->assertForbidden();
        $this->flushSession();
        $this->actingAs($manager->fresh());
        $this->get($body)->assertOk()->assertSee('Undo Scrap')->assertSee('EC decision remains');
        $this->patchJson($undo, $payload)->assertOk();
        $this->assertFalse($part->fresh()->isScrapped());
        $this->assertSame($revision->getRawOriginal(), $revision->fresh()->getRawOriginal());
        $this->assertSame($reply->id, $card->revisionDocuments()->sole()->id);
        $this->assertFileExists($reply->getPath());
        $this->assertTrue($card->events()->where('action', 'Scrap undone')->exists());
        $this->get($body)->assertOk()->assertSee('SCRAP REQUIRED');
        $this->assertFalse($card->fresh()->canAddRevision());
        $this->assertNotNull(EcScrap::prompt($card->fresh(), $revision->fresh()));
        try {
            $card->fresh()->tdrProcess->update(['date_start' => today()]);
            $this->fail('OEM refusal must survive Undo Scrap');
        } catch (\Illuminate\Validation\ValidationException $failure) {
            $this->assertStringContainsString('SCRAP REQUIRED', $failure->getMessage());
        }
    }

    public function test_technician_cannot_confirm_or_bypass_a_decision_or_erase_a_prepared_card(): void
    {
        [$part, $card] = $this->fixture(false);
        $card->update(['notes' => 'Prepared']);
        $this->deleteJson(route('tdrs.destroy', $part))->assertUnprocessable();
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()
            ->assertDontSee('data-scrap-process="'.$card->tdr_process_id.'"', false);
        $card->update(['status' => 'rejected']);
        $prompt = EcScrap::prompt($card);
        $data = $this->confirmData($prompt, 'order_new');
        $this->postJson($prompt['url'], $data)->assertForbidden();
        $this->patchJson(route('tdrs.scrap', $part), ['process_id' => $card->tdr_process_id] + $data)->assertUnprocessable();
        $this->patchJson(route('tdrs.scrap', $part), $data)->assertUnprocessable();
        $this->patchJson(route('tdrs.scrap', $part), ['basis' => 'inspection'] + $data)->assertUnprocessable();
        $this->putJson(route('tdrs.update', $part), ['necessaries_id' => Necessary::where('name','Order New')->value('id')])
            ->assertUnprocessable();
        $this->assertFalse($part->refresh()->isScrapped());
        $this->assertSame('Prepared', $card->refresh()->notes);
    }

    public function test_stale_decision_and_conflicting_serial_cannot_scrap(): void
    {
        [$part, $card] = $this->fixture();
        $card->update(['status' => 'rejected']);
        $prompt = EcScrap::prompt($card);
        $card->update(['affected_serial_number' => 'OTHER']);
        $this->get(route('ec.register.edit', $card))->assertOk()->assertSee('data-part-processes=', false);
        $this->get(route('ec.register.part-processes', $card))->assertOk()
            ->assertSee('Part link requires verification')->assertDontSee('Part process history');
        $this->get(route('ec.register.part-processes', [$card, $part]))->assertNotFound();
        $this->assertArrayHasKey('blocked', EcScrap::prompt($card));
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'order_new'))->assertConflict();
        $this->assertFalse(DB::table('tdr_scraps')->where('tdr_id', $part->id)->exists());
    }

    public function test_embedded_card_can_resume_after_cancel_and_history_is_read_only_for_deletion(): void
    {
        [$part, $card, $tech] = $this->fixture();
        $url = route('ec.register.edit', ['entry' => $card, 'card_window' => 1]);
        $this->patch(route('ec.register.update', $card), [
            'card_window' => 1, 'version' => 1, 'description' => $card->description, 'type' => 'CONC',
            'status' => 'rejected', 'approval_choice' => 'Denied by customer', 'approval_choices_revision' => 0,
        ])->assertRedirect($url);
        $this->get($url)->assertOk()->assertDontSee('data-auto="1"', false)->assertSee('data-ec-scrap-open', false);
        $this->assertFalse($part->refresh()->isScrapped());
        $this->assertSame('ec_repair_hold', $tech->notifications()->sole()->data['event']);
        $prompt = EcScrap::prompt($card->refresh());
        $data = $this->confirmData($prompt, 'scrap_only');
        $this->postJson($prompt['url'], ['scrapped_on' => today()->addDay()->toDateString()] + $data)->assertUnprocessable();
        $this->postJson($prompt['url'], $data)->assertOk();
        $this->get($url)->assertOk()->assertSee('SCRAP')->assertDontSee('data-ec-scrap-open', false)
            ->assertDontSee('+ Add revision');
        $this->deleteJson(route('ec.register.destroy', $card), [
            'version' => $card->version, 'remove_process' => true,
        ])->assertUnprocessable();
        $this->assertNotSoftDeleted($card);
    }

    private function assembly(Tdr $part, string $ipl, bool $orderable = true)
    {
        $manual = $part->workorder->unit->manuals;
        $head = $this->createComponent($manual, ['ipl_num' => $ipl, 'part_number' => 'ASSY-'.$ipl, 'np' => !$orderable]);
        $group = \App\Models\ManualPartGroup::create([
            'manual_id' => $manual->id, 'type' => 'assy', 'behavior' => 'bundle', 'code' => 'ASSY-'.$ipl,
            'name' => $head->part_number, 'applies_to' => ['prl'],
        ]);
        $option = $group->options()->create(['component_id' => $head->id, 'part_number' => $head->part_number,
            'ipl_num' => $ipl, 'option_kind' => 'assy', 'is_default' => true]);
        foreach ([$head->id, $part->component_id] as $member) {
            $option->coverages()->create(['component_id' => $member, 'qty' => 1, 'applies_to' => ['prl']]);
        }

        return $option;
    }

    public function test_inspection_scrap_only_retires_bearing_demand_and_undo_restores_the_same_order(): void
    {
        [$part, $card, $tech] = $this->fixture();
        $manager = auth()->user();
        $wo = $part->workorder;
        $part->component->forceFill(['np' => true])->save();
        $assy = $this->assembly($part, '1-370A');
        $bearing = $this->createComponent($wo->unit->manuals, ['ipl_num' => '1-382']);
        $assy->coverages()->create(['component_id' => $bearing->id, 'qty' => 1, 'applies_to' => ['prl']]);
        $order = Tdr::create([
            'workorder_id' => $wo->id, 'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'component_id' => $bearing->id, 'order_component_id' => $bearing->id, 'qty' => 1,
            'codes_id' => $part->codes_id, 'necessaries_id' => Necessary::where('name', 'Order New')->value('id'),
        ]);
        $original = $order->fresh()->getRawOriginal();
        $list = fn () => app(WorkorderPartsList::class)->rows($wo->fresh());
        $this->assertSame($order->id, $list()->sole()->tdr_id);
        $this->actingAs($tech)->patchJson(route('tdrs.scrap', $part), [
            'basis' => 'inspection', 'decision' => 'scrap_only', 'scrap_reason' => 'Out of limits',
        ])->assertOk();
        $this->assertEmpty($list());
        $show = $this->withSession(['auth.version' => (int) $tech->auth_version,
            'password_hash_web' => $tech->getAuthPassword()])->get(route('tdrs.show', $wo))->assertOk();
        $show->assertViewHas('prlPartsCount', 0)->assertViewHas('orderedPartsCount', 0)
            ->assertSee('Scrapped with ASSY '.$assy->part_number)->assertSee('Excluded from PRL');
        $this->assertSame('draft', $card->fresh()->status);
        $this->assertSame($original, $order->fresh()->getRawOriginal());
        $this->flushSession();
        $this->actingAs($manager)->patchJson(route('tdrs.undo-scrap', $part), [
            'scrap_id' => DB::table('tdr_scraps')->where('tdr_id', $part->id)->sole()->id,
            'undo_reason' => 'Incorrect S/N',
        ])->assertOk();
        $this->assertSame($order->id, $list()->sole()->tdr_id);
        $this->assertSame($original, $order->fresh()->getRawOriginal());
        $this->assertEquals(1, (new \App\Services\WorkorderFormCalculation($wo->fresh()))->printedPrlRows()->sum('qty'));
    }

    public function test_ec_scrap_only_deducts_only_the_assy_quantity_and_preserves_po_and_receipt(): void
    {
        [$part, $card] = $this->fixture();
        $wo = $part->workorder;
        $part->component->forceFill(['np' => true])->save();
        $assy = $this->assembly($part, '1-200');
        $bearing = $this->createComponent($wo->unit->manuals, ['ipl_num' => '1-205']);
        $other = $this->createComponent($wo->unit->manuals, ['ipl_num' => '1-305']);
        $assy->coverages()->create(['component_id' => $bearing->id, 'qty' => 2, 'applies_to' => ['prl']]);
        $orders = [];
        foreach ([$bearing, $other] as $member) {
            $orders[$member->id] = Tdr::create([
                'workorder_id' => $wo->id, 'tdr_type' => Tdr::TYPE_ORDER_NEW,
                'component_id' => $member->id, 'order_component_id' => $member->id, 'qty' => 3,
                'codes_id' => $part->codes_id, 'necessaries_id' => Necessary::where('name', 'Order New')->value('id'),
            ]);
        }
        $order = $orders[$bearing->id];
        $order->forceFill(['po_num' => 'PO-42', 'received' => '2026-01-02'])->save();
        $original = $order->fresh()->getRawOriginal();
        $card->update(['status' => 'rejected', 'approval_number' => 'Denied by customer']);
        $prompt = EcScrap::prompt($card->fresh());
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'scrap_only'))->assertOk();
        $rows = app(WorkorderPartsList::class)->rows($wo->fresh());
        $this->assertEquals(1, $rows->where('tdr_id', $order->id)->sum('qty'));
        $this->assertEquals(3, $rows->where('tdr_id', $orders[$other->id]->id)->sum('qty'));
        $this->assertSame($original, $order->fresh()->getRawOriginal());
        $this->assertSame(2, $wo->tdrs()->orderNewRows()->count());
    }

    public function test_scrap_only_does_not_double_deduct_a_preordered_assy_but_counts_a_second_serial(): void
    {
        [$part] = $this->fixture();
        $wo = $part->workorder;
        $part->component->forceFill(['np' => true])->save();
        $assy = $this->assembly($part, '1-200');
        $second = $part->replicate();
        $second->serial_number = 'SN-002';
        $second->save();
        $bearing = $this->createComponent($wo->unit->manuals, ['ipl_num' => '1-205']);
        $assy->coverages()->create(['component_id' => $bearing->id, 'qty' => 1, 'applies_to' => ['prl']]);
        $newOrder = fn ($id, $qty) => Tdr::create([
            'workorder_id' => $wo->id, 'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'component_id' => $id, 'order_component_id' => $id, 'qty' => $qty,
            'codes_id' => $part->codes_id, 'necessaries_id' => Necessary::where('name', 'Order New')->value('id'),
        ]);
        $head = $newOrder($assy->component_id, 1);
        $order = $newOrder($bearing->id, 2);
        $list = fn () => app(WorkorderPartsList::class)->rows($wo->fresh());
        $data = ['basis' => 'inspection', 'scrap_reason' => 'Out of limits'];
        $this->assertEquals(1, $list()->where('tdr_id', $order->id)->sum('qty'));
        $this->patchJson(route('tdrs.scrap', $part), $data + ['decision' => 'scrap_only'])->assertOk();
        $this->assertEquals(1, $list()->where('tdr_id', $order->id)->sum('qty'));
        $this->patchJson(route('tdrs.scrap', $second), $data + [
            'decision' => 'order_new', 'assembly_id' => $assy->component_id, 'expected_order_id' => $head->id,
        ])->assertOk();
        $this->assertSame($head->id, $list()->sole()->tdr_id);
        $this->assertEquals(1, $head->fresh()->qty);
        $this->assertEquals(2, $order->fresh()->qty);
    }

    public function test_scrap_only_does_not_guess_which_of_two_assemblies_contains_the_np_part(): void
    {
        [$part] = $this->fixture();
        $wo = $part->workorder;
        $part->component->forceFill(['np' => true])->save();
        $assy = $this->assembly($part, '1-200');
        $this->assembly($part, '1-300');
        $bearing = $this->createComponent($wo->unit->manuals, ['ipl_num' => '1-205']);
        $assy->coverages()->create(['component_id' => $bearing->id, 'qty' => 1, 'applies_to' => ['prl']]);
        $order = Tdr::create([
            'workorder_id' => $wo->id, 'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'component_id' => $bearing->id, 'order_component_id' => $bearing->id, 'qty' => 1,
            'codes_id' => $part->codes_id, 'necessaries_id' => Necessary::where('name', 'Order New')->value('id'),
        ]);
        $this->assertCount(2, \App\Services\TdrScrap::assemblies($part->fresh()));
        $this->patchJson(route('tdrs.scrap', $part), [
            'basis' => 'inspection', 'decision' => 'scrap_only', 'scrap_reason' => 'Outside limits',
        ])->assertOk();
        $this->assertSame($order->id, app(WorkorderPartsList::class)->rows($wo->fresh())->sole()->tdr_id);
    }

    public function test_np_order_uses_only_eligible_assy_and_covers_bushing_quantity_in_parts_list(): void
    {
        [$part, $card, $tech] = $this->fixture();
        $part->component->forceFill(['np' => true])->save();
        $option = $this->assembly($part, '1-200');
        $this->assembly($part, '1-220', false);
        $this->assembly($part, '1-230')->group->update(['applies_to' => ['ndt']]);
        $bush = $this->createComponent($part->workorder->unit->manuals, ['ipl_num' => '1-280', 'is_bush' => true]);
        $option->coverages()->create(['component_id' => $bush->id, 'qty' => 2, 'applies_to' => ['prl']]);
        $bushOrder = Tdr::create([
            'workorder_id' => $part->workorder_id, 'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'component_id' => $bush->id, 'order_component_id' => $bush->id, 'qty' => 3,
            'codes_id' => $part->codes_id, 'necessaries_id' => Necessary::where('name', 'Order New')->value('id'),
        ]);
        $card->update(['status' => 'rejected', 'approval_number' => 'Denied by customer']);
        $prompt = EcScrap::prompt($card->fresh());
        $this->assertTrue($prompt['allowOrder']);
        $this->assertSame([$option->component_id], array_column($prompt['assemblies'], 'id'));
        $data = $this->confirmData($prompt, 'order_new');
        $this->postJson($prompt['url'], $data + ['assembly_id' => $bush->id])->assertUnprocessable();
        $this->postJson($prompt['url'], $data)->assertOk();
        $replacement = $part->refresh()->replacedByTdr;
        $this->assertSame($part->component_id, $replacement->component_id);
        $this->assertSame($option->component_id, $replacement->order_component_id);
        $rows = app(WorkorderPartsList::class)->rows($part->workorder);
        $this->assertSame($option->part_number, $rows->where('tdr_id', $replacement->id)->sole()->component->part_number);
        $this->assertEquals(1, $rows->where('tdr_id', $bushOrder->id)->sum('qty'));
        $this->assertEquals(3, $bushOrder->fresh()->qty);
        $this->assertStringContainsString($option->part_number, $tech->notifications()->sole()->data['text']);
    }

    public function test_np_assembly_shares_supply_across_sizes_only_at_the_exact_original_ipl(): void
    {
        [$part, $card] = $this->fixture();
        $part->component->forceFill(['np' => true])->save();
        $assy = $this->assembly($part, '1-530A');
        $wo = $part->workorder;
        $manual = $wo->unit->manuals;
        $group = \App\Models\ManualPartGroup::create([
            'manual_id' => $manual->id, 'type' => 'oversize', 'behavior' => 'choose_one',
            'code' => 'BUSH-540A', 'name' => 'Bush 540A', 'applies_to' => ['prl'],
        ]);
        $bushing = \App\Models\WoBushing::create(['workorder_id' => $wo->id]);
        $sizes = [];
        foreach ([['1-540A', '1-540A', 1], ['1-543', '1-540A', 2], ['1-541', '1-540', 2]] as [$ipl, $original, $qty]) {
            $size = $this->createComponent($manual, ['ipl_num' => $ipl, 'bush_ipl_num' => $original,
                'is_bush' => true, 'units_assy' => 3, 'part_number' => 'BUSH-'.$ipl]);
            $sizes[] = $size;
            \App\Models\WoBushingLine::create(['wo_bushing_id' => $bushing->id, 'workorder_id' => $wo->id,
                'component_id' => $size->id, 'qty' => $qty, 'qty_remaining' => $qty, 'selection_active' => true]);
        }
        $option = $group->options()->create(['component_id' => $sizes[0]->id, 'part_number' => $sizes[0]->part_number,
            'ipl_num' => '1-540A', 'option_kind' => 'original', 'is_default' => true]);
        $assy->coverages()->create(['covered_manual_part_group_option_id' => $option->id, 'qty' => 2, 'applies_to' => ['prl']]);
        $card->update(['status' => 'rejected']);
        $prompt = EcScrap::prompt($card->fresh());
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'order_new'))->assertOk();
        $rows = app(WorkorderPartsList::class)->rows($wo->fresh())->reject(fn ($row) => $row->crossed_out);
        $this->assertEquals(1, $rows->where('component.id', $assy->component_id)->sum('qty'));
        $this->assertEquals(0, $rows->where('component.id', $sizes[0]->id)->sum('qty'));
        $this->assertEquals(1, $rows->where('component.id', $sizes[1]->id)->sum('qty'));
        $this->assertEquals(2, $rows->where('component.id', $sizes[2]->id)->sum('qty'));
        $this->assertSame(1, $group->options()->count());
    }

    public function test_archived_assy_needs_confirmation_for_that_order_and_retains_receipt_identity(): void
    {
        [$part, $card] = $this->fixture();
        $part->component->forceFill(['np' => true])->save();
        $assy = $this->assembly($part, '1-530A');
        $oldPart = $this->createComponent($part->workorder->unit->manuals, ['ipl_num' => '1-535A']);
        $legacy = \App\Models\ComponentAssembly::create(['component_id' => $oldPart->id,
            'assy_part_number' => $assy->part_number, 'assy_ipl_num' => $assy->ipl_num, 'units_assy' => '1']);
        $order = Tdr::create([
            'workorder_id' => $part->workorder_id, 'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'component_id' => $oldPart->id, 'order_component_id' => $oldPart->id,
            'order_component_assembly_id' => $legacy->id, 'qty' => 1, 'po_num' => 'PO-405', 'received' => '2026-01-02',
            'codes_id' => $part->codes_id, 'necessaries_id' => Necessary::where('name', 'Order New')->value('id'),
        ]);
        DB::table('components')->where('id', $oldPart->id)->update(['deleted_at' => now()]);
        $card->update(['status' => 'rejected']);
        $prompt = EcScrap::prompt($card->fresh());
        $this->assertTrue($prompt['assemblies'][0]['reuse']['archived']);
        $data = $this->confirmData($prompt, 'order_new') + ['expected_order_id' => $order->id];
        $this->postJson($prompt['url'], $data)->assertUnprocessable()->assertJsonValidationErrors('confirm_archived_order');
        $this->postJson($prompt['url'], $data + ['confirm_archived_order' => $order->id + 1])->assertUnprocessable();
        $this->assertFalse($part->fresh()->isScrapped());
        $this->assertSame($legacy->id, $order->fresh()->order_component_assembly_id);
        $this->postJson($prompt['url'], $data + ['confirm_archived_order' => $order->id])
            ->assertOk()->assertJsonPath('replacement_id', $order->id)->assertJsonPath('order_reused', true);
        $this->assertSame($oldPart->id, $order->refresh()->component_id);
        $this->assertSame($assy->component_id, $order->order_component_id);
        $this->assertNull($order->order_component_assembly_id);
        $this->assertSame(1, $part->workorder->tdrs()->orderNewRows()->count());
        $row = app(WorkorderPartsList::class)->rows($part->workorder)->sole();
        $this->assertSame('tdr:'.$order->id, $row->id);
        $this->assertEquals(1, $row->qty);
        $this->assertSame('PO-405', $row->po_num);
        $this->assertSame('2026-01-02', $order->received->toDateString());
    }

    public static function assyQuantities(): array
    {
        return ['one already ordered' => [1], 'two already ordered' => [2]];
    }

    public function test_edit_of_inspection_scrap_links_and_releases_existing_assy_without_changing_its_po(): void
    {
        [$part, $draft] = $this->fixture();
        $part->component->forceFill(['np' => true])->save();
        $assy = $this->assembly($part, '1-530A');
        $order = Tdr::create([
            'workorder_id' => $part->workorder_id, 'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'component_id' => $assy->component_id, 'order_component_id' => $assy->component_id,
            'qty' => 1, 'po_num' => 'PO-123', 'received' => '2026-01-02',
            'codes_id' => $part->codes_id, 'necessaries_id' => Necessary::where('name', 'Order New')->value('id'),
        ]);
        $before = $order->fresh()->getAttributes();
        $this->patchJson(route('tdrs.scrap', $part), [
            'basis' => 'inspection', 'decision' => 'scrap_only', 'scrap_reason' => 'Damage',
        ])->assertOk();
        $scrapId = DB::table('tdr_scraps')->where('tdr_id', $part->id)->sole()->id;
        $url = route('tdrs.edit-scrap', $part);
        $data = ['scrap_id' => $scrapId, 'scrap_reason' => 'Damage'];
        $link = ['decision' => 'order_new', 'version' => 0, 'assembly_id' => $assy->component_id] + $data;
        $this->patchJson($url, $link + ['expected_order_id' => 0])->assertUnprocessable();
        $this->patchJson($url, $link + ['expected_order_id' => $order->id])->assertOk();
        $this->assertSame($order->id, $part->fresh()->replaced_by_tdr_id);
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()->assertSee('release_order_id');
        $unlink = ['decision' => 'scrap_only', 'version' => 1] + $data;
        $this->patchJson($url, $unlink + ['remove_order_id' => $order->id])->assertUnprocessable();
        $this->patchJson($url, $unlink + ['release_order_id' => $order->id])->assertOk();
        $this->assertNull($part->fresh()->replaced_by_tdr_id);
        $this->assertSame($before, $part->workorder->tdrs()->orderNewRows()->sole()->getAttributes());
        $this->assertSame($draft->status, $draft->fresh()->status);
    }

    /** @dataProvider assyQuantities */
    public function test_np_reuses_each_ordered_unit_once_for_two_serials(int $ordered): void
    {
        [$first, $card, $tech] = $this->fixture();
        $wo = $first->workorder;
        $first->component->forceFill(['np' => true])->save();
        $second = $first->replicate();
        $second->serial_number = 'SN-002';
        $second->save();
        $step = $second->tdrProcesses()->create(['processes' => [], 'sort_order' => 1,
            'date_start' => today(),
            'process_names_id' => ProcessName::whereIdentityName('Machining')->firstOrFail()->id]);
        $assy = $this->assembly($first, '1-530A');
        $old = Tdr::create([
            'workorder_id' => $wo->id, 'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'component_id' => $assy->component_id, 'order_component_id' => $assy->component_id,
            'qty' => $ordered, 'po_num' => 'PO-123', 'received' => '2026-01-02',
            'codes_id' => $first->codes_id, 'necessaries_id' => Necessary::where('name', 'Order New')->value('id'),
        ]);
        $before = $old->fresh()->getAttributes();
        $card->update(['status' => 'rejected']);
        $prompt = EcScrap::prompt($card->fresh());
        $this->assertSame($old->id, $prompt['assemblies'][0]['reuse']['id']);
        $this->assertFalse($prompt['assemblies'][0]['reuse']['archived']);
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'order_new') + ['expected_order_id' => $old->id])
            ->assertOk()->assertJsonPath('order_reused', true)->assertJsonPath('replacement_id', $old->id);
        $this->assertStringContainsString('No additional order needed', $tech->notifications()->sole()->data['text']);
        $this->assertSame($old->id, $first->fresh()->replaced_by_tdr_id);
        $this->assertSame(1, $wo->tdrs()->orderNewRows()->count());
        $this->assertSame($ordered, (int) app(WorkorderPartsList::class)->rows($wo)->sole()->qty);

        $url = route('tdrs.scrap', $second);
        $data = ['scrap_reason' => 'Beyond limits', 'decision' => 'order_new',
            'process_id' => $step->id, 'assembly_id' => $assy->component_id];
        $expected = $ordered === 1 ? 0 : $old->id;
        $this->patchJson($url, $data + ['expected_order_id' => $expected ? 0 : $old->id])->assertUnprocessable();
        $this->assertFalse($second->fresh()->isScrapped());
        $this->patchJson($url, $data + ['expected_order_id' => $expected])->assertOk();
        $this->patchJson($url, $data + ['expected_order_id' => $expected])->assertUnprocessable();
        $this->assertSame($ordered === 2, $second->fresh()->replaced_by_tdr_id === $old->id);
        $this->assertEqualsCanonicalizing($ordered === 1 ? ['SN-001'] : ['SN-001', 'SN-002'],
            $old->replacedParts()->pluck('serial_number')->all());
        $this->assertSame($before, $old->fresh()->getAttributes());
        $this->assertSame(2, $wo->tdrs()->originalStdParts()->count());
        $this->assertSame($ordered === 1 ? 2 : 1, $wo->tdrs()->orderNewRows()->count());
        $this->assertEquals(2, app(WorkorderPartsList::class)->rows($wo->fresh())->sum('qty'));
        $this->assertSame(2, DB::table('tdr_scraps')->whereIn('tdr_id', [$first->id, $second->id])->count());
        $otherLink = $second->fresh()->replaced_by_tdr_id;
        $this->patchJson(route('tdrs.undo-scrap', $first), [
            'scrap_id' => DB::table('tdr_scraps')->where('tdr_id', $first->id)->value('id'),
            'undo_reason' => 'Undo only SN-001',
        ])->assertOk()->assertJsonPath('order_action', 'keep');
        $this->assertFalse($first->fresh()->isScrapped());
        $this->assertTrue($second->fresh()->isScrapped());
        $this->assertSame($otherLink, $second->fresh()->replaced_by_tdr_id);
        $this->assertSame(1, \App\Services\TdrScrap::assemblies($first->fresh())[0]['reuse']['available']);
        $this->assertEquals(2, app(WorkorderPartsList::class)->rows($wo->fresh())->sum('qty'));
        $this->assertSame('rejected', $card->fresh()->status);
        $this->assertSame($before, $old->fresh()->getAttributes());
    }

    public function test_np_process_scrap_requires_choice_when_multiple_assemblies_are_available(): void
    {
        [$part] = $this->fixture(false);
        $part->component->forceFill(['np' => true])->save();
        $a = $this->assembly($part, '1-200');
        $b = $this->assembly($part, '1-200A');
        $step = $part->tdrProcesses()->create(['processes' => [], 'sort_order' => 2,
            'date_start' => today(),
            'process_names_id' => ProcessName::whereIdentityName('Machining')->firstOrFail()->id]);
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()
            ->assertSee('Select assembly')->assertSee($a->part_number)->assertSee($b->part_number);
        $url = route('tdrs.scrap', $part);
        $data = ['scrap_reason' => 'Beyond limits', 'decision' => 'order_new', 'process_id' => $step->id];
        $this->patchJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('assembly_id');
        $this->patchJson($url, $data + ['assembly_id' => $part->component_id])->assertUnprocessable();
        $this->assertFalse($part->refresh()->isScrapped());
        $this->patchJson($url, $data + ['assembly_id' => $b->component_id])->assertOk();
        $this->assertSame($b->part_number, app(WorkorderPartsList::class)->rows($part->workorder)->sole()->component->part_number);
        $this->patchJson($url, $data + ['assembly_id' => $b->component_id])->assertUnprocessable();
        $this->assertSame(1, $part->workorder->tdrs()->orderNewRows()->count());
    }

    public function test_np_part_cannot_be_ordered_even_with_an_explicit_customer_denial(): void
    {
        [$part, $card, $tech] = $this->fixture();
        $part->component->forceFill(['np' => true])->save();
        $card->update(['status' => 'rejected', 'approval_number' => 'Denied by customer']);
        $prompt = EcScrap::prompt($card->fresh());
        $this->assertFalse($prompt['allowOrder']);
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'order_new'))->assertUnprocessable();
        $this->assertFalse($part->refresh()->isScrapped());
        $this->assertEmpty($tech->notifications()->get());
        $this->postJson($prompt['url'], $this->confirmData($prompt, 'scrap_only'))->assertOk();
        $this->assertTrue($part->refresh()->isScrapped());
        $this->assertEmpty(app(WorkorderPartsList::class)->rows($part->workorder));
    }

    public function test_unlinked_legacy_and_closed_orders_cannot_be_scrapped_from_an_old_card(): void
    {
        [$part, $card] = $this->fixture();
        $card->update(['status' => 'rejected', 'approval_number' => 'Denied by OEM']);
        $prompt = EcScrap::prompt($card);
        $this->assertSame('oem', $prompt['source']);
        $data = $this->confirmData($prompt, 'order_new');
        $part->workorder->forceFill(['done_at' => now()])->save();
        $this->assertNull(EcScrap::prompt($card->fresh()));
        $this->postJson($prompt['url'], $data)->assertConflict();
        $part->workorder->forceFill(['done_at' => null])->save();
        $card->update(['tdr_process_id' => null]);
        $this->assertArrayHasKey('blocked', EcScrap::prompt($card->fresh()));
        $this->postJson($prompt['url'], $data)->assertNotFound();
        $this->assertFalse($part->refresh()->isScrapped());
    }
}
