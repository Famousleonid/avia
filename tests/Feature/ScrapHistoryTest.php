<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\TdrController;
use App\Models\{Code, EcRegisterEntry, MachiningWorkStep, Necessary, ProcessName, Tdr, TdrProcess};
use App\Services\{EcStandaloneRegister, WorkorderStdProcessItemsService};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\{BuildsDomainData, TestCase};

class ScrapHistoryTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    private function repair(string $role = 'Technician'): Tdr
    {
        $this->actingAs($user = $this->createUserWithRole($role));
        $wo = $this->createWorkorder(['user_id' => $user->id, 'scope_type' => 'full_unit']);
        $part = $this->createComponent($wo->unit->manuals, [
            'ipl_num' => '1-270', 'units_assy' => 2, 'ndt_list' => true, 'cad_list' => true,
            'stress_relief_list' => true, 'paint_list' => true,
        ]);
        Necessary::firstOrCreate(['name' => 'Order New']);
        return Tdr::create([
            'workorder_id' => $wo->id, 'component_id' => $part->id, 'serial_number' => 'KEEP-01',
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR, 'qty' => 1, 'use_tdr' => true, 'use_process_forms' => true,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Repair'])->id,
            'codes_id' => Code::firstOrCreate(['name' => 'Damage'])->id,
        ]);
    }

    private function quantities(Tdr $tdr, int $expected): void
    {
        $service = app(WorkorderStdProcessItemsService::class);
        $wo = $tdr->workorder;
        foreach (['ndt', 'cad', 'stress', 'paint'] as $type) {
            $rows = collect($service->snapshotRowsForWorkorder($wo, $type));
            $this->assertSame($expected, $rows->where('component_id', $tdr->component_id)->sum('qty'), $type);
        }
        $this->assertSame($expected, (new \ReflectionMethod(TdrController::class, 'countPaintStdFormQty'))
            ->invoke(app(TdrController::class), $wo));
    }

    public function test_main_opens_part_processes_for_the_exact_tdr_even_with_identical_parts(): void
    {
        $first = $this->repair('Admin');
        $second = $first->replicate();
        $second->serial_number = 'KEEP-02';
        $second->save();
        $name = ProcessName::firstOrCreate(['name' => 'Paint']);
        $main = route('mains.show', $first->workorder_id);
        foreach ([$first, $second] as $part) {
            $part->tdrProcesses()->create(['process_names_id' => $name->id, 'processes' => [], 'sort_order' => 1]);
        }
        $page = $this->get($main)->assertOk();
        foreach ([$first, $second] as $part) {
            $url = route('tdrs.show', ['id' => $part->workorder_id, 'part_processes' => $part->id]);
            $page->assertSee('data-part-url="'.$url.'"', false);
            $this->get($url)->assertOk()->assertViewHas('initialTdrTab', 'tab-part-processes')
                ->assertSee('data-initial-part-id="'.$part->id.'"', false);
        }
        $other = $this->createWorkorder();
        $this->get(route('tdrs.show', ['id' => $other->id, 'part_processes' => $first->id]))
            ->assertOk()->assertViewHas('initialTdrTab', 'tab-tdr')->assertDontSee('data-initial-part-id', false);
    }

    public function test_main_shows_the_current_scrap_finding_without_writing_into_manual_notes(): void
    {
        $part = $this->repair('Admin');
        $wo = $part->workorder;
        $wo->forceFill(['notes' => 'Keep the manual note'])->save();
        $page = route('mains.show', $wo);
        $marker = 'data-scrap-note="'.$part->id.'"';
        $this->get($page)->assertOk()->assertDontSee($marker, false);
        $this->patchJson(route('tdrs.scrap', $part), [
            'basis' => 'polishing', 'decision' => 'scrap_only', 'scrap_reason' => 'Beyond repair limits',
            'description' => 'Check <b>inner bore</b>',
        ])->assertOk();
        $id = DB::table('tdr_scraps')->where('tdr_id', $part->id)->sole()->id;
        $main = $this->get($page)->assertOk()->assertSee($marker, false)
            ->assertSee('S/N KEEP-01')->assertSee('Scrap only')->assertSee('Polishing')
            ->assertSee('Beyond repair limits')->assertSee('Check <b>inner bore</b>')
            ->assertDontSee('Check <b>inner bore</b>', false)->assertSee('Keep the manual note');
        $this->assertSame(1, substr_count($main->getContent(), $marker));
        $route = route('mains.scrap-processes', [$wo, $id]);
        $main->assertSee('<dt>Reference</dt>', false)->assertSee('data-part-processes="'.$route.'"', false);
        $this->get($route)->assertOk()->assertSee('S/N KEEP-01')->assertSee('Polishing')
            ->assertSee('No repair processes recorded')->assertDontSee('Sec ');
        $this->get(route('mains.scrap-processes', [$this->createWorkorder(), $id]))->assertNotFound();
        $this->patchJson(route('tdrs.edit-scrap', $part), [
            'scrap_id' => $id, 'version' => 0, 'basis' => 'inspection',
            'scrap_reason' => 'Corrected finding', 'description' => 'Inner diameter',
        ])->assertOk();
        $this->get($page)->assertOk()->assertSee('Corrected finding')->assertSee('Inner diameter')
            ->assertDontSee('Beyond repair limits')->assertViewHas('scrapNotes',
                fn ($notes) => $notes->sole()->basis_label === 'Inspection');
        $this->patchJson(route('tdrs.undo-scrap', $part), [
            'scrap_id' => $id, 'undo_reason' => 'Incorrect S/N',
        ])->assertOk();
        $this->get($page)->assertOk()->assertDontSee($marker, false)->assertSee('Keep the manual note');
        $this->get($route)->assertNotFound();
        $this->assertSame('Keep the manual note', $wo->fresh()->notes);
    }

    public function test_inspection_without_machining_dates_keeps_draft_and_edits_only_the_finding(): void
    {
        $part = $this->repair();
        $owner = auth()->user();
        $planned = $part->tdrProcesses()->create(['sort_order' => 1, 'processes' => [],
            'process_names_id' => ProcessName::whereIdentityName('Machining')->firstOrFail()->id]);
        $ec = app(EcStandaloneRegister::class)->insertProcess($part, [
            'process_names_id' => ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC'])->id,
            'processes' => [],
        ]);
        app(EcStandaloneRegister::class)->createDraft($ec, $part, $owner);
        $card = EcRegisterEntry::where('tdr_process_id', $ec->id)->sole();
        $body = route('tdr-processes.processesBody', $part);
        $html = $this->get($body)->assertOk()->assertSee('Inspection')->assertSee('Polishing')
            ->assertSee('data-step="'.$planned->id.'"', false)->assertDontSee('Machining status')->getContent();
        $this->assertSame(1, substr_count($html, 'data-scrap-part'));
        $data = ['basis' => 'inspection', 'decision' => 'scrap_only',
            'scrap_reason' => 'Out of limits', 'description' => 'Cylinder ID', 'scrapped_on' => today()->toDateString()];
        foreach ([['basis' => 'other'], ['basis' => 'ec'], ['process_id' => $planned->id],
            ['basis' => 'process', 'process_id' => $planned->id], ['basis' => 'process', 'process_id' => $ec->id]] as $invalid) {
            $this->patchJson(route('tdrs.scrap', $part), $invalid + $data)->assertUnprocessable();
        }
        $this->patchJson(route('tdrs.scrap', $part), $data)->assertOk()->assertJsonPath('replacement_id', null);
        $scrap = DB::table('tdr_scraps')->where('tdr_id', $part->id)->sole();
        $this->assertNull($scrap->process_id);
        $this->assertNull($planned->fresh()->date_start);
        $this->assertFalse(app(\App\Services\EcTdrReconciliation::class)->rows()->contains('candidate_id', $ec->id));
        $this->get($body)->assertOk()->assertSee('Edit Scrap')->assertSee('Cancelled — Part Scrapped')->assertSee('Undo Scrap');
        $url = route('tdrs.edit-scrap', $part);
        $change = ['scrap_id' => $scrap->id, 'version' => 0, 'basis' => 'other', 'basis_detail' => 'Bore check',
            'scrapped_on' => today()->subDay()->toDateString(), 'scrap_reason' => 'Excessive wear', 'description' => 'Inner surface'];
        $this->patchJson($url, $change + ['decision' => 'unsupported'])->assertUnprocessable();
        $this->patchJson($url, $change)->assertOk();
        $this->patchJson($url, $change)->assertConflict();
        $this->get($body)->assertOk()->assertSee('Bore check')->assertSee('Inner surface')->assertSee('Cylinder ID')
            ->assertSee('Scrap history (2)')->assertSee('Out of limits');
        $this->assertSame($card->getRawOriginal(), $card->fresh()->getRawOriginal());
        $this->assertSame('Excessive wear', $part->fresh()->scrap_reason);
        $this->assertEmpty(app(\App\Services\WorkorderPartsList::class)->rows($part->workorder));
        $this->assertSame(1, $card->events()->where('action', 'Scrap edited')->count());
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Manager', ['ec_access' => true])->fresh());
        $this->get(route('ec.register.edit', ['entry' => $card, 'card_window' => 1]))
            ->assertOk()->assertSee('Cancelled — Part Scrapped')->assertSee('Inner surface')->assertDontSee('Scrap edited');
        $this->get(route('tdrs.show', $part->workorder_id))->assertOk()->assertSee('Bore check')->assertSee('Inner surface');
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Admin')->fresh());
        $this->get(route('ec.register.edit', ['entry' => $card, 'card_window' => 1]))
            ->assertOk()->assertSee('Cancelled — Part Scrapped')->assertSee('Scrap edited');
        $this->patchJson(route('tdrs.undo-scrap', $part), ['scrap_id' => $scrap->id, 'undo_reason' => 'Error'])->assertOk();
        $this->patchJson($url, ['version' => 1] + $change)->assertConflict();
        $this->assertFalse((bool) EcRegisterEntry::withWorksheetDocuments()->findOrFail($card->id)->part_scrapped);
        $this->assertTrue(app(\App\Services\EcTdrReconciliation::class)->rows()->contains('candidate_id', $ec->id));
        $this->assertNotNull(DB::table('tdr_scraps')->find($scrap->id)->edit_history);
    }

    private function machiningPair(Tdr $part, array $dates = []): array
    {
        $name = ProcessName::whereIdentityName('Machining')->firstOrFail();
        $blend = \App\Models\Process::create(['process_names_id' => $name->id, 'process' => 'Local blend-out']);
        $ream = \App\Models\Process::create(['process_names_id' => $name->id, 'process' => 'Ream bore']);
        $step = $part->tdrProcesses()->create(['process_names_id' => $name->id, 'sort_order' => 1,
            'processes' => [$blend->id, $ream->id]] + $dates);

        return [$step, $blend->id, $ream->id];
    }

    public function test_returned_traveler_keeps_shared_dates_and_audits_individual_work_through_undo(): void
    {
        $part = $this->repair('Admin');
        $make = fn ($name, $order, $group) => $part->tdrProcesses()->create([
            'process_names_id' => ProcessName::firstOrCreate(['name' => $name], ['process_sheet_name' => $name])->id,
            'processes' => [], 'sort_order' => $order, 'in_traveler' => true, 'traveler_group' => $group,
            'date_start' => today()->subDay(), 'date_finish' => today(), 'repair_order' => 'T'.$group,
        ]);
        $ndt = $make('NDT-1', 4, 1);
        $shot = $make('Shot peening', 5, 1);
        $pass = $make('Passivation', 6, 1);
        $other = $make('Silver plating', 7, 2);
        $later = $part->tdrProcesses()->create(['processes' => [], 'sort_order' => 8]);
        $original = $part->tdrProcesses()->orderBy('id')->get()->toArray();
        $body = route('tdr-processes.processesBody', $part);
        $this->get($body)->assertOk()->assertSee('data-traveler-group="1"', false)
            ->assertSee('data-traveler-group="2"', false);
        $input = ['basis' => 'process', 'process_id' => $shot->id, 'scrap_reason' => 'Damage during shot peening'];
        $flags = [$ndt->id => true, $shot->id => true, $pass->id => false];
        foreach ([[1 => [$shot->id => 1]], [2 => $flags], [1 => $flags + [$other->id => true]],
            [1 => [$other->id => 1, $shot->id => 1, $pass->id => 0]], [1 => [$shot->id => 'yes'] + $flags]] as $invalid) {
            $this->patchJson(route('tdrs.scrap', $part), $input + ['traveler_performed' => $invalid])
                ->assertUnprocessable();
        }
        $input['traveler_performed'] = [1 => array_map('intval', $flags)];
        $this->patchJson(route('tdrs.scrap', $part), $input)->assertOk();
        $scrap = DB::table('tdr_scraps')->where('tdr_id', $part->id)->sole();
        $states = json_decode($scrap->process_states, true);
        $this->assertSame([1 => $flags], $states['traveler_performed']);
        $this->assertSame('Completed', $states[$pass->id]);
        $this->assertSame('Cancelled', $states[$later->id]);
        $main = route('mains.show', $part->workorder_id);
        $url = route('tdrs.show', ['id' => $part->workorder_id, 'part_processes' => $part->id]);
        $this->get($main)->assertOk()->assertSee('aria-controls="scrap-history-'.$part->id.'"', false)
            ->assertSee('data-part-url="'.$url.'"', false)->assertSee('Not performed')
            ->assertSee('data-scrap-history hidden', false)->assertDontSee('Awaiting return');
        $this->get($url)->assertOk()->assertViewHas('initialTdrTab', 'tab-part-processes')
            ->assertSee('data-initial-part-id="'.$part->id.'"', false);
        $this->get(route('mains.scrap-processes', [$part->workorder_id, $scrap->id]))->assertOk()
            ->assertSee('2/3 performed')->assertSee('Scrap basis · Shot peening')->assertSee('Not performed');
        $this->get($body)->assertOk()->assertSee('Traveler #1 · 2/3 performed')
            ->assertSeeInOrder(['2/3 performed', 'Completed', 'NDT-1', 'Performed', 'Shot peening',
                'Performed', 'SCRAP', 'Passivation', 'Not performed', 'Silver plating', 'Completed']);
        $input['traveler_performed'][1][$pass->id] = 1;
        $edit = ['scrap_id' => $scrap->id, 'version' => 0] + $input;
        $this->patchJson(route('tdrs.edit-scrap', $part), $edit)->assertOk();
        $this->patchJson(route('tdrs.edit-scrap', $part), $edit)->assertConflict();
        $saved = DB::table('tdr_scraps')->find($scrap->id);
        $change = json_decode($saved->edit_history, true)[0]['traveler_performed'];
        $this->assertSame($flags, $change['before'][1]);
        $this->assertTrue($change['after'][1][$pass->id]);
        $this->get($body)->assertOk()->assertSee('Traveler #1 · 3/3 performed')->assertSee('→ Performed');
        $this->assertSame($original, $part->tdrProcesses()->orderBy('id')->get()->toArray());
        $this->patchJson(route('tdrs.undo-scrap', $part), ['scrap_id' => $scrap->id, 'undo_reason' => 'Test'])->assertOk();
        $this->assertSame($original, $part->tdrProcesses()->orderBy('id')->get()->toArray());
        $this->assertSame($saved->process_states, DB::table('tdr_scraps')->find($scrap->id)->process_states);
        $this->get($main)->assertOk()->assertDontSee('aria-controls="scrap-history-'.$part->id.'"', false);
    }

    public function test_performed_before_and_after_approval_is_audited_without_setting_process_dates(): void
    {
        $part = $this->repair('Admin');
        [$step, $blend, $ream] = $this->machiningPair($part);
        $next = $part->tdrProcesses()->create(['processes' => [], 'sort_order' => 2]);
        $original = $step->fresh()->getRawOriginal();
        $body = route('tdr-processes.processesBody', $part);
        $this->get($body)->assertOk()->assertSee('Performed')->assertSee('Local blend-out')->assertSee('Ream bore')
            ->assertDontSee('name="machining_start"', false)->assertDontSee('name="scrapped_on"', false);
        foreach ([false, true] as $approved) {
            $part->workorder->updateQuietly(['approve_at' => $approved ? now() : null]);
            $input = ['basis' => 'process', 'process_id' => $step->id, 'scrap_reason' => 'Corrosion',
                'performed' => [$step->id => [$blend => '1', $ream => $approved ? '1' : '0']]];
            $this->patchJson(route('tdrs.scrap', $part), $input)->assertOk();
            $scrap = DB::table('tdr_scraps')->where('tdr_id', $part->id)->whereNull('undone_at')->sole();
            $states = json_decode($scrap->process_states, true);
            $this->assertSame($approved ? 'Completed' : 'Partially completed', $states[$step->id]);
            $this->assertSame('Cancelled', $states[$next->id]);
            $this->assertSame([$blend => true, $ream => $approved], $states['performed'][$step->id]);
            $this->assertSame(today()->toDateString(), $scrap->scrapped_on);
            $this->assertSame($original, $step->fresh()->getRawOriginal());
            $this->get($body)->assertOk()->assertSee('Edit Scrap')->assertSee($states[$step->id])
                ->assertDontSee('name="machining_finish"', false);
            $input['performed'][$step->id][$ream] = (int) !$approved;
            $edit = ['version' => 0, 'scrap_id' => $scrap->id] + $input;
            $url = route('tdrs.edit-scrap', $part);
            $this->patchJson($url, $edit)->assertOk();
            $this->patchJson($url, $edit)->assertConflict();
            $saved = DB::table('tdr_scraps')->find($scrap->id);
            $log = json_decode($saved->edit_history, true)[0]['performed'];
            $this->assertSame($approved, $log['before'][$step->id][$ream]);
            $this->assertSame(!$approved, $log['after'][$step->id][$ream]);
            $this->assertSame($scrap->scrapped_on, $saved->scrapped_on);
            $this->get($body)->assertOk()->assertSee('Scrap history (2)');
            $this->patchJson(route('tdrs.undo-scrap', $part), ['scrap_id' => $scrap->id, 'undo_reason' => 'Test'])->assertOk();
            $this->assertSame($original, $step->fresh()->getRawOriginal());
            $this->assertSame($saved->process_states, DB::table('tdr_scraps')->find($scrap->id)->process_states);
        }
    }

    public function test_performed_accepts_only_assigned_operations_and_rejects_legacy_date_input(): void
    {
        $part = $this->repair();
        [$step, $blend, $ream] = $this->machiningPair($part);
        $outside = $part->tdrProcesses()->create(['processes' => [$blend, $ream], 'repair_order' => 'R123',
            'process_names_id' => $step->process_names_id]);
        $url = route('tdrs.scrap', $part);
        $input = ['basis' => 'process', 'process_id' => $step->id, 'scrap_reason' => 'Corrosion'];
        $valid = [$blend => 1, $ream => 0];
        foreach ([[], [$step->id => [$blend => 0, $ream => 0]], [$step->id => [$blend => 1]],
            [$step->id => [$blend => 1, -1 => 1]], [$outside->id => $valid], [9999999 => $valid],
            [$step->id => [$blend => 'yes', $ream => 0]]] as $invalid) {
            $this->patchJson($url, ['performed' => $invalid] + $input)->assertUnprocessable();
        }
        $this->patchJson($url, ['machining_start' => today()->toDateString(), 'performed' => [$step->id => $valid]] + $input)
            ->assertUnprocessable();
        $this->assertNull($step->fresh()->date_start);
        $this->assertFalse($part->fresh()->isScrapped());
    }

    public function test_inspection_can_include_earlier_blending_and_preserves_actual_machining_dates(): void
    {
        $part = $this->repair();
        [$step, $blend, $ream] = $this->machiningPair($part, ['date_start' => today()->subDay(),
            'date_finish' => today(), 'date_start_user_id' => auth()->id(), 'date_finish_user_id' => auth()->id()]);
        $original = $step->fresh()->getRawOriginal();
        $this->patchJson(route('tdrs.scrap', $part), ['basis' => 'inspection', 'scrap_reason' => 'Corrosion',
            'performed' => [$step->id => [$blend => false, $ream => false]]])->assertUnprocessable();
        $this->patchJson(route('tdrs.scrap', $part), ['basis' => 'inspection', 'scrap_reason' => 'Corrosion',
            'performed' => [$step->id => [$blend => true, $ream => false]]])->assertOk();
        $scrap = DB::table('tdr_scraps')->where('tdr_id', $part->id)->sole();
        $this->assertNull($scrap->process_id);
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()->assertSee('Partially completed');
        $this->assertSame($original, $step->fresh()->getRawOriginal());
    }

    public function test_only_assignee_or_supervisors_can_correct_scrap_without_changing_the_order(): void
    {
        $part = $this->repair();
        $owner = auth()->user();
        $body = route('tdr-processes.processesBody', $part);
        $this->patchJson(route('tdrs.scrap', $part), ['basis' => 'polishing', 'decision' => 'order_new',
            'scrap_reason' => 'Damage'])->assertOk();
        $order = $part->fresh()->replacedByTdr;
        $scrap = DB::table('tdr_scraps')->where('tdr_id', $part->id)->sole();
        $data = ['scrap_id' => $scrap->id, 'version' => 0, 'basis' => 'cleaning', 'scrap_reason' => 'Scored'];
        $url = route('tdrs.edit-scrap', $part);
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Technician')->fresh());
        $this->get($body)->assertOk()->assertDontSee('Edit Scrap')->assertDontSee('data-scrap-dialog');
        $this->patchJson($url, $data)->assertForbidden();
        foreach (['Team Leader', 'Manager', 'Admin', 'Technician'] as $role) {
            $this->flushSession();
            $this->actingAs(($role === 'Technician' ? $owner : $this->createUserWithRole($role))->fresh());
            $this->get($body)->assertOk()->assertSee('Edit Scrap')->assertSee('Undo Scrap');
            $data['description'] = $role;
            $this->patchJson($url, $data)->assertOk();
            $data['version']++;
        }
        $saved = DB::table('tdr_scraps')->find($scrap->id);
        $this->assertSame($owner->id, $saved->user_id);
        $this->assertCount(4, json_decode($saved->edit_history, true));
        $this->assertSame($order->getRawOriginal(), $order->fresh()->getRawOriginal());
        $this->assertSame(1, $part->workorder->tdrs()->orderNewRows()->count());
        $part->workorder->forceFill(['done_at' => now()])->save();
        $this->get($body)->assertOk()->assertDontSee('Edit Scrap');
        $this->patchJson($url, $data)->assertConflict();
    }

    public function test_manual_reason_on_a_started_process_is_not_added_to_the_list(): void
    {
        $part = $this->repair();
        $step = $part->tdrProcesses()->create(['sort_order' => 1, 'processes' => [], 'date_start' => today(),
            'process_names_id' => ProcessName::whereIdentityName('Machining')->firstOrFail()->id]);
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()
            ->assertSee('data-scrap-reasons', false)->assertDontSee('data-reason-edit', false);
        $before = $this->getJson(route('scrap-reasons.index'))->assertOk()->json();
        $text = 'Surface damage at bore 2, see report 245';
        $this->patchJson(route('tdrs.scrap', $part), [
            'process_id' => $step->id, 'decision' => 'scrap_only', 'scrap_reason' => $text,
        ])->assertOk();
        $this->assertSame($text, $part->fresh()->scrap_reason);
        $this->assertDatabaseHas('tdr_scraps', ['tdr_id' => $part->id, 'reason' => $text]);
        $this->getJson(route('scrap-reasons.index'))->assertExactJson($before);
    }

    public function test_planned_work_goes_directly_to_order_new_without_scrap(): void
    {
        $part = $this->repair('Manager');
        $step = $part->tdrProcesses()->create(['sort_order' => 1, 'processes' => [],
            'process_names_id' => ProcessName::whereIdentityName('Machining')->firstOrFail()->id]);
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()->assertDontSee('data-scrap-process', false);
        $this->patchJson(route('tdrs.scrap', $part), ['process_id' => $step->id, 'decision' => 'order_new',
            'scrap_reason' => 'Not started'])->assertUnprocessable();
        $necessary = Necessary::where('name', 'Order New')->value('id');
        $this->putJson(route('tdrs.update', $part), ['workorder_id' => $part->workorder_id,
            'necessaries_id' => $necessary])->assertSuccessful();
        $this->assertSame($necessary, $part->fresh()->necessaries_id);
        $this->assertFalse($part->fresh()->isScrapped());
        $this->assertDatabaseMissing('tdr_scraps', ['tdr_id' => $part->id]);
    }

    public static function orderCases(): array
    {
        return [['none'], ['remove'], ['keep'], ['po'], ['received'], ['partial'], ['late-po'], ['transfer'], ['legacy']];
    }

    /** @dataProvider orderCases */
    public function test_undo_preserves_live_route_and_protects_orders(string $case): void
    {
        $part = $this->repair('Manager');
        $wo = $part->workorder;
        $part->update(['use_process_forms' => $case !== 'none']);
        $step = $part->tdrProcesses()->create(['sort_order' => 1, 'processes' => [], 'repair_order' => 'R9783',
            'process_names_id' => ProcessName::firstOrCreate(['name' => 'NDT-1'], ['process_sheet_name' => 'NDT'])->id,
            'date_start' => '2026-01-02']);
        $this->patchJson(route('tdrs.scrap', $part), ['process_id' => $step->id, 'scrap_reason' => 'Crack',
            'decision' => $case === 'none' ? 'scrap_only' : 'order_new'])->assertOk();
        $order = $part->refresh()->replacedByTdr;
        $id = DB::table('tdr_scraps')->where('tdr_id', $part->id)->value('id');
        $step->update(['date_finish' => '2026-01-04']);
        if ($case === 'po') $order->update(['po_num' => 'P-001']);
        if ($case === 'legacy') DB::table('tdr_scraps')->where('id', $id)->update(['replacement_origin' => null]);
        if ($case === 'transfer') DB::table('transfers')->insert([
            'workorder_id' => $wo->id, 'tdr_id' => $order->id, 'component_id' => $part->component_id,
            'receipt_row_key' => 'tdr:'.$order->id,
        ]);
        if ($case === 'received') $order->update(['received' => '2026-01-06']);
        if ($case === 'partial') DB::table('workorder_part_receipts')->insert([
            'workorder_id' => $wo->id, 'row_key' => 'tdr:'.$order->id, 'received_qty' => 1,
        ]);
        $url = route('tdrs.undo-scrap', $part);
        $body = route('tdr-processes.processesBody', $part);
        $data = ['scrap_id' => $id, 'undo_reason' => 'Wrong serial number'];
        $html = $this->get($body)->assertOk()->assertSee('Undo Scrap');
        if (in_array($case, ['remove', 'keep', 'late-po'])) {
            $html->assertSee('Remove from Parts List')->assertSee('Keep in Parts List');
            $this->patchJson($url, $data)->assertUnprocessable();
        } else {
            $html->assertDontSee('Remove from Parts List');
        }
        if ($case === 'late-po') $order->update(['po_num' => 'P-002']);
        if (!in_array($case, ['remove', 'keep'])) {
            $this->patchJson($url, $data + ['order_action' => 'remove'])->assertUnprocessable();
            $this->assertTrue($part->fresh()->isScrapped());
        } else {
            $data['order_action'] = $case;
        }
        $order?->refresh();
        $this->patchJson($url, array_replace($data, ['undo_reason' => ' ']))->assertUnprocessable();
        $this->patchJson($url, $data)->assertOk();
        $this->patchJson($url, $data)->assertConflict();
        $this->assertFalse($part->refresh()->isScrapped());
        $this->assertSame($case !== 'none', $part->use_process_forms);
        $this->assertNull($part->replaced_by_tdr_id);
        $this->assertSame('2026-01-04', $step->fresh()->date_finish->toDateString());
        $this->assertSame('R9783', $step->fresh()->repair_order);
        $this->assertSame(1, $wo->tdrs()->originalStdParts()->count());
        $this->quantities($part, 1);
        $this->assertSame($step->id, $part->tdrProcesses()->sole()->id);
        $this->get($body)->assertOk()->assertDontSee('data-scrap-history', false);
        $kept = !in_array($case, ['remove', 'none']);
        $this->assertEquals((int) $kept, app(\App\Services\WorkorderPartsList::class)->rows($wo->fresh())->sum('qty'));
        if ($kept) $this->assertSame($order->getRawOriginal(), $order->fresh()->getRawOriginal());
        $record = DB::table('tdr_scraps')->find($id);
        $this->assertNotNull($record->undone_at);
        $this->assertSame(auth()->id(), $record->undone_by);
        $this->assertSame($kept ? 'keep' : $case, $record->undo_order_action);
        $this->assertSame($order?->id, data_get(json_decode($record->undo_snapshot), 'order.id'));
        $this->assertSame('part_scrap_undone', $wo->user->notifications()->sole()->data['event']);
    }

    public function test_edit_and_undo_follow_the_wo_assignee_and_preserve_the_author(): void
    {
        $part = $this->repair();
        $author = auth()->user();
        $this->patchJson(route('tdrs.scrap', $part), [
            'basis' => 'inspection', 'decision' => 'scrap_only', 'scrap_reason' => 'Incorrect measurement',
        ])->assertOk();
        $scrap = DB::table('tdr_scraps')->where('tdr_id', $part->id)->sole();
        $other = $this->createUserWithRole('Technician');
        $part->workorder->update(['user_id' => $other->id]);
        $url = route('tdrs.undo-scrap', $part);
        $edit = route('tdrs.edit-scrap', $part);
        $body = route('tdr-processes.processesBody', $part);
        $data = ['scrap_id' => $scrap->id, 'undo_reason' => 'Measurement corrected'];
        $change = ['scrap_id' => $scrap->id, 'version' => 0, 'scrap_reason' => 'Reviewed'];
        $this->get($body)->assertOk()->assertDontSee('Undo Scrap')->assertDontSee('Edit Scrap');
        $this->patchJson($edit, $change)->assertForbidden();
        $this->patchJson($url, $data)->assertForbidden();
        $this->flushSession();
        $this->actingAs($other->fresh())->get($body)->assertOk()->assertSee('Undo Scrap')->assertSee('Edit Scrap');
        $this->patchJson($edit, $change)->assertOk();
        $this->patchJson($url, $data + ['version' => 0])->assertConflict();
        $this->patchJson($url, $data + ['version' => 1])->assertOk();
        $this->assertFalse($part->fresh()->isScrapped());
        $this->assertDatabaseHas('tdr_scraps', ['id' => $scrap->id, 'user_id' => $author->id, 'undone_by' => $other->id]);
    }

    public function test_assigned_team_can_change_an_admin_scrap_and_only_remove_an_unused_replacement(): void
    {
        $part = $this->repair();
        $tech = auth()->user();
        $team = \App\Models\Team::firstOrCreate(['name' => 'Management QA']);
        $admin = $this->createUserWithRole('Admin', ['team_id' => $team->id]);
        $this->actingAs($admin)->patchJson(route('tdrs.scrap', $part), [
            'basis' => 'inspection', 'decision' => 'scrap_only', 'scrap_reason' => 'Damage',
        ])->assertOk();
        $scrap = DB::table('tdr_scraps')->where('tdr_id', $part->id)->sole();
        $url = route('tdrs.edit-scrap', $part);
        $body = route('tdr-processes.processesBody', $part);
        $add = ['scrap_id' => $scrap->id, 'version' => 0, 'decision' => 'order_new', 'scrap_reason' => 'Damage'];
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Team Leader', ['team_id' => $team->id])->fresh());
        $this->patchJson($url, $add)->assertForbidden();
        $this->flushSession();
        $leader = $this->createUserWithRole('Team Leader', ['team_id' => $tech->team_id]);
        $this->actingAs($leader->fresh())->get($body)->assertOk()->assertSee('Edit Scrap')->assertSee('Undo Scrap');
        $this->patchJson($url, $add)->assertOk();
        $this->patchJson($url, $add)->assertConflict();
        $order = $part->refresh()->replacedByTdr;
        $this->assertSame($order->id, $part->workorder->tdrs()->orderNewRows()->sole()->id);
        $this->assertDatabaseHas('tdr_scraps', ['id' => $scrap->id, 'user_id' => $admin->id,
            'replacement_id' => $order->id, 'replacement_origin' => 'created']);
        $this->flushSession();
        $this->actingAs($tech->fresh())->get($body)->assertOk()->assertSee('remove_order_id')->assertSee('Undo Scrap');
        $remove = ['scrap_id' => $scrap->id, 'version' => 1, 'decision' => 'scrap_only', 'scrap_reason' => 'Damage'];
        $this->patchJson($url, $remove)->assertUnprocessable();
        $remove['remove_order_id'] = $order->id;
        $order->update(['po_num' => 'QA-PO']);
        $this->patchJson($url, $remove)->assertUnprocessable();
        $this->assertSame($order->id, $part->fresh()->replaced_by_tdr_id);
        $order->update(['po_num' => null]);
        $this->patchJson($url, $remove)->assertOk();
        $this->assertTrue($part->refresh()->isScrapped());
        $this->assertNull($part->replaced_by_tdr_id);
        $this->assertFalse($part->workorder->tdrs()->orderNewRows()->exists());
        $saved = DB::table('tdr_scraps')->where('tdr_id', $part->id)->sole();
        $history = json_decode($saved->edit_history, true);
        $this->assertSame([$leader->id, $tech->id], array_column($history, 'user_id'));
        $this->assertSame(['created', 'removed'], array_column(array_column($history, 'decision'), 'action'));
        $this->assertSame($admin->id, $saved->user_id);
    }

    public function test_team_leader_undo_rechecks_assignee_team_and_requires_a_known_team(): void
    {
        $part = $this->repair();
        $author = auth()->user();
        $this->patchJson(route('tdrs.scrap', $part), [
            'basis' => 'inspection', 'decision' => 'scrap_only', 'scrap_reason' => 'Incorrect part',
        ])->assertOk();
        $scrap = DB::table('tdr_scraps')->where('tdr_id', $part->id)->sole();
        $leader = $this->createUserWithRole('Team Leader');
        $body = route('tdr-processes.processesBody', $part);
        $url = route('tdrs.undo-scrap', $part);
        $data = ['scrap_id' => $scrap->id, 'undo_reason' => 'Reviewed serial number'];
        $this->flushSession();
        $this->actingAs($leader->fresh())->get($body)->assertOk()->assertSee('Undo Scrap');
        $newTeam = \App\Models\Team::firstOrCreate(['name' => 'Other QA Team']);
        $author->update(['team_id' => $newTeam->id]);
        $this->patchJson($url, $data)->assertForbidden();
        $this->get($body)->assertOk()->assertDontSee('Undo Scrap');
        $newLeader = $this->createUserWithRole('Team Leader', ['team_id' => $newTeam->id]);
        $this->flushSession();
        $this->actingAs($newLeader->fresh())->get($body)->assertOk()->assertSee('Undo Scrap');
        $author->update(['team_id' => null]);
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Team Leader', ['team_id' => null])->fresh())
            ->get($body)->assertOk()->assertDontSee('Undo Scrap');
        $this->patchJson($url, $data)->assertForbidden();
        $author->update(['team_id' => $newTeam->id]);
        $this->flushSession();
        $this->actingAs($newLeader->fresh())->patchJson($url, $data)->assertOk();
        $this->assertFalse($part->fresh()->isScrapped());
        $this->assertDatabaseHas('tdr_scraps', ['id' => $scrap->id, 'user_id' => $author->id, 'undone_by' => $newLeader->id]);
    }

    public function test_undo_is_forbidden_for_other_technicians_other_teams_and_closed_workorders(): void
    {
        $part = $this->repair();
        $step = $part->tdrProcesses()->create(['sort_order' => 1, 'processes' => [], 'date_start' => today(),
            'process_names_id' => ProcessName::whereIdentityName('Machining')->firstOrFail()->id]);
        $this->patchJson(route('tdrs.scrap', $part), ['process_id' => $step->id, 'scrap_reason' => 'Outside limits'])->assertOk();
        $url = route('tdrs.undo-scrap', $part);
        $body = route('tdr-processes.processesBody', $part);
        $data = ['scrap_id' => DB::table('tdr_scraps')->where('tdr_id', $part->id)->value('id'), 'undo_reason' => 'Error'];
        foreach (['Technician', 'Team Leader'] as $role) {
            $this->flushSession();
            $this->actingAs($this->createUserWithRole($role, ['ec_access' => true,
                'team_id' => \App\Models\Team::firstOrCreate(['name' => 'Other QA Team'])->id])->fresh());
            $this->get($body)->assertOk()->assertDontSee('Undo Scrap')->assertDontSee('data-undo-dialog', false);
            $this->patchJson($url, $data)->assertForbidden();
        }
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Admin')->fresh());
        $part->workorder->forceFill(['done_at' => now()])->save();
        $this->get($body)->assertOk()->assertDontSee('Undo Scrap');
        $this->patchJson($url, $data)->assertConflict();
        $part->workorder->forceFill(['done_at' => null])->save();
        $this->get($body)->assertOk()->assertSee('Undo Scrap');
        $this->patchJson($url, $data)->assertOk();
        $this->patchJson(route('tdrs.scrap', $part), ['process_id' => $step->id, 'scrap_reason' => 'Second decision'])->assertOk();
        $this->patchJson($url, $data)->assertConflict();
        $this->assertTrue($part->fresh()->isScrapped());
    }

    public function test_scrap_with_order_keeps_route_card_and_second_item(): void
    {
        $part = $this->repair();
        $this->quantities($part, 1);
        $machining = $part->tdrProcesses()->create(['sort_order' => 1, 'processes' => [],
            'process_names_id' => ProcessName::whereIdentityName('Machining')->firstOrFail()->id,
            'date_start' => '2026-01-01', 'date_finish' => '2026-01-02']);
        $work = MachiningWorkStep::create(['tdr_process_id' => $machining->id, 'step_index' => 1, 'date_start' => '2026-01-01']);
        $ec = app(EcStandaloneRegister::class)->insertProcess($part, [
            'process_names_id' => ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC'])->id,
            'processes' => [],
        ]);
        app(EcStandaloneRegister::class)->createDraft($ec, $part, auth()->user());
        $card = EcRegisterEntry::where('tdr_process_id', $ec->id)->sole();
        $ndt = $part->tdrProcesses()->create(['sort_order' => 3, 'processes' => [],
            'process_names_id' => ProcessName::firstOrCreate(['name' => 'NDT-1'], ['process_sheet_name' => 'NDT'])->id,
            'date_start' => '2026-01-03', 'repair_order' => 'R9783']);
        $pending = $part->tdrProcesses()->create(['sort_order' => 4, 'processes' => [],
            'process_names_id' => ProcessName::firstOrCreate(['name' => 'Paint'], ['process_sheet_name' => 'Paint'])->id]);
        $before = $part->tdrProcesses()->get()->toArray();
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()->assertSee('data-scrap-part', false);
        $this->putJson(route('tdrs.update', $part), ['necessaries_id' => Necessary::where('name','Order New')->value('id')])
            ->assertUnprocessable()->assertJsonValidationErrors('necessaries_id');
        $data = ['scrap_reason' => 'Crack detected', 'decision' => 'order_new', 'process_id' => $ndt->id];
        $this->patchJson(route('tdrs.scrap', $part), $data + ['scrapped_on' => '2026-01-04'])->assertOk();
        $this->assertTrue($part->refresh()->isScrapped());
        $this->assertTrue($part->replacedByTdr->isOrderNew());
        $this->assertSame('KEEP-01', $part->serial_number);
        $this->assertSame($before, $part->tdrProcesses()->get()->toArray());
        $this->assertSame($card->getRawOriginal(), $card->fresh()->getRawOriginal());
        $this->assertNotNull($work->fresh());
        $this->assertFalse(app(\App\Services\WorkorderStdApplicability::class)->appliesToActiveWork($pending->fresh()));
        $this->patchJson(route('tdrprocesses.updateDate', $machining), ['date_start' => null])->assertUnprocessable();
        $this->assertNotNull($work->fresh());
        $this->quantities($part, 1);
        $this->patchJson(route('tdrs.scrap', $part), $data)->assertUnprocessable();
        $this->assertSame(1, $part->workorder->tdrs()->orderNewRows()->count());
        $this->assertTrue((bool) $part->workorder->fresh()->new_parts);
        $this->assertSame(1, app(\App\Services\WorkorderPartsList::class)->rows($part->workorder)
            ->where('tdr_id', $part->replaced_by_tdr_id)->sum('qty'));
        $this->get(route('tdrs.show', $part->workorder_id))->assertOk()->assertSee('Scrap & Order New');
        $this->deleteJson(route('tdrs.destroy', $part->replaced_by_tdr_id))->assertUnprocessable();
        $this->assertSame(1, DB::table('tdr_scraps')->where('tdr_id', $part->id)->count());
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()->assertSee('Completed')
            ->assertSee('SCRAP')->assertSee('Awaiting return')->assertSee('Cancelled')->assertDontSee('ajax-delete-process');
        $this->deleteJson(route('tdrs.destroy', $part))->assertStatus(403);
        $this->putJson(route('tdrs.update', $part), ['serial_number' => 'new'])->assertUnprocessable();
        $ndt->update(['date_finish' => '2026-01-05']);
        $this->assertNotNull($ndt->fresh()->date_finish);
        $this->assertNull($pending->fresh()->date_start);
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()->assertDontSee('Awaiting return');
    }

    public function test_scrap_only_excludes_once_even_without_repair_code_and_preserves_started_work(): void
    {
        $part = $this->repair('Manager');
        $part->update(['necessaries_id' => null]);
        $this->quantities($part, 2);
        $ndt = $part->workorder->stdProcesses()->create([
            'std_type' => 'ndt', 'repair_order' => 'R9773',
            'process_name_id' => ProcessName::firstOrCreate(['name' => 'STD NDT List'], ['process_sheet_name' => 'NDT'])->id,
            'date_start' => '2026-01-01', 'date_finish' => '2026-01-03',
        ])->refresh();
        $machining = $part->tdrProcesses()->create(['processes' => [], 'repair_order' => 'AT']);
        MachiningWorkStep::create(['tdr_process_id' => $machining->id, 'step_index' => 1, 'date_start' => today()]);
        $this->putJson(route('tdrs.update', $part), ['necessaries_id' => Necessary::where('name','Order New')->value('id')])
            ->assertUnprocessable()->assertJsonValidationErrors('necessaries_id');
        $this->patchJson(route('tdrs.scrap', $part), ['scrap_reason' => 'Beyond limits', 'process_id' => $machining->id + 99])
            ->assertUnprocessable();
        $this->patchJson(route('tdrs.scrap', $part), ['scrap_reason' => 'Beyond limits', 'process_id' => $machining->id])
            ->assertOk()->assertJsonPath('replacement_id', null);
        $this->quantities($part, 1);
        $this->assertNull($part->workorder->fresh()->done_at);
        $this->assertSame($ndt->getRawOriginal(), $ndt->fresh()->getRawOriginal());
        $this->assertNull($machining->fresh()->date_finish);
        $this->assertEmpty(app(\App\Services\WorkorderPartsList::class)->rows($part->workorder));
        $this->assertSame('Interrupted', json_decode(DB::table('tdr_scraps')->where('tdr_id', $part->id)->value('process_states'), true)[$machining->id]);
        $this->deleteJson(route('tdrs.destroy', $part))->assertUnprocessable();
    }
}
