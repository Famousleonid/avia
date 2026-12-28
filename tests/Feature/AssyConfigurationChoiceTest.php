<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\TdrPrintFormController;
use App\Models\Component;
use App\Models\ManualPartGroup;
use App\Models\Necessary;
use App\Models\Tdr;
use App\Models\Unit;
use App\Models\WorkorderAssyConfigurationChoice;
use App\Services\LogCardAssemblyIdentity;
use App\Services\ManualPartGroupCompositionResolver;
use App\Services\PartGroupCoverageResolver;
use App\Services\WorkorderPartScopeResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class AssyConfigurationChoiceTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_catalog_base_kit_applies_to_multiple_workorders_and_respects_work_scope(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $overhaul = $this->createOverhaulInstruction();
        $head = $this->part($manual->id, '3-810C', 'DRAG-STRUT');
        $parent = $this->assy($manual->id, $head);
        $base = $this->assy($manual->id, $this->part($manual->id, '5-1C', 'STRUT-BASE'));
        $sb = $this->assy($manual->id, $this->part($manual->id, '5-1D', 'STRUT-SB'));
        $washer = $this->createComponent($manual, ['ipl_num' => '5-50', 'part_number' => 'BASE-WASHER', 'kit' => true, 'units_assy' => 12]);
        $bolt = $this->createComponent($manual, ['ipl_num' => '5-70C', 'part_number' => 'SB-BOLT', 'kit' => true, 'units_assy' => 5]);
        $outside = $this->createComponent($manual, ['ipl_num' => '6-10', 'part_number' => 'OUTSIDE', 'kit' => true]);
        $base->coverages()->create(['component_id' => $washer->id, 'qty' => 2]);
        $sb->coverages()->create(['component_id' => $bolt->id, 'qty' => 3]);
        $baseEdge = $parent->coverages()->create(['covered_manual_part_group_option_id' => $base->id,
            'choice_slot' => 'figure_5', 'qty' => 2]);
        $sbEdge = $parent->coverages()->create(['covered_manual_part_group_option_id' => $sb->id,
            'choice_slot' => 'figure_5', 'qty' => 1]);

        $this->actingAs($admin)->withSession([
            'auth.version' => (int) $admin->auth_version,
            'password_hash_web' => $admin->getAuthPassword(),
        ]);
        $groupForm = ['type' => 'assy', 'name' => 'Drag Strut', 'applies_to' => ManualPartGroup::validScopes(),
            'component_ids' => [$head->id], 'default_component_id' => $head->id];
        $groupRoute = route('manuals.part-groups.update', [$manual, $parent->group]);
        $this->putJson($groupRoute, $groupForm + ['kit_default_coverage_ids' => [$baseEdge->id, $sbEdge->id]])->assertUnprocessable();
        $this->putJson($groupRoute, $groupForm + ['kit_default_coverage_ids' => [$baseEdge->id]])->assertOk();
        $this->assertTrue($baseEdge->fresh()->is_kit_default);

        $workorder = ['unit_id' => $unit->id, 'user_id' => $admin->id, 'instruction_id' => $overhaul->id];
        $assembly = ['scope_type' => Unit::SCOPE_PART_GROUP_OPTION, 'scope_part_group_option_id' => $parent->id];
        $first = $this->createWorkorder($workorder + $assembly);
        $second = $this->createWorkorder($workorder + $assembly);
        WorkorderAssyConfigurationChoice::create(['workorder_id' => $second->id, 'parent_option_id' => $parent->id,
            'choice_slot' => 'figure_5', 'selected_coverage_id' => $sbEdge->id]);
        $print = app(TdrPrintFormController::class);
        $kit = fn ($wo) => $print->kitRows($wo)->mapWithKeys(fn ($row) => [$row['component']['part_number'] => (int) $row['qty']])->all();
        $this->assertSame(['BASE-WASHER' => 4], $kit($first));
        $this->assertSame($kit($first), $kit($second));
        $this->assertArrayHasKey($bolt->id, app(WorkorderPartScopeResolver::class)->componentQuantities($second));
        $this->assertTrue($second->usesStdProcesses());
        $this->get(route('tdrs.show', $second->id))->assertOk()->assertViewHas('kitPrlCount', 1)
            ->assertSee(route('tdrs.ndtStd', $second->id));
        $this->get(route('tdrs.kitForm', $second->id))->assertOk()->assertSee('BASE-WASHER')->assertDontSee('SB-BOLT');
        Tdr::create(['workorder_id' => $second->id, 'component_id' => $bolt->id, 'order_component_id' => $bolt->id,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Order New'])->id, 'qty' => 3]);
        $this->get(route('tdrs.prlForm', $second->id))->assertOk()->assertSee('SB-BOLT')->assertDontSee('BASE-WASHER');

        $part = $this->createWorkorder($workorder + ['scope_type' => Unit::SCOPE_COMPONENT, 'scope_component_id' => $head->id]);
        $this->assertSame([], $kit($part));
        $kitGroup = ManualPartGroup::create(['manual_id' => $manual->id, 'type' => 'kit', 'behavior' => 'bundle',
            'name' => 'Work Scope KIT', 'code' => 'BASE-SCOPE-KIT']);
        $kitGroup->options()->create(['part_number' => $head->part_number, 'ipl_num' => $head->ipl_num,
            'option_kind' => 'kit', 'is_default' => true])->coverages()->create(['component_id' => $washer->id, 'qty' => 2]);
        $this->assertSame(['BASE-WASHER' => 2], $kit($part));
        $single = $this->createWorkorder($workorder + ['scope_type' => Unit::SCOPE_COMPONENT, 'scope_component_id' => $washer->id]);
        $this->assertSame(['BASE-WASHER' => 1], $kit($single));
        $crossout = route('tdrs.kit-crossouts.update', [$single, $washer]);
        $this->patchJson($crossout, ['crossed_out' => true])->assertOk()->assertJsonPath('crossed_out', true);
        $this->assertTrue($print->kitRows($single)->sole()['prl_crossed_out']);
        $this->patchJson($crossout, ['crossed_out' => false])->assertOk()->assertJsonPath('crossed_out', false);
        $this->assertFalse($print->kitRows($single)->sole()['prl_crossed_out']);
        $complete = $this->createWorkorder($workorder + ['scope_type' => Unit::SCOPE_FULL_UNIT]);
        $this->assertEquals(['BASE-WASHER' => 12, 'SB-BOLT' => 5, $outside->part_number => 1], $kit($complete));

        $repair = $this->createWorkorder(['instruction_id' => $this->createInstruction(['name' => 'Repair'])->id] + $workorder + $assembly);
        $this->assertSame([], $kit($repair));
        $this->get(route('tdrs.kitForm', $repair->id))->assertRedirect(route('tdrs.prlForm', $repair->id));
    }

    public function test_selected_upper_torque_link_is_included_once_and_not_separately_ordered(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $wo = $this->createWorkorder(['unit_id' => $unit->id, 'user_id' => $admin->id]);
        $head = $this->part($manual->id, '1-780', '190-70453-401');
        $parent = $this->assy($manual->id, $head);
        $children = [];
        foreach (['8-150' => '190-70468-401', '8-150A' => '190-70468-403', '8-150B' => '190-70468-405'] as $ipl => $pn) {
            $childHead = $this->part($manual->id, $ipl, $pn);
            $member = $this->part($manual->id, $ipl.'-MEMBER', 'MEMBER-'.$ipl);
            $child = $this->assy($manual->id, $childHead);
            $child->coverages()->create(['component_id' => $member->id, 'qty' => 2, 'applies_to' => ManualPartGroup::validScopes()]);
            $edge = $parent->coverages()->create([
                'covered_manual_part_group_option_id' => $child->id,
                'qty' => 1, 'choice_slot' => 'upper_torque_link',
                'applies_to' => ManualPartGroup::validScopes(),
            ]);
            $children[$ipl] = [$child, $member, $edge];
        }
        $wo->update(['scope_type' => Unit::SCOPE_PART_GROUP_OPTION, 'scope_part_group_option_id' => $parent->id]);
        Tdr::create([
            'workorder_id' => $wo->id, 'component_id' => $head->id, 'order_component_id' => $head->id,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Order New'])->id, 'qty' => 1,
        ]);

        $this->assertCount(3, app(\App\Services\WorkorderAssyConfiguration::class)->slots($wo)[0]['candidates']);

        $before = app(PartGroupCoverageResolver::class)->coverageForWorkorder($wo, 'prl');
        foreach ($children as [$child, $member]) {
            $this->assertArrayNotHasKey($member->id, $before);
        }

        $this->actingAs($admin)->withSession([
            'auth.version' => (int) $admin->auth_version,
            'password_hash_web' => $admin->getAuthPassword(),
        ])->patchJson(route('workorders.assy-configuration.update', $wo), [
            'parent_option_id' => $parent->id, 'choice_slot' => 'upper_torque_link',
            'selected_coverage_id' => $children['8-150B'][2]->id,
        ])->assertOk()->assertJsonPath('slots.0.selected_coverage_id', $children['8-150B'][2]->id);

        foreach (ManualPartGroup::validScopes() as $form) {
            $coverage = app(PartGroupCoverageResolver::class)->coverageForWorkorder($wo, $form);
            $this->assertSame(2, $coverage[$children['8-150B'][1]->id]['covered_qty']);
            $this->assertArrayHasKey($children['8-150B'][0]->component_id, $coverage);
            $this->assertSame(PHP_INT_MAX, $coverage[$children['8-150'][0]->component_id]['covered_qty']);
            $this->assertSame(PHP_INT_MAX, $coverage[$children['8-150A'][0]->component_id]['covered_qty']);
            $this->assertArrayNotHasKey($children['8-150'][1]->id, $coverage);
            $this->assertArrayNotHasKey($children['8-150A'][1]->id, $coverage);
        }
        $scope = app(WorkorderPartScopeResolver::class)->componentQuantities($wo);
        $this->assertSame(2, $scope[$children['8-150B'][1]->id]);
        $this->assertArrayNotHasKey($children['8-150A'][1]->id, $scope);

        $groups = ManualPartGroup::where('manual_id', $manual->id)->with('options.coverages')->get();
        $members = app(ManualPartGroupCompositionResolver::class)->componentIdsByGroup($groups, $wo);
        $this->assertContains($children['8-150B'][1]->id, $members[$parent->manual_part_group_id]->all());
        $this->assertNotContains($children['8-150A'][0]->component_id, $members[$parent->manual_part_group_id]->all());
        $this->assertNotContains($children['8-150A'][1]->id, $members[$parent->manual_part_group_id]->all());
        $allowed = app(LogCardAssemblyIdentity::class)->groupsForWorkorder($groups, $wo)->pluck('id');
        $this->assertContains($children['8-150B'][0]->manual_part_group_id, $allowed);
        $this->assertNotContains($children['8-150A'][0]->manual_part_group_id, $allowed);
        $this->assertSame(1, Tdr::where('workorder_id', $wo->id)->count());

        $this->patchJson(route('workorders.assy-configuration.update', $wo), [
            'parent_option_id' => $parent->id, 'choice_slot' => 'upper_torque_link',
            'selected_coverage_id' => $children['8-150A'][2]->id,
        ])->assertOk();
        $after = app(PartGroupCoverageResolver::class)->coverageForWorkorder($wo, 'prl');
        $this->assertSame(2, $after[$children['8-150A'][1]->id]['covered_qty']);
        $this->assertArrayNotHasKey($children['8-150B'][1]->id, $after);

        $this->putJson(route('manuals.part-groups.update', [$manual, $parent->manual_part_group_id]), [
            'name' => 'Root ASSY edited', 'type' => ManualPartGroup::TYPE_ASSY,
            'applies_to' => ManualPartGroup::validScopes(),
            'component_ids' => [$head->id], 'default_component_id' => $head->id,
            'member_qty' => [$head->id => 1], 'included_group_option_ids' => [],
        ])->assertOk();
        $this->assertSame(3, $parent->coverages()->where('choice_slot', 'upper_torque_link')->count());
        $this->assertCount(3, app(\App\Services\WorkorderAssyConfiguration::class)->slots($wo)[0]['candidates']);
        $other = $this->part($manual->id, '8-170', 'UNRELATED');
        $unrelated = $parent->coverages()->create(['component_id' => $other->id,
            'choice_slot' => 'different_slot', 'applies_to' => ManualPartGroup::validScopes()]);
        $this->patchJson(route('workorders.assy-configuration.update', $wo), [
            'parent_option_id' => $parent->id, 'choice_slot' => 'upper_torque_link',
            'selected_coverage_id' => $unrelated->id,
        ])->assertStatus(422);
        $this->assertSame($children['8-150A'][2]->id,
            app(\App\Services\WorkorderAssyConfiguration::class)->selectedCoverageIds($wo)[
                \App\Services\WorkorderAssyConfiguration::key($parent->id, 'upper_torque_link')
            ]);
        $wo->forceFill(['done_at' => now()])->save();
        $this->patchJson(route('workorders.assy-configuration.update', $wo), [
            'parent_option_id' => $parent->id, 'choice_slot' => 'upper_torque_link',
            'selected_coverage_id' => $children['8-150B'][2]->id,
        ])->assertStatus(422);
    }

    public function test_sb07_axle_choice_keeps_exact_pn_and_spacer_without_letter_sibling(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $wo = $this->createWorkorder(['unit_id' => $unit->id, 'user_id' => $admin->id]);
        $tube = $this->assy($manual->id, $this->part($manual->id, '9-390B', '190-70465-601'));
        $spacerOld = $this->part($manual->id, '9-140', '190-70491-001');
        $spacerNew = $this->part($manual->id, '9-140A', '190-70491-003');
        $axle303 = $this->part($manual->id, '9-542', '190-70460-303');
        $axle309 = $this->part($manual->id, '9-542A', '190-70460-309');
        $axle305 = $this->part($manual->id, '9-543', '190-70460-305');
        $tube->coverages()->create(['component_id' => $spacerNew->id, 'qty' => 1,
            'expand_ipl_family' => false, 'applies_to' => ManualPartGroup::validScopes()]);
        $first = $tube->coverages()->create(['component_id' => $axle303->id, 'qty' => 1,
            'choice_slot' => 'wheel_axle', 'expand_ipl_family' => false,
            'applies_to' => ManualPartGroup::validScopes()]);
        $second = $tube->coverages()->create(['component_id' => $axle305->id, 'qty' => 1,
            'choice_slot' => 'wheel_axle', 'expand_ipl_family' => false,
            'applies_to' => ManualPartGroup::validScopes()]);
        $wo->update(['scope_type' => Unit::SCOPE_PART_GROUP_OPTION, 'scope_part_group_option_id' => $tube->id]);
        Tdr::create(['workorder_id' => $wo->id, 'component_id' => $tube->component_id,
            'order_component_id' => $tube->component_id,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Order New'])->id, 'qty' => 1]);
        $this->actingAs($admin)->patchJson(route('workorders.assy-configuration.update', $wo), [
            'parent_option_id' => $tube->id, 'choice_slot' => 'wheel_axle',
            'selected_coverage_id' => $first->id,
        ])->assertOk();

        foreach (ManualPartGroup::validScopes() as $scope) {
            $coverage = app(PartGroupCoverageResolver::class)->coverageForWorkorder($wo, $scope);
            $this->assertSame(1, $coverage[$axle303->id]['covered_qty']);
            $this->assertSame(1, $coverage[$spacerNew->id]['covered_qty']);
            $this->assertArrayNotHasKey($axle305->id, $coverage);
            foreach ([$axle309, $spacerOld] as $excluded) {
                $this->assertSame(PHP_INT_MAX, $coverage[$excluded->id]['covered_qty']);
                $this->assertStringStartsWith('IPL alternative not selected;', $coverage[$excluded->id]['reason']);
            }
        }
        $this->patchJson(route('workorders.assy-configuration.update', $wo), [
            'parent_option_id' => $tube->id, 'choice_slot' => 'wheel_axle',
            'selected_coverage_id' => $second->id,
        ])->assertOk();
        $coverage = app(PartGroupCoverageResolver::class)->coverageForWorkorder($wo, 'prl');
        $this->assertArrayHasKey($axle305->id, $coverage);
        $this->assertArrayNotHasKey($axle303->id, $coverage);
    }

    public function test_form_specific_candidate_never_falls_back_to_a_different_assy_choice(): void
    {
        $manual = $this->createManual();
        $head = $this->part($manual->id, '1-780', 'ROOT-1');
        $parent = $this->assy($manual->id, $head);
        $prlPart = $this->part($manual->id, '8-150', 'PRL-PART');
        $ndtPart = $this->part($manual->id, '8-151', 'NDT-PART');
        $prl = $parent->coverages()->create(['component_id' => $prlPart->id, 'choice_slot' => 'optional_fit',
            'applies_to' => ['prl']]);
        $parent->coverages()->create(['component_id' => $ndtPart->id, 'choice_slot' => 'optional_fit',
            'applies_to' => ['ndt']]);
        $members = app(\App\Services\WorkorderAssyConfiguration::class);
        $selected = [$members::key($parent->id, 'optional_fit') => $prl->id];
        $parent->load('coverages');

        $this->assertContains($prl->id, $members->members($parent, $selected, 'prl')->pluck('id')->all());
        $this->assertSame([$head->id],
            $members->members($parent, $selected, 'ndt')->pluck('component_id')->all());
    }

    public function test_changing_parent_assy_clears_unreachable_nested_choice(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $wo = $this->createWorkorder(['unit_id' => $unit->id, 'user_id' => $admin->id]);
        $root = $this->assy($manual->id, $this->part($manual->id, '1-780', 'ROOT'));
        $old = $this->assy($manual->id, $this->part($manual->id, '9-390', 'TUBE-OLD'));
        $new = $this->assy($manual->id, $this->part($manual->id, '9-390B', 'TUBE-NEW'));
        $oldEdge = $root->coverages()->create(['covered_manual_part_group_option_id' => $old->id,
            'choice_slot' => 'sliding_tube', 'applies_to' => ManualPartGroup::validScopes()]);
        $newEdge = $root->coverages()->create(['covered_manual_part_group_option_id' => $new->id,
            'choice_slot' => 'sliding_tube', 'applies_to' => ManualPartGroup::validScopes()]);
        $axle1 = $new->coverages()->create(['component_id' => $this->part($manual->id, '9-542', 'AXLE-303')->id,
            'choice_slot' => 'wheel_axle', 'applies_to' => ManualPartGroup::validScopes()]);
        $new->coverages()->create(['component_id' => $this->part($manual->id, '9-543', 'AXLE-305')->id,
            'choice_slot' => 'wheel_axle', 'applies_to' => ManualPartGroup::validScopes()]);
        $wo->update(['scope_type' => Unit::SCOPE_PART_GROUP_OPTION, 'scope_part_group_option_id' => $root->id]);
        $this->actingAs($admin)->patchJson(route('workorders.assy-configuration.update', $wo), [
            'parent_option_id' => $root->id, 'choice_slot' => 'sliding_tube',
            'selected_coverage_id' => $newEdge->id,
        ])->assertOk();
        $this->patchJson(route('workorders.assy-configuration.update', $wo), [
            'parent_option_id' => $new->id, 'choice_slot' => 'wheel_axle',
            'selected_coverage_id' => $axle1->id,
        ])->assertOk();
        $this->patchJson(route('workorders.assy-configuration.update', $wo), [
            'parent_option_id' => $root->id, 'choice_slot' => 'sliding_tube',
            'selected_coverage_id' => $oldEdge->id,
        ])->assertOk();
        $this->assertDatabaseMissing('workorder_assy_configuration_choices', [
            'workorder_id' => $wo->id, 'parent_option_id' => $new->id, 'choice_slot' => 'wheel_axle',
        ]);
        $this->patchJson(route('workorders.assy-configuration.update', $wo), [
            'parent_option_id' => $root->id, 'choice_slot' => 'sliding_tube',
            'selected_coverage_id' => $newEdge->id,
        ])->assertOk();
        $slot = collect(app(\App\Services\WorkorderAssyConfiguration::class)->slots($wo))
            ->firstWhere('slot', 'wheel_axle');
        $this->assertSame(0, $slot['selected_coverage_id']);
    }

    public function test_spacers_depend_on_sibling_tube_and_are_not_in_a_separately_ordered_tube(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $wo = $this->createWorkorder(['unit_id' => $unit->id, 'user_id' => $admin->id]);
        $root = $this->assy($manual->id, $this->part($manual->id, '1-780', 'ROOT'));
        $old = $this->assy($manual->id, $this->part($manual->id, '9-390', 'TUBE-401'));
        $new = $this->assy($manual->id, $this->part($manual->id, '9-390B', 'TUBE-601'));
        $oldTube = $root->coverages()->create(['covered_manual_part_group_option_id' => $old->id,
            'choice_slot' => 'sliding_tube', 'applies_to' => ManualPartGroup::validScopes()]);
        $newTube = $root->coverages()->create(['covered_manual_part_group_option_id' => $new->id,
            'choice_slot' => 'sliding_tube', 'applies_to' => ManualPartGroup::validScopes()]);
        $oldPart = $this->part($manual->id, '9-140', 'SPACER-001');
        $newPart = $this->part($manual->id, '9-140A', 'SPACER-003');
        $oldSpacer = $root->coverages()->create(['component_id' => $oldPart->id, 'qty' => 2,
            'choice_slot' => 'wheel_axle_spacer', 'expand_ipl_family' => false,
            'requires_selected_option_ids' => [$old->id], 'applies_to' => ManualPartGroup::validScopes()]);
        $root->coverages()->create(['component_id' => $newPart->id, 'qty' => 2,
            'choice_slot' => 'wheel_axle_spacer', 'expand_ipl_family' => false,
            'requires_selected_option_ids' => [$old->id, $new->id], 'applies_to' => ManualPartGroup::validScopes()]);
        $wo->update(['scope_type' => Unit::SCOPE_PART_GROUP_OPTION, 'scope_part_group_option_id' => $root->id]);
        $order = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $root->component_id,
            'order_component_id' => $root->component_id, 'qty' => 1,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Order New'])->id]);
        $configuration = app(\App\Services\WorkorderAssyConfiguration::class);
        $this->assertSame(['sliding_tube'], array_column($configuration->slots($wo), 'slot'));
        $this->actingAs($admin)->patchJson(route('workorders.assy-configuration.update', $wo), [
            'parent_option_id' => $root->id, 'choice_slot' => 'sliding_tube', 'selected_coverage_id' => $oldTube->id,
        ])->assertOk();
        $this->patchJson(route('workorders.assy-configuration.update', $wo), [
            'parent_option_id' => $root->id, 'choice_slot' => 'wheel_axle_spacer', 'selected_coverage_id' => $oldSpacer->id,
        ])->assertOk();
        $this->assertSame(2, app(PartGroupCoverageResolver::class)->coverageForWorkorder($wo, 'prl')[$oldPart->id]['covered_qty']);
        $this->patchJson(route('workorders.assy-configuration.update', $wo), [
            'parent_option_id' => $root->id, 'choice_slot' => 'sliding_tube', 'selected_coverage_id' => $newTube->id,
        ])->assertOk();
        $this->assertDatabaseMissing('workorder_assy_configuration_choices', [
            'workorder_id' => $wo->id, 'choice_slot' => 'wheel_axle_spacer',
        ]);
        foreach (ManualPartGroup::validScopes() as $scope) {
            $coverage = app(PartGroupCoverageResolver::class)->coverageForWorkorder($wo, $scope);
            $this->assertSame(2, $coverage[$newPart->id]['covered_qty']);
            $this->assertSame(PHP_INT_MAX, $coverage[$oldPart->id]['covered_qty']);
            $this->assertStringStartsWith('IPL alternative not selected;', $coverage[$oldPart->id]['reason']);
        }
        $this->assertSame(2, app(WorkorderPartScopeResolver::class)->componentQuantities($wo)[$newPart->id]);
        $groups = ManualPartGroup::where('manual_id', $manual->id)->with('options.coverages')->get();
        $members = app(ManualPartGroupCompositionResolver::class)->componentIdsByGroup($groups, $wo);
        $this->assertContains($newPart->id, $members[$root->manual_part_group_id]->all());
        $this->assertNotContains($oldPart->id, $members[$root->manual_part_group_id]->all());
        $this->assertNotContains($newPart->id, $members[$new->manual_part_group_id]->all());
        $order->update(['component_id' => $new->component_id, 'order_component_id' => $new->component_id]);
        $wo->update(['scope_part_group_option_id' => $new->id]);
        $coverage = app(PartGroupCoverageResolver::class)->coverageForWorkorder($wo, 'prl');
        $this->assertArrayNotHasKey($newPart->id, $coverage);
        $this->assertArrayNotHasKey($oldPart->id, $coverage);
    }

    public function test_ordered_cam_assy_includes_its_seals_with_the_existing_alternative_group(): void
    {
        $manual = $this->createManual();
        $admin = $this->createUserWithRole('Admin');
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $wo = $this->createWorkorder(['unit_id' => $unit->id, 'user_id' => $admin->id]);
        $alternative = ManualPartGroup::create(['manual_id' => $manual->id, 'code' => uniqid('CAM-ALT-'),
            'name' => 'Existing Cam alternatives', 'type' => 'alternative_pn', 'behavior' => 'choose_one',
            'applies_to' => ManualPartGroup::validScopes()]);
        $map = ['9-280' => ['9-340' => 2, '9-350' => 2],
            '9-280A' => ['9-340' => 2, '9-350' => 2, '9-355' => 1],
            '9-280B' => ['9-340' => 2, '9-350' => 2],
            '9-281' => ['9-341' => 2, '9-350' => 2, '9-355' => 1],
            '9-282' => ['9-342' => 2, '9-351' => 2, '9-356' => 1],
            '9-283' => ['9-343' => 2, '9-351' => 2, '9-356' => 1]];
        $seals = []; $cams = [];
        foreach ($map as $ipl => $members) {
            $head = $this->part($manual->id, $ipl, 'CAM-'.$ipl);
            $cams[$ipl] = $this->assy($manual->id, $head);
            $alternative->options()->create(['component_id' => $head->id, 'part_number' => $head->part_number,
                'ipl_num' => $ipl, 'option_kind' => 'alternate']);
            foreach ($members as $memberIpl => $qty) {
                $seals[$memberIpl] ??= $this->part($manual->id, $memberIpl, 'SEAL-'.$memberIpl);
                $cams[$ipl]->coverages()->create(['component_id' => $seals[$memberIpl]->id, 'qty' => $qty,
                    'expand_ipl_family' => false, 'applies_to' => ManualPartGroup::validScopes()]);
            }
        }
        $order = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $cams['9-280']->component_id,
            'order_component_id' => $cams['9-280']->component_id, 'qty' => 1,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Order New'])->id]);
        foreach ($cams as $ipl => $cam) {
            $order->update(['component_id' => $cam->component_id, 'order_component_id' => $cam->component_id]);
            foreach (ManualPartGroup::validScopes() as $scope) {
                $coverage = app(PartGroupCoverageResolver::class)->coverageForWorkorder($wo, $scope);
                foreach ($seals as $sealIpl => $seal) {
                    if (isset($map[$ipl][$sealIpl])) {
                        $this->assertSame($map[$ipl][$sealIpl], $coverage[$seal->id]['covered_qty']);
                    } else {
                        $this->assertArrayNotHasKey($seal->id, $coverage);
                    }
                }
            }
        }
        $this->assertSame(6, $alternative->options()->count());
        $this->assertSame('alternative_pn', $alternative->fresh()->type);
    }

    private function part(int $manualId, string $ipl, string $pn): Component
    {
        return Component::create(['manual_id' => $manualId, 'ipl_num' => $ipl,
            'part_number' => $pn, 'name' => $pn, 'units_assy' => 1]);
    }

    private function assy(int $manualId, Component $head): \App\Models\ManualPartGroupOption
    {
        $group = ManualPartGroup::create(['manual_id' => $manualId, 'code' => uniqid('ASSY-CFG-'),
            'name' => $head->part_number, 'type' => 'assy', 'behavior' => 'bundle',
            'applies_to' => ManualPartGroup::validScopes()]);
        $option = $group->options()->create(['component_id' => $head->id,
            'part_number' => $head->part_number, 'ipl_num' => $head->ipl_num,
            'option_kind' => 'assy', 'is_default' => true]);
        $option->coverages()->create(['component_id' => $head->id, 'qty' => 1,
            'applies_to' => ManualPartGroup::validScopes()]);

        return $option;
    }
}
