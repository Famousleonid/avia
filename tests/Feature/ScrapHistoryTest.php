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

    public function test_undo_is_hidden_and_forbidden_for_technician_team_leader_and_closed_workorders(): void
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
            $this->actingAs($this->createUserWithRole($role, ['ec_access' => true])->fresh());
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
        $this->get(route('tdr-processes.processesBody', $part))->assertOk()->assertSee('data-scrap-process', false);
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
