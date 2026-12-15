<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\Code;
use App\Models\Necessary;
use App\Models\ProcessName;
use App\Models\ProjectSetting;
use App\Models\StdProcess;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\WorkorderStdProcessItem;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class TdrStdFormsFromComponentFlagsTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_ordered_assy_members_are_shown_crossed_out_with_assy_number(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'user_id' => $admin->id, 'scope_type' => 'full_unit',
        ]);
        $manual = $wo->unit->manuals;
        $head = $this->createComponent($manual, ['ipl_num' => '1-10', 'part_number' => '170-70300-405']);
        $part = $this->createComponent($manual, ['ipl_num' => '1-65', 'part_number' => '170-70304-001', 'units_assy' => 4, 'ndt_list' => true]);
        $group = \App\Models\ManualPartGroup::create(['manual_id' => $manual->id, 'code' => 'ASSY-'.uniqid(),
            'name' => 'ASSY', 'type' => 'assy', 'behavior' => 'bundle', 'applies_to' => ['ndt']]);
        $option = $group->options()->create(['component_id' => $head->id, 'part_number' => $head->part_number, 'option_kind' => 'assy', 'is_default' => true]);
        $option->coverages()->create(['component_id' => $part->id, 'qty' => 2, 'applies_to' => ['ndt']]);
        Tdr::create(['workorder_id' => $wo->id, 'component_id' => $head->id, 'order_component_id' => $head->id, 'qty' => 2,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Order New'])->id]);
        $this->actingAs($admin);
        $this->get(route('tdrs.ndtStd', $wo->id))->assertOk()->assertDontSee('170-70304-001');
        $shown = $this->get(route('tdrs.ndtStd', ['workorder_id' => $wo->id, 'show_excluded' => 1]))->assertOk();
        $row = collect($shown->viewData('ndt_components'))->where('part_number', '170-70304-001')->sole();
        $this->assertTrue((bool) $row->group_crossed_out);
        $this->assertSame('ASSY 170-70300-405', $row->group_crossout_reason);
        $this->assertSame(0, $row->qty);
        $this->assertSame(4, $row->display_qty);
    }

    public function test_ndt_cad_and_paint_exclude_active_mandatory_kit_parts_without_a_tdr(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin);
        $wo = $this->createWorkorder(['user_id' => $admin->id,
            'instruction_id' => $this->createOverhaulInstruction()->id,
            'scope_type' => \App\Models\Unit::SCOPE_FULL_UNIT]);
        $parts = [];
        foreach (['KIT' => ['kit' => true, 'units_assy' => 2], 'KEEP' => [],
            'EXTRA' => ['kit_e' => true], 'CANCELLED' => ['kit' => true],
            'DEFECT' => ['kit' => true]] as $name => $attributes) {
            $parts[$name] = Component::create(array_merge(['manual_id' => $wo->unit->manual_id,
                'ipl_num' => '1-'.(10 + count($parts) * 10), 'part_number' => 'MANDATORY-'.$name,
                'name' => $name.' part', 'units_assy' => 1, 'ndt_list' => true, 'cad_list' => true,
                'stress_relief_list' => true, 'paint_list' => true], $attributes));
        }
        \App\Models\WorkorderKitPrlCrossout::create(['workorder_id' => $wo->id,
            'component_id' => $parts['CANCELLED']->id, 'created_by_user_id' => $admin->id]);
        Tdr::create(['workorder_id' => $wo->id, 'component_id' => $parts['DEFECT']->id, 'qty' => 1,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Order New'])->id,
            'codes_id' => Code::firstOrCreate(['name' => 'Corroded'])->id]);
        $service = app(\App\Services\WorkorderStdProcessItemsService::class);
        $service->rebuild($wo);
        foreach (['ndt', 'cad', 'paint'] as $std) {
            $rows = collect($service->snapshotRowsForWorkorder($wo, $std))->keyBy('component_id');
            $this->assertEqualsCanonicalizing([$parts['KEEP']->id, $parts['EXTRA']->id, $parts['CANCELLED']->id], $rows->keys()->all());
            $beforePreview = WorkorderStdProcessItem::where('workorder_id', $wo->id)->get()->toArray();
            $preview = collect($service->snapshotRowsForWorkorder($wo, $std, true))->keyBy('component_id');
            foreach (['KIT', 'DEFECT'] as $name) {
                $this->assertTrue($preview[$parts[$name]->id]['group_crossed_out']);
                $this->assertSame('KIT', $preview[$parts[$name]->id]['group_crossout_reason']);
                $this->assertSame(0, $preview[$parts[$name]->id]['qty']);
            }
            $this->assertSame(2, $preview[$parts['KIT']->id]['group_required_qty']);
            $this->assertSame($beforePreview, WorkorderStdProcessItem::where('workorder_id', $wo->id)->get()->toArray());
            $response = $this->get(route('tdrs.'.$std.'Std', ['workorder_id' => $wo->id, 'show_excluded' => 1]))->assertOk();
            $printed = collect($response->viewData($std.'_components'))->firstWhere('part_number', 'MANDATORY-KIT');
            $this->assertTrue($printed->group_crossed_out);
            $this->assertSame('KIT', $printed->group_crossout_reason);
            $this->assertSame(2, $printed->display_qty);
            $response->assertSee('<span class="std-group-crossout-reason">KIT</span>', false);
            $this->get(route('tdrs.'.$std.'Std', $wo->id))->assertOk()->assertDontSee('MANDATORY-KIT');
        }
        foreach (['stress'] as $std) {
            $rows = collect($service->snapshotRowsForWorkorder($wo, $std))->keyBy('component_id');
            $this->assertSame(2, $rows[$parts['KIT']->id]['qty']);
        }
        // A KIT change must take effect on an existing snapshot without editing TDR or Parts.
        $parts['KIT']->update(['kit' => false]);
        foreach (['ndt', 'cad', 'paint'] as $std) {
            $this->assertSame(2, collect($service->snapshotRowsForWorkorder($wo, $std))
                ->firstWhere('component_id', $parts['KIT']->id)['qty']);
        }
        $this->assertSame(1, Tdr::where('workorder_id', $wo->id)->count());
    }

    public function test_mandatory_kit_exclusion_does_not_apply_to_repair_or_detached_parts(): void
    {
        $wo = $this->createWorkorder(['instruction_id' => $this->createInstruction(['name' => 'Repair'])->id,
            'scope_type' => \App\Models\Unit::SCOPE_FULL_UNIT]);
        $part = Component::create(['manual_id' => $wo->unit->manual_id, 'ipl_num' => '1-10',
            'part_number' => 'DETACHED-KIT', 'name' => 'Detached part', 'units_assy' => 2,
            'kit' => true, 'ndt_list' => true, 'cad_list' => true, 'paint_list' => true]);
        $service = app(\App\Services\WorkorderStdProcessItemsService::class);
        foreach ([false, true] as $detached) {
            if ($detached) {
                $wo->update(['instruction_id' => $this->createOverhaulInstruction()->id,
                    'scope_type' => \App\Models\Unit::SCOPE_COMPONENT, 'scope_component_id' => $part->id]);
                $wo->unsetRelation('instruction');
            }
            $service->rebuild($wo);
            foreach (['ndt', 'cad', 'paint'] as $std) {
                $rows = $service->snapshotRowsForWorkorder($wo, $std, true);
                $this->assertCount(1, $rows);
                $this->assertSame($detached ? 1 : 2, $rows[0]['qty']);
                $this->assertEmpty($rows[0]['group_crossed_out'] ?? false);
            }
        }
    }

    public function test_paint_keeps_partial_quantity_without_double_subtracting_kit_and_tdr(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin);
        $wo = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'user_id' => $admin->id,
        ]);
        $part = Component::create(['manual_id' => $wo->unit->manual_id, 'ipl_num' => '1-10',
            'part_number' => 'PARTIAL-PAINT', 'name' => 'Partial paint part', 'units_assy' => 3,
            'paint_list' => true]);
        Tdr::create(['workorder_id' => $wo->id, 'component_id' => $part->id, 'qty' => 1,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Order New'])->id]);
        // Supply and the TDR describe the same one replacement out of three.
        $this->mock(\App\Services\WorkorderPartsList::class, function ($mock) use ($part) {
            $mock->shouldReceive('kitReplacementQuantities')->andReturn([$part->id => 1]);
        });
        foreach ([false, true] as $preview) {
            $response = $this->get(route('tdrs.paintStd', ['workorder_id' => $wo->id,
                'show_excluded' => $preview ? 1 : 0]))->assertOk();
            $rows = $response->viewData('paint_components');
            $this->assertCount(1, $rows);
            $this->assertSame(2, $rows[0]->qty);
            $this->assertFalse($rows[0]->group_crossed_out);
            $this->assertSame(2, $response->viewData('paintSum')['total_qty']);
        }
    }

    public function test_excluded_rows_show_their_own_defect_without_merging_different_reasons(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin);
        $wo = $this->createWorkorder(['user_id' => $admin->id,
            'instruction_id' => $this->createOverhaulInstruction()->id,
            'scope_type' => \App\Models\Unit::SCOPE_FULL_UNIT]);
        $parts = [];
        foreach ([['1-85', 'Corroded', 1, 'Order New'], ['1-85A', 'Worn', 1, 'Repair'],
            ['2-10', 'Missing', 1, 'Order New'], ['3-10', 'Worn', 2, 'Repair'],
            ['4-10', null, 1, 'Order New'], ['5-10', null, 1, 'Missing']] as [$ipl, $defect, $qty, $action]) {
            $part = Component::create(['manual_id' => $wo->unit->manual_id, 'ipl_num' => $ipl,
                'part_number' => 'DEFECT-'.$ipl, 'name' => 'Rod '.$ipl, 'units_assy' => $qty,
                'cad_list' => true, 'ndt_list' => true, 'stress_relief_list' => true, 'paint_list' => true]);
            $parts[$ipl] = $part;
            Tdr::create(['workorder_id' => $wo->id, 'component_id' => $part->id, 'qty' => 1,
                'necessaries_id' => Necessary::firstOrCreate(['name' => $action])->id,
                'codes_id' => $defect ? Code::firstOrCreate(['name' => $defect])->id : null]);
        }
        $alternate = Component::create(['manual_id' => $wo->unit->manual_id, 'ipl_num' => '1-90',
            'part_number' => 'DEFECT-ALTERNATE', 'name' => 'Alternate rod', 'units_assy' => 1,
            'cad_list' => true, 'ndt_list' => true, 'stress_relief_list' => true, 'paint_list' => true]);
        $group = \App\Models\ManualPartGroup::create(['manual_id' => $wo->unit->manual_id,
            'code' => 'DEFECT-ALTERNATES', 'name' => 'Alternate rods', 'type' => 'alternative_pn',
            'behavior' => 'choose_one', 'applies_to' => ['ndt', 'cad', 'stress', 'paint']]);
        foreach ([$parts['1-85'], $alternate] as $part) {
            $group->options()->create(['component_id' => $part->id, 'part_number' => $part->part_number,
                'ipl_num' => $part->ipl_num, 'option_kind' => 'alternate']);
        }
        $service = app(\App\Services\WorkorderStdProcessItemsService::class);
        $service->rebuild($wo);
        $stored = WorkorderStdProcessItem::where('workorder_id', $wo->id)->get()->toArray();
        foreach (['ndt', 'cad', 'stress', 'paint'] as $std) {
            $beforePreview = WorkorderStdProcessItem::where('workorder_id', $wo->id)->get()->toArray();
            $rows = collect($service->snapshotRowsForWorkorder($wo, $std, true))->keyBy('component_id');
            $this->assertSame($beforePreview, WorkorderStdProcessItem::where('workorder_id', $wo->id)->get()->toArray());
            foreach (['1-85' => 'Corroded', '1-85A' => 'Worn', '2-10' => 'Missing', '4-10' => 'Excluded', '5-10' => 'Missing'] as $ipl => $reason) {
                $this->assertSame($reason, $rows[$parts[$ipl]->id]['group_crossout_reason']);
                $this->assertTrue($rows[$parts[$ipl]->id]['group_crossed_out']);
            }
            $this->assertSame('Corroded', $rows[$alternate->id]['group_crossout_reason']);
            $this->assertSame(1, $rows[$parts['3-10']->id]['qty']);
            $this->assertEmpty($rows[$parts['3-10']->id]['group_crossout_reason'] ?? null);
            if (in_array($std, ['ndt', 'cad', 'paint'], true)) {
                $response = $this->get(route('tdrs.'.$std.'Std', ['workorder_id' => $wo->id, 'show_excluded' => 1]))->assertOk();
                $components = collect($response->viewData($std.'_components'));
                $this->assertSame('Corroded', $components->first(fn ($c) => str_contains($c->part_number, 'DEFECT-1-85') && !str_contains($c->part_number, 'DEFECT-1-85A'))->group_crossout_reason);
                $this->assertSame('Worn', $components->first(fn ($c) => str_contains($c->part_number, 'DEFECT-1-85A'))->group_crossout_reason);
                $response->assertDontSee('TDR: Repair / Missing / Order New')->assertSee('Corroded')->assertSee('Worn')->assertSee('Missing');
            }
        }
        // Form controllers rebuild snapshots as before; compare their business values.
        $values = fn ($rows) => collect($rows)->sortBy(fn ($row) => $row['std_type'].'|'.$row['component_id'])
            ->map(fn ($row) => \Illuminate\Support\Arr::except($row, ['id', 'created_at', 'updated_at']))->values()->all();
        $this->assertSame($values($stored), $values(WorkorderStdProcessItem::where('workorder_id', $wo->id)->get()->toArray()));
    }

    public static function exclusionAlternativeScopes(): array
    {
        $scopes = [
            'NDT' => ['ndt', 'ndt_list'],
            'CAD' => ['cad', 'cad_list'],
            'Stress' => ['stress', 'stress_relief_list'],
            'Paint' => ['paint', 'paint_list'],
        ];
        $cases = [];
        foreach ($scopes as $scope => [$std, $flag]) {
            foreach ([['Repair', null], ['Missing', null], [null, 'Missing'], ['Order New', null], ['Order New', 'Missing']] as [$necessary, $code]) {
                $cases[$scope.' '.$necessary.' '.$code] = [$std, $flag, $necessary, $code];
            }
        }
        return $cases;
    }

    /** @dataProvider exclusionAlternativeScopes */
    public function test_std_exclusion_consumes_all_explicit_alternatives_and_restores_them(string $std, string $flag, ?string $necessary, ?string $code): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin);
        $wo = $this->createWorkorder(['user_id' => $admin->id,
            'instruction_id' => $this->createOverhaulInstruction()->id,
            'scope_type' => \App\Models\Unit::SCOPE_FULL_UNIT]);
        $parts = collect();
        foreach (['9-540', '9-540A', '9-541', '9-541A', '9-542', '9-542A', '9-543', '9-543A', '10-999'] as $ipl) {
            $parts->push(Component::create(['manual_id' => $wo->unit->manual_id,
                'ipl_num' => $ipl, 'part_number' => 'AXLE-'.$ipl, 'name' => 'AXLE WHEEL',
                'units_assy' => 2, $flag => true]));
        }
        $group = \App\Models\ManualPartGroup::create(['manual_id' => $wo->unit->manual_id,
            'code' => 'AXLE-REPAIR-TEST', 'name' => 'Axle alternatives', 'type' => 'alternative_pn',
            'behavior' => 'choose_one', 'applies_to' => [$std]]);
        foreach ($parts->take(8) as $part) {
            $group->options()->create(['component_id' => $part->id, 'part_number' => $part->part_number,
                'ipl_num' => $part->ipl_num, 'option_kind' => 'alternate']);
        }
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $parts[3]->id,
            'qty' => 1, 'necessaries_id' => $necessary ? Necessary::firstOrCreate(['name' => $necessary])->id : null,
            'codes_id' => $code ? Code::firstOrCreate(['name' => $code])->id : null]);
        $service = app(\App\Services\WorkorderStdProcessItemsService::class);
        $service->rebuild($wo);
        foreach ($parts->take(8) as $part) {
            $this->assertDatabaseHas('workorder_std_process_items', ['workorder_id' => $wo->id,
                'component_id' => $part->id, 'std_type' => $std, 'remaining_qty' => 1, 'excluded_qty' => 1]);
        }
        if ($necessary === 'Repair') {
            // Separate alternatives consume the shared quantity, even with different exclusion reasons.
            $missing = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $parts[6]->id,
                'qty' => 1, 'codes_id' => Code::firstOrCreate(['name' => 'Missing'])->id,
                'necessaries_id' => Necessary::firstOrCreate(['name' => 'Order New'])->id]);
            $service->rebuild($wo);
            $this->assertSame([$parts->last()->id], WorkorderStdProcessItem::where('workorder_id', $wo->id)
                ->where('std_type', $std)->pluck('component_id')->all());
            $missing->delete();
            $service->rebuild($wo);
            $this->assertSame(8, WorkorderStdProcessItem::where('workorder_id', $wo->id)
                ->where('std_type', $std)->where('remaining_qty', 1)->count());
        }
        $tdr->update(['qty' => 2]);
        $service->rebuild($wo);
        $this->assertSame([$parts->last()->id], WorkorderStdProcessItem::where('workorder_id', $wo->id)
            ->where('std_type', $std)->pluck('component_id')->all());
        $preview = collect($service->rebuild($wo, true))->where('std_type', $std);
        $this->assertCount(8, $preview->where('remaining_qty', 0));
        $this->assertSame(2, (int) $preview->firstWhere('component_id', $parts->last()->id)['remaining_qty']);
        $normal = $this->get(route('tdrs.'.$std.'Std', $wo->id))->assertOk();
        $normal->assertDontSee('AXLE-9-540')->assertSee('AXLE-10-999');
        if (in_array($std, ['ndt', 'cad', 'paint'], true)) {
            $this->get(route('tdrs.'.$std.'Std', ['workorder_id' => $wo->id, 'show_excluded' => 1]))
                ->assertOk()->assertSee('AXLE-9-540')->assertSee('AXLE-9-543A');
        }

        // A scope-disabled or deleted group must not spread exclusions across different IPLs.
        $group->update(['applies_to' => ['prl']]);
        $service->rebuild($wo);
        $this->assertDatabaseHas('workorder_std_process_items', ['workorder_id' => $wo->id,
            'component_id' => $parts[0]->id, 'std_type' => $std, 'remaining_qty' => 2]);
        $group->update(['applies_to' => [$std]]);
        $group->delete();
        $service->rebuild($wo);
        $this->assertDatabaseHas('workorder_std_process_items', ['workorder_id' => $wo->id,
            'component_id' => $parts[0]->id, 'std_type' => $std, 'remaining_qty' => 2]);
        $group->restore();
        $tdr->delete();
        $service->rebuild($wo);
        $this->assertSame(9, WorkorderStdProcessItem::where('workorder_id', $wo->id)
            ->where('std_type', $std)->where('remaining_qty', 2)->count());
    }

    public function test_repair_sleeve_tdr_does_not_consume_parent_part_quantity(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin);
        foreach (['1012-30RS', '1012-30 RS', '1012-30rs'] as $sleeveIpl) {
            $wo = $this->createWorkorder(['user_id' => $admin->id,
                'instruction_id' => $this->createOverhaulInstruction()->id,
                'scope_type' => \App\Models\Unit::SCOPE_FULL_UNIT]);
            $part = Component::create(['manual_id' => $wo->unit->manual_id,
                'ipl_num' => '1012-30', 'part_number' => '2309-3025-001',
                'name' => 'AXLE', 'units_assy' => 2, 'ndt_list' => true, 'cad_list' => true]);
            $sleeve = Component::create(['manual_id' => $part->manual_id,
                'ipl_num' => $sleeveIpl, 'part_number' => '2309-3025-001 Sleeve',
                'name' => 'SLEEVE (EC)', 'units_assy' => 1]);
            foreach (['ndt', 'cad'] as $std) {
                StdProcess::updateOrCreate(['manual_id' => $part->manual_id,
                    'component_id' => $part->id, 'std' => $std], ['process' => '1', 'qty' => 2]);
            }
            foreach ([[$part, 'Repair'], [$sleeve, 'Order New'], [$sleeve, 'Repair']] as [$component, $necessary]) {
                Tdr::create(['workorder_id' => $wo->id, 'component_id' => $component->id,
                    'qty' => 1, 'necessaries_id' => Necessary::firstOrCreate(['name' => $necessary])->id]);
            }
            // Selecting a sleeve must not reject the parent as an unselected alternative either.
            \App\Models\LogCard::create(['workorder_id' => $wo->id, 'component_data' => json_encode([
                ['component_id' => $sleeve->id, 'included' => '1'],
            ])]);
            foreach (['ndt', 'cad'] as $std) {
                foreach ([0, 1] as $showExcluded) {
                    $response = $this->get(route('tdrs.'.$std.'Std', [
                        'workorder_id' => $wo->id, 'show_excluded' => $showExcluded,
                    ]))->assertOk();
                    $row = collect($response->viewData($std.'_components'))->sole();
                    $this->assertSame('2309-3025-001', $row->part_number);
                    $this->assertSame(1, $row->qty);
                    $this->assertFalse((bool) ($row->group_crossed_out ?? false));
                }
                $this->assertDatabaseHas('workorder_std_process_items', [
                    'workorder_id' => $wo->id, 'component_id' => $part->id, 'std_type' => $std,
                    'base_qty' => 2, 'excluded_qty' => 1, 'remaining_qty' => 1,
                ]);
            }
            $this->assertSame('1012-30RS', \App\Services\PartVariantGrouping::iplFamily($sleeveIpl));
        }
        $this->assertSame('1012-30', \App\Services\PartVariantGrouping::iplFamily('1012-30A'));
    }

    public function test_ndt_toggle_shows_opposite_side_without_adding_it_to_totals(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin);
        foreach (['L' => 'R', 'R' => 'L'] as $unitSide => $opposite) {
            $manual = $this->createManual();
            $wo = $this->createWorkorder(['unit_id' => $this->createUnit(['manual_id' => $manual->id, 'eff_code' => $unitSide])->id,
                'user_id' => $admin->id, 'scope_type' => \App\Models\Unit::SCOPE_FULL_UNIT,
                'instruction_id' => $this->createOverhaulInstruction()->id]);
            foreach (['L' => '1-10', 'R' => '1-20', 'OTHER' => '1-30', '' => '1-20B'] as $side => $ipl) {
                $part = Component::create(['manual_id' => $manual->id, 'ipl_num' => $ipl,
                    'part_number' => 'SIDE-'.$side, 'name' => 'Side part', 'units_assy' => 2,
                    'eff_code' => $side, 'ndt_list' => true]);
                StdProcess::updateOrCreate(['manual_id' => $manual->id, 'component_id' => $part->id,
                    'std' => 'ndt'], ['process' => '1', 'qty' => 2, 'eff_code' => $side]);
            }
            $normal = $this->get(route('tdrs.ndtStd', $wo->id))->assertOk();
            $normal->assertSee('SIDE-'.$unitSide)->assertDontSee('SIDE-'.$opposite);
            $shown = $this->get(route('tdrs.ndtStd', ['workorder_id' => $wo->id, 'show_excluded' => 1]))->assertOk();
            $shown->assertSee('SIDE-'.$opposite)->assertDontSee('SIDE-OTHER');
            $crossed = collect($shown->viewData('ndt_components'))->where('group_crossed_out', true)->sole();
            $this->assertSame($opposite.'H part excluded: '.$unitSide.'H unit', $crossed->group_crossout_reason);
            $this->assertSame(0, $crossed->qty);
            $this->assertSame(2, $crossed->display_qty);
            $this->assertSame($normal->viewData('ndtSums'), $shown->viewData('ndtSums'));
            $this->assertDatabaseMissing('workorder_std_process_items', ['workorder_id' => $wo->id,
                'part_number' => 'SIDE-'.$opposite, 'std_type' => 'ndt']);
        }
    }

    public function test_ndt_toggle_includes_only_tdr_exclusions_and_keeps_alternatives_hidden(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['user_id' => $admin->id,
            'instruction_id' => $this->createOverhaulInstruction()->id,
            'scope_type' => \App\Models\Unit::SCOPE_FULL_UNIT]);
        $parts = [];
        foreach (['1-10', '1-20', '1-30', '1-30A', '1-40'] as $ipl) {
            $part = Component::create(['manual_id' => $wo->unit->manual_id, 'ipl_num' => $ipl,
                'part_number' => 'TOGGLE-'.$ipl, 'name' => 'Toggle part', 'units_assy' => 1, 'ndt_list' => true]);
            StdProcess::updateOrCreate(['manual_id' => $part->manual_id, 'component_id' => $part->id,
                'std' => 'ndt'], ['process' => '1', 'qty' => 1]);
            $parts[] = $part;
        }
        Tdr::create(['workorder_id' => $wo->id, 'component_id' => $parts[1]->id, 'qty' => 1,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Order New'])->id]);
        Tdr::create(['workorder_id' => $wo->id, 'component_id' => $parts[4]->id, 'qty' => 1,
            'codes_id' => Code::firstOrCreate(['name' => 'Missing'])->id]);
        \App\Models\LogCard::create(['workorder_id' => $wo->id, 'component_data' => json_encode([
            ['component_id' => $parts[3]->id, 'included' => '1', 'ipl_group' => '1-30'],
        ])]);
        $this->actingAs($admin);
        $normal = $this->get(route('tdrs.ndtStd', $wo->id))->assertOk();
        $normal->assertSee('Show crossed-out rows')->assertDontSee('TOGGLE-1-20');
        $shown = $this->get(route('tdrs.ndtStd', ['workorder_id' => $wo->id, 'show_excluded' => 1, 'ndt_table_rows' => 2]))->assertOk();
        $shown->assertSee('Hide crossed-out rows')->assertSee('TOGGLE-1-20');
        $shown->assertSee('TOGGLE-1-40')->assertSee('TOGGLE-1-30A')->assertDontSee('IPL alternative not selected');
        $this->assertNotContains('TOGGLE-1-30', collect($shown->viewData('ndt_components'))->pluck('part_number')->all());
        $crossed = collect($shown->viewData('ndt_components'))->where('group_crossed_out', true);
        $this->assertCount(2, $crossed);
        $this->assertSame(0, $crossed->sum('qty'));
        $this->assertSame($normal->viewData('ndtSums'), $shown->viewData('ndtSums'));
        $this->assertGreaterThan(1, count($shown->viewData('ndt_table_pages')));
        $this->assertDatabaseMissing('workorder_std_process_items', ['workorder_id' => $wo->id,
            'component_id' => $parts[1]->id, 'std_type' => 'ndt']);
        $hidden = $this->get(route('tdrs.ndtStd', $wo->id))->assertOk();
        $this->assertCount(count($normal->viewData('ndt_components')), $hidden->viewData('ndt_components'));
        $hidden->assertDontSee('TOGGLE-1-20');
        // Even when TDR excludes the selected variant, its rejected alternative stays hidden.
        Tdr::create(['workorder_id' => $wo->id, 'component_id' => $parts[3]->id, 'qty' => 1,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Repair'])->id]);
        $excluded = $this->get(route('tdrs.ndtStd', ['workorder_id' => $wo->id, 'show_excluded' => 1]))->assertOk();
        $this->assertNotContains('TOGGLE-1-30', collect($excluded->viewData('ndt_components'))->pluck('part_number')->all());
        $excluded->assertSee('TOGGLE-1-30A');
    }

    public function test_cad_toggle_shows_opposite_side_without_adding_it_to_totals(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin);
        foreach (['L' => 'R', 'R' => 'L'] as $unitSide => $opposite) {
            $manual = $this->createManual();
            $wo = $this->createWorkorder(['unit_id' => $this->createUnit(['manual_id' => $manual->id, 'eff_code' => $unitSide])->id,
                'user_id' => $admin->id, 'scope_type' => \App\Models\Unit::SCOPE_FULL_UNIT,
                'instruction_id' => $this->createOverhaulInstruction()->id]);
            foreach (['L' => '1-10', 'R' => '1-20', 'OTHER' => '1-30', '' => '1-20B'] as $side => $ipl) {
                $part = Component::create(['manual_id' => $manual->id, 'ipl_num' => $ipl,
                    'part_number' => 'SIDE-'.$side, 'name' => 'Side part', 'units_assy' => 2,
                    'eff_code' => $side, 'cad_list' => true]);
                StdProcess::updateOrCreate(['manual_id' => $manual->id, 'component_id' => $part->id,
                    'std' => 'cad'], ['process' => '1', 'qty' => 2, 'eff_code' => $side]);
            }
            $normal = $this->get(route('tdrs.cadStd', $wo->id))->assertOk();
            $normal->assertSee('SIDE-'.$unitSide)->assertDontSee('SIDE-'.$opposite);
            $shown = $this->get(route('tdrs.cadStd', ['workorder_id' => $wo->id, 'show_excluded' => 1]))->assertOk();
            $shown->assertSee('SIDE-'.$opposite)->assertDontSee('SIDE-OTHER');
            $crossed = collect($shown->viewData('cad_components'))->where('group_crossed_out', true)->sole();
            $this->assertSame($opposite.'H part excluded: '.$unitSide.'H unit', $crossed->group_crossout_reason);
            $this->assertSame(0, $crossed->qty);
            $this->assertSame(2, $crossed->display_qty);
            $this->assertSame($normal->viewData('cadSum'), $shown->viewData('cadSum'));
            $this->assertDatabaseMissing('workorder_std_process_items', ['workorder_id' => $wo->id,
                'part_number' => 'SIDE-'.$opposite, 'std_type' => 'cad']);
        }
    }

    public function test_cad_toggle_includes_only_tdr_exclusions_and_keeps_alternatives_hidden(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['user_id' => $admin->id,
            'instruction_id' => $this->createOverhaulInstruction()->id,
            'scope_type' => \App\Models\Unit::SCOPE_FULL_UNIT]);
        $parts = [];
        foreach (['1-10', '1-20', '1-30', '1-30A', '1-40'] as $ipl) {
            $part = Component::create(['manual_id' => $wo->unit->manual_id, 'ipl_num' => $ipl,
                'part_number' => 'TOGGLE-'.$ipl, 'name' => 'Toggle part', 'units_assy' => 1, 'cad_list' => true]);
            StdProcess::updateOrCreate(['manual_id' => $part->manual_id, 'component_id' => $part->id,
                'std' => 'cad'], ['process' => '1', 'qty' => 1]);
            $parts[] = $part;
        }
        Tdr::create(['workorder_id' => $wo->id, 'component_id' => $parts[1]->id, 'qty' => 1,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Order New'])->id]);
        Tdr::create(['workorder_id' => $wo->id, 'component_id' => $parts[4]->id, 'qty' => 1,
            'codes_id' => Code::firstOrCreate(['name' => 'Missing'])->id]);
        \App\Models\LogCard::create(['workorder_id' => $wo->id, 'component_data' => json_encode([
            ['component_id' => $parts[3]->id, 'included' => '1', 'ipl_group' => '1-30'],
        ])]);
        $this->actingAs($admin);
        $normal = $this->get(route('tdrs.cadStd', $wo->id))->assertOk();
        $normal->assertSee('Show crossed-out rows')->assertDontSee('TOGGLE-1-20');
        $shown = $this->get(route('tdrs.cadStd', ['workorder_id' => $wo->id, 'show_excluded' => 1, 'cad_table_rows' => 2]))->assertOk();
        $shown->assertSee('Hide crossed-out rows')->assertSee('TOGGLE-1-20');
        $shown->assertSee('TOGGLE-1-40')->assertSee('TOGGLE-1-30A')->assertDontSee('IPL alternative not selected');
        $this->assertNotContains('TOGGLE-1-30', collect($shown->viewData('cad_components'))->pluck('part_number')->all());
        $crossed = collect($shown->viewData('cad_components'))->where('group_crossed_out', true);
        $this->assertCount(2, $crossed);
        $this->assertSame(0, $crossed->sum('qty'));
        $this->assertSame($normal->viewData('cadSum'), $shown->viewData('cadSum'));
        $this->assertGreaterThan(1, count($shown->viewData('cad_table_pages')));
        $this->assertDatabaseMissing('workorder_std_process_items', ['workorder_id' => $wo->id,
            'component_id' => $parts[1]->id, 'std_type' => 'cad']);
        $hidden = $this->get(route('tdrs.cadStd', $wo->id))->assertOk();
        $this->assertCount(count($normal->viewData('cad_components')), $hidden->viewData('cad_components'));
        $hidden->assertDontSee('TOGGLE-1-20');
        // Even when TDR excludes the selected variant, its rejected alternative stays hidden.
        Tdr::create(['workorder_id' => $wo->id, 'component_id' => $parts[3]->id, 'qty' => 1,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Repair'])->id]);
        $excluded = $this->get(route('tdrs.cadStd', ['workorder_id' => $wo->id, 'show_excluded' => 1]))->assertOk();
        $this->assertNotContains('TOGGLE-1-30', collect($excluded->viewData('cad_components'))->pluck('part_number')->all());
        $excluded->assertSee('TOGGLE-1-30A');
    }

    public function test_workorder_std_snapshot_is_built_from_manual_component_flags(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'eff_code' => 'A',
        ]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'instruction_id' => 1,
        ]);

        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '1-10',
            'part_number' => 'PN-NDT',
            'name' => 'NDT Part',
            'units_assy' => 2,
            'eff_code' => 'A',
            'ndt_list' => true,
        ]);

        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '1-20',
            'part_number' => 'PN-CAD',
            'name' => 'CAD Part',
            'units_assy' => 3,
            'cad_list' => true,
        ]);

        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '1-30',
            'part_number' => 'PN-STRESS',
            'name' => 'Stress Part',
            'units_assy' => 1,
            'stress_relief_list' => true,
        ]);

        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '1-40',
            'part_number' => 'PN-PAINT',
            'name' => 'Paint Part',
            'units_assy' => 4,
            'paint_list' => true,
        ]);

        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '1-50',
            'part_number' => 'PN-OTHER-EFF',
            'name' => 'Other Eff Part',
            'units_assy' => 5,
            'eff_code' => 'B',
            'ndt_list' => true,
        ]);

        $ndt = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_NDT);
        $cad = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_CAD);
        $stress = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_STRESS);
        $paint = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_PAINT);

        $this->assertSame(['PN-NDT'], array_column($ndt, 'part_number'));
        $this->assertSame(['PN-CAD'], array_column($cad, 'part_number'));
        $this->assertSame(['PN-STRESS'], array_column($stress, 'part_number'));
        $this->assertSame(['PN-PAINT'], array_column($paint, 'part_number'));
        $this->assertSame(4, $paint[0]['qty']);
    }

    public function test_legacy_overhaul_keeps_full_std_lists_even_when_unit_matches_a_manual_part(): void
    {
        $primaryManual = $this->createManual();
        $additionalManual = $this->createManual();
        $primaryManual->update(['additional_manual_ids' => [$additionalManual->id]]);

        $unit = $this->createUnit([
            'manual_id' => $primaryManual->id,
            'part_number' => '52141 1',
        ]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'instruction_id' => $this->createOverhaulInstruction()->id,
        ]);
        // Existing workorders can have no saved scope.
        $workorder->update(['scope_type' => null]);

        Component::query()->create([
            'manual_id' => $primaryManual->id,
            'ipl_num' => '3-70',
            'part_number' => '52141-1',
            'name' => 'PIN, Torque Arm duplicate position',
            'units_assy' => 6,
            'ndt_list' => true,
            'cad_list' => true,
            'paint_list' => true,
        ]);
        Component::query()->create([
            'manual_id' => $primaryManual->id,
            'ipl_num' => '3-10',
            'part_number' => '52141-1',
            'name' => 'PIN, Torque Arm',
            'units_assy' => 4,
            'ndt_list' => true,
            'cad_list' => true,
            'paint_list' => true,
        ]);
        Component::query()->create([
            'manual_id' => $primaryManual->id,
            'ipl_num' => '3-20',
            'part_number' => 'OTHER-PRIMARY-PART',
            'name' => 'Other primary manual part',
            'units_assy' => 2,
            'ndt_list' => true,
            'cad_list' => true,
            'stress_relief_list' => true,
            'paint_list' => true,
        ]);
        Component::query()->create([
            'manual_id' => $additionalManual->id,
            'ipl_num' => '1-10',
            'part_number' => 'OTHER-ADDITIONAL-PART',
            'name' => 'Other additional manual part',
            'units_assy' => 3,
            'ndt_list' => true,
            'cad_list' => true,
            'stress_relief_list' => true,
            'paint_list' => true,
        ]);

        foreach ([StdProcess::STD_NDT, StdProcess::STD_CAD, StdProcess::STD_PAINT] as $std) {
            $rows = StdProcess::snapshotComponentsForWorkorder($workorder, $std);

            $quantities = array_column($rows, 'qty', 'part_number');
            $this->assertArrayHasKey('52141-1', $quantities);
            $this->assertSame(2, $quantities['OTHER-PRIMARY-PART']);
            $this->assertSame(3, $quantities['OTHER-ADDITIONAL-PART']);
        }

        $this->assertEqualsCanonicalizing(['OTHER-PRIMARY-PART', 'OTHER-ADDITIONAL-PART'], array_column(
            StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_STRESS),
            'part_number'
        ));
    }

    public function test_overhaul_unit_that_is_not_a_manual_part_keeps_the_full_checked_std_list(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'part_number' => 'COMPLETE-ASSY-100',
        ]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'instruction_id' => $this->createOverhaulInstruction()->id,
        ]);

        foreach (['PIN-ONE', 'PIN-TWO'] as $index => $partNumber) {
            Component::query()->create([
                'manual_id' => $manual->id,
                'ipl_num' => '2-' . (($index + 1) * 10),
                'part_number' => $partNumber,
                'name' => 'Checked STD part ' . ($index + 1),
                'units_assy' => $index + 1,
                'ndt_list' => true,
            ]);
        }

        $rows = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_NDT);

        $this->assertSame(['PIN-ONE', 'PIN-TWO'], array_column($rows, 'part_number'));
        $this->assertSame([1, 2], array_column($rows, 'qty'));
    }

    public function test_legacy_narrow_std_snapshot_is_invalidated_and_rebuilt_with_complete_unit_scope(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'part_number' => 'DETACHED-PIN-200',
        ]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'instruction_id' => $this->createOverhaulInstruction()->id,
        ]);
        $workorder->update(['scope_type' => null]);

        $matchingComponent = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '4-10',
            'part_number' => 'DETACHED PIN 200',
            'name' => 'Detached PIN',
            'units_assy' => 4,
            'ndt_list' => true,
        ]);
        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '4-20',
            'part_number' => 'OTHER-ASSEMBLY-PART',
            'name' => 'Other assembly part',
            'units_assy' => 2,
            'ndt_list' => true,
        ]);

        // Persist rows equivalent to those generated by the retired inference.
        $workorder->update(['scope_type' => 'component', 'scope_component_id' => $matchingComponent->id]);
        $this->assertSame([1], array_column(StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_NDT), 'qty'));
        $workorder->update(['scope_type' => null, 'scope_component_id' => null]);

        $explicitPart = $this->createWorkorder([
            'unit_id' => $unit->id,
            'scope_type' => 'component',
            'scope_component_id' => $matchingComponent->id,
        ]);
        StdProcess::snapshotComponentsForWorkorder($explicitPart, StdProcess::STD_NDT);
        $explicitRowId = $explicitPart->stdProcessItems()->value('id');
        $this->assertNotNull($explicitRowId);

        $migration = require database_path('migrations/2026_12_02_120000_invalidate_legacy_inferred_workorder_std_items.php');
        $migration->up();

        $this->assertFalse($workorder->stdProcessItems()->exists());
        $this->assertSame($explicitRowId, $explicitPart->stdProcessItems()->value('id'));
        $rows = StdProcess::snapshotComponentsForWorkorder($workorder->fresh(), StdProcess::STD_NDT);
        $this->assertSame(['DETACHED PIN 200', 'OTHER-ASSEMBLY-PART'], array_column($rows, 'part_number'));
        $this->assertSame([4, 2], array_column($rows, 'qty'));
        $this->assertNull($workorder->fresh()->scope_type);
    }

    public function test_workorder_std_snapshot_refreshes_std_row_eff_code_from_component_flags(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'eff_code' => '9A',
        ]);
        $workorder = $this->createWorkorder(['unit_id' => $unit->id]);

        $matchingComponent = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '2-20',
            'part_number' => 'PN-STD-EFF',
            'name' => 'STD Eff Part',
            'units_assy' => 1,
            'eff_code' => '9A',
            'ndt_list' => true,
        ]);

        $otherComponent = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '2-30',
            'part_number' => 'PN-OTHER-STD-EFF',
            'name' => 'Other STD Eff Part',
            'units_assy' => 1,
            'eff_code' => '',
            'ndt_list' => true,
        ]);

        StdProcess::query()->updateOrCreate([
            'component_id' => $matchingComponent->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'manual_id' => $manual->id,
            'process' => '1',
            'qty' => 1,
            'eff_code' => '9A',
        ]);
        StdProcess::query()->updateOrCreate([
            'component_id' => $otherComponent->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'manual_id' => $manual->id,
            'process' => '1',
            'qty' => 1,
            'eff_code' => '9',
        ]);

        $rows = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_NDT);

        $this->assertSame(['PN-STD-EFF', 'PN-OTHER-STD-EFF'], array_column($rows, 'part_number'));
        $this->assertSame('9A', StdProcess::query()->where('component_id', $matchingComponent->id)->value('eff_code'));
        $this->assertNull(StdProcess::query()->where('component_id', $otherComponent->id)->value('eff_code'));
    }

    public function test_workorder_std_snapshot_matches_space_separated_eff_codes(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'eff_code' => '1C',
        ]);
        $workorder = $this->createWorkorder(['unit_id' => $unit->id]);

        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '9A-520',
            'part_number' => 'PN-LH',
            'name' => 'MAIN FITTING, ASSY LH',
            'units_assy' => 1,
            'eff_code' => '1A 1C 1E 1G',
            'paint_list' => true,
        ]);

        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '9A-530',
            'part_number' => 'PN-RH',
            'name' => 'MAIN FITTING, ASSY RH',
            'units_assy' => 1,
            'eff_code' => '1B 1D 1F 1H',
            'paint_list' => true,
        ]);

        StdProcess::syncFromComponentFlagsForManual($manual);

        $rows = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_PAINT);

        $this->assertSame(['PN-LH'], array_column($rows, 'part_number'));
        $this->assertSame(['1A, 1C, 1E, 1G'], array_column($rows, 'eff_code'));
    }

    public function test_std_ipl_sort_uses_first_line_for_collapsed_rows(): void
    {
        $values = [
            "9A-340",
            "10-70",
            "6-190A\n6-190B",
            "11-240A\n11-240B",
        ];

        usort($values, fn (string $left, string $right): int => StdProcess::compareIplValues($left, $right));

        $this->assertSame([
            "6-190A\n6-190B",
            "9A-340",
            "10-70",
            "11-240A\n11-240B",
        ], $values);
    }

    public function test_workorder_std_snapshot_includes_components_from_other_manuals_grouped_by_source_manual(): void
    {
        $manual = $this->createManual(['number' => 'MAIN-CMM']);
        $sourceManual = $this->createManual(['number' => 'SOURCE-CMM']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder(['unit_id' => $unit->id]);

        $localComponent = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '1-10',
            'part_number' => 'PN-LOCAL-NDT',
            'name' => 'Local NDT Part',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);
        $sourceComponent = Component::query()->create([
            'manual_id' => $sourceManual->id,
            'ipl_num' => '2-10',
            'part_number' => 'PN-SOURCE-NDT',
            'name' => 'Source NDT Part',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);

        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $localComponent->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1',
            'qty' => 1,
        ]);
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $sourceComponent->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1',
            'qty' => 1,
        ]);

        $rows = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_NDT);

        $this->assertSame(['MAIN-CMM', 'SOURCE-CMM'], array_column($rows, 'manual'));
        $this->assertSame(['PN-LOCAL-NDT', 'PN-SOURCE-NDT'], array_column($rows, 'part_number'));
    }

    public function test_workorder_std_snapshot_excludes_missing_code_tdr_qty(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder(['unit_id' => $unit->id]);
        $missing = Code::query()->firstOrCreate(['name' => 'Missing']);

        $component = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '2-50',
            'part_number' => 'PN-MISSING-CODE',
            'name' => 'Missing Code Part',
            'units_assy' => 2,
            'ndt_list' => true,
        ]);

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'codes_id' => $missing->id,
            'qty' => 1,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $rows = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_NDT);

        $this->assertSame(['PN-MISSING-CODE'], array_column($rows, 'part_number'));
        $this->assertSame([1], array_column($rows, 'qty'));
    }

    public function test_tdr_show_always_renders_all_four_std_paper_buttons(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'instruction_id' => $this->createInstruction()->id,
            'user_id' => $admin->id,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.show', $workorder->id));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('id="tdr-std-paper-group"', $html);
        $this->assertStringContainsString('NDT STD', $html);
        $this->assertStringContainsString('CAD STD', $html);
        $this->assertStringContainsString('Stress STD', $html);
        $this->assertStringContainsString('Paint STD', $html);
        $this->assertStringNotContainsString('tab-std-processes', $html);
        $this->assertStringNotContainsString('content-std-processes', $html);
        $this->assertStringNotContainsString('tdr-std-paper-ndt-wrap d-inline-block d-none', $html);
        $this->assertStringNotContainsString('tdr-std-paper-cad-wrap d-inline-block d-none', $html);
        $this->assertStringNotContainsString('tdr-std-paper-stress-wrap d-inline-block d-none', $html);
        $this->assertStringNotContainsString('tdr-std-paper-paint-wrap d-inline-block d-none', $html);
    }

    public function test_tdr_show_ndt_std_badge_counts_collapsed_base_and_suffix_variant_rows(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'NDT-BADGE-MERGE']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'user_id' => $admin->id,
        ]);

        foreach ([
            ['1-10', 'PN-10', 'SINGLE 10', '1 / 4'],
            ['1-90', 'PN-90', 'SINGLE 90', '4'],
            ['1-100', 'PN-100', 'SINGLE 100', '1 / 4'],
            ['1-112', 'PN-112', 'PAIR 112', '4'],
            ['1-112A', 'PN-112A', 'PAIR 112', '4'],
            ['1-210', 'PN-210', 'SINGLE 210', '1'],
            ['1-272', 'PN-272', 'PAIR 272', '4'],
            ['1-272A', 'PN-272A', 'PAIR 272', '4'],
        ] as [$ipl, $partNumber, $name, $process]) {
            $component = Component::query()->create([
                'manual_id' => $manual->id,
                'ipl_num' => $ipl,
                'part_number' => $partNumber,
                'name' => $name,
                'units_assy' => 1,
                'ndt_list' => true,
            ]);

            StdProcess::query()->updateOrCreate([
                'manual_id' => $manual->id,
                'component_id' => $component->id,
                'std' => StdProcess::STD_NDT,
            ], [
                'process' => $process,
                'qty' => 1,
            ]);
        }

        $formResponse = $this->actingAs($admin)->get(route('tdrs.ndtStd', $workorder->id));
        $formResponse->assertOk();
        $formResponse->assertSee("1-112\n1-112A", false);
        $formResponse->assertSee("1-272\n1-272A", false);

        $showResponse = $this->actingAs($admin)->get(route('tdrs.show', $workorder->id));
        $showResponse->assertOk();
        $html = $showResponse->getContent();
        $ndtStart = strpos($html, 'tdr-std-paper-ndt-wrap');
        $cadStart = strpos($html, 'tdr-std-paper-cad-wrap');

        $this->assertNotFalse($ndtStart);
        $this->assertNotFalse($cadStart);
        $ndtSegment = substr($html, $ndtStart, $cadStart - $ndtStart);

        $this->assertStringContainsString('NDT STD', $ndtSegment);
        $this->assertStringContainsString('>6</span>', $ndtSegment);
        $this->assertStringNotContainsString('>8</span>', $ndtSegment);
    }

    public function test_ndt_std_form_opens_from_component_flag_snapshot(): void
    {
        $this->assertTrue($this->app->runningUnitTests());
        $this->assertSame('testing', $this->app->environment());
        $this->assertSame('array', config('session.driver'));

        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id, 'name' => null]);
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'description' => 'MLG Shock Strut',
        ]);

        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '3-10',
            'part_number' => 'PN-NDT-ROUTE',
            'name' => 'NDT Route Part',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.ndtStd', $workorder->id));

        $response->assertOk();
        $response->assertSee('PN-NDT-ROUTE');
        $response->assertSee('MLG Shock Strut');
        $response->assertSee('ASTM E1444M and MIL-STD-1907.');
        $response->assertSee('ASTM E1417');
    }

    public function test_ndt_std_form_keeps_a_cmm_suffix_attached_without_a_space(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => '32-11-15RM']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);

        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '6-158',
            'part_number' => '2821-2001',
            'name' => 'Bolt',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.ndtStd', $workorder->id));

        $response->assertOk();
        $response->assertSee('<div class="std-manual-ref-box std-ndt-cmm-box">32-11-15RM</div>', false);
    }

    public function test_ndt_std_form_uses_fourteen_body_rows_per_page_by_default(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'NDT-ROWS']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);

        for ($i = 1; $i <= 16; $i++) {
            Component::query()->create([
                'manual_id' => $manual->id,
                'ipl_num' => '3-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'part_number' => 'PN-NDT-ROWS-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'name' => 'NDT Row Part ' . $i,
                'units_assy' => 1,
                'ndt_list' => true,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('tdrs.ndtStd', $workorder->id));

        $response->assertOk();
        $html = $response->getContent();
        $firstRowsStart = strpos($html, 'class="all-rows-container page-rows-container"');
        $firstRowsEnd = strpos($html, 'class="std-table-summary"', $firstRowsStart);
        $this->assertNotFalse($firstRowsStart);
        $this->assertNotFalse($firstRowsEnd);
        $firstPageRows = substr($html, $firstRowsStart, $firstRowsEnd - $firstRowsStart);

        $this->assertSame(2, substr_count($html, 'std-page std-page--ndt page data-page'));
        $this->assertSame(13, preg_match_all('/data-row-ndt std-grid-row\s*" data-row-index/', $firstPageRows));
        $this->assertStringContainsString('manual-row std-grid-row std-grid-row--manual', $firstPageRows);
        $this->assertStringContainsString('NDT-ROWS', $firstPageRows);
        $this->assertStringContainsString('PN-NDT-ROWS-13', $firstPageRows);
        $this->assertStringNotContainsString('PN-NDT-ROWS-14', $firstPageRows);
    }

    public function test_ndt_std_form_keeps_approved_print_layout_parameters(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'NDT-LAYOUT']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);

        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '3-10',
            'part_number' => 'PN-NDT-LAYOUT',
            'name' => 'NDT Layout Part',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.ndtStd', $workorder->id));

        $response->assertOk();
        $html = preg_replace('/\s+/', ' ', $response->getContent());

        $this->assertStringContainsString('.std-page--ndt .std-header-title--ndt { transform: translateX(-38px); }', $html);
        $this->assertStringContainsString('.std-page--ndt .std-ndt-title { transform: translate(12px, 4px); }', $html);
        $this->assertStringContainsString('.std-page--ndt .std-ndt-cmm-label { font-size: 16px; }', $html);
        $this->assertStringContainsString('.std-page--ndt .std-ndt-cmm-box { font-size: 16px; }', $html);
        $this->assertStringContainsString('grid-template-rows: auto minmax(28px, auto) auto minmax(28px, auto) auto 54px;', $html);
        $this->assertStringContainsString('.std-page--ndt .std-process-long { line-height: 1.15; }', $html);
        $this->assertStringContainsString('.std-page--ndt .std-header { gap: 11px; }', $html);
        $this->assertStringContainsString('grid-template-rows: auto minmax(28px, auto) auto minmax(28px, auto) auto 44px;', $html);
        $this->assertStringContainsString('.std-page--ndt .std-table { margin-top: 8px; }', $html);
        $this->assertStringContainsString('--std-row-min-height: 35px;', $html);
        $this->assertStringContainsString('.std-page--ndt .std-footer-grid { font-size: 15px; }', $html);
        $this->assertStringContainsString('height: 40px;', $html);
        $this->assertStringContainsString('--std-table-columns: 1fr 2.4fr 3.2fr 2fr 0.9fr 1.25fr 1.25fr;', $html);
        $this->assertStringContainsString('white-space: nowrap;', $html);
        $this->assertStringNotContainsString('Settings saved successfully!', $html);
    }

    public function test_ndt_std_form_footer_uses_first_ndt_process_bucket_for_totals(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);

        $first = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '3-10',
            'part_number' => 'PN-NDT-14',
            'name' => 'NDT MPI FPI Part',
            'units_assy' => 2,
            'ndt_list' => true,
        ]);
        $second = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '3-20',
            'part_number' => 'PN-NDT-4',
            'name' => 'NDT FPI Part',
            'units_assy' => 3,
            'ndt_list' => true,
        ]);
        $third = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '3-30',
            'part_number' => 'PN-NDT-146',
            'name' => 'NDT MPI FPI EC Part',
            'units_assy' => 5,
            'ndt_list' => true,
        ]);

        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $first->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1 / 4',
            'qty' => 2,
        ]);
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $second->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '4',
            'qty' => 3,
        ]);
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $third->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1 / 4 / 6',
            'qty' => 5,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.ndtStd', $workorder->id));

        $response->assertOk();
        $response->assertSee('Total QTY:', false);
        $response->assertSee('<strong>10</strong>', false);
        $response->assertSee('MPI:', false);
        $response->assertSee('<strong>7</strong>', false);
        $response->assertSee('FPI:', false);
        $response->assertSee('<strong>3</strong>', false);
    }

    public function test_spec_process_form_uses_qty_for_mpi_and_fpi_totals_based_on_first_process_number(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => 1,
        ]);

        $first = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '3-10',
            'part_number' => 'PN-SP-14',
            'name' => 'SP MPI FPI Part',
            'units_assy' => 2,
            'ndt_list' => true,
        ]);
        $second = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '3-20',
            'part_number' => 'PN-SP-4',
            'name' => 'SP FPI Part',
            'units_assy' => 3,
            'ndt_list' => true,
        ]);
        $third = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '3-30',
            'part_number' => 'PN-SP-146',
            'name' => 'SP MPI FPI EC Part',
            'units_assy' => 5,
            'ndt_list' => true,
        ]);

        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $first->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1 / 4',
            'qty' => 2,
        ]);
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $second->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '4',
            'qty' => 3,
        ]);
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $third->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1 / 4 / 6',
            'qty' => 5,
        ]);

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $first->id,
            'qty' => 1,
            'serial_number' => 'SN-SP-1',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $second->id,
            'qty' => 1,
            'serial_number' => 'SN-SP-2',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $third->id,
            'qty' => 1,
            'serial_number' => 'SN-SP-3',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.specProcessForm', $workorder->id));

        $response->assertOk();
        $response->assertSee('Cat #1', false);
        $response->assertSeeInOrder(['Cat #1', '7', 'RO', '3'], false);
    }

    public function test_standard_spec_form_lists_ndt_as_process_rows_while_empty_form_keeps_three_ndt_rows(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => 1,
        ]);
        $component = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '13-180A',
            'part_number' => 'PN-MULTI-NDT',
            'name' => 'Multiple NDT component',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);
        $tdr = Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'qty' => 1,
            'serial_number' => 'SN-MULTI-NDT',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        foreach (['A', 'B', 'C', 'D', 'E'] as $index => $suffix) {
            $processName = ProcessName::query()->create([
                'name' => "NDT Regression {$suffix}",
                'sp_sort_order' => 50 - $index,
                'process_sheet_name' => 'NDT',
                'print_form' => true,
                'show_in_process_picker' => true,
            ]);
            TdrProcess::query()->create([
                'tdrs_id' => $tdr->id,
                'process_names_id' => $processName->id,
                'processes' => [],
                'repair_order' => "RO-NDT-{$suffix}",
                'sort_order' => $index + 1,
            ]);
        }

        $standard = $this->actingAs($admin)->get(route('tdrs.specProcessForm', $workorder->id));
        $standard->assertOk();
        $standard->assertDontSee('data-ndt-row-count', false);
        $standard->assertDontSee('N.D.T.', false);
        foreach (['A', 'B', 'C', 'D', 'E'] as $index => $suffix) {
            $standard->assertSee("NDT Regression {$suffix}");
            $standard->assertSee("RO-NDT-{$suffix}");
            $entry = $standard->viewData('processes')->values()->get($index);
            $this->assertSame($index + 1, $entry['number_line']);
        }
        $this->assertCount(5, $standard->viewData('processNames')->filter(fn ($row) => $row->id !== null));
        $this->assertSame(
            ['NDT Regression E', 'NDT Regression D', 'NDT Regression C', 'NDT Regression B', 'NDT Regression A'],
            $standard->viewData('processNames')->filter(fn ($row) => $row->id !== null)->pluck('name')->all()
        );

        foreach (['tdrs.specProcessFormEmp'] as $routeName) {
            $response = $this->actingAs($admin)->get(route($routeName, $workorder->id));

            $response->assertOk();
            $response->assertSee('data-ndt-row-count="3"', false);
            $response->assertSee('>1,4</div>', false);
            $response->assertSee('>2,5</div>', false);
            $response->assertSee('RO-NDT-A, RO-NDT-D', false);
            $response->assertSee('RO-NDT-B, RO-NDT-E', false);
            $response->assertSeeInOrder(['RO-NDT-A, RO-NDT-D', 'RO-NDT-B, RO-NDT-E', 'RO-NDT-C'], false);
        }

        ProcessName::where('name', 'NDT Regression C')->update(['sp_sort_order' => 0]);
        $withoutZero = $this->get(route('tdrs.specProcessForm', $workorder->id))->assertOk();
        $withoutZero->assertDontSee('NDT Regression C')->assertDontSee('RO-NDT-C');
        $withoutZero->assertSee('NDT Regression D')->assertSee('RO-NDT-D');
        $this->assertSame(4, $withoutZero->viewData('processes')->values()->get(3)['number_line']);
    }

    public function test_full_unit_sp_cat_one_keeps_std_totals_when_head_pn_is_in_manual(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id, 'part_number' => '190-70250-409']);
        $wo = $this->createWorkorder([
            'unit_id' => $unit->id, 'user_id' => $admin->id,
            'instruction_id' => $this->createOverhaulInstruction()->id,
            'scope_type' => \App\Models\Unit::SCOPE_FULL_UNIT,
        ]);
        $head = Component::query()->create([
            'manual_id' => $manual->id, 'ipl_num' => '1-1A',
            'part_number' => $unit->part_number, 'name' => 'Head assembly',
            'ndt_list' => false, 'cad_list' => false, 'units_assy' => 1,
        ]);
        foreach ([['1-40', '1 / 4', 2], ['1-805', '4', 3]] as [$ipl, $process, $qty]) {
            $part = Component::query()->create([
                'manual_id' => $manual->id, 'ipl_num' => $ipl,
                'part_number' => 'CAT1-'.$ipl, 'name' => 'Cat one detail',
                'ndt_list' => true, 'cad_list' => true, 'units_assy' => $qty,
            ]);
            foreach ([StdProcess::STD_NDT => $process, StdProcess::STD_CAD => 'CAD'] as $std => $spec) {
                StdProcess::query()->updateOrCreate([
                    'manual_id' => $manual->id, 'component_id' => $part->id, 'std' => $std,
                ], ['process' => $spec, 'qty' => $qty]);
            }
        }
        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR, 'workorder_id' => $wo->id,
            'component_id' => $head->id, 'qty' => 1, 'serial_number' => 'TEST',
            'use_tdr' => true, 'use_process_forms' => true,
        ]);
        $this->actingAs($admin)->withSession([
            'auth.version' => (int) $admin->auth_version, 'password_hash_web' => $admin->getAuthPassword(),
        ])->get(route('tdrs.specProcessForm', $wo->id))
            ->assertOk()
            ->assertViewHas('ndtSums', ['total' => 5, 'mpi' => 2, 'fpi' => 3])
            ->assertViewHas('cadSum', ['total_qty' => 5, 'total_components' => 2])
            ->assertSeeInOrder(['Cat #1', '2', 'RO', '3', 'RO No.', '5'], false);
    }

    public function test_spec_process_form_uses_one_cat_one_qty_when_unit_part_is_not_in_cat_two(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'part_number' => 'PN-UNIT-AS-PART',
        ]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => 1,
        ]);

        $unitPart = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '3-10',
            'part_number' => 'PN UNIT AS PART',
            'name' => 'Unit represented by its part',
            'units_assy' => 1,
            'ndt_list' => true,
            'cad_list' => true,
        ]);
        $workorder->update(['scope_type' => \App\Models\Unit::SCOPE_COMPONENT, 'scope_component_id' => $unitPart->id]);
        $catTwoDetail = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '3-20',
            'part_number' => 'PN-CAT-TWO-DETAIL',
            'name' => 'Separate Cat two detail',
            'units_assy' => 1,
            'ndt_list' => false,
            'cad_list' => false,
        ]);

        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $unitPart->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1',
            'qty' => 1,
        ]);
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $unitPart->id,
            'std' => StdProcess::STD_CAD,
        ], [
            'process' => 'CAD',
            'qty' => 1,
        ]);

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $catTwoDetail->id,
            'qty' => 1,
            'serial_number' => 'SN-CAT-TWO-DETAIL',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.specProcessForm', $workorder->id));

        $response->assertOk();
        $response->assertViewHas('ndtSums', ['total' => 1, 'mpi' => 1, 'fpi' => null]);
        $response->assertViewHas('cadSum', ['total_qty' => 1, 'total_components' => 1]);
        $response->assertViewHas('cadSum_ex', 0);
        $response->assertSeeInOrder(['Cat #1', '1', 'RO', 'RO No.', '1'], false);
    }

    public function test_spec_process_form_leaves_cat_one_blank_when_unit_part_is_already_in_cat_two(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'part_number' => 'PN-CAT-TWO-ONLY',
        ]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => 1,
        ]);

        $unitPart = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '12-500A',
            'part_number' => 'PN-CAT-TWO-ONLY',
            'name' => 'Cat two only part',
            'units_assy' => 1,
            'ndt_list' => true,
            'cad_list' => true,
        ]);
        $workorder->update(['scope_type' => \App\Models\Unit::SCOPE_COMPONENT, 'scope_component_id' => $unitPart->id]);
        $manualCatOnePart = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '12-510',
            'part_number' => 'PN-MANUAL-CAT-ONE',
            'name' => 'Unrelated manual Cat one part',
            'units_assy' => 7,
            'ndt_list' => true,
            'cad_list' => true,
        ]);

        foreach ([$unitPart, $manualCatOnePart] as $component) {
            StdProcess::query()->updateOrCreate([
                'manual_id' => $manual->id,
                'component_id' => $component->id,
                'std' => StdProcess::STD_NDT,
            ], [
                'process' => '1',
                'qty' => $component->units_assy,
            ]);
            StdProcess::query()->updateOrCreate([
                'manual_id' => $manual->id,
                'component_id' => $component->id,
                'std' => StdProcess::STD_CAD,
            ], [
                'process' => 'CAD',
                'qty' => $component->units_assy,
            ]);
        }

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $unitPart->id,
            'qty' => 1,
            'serial_number' => 'SN-CAT-TWO-ONLY',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.specProcessForm', $workorder->id));

        $response->assertOk();
        $response->assertViewHas('ndtSums', ['total' => 0, 'mpi' => null, 'fpi' => null]);
        $response->assertViewHas('cadSum', ['total_qty' => 0, 'total_components' => 0]);
        $response->assertViewHas('cadSum_ex', 0);
    }

    public function test_empty_spec_process_form_uses_std_ndt_and_cad_totals_for_overhaul(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => 1,
        ]);

        $mpi = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '3-10',
            'part_number' => 'PN-SP-EMP-MPI',
            'name' => 'SP Emp MPI Part',
            'units_assy' => 2,
            'ndt_list' => true,
        ]);
        $fpi = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '3-20',
            'part_number' => 'PN-SP-EMP-FPI',
            'name' => 'SP Emp FPI Part',
            'units_assy' => 3,
            'ndt_list' => true,
        ]);
        $cad = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '3-30',
            'part_number' => 'PN-SP-EMP-CAD',
            'name' => 'SP Emp CAD Part',
            'units_assy' => 4,
            'cad_list' => true,
        ]);

        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $mpi->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1',
            'qty' => 2,
        ]);
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $fpi->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '4',
            'qty' => 3,
        ]);
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $cad->id,
            'std' => StdProcess::STD_CAD,
        ], [
            'process' => 'CAD',
            'qty' => 4,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.specProcessFormEmp', $workorder->id));

        $response->assertOk();
        $response->assertDontSee('N/A', false);
        $response->assertSeeInOrder(['Cat #1', '2', 'RO No.', '3', 'RO No.', '4'], false);
    }

    public function test_cad_std_form_total_uses_qty_for_all_rows_without_dedup_by_ipl(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'MAIN-CAD']);
        $sourceManual = $this->createManual(['number' => 'SRC-CAD']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);

        $first = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-10',
            'part_number' => 'PN-CAD-LOCAL',
            'name' => 'Local CAD Part',
            'units_assy' => 2,
            'cad_list' => true,
        ]);
        $second = Component::query()->create([
            'manual_id' => $sourceManual->id,
            'ipl_num' => '8-10',
            'part_number' => 'PN-CAD-SOURCE',
            'name' => 'Source CAD Part',
            'units_assy' => 3,
            'cad_list' => true,
        ]);

        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $first->id,
            'std' => StdProcess::STD_CAD,
        ], [
            'process' => '2',
            'qty' => 2,
        ]);
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $second->id,
            'std' => StdProcess::STD_CAD,
        ], [
            'process' => '2',
            'qty' => 3,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.cadStd', $workorder->id));

        $response->assertOk();
        $response->assertSeeInOrder(['Total QTY:', '5'], false);
    }

    public function test_cad_std_form_keeps_screen_and_print_header_layout_aligned(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'CAD-LAYOUT']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);

        $component = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-10',
            'part_number' => 'PN-CAD-LAYOUT',
            'name' => 'CAD Layout Part',
            'units_assy' => 1,
            'cad_list' => true,
        ]);

        $longProcess = 'AMS-2401 Thickness (0.0003-0.0005), Bake as per AMS 2759/9. Chromat Treatment as per AMS 2401.';
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $component->id,
            'std' => StdProcess::STD_CAD,
        ], [
            'process' => $longProcess,
            'qty' => 1,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.cadStd', $workorder->id));

        $response->assertOk();
        $html = preg_replace('/\s+/', ' ', $response->getContent());

        $this->assertStringContainsString('<div class="std-instruction std-cad-instruction"> Perform the CAD plate as specified under Process No. and in accordance with SMM No. </div>', $html);
        $this->assertStringNotContainsString('<div class="std-instruction std-instruction-row std-instruction-row--cad">', $html);
        $this->assertStringContainsString('.std-page--cad .std-meta-row { grid-template-columns: 170px minmax(0, 1fr); min-height: 36px; }', $html);
        $this->assertStringContainsString('.std-page--cad .std-meta-label { white-space: nowrap; }', $html);
        $this->assertStringContainsString('.std-page--cad .std-cad-instruction { display: block; font-size: 17px; line-height: 1.2; margin-top: 10px; overflow: visible; white-space: nowrap; }', $html);
        $this->assertStringContainsString('.std-page--cad .std-process-cell { overflow: visible; white-space: normal; overflow-wrap: break-word; word-break: normal;', $html);
        $this->assertStringContainsString('<div class="std-cell std-process-cell"> <span>'.$longProcess.'</span> </div>', $html);
        $this->assertStringNotContainsString('std-cell std-cell-fit', $html);
        $this->assertStringContainsString('.std-page--cad .std-meta-row { grid-template-columns: 150px minmax(0, 1fr); min-height: 30px; }', $html);
        $this->assertStringContainsString('.std-page--cad .std-cad-instruction { font-size: 15px; line-height: 1.15; margin-top: 8px; overflow: visible; white-space: nowrap; }', $html);
    }

    public function test_paint_std_form_renders_all_print_pages_on_server_when_rows_exceed_limit(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'PAINT-PAGES']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);

        for ($i = 1; $i <= 4; $i++) {
            Component::query()->create([
                'manual_id' => $manual->id,
                'ipl_num' => '9-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'part_number' => 'PN-PAINT-PAGE-' . $i,
                'name' => 'Paint Page Part ' . $i,
                'units_assy' => 1,
                'paint_list' => true,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('tdrs.paintStd', [
            'workorder_id' => $workorder->id,
            'paint_table_rows' => 3,
        ]));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertSame(2, substr_count($html, 'std-page page data-page'));
        $this->assertStringContainsString('PN-PAINT-PAGE-1', $html);
        $this->assertStringContainsString('PN-PAINT-PAGE-4', $html);
        $this->assertStringContainsString('tdr-primary-logical-page', $html);
        $this->assertStringContainsString('dynamic-page-wrapper', $html);
        $this->assertStringContainsString('data-tdr-footer-page>1</span>', $html);
        $this->assertStringContainsString('data-tdr-footer-page>2</span>', $html);
        $this->assertSame(2, substr_count($html, 'data-tdr-footer-total>2</span>'));
        $this->assertStringNotContainsString('cloneNode', $html);
        $this->assertStringNotContainsString('rowsToProcess', $html);
    }

    public function test_spec_process_form_uses_collapsed_cad_rows_for_cad_total(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'SP-CAD-MERGE']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => 1,
        ]);

        $first = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-380A',
            'part_number' => '1840-8402',
            'name' => 'LOWER TORQUE LINK',
            'units_assy' => 1,
            'cad_list' => true,
        ]);
        $second = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-380B',
            'part_number' => '1840-8403',
            'name' => 'LOWER TORQUE LINK',
            'units_assy' => 1,
            'cad_list' => true,
        ]);

        foreach ([$first, $second] as $component) {
            StdProcess::query()->updateOrCreate([
                'manual_id' => $manual->id,
                'component_id' => $component->id,
                'std' => StdProcess::STD_CAD,
            ], [
                'process' => 'SPM 20-00-10P05',
                'qty' => 1,
            ]);
        }

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $first->id,
            'qty' => 1,
            'serial_number' => 'SN-SP-CAD',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.specProcessForm', $workorder->id));

        $response->assertOk();
        $response->assertSeeInOrder(['CAD', 'qty', 'W'.$workorder->number, 'Cat #1', '1'], false);
    }

    public function test_stress_std_form_total_uses_qty_for_all_rows_without_dedup_by_ipl(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'MAIN-STRESS']);
        $sourceManual = $this->createManual(['number' => 'SRC-STRESS']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);

        $first = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '9-10',
            'part_number' => 'PN-STRESS-LOCAL',
            'name' => 'Local Stress Part',
            'units_assy' => 2,
            'stress_relief_list' => true,
        ]);
        $second = Component::query()->create([
            'manual_id' => $sourceManual->id,
            'ipl_num' => '9-10',
            'part_number' => 'PN-STRESS-SOURCE',
            'name' => 'Source Stress Part',
            'units_assy' => 3,
            'stress_relief_list' => true,
        ]);

        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $first->id,
            'std' => StdProcess::STD_STRESS,
        ], [
            'process' => '3',
            'qty' => 2,
        ]);
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $second->id,
            'std' => StdProcess::STD_STRESS,
        ], [
            'process' => '3',
            'qty' => 3,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.stressStd', $workorder->id));

        $response->assertOk();
        $response->assertSeeInOrder(['Total QTY:', '5'], false);
    }

    public function test_ipl_family_uses_log_card_variant_process_and_keeps_kit_crossouts(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['user_id' => $admin->id, 'instruction_id' => $this->createOverhaulInstruction()->id,
            'scope_type' => \App\Models\Unit::SCOPE_FULL_UNIT]);
        $parts = [];
        foreach ([['1-805', '2821-8021', '4'], ['1-805A', '190-70254-005', '1'], ['1-805B', '190-70254-007', '4']] as [$ipl, $pn, $process]) {
            $part = Component::create(['manual_id' => $wo->unit->manual_id, 'ipl_num' => $ipl,
                'part_number' => $pn, 'name' => 'UPPER STAY', 'units_assy' => 1, 'ndt_list' => true, 'kit' => true]);
            StdProcess::updateOrCreate(['manual_id' => $part->manual_id, 'component_id' => $part->id, 'std' => 'ndt'], ['process' => $process, 'qty' => 1]);
            $parts[] = $part;
        }
        $this->actingAs($admin)->withSession(['auth.version' => (int) $admin->auth_version, 'password_hash_web' => $admin->getAuthPassword()]);
        $before = $this->get(route('tdrs.ndtStd', ['workorder_id' => $wo->id, 'show_excluded' => 1]))->assertOk();
        $this->assertCount(1, $before->viewData('ndt_components'));
        foreach ($parts as $part) { $before->assertSee($part->part_number); }
        $card = \App\Models\LogCard::create(['workorder_id' => $wo->id, 'component_data' => json_encode([
            ['component_id' => $parts[2]->id, 'included' => '1', 'ipl_group' => '1-805'],
            ['component_id' => $parts[1]->id, 'included' => '0'],
        ])]);
        $after = $this->get(route('tdrs.ndtStd', ['workorder_id' => $wo->id, 'show_excluded' => 1]))->assertOk();
        $this->assertCount(1, $after->viewData('ndt_components'));
        $this->assertSame('4', $after->viewData('ndt_components')[0]->process_name);
        $after->assertSee($parts[2]->part_number)->assertDontSee($parts[0]->part_number)->assertDontSee($parts[1]->part_number);
        $this->assertSame('KIT', $after->viewData('ndt_components')[0]->group_crossout_reason);
        $after->assertViewHas('ndtSums', ['total' => 0, 'mpi' => 0, 'fpi' => 0]);
        $kit = $this->get(route('tdrs.kitForm', $wo->id))->assertOk()->getContent();
        foreach ($parts as $index => $part) {
            $this->assertMatchesRegularExpression('/data-kit-prl-component-id="'.$part->id.'".*?data-kit-prl-controller-crossed-out="'.($index === 2 ? '0' : '1').'"/s', $kit);
        }
        $card->update(['component_data' => json_encode([['component_id' => $parts[1]->id, 'included' => '1']])]);
        $changed = $this->get(route('tdrs.ndtStd', ['workorder_id' => $wo->id, 'show_excluded' => 1]))->assertOk();
        $changed->assertViewHas('ndtSums', ['total' => 0, 'mpi' => 0, 'fpi' => 0]);
        $this->assertSame('1', $changed->viewData('ndt_components')[0]->process_name);
        Tdr::create(['workorder_id' => $wo->id, 'component_id' => $parts[1]->id,
            'order_component_id' => $parts[2]->id, 'qty' => 1]);
        $coverage = app(\App\Services\PartGroupCoverageResolver::class)->coverageForWorkorder($wo, 'prl');
        $this->assertArrayHasKey($parts[0]->id, $coverage);
        $this->assertArrayHasKey($parts[1]->id, $coverage);
        $this->assertArrayNotHasKey($parts[2]->id, $coverage);
    }

    public function test_ndt_std_form_collapses_letter_suffix_ipl_variants_into_one_row(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'NDT-MERGE']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => 1,
        ]);

        $first = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-240A',
            'part_number' => '2801-0301',
            'name' => 'UPPER TORQUE LINK',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);
        $second = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-240B',
            'part_number' => '2801-0304',
            'name' => 'UPPER TORQUE LINK',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);

        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $first->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1',
            'qty' => 1,
        ]);
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $second->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1',
            'qty' => 1,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.ndtStd', $workorder->id));

        $response->assertOk();
        $response->assertSee('8-240A', false);
        $response->assertSee('8-240B', false);
        $response->assertDontSee('8-240A / 8-240B', false);
        $response->assertSee('2801-0301', false);
        $response->assertSee('2801-0304', false);
        $response->assertDontSee('2801-0301 / 2801-0304', false);
        $this->assertSame(1, substr_count($response->getContent(), 'UPPER TORQUE LINK'));
        $response->assertSee('<strong>1</strong>', false);
    }

    public function test_ndt_std_form_collapses_base_and_letter_suffix_ipl_variants_into_one_row(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'NDT-MERGE-BASE']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => 1,
        ]);

        $base = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '1-272',
            'part_number' => '170-70162-003',
            'name' => 'STAY, LOWER',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);
        $suffix = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '1-272A',
            'part_number' => '170-70162-005',
            'name' => 'STAY, LOWER',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);

        foreach ([$base, $suffix] as $component) {
            StdProcess::query()->updateOrCreate([
                'manual_id' => $manual->id,
                'component_id' => $component->id,
                'std' => StdProcess::STD_NDT,
            ], [
                'process' => '1',
                'qty' => 1,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('tdrs.ndtStd', $workorder->id));

        $response->assertOk();
        $response->assertSee("1-272\n1-272A", false);
        $response->assertSee("170-70162-003\n170-70162-005", false);
        $this->assertSame(1, substr_count($response->getContent(), 'STAY, LOWER'));
        $response->assertSee('<strong>1</strong>', false);
    }

    public function test_ndt_std_form_collapses_suffix_variants_even_when_descriptions_differ(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'NDT-MERGE-DESC']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => 1,
        ]);

        $first = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '9A-510A',
            'part_number' => '2801-0601',
            'name' => 'SLEEVE',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);
        $second = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '9A-510B',
            'part_number' => '2505-1401',
            'name' => 'VALVE, INSERT',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);

        foreach ([$first, $second] as $component) {
            StdProcess::query()->updateOrCreate([
                'manual_id' => $manual->id,
                'component_id' => $component->id,
                'std' => StdProcess::STD_NDT,
            ], [
                'process' => '1',
                'qty' => 1,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('tdrs.ndtStd', $workorder->id));

        $response->assertOk();
        $this->assertSame(1, substr_count($response->getContent(), '9A-510A'));
        $this->assertSame(1, substr_count($response->getContent(), '9A-510B'));
        $response->assertSee("9A-510A\n9A-510B", false);
        $response->assertSee("2801-0601\n2505-1401", false);
        $response->assertSee("SLEEVE\nVALVE, INSERT", false);
    }

    public function test_spec_process_form_uses_collapsed_ndt_rows_for_mpi_and_fpi_totals(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'SP-NDT-MERGE']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => 1,
        ]);

        $mpiA = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-240A',
            'part_number' => '2801-0301',
            'name' => 'UPPER TORQUE LINK',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);
        $mpiB = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-240B',
            'part_number' => '2801-0304',
            'name' => 'UPPER TORQUE LINK',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);
        $fpiA = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '9-90A',
            'part_number' => '2801-0008',
            'name' => 'RING',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);
        $fpiB = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '9-90B',
            'part_number' => '2000A1045K01',
            'name' => 'RING',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);

        foreach ([$mpiA, $mpiB] as $component) {
            StdProcess::query()->updateOrCreate([
                'manual_id' => $manual->id,
                'component_id' => $component->id,
                'std' => StdProcess::STD_NDT,
            ], [
                'process' => '1',
                'qty' => 1,
            ]);
        }

        foreach ([$fpiA, $fpiB] as $component) {
            StdProcess::query()->updateOrCreate([
                'manual_id' => $manual->id,
                'component_id' => $component->id,
                'std' => StdProcess::STD_NDT,
            ], [
                'process' => '4',
                'qty' => 1,
            ]);
        }

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $mpiA->id,
            'qty' => 1,
            'serial_number' => 'SN-SP-MPI',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.specProcessForm', $workorder->id));

        $response->assertOk();
        $response->assertSeeInOrder(['Cat #1', '1', 'RO', '1'], false);
    }

    public function test_paint_std_form_collapses_letter_suffix_ipl_variants_into_one_row(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'PAINT-MERGE']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);

        $first = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-240A',
            'part_number' => '2801-0301',
            'name' => 'UPPER TORQUE LINK',
            'units_assy' => 1,
            'paint_list' => true,
        ]);
        $second = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-240B',
            'part_number' => '2801-0304',
            'name' => 'UPPER TORQUE LINK',
            'units_assy' => 1,
            'paint_list' => true,
        ]);

        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $first->id,
            'std' => StdProcess::STD_PAINT,
        ], [
            'process' => '25',
            'qty' => 1,
        ]);
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $second->id,
            'std' => StdProcess::STD_PAINT,
        ], [
            'process' => '25',
            'qty' => 1,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.paintStd', $workorder->id));

        $response->assertOk();
        $response->assertSee('8-240A', false);
        $response->assertSee('8-240B', false);
        $response->assertDontSee('8-240A / 8-240B', false);
        $response->assertSee('2801-0301', false);
        $response->assertSee('2801-0304', false);
        $response->assertDontSee('2801-0301 / 2801-0304', false);
        $this->assertSame(1, substr_count($response->getContent(), 'UPPER TORQUE LINK'));
    }

    public function test_std_form_collapses_suffix_variants_after_eff_code_filtering(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'NDT-EFF-MERGE']);
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'eff_code' => 'L2',
        ]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => 1,
        ]);

        $first = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-240A',
            'part_number' => '2801-0301',
            'name' => 'UPPER TORQUE LINK',
            'units_assy' => 1,
            'eff_code' => 'L1, L2',
            'ndt_list' => true,
        ]);
        $second = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-240B',
            'part_number' => '2801-0304',
            'name' => 'UPPER TORQUE LINK',
            'units_assy' => 1,
            'eff_code' => 'L1, L2',
            'ndt_list' => true,
        ]);

        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $first->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1',
            'qty' => 1,
            'eff_code' => 'L1, L2',
        ]);
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $second->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1',
            'qty' => 1,
            'eff_code' => 'L1, L2',
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.ndtStd', $workorder->id));

        $response->assertOk();
        $response->assertSee('8-240A', false);
        $response->assertSee('8-240B', false);
        $response->assertSee('2801-0301', false);
        $response->assertSee('2801-0304', false);
        $this->assertSame(1, substr_count($response->getContent(), 'UPPER TORQUE LINK'));
        $response->assertSee('<strong>1</strong>', false);
    }

    public function test_workorder_std_snapshot_prefers_eff_variant_over_universal_collapsed_variant(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'eff_code' => 'R2',
        ]);
        $workorder = $this->createWorkorder(['unit_id' => $unit->id]);

        $left = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '6-190A',
            'part_number' => 'PN-LH',
            'name' => 'BRACKET',
            'units_assy' => 1,
            'eff_code' => 'L1, L2',
            'ndt_list' => true,
        ]);
        $right = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '6-190B',
            'part_number' => 'PN-RH',
            'name' => 'BRACKET',
            'units_assy' => 1,
            'eff_code' => 'R1, R2',
            'ndt_list' => true,
        ]);
        $universal = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => "6-190A\n6-190B",
            'part_number' => "PN-LH\nPN-RH",
            'name' => 'Support',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);

        foreach ([[$left, 'L1, L2'], [$right, 'R1, R2'], [$universal, null]] as [$component, $effCode]) {
            StdProcess::query()->updateOrCreate([
                'manual_id' => $manual->id,
                'component_id' => $component->id,
                'std' => StdProcess::STD_NDT,
            ], [
                'process' => '4',
                'qty' => 1,
                'eff_code' => $effCode,
            ]);
        }

        $rows = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_NDT);

        $this->assertSame(['6-190B'], array_column($rows, 'ipl_num'));
        $this->assertSame(['PN-RH'], array_column($rows, 'part_number'));
    }

    public function test_stress_form_keeps_log_card_variant_when_an_unselected_sibling_has_effectivity(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id, 'eff_code' => null]);
        $wo = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id, 'user_id' => $admin->id,
        ]);
        $parts = [];
        foreach ([['3-90', '49101-5', 'ABCDEFGH'], ['3-90A', '49101-11', null]] as [$ipl, $pn, $eff]) {
            $part = Component::create(['manual_id' => $manual->id, 'ipl_num' => $ipl, 'part_number' => $pn,
                'name' => 'Pin, Aft Trunnion', 'units_assy' => 1, 'eff_code' => $eff, 'stress_relief_list' => true]);
            StdProcess::updateOrCreate(['manual_id' => $manual->id, 'component_id' => $part->id, 'std' => StdProcess::STD_STRESS],
                ['process' => 'Stress Relief', 'qty' => 1, 'eff_code' => $eff]);
            $parts[] = $part;
        }
        $this->actingAs($admin);
        $form = route('tdrs.stressStd', $wo->id);
        $this->get($form)->assertOk()->assertSee('49101-5')->assertDontSee('49101-11');

        \App\Models\LogCard::create(['workorder_id' => $wo->id, 'component_data' => json_encode([
            ['component_id' => $parts[1]->id, 'included' => '1'],
        ])]);

        $response = $this->get($form)->assertOk()->assertSee('49101-11')->assertDontSee('49101-5');
        $rows = $response->viewData('stress_components');
        $this->assertSame([['3-90A', '49101-11', 1]], array_map(
            fn ($row) => [$row->ipl_num, $row->part_number, $row->qty], $rows
        ));
        $preview = app(\App\Services\WorkorderStdProcessItemsService::class)
            ->snapshotRowsForWorkorder($wo, StdProcess::STD_STRESS, true);
        $this->assertSame(['3-90A'], array_column($preview, 'ipl_num'));

        // The ordered alternate takes precedence over the Log Card in the same IPL family.
        Tdr::create(['workorder_id' => $wo->id, 'order_component_id' => $parts[0]->id, 'qty' => 1]);
        $this->get($form)->assertOk()->assertSee('49101-5')->assertDontSee('49101-11');
    }

    public function test_std_forms_sort_ipl_with_section_suffix_naturally(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);

        foreach ([
            '9A-300' => 'PN-SORT-300',
            '9A-30' => 'PN-SORT-030',
            '9A-290' => 'PN-SORT-290',
        ] as $ipl => $partNumber) {
            Component::query()->create([
                'manual_id' => $manual->id,
                'ipl_num' => $ipl,
                'part_number' => $partNumber,
                'name' => 'STD Part ' . $ipl,
                'units_assy' => 1,
                'ndt_list' => true,
                'cad_list' => true,
                'stress_relief_list' => true,
                'paint_list' => true,
            ]);
        }

        foreach ([
            route('tdrs.ndtStd', $workorder->id),
            route('tdrs.cadStd', $workorder->id),
            route('tdrs.stressStd', $workorder->id),
            route('tdrs.paintStd', $workorder->id),
        ] as $route) {
            $html = $this->actingAs($admin)->get($route)->assertOk()->getContent();

            $this->assertLessThan(strpos($html, 'PN-SORT-290'), strpos($html, 'PN-SORT-030'));
            $this->assertLessThan(strpos($html, 'PN-SORT-300'), strpos($html, 'PN-SORT-290'));
        }
    }

    public function test_std_qr_is_attached_to_sheet_without_table_anchor_for_screen_alignment(): void
    {
        ProjectSetting::setBoolean(ProjectSetting::PRINT_FORMS_QR_ENABLED, true);

        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'user_id' => $admin->id,
        ]);

        foreach ([
            route('tdrs.stressStd', $workorder->id),
            route('tdrs.paintStd', $workorder->id),
        ] as $route) {
            $response = $this->actingAs($admin)->get($route);

            $response->assertOk();
            $response->assertSee('data-screen-placement="page"', false);
            $response->assertSee('width: 40px;', false);
            $response->assertSee('top: 3mm;', false);
            $response->assertSee('right: 4mm;', false);
            $response->assertSee('.tdr-primary-sheet, .form-page-block, .std-sheet-container', false);
            $response->assertDontSee('anchorRect.right', false);
            $response->assertDontSee('anchorSelector', false);
            $response->assertDontSee('closestHost', false);
        }
    }

    public function test_manual_choice_group_collapses_variants_in_all_four_std_forms_without_summing_qty(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'STD-CHOICE-GROUP']);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => 1,
        ]);

        foreach ([
            ['2-10', 'PN-CHOICE-A', 'CHOICE PART A', 2],
            ['7-80', 'PN-CHOICE-B', 'CHOICE PART B', 3],
        ] as [$ipl, $partNumber, $name, $qty]) {
            Component::query()->create([
                'manual_id' => $manual->id,
                'ipl_num' => $ipl,
                'part_number' => $partNumber,
                'name' => $name,
                'units_assy' => $qty,
                // Group membership is stored in Part Groups.
                'ndt_list' => true,
                'cad_list' => true,
                'stress_relief_list' => true,
                'paint_list' => true,
            ]);
        }

        $parts = Component::where('manual_id', $manual->id)->get();
        $this->actingAs($admin)->postJson(route('manuals.part-groups.store', $manual), [
            'name' => 'STD variants', 'type' => 'alternative_pn',
            'component_ids' => $parts->pluck('id')->all(),
            'default_component_id' => $parts->first()->id,
            'applies_to' => ['prl', 'ndt', 'cad', 'stress', 'paint'],
        ])->assertOk();

        foreach ([
            route('tdrs.ndtStd', $workorder->id),
            route('tdrs.cadStd', $workorder->id),
            route('tdrs.stressStd', $workorder->id),
            route('tdrs.paintStd', $workorder->id),
        ] as $route) {
            $response = $this->actingAs($admin)->get($route);

            $response->assertOk();
            $response->assertSee("2-10\n7-80", false);
            $response->assertSee("PN-CHOICE-A\nPN-CHOICE-B", false);
            $response->assertSee("CHOICE PART A\nCHOICE PART B", false);
            $response->assertSee('Total QTY:')
                ->assertSee('<strong>3</strong>', false)
                ->assertDontSee('<strong>5</strong>', false);
        }

        $showHtml = $this->actingAs($admin)
            ->get(route('tdrs.show', $workorder->id))
            ->assertOk()
            ->getContent();
        $stdNames = ['ndt', 'cad', 'stress', 'paint'];
        foreach ($stdNames as $index => $std) {
            $segmentStart = strpos($showHtml, 'tdr-std-paper-'.$std.'-wrap');
            $this->assertNotFalse($segmentStart);
            $nextMarker = $stdNames[$index + 1] ?? null;
            $segmentEnd = $nextMarker
                ? strpos($showHtml, 'tdr-std-paper-'.$nextMarker.'-wrap', $segmentStart)
                : strpos($showHtml, 'id="tdr-prl-paper-group"', $segmentStart);
            $this->assertNotFalse($segmentEnd);
            $segment = substr($showHtml, $segmentStart, $segmentEnd - $segmentStart);
            $this->assertStringContainsString('>3</span>', $segment);
            $this->assertStringNotContainsString('>5</span>', $segment);
        }
    }

    public function test_ndt_and_cad_std_qr_have_std_label_and_use_the_sheet_as_screen_host(): void
    {
        ProjectSetting::setBoolean(ProjectSetting::PRINT_FORMS_QR_ENABLED, true);

        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'user_id' => $admin->id,
        ]);

        foreach ([
            route('tdrs.ndtStd', $workorder->id),
            route('tdrs.cadStd', $workorder->id),
        ] as $route) {
            $response = $this->actingAs($admin)->get($route);

            $response->assertOk();
            $response->assertSee(
                'system-print-qr__label">STD</span><span class="system-print-qr__code"',
                false
            );
            $response->assertSee(".split(',')", false);
            $response->assertSee('for (const selector of selectors)', false);
            $response->assertSee('if (host) return host;', false);
        }
    }

    public function test_prl_qr_is_shifted_up_on_screen_and_fixed_at_the_print_top(): void
    {
        ProjectSetting::setBoolean(ProjectSetting::PRINT_FORMS_QR_ENABLED, true);
        Necessary::query()->firstOrCreate(['name' => 'Order New']);
        Code::query()->firstOrCreate(['name' => Code::NAME_MISSING], ['code' => 'M']);

        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);

        $response = $this->actingAs($admin)->get(route('tdrs.prlForm', $workorder->id));

        $response->assertOk();
        $response->assertSee('top: -8px;', false);
        $this->assertMatchesRegularExpression(
            '/@media print\s*\{\s*\.system-print-qr\s*\{[^}]*position:\s*fixed;[^}]*top:\s*0\s*!important;/s',
            $response->getContent()
        );
    }

    public function test_paint_std_form_prints_saved_process_text_and_numeric_values(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'user_id' => $admin->id,
        ]);
        $manualId = $workorder->unit->manual_id;
        $values = ["MIL-PRF-85285, Class H\nApply finish", '1'];
        foreach ($values as $index => $value) {
            $component = Component::create([
                'manual_id' => $manualId, 'ipl_num' => '4-'.(10 + $index * 10),
                'part_number' => 'PAINT-TEXT-'.$index, 'name' => 'Paint text part',
                'units_assy' => 1, 'paint_list' => true,
            ]);
            StdProcess::updateOrCreate([
                'manual_id' => $manualId, 'component_id' => $component->id, 'std' => 'paint',
            ], ['process' => $value, 'qty' => 1]);
        }

        $response = $this->actingAs($admin)->get(route('tdrs.paintStd', $workorder->id))->assertOk();
        $rows = collect($response->viewData('paint_components'))->keyBy('part_number');
        foreach ($values as $index => $value) {
            $this->assertSame($value, $rows['PAINT-TEXT-'.$index]->process_name);
        }
        $response->assertSee('MIL-PRF-85285, Class H')->assertSee('Apply finish');
        $response->assertDontSee('No Paint process configured');
    }

    public function test_paint_std_form_uses_component_flags_not_csv_snapshot(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);

        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '4-10',
            'part_number' => 'PN-PAINT-FLAG',
            'name' => 'Paint Flag Part',
            'units_assy' => 2,
            'paint_list' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.paintStd', $workorder->id));

        $response->assertOk();
        $response->assertSee('PN-PAINT-FLAG');
        $response->assertSee('Paint Flag Part');
        $response->assertDontSee('PN-FROM-CSV');
        $response->assertDontSee('CSV Paint Part');
    }

    public function test_ndt_cad_and_stress_std_forms_use_reduced_rows_not_empty_legacy_csv(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);

        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '6-10',
            'part_number' => 'PN-NDT-REDUCED',
            'name' => 'NDT Reduced Part',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);
        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '6-20',
            'part_number' => 'PN-CAD-REDUCED',
            'name' => 'CAD Reduced Part',
            'units_assy' => 1,
            'cad_list' => true,
        ]);
        Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '6-30',
            'part_number' => 'PN-STRESS-REDUCED',
            'name' => 'Stress Reduced Part',
            'units_assy' => 1,
            'stress_relief_list' => true,
        ]);

        $this->actingAs($admin)->get(route('tdrs.ndtStd', $workorder->id))
            ->assertOk()
            ->assertSee('PN-NDT-REDUCED');
        $this->actingAs($admin)->get(route('tdrs.cadStd', $workorder->id))
            ->assertOk()
            ->assertSee('PN-CAD-REDUCED');
        $this->actingAs($admin)->get(route('tdrs.stressStd', $workorder->id))
            ->assertOk()
            ->assertSee('PN-STRESS-REDUCED');
    }

    public function test_paint_std_form_says_when_no_component_has_paint_flag(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'instruction_id' => $this->createInstruction(['use_std_processes' => true])->id,
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.paintStd', $workorder->id));

        $response->assertOk();
        $response->assertSee('No Paint components with paint_list flag');
        $response->assertDontSee('PN-FROM-CSV');

        $this->actingAs($admin)->get(route('tdrs.ndtStd', $workorder->id))
            ->assertOk()
            ->assertSee('No NDT components with ndt_list flag');
        $this->actingAs($admin)->get(route('tdrs.cadStd', $workorder->id))
            ->assertOk()
            ->assertSee('No CAD components with cad_list flag');
        $this->actingAs($admin)->get(route('tdrs.stressStd', $workorder->id))
            ->assertOk()
            ->assertSee('No Stress Relief components with stress_relief_list flag');
    }

    public function test_workorder_std_items_subtract_and_restore_tdr_order_new_qty(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder(['unit_id' => $unit->id]);
        $orderNew = Necessary::query()->firstOrCreate(['name' => 'Order New']);

        $component = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '5-10',
            'part_number' => 'PN-RESTORE',
            'name' => 'Restore Qty Part',
            'units_assy' => 2,
            'paint_list' => true,
        ]);

        $initial = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_PAINT);
        $this->assertSame(2, $initial[0]['qty']);
        $this->assertDatabaseHas('workorder_std_process_items', [
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'std_type' => StdProcess::STD_PAINT,
            'remaining_qty' => 2,
        ]);

        $tdr = Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'necessaries_id' => $orderNew->id,
            'qty' => 1,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => false,
        ]);

        $afterOrderNew = WorkorderStdProcessItem::query()
            ->where('workorder_id', $workorder->id)
            ->where('component_id', $component->id)
            ->where('std_type', StdProcess::STD_PAINT)
            ->first();

        $this->assertNotNull($afterOrderNew);
        $this->assertSame(1, $afterOrderNew->remaining_qty);
        $this->assertSame(1, $afterOrderNew->excluded_qty);

        $tdr->delete();

        $afterDelete = WorkorderStdProcessItem::query()
            ->where('workorder_id', $workorder->id)
            ->where('component_id', $component->id)
            ->where('std_type', StdProcess::STD_PAINT)
            ->first();

        $this->assertNotNull($afterDelete);
        $this->assertSame(2, $afterDelete->remaining_qty);
        $this->assertSame(0, $afterDelete->excluded_qty);
    }

    public function test_workorder_std_items_subtract_tdr_from_all_collapsed_suffix_variants(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder(['unit_id' => $unit->id]);
        $repair = Necessary::query()->firstOrCreate(['name' => 'Repair']);

        $first = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-240A',
            'part_number' => 'PN-240A',
            'name' => 'Collapsed Repair Part',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);
        $second = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-240B',
            'part_number' => 'PN-240B',
            'name' => 'Collapsed Repair Part',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);

        foreach ([$first, $second] as $component) {
            StdProcess::query()->updateOrCreate([
                'manual_id' => $manual->id,
                'component_id' => $component->id,
                'std' => StdProcess::STD_NDT,
            ], [
                'process' => '1',
                'qty' => 1,
            ]);
        }

        $initial = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_NDT);
        $this->assertSame(['8-240A', '8-240B'], array_values(array_column($initial, 'ipl_num')));

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $first->id,
            'necessaries_id' => $repair->id,
            'qty' => 1,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $rows = StdProcess::snapshotComponentsForWorkorder($workorder->fresh(), StdProcess::STD_NDT);

        $this->assertSame([], array_values(array_filter($rows, fn (array $row): bool => str_contains((string) ($row['ipl_num'] ?? ''), '8-240'))));
        $this->assertDatabaseMissing('workorder_std_process_items', [
            'workorder_id' => $workorder->id,
            'component_id' => $first->id,
            'std_type' => StdProcess::STD_NDT,
        ]);
        $this->assertDatabaseMissing('workorder_std_process_items', [
            'workorder_id' => $workorder->id,
            'component_id' => $second->id,
            'std_type' => StdProcess::STD_NDT,
        ]);
    }

    public function test_workorder_std_items_subtract_tdr_from_base_and_suffix_variants_by_ipl_only(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder(['unit_id' => $unit->id]);
        $repair = Necessary::query()->firstOrCreate(['name' => 'Repair']);

        $base = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '1-272',
            'part_number' => '170-70162-003',
            'name' => 'STAY, LOWER BASE',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);
        $suffix = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '1-272A',
            'part_number' => '170-70162-005',
            'name' => 'STAY, LOWER MOD',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);

        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $base->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1',
            'qty' => 1,
        ]);
        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $suffix->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '4',
            'qty' => 1,
        ]);

        $initial = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_NDT);
        $this->assertSame(['1-272', '1-272A'], array_values(array_column($initial, 'ipl_num')));

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $suffix->id,
            'necessaries_id' => $repair->id,
            'qty' => 1,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $rows = StdProcess::snapshotComponentsForWorkorder($workorder->fresh(), StdProcess::STD_NDT);

        $this->assertSame([], array_values(array_filter($rows, fn (array $row): bool => str_contains((string) ($row['ipl_num'] ?? ''), '1-272'))));
        $this->assertDatabaseMissing('workorder_std_process_items', [
            'workorder_id' => $workorder->id,
            'component_id' => $base->id,
            'std_type' => StdProcess::STD_NDT,
        ]);
        $this->assertDatabaseMissing('workorder_std_process_items', [
            'workorder_id' => $workorder->id,
            'component_id' => $suffix->id,
            'std_type' => StdProcess::STD_NDT,
        ]);
    }

    public function test_workorder_std_items_do_not_subtract_same_base_ipl_from_other_manual(): void
    {
        $manual = $this->createManual();
        $otherManual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder(['unit_id' => $unit->id]);
        $repair = Necessary::query()->firstOrCreate(['name' => 'Repair']);

        $currentManualComponent = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '1-272',
            'part_number' => 'CURRENT-PN',
            'name' => 'CURRENT MANUAL PART',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);
        $otherManualComponent = Component::query()->create([
            'manual_id' => $otherManual->id,
            'ipl_num' => '1-272A',
            'part_number' => 'OTHER-PN',
            'name' => 'OTHER MANUAL PART',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);

        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $currentManualComponent->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1',
            'qty' => 1,
        ]);

        $initial = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_NDT);
        $this->assertSame(['1-272'], array_values(array_column($initial, 'ipl_num')));

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $otherManualComponent->id,
            'necessaries_id' => $repair->id,
            'qty' => 1,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $rows = StdProcess::snapshotComponentsForWorkorder($workorder->fresh(), StdProcess::STD_NDT);

        $this->assertSame(['1-272'], array_values(array_column($rows, 'ipl_num')));
        $this->assertDatabaseHas('workorder_std_process_items', [
            'workorder_id' => $workorder->id,
            'component_id' => $currentManualComponent->id,
            'std_type' => StdProcess::STD_NDT,
            'remaining_qty' => 1,
        ]);
    }

    public function test_workorder_std_items_subtract_tdr_from_all_eff_filtered_collapsed_suffix_variants(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'eff_code' => 'L2',
        ]);
        $workorder = $this->createWorkorder(['unit_id' => $unit->id]);
        $repair = Necessary::query()->firstOrCreate(['name' => 'Repair']);

        $first = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '11-240A',
            'part_number' => '2801-0121',
            'name' => 'MAIN FITTING LH',
            'units_assy' => 1,
            'eff_code' => 'L1, L2',
            'ndt_list' => true,
        ]);
        $second = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '11-240B',
            'part_number' => '2801-0122',
            'name' => 'MAIN FITTING LH',
            'units_assy' => 1,
            'eff_code' => 'L1, L2',
            'ndt_list' => true,
        ]);

        foreach ([$first, $second] as $component) {
            StdProcess::query()->updateOrCreate([
                'manual_id' => $manual->id,
                'component_id' => $component->id,
                'std' => StdProcess::STD_NDT,
            ], [
                'process' => '1 / 4 / 6',
                'qty' => 1,
                'eff_code' => 'L1, L2',
            ]);
        }

        $initial = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_NDT);
        $this->assertSame(['11-240A', '11-240B'], array_values(array_column($initial, 'ipl_num')));

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $first->id,
            'necessaries_id' => $repair->id,
            'qty' => 1,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $rows = StdProcess::snapshotComponentsForWorkorder($workorder->fresh(), StdProcess::STD_NDT);

        $this->assertSame([], array_values(array_filter($rows, fn (array $row): bool => str_contains((string) ($row['ipl_num'] ?? ''), '11-240'))));
        $this->assertDatabaseMissing('workorder_std_process_items', [
            'workorder_id' => $workorder->id,
            'component_id' => $first->id,
            'std_type' => StdProcess::STD_NDT,
        ]);
        $this->assertDatabaseMissing('workorder_std_process_items', [
            'workorder_id' => $workorder->id,
            'component_id' => $second->id,
            'std_type' => StdProcess::STD_NDT,
        ]);
    }

    public function test_part_changes_invalidate_snapshot_and_rebuild_with_existing_tdr_exclusions(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder(['unit_id' => $unit->id]);
        $orderNew = Necessary::query()->firstOrCreate(['name' => 'Order New']);

        $component = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '5-15',
            'part_number' => 'PN-INVALIDATE',
            'name' => 'Before Change',
            'units_assy' => 2,
            'paint_list' => true,
        ]);

        $initial = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_PAINT);
        $this->assertSame('Before Change', $initial[0]['description']);
        $this->assertSame(2, $initial[0]['qty']);

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'necessaries_id' => $orderNew->id,
            'qty' => 1,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => false,
        ]);

        $component->update([
            'name' => 'After Change',
            'units_assy' => 3,
        ]);

        $this->assertDatabaseMissing('workorder_std_process_items', [
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
        ]);

        $rebuilt = StdProcess::snapshotComponentsForWorkorder($workorder->fresh(), StdProcess::STD_PAINT);

        $this->assertSame('After Change', $rebuilt[0]['description']);
        $this->assertSame(2, $rebuilt[0]['qty']);
        $this->assertDatabaseHas('workorder_std_process_items', [
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'std_type' => StdProcess::STD_PAINT,
            'base_qty' => 3,
            'excluded_qty' => 1,
            'remaining_qty' => 2,
        ]);
    }

    public function test_workorder_std_items_store_only_remaining_rows(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder(['unit_id' => $unit->id]);
        $repair = Necessary::query()->firstOrCreate(['name' => 'Repair']);

        $component = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '5-20',
            'part_number' => 'PN-FULLY-EXCLUDED',
            'name' => 'Fully Excluded Part',
            'units_assy' => 1,
            'cad_list' => true,
        ]);

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'necessaries_id' => $repair->id,
            'qty' => 1,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $this->assertDatabaseMissing('workorder_std_process_items', [
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'std_type' => StdProcess::STD_CAD,
        ]);
    }

    public function test_workorder_std_items_cap_std_qty_to_units_assy_before_exclusions(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder(['unit_id' => $unit->id]);
        $repair = Necessary::query()->firstOrCreate(['name' => 'Repair']);

        $component = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '5-25',
            'part_number' => 'PN-CAP-QTY',
            'name' => 'Cap Qty Part',
            'units_assy' => 1,
            'ndt_list' => true,
        ]);

        StdProcess::query()->updateOrCreate([
            'manual_id' => $manual->id,
            'component_id' => $component->id,
            'std' => StdProcess::STD_NDT,
        ], [
            'process' => '1 / 4',
            'qty' => 2,
        ]);

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'necessaries_id' => $repair->id,
            'qty' => 1,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $rows = StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_NDT);

        $this->assertSame([], array_values(array_filter($rows, fn (array $row): bool => ($row['ipl_num'] ?? '') === '5-25')));
        $this->assertDatabaseMissing('workorder_std_process_items', [
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'std_type' => StdProcess::STD_NDT,
        ]);
    }

    public function test_sp_forms_number_repeated_process_name_rows_separately(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);
        $component = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '13-180A',
            'part_number' => 'PN-DOUBLE-CHROME',
            'name' => 'Double chrome component',
            'units_assy' => 1,
        ]);
        $tdr = Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $chromePlating = ProcessName::query()->create([
            'name' => 'Chrome plating',
            'process_sheet_name' => 'CHROME',
            'form_number' => 'SP',
            'print_form' => true,
            'show_in_process_picker' => true,
        ]);

        $lastPrecedingProcessName = null;
        foreach (range(1, 5) as $sortOrder) {
            $precedingProcessName = ProcessName::query()->create([
                'name' => 'Pre-chrome process ' . $sortOrder . ' ' . uniqid(),
                'process_sheet_name' => 'PRE-CHROME',
                'form_number' => 'SP',
                'print_form' => true,
                'show_in_process_picker' => true,
            ]);

            TdrProcess::query()->create([
                'tdrs_id' => $tdr->id,
                'process_names_id' => $precedingProcessName->id,
                'processes' => [],
                'sort_order' => $sortOrder,
            ]);

            $lastPrecedingProcessName = $precedingProcessName;
        }

        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $lastPrecedingProcessName->id,
            'processes' => [],
            'sort_order' => 6,
        ]);

        foreach ([7, 8] as $sortOrder) {
            TdrProcess::query()->create([
                'tdrs_id' => $tdr->id,
                'process_names_id' => $chromePlating->id,
                'processes' => [],
                'sort_order' => $sortOrder,
            ]);
        }

        foreach (['tdrs.specProcessForm', 'tdrs.specProcessFormEmp'] as $routeName) {
            $response = $this->actingAs($admin)
                ->get(route($routeName, $workorder->id));

            $response
                ->assertOk()
                ->assertViewHas('processes', function ($rows) use ($tdr, $chromePlating): bool {
                    return $rows
                        ->where('tdrs_id', $tdr->id)
                        ->where('process_name_id', $chromePlating->id)
                        ->pluck('number_line')
                        ->values()
                        ->all() === [6, 7];
                })
                ->assertViewHas('processNames', function ($rows) use ($chromePlating): bool {
                    $chromeRows = $rows->where('id', $chromePlating->id)->values();

                    return $chromeRows->count() === 2
                        && $chromeRows->pluck('sp_occurrence_index')->all() === [0, 1];
                })
                ->assertViewHas('processNames', function ($rows) use ($lastPrecedingProcessName): bool {
                    return $rows->where('id', $lastPrecedingProcessName->id)->count() === 1;
                })
                ->assertViewHas('processes', function ($rows) use ($tdr, $lastPrecedingProcessName): bool {
                    return $rows
                        ->where('tdrs_id', $tdr->id)
                        ->where('process_name_id', $lastPrecedingProcessName->id)
                        ->pluck('number_line')
                        ->values()
                        ->all() === [5, 5];
                });

            $this->assertSame(2, substr_count(
                $response->getContent(),
                '<strong>'.e($chromePlating->name).'</strong>'
            ));
        }
    }

    public function test_sp_forms_split_detail_at_quarantine_and_show_all_repeated_non_chrome_steps(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
        ]);
        $component = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '13-200A',
            'part_number' => 'PN-SINGLE-SP-COLUMN',
            'name' => 'Single-column process component',
            'units_assy' => 1,
        ]);
        $tdr = Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'qty' => 1,
            'serial_number' => 'SN-SINGLE-COLUMN',
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $inspect = ProcessName::query()->firstOrCreate(
            ['name' => 'INSPECT'],
            [
                'process_sheet_name' => 'INSPECT',
                'form_number' => 'SP',
                'print_form' => true,
                'show_in_process_picker' => true,
            ]
        );
        $inspect->forceFill(['show_in_process_picker' => true])->save();

        $quarantine = ProcessName::query()->firstOrCreate(
            ['name' => 'Quarantine'],
            [
                'process_sheet_name' => 'QUARANTINE',
                'form_number' => 'SP',
                'print_form' => true,
                'show_in_process_picker' => true,
            ]
        );
        $quarantine->forceFill(['show_in_process_picker' => true])->save();

        $firstFiller = ProcessName::query()->create([
            'name' => 'SP filler one '.uniqid(),
            'process_sheet_name' => 'FILLER',
            'form_number' => 'SP',
            'print_form' => true,
            'show_in_process_picker' => true,
        ]);
        $secondFiller = ProcessName::query()->create([
            'name' => 'SP filler two '.uniqid(),
            'process_sheet_name' => 'FILLER',
            'form_number' => 'SP',
            'print_form' => true,
            'show_in_process_picker' => true,
        ]);
        $afterQuarantine = ProcessName::query()->create([
            'name' => 'SP after quarantine '.uniqid(),
            'process_sheet_name' => 'AFTER QUARANTINE',
            'form_number' => 'SP',
            'print_form' => true,
            'show_in_process_picker' => true,
        ]);

        foreach ([
            1 => $inspect,
            2 => $firstFiller,
            3 => $inspect,
            4 => $secondFiller,
            5 => $inspect,
            6 => $quarantine,
            7 => $afterQuarantine,
        ] as $sortOrder => $processName) {
            TdrProcess::query()->create([
                'tdrs_id' => $tdr->id,
                'process_names_id' => $processName->id,
                'processes' => [],
                'sort_order' => $sortOrder,
            ]);
        }

        foreach (['tdrs.specProcessForm', 'tdrs.specProcessFormEmp'] as $routeName) {
            $response = $this->actingAs($admin)->get(route($routeName, $workorder->id));

            $response
                ->assertOk()
                ->assertViewHas('componentChunks', function ($chunks) use ($tdr): bool {
                    $firstItem = $chunks->first()?->first();

                    return $firstItem !== null
                        && (int) $firstItem->component->id === (int) $tdr->id
                        && (int) $firstItem->columns === 2
                        && $firstItem->hasQuarantine === true
                        && (int) $firstItem->quarantineNumberLine === 6;
                });

            $html = $response->getContent();
            $this->assertSame(2, substr_count($html, 'PN-SINGLE-SP-COLUMN'));
            $this->assertSame(1, substr_count($html, '<strong>INSPECT</strong>'));
            $this->assertMatchesRegularExpression(
                '/spec-process-row-inner(?: filled-data)? spec-process-number-list">\s*1,3,5\s*<\/div>/',
                $html
            );

            $this->assertStringContainsString(
                'data-sp-process-id="'.$afterQuarantine->id.'" data-sp-slot="left" data-sp-number-lines=""',
                $html
            );
            $this->assertStringContainsString(
                'data-sp-process-id="'.$afterQuarantine->id.'" data-sp-slot="right" data-sp-number-lines="7"',
                $html
            );
        }
    }
}
