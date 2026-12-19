<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\TdrPrintFormController;
use App\Models\Code;
use App\Models\Component;
use App\Models\ManualPartGroup;
use App\Models\ManualProcess;
use App\Models\ManualServiceBulletin;
use App\Models\Necessary;
use App\Models\Process;
use App\Models\ProcessName;
use App\Models\StdProcess;
use App\Models\Tdr;
use App\Models\Unit;
use App\Models\Workorder;
use App\Models\WorkorderStdProcess;
use App\Services\ProcessVendorCache;
use App\Services\ProcessVendorQueue;
use App\Services\QuantumKitIssues;
use App\Services\WorkorderPartsList;
use App\Services\WorkorderStdProcessItemsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class WorkorderStdReviewTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_old_orders_keep_their_print_and_queue_until_one_order_explicitly_switches(): void
    {
        $wo = $this->openReviewWorkorder('Repair');
        $wo->forceFill(['std_workflow_version' => Workorder::STD_LEGACY,
            'scope_type' => null, 'approve_at' => now()->subDay(), 'approve_name' => 'QA'])->saveQuietly();
        $closed = $this->createWorkorder(['instruction_id' => $wo->instruction_id, 'unit_id' => $wo->unit_id]);
        $closed->forceFill(['std_workflow_version' => Workorder::STD_LEGACY, 'done_at' => now()])->saveQuietly();
        $manual = $wo->unit->manuals;
        $kitPart = $this->createComponent($manual, ['kit' => true, 'ipl_num' => '1-20', 'units_assy' => 1]);
        $replacement = $this->createComponent($manual, ['ipl_num' => '1-21']);
        $paint = $this->createComponent($manual, ['paint_list' => true, 'ipl_num' => '1-25', 'units_assy' => 2]);
        $order = $this->createOrder($wo, $kitPart, $replacement, 1);
        $order->update(['po_num' => 'PO-HISTORICAL']);
        $this->createOrder($closed, $kitPart, $replacement, 1);

        $preview = route('workorders.std-workflow.preview', $wo);
        $apply = route('workorders.std-workflow.apply', $wo);
        $papers = route('tdrs.show.fragments', ['id' => $wo->id, 'std_workflow_papers' => 1]);
        $ordinary = route('tdrs.prlForm', $wo->id);
        $queue = app(ProcessVendorQueue::class);
        $this->get(route('tdrs.show', $wo->id))->assertOk()
            ->assertSee('data-std-workflow-preview', false)->assertSee('tdrStdWorkflowModal')
            ->assertDontSee('NDT STD');
        $this->get($ordinary)->assertOk()->assertSee($replacement->part_number);
        $this->get(route('tdrs.prl-review', $wo))->assertRedirect($ordinary);
        $this->getJson($papers)->assertForbidden();
        $this->assertEmpty($queue->rows([$wo->id])->where('source', 'STD PAINT'));
        $beforePreview = $wo->stdProcessItems()->orderBy('id')->get()->toArray();
        $this->get($preview)->assertOk()->assertSee('Standard processes after applying')->assertDontSee('Printed parts lists');
        $this->get($preview.'?fragment=1')->assertOk()->assertSee('Standard processes after applying')
            ->assertSee('data-can-apply="1"', false)->assertDontSee('Keep current workflow');
        $this->assertSame(Workorder::STD_LEGACY, $wo->fresh()->stdWorkflowVersion());
        $this->assertSame($beforePreview, $wo->stdProcessItems()->orderBy('id')->get()->toArray());

        $this->patch(route('workorders.std-workflow.apply', $closed))->assertForbidden();
        $this->get(route('tdrs.prlForm', $closed->id))->assertOk()->assertSee($replacement->part_number);
        $this->patchJson($apply)->assertOk()->assertJsonPath('applied', true);
        $this->patch($apply)->assertRedirect(route('tdrs.show', $wo->id));
        $groups = $this->getJson($papers)->assertOk()->json();
        $this->assertStringNotContainsString('data-std-workflow-preview', $groups['std']);
        $this->assertStringContainsString('NDT STD', $groups['std']);
        $this->assertStringContainsString($ordinary, $groups['prl']);
        $this->assertStringNotContainsString('PRL Review', $groups['prl']);
        $this->get($ordinary)->assertOk()->assertSee($replacement->part_number);
        $this->get(route('tdrs.prl-review', $wo))->assertRedirect($ordinary);
        $this->assertSame(2, $queue->rows([$wo->id])->firstWhere('component_id', $paint->id)['qty']);
        $this->assertSame('PO-HISTORICAL', $order->fresh()->po_num);
        $this->assertSame(Workorder::STD_LEGACY, $closed->fresh()->stdWorkflowVersion());
        $this->assertSame(1, \Spatie\Activitylog\Models\Activity::where('event', 'std_workflow_changed')
            ->where('subject_id', $wo->id)->count());
    }

    public function test_std_history_blocks_relabeling_an_existing_batch_and_a_draft_is_assigned_on_release(): void
    {
        $wo = $this->openReviewWorkorder('Repair');
        $wo->forceFill(['std_workflow_version' => Workorder::STD_LEGACY])->save();
        $process = ProcessName::whereIdentityName('STD Paint List')->firstOrFail();
        $historical = WorkorderStdProcess::create([
            'workorder_id' => $wo->id, 'process_name_id' => $process->id, 'std_type' => 'paint',
            'date_start' => '2026-11-01', 'repair_order' => 'RO-HISTORICAL',
        ]);
        $this->get(route('workorders.std-workflow.preview', $wo))->assertOk()
            ->assertSee('existing STD repair order')->assertDontSee('Apply STD Review to this WO');
        $this->get(route('workorders.std-workflow.preview', [$wo, 'fragment' => 1]))->assertOk()
            ->assertSee('data-can-apply="0"', false)->assertSee('existing STD repair order');
        $this->patchJson(route('workorders.std-workflow.apply', $wo))->assertUnprocessable();
        $this->assertSame(Workorder::STD_LEGACY, $wo->fresh()->stdWorkflowVersion());
        $this->assertSame('RO-HISTORICAL', $historical->fresh()->repair_order);

        $draft = $this->createWorkorder(['instruction_id' => $this->createDraftInstruction()->id, 'is_draft' => true]);
        $this->assertNull($draft->getAttribute('std_workflow_version'));
        $draft->load('instruction');
        $draft->update(['is_draft' => false, 'instruction_id' => $wo->instruction_id]);
        $this->assertSame(Workorder::STD_REVIEW_V1, $draft->fresh()->stdWorkflowVersion());

        $draft = $this->createWorkorder([
            'instruction_id' => $this->createDraftInstruction()->id, 'is_draft' => true,
            'unit_id' => $wo->unit_id, 'scope_type' => Unit::SCOPE_COMPONENT,
            'scope_component_id' => $this->createComponent($wo->unit->manuals)->id,
        ]);
        $draft->update(['is_draft' => false, 'instruction_id' => $wo->instruction_id]);
        $this->assertSame(Workorder::STD_REVIEW_V1, $draft->fresh()->stdWorkflowVersion());

        $other = $this->createWorkorder();
        $this->assertFalse($other->usesStdProcesses());
        $other->update(['instruction_id' => $this->createOverhaulInstruction()->id]);
        $this->assertTrue($other->fresh()->usesStdProcesses());
        $this->assertFalse($other->fresh()->usesStdReview());
    }

    public function test_ineligible_part_and_assembly_workorders_cannot_open_or_activate_std_review(): void
    {
        $repair = $this->openReviewWorkorder('Repair');
        $part = $this->createComponent($repair->unit->manuals);
        $inspection = $this->createInstruction(['name' => '60 Month Inspection', 'use_std_processes' => true]);
        $overhaul = $this->createOverhaulInstruction();

        foreach ([
            ['instruction_id' => $inspection->id, 'scope_type' => Unit::SCOPE_COMPONENT, 'scope_component_id' => $part->id],
            ['instruction_id' => $inspection->id, 'scope_type' => Unit::SCOPE_PART_GROUP_OPTION],
            ['instruction_id' => $overhaul->id, 'scope_type' => Unit::SCOPE_COMPONENT, 'scope_component_id' => $part->id],
            ['instruction_id' => $overhaul->id, 'scope_type' => Unit::SCOPE_PART_GROUP_OPTION],
        ] as $attributes) {
            $wo = $this->createWorkorder($attributes + ['unit_id' => $repair->unit_id]);
            $this->assertFalse($wo->usesStdProcesses());

            $wo->forceFill(['std_workflow_version' => Workorder::STD_LEGACY])->saveQuietly();
            $this->get(route('tdrs.show', $wo->id))->assertOk()
                ->assertDontSee('Preview STD Review')->assertDontSee('id="tdr-std-paper-group"', false);
            $this->get(route('workorders.std-workflow.preview', $wo))->assertForbidden();
            $this->patch(route('workorders.std-workflow.apply', $wo))->assertForbidden();

            $wo->forceFill(['std_workflow_version' => Workorder::STD_REVIEW_V1])->saveQuietly();
            $this->get(route('tdrs.prl-review', $wo))->assertRedirect(route('tdrs.prlForm', $wo->id));
            $this->getJson(route('workorders.std-review.parts', [$wo, 'ndt']).'?ipl='.$part->ipl_num)->assertForbidden();
            foreach (['ndt', 'cad', 'stress', 'paint'] as $type) {
                $this->get(route('tdrs.'.$type.'Std', $wo->id))->assertForbidden();
            }
            $this->get(route('tdrs.prlForm', $wo->id))->assertOk();
            $this->assertSame(Workorder::STD_REVIEW_V1, $wo->fresh()->stdWorkflowVersion());
        }

        $completeUnit = $this->createWorkorder([
            'instruction_id' => $overhaul->id, 'unit_id' => $repair->unit_id, 'scope_type' => Unit::SCOPE_FULL_UNIT,
        ]);
        $this->assertTrue($completeUnit->usesStdProcesses());
        $this->assertFalse($completeUnit->usesStdReview());
        $this->get(route('tdrs.ndtStd', $completeUnit->id))->assertOk();
    }

    public function test_repair_can_choose_optional_std_for_every_work_scope_without_adding_a_kit(): void
    {
        $example = $this->openReviewWorkorder('Repair');
        $repair = $this->createInstruction(['name' => 'Repair', 'use_std_processes' => false]);
        $manual = $example->unit->manuals;
        $head = $this->createComponent($manual, ['ipl_num' => '1-10']);
        $part = $this->createComponent($manual, ['ipl_num' => '1-20', 'units_assy' => 4, 'kit' => true,
            'ndt_list' => true, 'cad_list' => true, 'paint_list' => true]);
        $other = $this->createComponent($manual, ['ipl_num' => '1-30', 'ndt_list' => true]);
        $groupId = $this->postJson(route('manuals.part-groups.store', $manual), [
            'type' => ManualPartGroup::TYPE_ASSY, 'name' => 'Repair Assembly', 'default_component_id' => $head->id,
            'applies_to' => ManualPartGroup::validScopes(), 'component_ids' => [$head->id, $part->id],
            'member_qty' => [$part->id => 2],
        ])->assertOk()->json('group.id');
        $option = ManualPartGroup::findOrFail($groupId)->options()->sole();
        $queue = app(ProcessVendorQueue::class);
        $forecast = app(\App\Services\WorkorderCompletionForecast::class);
        $cad = ProcessName::whereIdentityName('STD CAD List')->firstOrFail();

        foreach ([
            [Unit::SCOPE_FULL_UNIT, [], 4],
            [Unit::SCOPE_PART_GROUP_OPTION, ['scope_part_group_option_id' => $option->id], 2],
            [Unit::SCOPE_COMPONENT, ['scope_component_id' => $part->id], 1],
        ] as [$scope, $attributes, $qty]) {
            $wo = $this->createWorkorder($attributes + ['instruction_id' => $repair->id, 'unit_id' => $example->unit_id,
                'scope_type' => $scope, 'approve_at' => now()->subDay()]);
            $ndtForm = route('tdrs.ndtStd', $wo->id);
            $this->assertSame(Workorder::STD_DISABLED, $wo->stdWorkflowVersion());
            $this->get(route('tdrs.show', $wo->id))->assertOk()->assertSee('STD Optional')
                ->assertDontSee(route('tdrs.kitForm', $wo->id));
            $this->get($ndtForm)->assertForbidden();
            $this->patchJson(route('workorders.std-workflow.apply', $wo))->assertOk();
            $wo->refresh();
            $ndt = $this->get($ndtForm)->assertOk()->assertSee($part->part_number);
            $ndt->assertViewHas('ndt_components', fn ($rows) => (int) collect($rows)->firstWhere('part_number', $part->part_number)->qty === $qty);
            if ($scope !== Unit::SCOPE_FULL_UNIT) {
                $ndt->assertDontSee($other->part_number);
            }
            $this->get(route('tdrs.kitForm', $wo->id))->assertRedirect(route('tdrs.prlForm', $wo->id));
            $this->getJson(route('quality.workorder', ['q' => $wo->number]))->assertOk()->assertJsonPath('workorder.std_processes', []);
            $this->assertSame($qty, $queue->rows([$wo->id])->firstWhere('source', 'STD PAINT')['qty']);

            $cadRow = $wo->stdProcesses()->firstOrCreate(['process_name_id' => $cad->id], ['std_type' => 'cad']);
            $this->assertEmpty($forecast->stdOperations($wo, collect([$cadRow])));
            $cadRow->update(['date_start' => today()]);
            $this->assertCount(1, $forecast->stdOperations($wo, collect([$cadRow])));
        }
    }

    public function test_assembly_overhaul_automatically_uses_scoped_standard_forms_kit_and_prl(): void
    {
        $overhaul = $this->createOverhaulInstruction();
        $wo = $this->openReviewWorkorder('Repair');
        $manual = $wo->unit->manuals;
        $head = $this->createComponent($manual, ['ipl_num' => '1-10']);
        $flags = ['ndt_list' => true, 'cad_list' => true, 'stress_relief_list' => true, 'paint_list' => true];
        $inScope = $this->createComponent($manual, $flags + ['ipl_num' => '1-20', 'units_assy' => 4]);
        $outside = $this->createComponent($manual, $flags + ['ipl_num' => '1-30', 'units_assy' => 4, 'kit' => true]);
        $kit = $this->createComponent($manual, ['ipl_num' => '1-40', 'units_assy' => 4, 'kit' => true, 'ndt_list' => true]);
        $ordered = $this->createComponent($manual, ['ipl_num' => '1-50', 'units_assy' => 4]);
        $scopes = ManualPartGroup::validScopes();
        $payload = [
            'type' => ManualPartGroup::TYPE_ASSY, 'name' => 'Overhaul Assembly', 'applies_to' => $scopes,
            'component_ids' => [$head->id, $inScope->id, $kit->id, $ordered->id],
            'default_component_id' => $head->id,
            'member_qty' => [$head->id => 1, $inScope->id => 2, $kit->id => 2, $ordered->id => 1],
        ];
        $groupId = $this->postJson(route('manuals.part-groups.store', $manual), $payload)
            ->assertOk()->assertJsonMissingPath('group.overhaul_std_enabled')->json('group.id');
        $group = ManualPartGroup::findOrFail($groupId);
        $wo->update(['scope_type' => Unit::SCOPE_PART_GROUP_OPTION, 'scope_part_group_option_id' => $group->options()->sole()->id]);
        $this->assertTrue($wo->fresh()->usesStdReview());
        $this->get(route('tdrs.ndtStd', $wo->id))->assertOk();

        $wo->update(['instruction_id' => $overhaul->id]);
        $this->assertTrue($wo->fresh()->usesStdProcesses());
        $this->createOrder($wo, $ordered, $ordered, 1);
        $this->createOrder($wo, $kit, $kit, 2);

        $formCounts = $this->get(route('tdrs.show', $wo->id))->assertOk()
            ->assertSee('id="tdr-std-paper-group"', false)->viewData('stdFormCounts');
        $items = app(WorkorderStdProcessItemsService::class);
        foreach (['ndt', 'cad', 'stress', 'paint'] as $type) {
            $this->get(route('tdrs.'.$type.'Std', $wo->id))->assertOk()->assertSee($inScope->part_number)
                ->assertDontSee($outside->part_number)->assertDontSee($kit->part_number);
            $active = collect($items->snapshotRowsForWorkorder($wo->fresh(), $type))->where('qty', '>', 0);
            $this->assertSame([$inScope->id], $active->pluck('component_id')->values()->all());
            $this->assertSame(2, $formCounts[$type]);
            $this->assertSame(2, $active->sole()['qty']);
        }
        $print = app(TdrPrintFormController::class);
        $kitRow = $print->kitRows($wo->fresh())->sole();
        $this->assertSame($kit->part_number, $kitRow['component']['part_number']);
        $this->assertSame(2, $kitRow['qty']);
        $prl = $this->get(route('tdrs.prlForm', $wo->id))->assertOk()->assertSee($ordered->part_number);
        $this->assertSame(1, $prl->viewData('ordersParts')->sum('qty'));
        $this->assertSame(4, (int) $kit->fresh()->units_assy);

        $inScope->update(['stress_relief_list' => false]);
        $stressForm = route('tdrs.stressStd', $wo->id);
        $formCounts = $this->get(route('tdrs.show', $wo->id))->assertOk()
            ->assertSee($stressForm)
            ->assertSee('No standard Stress positions in this assembly')
            ->assertDontSee('id="woAssyConfigurationOpen"', false)
            ->assertDontSee('id="woAssyConfigurationModal"', false)
            ->viewData('stdFormCounts');
        $this->assertSame(0, $formCounts['stress']);
        $this->get($stressForm)->assertOk()->assertSee('No Stress Relief components with stress_relief_list flag');

        $this->getJson(route('quality.workorder', ['q' => $wo->number]))->assertOk()
            ->assertJsonPath('workorder.std_processes.0.required', true);
        $wo->update(['instruction_id' => $this->createInstruction(['name' => 'Repair', 'use_std_processes' => true])->id]);
        $this->get(route('tdrs.ndtStd', $wo->id))->assertOk();
        $this->get(route('tdrs.kitForm', $wo->id))->assertRedirect(route('tdrs.prlForm', $wo->id));
    }

    public function test_cached_vendor_rows_respect_a_workorder_restored_to_its_legacy_rules(): void
    {
        config(['cache.default' => 'array']);
        $workorder = $this->openReviewWorkorder('Repair');
        $workorder->forceFill(['approve_at' => now()->subDay(), 'approve_name' => 'QA'])->saveQuietly();
        $part = $this->createComponent($workorder->unit->manuals, ['ipl_num' => '1-60', 'units_assy' => 2, 'paint_list' => true]);

        $cache = app(ProcessVendorCache::class);
        $cache->refresh();
        $this->assertCount(1, $cache->read()['rows']->where('workorder_id', $workorder->id)->where('source', 'STD PAINT'));

        $workorder->update(['scope_type' => Unit::SCOPE_COMPONENT, 'scope_component_id' => $part->id]);
        $this->assertEmpty($cache->read()['rows']->where('workorder_id', $workorder->id)->where('source', 'STD PAINT'));
        $this->assertSame(1, app(ProcessVendorQueue::class)->rows([$workorder->id])->firstWhere('source', 'STD PAINT')['qty']);
        $workorder->update(['scope_type' => Unit::SCOPE_FULL_UNIT, 'scope_component_id' => null]);
        $this->assertCount(1, $cache->read()['rows']->where('workorder_id', $workorder->id)->where('source', 'STD PAINT'));

        $workorder->forceFill(['std_workflow_version' => Workorder::STD_LEGACY])->save();
        $read = $cache->read();
        $this->assertTrue($read['cache']['ready']);
        $this->assertEmpty($read['rows']->where('workorder_id', $workorder->id)->where('source', 'STD PAINT'));
    }

    public function test_any_enabled_inspection_can_edit_std_and_restore_hidden_cad_positions(): void
    {
        $wo = $this->openReviewWorkorder('120 Month Inspection');
        $manual = $wo->unit->manuals;
        $process = $this->approvedProcess($wo, 'cad', 'Cad plate');
        $part = $this->createComponent($manual, ['ipl_num' => '1-80', 'units_assy' => 8]);
        $this->createOrder($wo, $part, $part, 4);
        $wo->forceFill(['approve_at' => now()->subDay(), 'approve_name' => 'QA'])->saveQuietly();
        $lookup = route('workorders.std-review.parts', [$wo, 'cad']).'?ipl=1-80';
        $update = route('workorders.std-review.update', [$wo, 'cad', $part]);
        $form = route('tdrs.cadStd', $wo->id);
        $papers = route('tdrs.show.fragments', ['id' => $wo->id, 'std_workflow_papers' => 1]);
        $this->assertStringNotContainsString('badge bg-success', $this->getJson($papers)->assertOk()->json('std'));
        $this->getJson($lookup)->assertOk()->assertJsonPath('parts.0.max_qty', 4)
            ->assertJsonPath('parts.0.part_number', $part->part_number);
        $this->patchJson($update, ['action' => 'quantity', 'qty' => 5, 'process' => $process])->assertUnprocessable();
        $this->patchJson($update, ['action' => 'quantity', 'qty' => 4, 'process' => 'Unapproved'])->assertUnprocessable();
        $this->patchJson($update, ['action' => 'quantity', 'qty' => 4, 'process' => $process])->assertOk();
        $this->patchJson($update, ['action' => 'quantity', 'qty' => 3, 'process' => $process])->assertOk();
        $items = app(WorkorderStdProcessItemsService::class);
        $this->assertSame(3, collect($items->snapshotRowsForWorkorder($wo, 'cad'))->sole()['qty']);
        $this->assertSame(3, $this->get(route('tdrs.show', $wo->id))->assertOk()->viewData('stdFormCounts')['cad']);
        $this->assertStringContainsString('>3</span>', $this->getJson($papers)->assertOk()->json('std'));
        $this->assertSame(3, app(ProcessVendorQueue::class)->rows([$wo->id])->firstWhere('source', 'STD CAD')['qty']);
        $this->get($form)->assertOk()->assertSee('Add by IPL')->assertSee($part->part_number)
            ->assertSee('data-std-review-field="part_number"', false)
            ->assertSee('data-std-review-field="description"', false);
        foreach (['ndt', 'stress'] as $type) {
            $this->get(route('tdrs.'.$type.'Std', $wo->id))->assertOk()->assertSee('Add by IPL');
        }
        $this->getJson(route('quality.workorder', ['q' => $wo->number]))
            ->assertOk()->assertJsonPath('workorder.std_processes', []);

        $this->patchJson($update, ['action' => 'crossout', 'crossed_out' => true])->assertOk();
        $row = collect($items->snapshotRowsForWorkorder($wo, 'cad'))->sole();
        $this->assertTrue($row['manual_crossed_out']);
        $this->assertSame(0, $row['qty']);
        $this->assertStringNotContainsString('badge bg-success', $this->getJson($papers)->assertOk()->json('std'));
        $this->assertSame([], $items->applicablePreviewTypes($wo, ['cad']));
        $this->assertEmpty(app(ProcessVendorQueue::class)->rows([$wo->id])->where('source', 'STD CAD'));
        $this->get($form)->assertOk()->assertDontSee($part->part_number)->assertViewHas('cad_components', []);
        $hidden = $this->get($form.'?show_excluded=1')->assertOk()->assertSee($part->part_number)
            ->assertSee('class="data-row std-grid-row std-group-crossed-out std-manual-crossed-out"', false)
            ->assertSee('title="Restore this position"', false)->assertDontSee('std-hidden-positions');
        $this->assertTrue($hidden->viewData('cad_components')[0]->manual_crossed_out);
        $this->patchJson($update, ['action' => 'crossout', 'crossed_out' => false])->assertOk();
        $this->assertStringContainsString('>3</span>', $this->getJson($papers)->assertOk()->json('std'));
        $this->assertSame(['cad'], $items->applicablePreviewTypes($wo, ['cad']));
        $this->assertFalse((bool) $part->fresh()->cad_list);
        $this->assertDatabaseCount('workorder_std_adjustments', 1);

        $wo->instruction->update(['use_std_processes' => false]);
        $this->getJson($lookup)->assertOk();
        $overhaul = $this->createOverhaulInstruction();
        $wo->update(['instruction_id' => $overhaul->id]);
        $this->patchJson($update, ['action' => 'crossout', 'crossed_out' => true])->assertForbidden();
        $this->get(route('tdrs.prl-review', $wo))->assertRedirect(route('tdrs.prlForm', $wo->id));
    }

    /** @dataProvider manuallyReviewableStdSheets */
    public function test_std_review_restores_a_manually_excluded_item_in_its_original_position(string $type, string $flag, string $rowClass): void
    {
        $wo = $this->openReviewWorkorder('Repair');
        $manual = $wo->unit->manuals;
        $before = $this->createComponent($manual, ['ipl_num' => '1-70', $flag => true]);
        $part = $this->createComponent($manual, ['ipl_num' => '1-80', $flag => true]);
        $after = $this->createComponent($manual, ['ipl_num' => '1-90', $flag => true]);
        $ordered = $this->createComponent($manual, ['ipl_num' => '1-100', $flag => true]);
        $repair = $this->createComponent($manual, ['ipl_num' => '1-110', $flag => true]);
        $this->createOrder($wo, $ordered, $ordered, 1);
        Tdr::create([
            'workorder_id' => $wo->id, 'component_id' => $repair->id, 'qty' => 1,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Repair'])->id,
            'codes_id' => Code::firstOrCreate(['name' => 'Damaged'], ['code' => 'DMG'])->id,
        ]);
        $form = route('tdrs.'.$type.'Std', $wo->id);
        $update = route('workorders.std-review.update', [$wo, $type, $part]);
        $expectedOrder = [$before->part_number, $part->part_number, $after->part_number];
        $this->get($form)->assertOk()->assertSeeInOrder($expectedOrder)->assertSee('Show crossed-out rows')
            ->assertDontSee($ordered->part_number)->assertDontSee($repair->part_number);
        $this->patchJson($update, ['action' => 'crossout', 'crossed_out' => true])->assertOk();
        $this->get($form)->assertOk()->assertDontSee($part->part_number);
        $hidden = $this->get($form.'?show_excluded=1')->assertOk()->assertSeeInOrder($expectedOrder)
            ->assertSee('class="'.$rowClass.' std-grid-row std-group-crossed-out std-manual-crossed-out"', false)
            ->assertSee('data-std-review-field="part_number"', false)
            ->assertSee('data-std-review-field="description"', false)
            ->assertSee('title="Restore this position"', false)->assertDontSee('std-hidden-positions');
        $visibleFixtureRows = fn ($response) => collect($response->viewData($type.'_components'))
            ->whereIn('part_number', $expectedOrder)->pluck('manual_crossed_out')->all();
        $this->assertSame([false, true, false], $visibleFixtureRows($hidden));

        $this->patchJson($update, ['action' => 'crossout', 'crossed_out' => false])->assertOk();
        $restored = $this->get($form.'?show_excluded=1')->assertOk()->assertSeeInOrder($expectedOrder);
        $this->assertSame([false, false, false], $visibleFixtureRows($restored));
        $this->get($form)->assertOk()->assertSeeInOrder($expectedOrder)
            ->assertDontSee($ordered->part_number)->assertDontSee($repair->part_number);
    }

    public static function manuallyReviewableStdSheets(): array
    {
        return [
            'NDT' => ['ndt', 'ndt_list', 'data-row-ndt'],
            'CAD' => ['cad', 'cad_list', 'data-row'],
            'Stress Relief' => ['stress', 'stress_relief_list', 'data-row'],
        ];
    }

    public function test_repair_prints_actual_orders_in_ordinary_prl_without_kit_candidates(): void
    {
        $wo = $this->openReviewWorkorder('Repair');
        $manual = $wo->unit->manuals;
        $prl = route('tdrs.prlForm', $wo->id);
        $kit = $this->createComponent($manual, ['kit' => true, 'ipl_num' => '1-30', 'units_assy' => 3, 'ndt_list' => true]);
        $blank = $this->createComponent($manual, ['kit' => true, 'ipl_num' => '1-40', 'units_assy' => 2, 'ndt_list' => true]);
        $replacement = $this->createComponent($manual, ['ipl_num' => '1-31', 'units_assy' => 3]);
        $extra = $this->createComponent($manual, ['ipl_num' => '1-50', 'units_assy' => 2]);
        $this->get($prl)->assertOk()->assertDontSee($kit->part_number)->assertDontSee($blank->part_number)
            ->assertViewHas('ordersParts', fn ($rows): bool => $rows->isEmpty());

        $order = $this->createOrder($wo, $kit, $replacement, 2);
        $extraOrder = $this->createOrder($wo, $extra, $extra, 1);
        $bulletin = ManualServiceBulletin::create([
            'manual_id' => $manual->id, 'oem_service_bulletin_no' => 'TEST-321', 'is_active' => true,
        ]);
        $order->update(['manual_service_bulletin_id' => $bulletin->id]);
        $extraOrder->update(['manual_service_bulletin_id' => $bulletin->id]);

        \App\Models\WorkorderKitPrlCrossout::create([
            'workorder_id' => $wo->id, 'component_id' => $kit->id, 'form_type' => 'rpr',
            'created_by_user_id' => $wo->user_id,
        ]);
        Tdr::create([
            'workorder_id' => $wo->id, 'component_id' => $blank->id, 'qty' => 1,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Repair'])->id,
            'codes_id' => Code::firstOrCreate(['name' => 'Damaged'], ['code' => 'DMG'])->id,
        ]);

        $printed = $this->get($prl)->assertOk()
            ->assertSee('<title>PARTS REPLACEMENT LIST</title>', false)
            ->assertSee('<strong>PARTS REPLACEMENT LIST</strong>', false)
            ->assertSee($replacement->part_number)->assertSee($extra->part_number)->assertDontSee($blank->part_number)
            ->assertDontSee('TEST-321')->assertDontSee('Save SB');
        $rows = collect($printed->viewData('ordersParts'))->keyBy('id');
        $this->assertEqualsCanonicalizing([$order->id, $extraOrder->id], $rows->keys()->all());
        $this->assertSame($order->codes->code, $rows[$order->id]->codes->code);
        $this->assertSame(2, (int) $rows[$order->id]->qty);
        $ndt = $this->get(route('tdrs.ndtStd', $wo->id))->assertOk();
        $ndtByPart = collect($ndt->viewData('ndt_components'))->keyBy('part_number');
        $this->assertSame(1, $ndtByPart[$kit->part_number]->qty);
        $this->assertSame(1, $ndtByPart[$blank->part_number]->qty);
        $page = $this->get(route('tdrs.show', $wo->id))->assertOk()->assertSee($prl)
            ->assertDontSee('PRL Review')->assertDontSee(route('tdrs.kitForm', $wo->id));
        $this->assertSame(3, $page->viewData('prlPartsCount'));
        $this->get(route('tdrs.kitForm', $wo->id))->assertRedirect($prl);
        $this->get(route('tdrs.prl-review', $wo))->assertRedirect($prl);
        $this->assertSame($bulletin->id, (int) $order->fresh()->manual_service_bulletin_id);
        $this->assertSame($bulletin->id, (int) $extraOrder->fresh()->manual_service_bulletin_id);
        $this->assertDatabaseHas('workorder_kit_prl_crossouts', [
            'workorder_id' => $wo->id, 'component_id' => $kit->id, 'form_type' => 'rpr',
        ]);
        $this->assertCount(2, app(WorkorderPartsList::class)->rows($wo));
        $this->assertDatabaseHas('tdrs', ['id' => $order->id, 'qty' => 2]);
    }

    public function test_overhaul_keeps_a_separate_kit_alongside_the_prl_and_std_sheets(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin)->withSession([
            'auth.version' => (int) $admin->auth_version, 'password_hash_web' => $admin->getAuthPassword(),
        ]);
        $overhaul = $this->createOverhaulInstruction();
        $overhaul->update(['use_std_processes' => true]);
        $wo = $this->createWorkorder(['user_id' => $admin->id, 'instruction_id' => $overhaul->id]);
        $manual = $wo->unit->manuals;
        $kitPart = $this->createComponent($manual, ['kit' => true, 'ipl_num' => '1-10', 'ndt_list' => true]);
        $ordered = $this->createComponent($manual, ['ipl_num' => '1-20']);
        $this->createOrder($wo, $ordered, $ordered, 1);
        $kitForm = route('tdrs.kitForm', $wo->id);
        $prl = route('tdrs.prlForm', $wo->id);

        $this->get(route('tdrs.show', $wo->id))->assertOk()->assertSee($kitForm)->assertSee($prl)
            ->assertSee('NDT STD')->assertDontSee('PRL Review');
        $this->get($kitForm)->assertOk()->assertSee($kitPart->part_number)->assertDontSee($ordered->part_number);
        $this->get($prl)->assertOk()->assertSee($ordered->part_number)->assertDontSee($kitPart->part_number);
        $this->get(route('tdrs.ndtStd', $wo->id))->assertOk()->assertDontSee($kitPart->part_number);
        $preview = $this->get(route('tdrs.ndtStd', ['workorder_id' => $wo->id, 'show_excluded' => 1]))->assertOk();
        $row = collect($preview->viewData('ndt_components'))->firstWhere('part_number', $kitPart->part_number);
        $this->assertSame('KIT', $row?->group_crossout_reason);
    }

    public function test_paint_keeps_repair_qty_and_uses_actual_received_part_for_paint_exception(): void
    {
        $wo = $this->openReviewWorkorder('Repair');
        $manual = $wo->unit->manuals;
        $process = $this->approvedProcess($wo, 'paint', 'Paint');
        $part = $this->createComponent($manual, [
            'ipl_num' => '1-20', 'units_assy' => 8, 'paint_list' => true, 'ndt_list' => true,
        ]);
        $replacement = $this->createComponent($manual, ['ipl_num' => '1-21', 'units_assy' => 8]);
        $this->createOrder($wo, $part, $replacement, 4);
        $missing = $this->createComponent($manual, ['ipl_num' => '1-25', 'units_assy' => 1, 'paint_list' => true]);
        Tdr::create([
            'workorder_id' => $wo->id, 'component_id' => $missing->id, 'qty' => 1,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Missing'])->id,
        ]);
        Tdr::create([
            'workorder_id' => $wo->id, 'component_id' => $part->id, 'qty' => 4,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Repair'])->id,
            'codes_id' => Code::firstOrCreate(['name' => 'Damaged'], ['code' => 'DMG'])->id,
        ]);
        $items = app(WorkorderStdProcessItemsService::class);
        $this->assertSame(4, collect($items->snapshotRowsForWorkorder($wo, 'paint'))->sole()['qty']);
        $this->assertEmpty($items->snapshotRowsForWorkorder($wo, 'ndt'));
        $row = app(WorkorderPartsList::class)->rows($wo)->sole();
        $receipt = route('workorders.part-receipt.update', $wo);
        $paint = route('workorders.part-receipt.paint', $wo);
        $this->postJson($receipt, ['row_key' => $row->id, 'field' => 'received_qty', 'value' => '4'])->assertOk();
        $data = ['row_key' => $row->id, 'component_id' => $replacement->id, 'process' => $process];
        $this->patchJson($paint, $data + ['qty' => 5])->assertUnprocessable();
        $this->patchJson($paint, $data + ['qty' => 1])->assertOk();
        $this->mock(QuantumKitIssues::class)->shouldReceive('forParts')->andReturn(['reserves' => []]);
        $partsView = $this->getJson(route('mains.parts', $wo))->assertOk()->json('html');
        $this->assertStringContainsString('main-needs-paint-form', $partsView);
        $this->assertStringContainsString('Needs Paint <span class="main-needs-paint-count">1</span>', $partsView);
        $rows = collect($items->snapshotRowsForWorkorder($wo, 'paint'))->keyBy('component_id');
        $this->assertSame(4, $rows[$part->id]['qty']);
        $this->assertSame(1, $rows[$replacement->id]['qty']);
        $printed = $this->get(route('tdrs.paintStd', $wo->id))->assertOk()->assertSee($replacement->part_number)
            ->assertDontSee('Add by IPL');
        $this->assertSame(5, $printed->viewData('paintSum')['total_qty']);
        $tdr = $this->get(route('tdrs.show', $wo->id))->assertOk()->assertSee(route('tdrs.prlForm', $wo->id))
            ->assertDontSee('PRL Review');
        $this->assertSame(5, $tdr->viewData('stdFormCounts')['paint']);
        $this->postJson($receipt, ['row_key' => $row->id, 'field' => 'received_qty', 'value' => '0'])->assertUnprocessable();
        $this->patchJson($paint, $data + ['qty' => 0])->assertOk();
        $this->assertSame(4, collect($items->snapshotRowsForWorkorder($wo, 'paint'))->sole()['qty']);
    }

    private function openReviewWorkorder(string $instruction): Workorder
    {
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin)->withSession([
            'auth.version' => (int) $admin->auth_version, 'password_hash_web' => $admin->getAuthPassword(),
        ]);

        return $this->createWorkorder([
            'user_id' => $admin->id, 'scope_type' => Unit::SCOPE_FULL_UNIT,
            'instruction_id' => $this->createInstruction(['name' => $instruction, 'use_std_processes' => true])->id,
        ]);
    }

    private function approvedProcess(Workorder $wo, string $std, string $identity): string
    {
        $processName = ProcessName::whereIdentityName($identity)->firstOrFail();
        $process = Process::create(['process_names_id' => $processName->id, 'process' => 'SPEC-STD-REVIEW']);
        ManualProcess::create(['manual_id' => $wo->unit->manual_id, 'processes_id' => $process->id]);

        return StdProcess::processPicklistValuesForManual((int) $wo->unit->manual_id, $std)[0];
    }

    private function createOrder(Workorder $wo, Component $part, Component $ordered, int $qty): Tdr
    {
        return Tdr::create([
            'workorder_id' => $wo->id, 'component_id' => $part->id, 'order_component_id' => $ordered->id, 'qty' => $qty,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Order New'])->id,
            'codes_id' => Code::firstOrCreate(['name' => 'Worn'], ['code' => 'WORN'])->id,
        ]);
    }
}
