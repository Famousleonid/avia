<?php

namespace Tests\Feature;

use App\Models\Code;
use App\Models\Component;
use App\Models\ComponentAssembly;
use App\Models\Condition;
use App\Models\LogCard;
use App\Models\MachiningWorkStep;
use App\Models\ManualProcess;
use App\Models\ManualIplBranchRule;
use App\Models\ManualPartGroup;
use App\Models\Necessary;
use App\Models\Process;
use App\Models\ProcessName;
use App\Models\PrintMark;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\UserUiSetting;
use App\Models\WoBushing;
use App\Models\WoBushingLine;
use App\Models\WorkorderKitPrlCrossout;
use App\Models\WorkorderUnitInspection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class TdrsTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_admin_can_create_tdr_record_with_valid_payload(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'CMP-100',
            'units_assy' => 2,
            'name' => 'QA Component',
            'ipl_num' => '1-10',
        ]);
        $code = Code::query()->firstOrCreate(
            ['name' => 'Repairable'],
            ['code' => 'R']
        );
        $necessary = Necessary::query()->firstOrCreate([
            'name' => 'Repair',
        ]);

        $response = $this->actingAs($admin)->post(route('tdrs.store'), [
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'SN-TDR',
            'assy_serial_number' => 'ASSY-TDR',
            'codes_id' => $code->id,
            'conditions_id' => null,
            'necessaries_id' => $necessary->id,
            'qty' => 2,
            'description' => 'Created TDR',
            'order_component_id' => null,
        ]);

        $response->assertRedirect(route('tdrs.show', ['id' => $workorder->id]));
        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('tdrs', [
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'codes_id' => $code->id,
            'necessaries_id' => $necessary->id,
            'serial_number' => 'SN-TDR',
            'qty' => 2,
        ]);
    }

    public function test_switching_tdr_to_order_new_removes_repair_process_records(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id, 'new_parts' => false]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'CLEANUP-ORDER-NEW',
            'name' => 'Cleanup Order New Component',
            'ipl_num' => '1-15',
        ]);
        $code = Code::query()->firstOrCreate(['name' => 'Damaged'], ['code' => 'DMG']);
        $repair = Necessary::query()->firstOrCreate(['name' => 'Repair']);
        $orderNew = Necessary::query()->firstOrCreate(['name' => 'Order New']);
        $tdr = Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'codes_id' => $code->id,
            'necessaries_id' => $repair->id,
            'qty' => 1,
            'use_process_forms' => true,
        ]);
        $tdrProcess = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'processes' => [],
            'description' => 'Repair-only process',
        ]);
        $workStep = MachiningWorkStep::query()->create([
            'tdr_process_id' => $tdrProcess->id,
            'step_index' => 1,
            'description' => 'Repair-only machining step',
        ]);

        $this->actingAs($admin)
            ->putJson(route('tdrs.update', $tdr->id), [
                'workorder_id' => $workorder->id,
                'codes_id' => $code->id,
                'necessaries_id' => $orderNew->id,
                'qty' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $tdr->refresh();
        $this->assertSame($orderNew->id, $tdr->necessaries_id);
        $this->assertSame(Tdr::TYPE_ORDER_NEW, $tdr->tdr_type);
        $this->assertSame($component->id, $tdr->order_component_id);
        $this->assertFalse($tdr->use_process_forms);
        $this->assertTrue((bool) $workorder->refresh()->new_parts);
        $this->assertDatabaseMissing('tdr_processes', ['id' => $tdrProcess->id]);
        $this->assertDatabaseMissing('machining_work_steps', ['id' => $workStep->id]);
    }

    public function test_empty_assemblies_are_not_created_or_returned_to_tdr_picker(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder(['user_id' => $admin->id, 'unit_id' => $unit->id]);

        $createResponse = $this->actingAs($admin)->postJson(route('components.store'), [
            'manual_id' => $manual->id,
            'part_number' => 'NO-EMPTY-ASSY',
            'name' => 'No Empty Assembly',
            'ipl_num' => '2-10',
            'units_assy' => '2',
            'assemblies' => [[
                'assy_part_number' => '',
                'assy_ipl_num' => '',
                'units_assy' => '2',
                'notes' => 'Units and notes alone are not an assembly',
            ]],
        ]);

        $createResponse->assertOk()->assertJsonPath('success', true);
        $componentId = (int) $createResponse->json('component_id');
        $this->assertDatabaseMissing('component_assemblies', [
            'component_id' => $componentId,
            'deleted_at' => null,
        ]);

        ComponentAssembly::query()->create([
            'component_id' => $componentId,
            'assy_part_number' => '   ',
            'assy_ipl_num' => null,
            'units_assy' => '3',
            'sort_order' => 0,
        ]);
        $visibleAssembly = ComponentAssembly::query()->create([
            'component_id' => $componentId,
            'assy_part_number' => 'ASSY-VISIBLE',
            'assy_ipl_num' => null,
            'units_assy' => '1',
            'sort_order' => 1,
        ]);

        $pickerResponse = $this->actingAs($admin)->getJson(route('api.get-components-by-manual', [
            'manual_id' => $manual->id,
            'workorder_id' => $workorder->id,
        ]));

        $pickerResponse->assertOk();
        $component = collect($pickerResponse->json('components'))->firstWhere('id', $componentId);
        $this->assertNotNull($component);
        $this->assertSame([$visibleAssembly->id], collect($component['assemblies'])->pluck('id')->all());
    }

    public function test_ordered_parts_badges_modal_and_prl_ignore_orphan_order_new_rows(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder(['user_id' => $admin->id, 'unit_id' => $unit->id]);
        $damage = Code::query()->firstOrCreate(['name' => 'Damage'], ['code' => 'DMG']);
        Code::query()->firstOrCreate(['name' => Code::NAME_MISSING], ['code' => 'M']);
        $orderNew = Necessary::query()->firstOrCreate(['name' => 'Order New']);

        foreach (range(1, 4) as $index) {
            $component = Component::query()->create([
                'manual_id' => $manual->id,
                'ipl_num' => '3-'.($index * 10),
                'part_number' => 'ORDERED-'.$index,
                'name' => 'Ordered Part '.$index,
            ]);

            Tdr::query()->create([
                'tdr_type' => Tdr::TYPE_ORDER_NEW,
                'workorder_id' => $workorder->id,
                'component_id' => $component->id,
                'order_component_id' => $component->id,
                'codes_id' => $damage->id,
                'necessaries_id' => $orderNew->id,
                'qty' => 1,
                'use_process_forms' => false,
            ]);
        }

        $orphanComponent = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '3-90',
            'part_number' => 'ORPHAN-NOT-ORDERED',
            'name' => 'Orphan Order New Row',
        ]);
        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'workorder_id' => $workorder->id,
            'component_id' => $orphanComponent->id,
            'order_component_id' => null,
            'codes_id' => $damage->id,
            'necessaries_id' => $orderNew->id,
            'qty' => 1,
            'use_process_forms' => false,
        ]);

        $showResponse = $this->actingAs($admin)->get(route('tdrs.show', $workorder->id));

        $showResponse->assertOk();
        $this->assertSame(4, (int) $showResponse->viewData('orderedPartsCount'));
        $this->assertCount(4, $showResponse->viewData('ordersPartsNew'));
        $this->assertCount(4, $showResponse->viewData('prl_parts'));

        $prlResponse = $this->actingAs($admin)->get(route('tdrs.prlForm', $workorder->id));

        $prlResponse->assertOk();
        $this->assertCount(4, $prlResponse->viewData('ordersParts'));
        $prlResponse->assertSee('ORDERED-1');
        $prlResponse->assertDontSee('ORPHAN-NOT-ORDERED');
    }

    public function test_missing_part_with_component_only_appears_in_prl_and_enables_live_paper_refresh(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder(['user_id' => $admin->id, 'unit_id' => $unit->id]);
        $missing = Code::query()->firstOrCreate(['name' => Code::NAME_MISSING], ['code' => 'M']);
        $orderNew = Necessary::query()->firstOrCreate(['name' => 'Order New']);
        $component = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '4-120',
            'part_number' => 'MISSING-PRL-120',
            'name' => 'Missing PRL Part',
        ]);

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_ORDER_NEW,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'order_component_id' => null,
            'codes_id' => $missing->id,
            'necessaries_id' => $orderNew->id,
            'qty' => 2,
            'use_tdr' => false,
            'use_process_forms' => false,
        ]);

        $showResponse = $this->actingAs($admin)->get(route('tdrs.show', $workorder->id));

        $showResponse->assertOk();
        $this->assertCount(1, $showResponse->viewData('missingParts'));
        $this->assertSame(2, (int) $showResponse->viewData('missingPartsCount'));
        $this->assertCount(0, $showResponse->viewData('ordersPartsNew'));
        $this->assertCount(1, $showResponse->viewData('prl_parts'));
        $this->assertSame(2, (int) $showResponse->viewData('prlPartsCount'));
        $showResponse->assertSee('id="tdr-prl-paper-group"', false);
        $showResponse->assertSee(route('tdrs.prlForm', ['id' => $workorder->id]), false);
        $this->assertStringContainsString('window.refreshTdrPrlPaperButtons = function()', $this->tdrScript($showResponse, 'page-actions.js'));
        $this->assertStringContainsString('window.syncTdrPrlPaperGroupFromDocument(doc);', $this->tdrScript($showResponse, 'inline-inspection.js'));

        $prlResponse = $this->actingAs($admin)->get(route('tdrs.prlForm', ['id' => $workorder->id]));

        $prlResponse->assertOk();
        $this->assertCount(1, $prlResponse->viewData('ordersParts'));
        $prlResponse->assertSee('MISSING-PRL-120');
    }

    public function test_manufacture_pair_roles_cannot_be_changed_and_deleting_either_row_deletes_both(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'MFG-PAIR-' . uniqid(),
            'name' => 'Manufacture pair component',
            'ipl_num' => '1-685RB',
        ]);
        $manufactureCode = Code::query()->firstOrCreate(['name' => 'Manufacture'], ['code' => 'MFG']);
        $orderNew = Necessary::query()->firstOrCreate(['name' => 'Order New']);
        $repair = Necessary::query()->firstOrCreate(['name' => 'Repair']);
        $pairId = (string) \Illuminate\Support\Str::uuid();

        $orderRow = Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_MANUFACTURE_ORDER,
            'manufacture_pair_id' => $pairId,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'order_component_id' => $component->id,
            'codes_id' => $manufactureCode->id,
            'necessaries_id' => $orderNew->id,
            'qty' => 2,
            'use_tdr' => true,
            'use_process_forms' => false,
        ]);
        $repairRow = Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_MANUFACTURE_REPAIR,
            'manufacture_pair_id' => $pairId,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'codes_id' => $manufactureCode->id,
            'necessaries_id' => $repair->id,
            'qty' => 2,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $this->actingAs($admin)
            ->putJson(route('tdrs.update', $repairRow->id), [
                'workorder_id' => $workorder->id,
                'codes_id' => $manufactureCode->id,
                'necessaries_id' => $orderNew->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('necessaries_id');

        $this->actingAs($admin)
            ->delete(route('tdrs.destroy', $orderRow->id))
            ->assertRedirect(route('tdrs.show', ['id' => $workorder->id]));

        $this->assertDatabaseMissing('tdrs', ['id' => $orderRow->id]);
        $this->assertDatabaseMissing('tdrs', ['id' => $repairRow->id]);
    }

    public function test_tdr_process_store_rejects_catalog_process_without_process_name(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
        ]);
        $processName = ProcessName::query()->create([
            'name' => 'Guard Store Process ' . uniqid(),
            'process_sheet_name' => 'TEST',
            'form_number' => '000',
        ]);
        $orphanCatalogProcess = Process::query()->create([
            'process_names_id' => null,
            'process' => 'Orphan catalog process',
        ]);

        $response = $this->actingAs($admin)->postJson(route('tdr-processes.store'), [
            'tdrs_id' => $tdr->id,
            'processes' => [[
                'process_names_id' => $processName->id,
                'processes' => [$orphanCatalogProcess->id],
            ]],
        ]);

        $response
            ->assertStatus(422)
            ->assertJsonPath('error', 'Selected process specification is missing a process name.');

        $this->assertDatabaseMissing('tdr_processes', [
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
        ]);
    }

    public function test_explicit_ec_stays_standalone_when_machining_ec_is_added_later(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
        ]);
        $tdr->forceFill(['standalone_ec_workflow' => false])->save();
        $ecName = ProcessName::query()->firstOrCreate(
            ['name' => 'EC'],
            ['process_sheet_name' => 'EC', 'form_number' => 'EC']
        );
        $machiningEcName = ProcessName::query()->firstOrCreate(
            ['name' => 'Machining (EC)'],
            ['process_sheet_name' => 'MACHINING', 'form_number' => '018']
        );
        $explicitEcSpecification = Process::query()->create([
            'process_names_id' => $ecName->id,
            'process' => 'Explicit EC specification ' . uniqid(),
        ]);
        $machiningEcSpecification = Process::query()->create([
            'process_names_id' => $machiningEcName->id,
            'process' => 'Machining EC specification ' . uniqid(),
        ]);

        $this->actingAs($admin)->postJson(route('tdr-processes.store'), [
            'tdrs_id' => $tdr->id,
            'processes' => [[
                'process_names_id' => $ecName->id,
                'processes' => [$explicitEcSpecification->id],
            ]],
        ])->assertOk();

        $explicitEcRow = TdrProcess::query()
            ->where('tdrs_id', $tdr->id)
            ->where('process_names_id', $ecName->id)
            ->firstOrFail();
        $this->assertTrue($explicitEcRow->standalone_ec_only);

        $this->actingAs($admin)->postJson(route('tdr-processes.store'), [
            'tdrs_id' => $tdr->id,
            'processes' => [[
                'process_names_id' => $machiningEcName->id,
                'processes' => [$machiningEcSpecification->id],
            ]],
        ])->assertOk();

        $ecRows = TdrProcess::query()
            ->where('tdrs_id', $tdr->id)
            ->where('process_names_id', $ecName->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $ecRows);
        $this->assertTrue($ecRows->contains(fn (TdrProcess $row): bool =>
            $row->standalone_ec_only
            && TdrProcess::normalizeStoredProcessIds($row->processes) === [$explicitEcSpecification->id]
        ));
        $this->assertTrue($ecRows->contains(fn (TdrProcess $row): bool =>
            ! $row->standalone_ec_only
            && TdrProcess::normalizeStoredProcessIds($row->processes) === [$machiningEcSpecification->id]
        ));
    }

    public function test_legacy_explicit_ec_rows_are_backfilled_as_standalone(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
        ]);
        $ecName = ProcessName::query()->firstOrCreate(
            ['name' => 'EC'],
            ['process_sheet_name' => 'EC', 'form_number' => 'EC']
        );
        $explicitEcSpecification = Process::query()->create([
            'process_names_id' => $ecName->id,
            'process' => 'Legacy EC specification ' . uniqid(),
        ]);
        $legacyRow = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $ecName->id,
            'processes' => json_encode([$explicitEcSpecification->id]),
            'standalone_ec_only' => false,
        ]);
        $machiningEcName = ProcessName::query()->firstOrCreate(
            ['name' => 'Machining (EC)'],
            ['process_sheet_name' => 'MACHINING', 'form_number' => '018']
        );
        $machiningEcSpecification = Process::query()->create([
            'process_names_id' => $machiningEcName->id,
            'process' => 'Legacy companion specification ' . uniqid(),
        ]);
        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $machiningEcName->id,
            'processes' => [$machiningEcSpecification->id],
            'ec' => true,
        ]);
        $companionRow = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $ecName->id,
            'processes' => [$machiningEcSpecification->id],
            'standalone_ec_only' => false,
        ]);

        $migration = require database_path('migrations/2026_08_17_150000_backfill_legacy_standalone_ec_processes.php');
        $migration->up();

        $this->assertTrue($legacyRow->fresh()->standalone_ec_only);
        $this->assertFalse($companionRow->fresh()->standalone_ec_only);

        $body = $this->actingAs($admin)->get(route('tdr-processes.processesBody', ['tdrId' => $tdr->id]));
        $body->assertOk();
        $body->assertSee(
            'class="btn btn-outline-danger btn-sm ajax-delete-process" data-tdr-process-id="'.$legacyRow->id.'"',
            false
        );

        $this->actingAs($admin)->deleteJson(
            route('tdr-processes.destroy', ['tdr_process' => $legacyRow->id]),
            ['tdrId' => $tdr->id]
        )->assertOk();

        $this->assertDatabaseMissing('tdr_processes', ['id' => $legacyRow->id]);
        $this->assertDatabaseHas('tdr_processes', [
            'id' => $companionRow->id,
            'standalone_ec_only' => false,
        ]);
    }

    public function test_tdr_process_store_copies_fig_and_zone_requirements_from_manual_process(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'REQ-CMP-' . uniqid(),
            'name' => 'Requirement Component',
            'ipl_num' => '1-10',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
        ]);
        $processName = ProcessName::query()->create([
            'name' => 'Requirement Process ' . uniqid(),
            'process_sheet_name' => 'TEST',
            'form_number' => '000',
        ]);
        $catalogProcess = Process::query()->create([
            'process_names_id' => $processName->id,
            'process' => 'Requirement specification',
        ]);
        ManualProcess::query()->create([
            'manual_id' => $component->manual_id,
            'processes_id' => $catalogProcess->id,
            'requires_fig' => true,
            'requires_zone' => true,
        ]);

        $payload = [
            'tdrs_id' => $tdr->id,
            'processes' => [[
                'process_names_id' => $processName->id,
                'processes' => [$catalogProcess->id],
                'description' => 'FIG. 6010',
            ]],
        ];

        $this->actingAs($admin)->postJson(route('tdr-processes.store'), $payload)
            ->assertStatus(422)
            ->assertJsonPath('incomplete_requirements.0.missing.0', 'ZONE');

        $response = $this->actingAs($admin)->postJson(route('tdr-processes.store'), $payload + [
            'confirm_incomplete_requirements' => true,
        ]);

        $response->assertOk();
        $tdrProcess = TdrProcess::query()->where('tdrs_id', $tdr->id)->firstOrFail();
        $this->assertTrue($tdrProcess->requires_fig);
        $this->assertTrue($tdrProcess->requires_zone);
        $this->assertSame(['ZONE'], $tdrProcess->missingDescriptionRequirements());
    }

    public function test_tdr_process_update_rejects_catalog_process_without_process_name(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
        ]);
        $processName = ProcessName::query()->create([
            'name' => 'Guard Update Process ' . uniqid(),
            'process_sheet_name' => 'TEST',
            'form_number' => '000',
        ]);
        $validCatalogProcess = Process::query()->create([
            'process_names_id' => $processName->id,
            'process' => 'Valid catalog process',
        ]);
        $orphanCatalogProcess = Process::query()->create([
            'process_names_id' => null,
            'process' => 'Orphan catalog process',
        ]);
        $tdrProcess = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'processes' => [$validCatalogProcess->id],
        ]);

        $response = $this->actingAs($admin)->patchJson(route('tdr-processes.update', $tdrProcess), [
            'tdrs_id' => $tdr->id,
            'processes' => [[
                'process_names_id' => $processName->id,
                'process' => [$orphanCatalogProcess->id],
            ]],
        ]);

        $response
            ->assertStatus(422)
            ->assertJsonValidationErrors('processes');

        $tdrProcess->refresh();
        $this->assertSame([$validCatalogProcess->id], TdrProcess::normalizeStoredProcessIds($tdrProcess->processes));
    }

    public function test_store_from_inspection_redirects_with_standard_errors_when_part_ipl_already_exists(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'user_id' => $admin->id,
            'unit_id' => $unit->id,
        ]);
        $this->createComponent($manual, [
            'ipl_num' => '8-888',
            'part_number' => 'PN-EXIST',
            'name' => 'Existing Part',
        ]);

        $sourceUrl = route('tdrs.show', ['id' => $workorder->id]);

        $response = $this->actingAs($admin)
            ->from($sourceUrl)
            ->post(route('components.storeFromInspection'), [
                'name' => 'Duplicate Part',
                'manual_id' => $manual->id,
                'part_number' => 'PN-DUP',
                'ipl_num' => '8-888',
                'current_wo' => $workorder->id,
                'redirect' => $sourceUrl,
            ]);

        $response->assertRedirect($sourceUrl);
        $response->assertSessionHasErrors(['ipl_num']);
        $this->assertSame(
            1,
            Component::query()
                ->where('manual_id', $manual->id)
                ->where('ipl_num', '8-888')
                ->count()
        );
    }

    public function test_tdr_order_component_picker_marks_np_parts_and_store_rejects_them_for_missing_and_order_new(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'user_id' => $admin->id,
            'unit_id' => $unit->id,
        ]);
        $inspectedComponent = Component::query()->create([
            'manual_id' => $manual->id,
            'part_number' => 'TDR-INSP',
            'name' => 'Inspected Component',
            'ipl_num' => '1-10',
        ]);
        $npComponent = Component::query()->create([
            'manual_id' => $manual->id,
            'part_number' => 'TDR-NP',
            'name' => 'NP Component',
            'ipl_num' => '1-20',
            'np' => true,
        ]);
        $missingCode = Code::query()->firstOrCreate(['name' => 'Missing'], ['code' => 'M']);
        $repairCode = Code::query()->firstOrCreate(['name' => 'Repairable'], ['code' => 'R']);
        $orderNew = Necessary::query()->firstOrCreate(['name' => 'Order New']);
        Condition::query()->firstOrCreate([
            'name' => 'PARTS MISSING UPON ARRIVAL AS INDICATED ON PARTS LIST',
        ], [
            'unit' => false,
        ]);

        $componentsResponse = $this->actingAs($admin)->get(route('api.get-components-by-manual', [
            'manual_id' => $manual->id,
            'workorder_id' => $workorder->id,
            'exclude_kits' => 1,
        ]));

        $componentsResponse->assertOk();
        $npPayload = collect($componentsResponse->json('components'))
            ->firstWhere('id', $npComponent->id);
        $this->assertSame(true, $npPayload['np'] ?? null);

        $showResponse = $this->actingAs($admin)->get(route('tdrs.show', $workorder->id));
        $showResponse->assertOk();
        $this->assertStringContainsString('data-np="1"', $showResponse->getContent());

        $missingResponse = $this->actingAs($admin)->post(route('tdrs.store'), [
            'workorder_id' => $workorder->id,
            'component_id' => $inspectedComponent->id,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'codes_id' => $missingCode->id,
            'necessaries_id' => $orderNew->id,
            'qty' => 1,
            'description' => 'Missing NP order attempt',
            'order_component_id' => $npComponent->id,
        ]);
        $missingResponse->assertSessionHasErrors('order_component_id');

        $orderNewResponse = $this->actingAs($admin)->post(route('tdrs.store'), [
            'workorder_id' => $workorder->id,
            'component_id' => $inspectedComponent->id,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'codes_id' => $repairCode->id,
            'necessaries_id' => $orderNew->id,
            'qty' => 1,
            'description' => 'Order New NP order attempt',
            'order_component_id' => $npComponent->id,
        ]);
        $orderNewResponse->assertSessionHasErrors('order_component_id');

        $this->assertDatabaseMissing('tdrs', [
            'workorder_id' => $workorder->id,
            'order_component_id' => $npComponent->id,
        ]);
    }

    public function test_update_part_field_updates_po_num(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $component = Component::create(['manual_id' => $workorder->unit->manual_id, 'part_number' => 'PO-PART', 'ipl_num' => '1-10', 'name' => 'Ordered part']);
        $tdr = Tdr::query()->create([
            'component_id' => $component->id, 'order_component_id' => $component->id,
            'necessaries_id' => Necessary::firstOrCreate(['name' => 'Order New'])->id,
            'workorder_id' => $workorder->id,
            'serial_number' => 'SN-1',
            'qty' => 1,
        ]);

        $response = $this->actingAs($admin)->post(route('tdrs.updatePartField', $tdr->id), [
            'field' => 'po_num',
            'value' => 'PO-999',
        ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);

        $tdr->refresh();
        $this->assertSame('PO-999', $tdr->po_num);
    }

    public function test_admin_role_can_replace_tdr_component_without_system_admin_flag(): void
    {
        $roleOnlyAdmin = $this->createUserWithRole('Admin', ['is_admin' => false]);
        $workorder = $this->createWorkorder(['user_id' => $roleOnlyAdmin->id]);
        $firstComponent = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'PN-OLD',
            'name' => 'Old Component',
            'ipl_num' => '1-10',
        ]);
        $secondComponent = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'PN-NEW',
            'name' => 'New Component',
            'ipl_num' => '1-20',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $firstComponent->id,
            'serial_number' => 'SN-OLD',
            'description' => 'Before',
            'qty' => 1,
        ]);

        $formResponse = $this->actingAs($roleOnlyAdmin)->get(route('tdrs.editForm', $tdr->id));

        $formResponse->assertOk();
        $formResponse->assertSee('name="component_id"', false);
        $formResponse->assertSee('PN-NEW');

        $response = $this->actingAs($roleOnlyAdmin)->put(route('tdrs.update', $tdr->id), [
            'workorder_id' => $workorder->id,
            'component_id' => $secondComponent->id,
            'serial_number' => 'SN-NEW',
            'description' => 'After',
        ]);

        $response->assertRedirect(route('tdrs.show', ['id' => $workorder->id]));

        $tdr->refresh();
        $this->assertSame($secondComponent->id, $tdr->component_id);
        $this->assertSame('SN-NEW', $tdr->serial_number);
        $this->assertSame('After', $tdr->description);
    }

    public function test_non_admin_role_cannot_replace_tdr_component_from_edit(): void
    {
        $manager = $this->createUserWithRole('Manager', ['is_admin' => false]);
        $workorder = $this->createWorkorder(['user_id' => $manager->id]);
        $firstComponent = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'PN-OLD-SYS',
            'name' => 'Old System Component',
            'ipl_num' => '2-10',
        ]);
        $secondComponent = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'PN-NEW-SYS',
            'name' => 'New System Component',
            'ipl_num' => '2-20',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $firstComponent->id,
            'serial_number' => 'SN-SYS-OLD',
            'description' => 'Before',
            'qty' => 1,
        ]);

        $formResponse = $this->actingAs($manager)->get(route('tdrs.editForm', $tdr->id));

        $formResponse->assertOk();
        $formResponse->assertDontSee('name="component_id"', false);

        $response = $this->actingAs($manager)->put(route('tdrs.update', $tdr->id), [
            'workorder_id' => $workorder->id,
            'component_id' => $secondComponent->id,
            'serial_number' => 'SN-SYS-NEW',
            'description' => 'After',
        ]);

        $response->assertRedirect(route('tdrs.show', ['id' => $workorder->id]));

        $tdr->refresh();
        $this->assertSame($firstComponent->id, $tdr->component_id);
        $this->assertSame('SN-SYS-NEW', $tdr->serial_number);
        $this->assertSame('After', $tdr->description);
    }

    public function test_get_components_by_manual_filters_parts_by_workorder_unit_ipl_branch_rule(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'part_number' => '2802A0000-03',
        ]);
        $workorder = $this->createWorkorder([
            'user_id' => $admin->id,
            'unit_id' => $unit->id,
        ]);

        ManualIplBranchRule::query()->create([
            'manual_id' => $manual->id,
            'is_default' => true,
            'unit_match_value' => null,
            'include_prefix' => '9A-',
            'exclude_prefix' => '9-',
        ]);

        $hiddenComponent = Component::query()->create([
            'manual_id' => $manual->id,
            'part_number' => 'PN-9',
            'name' => 'Hidden 9 dash part',
            'ipl_num' => '9-70',
        ]);
        $visibleNineAComponent = Component::query()->create([
            'manual_id' => $manual->id,
            'part_number' => 'PN-9A',
            'name' => 'Visible 9A part',
            'ipl_num' => '9A-70',
        ]);
        $visibleOtherComponent = Component::query()->create([
            'manual_id' => $manual->id,
            'part_number' => 'PN-10',
            'name' => 'Visible other part',
            'ipl_num' => '10-70',
        ]);

        $response = $this->actingAs($admin)->getJson(route('api.get-components-by-manual', [
            'manual_id' => $manual->id,
            'workorder_id' => $workorder->id,
        ]));

        $response->assertOk();

        $componentIds = collect($response->json('components'))->pluck('id')->all();

        $this->assertNotContains($hiddenComponent->id, $componentIds);
        $this->assertContains($visibleNineAComponent->id, $componentIds);
        $this->assertContains($visibleOtherComponent->id, $componentIds);
    }

    public function test_get_components_by_manual_filters_eff_mismatches_but_keeps_no_eff_parts_and_assemblies(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'eff_code' => 'R2',
        ]);
        $workorder = $this->createWorkorder([
            'user_id' => $admin->id,
            'unit_id' => $unit->id,
        ]);

        $left = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '6-190A',
            'part_number' => 'PN-LH',
            'name' => 'Eff Left Part',
            'eff_code' => 'L1, L2',
        ]);
        $right = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '6-190B',
            'part_number' => 'PN-RH',
            'name' => 'Eff Right Part',
            'eff_code' => 'R1, R2',
        ]);
        $universalSameBase = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => "6-190A\n6-190B",
            'part_number' => "PN-LH\nPN-RH",
            'name' => 'Universal Same Base',
        ]);
        $noEffA = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-240A',
            'part_number' => 'PN-240A',
            'name' => 'No Eff Letter Part',
        ]);
        $noEffB = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '8-240B',
            'part_number' => 'PN-240B',
            'name' => 'No Eff Letter Part',
        ]);

        $assembly = ComponentAssembly::query()->create([
            'component_id' => $noEffA->id,
            'assy_part_number' => 'ASSY-240A',
            'assy_ipl_num' => '8-240A-ASSY',
            'units_assy' => '1',
            'sort_order' => 1,
        ]);

        $response = $this->actingAs($admin)->getJson(route('api.get-components-by-manual', [
            'manual_id' => $manual->id,
            'workorder_id' => $workorder->id,
        ]));

        $response->assertOk();

        $components = collect($response->json('components'));
        $componentIds = $components->pluck('id')->all();

        $this->assertNotContains($left->id, $componentIds);
        $this->assertContains($right->id, $componentIds);
        $this->assertContains($universalSameBase->id, $componentIds);
        $this->assertContains($noEffA->id, $componentIds);
        $this->assertContains($noEffB->id, $componentIds);

        $noEffAResponse = $components->firstWhere('id', $noEffA->id);
        $this->assertSame($assembly->id, $noEffAResponse['assemblies'][0]['id'] ?? null);
        $this->assertSame('ASSY-240A', $noEffAResponse['assemblies'][0]['assy_part_number'] ?? null);
    }

    public function test_get_components_by_manual_keeps_no_eff_letter_variant_when_base_ipl_has_eff_code(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'eff_code' => 'ACE',
        ]);
        $workorder = $this->createWorkorder([
            'user_id' => $admin->id,
            'unit_id' => $unit->id,
        ]);

        $effBase = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '2-2160',
            'part_number' => '55201-101',
            'name' => 'Eff coded outer cylinder',
            'eff_code' => 'ACE',
        ]);
        $letterVariant = Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => '2-2160A',
            'part_number' => '55201-102',
            'name' => 'No eff letter outer cylinder',
        ]);

        $response = $this->actingAs($admin)->getJson(route('api.get-components-by-manual', [
            'manual_id' => $manual->id,
            'workorder_id' => $workorder->id,
        ]));

        $response->assertOk();

        $componentIds = collect($response->json('components'))->pluck('id')->all();

        $this->assertContains($effBase->id, $componentIds);
        $this->assertContains($letterVariant->id, $componentIds);
    }

    public function test_tdr_add_part_component_lists_sort_by_ipl_rule(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'user_id' => $admin->id,
            'unit_id' => $unit->id,
        ]);

        foreach (['10-10', '2-10', '1-20A', '11-10', '1-20', '1-10'] as $ipl) {
            Component::query()->create([
                'manual_id' => $manual->id,
                'ipl_num' => $ipl,
                'part_number' => 'PN-'.$ipl,
                'name' => 'Part '.$ipl,
            ]);
        }

        $expectedOrder = ['1-10', '1-20', '1-20A', '2-10', '10-10', '11-10'];

        $apiResponse = $this->actingAs($admin)->getJson(route('api.get-components-by-manual', [
            'manual_id' => $manual->id,
            'workorder_id' => $workorder->id,
        ]));

        $apiResponse->assertOk();
        $this->assertSame($expectedOrder, collect($apiResponse->json('components'))->pluck('ipl_num')->all());

        $showResponse = $this->actingAs($admin)->get(route('tdrs.show', $workorder->id));
        $showResponse->assertOk();

        $content = $showResponse->getContent();
        $inlineSelect = $this->htmlBetween($content, 'id="tdr_inline_component_id"', '</select>');
        $inspection = $this->get(route('tdrs.inspection.component', $workorder->id))->assertOk();
        $modalSelect = $this->htmlBetween($inspection->getContent(), 'id="i_component_id"', '</select>');

        foreach ([$inlineSelect, $modalSelect] as $selectHtml) {
            $previousPosition = -1;
            foreach ($expectedOrder as $ipl) {
                $position = strpos($selectHtml, 'data-ipl="'.$ipl.'"');
                $this->assertNotFalse($position, "IPL [{$ipl}] was not rendered in the add-part select.");
                $this->assertGreaterThan($previousPosition, $position, "IPL [{$ipl}] is not in IPL sort order.");
                $previousPosition = $position;
            }
        }
    }

    public function test_show_missing_and_ordered_parts_modals_sort_by_ipl_rule(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'user_id' => $admin->id,
            'unit_id' => $unit->id,
            'part_missing' => true,
        ]);
        $missingCode = Code::query()->firstOrCreate(['name' => 'Missing'], ['code' => 'M']);
        $repairCode = Code::query()->firstOrCreate(['name' => 'Repair'], ['code' => 'R']);
        $orderNew = Necessary::query()->firstOrCreate(['name' => 'Order New']);
        $missingCondition = Condition::query()->firstOrCreate([
            'name' => 'PARTS MISSING UPON ARRIVAL AS INDICATED ON PARTS LIST',
        ], [
            'unit' => false,
        ]);

        $components = [];
        foreach (['6-500', '6-490', '6-840', '6-830'] as $ipl) {
            $components[$ipl] = Component::query()->create([
                'manual_id' => $manual->id,
                'ipl_num' => $ipl,
                'part_number' => 'PN-'.$ipl,
                'name' => 'Part '.$ipl,
            ]);
        }

        foreach (['6-500', '6-490', '6-840', '6-830'] as $ipl) {
            Tdr::query()->create([
                'workorder_id' => $workorder->id,
                'component_id' => $components[$ipl]->id,
                'codes_id' => $missingCode->id,
                'conditions_id' => $missingCondition->id,
                'qty' => 1,
                'use_tdr' => true,
                'use_process_forms' => false,
            ]);
        }
        $components['6-500']->delete();

        foreach (['6-840', '6-500', '6-830', '6-490'] as $ipl) {
            Tdr::query()->create([
                'tdr_type' => Tdr::TYPE_ORDER_NEW,
                'workorder_id' => $workorder->id,
                'component_id' => $components[$ipl]->id,
                'order_component_id' => $components[$ipl]->id,
                'codes_id' => $repairCode->id,
                'necessaries_id' => $orderNew->id,
                'qty' => 1,
                'use_tdr' => true,
                'use_process_forms' => false,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('tdrs.show', $workorder->id));

        $response->assertOk();
        $content = $response->getContent();
        $missingModal = $this->htmlBetween($content, 'id="missingModal'.$workorder->number.'"', 'id="orderModal'.$workorder->number.'"');
        $orderedModal = $this->htmlBetween($content, 'id="orderModal'.$workorder->number.'"', 'id="pdfModal"');

        $this->assertStringContainsString('6-490', $missingModal);
        $this->assertStringContainsString('PN-6-500', $missingModal);
        $this->assertLessThan(strpos($missingModal, '6-500'), strpos($missingModal, '6-490'));
        $this->assertLessThan(strpos($missingModal, '6-830'), strpos($missingModal, '6-500'));
        $this->assertLessThan(strpos($missingModal, '6-840'), strpos($missingModal, '6-830'));

        $this->assertStringContainsString('6-490', $orderedModal);
        $this->assertLessThan(strpos($orderedModal, '6-500'), strpos($orderedModal, '6-490'));
        $this->assertLessThan(strpos($orderedModal, '6-830'), strpos($orderedModal, '6-500'));
        $this->assertLessThan(strpos($orderedModal, '6-840'), strpos($orderedModal, '6-830'));
    }

    public function test_log_card_partial_has_include_checkbox_only_before_creation(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'LC-100',
            'name' => 'Log Card Component',
            'ipl_num' => '1-10',
            'log_card' => true,
        ]);
        $componentTwo = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'LC-101',
            'name' => 'Second Log Card Component',
            'ipl_num' => '1-10A',
            'log_card' => true,
        ]);
        Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'LC-200',
            'name' => 'Standalone Log Card Component',
            'ipl_num' => '2-10',
            'log_card' => true,
        ]);

        $draft = $this->actingAs($admin)->get(route('log_card.partial', $workorder->id));

        $draft->assertOk();
        $draft->assertDontSee('lc-include-toggle-all', false);
        $draft->assertSee('type="radio"', false);
        $draft->assertSee('name="lc_include[part_choices_'.$component->id.']"', false);
        $draft->assertSee('name="lc_include[2-10]"', false);
        $draft->assertSee('value="'.$component->id.'"', false);
        $draft->assertSee('value="'.$componentTwo->id.'"', false);
        $draftContent = $draft->getContent();
        $this->assertDoesNotMatchRegularExpression(
            '/class="form-check-input lc-include-toggle-all"[^>]*\bchecked\b/s',
            $draftContent
        );
        $this->assertDoesNotMatchRegularExpression(
            '/class="form-check-input lc-include-checkbox"[^>]*\bchecked\b/s',
            $draftContent
        );

        $show = $this->actingAs($admin)->get(route('tdrs.show', $workorder->id));
        $show->assertOk();
        $show->assertSee('Create Log Card', false);
        $show->assertSee('Select at least one component for Log Card.', false);
        $this->assertStringContainsString('if (!saved) syncLogCardToolbarFromPartial();', $this->tdrScript($show, 'tabs.js'));
        $show->assertDontSee('Отметьте хотя бы один компонент для Log Card.', false);

        LogCard::query()->create([
            'workorder_id' => $workorder->id,
            'component_data' => json_encode([
                [
                    'component_id' => $component->id,
                    'included' => '1',
                    'serial_number' => 'SN-LC',
                ],
            ]),
        ]);

        $saved = $this->actingAs($admin)->get(route('log_card.partial', $workorder->id));

        $saved->assertOk();
        $saved->assertDontSee('name="included"', false);
        $saved->assertDontSee('lc-include-toggle-all', false);

        $savedShow = $this->actingAs($admin)->get(route('tdrs.show', $workorder->id));
        $savedShow->assertOk();
        $savedShow->assertSee('Update Log Card', false);
        $savedShow->assertSee('Opening...', false);
        $this->assertStringContainsString('loadLogCardPartial({ edit: true })', $this->tdrScript($savedShow, 'tabs.js'));
        $savedShow->assertSee('window.confirmDialog({', false);
        $savedShow->assertSee('Continue editing', false);
        $savedShow->assertDontSee('Reset Log Card', false);
        $savedShow->assertDontSee('function logCardTabReset', false);
    }

    public function test_log_card_groups_part_variants_without_combining_independent_assy_members(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $manualId = (int) $workorder->unit->manual_id;
        $assy = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => '47170-3',
            'name' => 'Complete fitting assembly',
            'ipl_num' => '4-100A',
            'units_assy' => 1,
            'log_card' => true,
        ]);
        $base = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => '47170-103',
            'name' => 'Original fitting',
            'assy_part_number' => '47170-3',
            'assy_ipl_num' => '4-100A',
            'ipl_num' => '4-100',
            'units_assy' => 1,
            'log_card' => true,
        ]);
        $member = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'BUSH-47170',
            'name' => 'Included bushing',
            'ipl_num' => '4-110',
            'units_assy' => 1,
            'log_card' => true,
        ]);
        $group = ManualPartGroup::query()->create([
            'manual_id' => $manualId,
            'code' => 'MPG-LC-ASSY',
            'name' => '47170 ASSY',
            'behavior' => ManualPartGroup::BEHAVIOR_BUNDLE,
            'type' => ManualPartGroup::TYPE_ASSY,
            'applies_to' => ManualPartGroup::validScopes(),
        ]);
        $option = $group->options()->create([
            'component_id' => $assy->id,
            'part_number' => '47170-3',
            'ipl_num' => '4-100A',
            'option_kind' => 'assy',
            'is_default' => true,
        ]);
        $option->coverages()->createMany([
            ['component_id' => $assy->id, 'qty' => 1, 'applies_to' => ManualPartGroup::validScopes()],
            ['component_id' => $base->id, 'qty' => 1, 'applies_to' => ManualPartGroup::validScopes()],
            ['component_id' => $member->id, 'qty' => 1, 'applies_to' => ManualPartGroup::validScopes()],
        ]);

        $partial = $this->actingAs($admin)->get(route('log_card.partial', $workorder->id));

        $partial->assertOk();
        $html = $partial->getContent();
        $this->assertSame(2, substr_count($html, 'class="lc-assy-group-row"'));
        $choices = collect($partial->viewData('assyChoiceGroups'));
        $family = $choices->first(fn ($row) => collect($row['choices'])->contains('component_id', $base->id));
        $this->assertEqualsCanonicalizing([$base->id, $assy->id], collect($family['choices'])->pluck('component_id')->all());
        $memberRow = $choices->first(fn ($row) => collect($row['choices'])->contains('component_id', $member->id));
        $this->assertSame([$member->id], collect($memberRow['choices'])->pluck('component_id')->all());
        $this->assertSame(2, substr_count($html, 'name="lc_selected_component['.$family['group_key'].']"'));
        $partial->assertSee('role="radiogroup"', false);
        $partial->assertSee('data-manual-part-group-option-id="'.$option->id.'"', false);
        $partial->assertSee('47170-103');
        $partial->assertSee('BUSH-47170');
        $partial->assertSee('47170-3');
        $this->assertSame(1, substr_count($html, '>47170-103</strong>'));
        $this->assertFalse(collect($family['choices'])->contains('component_id', $member->id));
        $this->assertSame(1, substr_count($html, '>47170-3</strong>'));

        $this->actingAs($admin)->postJson(route('log_card.store'), [
            'workorder_id' => $workorder->id,
            'component_data' => json_encode([
                [
                    'component_id' => (string) $base->id,
                    'manual_part_group_id' => (string) $group->id,
                    'manual_part_group_choice' => 'component',
                ],
                [
                    'component_id' => (string) $assy->id,
                    'manual_part_group_id' => (string) $group->id,
                    'manual_part_group_choice' => 'component',
                ],
            ]),
        ])->assertUnprocessable()->assertJsonValidationErrors('component_data');

        $this->actingAs($admin)->postJson(route('log_card.store'), [
            'workorder_id' => $workorder->id,
            'component_data' => json_encode([[
                'component_id' => (string) $base->id,
                'included' => '1',
                'manual_id' => (string) $manualId,
                'ipl_group' => 'assy_group_'.$group->id,
                'manual_part_group_id' => (string) $group->id,
                'manual_part_group_choice' => 'component',
            ]]),
        ])->assertOk();

        $savedRows = json_decode((string) LogCard::query()
            ->where('workorder_id', $workorder->id)
            ->firstOrFail()
            ->component_data, true);
        $this->assertSame('47170-103', $savedRows[0]['part_number']);
        $this->assertSame('47170-3', $savedRows[0]['assy_part_number']);
        $this->assertSame('4-100A', $savedRows[0]['assy_ipl_num']);
        $this->assertArrayNotHasKey('manual_part_group_option_id', $savedRows[0]);

        $print = $this->actingAs($admin)->get(route('log_card.logCardForm', $workorder->id));
        $print->assertOk()->assertSee('47170-103')->assertSee('(47170-3)');

        $edit = $this->actingAs($admin)->get(route('log_card.partial', $workorder->id).'?edit=1');
        $edit->assertOk();
        $this->assertMatchesRegularExpression(
            '/value="'.$base->id.'"[^>]*data-part-group-choice="component"[^>]*\bchecked\b/s',
            $edit->getContent()
        );
        $edit->assertSee('data-assy-part-number="47170-3"', false);
    }

    public function test_kit_defects_are_saved_and_only_uncovered_quantity_is_ordered_for_overhaul(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $component = Component::create([
            'manual_id' => $manual->id, 'ipl_num' => '5-95', 'part_number' => 'AE37524-033',
            'name' => 'Missing kit flagged part', 'kit' => true, 'np' => false, 'units_assy' => 1,
        ]);
        $missing = Code::firstOrCreate(['name' => 'Missing'], ['code' => 'M']);
        $damaged = Code::firstOrCreate(['name' => 'Damaged'], ['code' => 'DMG']);
        $orderNew = Necessary::firstOrCreate(['name' => 'Order New']);
        Condition::firstOrCreate(['name' => 'PARTS MISSING UPON ARRIVAL AS INDICATED ON PARTS LIST'], ['unit' => false]);

        foreach (['Test & inspect', 'Repair', '60M', '96M', 'Overhaul'] as $instruction) {
            foreach ([$missing, $damaged] as $code) {
                foreach ([1, 3] as $quantity) {
                    $workorder = $this->createWorkorder([
                        'user_id' => $admin->id, 'unit_id' => $unit->id,
                        'instruction_id' => $this->createInstruction(['name' => $instruction])->id,
                    ]);
                    $picker = $this->actingAs($admin)->getJson(route('api.get-components-by-manual', [
                        'manual_id' => $manual->id, 'workorder_id' => $workorder->id, 'exclude_kits' => 1,
                    ]))->assertOk();
                    $this->assertSame($instruction !== 'Overhaul', collect($picker->json('components'))->contains('id', $component->id));
                    $response = $this->postJson(route('tdrs.store'), [
                        'workorder_id' => $workorder->id, 'component_id' => $component->id,
                        'order_component_id' => $component->id, 'serial_number' => 'NSN',
                        'assy_serial_number' => ' ', 'codes_id' => $code->id,
                        'necessaries_id' => $orderNew->id, 'qty' => $quantity, 'description' => 'WO107979 regression',
                    ]);
                    // The picker may hide KIT supply, but an inspected defect must remain in TDR.
                    $response->assertOk()->assertJsonPath('success', true);
                    $stored = ['workorder_id' => $workorder->id, 'component_id' => $component->id,
                        'order_component_id' => $component->id, 'codes_id' => $code->id, 'qty' => $quantity];
                    $this->assertDatabaseHas('tdrs', $stored);
                    $expectedPrlQty = $instruction === 'Overhaul' ? $quantity - 1 : $quantity;
                    $rows = app(\App\Http\Controllers\Admin\TdrPrintFormController::class)->prlRows($workorder);
                    $this->assertSame($expectedPrlQty, (int) $rows->sum('qty'));
                    $print = $this->get(route('tdrs.prlForm', $workorder))->assertOk();
                    if ($expectedPrlQty === 0) {
                        $this->assertCount(0, $rows);
                        $print->assertDontSee('AE37524-033');
                    } else {
                        $this->assertCount(1, $rows);
                        $print->assertSee('AE37524-033');
                    }
                    // Calculating/printing the order must not reduce the original defect quantity.
                    $this->assertDatabaseHas('tdrs', $stored);
                }
            }
        }
    }

    public function test_technician_and_team_leader_cannot_delete_tdr_with_any_assigned_process_ro(): void
    {
        $technician = $this->createUserWithRole('Technician');
        $teamLeader = $this->createUserWithRole('Team Leader');
        $manager = $this->createUserWithRole('Manager');
        $workorder = $this->createWorkorder(['user_id' => $technician->id]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'TDR-RO-LOCK-' . uniqid(),
            'name' => 'TDR RO Lock Component',
            'ipl_num' => '1-11',
        ]);
        $processName = ProcessName::query()->create([
            'name' => 'TDR RO Lock Process ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'in_traveler' => false,
            'repair_order' => 'R5678',
        ]);

        foreach ([$technician, $teamLeader] as $restrictedUser) {
            $this->flushSession();
            $this->actingAs($restrictedUser)
                ->from(route('tdrs.show', ['id' => $workorder->id]))
                ->delete(route('tdrs.destroy', $tdr->id))
                ->assertRedirect(route('tdrs.show', ['id' => $workorder->id]))
                ->assertSessionHas('error', 'A TDR containing a process with an assigned RO can only be deleted by an Admin or Manager.');

            $this->assertDatabaseHas('tdrs', ['id' => $tdr->id]);
        }

        $this->flushSession();
        $this->actingAs($technician)
            ->get(route('tdrs.show', ['id' => $workorder->id]))
            ->assertOk()
            ->assertSee('data-tdr-delete-locked="process-ro"', false);

        $this->flushSession();
        $this->actingAs($manager)
            ->delete(route('tdrs.destroy', $tdr->id))
            ->assertRedirect(route('tdrs.show', ['id' => $workorder->id]));

        $this->assertDatabaseMissing('tdrs', ['id' => $tdr->id]);
    }

    public function test_log_card_partial_sorts_natural_part_number_and_renders_part_number_gray_ipl_description(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);

        foreach ([
            ['ipl_num' => '1A-1000', 'part_number' => '47202-1', 'name' => 'Harness Assembly, Steering'],
            ['ipl_num' => '1A-200', 'part_number' => '40000-1', 'name' => 'First Part Number Component'],
            ['ipl_num' => '1A-100', 'part_number' => '50000-1', 'name' => 'Last Part Number Component'],
        ] as $row) {
            Component::query()->create([
                'manual_id' => $workorder->unit->manual_id,
                'part_number' => $row['part_number'],
                'name' => $row['name'],
                'ipl_num' => $row['ipl_num'],
                'log_card' => true,
            ]);
        }
        $multiUnitComponent = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => '45000-1',
            'name' => 'Multi Unit Component',
            'ipl_num' => '1A-500',
            'units_assy' => 2,
            'log_card' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('log_card.partial', $workorder->id));

        $response->assertOk();
        $response->assertSeeInOrder([
            '40000-1 <span class="lc-ipl text-secondary">(1A-200)</span> First Part Number Component',
            '45000-1 <span class="lc-ipl text-secondary">(1A-500)</span> Multi Unit Component',
            'Unit 1 of 2',
            '45000-1 <span class="lc-ipl text-secondary">(1A-500)</span> Multi Unit Component',
            'Unit 2 of 2',
            '47202-1 <span class="lc-ipl text-secondary">(1A-1000)</span> Harness Assembly, Steering',
            '50000-1 <span class="lc-ipl text-secondary">(1A-100)</span> Last Part Number Component',
        ], false);
        $response->assertSee('text-muted text-nowrap ms-2', false);
        $response->assertDontSee('<br><small class="text-muted">Unit', false);
        $response->assertDontSee('(1A-1000) 47202-1 Harness Assembly, Steering', false);
        $response->assertSee('>Part Number / IPL / Description</th>', false);

        $componentsByPartNumber = Component::query()
            ->where('manual_id', $workorder->unit->manual_id)
            ->whereIn('part_number', ['40000-1', '47202-1', '50000-1'])
            ->get()
            ->keyBy('part_number');
        LogCard::query()->create([
            'workorder_id' => $workorder->id,
            'component_data' => json_encode([
                ['component_id' => $componentsByPartNumber->get('50000-1')->id],
                [
                    'component_id' => $multiUnitComponent->id,
                    'unit_index' => 2,
                    'units_assy' => 2,
                    'serial_number' => 'MULTI-SN-2',
                    'assy_serial_number' => 'MULTI-ASSY-SN-2',
                    'reason' => '4',
                    'new_serial_number' => 'MULTI-NEW-SN-2',
                ],
                ['component_id' => $componentsByPartNumber->get('47202-1')->id],
                [
                    'component_id' => $multiUnitComponent->id,
                    'unit_index' => 1,
                    'units_assy' => 2,
                    'serial_number' => 'MULTI-SN-1',
                    'assy_serial_number' => 'MULTI-ASSY-SN-1',
                    'reason' => '3',
                    'new_serial_number' => 'MULTI-NEW-SN-1',
                ],
                ['component_id' => $componentsByPartNumber->get('40000-1')->id],
            ]),
        ]);

        $savedResponse = $this->actingAs($admin)->get(route('log_card.partial', $workorder->id));

        $savedResponse->assertOk();
        // Draft catalogue is sorted; saved rows preserve the user's stored order and row indices.
        $savedResponse->assertSeeInOrder([
            '50000-1 <span class="lc-ipl text-secondary">(1A-100)</span> Last Part Number Component',
            '45000-1 <span class="lc-ipl text-secondary">(1A-500)</span> Multi Unit Component',
            'Unit 2 of 2',
            '47202-1 <span class="lc-ipl text-secondary">(1A-1000)</span> Harness Assembly, Steering',
            '45000-1 <span class="lc-ipl text-secondary">(1A-500)</span> Multi Unit Component',
            'Unit 1 of 2',
            '40000-1 <span class="lc-ipl text-secondary">(1A-200)</span> First Part Number Component',
        ], false);
        $savedResponse->assertSee('text-muted text-nowrap ms-2', false);
        $savedResponse->assertDontSee('<br><small class="text-muted">Unit', false);
        $savedResponse->assertSee('data-unit-index="1"', false);
        $savedResponse->assertSee('data-unit-index="2"', false);
        $savedResponse->assertSee('MULTI-SN-1', false);
        $savedResponse->assertSee('MULTI-SN-2', false);
        $this->assertMatchesRegularExpression(
            '/data-row-index="3"[^>]*data-component-id="'.$multiUnitComponent->id.'"[^>]*data-unit-index="1"/s',
            $savedResponse->getContent()
        );
        $this->assertMatchesRegularExpression(
            '/data-row-index="1"[^>]*data-component-id="'.$multiUnitComponent->id.'"[^>]*data-unit-index="2"/s',
            $savedResponse->getContent()
        );

        $showResponse = $this->actingAs($admin)->get(route('tdrs.show', $workorder->id));
        $showResponse->assertOk();
        $this->assertStringContainsString('if (row.dataset.unitIndex) item.unit_index = row.dataset.unitIndex;', $this->tdrScript($showResponse, 'tabs.js'));
        $this->assertStringContainsString('var row = Object.assign({}, originalRow, {', $this->tdrScript($showResponse, 'tabs.js'));
        $this->assertStringContainsString('var manualRow = Object.assign({}, originalManualRow, {', $this->tdrScript($showResponse, 'tabs.js'));
        $this->assertStringContainsString('function logCardWaitForInlineSaves()', $this->tdrScript($showResponse, 'tabs.js'));
        $this->assertStringContainsString('logCardInlineSaveTimer = null;', $this->tdrScript($showResponse, 'tabs.js'));
    }

    public function test_tdr_show_persists_measurements_tab_id(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $this->actingAs($admin)->postJson(route('user-ui-settings.store'), [
            'scope' => 'tdrs.show', 'key' => 'activeTab:'.$workorder->id, 'value' => 'tab-measurements',
        ])->assertOk();
        $response = $this->get(route('tdrs.show', $workorder->id))->assertOk();
        $response->assertViewHas('initialTdrTab', 'tab-measurements');
        $this->assertMatchesRegularExpression('/class="nav-link active"[^>]*id="tab-measurements"/', $response->getContent());
        $response->assertSee('class="tab-pane fade show active" id="content-measurements"', false);
        $this->assertStringContainsString("'tab-measurements'", $this->tdrScript($response, 'tabs.js'));
    }

    public function test_log_card_can_load_components_only_from_a_used_additional_manual(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $extraManual = $this->createManual([
            'number' => 'LC-EXTRA',
            'title' => 'Extra Log Manual',
        ]);
        $extraComponent = Component::query()->create([
            'manual_id' => $extraManual->id,
            'part_number' => 'LC-EXTRA-100',
            'name' => 'Extra Manual Log Part',
            'ipl_num' => '3-10',
            'log_card' => true,
        ]);
        Component::query()->create([
            'manual_id' => $extraManual->id,
            'part_number' => 'LC-NOLOG-100',
            'name' => 'Extra Manual No Log Part',
            'ipl_num' => '3-20',
            'log_card' => false,
        ]);
        $workorder->unit->manuals->update(['additional_manual_ids' => [$extraManual->id]]);

        $response = $this->actingAs($admin)->get(route('log_card.manual-components', [
            'workorder' => $workorder->id,
            'manual' => $extraManual->id,
        ]));

        $response->assertOk();
        $response->assertSee('Manual: LC-EXTRA', false);
        $response->assertSee('Extra Manual Log Part', false);
        $response->assertSee('value="'.$extraComponent->id.'"', false);
        $response->assertDontSee('Extra Manual No Log Part', false);

        $outsideManual = $this->createManual(['number' => 'LC-OUTSIDE']);
        $this->actingAs($admin)->get(route('log_card.manual-components', [
            'workorder' => $workorder->id,
            'manual' => $outsideManual->id,
        ]))->assertNotFound();
    }

    public function test_log_card_automatically_renders_only_used_manual_sections_and_log_card_parts(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $primaryManual = $workorder->unit->manuals;
        $primaryManual->update(['number' => 'LC-PRIMARY']);
        $usedManual = $this->createManual(['number' => 'LC-USED']);
        $excludedManual = $this->createManual(['number' => 'LC-EXCLUDED']);
        $outsideManual = $this->createManual(['number' => 'LC-OUTSIDE']);
        $primaryManual->update([
            'additional_manual_ids' => [$usedManual->id, $excludedManual->id],
        ]);
        $workorder->update(['not_used_manual_ids' => [$excludedManual->id]]);

        foreach ([
            [$primaryManual, 'LC-PRIMARY-PART'],
            [$usedManual, 'LC-USED-PART'],
            [$excludedManual, 'LC-EXCLUDED-PART'],
            [$outsideManual, 'LC-OUTSIDE-PART'],
        ] as [$manual, $partNumber]) {
            Component::query()->create([
                'manual_id' => $manual->id,
                'part_number' => $partNumber,
                'name' => $partNumber.' description',
                'ipl_num' => '1-10',
                'log_card' => true,
            ]);
        }
        Component::query()->create([
            'manual_id' => $usedManual->id,
            'part_number' => 'LC-USED-NOLOG',
            'name' => 'Used manual non Log Card part',
            'ipl_num' => '1-20',
            'log_card' => false,
        ]);

        $partial = $this->actingAs($admin)->get(route('log_card.partial', $workorder->id));

        $partial->assertOk();
        $partial->assertSeeInOrder(['Manual: LC-PRIMARY', 'Manual: LC-USED'], false);
        $partial->assertSee('LC-PRIMARY-PART');
        $partial->assertSee('LC-USED-PART');
        $partial->assertDontSee('LC-EXCLUDED');
        $partial->assertDontSee('LC-EXCLUDED-PART');
        $partial->assertDontSee('LC-OUTSIDE');
        $partial->assertDontSee('LC-OUTSIDE-PART');
        $partial->assertDontSee('LC-USED-NOLOG');
        $partial->assertDontSee('logCardExtraManualSelect', false);
        $partial->assertDontSee('logCardAddManualBtn', false);
    }

    public function test_log_card_store_rejects_a_component_from_a_manual_not_used_by_workorder(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $outsideManual = $this->createManual(['number' => 'LC-OUTSIDE']);
        $outsideComponent = Component::query()->create([
            'manual_id' => $outsideManual->id,
            'part_number' => 'LC-OUTSIDE-PART',
            'name' => 'Outside Log Card Part',
            'ipl_num' => '1-10',
            'log_card' => true,
        ]);
        $this->actingAs($admin)->postJson(route('log_card.store'), [
            'workorder_id' => $workorder->id,
            'component_data' => json_encode([[
                'component_id' => (string) $outsideComponent->id,
                'manual_id' => (string) $outsideManual->id,
                'included' => '1',
            ]]),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('component_data');

        $this->assertDatabaseMissing('log_cards', ['workorder_id' => $workorder->id]);
    }

    public function test_log_card_store_accepts_manual_separator_rows(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $primaryComponent = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'LC-PRIMARY-100',
            'name' => 'Primary Log Part',
            'ipl_num' => '1-10',
            'log_card' => true,
        ]);
        $extraManual = $this->createManual([
            'number' => 'LC-EXTRA',
            'title' => 'Extra Log Manual',
        ]);
        $extraComponent = Component::query()->create([
            'manual_id' => $extraManual->id,
            'part_number' => 'LC-EXTRA-100',
            'name' => 'Extra Manual Log Part',
            'ipl_num' => '3-10',
            'log_card' => true,
        ]);
        $workorder->unit->manuals->update(['additional_manual_ids' => [$extraManual->id]]);

        $payload = [
            [
                'row_type' => 'manual',
                'manual_id' => (string) $workorder->unit->manual_id,
                'manual_label' => 'Primary Manual',
            ],
            [
                'component_id' => (string) $primaryComponent->id,
                'manual_id' => (string) $workorder->unit->manual_id,
                'included' => '1',
                'serial_number' => 'SN-PRIMARY',
            ],
            [
                'row_type' => 'manual',
                'manual_id' => (string) $extraManual->id,
                'manual_label' => 'LC-EXTRA Extra Log Manual',
            ],
            [
                'component_id' => (string) $extraComponent->id,
                'manual_id' => (string) $extraManual->id,
                'included' => '1',
                'serial_number' => 'SN-EXTRA',
            ],
        ];

        $response = $this->actingAs($admin)->postJson(route('log_card.store'), [
            'workorder_id' => $workorder->id,
            'component_data' => json_encode($payload),
        ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);

        $rows = json_decode((string) LogCard::where('workorder_id', $workorder->id)->firstOrFail()->component_data, true);
        $this->assertSame('manual', $rows[0]['row_type']);
        $this->assertSame((string) $workorder->unit->manuals->number, $rows[0]['manual_label']);
        $this->assertSame($primaryComponent->id, (int) $rows[1]['component_id']);
        $this->assertSame('manual', $rows[2]['row_type']);
        $this->assertSame('LC-EXTRA', $rows[2]['manual_label']);
        $this->assertSame($extraComponent->id, (int) $rows[3]['component_id']);

        $saved = $this->actingAs($admin)->get(route('log_card.partial', $workorder->id));
        $saved->assertOk();
        $saved->assertSee('Manual: LC-EXTRA', false);
        $saved->assertSee('Extra Manual Log Part', false);

        $edit = $this->actingAs($admin)->get(route('log_card.partial', $workorder->id).'?edit=1');
        $edit->assertOk();
        $edit->assertSee('data-state="draft"', false);
        $edit->assertSee('data-edit-mode="1"', false);
        $edit->assertSee('Manual: LC-EXTRA', false);
        $editContent = $edit->getContent();
        $this->assertMatchesRegularExpression(
            '/class="form-check-input lc-include-checkbox"[^>]*data-component-id="'.$primaryComponent->id.'"[^>]*\bchecked\b/s',
            $editContent
        );
        $this->assertMatchesRegularExpression(
            '/class="form-check-input lc-include-checkbox"[^>]*data-component-id="'.$extraComponent->id.'"[^>]*\bchecked\b/s',
            $editContent
        );

        $print = $this->actingAs($admin)->get(route('log_card.logCardForm', $workorder->id));
        $print->assertOk();
        $print->assertSee('LC-EXTRA', false);
        $print->assertSee('Print Settings', false);
        $print->assertSee('log_card_print_settings', false);
        $print->assertSee('--log-card-table-font-size', false);
        $print->assertSee('--log-card-description-font-size', false);
        $print->assertSee('Description Font (px)', false);
        $print->assertSee('--log-card-grid-columns', false);
        $print->assertSee('font-size: var(--log-card-table-font-size, 14px) !important;', false);
        $print->assertSee('window.UserScopedStorage', false);
        $print->assertDontSee('MANUAL:', false);
        $print->assertDontSee('Extra Log Manual', false);
    }

    public function test_single_manual_log_card_print_hides_manual_separator_number(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $manual = $workorder->unit->manuals;
        $manual->update(['number' => 'LC-SINGLE-ONLY']);
        $component = Component::query()->create([
            'manual_id' => $manual->id,
            'part_number' => 'LC-SINGLE-100',
            'assy_part_number' => 'LC-SINGLE-ASSY',
            'name' => 'Single Manual Log Part',
            'ipl_num' => '1-10',
            'log_card' => true,
        ]);

        LogCard::query()->create([
            'workorder_id' => $workorder->id,
            'component_data' => json_encode([
                [
                    'row_type' => 'manual',
                    'manual_id' => (string) $manual->id,
                    'manual_label' => 'LC-SINGLE-ONLY Single Manual',
                ],
                [
                    'component_id' => (string) $component->id,
                    'manual_id' => (string) $manual->id,
                    'included' => '1',
                    'serial_number' => 'SN-SINGLE',
                ],
            ]),
        ]);

        $print = $this->actingAs($admin)->get(route('log_card.logCardForm', $workorder->id));

        $print->assertOk();
        $print->assertSee('Single Manual Log Part', false);
        $print->assertSee('SN-SINGLE', false);
        $print->assertSee('log-card-data-row--dual-part-number', false);
        $print->assertSee('--log-card-data-row-height: 39px;', false);
        $print->assertDontSee('LC-SINGLE-ONLY', false);
    }

    public function test_log_card_print_keeps_record_rows_together_for_page_breaks(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $rows = [];

        for ($i = 1; $i <= 30; $i++) {
            $component = Component::query()->create([
                'manual_id' => $workorder->unit->manual_id,
                'part_number' => 'LC-PAGE-'.$i,
                'assy_part_number' => $i === 1 ? 'LC-PAGE-ASSY-1' : null,
                'name' => 'Long Print Row '.$i,
                'ipl_num' => '1-'.$i,
                'log_card' => true,
            ]);

            $rows[] = [
                'component_id' => (string) $component->id,
                'manual_id' => (string) $workorder->unit->manual_id,
                'included' => '1',
                'serial_number' => 'SN-'.$i,
            ];
        }

        LogCard::query()->create([
            'workorder_id' => $workorder->id,
            'component_data' => json_encode($rows),
        ]);

        $response = $this->actingAs($admin)->get(route('log_card.logCardForm', $workorder->id));
        $html = $response->getContent();

        $response->assertOk();
        $this->assertStringContainsString('.log-card-record-row', $html);
        $this->assertStringContainsString('log-card-continuation-section', $html);
        $this->assertStringContainsString('break-inside: avoid-page;', $html);
        $this->assertStringContainsString('page-break-inside: avoid;', $html);
        $this->assertStringContainsString('Print Settings', $html);
        $this->assertStringContainsString('log_card_print_settings', $html);
        $this->assertStringContainsString('--log-card-table-font-size', $html);
        $this->assertStringContainsString('--log-card-description-font-size', $html);
        $this->assertStringContainsString('Description Font (px)', $html);
        $this->assertStringContainsString('--log-card-grid-columns', $html);
        $this->assertStringContainsString('grid-auto-rows: minmax(27px, auto);', $html);
        $this->assertStringNotContainsString('grid-template-rows: repeat(5, 27px)', $html);
        $this->assertStringContainsString('font-size: var(--log-card-table-font-size, 14px) !important;', $html);
        $this->assertStringContainsString('log-card-data-row--dual-part-number', $html);
        $this->assertStringContainsString('--log-card-data-row-height: 39px;', $html);
        $this->assertStringContainsString('window.UserScopedStorage', $html);
        $this->assertGreaterThanOrEqual(30, substr_count($html, 'log-card-record-row'));
        $this->assertStringContainsString('1 of 3', $html);
        $this->assertStringContainsString('2 of 3', $html);
        $this->assertStringContainsString('3 of 3', $html);

        $firstContinuationPosition = strpos($html, '<section class="log-card-print-page log-card-continuation-section">');
        $secondContinuationPosition = strpos($html, '<section class="log-card-print-page log-card-continuation-section">', $firstContinuationPosition + 1);
        $this->assertNotFalse($firstContinuationPosition);
        $this->assertNotFalse($secondContinuationPosition);
        $this->assertLessThan($firstContinuationPosition, strpos($html, 'Long Print Row 9'));
        $this->assertGreaterThan($firstContinuationPosition, strpos($html, 'Long Print Row 10'));
        $this->assertLessThan($secondContinuationPosition, strpos($html, 'Long Print Row 29'));
        $this->assertGreaterThan($secondContinuationPosition, strpos($html, 'Long Print Row 30'));
    }

    public function test_log_card_partial_filters_components_by_ipl_branch_rule(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'part_number' => '2801A0000-02',
        ]);
        $workorder = $this->createWorkorder([
            'user_id' => $admin->id,
            'unit_id' => $unit->id,
        ]);

        ManualIplBranchRule::query()->create([
            'manual_id' => $manual->id,
            'is_default' => true,
            'unit_match_value' => null,
            'include_prefix' => '9A-',
            'exclude_prefix' => '9-',
        ]);
        ManualIplBranchRule::query()->create([
            'manual_id' => $manual->id,
            'is_default' => false,
            'unit_match_value' => '2801A0000-02',
            'include_prefix' => '9-',
            'exclude_prefix' => '9A-',
        ]);

        $allowed = Component::query()->create([
            'manual_id' => $manual->id,
            'part_number' => 'LC-9',
            'name' => 'Allowed Log Card Component',
            'ipl_num' => '9-10',
            'log_card' => true,
        ]);
        $excluded = Component::query()->create([
            'manual_id' => $manual->id,
            'part_number' => 'LC-9A',
            'name' => 'Excluded Log Card Component',
            'ipl_num' => '9A-10',
            'log_card' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('log_card.partial', $workorder->id));

        $response->assertOk();
        $response->assertSee('value="'.$allowed->id.'"', false);
        $response->assertSee('Allowed Log Card Component', false);
        $response->assertDontSee('value="'.$excluded->id.'"', false);
        $response->assertDontSee('Excluded Log Card Component', false);
    }

    public function test_log_card_ipl_branch_cleanup_command_removes_disallowed_json_rows(): void
    {
        $manual = $this->createManual();
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'part_number' => '2801A0000-02',
        ]);
        $workorder = $this->createWorkorder(['unit_id' => $unit->id]);

        ManualIplBranchRule::query()->create([
            'manual_id' => $manual->id,
            'is_default' => true,
            'unit_match_value' => null,
            'include_prefix' => '9A-',
            'exclude_prefix' => '9-',
        ]);
        ManualIplBranchRule::query()->create([
            'manual_id' => $manual->id,
            'is_default' => false,
            'unit_match_value' => '2801A0000-02',
            'include_prefix' => '9-',
            'exclude_prefix' => '9A-',
        ]);

        $allowed = Component::query()->create([
            'manual_id' => $manual->id,
            'part_number' => 'LC-9',
            'name' => 'Allowed Log Card Component',
            'ipl_num' => '9-10',
            'log_card' => true,
        ]);
        $excluded = Component::query()->create([
            'manual_id' => $manual->id,
            'part_number' => 'LC-9A',
            'name' => 'Excluded Log Card Component',
            'ipl_num' => '9A-10',
            'log_card' => true,
        ]);

        $logCard = LogCard::query()->create([
            'workorder_id' => $workorder->id,
            'component_data' => json_encode([
                ['component_id' => $allowed->id, 'serial_number' => 'SN-9'],
                ['component_id' => $excluded->id, 'serial_number' => 'SN-9A'],
            ]),
            'component_data_out' => [
                ['component_id' => $allowed->id, 'serial_number' => 'OUT-9'],
                ['component_id' => $excluded->id, 'serial_number' => 'OUT-9A'],
            ],
        ]);

        $this->artisan('log-cards:clean-ipl-branch-json', [
            '--workorder' => $workorder->id,
        ])->assertExitCode(0);

        $dryRunRows = json_decode((string) $logCard->fresh()->component_data, true);
        $this->assertCount(2, $dryRunRows);

        $this->artisan('log-cards:clean-ipl-branch-json', [
            '--workorder' => $workorder->id,
            '--commit' => true,
        ])->assertExitCode(0);

        $logCard->refresh();
        $receivedRows = json_decode((string) $logCard->component_data, true);
        $dispatchedRows = $logCard->component_data_out;

        $this->assertSame([$allowed->id], array_map('intval', array_column($receivedRows, 'component_id')));
        $this->assertSame([$allowed->id], array_map('intval', array_column($dispatchedRows, 'component_id')));
    }

    public function test_log_card_inline_include_checkbox_state_is_saved(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'LC-200',
            'name' => 'Included Component',
            'ipl_num' => '1-20',
            'log_card' => true,
        ]);
        $logCard = LogCard::query()->create([
            'workorder_id' => $workorder->id,
            'component_data' => json_encode([
                [
                    'component_id' => $component->id,
                    'included' => '1',
                    'serial_number' => 'SN-200',
                ],
            ]),
        ]);

        $response = $this->actingAs($admin)->patch(route('log_card.inline_field.update', $logCard), [
            'row' => 0,
            'field' => 'included',
            'value' => '0',
        ]);

        $response->assertOk();
        $rows = json_decode($logCard->fresh()->component_data, true);
        $this->assertSame('0', $rows[0]['included']);
    }

    public function test_store_unit_inspections_does_not_delete_blank_workorder_level_tdr(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);

        $blankTdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => null,
            'conditions_id' => null,
            'codes_id' => null,
            'necessaries_id' => null,
            'description' => null,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => false,
        ]);

        $condition = Condition::query()->create([
            'name' => 'BUSHINGS WORN BEYOND LIMITS AS INDICATED ON PARTS LIST',
            'unit' => 1,
        ]);

        $response = $this->actingAs($admin)->post(route('tdrs.store.unit-inspections'), [
            'workorder_id' => $workorder->id,
            'conditions' => [
                $condition->id => [
                    'selected' => '1',
                    'notes' => '',
                ],
            ],
        ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);

        $this->assertDatabaseHas('tdrs', [
            'id' => $blankTdr->id,
        ]);
        $this->assertDatabaseHas('workorder_unit_inspections', [
            'workorder_id' => $workorder->id,
            'condition_id' => $condition->id,
            'notes' => '',
            'use_tdr' => true,
            'use_process_forms' => false,
        ]);
        $this->assertSame(0, Tdr::query()
            ->where('workorder_id', $workorder->id)
            ->unitInspections()
            ->count());
    }

    public function test_note_unit_conditions_are_rendered_as_editable_note_slots(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $noteCondition = Condition::query()->create([
            'name' => 'note 98765',
            'unit' => 1,
        ]);
        $standardCondition = Condition::query()->create([
            'name' => 'STANDARD CONDITION ' . uniqid(),
            'unit' => 1,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.show', ['id' => $workorder->id]));

        $response->assertOk();
        $response->assertSee('class="unit-inspection-note-row" data-condition-id="' . $noteCondition->id . '"', false);
        $response->assertSee('class="form-control form-control-sm condition-notes condition-note-slot"', false);
        $response->assertSee('name="conditions[' . $noteCondition->id . '][notes]"', false);
        $response->assertSee('placeholder="note 98765"', false);
        $response->assertSee('name="conditions[' . $standardCondition->id . '][notes]"', false);

        $saveResponse = $this->actingAs($admin)->post(route('tdrs.store.unit-inspections'), [
            'workorder_id' => $workorder->id,
            'conditions' => [
                $noteCondition->id => [
                    'selected' => true,
                    'notes' => 'Editable teardown note',
                ],
            ],
        ]);

        $saveResponse->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('workorder_unit_inspections', [
            'workorder_id' => $workorder->id,
            'condition_id' => $noteCondition->id,
            'notes' => 'Editable teardown note',
        ]);
        $this->assertContains(
            'Editable teardown note',
            app(\App\Services\TdrInspectionLinesBuilder::class)->build($workorder->fresh())
        );
    }

    public function test_legacy_unit_inspection_store_writes_to_workorder_unit_inspections(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $condition = Condition::query()->create([
            'name' => 'Legacy Single Unit Inspection ' . uniqid(),
            'unit' => 1,
        ]);

        $response = $this->actingAs($admin)->post(route('tdrs.store'), [
            'workorder_id' => $workorder->id,
            'component_id' => '',
            'order_component_id' => '',
            'serial_number' => ' ',
            'assy_serial_number' => ' ',
            'codes_id' => '',
            'conditions_id' => $condition->id,
            'necessaries_id' => ' ',
            'qty' => 1,
            'description' => 'legacy unit note',
            'use_tdr' => '1',
            'use_process_forms' => '0',
        ]);

        $response->assertRedirect(route('tdrs.show', ['id' => $workorder->id]));
        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('workorder_unit_inspections', [
            'workorder_id' => $workorder->id,
            'condition_id' => $condition->id,
            'notes' => 'legacy unit note',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => false,
        ]);
        $this->assertSame(0, Tdr::query()
            ->where('workorder_id', $workorder->id)
            ->unitInspections()
            ->count());
        $this->assertSame(1, WorkorderUnitInspection::query()
            ->where('workorder_id', $workorder->id)
            ->where('condition_id', $condition->id)
            ->count());
    }

    public function test_unit_inspection_form_excludes_existing_workorder_unit_inspections(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $existingCondition = Condition::query()->create([
            'name' => 'Already Selected Unit Condition ' . uniqid(),
            'unit' => 1,
        ]);
        $availableCondition = Condition::query()->create([
            'name' => 'Available Unit Condition ' . uniqid(),
            'unit' => 1,
        ]);

        WorkorderUnitInspection::query()->create([
            'workorder_id' => $workorder->id,
            'condition_id' => $existingCondition->id,
            'notes' => 'already there',
            'qty' => 1,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.inspection.unit', ['workorder_id' => $workorder->id]));

        $response->assertOk();
        $response->assertDontSee($existingCondition->name);
        $response->assertSee($availableCondition->name);
    }

    public function test_tdr_form_order_new_reason_comes_from_code_and_omits_scrap_for_customer_request(): void
    {
        // Order New rows print their REASON from the code (the field edited in the
        // "Ordered Parts" modal), not from conditions. "Customer Request" is not a
        // scrap reason, so its line must omit the "(scrap)" label.
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $manualId = $workorder->unit->manual_id;

        $orderNew = Necessary::query()->firstOrCreate(['name' => 'Order New']);
        Code::query()->firstOrCreate(['name' => 'Missing'], ['code' => 'M']);
        $cracked = Code::query()->firstOrCreate(['name' => 'Cracked'], ['code' => 'C']);
        $customerRequest = Code::query()->firstOrCreate(['name' => 'Customer Request'], ['code' => 'CR']);
        // A condition that used to drive the printed label — it must no longer leak in.
        $sbc = Condition::query()->firstOrCreate(['name' => 'SERVICE BULLETIN CHANGE'], ['unit' => 1]);

        $crackedPart = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'CMP-CRACK-' . uniqid(),
            'name' => 'Bushing',
            'ipl_num' => '1-30',
        ]);
        $customerPart = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'CMP-CR-' . uniqid(),
            'name' => 'End, Rod',
            'ipl_num' => '1-170',
        ]);

        foreach ([[$crackedPart, $cracked], [$customerPart, $customerRequest]] as [$part, $code]) {
            Tdr::query()->create([
                'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
                'workorder_id' => $workorder->id,
                'component_id' => $part->id,
                'codes_id' => $code->id,
                'conditions_id' => $sbc->id, // set, but must be ignored by the print
                'necessaries_id' => $orderNew->id,
                'serial_number' => 'NSN',
                'assy_serial_number' => ' ',
                'qty' => 1,
                'use_tdr' => true,
                'use_process_forms' => false,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('tdrs.tdrForm', ['id' => $workorder->id]));

        $response->assertOk();
        $html = $response->getContent();

        // Reason is taken from the code, defect codes keep "(scrap)".
        preg_match('/const allInspections = (.*);/', $html, $printedLines);
        $html = implode("\n", json_decode($printedLines[1], true, 512, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('(1-30) <b>BUSHING</b> - Cracked (scrap)', $html);
        // Customer Request: reason printed, but WITHOUT the scrap label.
        $this->assertStringContainsString('(1-170) <b>END, ROD</b> - Customer Request', $html);
        $this->assertStringNotContainsString('Customer Request (scrap)', $html);
        // The condition name must no longer be used as the Order New reason.
        $this->assertStringNotContainsString('SERVICE BULLETIN CHANGE (scrap)', $html);
    }

    public function test_inspect_button_shows_only_for_parts_with_measurable_parameter(): void
    {
        // The 📏 Inspect button must appear only when the part's inspection
        // component has a MEASURABLE parameter (orig/wear dims or a repair rule).
        // A part whose parameter has no dimensions/rules gets no button.
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder(['user_id' => $admin->id, 'unit_id' => $unit->id]);

        $repair = Necessary::query()->firstOrCreate(['name' => 'Repair']);
        $corroded = Code::query()->firstOrCreate(['name' => 'Corroded'], ['code' => 'C']);

        // Measurable: parameter carries orig dimensions.
        $icMeasurable = $this->createInspectionComponent($manual, 'Bolt 6-50');
        $compMeasurable = $this->createComponent($manual, ['ipl_num' => '6-50', 'name' => 'BOLT']);
        $this->attachComponentToIc($icMeasurable, $compMeasurable);
        $this->createParameter($manual, $icMeasurable, [
            'description' => 'OD', 'orig_dim_min' => 1.0000, 'orig_dim_max' => 1.0010,
        ]);

        // Non-measurable: parameter exists but has no dims and no repair rules.
        $icBare = $this->createInspectionComponent($manual, 'Bolt 6-70');
        $compBare = $this->createComponent($manual, ['ipl_num' => '6-70', 'name' => 'PIN']);
        $this->attachComponentToIc($icBare, $compBare);
        $this->createParameter($manual, $icBare, ['description' => 'OD']);

        $measurableTdr = null;
        foreach ([$compMeasurable, $compBare] as $c) {
            $createdTdr = Tdr::query()->create([
                'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
                'workorder_id' => $workorder->id,
                'component_id' => $c->id,
                'codes_id' => $corroded->id,
                'conditions_id' => null,
                'necessaries_id' => $repair->id,
                'serial_number' => 'SN',
                'assy_serial_number' => ' ',
                'qty' => 1,
                'use_tdr' => true,
                'use_process_forms' => true,
            ]);

            if ($c->is($compMeasurable)) {
                $measurableTdr = $createdTdr;
            }
        }

        $html = $this->actingAs($admin)->get(route('tdrs.show', ['id' => $workorder->id]))
            ->assertOk()
            ->getContent();

        // Button present for the measurable part, absent for the bare one.
        $this->assertStringContainsString('data-ic-id="' . $icMeasurable->id . '"', $html);
        $this->assertStringNotContainsString('data-ic-id="' . $icBare->id . '"', $html);

        $rowStart = strpos($html, '<tr data-tdr-id="' . $measurableTdr->id . '"');
        $rowEnd = $rowStart === false ? false : strpos($html, '</tr>', $rowStart);
        $this->assertNotFalse($rowStart);
        $this->assertNotFalse($rowEnd);
        $rowHtml = substr($html, $rowStart, $rowEnd - $rowStart);
        $processesPosition = strpos($rowHtml, 'data-tdr-action="processes"');
        $editPosition = strpos($rowHtml, 'data-tdr-action="edit"');
        $deletePosition = strpos($rowHtml, 'data-tdr-action="delete"');
        $inspectPosition = strpos($rowHtml, 'data-tdr-action="inspect"');

        $this->assertNotFalse($processesPosition);
        $this->assertNotFalse($editPosition);
        $this->assertNotFalse($deletePosition);
        $this->assertNotFalse($inspectPosition);
        $this->assertTrue(
            $processesPosition < $editPosition
            && $editPosition < $deletePosition
            && $deletePosition < $inspectPosition,
            'TDR actions must render as Processes, Edit, Delete, Inspect.'
        );
    }

    public function test_fc_doc_button_is_visible_only_to_admin(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $nonAdminUsers = [
            $this->createUserWithRole('Manager'),
            $this->createUserWithRole('Team Leader'),
            $this->createUserWithRole('Technician'),
        ];
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);

        $this->actingAs($admin)
            ->get(route('tdrs.show', ['id' => $workorder->id]))
            ->assertOk()
            ->assertSee('data-fc-doc-button', false);

        foreach ($nonAdminUsers as $user) {
            $this->flushSession();
            $this->actingAs($user)
                ->get(route('tdrs.show', ['id' => $workorder->id]))
                ->assertOk()
                ->assertDontSee('data-fc-doc-button', false);
        }
    }

    public function test_backfill_tdr_conditions_re_derives_condition_from_code(): void
    {
        // Legacy rows whose condition came from the old JS mapping (default 39 =
        // SERVICE BULLETIN CHANGE) are re-derived by code name; Missing → PARTS
        // MISSING; Manufacture and null-component rows are left untouched.
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $manualId = $workorder->unit->manual_id;

        $orderNew = Necessary::query()->firstOrCreate(['name' => 'Order New']);
        $missingCode = Code::query()->firstOrCreate(['name' => 'Missing'], ['code' => 'M']);
        $cracked = Code::query()->firstOrCreate(['name' => 'Cracked'], ['code' => 'C']);
        $customerRequest = Code::query()->firstOrCreate(['name' => 'Customer Request'], ['code' => 'CR']);
        $manufacture = Code::query()->firstOrCreate(['name' => 'Manufacture'], ['code' => 'MF']);

        $sbc = Condition::query()->firstOrCreate(['name' => 'SERVICE BULLETIN CHANGE'], ['unit' => 1]);
        $crackedCond = Condition::query()->firstOrCreate(['name' => 'Cracked'], ['unit' => 1]);
        $partsMissing = Condition::query()->firstOrCreate(
            ['name' => Condition::NAME_PARTS_MISSING],
            ['unit' => false]
        );

        $mkComp = function (string $ipl) use ($manualId) {
            return Component::query()->create([
                'manual_id' => $manualId,
                'part_number' => 'CMP-' . uniqid(),
                'name' => 'Part ' . $ipl,
                'ipl_num' => $ipl,
            ]);
        };

        // Polluted: Customer Request stored as SBC → should become null (no same-named condition).
        $crTdr = Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR, 'workorder_id' => $workorder->id,
            'component_id' => $mkComp('1-170')->id, 'codes_id' => $customerRequest->id,
            'conditions_id' => $sbc->id, 'necessaries_id' => $orderNew->id,
            'serial_number' => 'SN', 'assy_serial_number' => ' ', 'qty' => 1,
            'use_tdr' => true, 'use_process_forms' => false,
        ]);
        // Polluted: Cracked stored as SBC → should become the "Cracked" condition.
        $crackTdr = Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR, 'workorder_id' => $workorder->id,
            'component_id' => $mkComp('1-30')->id, 'codes_id' => $cracked->id,
            'conditions_id' => $sbc->id, 'necessaries_id' => $orderNew->id,
            'serial_number' => 'SN', 'assy_serial_number' => ' ', 'qty' => 1,
            'use_tdr' => true, 'use_process_forms' => false,
        ]);
        // Missing with a wrong condition → should become PARTS MISSING.
        $missTdr = Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR, 'workorder_id' => $workorder->id,
            'component_id' => $mkComp('2-10')->id, 'codes_id' => $missingCode->id,
            'conditions_id' => $sbc->id, 'necessaries_id' => $orderNew->id,
            'serial_number' => 'SN', 'assy_serial_number' => ' ', 'qty' => 1,
            'use_tdr' => true, 'use_process_forms' => false,
        ]);
        // Manufacture → untouched.
        $mfTdr = Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR, 'workorder_id' => $workorder->id,
            'component_id' => $mkComp('3-10')->id, 'codes_id' => $manufacture->id,
            'conditions_id' => $sbc->id, 'necessaries_id' => $orderNew->id,
            'serial_number' => 'SN', 'assy_serial_number' => ' ', 'qty' => 1,
            'use_tdr' => true, 'use_process_forms' => false,
        ]);
        // Null-component (STD carrier) → out of scope, untouched.
        $nullTdr = Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_STD_LIST_CARRIER, 'workorder_id' => $workorder->id,
            'component_id' => null, 'codes_id' => null,
            'conditions_id' => $sbc->id, 'necessaries_id' => null, 'description' => 'carrier',
            'serial_number' => 'NSN', 'assy_serial_number' => ' ', 'qty' => 1,
            'use_tdr' => true, 'use_process_forms' => false,
        ]);

        $this->artisan('tdrs:backfill-conditions', ['--workorder' => $workorder->id, '--force' => true])
            ->assertExitCode(0);

        $this->assertNull($crTdr->fresh()->conditions_id);
        $this->assertSame($crackedCond->id, $crackTdr->fresh()->conditions_id);
        $this->assertSame($partsMissing->id, $missTdr->fresh()->conditions_id);
        $this->assertSame($sbc->id, $mfTdr->fresh()->conditions_id);   // Manufacture untouched
        $this->assertSame($sbc->id, $nullTdr->fresh()->conditions_id); // null-component untouched
    }

    public function test_tdr_inspection_lines_builder_is_single_source_for_render_and_count(): void
    {
        // The builder feeds both the renderer (tdrForm) and the row counter
        // (countTdrFormRows); count(build()) must equal the rendered lines, and
        // Order New lines must come from the code (Customer Request without scrap).
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $manualId = $workorder->unit->manual_id;

        $orderNew = Necessary::query()->firstOrCreate(['name' => 'Order New']);
        $repair = Necessary::query()->firstOrCreate(['name' => 'Repair']);
        Code::query()->firstOrCreate(['name' => 'Missing'], ['code' => 'M']);
        $cracked = Code::query()->firstOrCreate(['name' => 'Cracked'], ['code' => 'C']);
        $customerRequest = Code::query()->firstOrCreate(['name' => 'Customer Request'], ['code' => 'CR']);
        $corroded = Code::query()->firstOrCreate(['name' => 'Corroded'], ['code' => 'CR2']);
        $sbc = Condition::query()->firstOrCreate(['name' => 'SERVICE BULLETIN CHANGE'], ['unit' => 1]);
        $bent = Condition::query()->firstOrCreate(['name' => 'BENT'], ['unit' => 1]);
        $unitCond = Condition::query()->firstOrCreate(['name' => 'SEAL(S) WORN'], ['unit' => 1]);

        // 1 unit inspection line.
        WorkorderUnitInspection::query()->create([
            'workorder_id' => $workorder->id,
            'condition_id' => $unitCond->id,
            'notes' => 'left side',
            'qty' => 1,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => false,
        ]);

        // 1 null-component condition line.
        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_STD_LIST_CARRIER,
            'workorder_id' => $workorder->id,
            'component_id' => null,
            'codes_id' => null,
            'conditions_id' => $bent->id,
            'necessaries_id' => null,
            'description' => '',
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => false,
        ]);

        $mk = function (string $name, string $ipl, $code, $necessary) use ($manualId, $workorder, $sbc) {
            $component = Component::query()->create([
                'manual_id' => $manualId,
                'part_number' => 'CMP-' . uniqid(),
                'name' => $name,
                'ipl_num' => $ipl,
            ]);
            Tdr::query()->create([
                'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
                'workorder_id' => $workorder->id,
                'component_id' => $component->id,
                'codes_id' => $code->id,
                'conditions_id' => $sbc->id,
                'necessaries_id' => $necessary->id,
                'serial_number' => 'SN',
                'assy_serial_number' => ' ',
                'qty' => 1,
                'use_tdr' => true,
                'use_process_forms' => false,
            ]);
        };
        $mk('Bushing', '1-30', $cracked, $orderNew);          // grouped, scrap
        $mk('End, Rod', '1-170', $customerRequest, $orderNew); // grouped, no scrap
        $mk('Sleeve', '2-40', $corroded, $repair);             // component + defect

        $lines = app(\App\Services\TdrInspectionLinesBuilder::class)->build($workorder);
        $joined = implode("\n", $lines);

        // 1 unit + 1 null-component + 2 grouped (distinct codes) + 1 necessary.
        $this->assertCount(5, $lines);
        $this->assertStringContainsString('SEAL(S) WORN (left side)', $joined);
        $this->assertStringContainsString('BENT', $joined);
        $this->assertStringContainsString('(1-30) <b>BUSHING</b> - Cracked (scrap)', $joined);
        $this->assertStringContainsString('(1-170) <b>END, ROD</b> - Customer Request', $joined);
        $this->assertStringNotContainsString('Customer Request (scrap)', $joined);
        $this->assertStringContainsString('(2-40) <b>SLEEVE</b> - CORRODED', $joined);
        $this->assertStringNotContainsString('IS NECESSARY', $joined);
    }

    public function test_tdr_form_prints_teardown_inspection_rows_before_tdr_rows(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $unitCondition = Condition::query()->create([
            'name' => 'SEAL(S) WORN',
            'unit' => 1,
        ]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'CMP-TDR-FORM-' . uniqid(),
            'name' => 'Repair Sleeve',
            'ipl_num' => '1-20',
        ]);
        $repair = Necessary::query()->firstOrCreate(['name' => 'Repair']);
        Necessary::query()->firstOrCreate(['name' => 'Order New']);
        Code::query()->firstOrCreate(['name' => 'Missing'], ['code' => 'M']);
        $corroded = Code::query()->firstOrCreate(['name' => 'Corroded'], ['code' => 'C']);

        WorkorderUnitInspection::query()->create([
            'workorder_id' => $workorder->id,
            'condition_id' => $unitCondition->id,
            'notes' => 'left side note',
            'qty' => 1,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'use_tdr' => true,
            'use_process_forms' => false,
        ]);

        Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'codes_id' => $corroded->id,
            'conditions_id' => null,
            'necessaries_id' => $repair->id,
            'serial_number' => 'SN-REPAIR',
            'assy_serial_number' => ' ',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => false,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.tdrForm', ['id' => $workorder->id]));

        $response->assertOk();
        $html = $response->getContent();
        $unitPosition = strpos($html, 'SEAL(S) WORN (left side note)');
        $tdrPosition = strpos($html, 'REPAIR SLEEVE');

        $this->assertNotFalse($unitPosition);
        $this->assertNotFalse($tdrPosition);
        $this->assertLessThan($tdrPosition, $unitPosition);
    }

    public function test_deleting_last_missing_part_does_not_delete_explicit_std_list_carrier(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id, 'part_missing' => true]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'CMP-MISSING-' . uniqid(),
            'name' => 'Missing Component',
            'ipl_num' => '1-20',
        ]);
        $missingCode = Code::query()->firstOrCreate(['name' => 'Missing'], ['code' => 'M']);
        $orderNew = Necessary::query()->firstOrCreate(['name' => 'Order New']);
        $missingCondition = Condition::query()->firstOrCreate([
            'name' => 'PARTS MISSING UPON ARRIVAL AS INDICATED ON PARTS LIST',
        ], [
            'unit' => 1,
        ]);

        $missingTdr = Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'codes_id' => $missingCode->id,
            'conditions_id' => $missingCondition->id,
            'necessaries_id' => $orderNew->id,
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => false,
        ]);

        $stdCarrier = Tdr::query()->create([
            'tdr_type' => Tdr::TYPE_STD_LIST_CARRIER,
            'workorder_id' => $workorder->id,
            'component_id' => null,
            'codes_id' => null,
            'conditions_id' => $missingCondition->id,
            'necessaries_id' => null,
            'description' => 'STD List carrier',
            'serial_number' => 'NSN',
            'assy_serial_number' => ' ',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => false,
        ]);
        $stdProcess = TdrProcess::query()->create([
            'tdrs_id' => $stdCarrier->id,
            'repair_order' => 'RO-KEEP',
        ]);

        $response = $this->actingAs($admin)->delete(route('tdrs.destroy', $missingTdr->id));

        $response->assertRedirect(route('tdrs.show', ['id' => $workorder->id]));
        $this->assertDatabaseMissing('tdrs', ['id' => $missingTdr->id]);
        $this->assertDatabaseHas('tdrs', [
            'id' => $stdCarrier->id,
            'tdr_type' => Tdr::TYPE_STD_LIST_CARRIER,
        ]);
        $this->assertDatabaseHas('tdr_processes', [
            'id' => $stdProcess->id,
            'tdrs_id' => $stdCarrier->id,
            'repair_order' => 'RO-KEEP',
        ]);
    }

    public function test_bushing_prl_and_kit_forms_render_prl_rows(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id, 'instruction_id' => $this->createOverhaulInstruction()->id]);

        $bushingA = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'BUSH-PN-100',
            'name' => 'Bushing First',
            'units_assy' => 3,
            'ipl_num' => '1-100',
            'bush_ipl_num' => '1-100',
            'is_bush' => true,
        ]);
        $bushingB = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'BUSH-PN-110',
            'name' => 'Bushing Second',
            'units_assy' => 3,
            'ipl_num' => '1-110',
            'bush_ipl_num' => '1-100',
            'is_bush' => true,
        ]);
        $woBushing = WoBushing::query()->create(['workorder_id' => $workorder->id]);
        WoBushingLine::query()->create([
            'wo_bushing_id' => $woBushing->id,
            'workorder_id' => $workorder->id,
            'component_id' => $bushingA->id,
            'qty' => 2,
            'qty_remaining' => 2,
            'sort_order' => 1,
        ]);
        WoBushingLine::query()->create([
            'wo_bushing_id' => $woBushing->id,
            'workorder_id' => $workorder->id,
            'component_id' => $bushingB->id,
            'qty' => 1,
            'qty_remaining' => 1,
            'sort_order' => 2,
        ]);

        Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'KIT-PN-50A',
            'name' => 'Kit Same Numeric A',
            'ipl_num' => '2-50A',
            'units_assy' => 1,
            'kit' => true,
        ]);
        Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'KIT-PN-50B',
            'name' => 'Kit Same Numeric B',
            'ipl_num' => '2-50B',
            'units_assy' => 2,
            'kit' => true,
        ]);
        Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'KIT-PN-60',
            'name' => 'Kit Other',
            'ipl_num' => '2-60',
            'units_assy' => 1,
            'kit' => true,
        ]);
        Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'KIT-BUSH-PN-80',
            'name' => 'Kit Bushing Included',
            'ipl_num' => '2-80',
            'units_assy' => 1,
            'kit' => true,
            'is_bush' => true,
        ]);
        Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'KIT-E-PN-70',
            'name' => 'Kit Extra',
            'ipl_num' => '2-70',
            'units_assy' => 1,
            'kit_e' => true,
        ]);

        $bushingResponse = $this->actingAs($admin)->get(route('tdrs.bushingPrlForm', ['id' => $workorder->id]));
        $bushingResponse->assertOk();
        $bushingResponse->assertSee('PARTS REPLACEMENT LIST');
        $bushingResponse->assertDontSee('BUSHING PARTS REPLACEMENT LIST');
        $bushingResponse->assertSee('const PRINT_SETTINGS_PROFILE = "prl";', false);
        $bushingResponse->assertDontSee('BUSH-PN-100')->assertDontSee('BUSH-PN-110');
        $this->assertCount(0, $bushingResponse->viewData('ordersParts'));
        $bushResponse = $this->get(route('tdrs.bushPrlForm', $workorder))->assertOk();
        $this->assertCount(0, $bushResponse->viewData('ordersParts'));

        $kitResponse = $this->actingAs($admin)->get(route('tdrs.kitForm', ['id' => $workorder->id]));
        $kitResponse->assertOk();
        $kitResponse->assertDontSee('system-print-qr');
        $kitResponse->assertSee('PARTS REPLACEMENT LIST');
        $kitResponse->assertViewHas('printSettingsProfile', 'kit');
        $kitResponse->assertSee('const PRINT_SETTINGS_PROFILE = "kit";', false);
        $kitResponse->assertDontSee('KIT PARTS REPLACEMENT LIST');
        $kitResponse->assertDontSee('2<br />' . "\n" . '2', false);
        $kitResponse->assertSee('50A');
        $kitResponse->assertSee('50B');
        $kitResponse->assertSee('KIT-PN-50A');
        $kitResponse->assertSee('KIT-PN-50B');
        $kitResponse->assertViewHas('ordersParts', function ($rows): bool {
            $row = collect($rows)->first(fn (array $candidate): bool =>
                collect($candidate['kit_component_options'] ?? [])->contains(
                    fn (array $option): bool => ($option['part_number'] ?? null) === 'KIT-PN-50A'
                )
            );

            return (int) ($row['qty'] ?? 0) === 2
                && collect($row['kit_component_options'] ?? [])->pluck('part_number')->all() === [
                    'KIT-PN-50A',
                    'KIT-PN-50B',
                ];
        });
        $kitResponse->assertSee('KIT-PN-60');
        $kitResponse->assertSee('KIT-BUSH-PN-80');
        $kitResponse->assertViewHas('ordersParts', function ($rows): bool {
            $kitBushing = collect($rows)->first(
                fn (array $row): bool => ($row['component']['part_number'] ?? null) === 'KIT-BUSH-PN-80'
            );

            // No bushing variant was selected for this family yet.
            return $kitBushing !== null && ! empty($kitBushing['prl_crossed_out']);
        });
        $kitResponse->assertSee('EXTRA PARTS');
        $kitResponse->assertSee('BUSH-PN-100')->assertSee('BUSH-PN-110');
        $extra = collect($kitResponse->viewData('ordersParts'))->firstWhere('prl_bushing_group', '1-100');
        $this->assertNotNull($extra);
        $this->assertSame(3, (int) $extra['qty']);
        $this->assertSame([2, 1], collect($extra['prl_part_numbers'])->pluck('qty')->all());
        $this->assertSame(1, substr_count($kitResponse->getContent(), 'data-prl-bushing-group="1-100"'));
        $kitResponse->assertSee('KIT-E-PN-70');
        $kitResponse->assertSee('<h6>KIT</h6>', false);

        $showResponse = $this->actingAs($admin)->get(route('tdrs.show', $workorder->id));
        $showResponse->assertOk();
        $showResponse->assertSee(route('tdrs.kitForm', ['id' => $workorder->id]), false);
        $showResponse->assertDontSee(route('tdrs.bushPrlForm', ['id' => $workorder->id]), false);
        $showResponse->assertDontSee(route('tdrs.bushingPrlForm', ['id' => $workorder->id]), false);
        // Order is asserted via the buttons' route URLs rather than their text
        // labels: labels like "Log Card" recur many times across the page (tabs,
        // modals, inline scripts), which makes label-based ordered matching jump
        // to the wrong occurrence. Only URLs that appear exactly once are used as
        // anchors — Log Card / KIT / PRL URLs are echoed in more than
        // one place (their presence is asserted separately above).
        $showResponse->assertSeeInOrder([
            route('tdrs.tdrForm', ['id' => $workorder->id]),
            route('rm_reports.rmRecordForm', ['id' => $workorder->id]),
            route('tdrs.specProcessFormEmp', ['id' => $workorder->id]),
            route('tdrs.serviceBulletinLog', ['workorder' => $workorder->id]),
            route('tdrs.ndtStd', ['workorder_id' => $workorder->id]),
            route('tdrs.cadStd', ['workorder_id' => $workorder->id]),
            route('tdrs.stressStd', ['workorder_id' => $workorder->id]),
            route('tdrs.paintStd', ['workorder_id' => $workorder->id]),
        ], false);
        $this->assertSame(0, (int) $showResponse->viewData('bushingPrlCount'));
        $bushingResponse->assertSee('`prlForm_print_settings:${PRINT_SETTINGS_PROFILE}`', false);
        $bushingResponse->assertSee('prl-print-paginator.js', false);
        $bushingResponse->assertSee("PRINT_SETTINGS_LAYOUT_VERSION = 'prl-family-height-v3'", false);
        $bushingResponse->assertDontSee('id="prlTableRows"', false);

        $bushSettings = json_encode(['tableFontSize' => '12px']);
        $prlSettings = json_encode(['tableFontSize' => '14px']);
        foreach ([
            'prlForm_print_settings:bush-prl' => $bushSettings,
            'prlForm_print_settings:prl' => $prlSettings,
        ] as $key => $value) {
            $this->actingAs($admin)->postJson(route('user-ui-settings.store'), [
                'scope' => 'browser-storage',
                'key' => $key,
                'value' => $value,
            ])->assertOk();
        }

        $savedPrintSettings = UserUiSetting::query()
            ->where('user_id', $admin->id)
            ->where('scope', 'browser-storage')
            ->whereIn('key', [
                'prlForm_print_settings:bush-prl',
                'prlForm_print_settings:prl',
            ])
            ->pluck('value', 'key');
        $this->assertSame($bushSettings, $savedPrintSettings->get('prlForm_print_settings:bush-prl'));
        $this->assertSame($prlSettings, $savedPrintSettings->get('prlForm_print_settings:prl'));
    }

    public function test_kit_form_repeats_bushing_prl_original_oversize_selection(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id, 'instruction_id' => $this->createOverhaulInstruction()->id]);
        $manualId = $workorder->unit->manual_id;
        $orderNew = Necessary::query()->firstOrCreate(['name' => 'Order New']);
        $damaged = Code::query()->firstOrCreate(['name' => 'Damaged'], ['code' => 'DMG']);

        $prlKitComponent = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'KIT-PRL-CROSSED',
            'name' => 'KIT part also in PRL',
            'ipl_num' => '7-10',
            'kit' => true,
        ]);
        $bushingKitComponent = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'KIT-BUSH-SHARED-PN',
            'name' => 'KIT original bushing',
            'ipl_num' => '7-20',
            'bush_ipl_num' => '7-20',
            'kit' => true,
            'is_bush' => true,
        ]);
        $unselectedBushingKitComponent = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'KIT-BUSH-SHARED-PN',
            'name' => 'KIT bushing from another unselected group',
            'ipl_num' => '7-25',
            'bush_ipl_num' => '7-25',
            'kit' => true,
            'is_bush' => true,
        ]);
        $untouchedKitComponent = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'KIT-NOT-CROSSED',
            'name' => 'KIT-only part',
            'ipl_num' => '7-30',
            'kit' => true,
        ]);
        $inspectedComponent = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'INSPECTED-FOR-PRL',
            'name' => 'Inspected part',
            'ipl_num' => '8-10',
        ]);
        Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $inspectedComponent->id,
            'order_component_id' => $prlKitComponent->id,
            'codes_id' => $damaged->id,
            'necessaries_id' => $orderNew->id,
            'qty' => 1,
        ]);

        $selectedBushing = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'KIT-BUSH-OVERSIZE-SELECTED',
            'name' => 'Selected oversize bushing',
            'ipl_num' => '7-21',
            'bush_ipl_num' => '7-20',
            'kit' => true,
            'is_bush' => true,
        ]);
        $woBushing = WoBushing::query()->create(['workorder_id' => $workorder->id]);
        WoBushingLine::query()->create([
            'wo_bushing_id' => $woBushing->id,
            'workorder_id' => $workorder->id,
            'component_id' => $selectedBushing->id,
            'qty' => 1,
            'qty_remaining' => 1,
            'do_not_order' => false,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.kitForm', $workorder));

        $response
            ->assertOk()
            ->assertViewHas('ordersParts', function ($rows) use ($prlKitComponent, $untouchedKitComponent): bool {
                $rows = collect($rows);
                $prlRow = $rows->first(fn (array $row): bool => (int) ($row['component']['id'] ?? 0) === $prlKitComponent->id);
                $untouchedRow = $rows->first(fn (array $row): bool => (int) ($row['component']['id'] ?? 0) === $untouchedKitComponent->id);
                $selectedBushingGroup = $rows->firstWhere('prl_bushing_group', '7-20');
                $unselectedBushingGroup = $rows->firstWhere('prl_bushing_group', '7-25');
                $selectedOptions = collect($selectedBushingGroup['prl_part_numbers'] ?? [])->keyBy('part_number');

                return empty($prlRow['prl_crossed_out'])
                    && empty($untouchedRow['prl_crossed_out'])
                    && empty($selectedBushingGroup['prl_crossed_out'])
                    && ! empty($selectedOptions->get('KIT-BUSH-SHARED-PN')['crossed_out'])
                    && empty($selectedOptions->get('KIT-BUSH-OVERSIZE-SELECTED')['crossed_out'])
                    && ! empty($unselectedBushingGroup['prl_crossed_out']);
            })
            ->assertSee('KIT-PRL-CROSSED')
            ->assertSee('KIT-BUSH-SHARED-PN')
            ->assertSee('KIT-BUSH-OVERSIZE-SELECTED')
            ->assertSee('KIT-NOT-CROSSED');

        // An unselected bushing family remains visible and crossed out until a variant is chosen.
        $this->assertSame(1, substr_count($response->getContent(), 'data-prl-crossed-out="1"'));
        $this->assertSame(2, substr_count($response->getContent(), 'data-prl-part-number-crossed-out="1"'));
    }

    public function test_kit_position_can_be_manually_crossed_out_and_restored_per_component(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id, 'instruction_id' => $this->createOverhaulInstruction()->id]);
        $manualId = (int) $workorder->unit->manual_id;

        $base = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'NAS1149C0363R',
            'name' => 'Washer',
            'ipl_num' => '4-1190',
            'units_assy' => 1,
            'kit' => true,
        ]);
        $variant = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'NAS1149C0332R',
            'name' => 'Washer',
            'ipl_num' => '4-1190A',
            'units_assy' => 1,
            'kit' => true,
        ]);

        $this->actingAs($admin)
            ->patchJson(route('tdrs.kit-crossouts.update', [
                'workorder' => $workorder,
                'component' => $variant,
            ]), ['crossed_out' => true])
            ->assertOk()
            ->assertJson([
                'component_id' => $variant->id,
                'crossed_out' => true,
            ]);

        $this->assertDatabaseHas('workorder_kit_prl_crossouts', [
            'workorder_id' => $workorder->id,
            'component_id' => $variant->id,
            'created_by_user_id' => $admin->id,
        ]);

        $response = $this->actingAs($admin)->get(route('tdrs.kitForm', ['id' => $workorder->id]));

        $response
            ->assertOk()
            ->assertViewHas('ordersParts', function ($rows) use ($base, $variant): bool {
                $row = collect($rows)->first(function (array $candidate) use ($base): bool {
                    return collect($candidate['kit_component_options'] ?? [])->contains(
                        fn (array $option): bool => (int) ($option['component_id'] ?? 0) === $base->id
                    );
                });
                $options = collect($row['kit_component_options'] ?? [])->keyBy('component_id');

                return empty($row['prl_crossed_out'])
                    && empty($options->get($base->id)['manual_crossed_out'])
                    && empty($options->get($base->id)['crossed_out'])
                    && ! empty($options->get($variant->id)['manual_crossed_out'])
                    && ! empty($options->get($variant->id)['crossed_out']);
            });
        $content = $response->getContent();
        $this->assertMatchesRegularExpression(
            '/data-kit-prl-component-id="'.$base->id.'"[^>]*data-kit-prl-manual-crossed-out="0"[^>]*data-kit-prl-toggle-url=/s',
            $content
        );
        $this->assertMatchesRegularExpression(
            '/data-kit-prl-component-id="'.$variant->id.'"[^>]*data-kit-prl-manual-crossed-out="1"[^>]*data-kit-prl-toggle-url=/s',
            $content
        );
        $response->assertSee('kit-manual-crossouts.js', false);

        $this->actingAs($admin)
            ->patchJson(route('tdrs.kit-crossouts.update', [
                'workorder' => $workorder,
                'component' => $variant,
            ]), ['crossed_out' => false])
            ->assertOk()
            ->assertJson(['crossed_out' => false]);

        $this->assertDatabaseMissing('workorder_kit_prl_crossouts', [
            'workorder_id' => $workorder->id,
            'component_id' => $variant->id,
        ]);

        $nonKit = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'NOT-IN-KIT',
            'name' => 'Not a KIT part',
            'ipl_num' => '4-9999',
            'kit' => false,
        ]);
        $this->actingAs($admin)
            ->patchJson(route('tdrs.kit-crossouts.update', [
                'workorder' => $workorder,
                'component' => $nonKit,
            ]), ['crossed_out' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('component');
    }

    public function test_kit_position_remains_manually_controllable_when_part_is_also_in_prl(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id, 'instruction_id' => $this->createOverhaulInstruction()->id]);
        $manualId = (int) $workorder->unit->manual_id;
        $orderNew = Necessary::query()->firstOrCreate(['name' => 'Order New']);
        $damaged = Code::query()->firstOrCreate(['name' => 'Damaged'], ['code' => 'DMG']);
        $kitComponent = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'AUTO-CROSSED-KIT',
            'name' => 'Automatic KIT cross-out',
            'ipl_num' => '4-1190A',
            'kit' => true,
        ]);
        $inspectedComponent = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'INSPECTED-KIT-SOURCE',
            'name' => 'Inspected source',
            'ipl_num' => '4-1191',
        ]);
        Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $inspectedComponent->id,
            'order_component_id' => $kitComponent->id,
            'codes_id' => $damaged->id,
            'necessaries_id' => $orderNew->id,
            'qty' => 1,
        ]);
        WorkorderKitPrlCrossout::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $kitComponent->id,
            'created_by_user_id' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->patchJson(route('tdrs.kit-crossouts.update', [
                'workorder' => $workorder,
                'component' => $kitComponent,
            ]), ['crossed_out' => false])
            ->assertOk();

        $response = $this->actingAs($admin)->get(route('tdrs.kitForm', ['id' => $workorder->id]));
        $content = $response->getContent();

        $response->assertOk();
        $this->assertDoesNotMatchRegularExpression(
            '/data-kit-prl-component-id="'.$kitComponent->id.'"[^>]*data-kit-prl-controller-crossed-out="1"/s',
            $content
        );
        $this->assertMatchesRegularExpression(
            '/data-kit-prl-component-id="'.$kitComponent->id.'"[^>]*data-kit-prl-controller-crossed-out="0"[^>]*data-kit-prl-toggle-url=/s',
            $content
        );
        $this->assertDatabaseMissing('workorder_kit_prl_crossouts', [
            'workorder_id' => $workorder->id,
            'component_id' => $kitComponent->id,
        ]);
    }

    public function test_kit_bushing_section_prints_all_bushings_crossed_out_when_none_are_ordered(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id, 'instruction_id' => $this->createOverhaulInstruction()->id]);

        Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'BUSH-NONE-100',
            'name' => 'Initial Bushing',
            'ipl_num' => '8-230',
            'bush_ipl_num' => '8-230',
            'units_assy' => 2,
            'is_bush' => true,
        ]);
        Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'BUSH-NONE-110',
            'name' => 'Oversize Bushing',
            'ipl_num' => '8-231',
            'bush_ipl_num' => '8-230',
            'units_assy' => 1,
            'is_bush' => true,
        ]);

        $this->actingAs($admin)->get(route('tdrs.prlForm', $workorder))->assertOk()->assertViewHas('ordersParts', fn ($rows) => count($rows) === 0);
        $response = $this->get(route('tdrs.kitForm', ['id' => $workorder->id]));

        $response->assertOk();
        $response->assertSee('BUSH-NONE-100');
        $response->assertSee('BUSH-NONE-110');
        $this->assertSame(1, substr_count($response->getContent(), 'data-prl-bushing-group="8-230"'));
        $this->assertSame(1, substr_count($response->getContent(), 'data-prl-crossed-out="1"'));
        $this->assertSame(2, substr_count($response->getContent(), 'data-prl-part-number-crossed-out="1"'));

        $showResponse = $this->actingAs($admin)->get(route('tdrs.show', $workorder->id));

        $showResponse->assertOk();
        $showResponse->assertDontSee(route('tdrs.prlForm', ['id' => $workorder->id]), false);
        $showResponse->assertDontSee(route('tdrs.kitForm', ['id' => $workorder->id]), false);
        $showResponse->assertViewHas('kitPrlCount', 0);
        $showResponse->assertDontSee(route('tdrs.bushPrlForm', ['id' => $workorder->id]), false);
        $showResponse->assertViewHas('bushingPrlCount', 0);
    }

    public function test_kit_bushing_section_crosses_out_selected_do_not_order_bushing(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id, 'instruction_id' => $this->createOverhaulInstruction()->id]);

        $ordered = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'BUSH-ORDERED',
            'name' => 'Ordered bushing',
            'ipl_num' => '8-230',
            'bush_ipl_num' => '8-230',
            'units_assy' => 2,
            'is_bush' => true,
        ]);
        $reused = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'BUSH-REUSED',
            'name' => 'Reused bushing',
            'ipl_num' => '8-231',
            'bush_ipl_num' => '8-230',
            'units_assy' => 1,
            'is_bush' => true,
        ]);
        $woBushing = WoBushing::query()->create(['workorder_id' => $workorder->id]);
        foreach ([
            [$ordered, 2, false],
            [$reused, 1, true],
        ] as $index => [$component, $qty, $doNotOrder]) {
            WoBushingLine::query()->create([
                'wo_bushing_id' => $woBushing->id,
                'workorder_id' => $workorder->id,
                'component_id' => $component->id,
                'qty' => $qty,
                'qty_remaining' => $qty,
                'do_not_order' => $doNotOrder,
                'sort_order' => $index,
            ]);
        }

        $this->actingAs($admin)->get(route('tdrs.prlForm', $workorder))->assertOk()->assertViewHas('ordersParts', fn ($rows) => count($rows) === 0);
        $response = $this->get(route('tdrs.kitForm', ['id' => $workorder->id]));

        $response->assertOk();
        $response->assertSee('BUSH-ORDERED');
        $response->assertSee('BUSH-REUSED');
        $this->assertMatchesRegularExpression(
            '/data-prl-component-id="'.$ordered->id.'"(?![^>]*data-prl-part-number-crossed-out)[^>]*>BUSH-ORDERED/s',
            $response->getContent()
        );
        $this->assertMatchesRegularExpression(
            '/data-prl-component-id="'.$reused->id.'"[^>]*data-prl-part-number-crossed-out="1"[^>]*>BUSH-REUSED/s',
            $response->getContent()
        );
        $this->assertMatchesRegularExpression(
            '/data-prl-option-qty="2"[^>]*>2<\/span>/s',
            $response->getContent()
        );
    }

    public function test_bushing_prl_omits_selected_bushing_already_in_kit(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id, 'instruction_id' => $this->createOverhaulInstruction()->id]);

        $kitBushing = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'BUSH-IN-KIT',
            'name' => 'Bushing supplied with KIT',
            'ipl_num' => '8-240',
            'bush_ipl_num' => '8-240',
            'units_assy' => 2,
            'is_bush' => true,
            'kit' => true,
        ]);
        $outsideKit = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'BUSH-OUTSIDE-KIT',
            'name' => 'Bushing ordered separately',
            'ipl_num' => '8-250',
            'bush_ipl_num' => '8-250',
            'units_assy' => 1,
            'is_bush' => true,
        ]);
        $woBushing = WoBushing::query()->create(['workorder_id' => $workorder->id]);
        foreach ([$kitBushing, $outsideKit] as $index => $component) {
            WoBushingLine::query()->create([
                'wo_bushing_id' => $woBushing->id,
                'workorder_id' => $workorder->id,
                'component_id' => $component->id,
                'qty' => 1,
                'qty_remaining' => 1,
                'do_not_order' => false,
                'sort_order' => $index + 1,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('tdrs.prlForm', $workorder))->assertOk();
        $this->assertCount(0, $response->viewData('ordersParts'));
        $rows = app(\App\Http\Controllers\Admin\TdrPrintFormController::class)->prlRows($workorder);
        $options = $rows->flatMap(fn ($row) => $row['prl_part_numbers'] ?? []);
        $this->assertSame([$outsideKit->id], $options->pluck('component_id')->all());
        $this->assertSame(1, (int) $rows->sum('qty'));
        $kit = $this->get(route('tdrs.kitForm', $workorder))->assertOk();
        $kit->assertSee('BUSH-IN-KIT')->assertSee('BUSH-OUTSIDE-KIT');
        $this->assertSame(1, substr_count($kit->getContent(), '>BUSH-IN-KIT</span>'));
        $this->assertSame(1, substr_count($kit->getContent(), '>BUSH-OUTSIDE-KIT</span>'));
    }

    public function test_kit_bushing_section_groups_initial_and_oversize_part_numbers_in_one_cell(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id, 'instruction_id' => $this->createOverhaulInstruction()->id]);
        $partNumbers = [
            'BUSH-GROUP-INITIAL',
            'BUSH-GROUP-OS-1',
            'BUSH-GROUP-OS-2',
            'BUSH-GROUP-OS-3',
        ];
        $components = collect($partNumbers)->map(function (string $partNumber, int $index) use ($workorder): Component {
            return Component::query()->create([
                'manual_id' => $workorder->unit->manual_id,
                'part_number' => $partNumber,
                'name' => 'Grouped Bushing ' . $index,
                'ipl_num' => '8-' . (230 + $index),
                'bush_ipl_num' => '8-230',
                'units_assy' => 2,
                'is_bush' => true,
            ]);
        });
        Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'BUSH-GROUP-OS-3',
            'name' => 'Grouped Bushing duplicate PN',
            'ipl_num' => '8-234',
            'bush_ipl_num' => '8-230',
            'units_assy' => 2,
            'is_bush' => true,
        ]);
        $woBushing = WoBushing::query()->create(['workorder_id' => $workorder->id]);
        WoBushingLine::query()->create([
            'wo_bushing_id' => $woBushing->id,
            'workorder_id' => $workorder->id,
            'component_id' => $components->last()->id,
            'qty' => 2,
            'qty_remaining' => 2,
            'sort_order' => 1,
        ]);

        $this->actingAs($admin)->get(route('tdrs.prlForm', $workorder))->assertOk()->assertViewHas('ordersParts', fn ($rows) => count($rows) === 0);
        $response = $this->get(route('tdrs.kitForm', ['id' => $workorder->id]));
        $content = $response->getContent();

        $response->assertOk();
        $this->assertSame(1, substr_count($content, 'data-prl-bushing-group="8-230"'));
        $this->assertSame(3, substr_count($content, 'data-prl-part-number-crossed-out="1"'));
        $this->assertMatchesRegularExpression(
            '/<div class="col-3 prl-col-part[^>]*>.*?BUSH-GROUP-INITIAL.*?BUSH-GROUP-OS-1.*?BUSH-GROUP-OS-2.*?BUSH-GROUP-OS-3.*?<\/div>/s',
            $content
        );
        $this->assertMatchesRegularExpression(
            '/class="[^"]*prl-part-number-line[^"]*"[^>]*>BUSH-GROUP-OS-3<\/span>/',
            $content
        );
        $this->assertSame(1, substr_count($content, '>BUSH-GROUP-OS-3</span>'));
        $this->assertSame(1, substr_count($content, 'data-prl-option-qty="2"'));
        $this->assertSame(3, substr_count($content, 'data-prl-option-qty-empty="1"'));
    }

    public function test_kit_form_groups_db_choice_items_without_summing_qty(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'KIT-CHOICE-' . uniqid()]);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => $this->createOverhaulInstruction()->id,
        ]);

        $components = collect([
            ['1-320', '170-70165-901'],
            ['1-321', '6620A0001-01RS01'],
            ['1-321A', '6620A0001-01RS02'],
        ])->map(function (array $part) use ($manual): Component {
            [$ipl, $partNumber] = $part;

            return Component::query()->create([
                'manual_id' => $manual->id,
                'part_number' => $partNumber,
                'name' => 'BEARING, SPHERICAL',
                'ipl_num' => $ipl,
                'units_assy' => 1,
                'kit' => true,
                // Explicit Part Groups replaces the retired legacy field.
            ]);
        });

        $this->actingAs($admin)->postJson(route('manuals.part-groups.store', $manual), [
            'name' => 'Spherical Bearing', 'type' => 'alternative_pn',
            'component_ids' => $components->pluck('id')->all(),
            'default_component_id' => $components->first()->id,
            'applies_to' => ['prl', 'ndt', 'cad', 'stress', 'paint'],
        ])->assertOk();

        $kitResponse = $this->actingAs($admin)->get(route('tdrs.kitForm', ['id' => $workorder->id]));

        $kitResponse->assertOk();
        $kitResponse->assertViewHas('ordersParts', function ($rows) use ($components): bool {
            $row = collect($rows)->first(fn (array $candidate): bool =>
                (int) ($candidate['component']['id'] ?? 0) === $components->first()->id
            );

            return collect($row['kit_component_options'] ?? [])->pluck('component_id')->all()
                === $components->pluck('id')->all();
        });
        foreach (['320', '321', '321A', '170-70165-901', '6620A0001-01RS01', '6620A0001-01RS02'] as $value) {
            $kitResponse->assertSee($value);
        }
        $this->assertSame(1, substr_count($kitResponse->getContent(), 'BEARING, SPHERICAL'));
        $kitResponse->assertDontSee('<h6>3</h6>', false);

        $showResponse = $this->actingAs($admin)->get(route('tdrs.show', $workorder->id));

        $showResponse->assertOk();
        $showResponse->assertSee(route('tdrs.kitForm', ['id' => $workorder->id]), false);
        $showResponse->assertSee('>1</span>', false);
    }

    public function test_kit_form_auto_ipl_variant_groups_without_summing_qty(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['number' => 'KIT-AUTO-' . uniqid()]);
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => $this->createOverhaulInstruction()->id,
        ]);

        $components = collect([
            ['1-130', 'MS15001-1'],
            ['1-130A', 'AS15001-1P'],
        ])->map(function (array $part) use ($manual): Component {
            [$ipl, $partNumber] = $part;

            return Component::query()->create([
                'manual_id' => $manual->id,
                'part_number' => $partNumber,
                'name' => 'FITTING, LUBRICATION',
                'ipl_num' => $ipl,
                'units_assy' => 3,
                'kit' => true,
            ]);
        });

        $kitResponse = $this->actingAs($admin)->get(route('tdrs.kitForm', ['id' => $workorder->id]));

        $kitResponse->assertOk();
        $kitResponse->assertViewHas('ordersParts', function ($rows) use ($components): bool {
            $row = collect($rows)->first(fn (array $candidate): bool =>
                (int) ($candidate['component']['id'] ?? 0) === $components->first()->id
            );

            return (int) ($row['qty'] ?? 0) === 3
                && collect($row['kit_component_options'] ?? [])->pluck('component_id')->all()
                    === $components->pluck('id')->all();
        });
        foreach (['130', '130A', 'MS15001-1', 'AS15001-1P'] as $value) {
            $kitResponse->assertSee($value);
        }
        $kitResponse->assertDontSee('<h6>6</h6>', false);
    }

    public function test_manual_parts_can_assign_kit_choice_group_in_bulk_and_csv_skips_existing_ipl(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'instruction_id' => $this->createOverhaulInstruction()->id,
        ]);

        $parts = collect([
            ['1-320', '170-70165-901'],
            ['1-321', '6620A0001-01RS01'],
            ['1-321A', '6620A0001-01RS02'],
        ])->map(fn (array $row): Component => Component::query()->create([
            'manual_id' => $manual->id,
            'ipl_num' => $row[0],
            'part_number' => $row[1],
            'name' => 'BEARING, SPHERICAL',
            'units_assy' => 1,
            'kit' => true,
        ]));

        $response = $this->actingAs($admin)->postJson(route('manuals.part-groups.store', $manual), [
            'name' => 'Spherical Bearing', 'type' => 'alternative_pn',
            'component_ids' => $parts->pluck('id')->all(),
            'default_component_id' => $parts->first()->id,
            'applies_to' => ['prl', 'ndt', 'cad', 'stress', 'paint'],
        ]);
        $response->assertOk()->assertJsonPath('success', true);

        $csv = implode("\n", [
            'part_number,name,ipl_num,kit',
            '170-70165-901,BEARING SPHERICAL UPDATED,1-320,1',
        ]);

        $csvResponse = $this->actingAs($admin)->postJson(route('components.upload-csv'), [
            'manual_id' => $manual->id,
            'csv_file' => $this->makeUploadedFile('parts.csv', $csv, 'text/csv'),
        ]);

        $csvResponse->assertOk();
        $csvResponse->assertJsonPath('success', true);
        $csvResponse->assertJsonPath('create_count', 0);
        $csvResponse->assertJsonPath('update_count', 0);
        $csvResponse->assertJsonPath('skip_count', 1);
        $this->assertDatabaseHas('components', [
            'id' => $parts->first()->id,
            'name' => 'BEARING, SPHERICAL',
        ]);

        $manualResponse = $this->actingAs($admin)->get(route('manuals.show', ['manual' => $manual, 'tab' => 'parts']));

        $manualResponse->assertOk();
        $manualResponse->assertDontSee('manual-kit-choice-group-input', false);
        $manualResponse->assertDontSee('manual-kit-choice-group-apply', false);
        $manualResponse->assertSee('manual-part-groups-open', false);
        $manualResponse->assertDontSee("selectChoiceGroup(groupMarker.closest('tr'))", false);
        $manualResponse->assertDontSee('manual-part-choice-group-select', false);
        $manualResponse->assertDontSee('>Grouped<', false);

        $kitResponse = $this->actingAs($admin)->get(route('tdrs.kitForm', ['id' => $workorder->id]));

        $kitResponse->assertOk();
        $kitResponse->assertSeeInOrder(['>320</span>', '>321</span>', '>321A</span>'], false);
        $this->assertSame(1, substr_count($kitResponse->getContent(), 'BEARING, SPHERICAL'));
    }

    public function test_tdr_show_renders_group_process_modal_for_groupable_process_details(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $manualId = $workorder->unit->manual_id;
        $suffix = uniqid();

        $processName = ProcessName::query()->create([
            'name' => 'Group Process Test ' . $suffix,
            'process_sheet_name' => 'CAD',
            'form_number' => 'GP-' . $suffix,
            'print_form' => true,
            'show_in_process_picker' => true,
        ]);
        $process = Process::query()->create([
            'process_names_id' => $processName->id,
            'process' => 'Grouped operation ' . $suffix,
        ]);
        ManualProcess::query()->create([
            'manual_id' => $manualId,
            'processes_id' => $process->id,
        ]);

        $firstComponent = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'GP-PN-1-' . $suffix,
            'name' => 'Group part one',
            'ipl_num' => '1-10',
        ]);
        $secondComponent = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'GP-PN-2-' . $suffix,
            'name' => 'Group part two',
            'ipl_num' => '1-20',
        ]);

        $firstTdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $firstComponent->id,
            'serial_number' => 'GP-SN-1-' . $suffix,
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $secondTdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $secondComponent->id,
            'serial_number' => 'GP-SN-2-' . $suffix,
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        foreach ([$firstTdr, $secondTdr] as $index => $tdr) {
            TdrProcess::query()->create([
                'tdrs_id' => $tdr->id,
                'process_names_id' => $processName->id,
                'processes' => [$process->id],
                'sort_order' => $index + 1,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('tdrs.show', $workorder->id));

        $response->assertOk();
        $response->assertSee('tdrGroupProcessModal', false);
        $response->assertSee('data-tdr-id="' . $firstTdr->id . '"', false);
        $response->assertSee('data-tdr-id="' . $secondTdr->id . '"', false);
        $response->assertSee('GP-PN-1-' . $suffix);
        $response->assertSee('GP-PN-2-' . $suffix);
    }

    public function test_group_process_form_filters_by_selected_tdr_ids(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $manualId = $workorder->unit->manual_id;
        $suffix = uniqid();

        $processName = ProcessName::query()->create([
            'name' => 'Selected Group Process ' . $suffix,
            'process_sheet_name' => 'CAD',
            'form_number' => 'SGP-' . $suffix,
            'print_form' => true,
            'show_in_process_picker' => true,
        ]);
        $process = Process::query()->create([
            'process_names_id' => $processName->id,
            'process' => 'Selected grouped operation ' . $suffix,
        ]);
        ManualProcess::query()->create([
            'manual_id' => $manualId,
            'processes_id' => $process->id,
        ]);

        $tdrs = collect([1, 2, 3])->map(function (int $number) use ($manualId, $workorder, $processName, $process, $suffix): Tdr {
            $component = Component::query()->create([
                'manual_id' => $manualId,
                'part_number' => 'SGP-PN-' . $number . '-' . $suffix,
                'name' => 'Selected group part ' . $number,
                'ipl_num' => '2-' . $number . '0',
            ]);
            $tdr = Tdr::query()->create([
                'workorder_id' => $workorder->id,
                'component_id' => $component->id,
                'serial_number' => 'SGP-SN-' . $number . '-' . $suffix,
                'qty' => 1,
                'use_tdr' => true,
                'use_process_forms' => true,
            ]);
            TdrProcess::query()->create([
                'tdrs_id' => $tdr->id,
                'process_names_id' => $processName->id,
                'processes' => [$process->id],
                'sort_order' => $number,
            ]);

            return $tdr;
        });

        $response = $this->actingAs($admin)->get(route('tdrs.show_group_forms', [
            'id' => $workorder->id,
            'processNameId' => $processName->id,
            'tdr_ids' => $tdrs->take(2)->pluck('id')->implode(','),
        ]));

        $response->assertOk();
        $response->assertSee('SGP-PN-1-' . $suffix);
        $response->assertSee('SGP-PN-2-' . $suffix);
        $response->assertDontSee('SGP-PN-3-' . $suffix);
    }

    public function test_machining_process_form_reserves_header_space_for_print_qr(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual(['lib' => '295']);
        $unit = $this->createUnit([
            'manual_id' => $manual->id,
            'part_number' => '4259A0000-02',
        ]);
        $workorder = $this->createWorkorder([
            'user_id' => $admin->id,
            'unit_id' => $unit->id,
            'number' => 107789,
            'serial_number' => '00762',
        ]);
        $component = Component::query()->create([
            'manual_id' => $manual->id,
            'part_number' => '2821-0067',
            'name' => 'PIN PINTLE',
            'ipl_num' => '9-550',
        ]);
        $processName = ProcessName::query()->create([
            'name' => 'Machining',
            'process_sheet_name' => 'MACHINING',
            'form_number' => '018',
            'print_form' => true,
            'show_in_process_picker' => true,
        ]);
        $process = Process::query()->create([
            'process_names_id' => $processName->id,
            'process' => 'CMM 32-11-15',
        ]);

        ManualProcess::query()->create([
            'manual_id' => $manual->id,
            'processes_id' => $process->id,
        ]);

        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'SN L 1556',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $tdrProcess = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'processes' => [$process->id],
            'requires_fig' => true,
            'sort_order' => 1,
        ]);

        $response = $this->actingAs($admin)->get(route('tdr-processes.show', [
            'tdr_process' => $tdrProcess->id,
            'process_id' => $process->id,
            'omit_form_header_date' => 1,
        ]));

        $response->assertOk();
        $response->assertSee('MACHINING PROCESS SHEET');
        $response->assertSee($admin->selection_name.' (lib: 295)');
        $response->assertSee('process-sheet-title-row--machining', false);
        $response->assertSee('const hostSelector = ".process-sheet-title-row--machining";', false);
        $response->assertSee('display: grid !important;', false);
        $response->assertSee('grid-template-columns: minmax(0, 1fr) minmax(0, auto);', false);
        $response->assertSee('padding-right: var(--process-header-qr-clearance, calc(var(--print-mark-qr-size, 40px) + 8mm));', false);
        $response->assertSee('max-width: 240px;', false);
        $response->assertSee('--print-mark-qr-size: 40px;', false);
        $response->assertSee('system-print-qr', false);
        $response->assertSee('margin-left: 1ch;', false);
        $response->assertSee('top: .12em;', false);

        $legacyPrintMark = PrintMark::query()->create([
            'token' => 'LEGACYFIG234',
            'workorder_id' => $workorder->id,
            'workorder_number' => 'W' . $workorder->number,
            'form_name' => 'CADMIUM PLATING',
            'requirement_warnings' => [],
            'printed_by_name' => 'Admin User',
            'printed_at' => now(),
        ]);

        $this->get(route('print-mark.show', $legacyPrintMark->token))
            ->assertOk()
            ->assertSee('Missing required FIG')
            ->assertSee('print-mark-warning', false);
    }

    private function tdrScript($response, string $file): string
    {
        $response->assertSee(asset('js/tdrs/show/'.$file), false);
        return file_get_contents(public_path('js/tdrs/show/'.$file));
    }

    private function htmlBetween(string $html, string $startNeedle, string $endNeedle): string
    {
        $start = strpos($html, $startNeedle);
        $this->assertNotFalse($start, "Start marker [{$startNeedle}] not found.");

        $end = strpos($html, $endNeedle, $start + strlen($startNeedle));
        $this->assertNotFalse($end, "End marker [{$endNeedle}] not found.");

        return substr($html, $start, $end - $start);
    }
}
