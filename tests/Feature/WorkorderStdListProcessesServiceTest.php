<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\Condition;
use App\Models\Instruction;
use App\Models\ProcessName;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Services\WorkorderStdListProcessesService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class WorkorderStdListProcessesServiceTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsDomainData;

    public function test_library_setting_is_applied_to_new_workorders_or_an_explicit_upgrade(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manager = $this->createUserWithRole('Manager');
        $instruction = Instruction::where('name', 'Repair')->firstOrFail();
        $workorder = $this->createWorkorder(['instruction_id' => $instruction->id, 'user_id' => $admin->id]);
        $closed = $this->createWorkorder(['instruction_id' => $instruction->id]);
        $closed->forceFill(['done_at' => '2026-12-01'])->save();
        $processName = ProcessName::firstOrCreate(['name' => 'STD NDT List'], [
            'process_sheet_name' => 'NDT', 'form_number' => 'NDT',
        ]);
        Component::create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'STD-INSTRUCTION-NDT', 'name' => 'PIN', 'ipl_num' => '1-10',
            'units_assy' => 1, 'ndt_list' => true,
        ]);

        $this->assertTrue(Instruction::where('name', 'Overhaul')->firstOrFail()->use_std_processes);
        $this->assertFalse($instruction->fresh()->use_std_processes);
        $toggle = route('directories.toggle', ['directory' => 'instructions', 'id' => $instruction->id, 'field' => 'use_std_processes']);
        $form = route('tdrs.ndtStd', $workorder);

        $this->actingAs($manager)->patchJson($toggle)->assertForbidden();
        $this->actingAs($admin)->withSession([
            'auth.version' => (int) $admin->auth_version,
            'password_hash_web' => $admin->getAuthPassword(),
        ])->get(route('instructions.index'))->assertOk()->assertSee('Enable STD Review by default');
        $this->get($form)->assertForbidden();
        $this->assertNull($this->get(route('mains.show', $workorder))->assertOk()->viewData('stdListTdrProcesses'));

        $this->patchJson($toggle)->assertOk()->assertJsonPath('value', true);
        $this->get($form)->assertForbidden();
        $newWorkorder = $this->createWorkorder(['instruction_id' => $instruction->id]);
        $this->assertTrue($newWorkorder->usesStdReview());
        $this->get(route('workorders.std-workflow.preview', $workorder))->assertOk()->assertSee('Keep current workflow');
        $this->patch(route('workorders.std-workflow.apply', $workorder))->assertRedirect(route('tdrs.show', $workorder->id));
        $this->get($form)->assertOk()->assertSee('STD-INSTRUCTION-NDT');
        $this->get(route('mains.show', $workorder))->assertOk()->assertViewHas('stdListTdrProcesses');
        $this->getJson(route('quality.workorder', ['q' => $workorder->number]))
            ->assertOk()->assertJsonPath('workorder.std_processes', []);
        $row = $workorder->stdProcesses()->where('process_name_id', $processName->id)->sole();
        $row->update(['repair_order' => 'R-STD-TEST', 'date_start' => '2026-12-01']);

        $this->assertNull(app(WorkorderStdListProcessesService::class)->resolveForWorkorder($closed));
        $this->assertSame(0, $closed->stdProcesses()->count());

        $this->patchJson($toggle)->assertOk()->assertJsonPath('value', false);
        $this->get($form)->assertOk();
        $this->assertTrue($newWorkorder->fresh()->usesStdReview());
        $this->assertFalse($this->createWorkorder(['instruction_id' => $instruction->id])->usesStdProcesses());
        $this->assertSame('R-STD-TEST', $row->fresh()->repair_order);

        $this->patchJson($toggle)->assertOk()->assertJsonPath('value', true);
        $resolved = app(WorkorderStdListProcessesService::class)->resolveForWorkorder($workorder->fresh());
        $this->assertSame($row->id, $resolved->get('ndt')->id);
    }

    public function test_service_prefers_legacy_std_process_with_data_over_blank_new_carrier_row(): void
    {
        $instruction = $this->createOverhaulInstruction();
        $workorder = $this->createWorkorder([
            'instruction_id' => $instruction->id,
        ]);

        $processName = ProcessName::query()->create([
            'name' => 'STD Paint List',
            'process_sheet_name' => 'STD LIST',
            'form_number' => 'STD',
            'show_in_process_picker' => false,
        ]);

        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'LEGACY-STD-' . uniqid(),
            'name' => 'Legacy STD Component',
            'ipl_num' => '1-10',
            'eff_code' => 'ALL',
        ]);

        $legacyTdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'LEGACY-SN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $legacyProcess = TdrProcess::query()->create([
            'tdrs_id' => $legacyTdr->id,
            'process_names_id' => $processName->id,
            'date_start' => '2026-04-01',
            'date_finish' => '2026-04-05',
        ]);

        $carrierTdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => null,
            'serial_number' => 'NSN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => false,
        ]);

        TdrProcess::query()->create([
            'tdrs_id' => $carrierTdr->id,
            'process_names_id' => $processName->id,
        ]);

        $resolved = app(WorkorderStdListProcessesService::class)->resolveForWorkorder($workorder);

        $this->assertNotNull($resolved);
        $this->assertSame($legacyProcess->id, $resolved->get('paint')?->source_tdr_process_id);
        $this->assertSame('2026-04-01', $resolved->get('paint')?->date_start?->format('Y-m-d'));
        $this->assertSame('2026-04-05', $resolved->get('paint')?->date_finish?->format('Y-m-d'));
        $this->assertDatabaseHas('workorder_std_processes', [
            'workorder_id' => $workorder->id,
            'std_type' => 'paint',
            'process_name_id' => $processName->id,
            'source_tdr_process_id' => $legacyProcess->id,
        ]);
    }

    public function test_service_does_not_use_condition_tdr_as_std_list_carrier(): void
    {
        $instruction = $this->createOverhaulInstruction();
        $workorder = $this->createWorkorder([
            'instruction_id' => $instruction->id,
        ]);

        $processName = ProcessName::query()->create([
            'name' => 'STD NDT List',
            'process_sheet_name' => 'STD LIST',
            'form_number' => 'STD',
            'show_in_process_picker' => false,
        ]);

        $condition = Condition::query()->create([
            'name' => 'BUSHINGS WORN BEYOND LIMITS AS INDICATED ON PARTS LIST',
            'unit' => 1,
        ]);

        $conditionTdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => null,
            'conditions_id' => $condition->id,
            'description' => 'BUSHINGS WORN BEYOND LIMITS AS INDICATED ON PARTS LIST',
            'serial_number' => 'NSN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $wrongProcess = TdrProcess::query()->create([
            'tdrs_id' => $conditionTdr->id,
            'process_names_id' => $processName->id,
            'repair_order' => 'R8826',
            'date_start' => '2026-05-07',
        ]);

        $resolved = app(WorkorderStdListProcessesService::class)->resolveForWorkorder($workorder);

        $this->assertNotNull($resolved);
        $this->assertSame($wrongProcess->id, $resolved->get('ndt')?->source_tdr_process_id);
        $this->assertSame('R8826', $resolved->get('ndt')?->repair_order);
        $this->assertSame('2026-05-07', $resolved->get('ndt')?->date_start?->format('Y-m-d'));
        $this->assertDatabaseHas('workorder_std_processes', [
            'workorder_id' => $workorder->id,
            'std_type' => 'ndt',
            'process_name_id' => $processName->id,
            'source_tdr_process_id' => $wrongProcess->id,
            'repair_order' => 'R8826',
        ]);
    }
}
