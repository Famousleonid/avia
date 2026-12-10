<?php

namespace Tests\Feature;

use App\Models\{Component, ManualProcess, Process, ProcessName, Tdr, TdrProcess};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\{BuildsDomainData, TestCase};

class TdrProcessManualReferenceTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public static function sheets(): array
    {
        return [['STRESS RELIEF', 'Stress Relief'], ['OTHER', 'Cad plating'], ['NDT', 'NDT-1']];
    }

    /** @dataProvider sheets */
    public function test_part_forms_use_the_additional_manual(string $sheet, string $name): void
    {
        $admin = $this->createUserWithRole('Admin');
        $primary = $this->createManual(['number' => '32-18-33']);
        $partManual = $this->createManual(['number' => '32-18-34']);
        $primary->update(['additional_manual_ids' => [$partManual->id]]);
        $unit = $this->createUnit(['manual_id' => $primary->id, 'part_number' => 'D23189000-21']);
        $wo = $this->createWorkorder(['unit_id' => $unit->id, 'user_id' => $admin->id]);
        $part = Component::create([
            'manual_id' => $partManual->id, 'name' => 'AXLE, WHEEL',
            'part_number' => 'D60980-2', 'ipl_num' => '3-120B',
        ]);
        $tdr = Tdr::create([
            'workorder_id' => $wo->id, 'component_id' => $part->id,
            'serial_number' => '14U14', 'qty' => 1, 'use_process_forms' => true,
        ]);
        $processName = ProcessName::create([
            'name' => $name, 'process_sheet_name' => $sheet,
            'form_number' => 'QA', 'print_form' => true,
        ]);
        $selections = [];
        foreach ([1, 2] as $i) {
            $process = Process::create([
                'process_names_id' => $processName->id, 'process' => "Additional manual specification {$i}",
            ]);
            ManualProcess::create(['manual_id' => $partManual->id, 'processes_id' => $process->id]);
            $row = TdrProcess::create([
                'tdrs_id' => $tdr->id, 'process_names_id' => $processName->id,
                'processes' => [$process->id], 'sort_order' => $i,
                'in_traveler' => true, 'traveler_group' => 1, 'ignore_row' => false,
            ]);
            $selections[] = ['tdr_process_id' => $row->id, 'process_id' => $process->id];
        }
        $this->actingAs($admin);

        $singleUrl = route('tdr-processes.show', [
            'tdr_process' => $row->id, 'process_id' => $process->id,
        ]);
        $this->get($singleUrl)->assertOk()
            ->assertViewHas('manual_id', $partManual->id)
            ->assertSee('32-18-34')->assertDontSee('32-18-33')
            ->assertSee('D60980-2')->assertSee($process->process)
            ->assertSee('D23189000-21');

        $this->post(route('tdr-processes.combinedForm', $tdr->id), ['selections' => $selections])
            ->assertOk()->assertViewHas('manual_id', $partManual->id)
            ->assertSee('32-18-34')->assertDontSee('32-18-33')->assertSee('D60980-2');

        $this->get(route('tdr-processes.packageForms', [
            'tdrId' => $tdr->id, 'processes' => json_encode($selections),
        ]))->assertOk()->assertSee('32-18-34')->assertDontSee('32-18-33');

        $this->get(route('tdr-processes.travelerGroupStandardForm', [
            'tdrId' => $tdr->id, 'traveler_group' => 1,
        ]))->assertOk()->assertSee('32-18-34')->assertDontSee('32-18-33');

        $this->get(route('tdr-processes.travelForm', $tdr->id))
            ->assertOk()->assertSee('32-18-34')->assertDontSee('32-18-33');

        // Historical TDR references keep their part manual after catalogue archiving.
        $part->delete();
        $this->get($singleUrl)->assertOk()->assertSee('32-18-34')->assertDontSee('32-18-33');
        $this->assertSame($primary->id, $unit->fresh()->manual_id);
    }
}
