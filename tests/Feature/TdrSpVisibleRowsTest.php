<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\ProcessName;
use App\Models\Tdr;
use App\Models\TdrProcess;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class TdrSpVisibleRowsTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_both_sp_forms_match_visible_tdr_rows_and_keep_current_pin_processes(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['user_id' => $admin->id]);
        $ipl = 1000;
        $makeRow = function (string $pn, string $sn, array $flags = []) use ($wo, &$ipl): Tdr {
            $part = Component::create(['manual_id' => $wo->unit->manual_id,
                'ipl_num' => $pn === 'D64415' ? '2-330B' : '1-'.(++$ipl), 'part_number' => $pn, 'name' => $pn]);
            return Tdr::create(array_merge(['workorder_id' => $wo->id, 'component_id' => $part->id,
                'serial_number' => $sn, 'qty' => 1, 'use_tdr' => true, 'use_process_forms' => true], $flags));
        };
        $cylinder = $makeRow('D60945', 'OLD-CYLINDER');
        $oldPin = $makeRow('D64415', 'JL2247-10');
        $cylinder->component->delete();
        $oldPin->component->delete();
        $hidden = $makeRow('HIDDEN-PART', 'HIDDEN-SN', ['use_tdr' => false]);
        $noForms = $makeRow('NO-FORMS', 'NO-FORMS-SN', ['use_process_forms' => false]);
        $visible = collect();
        for ($i = 0; $i < 5; $i++) {
            $visible->push($makeRow('VISIBLE-'.$i, 'VISIBLE-SN-'.$i));
        }
        $pin = $makeRow('D64415', 'JL2247');
        $visible->push($pin);
        for ($i = 1; $i <= 8; $i++) {
            $name = ProcessName::create(['name' => 'Current Pin Step '.$i, 'show_in_process_picker' => true,
                'process_sheet_name' => 'STRESS RELIEF', 'form_number' => 'QA']);
            TdrProcess::create(['tdrs_id' => $pin->id, 'process_names_id' => $name->id,
                'processes' => [], 'sort_order' => $i]);
        }
        $hiddenName = ProcessName::create(['name' => 'Hidden Only Step', 'show_in_process_picker' => true,
            'process_sheet_name' => 'STRESS RELIEF', 'form_number' => 'QA']);
        foreach ([$oldPin, $hidden, $noForms] as $row) {
            TdrProcess::create(['tdrs_id' => $row->id, 'process_names_id' => $hiddenName->id,
                'processes' => [], 'sort_order' => 1]);
        }
        $before = Tdr::where('workorder_id', $wo->id)->get()->map->getAttributes()->all();
        $this->actingAs($admin);
        $table = $this->get(route('tdrs.show', $wo->id))->assertOk()
            ->assertViewHas('spFormColumnsCount', 6);
        preg_match_all('/<tr\b[^>]*\sdata-tdr-id="(\d+)"/', $table->getContent(), $matches);
        $visibleIds = array_map('intval', $matches[1]);
        $this->assertSame($visible->pluck('id')->all(), $visibleIds);

        foreach (['tdrs.specProcessForm', 'tdrs.specProcessFormEmp'] as $route) {
            $response = $this->get(route($route, $wo->id))->assertOk()
                ->assertDontSee('OLD-CYLINDER')->assertDontSee('JL2247-10')
                ->assertDontSee('HIDDEN-SN')->assertDontSee('NO-FORMS-SN')
                ->assertDontSee('Hidden Only Step')->assertSee('JL2247');
            $this->assertSame($visibleIds, $response->viewData('tdr_ws')->pluck('id')->all());
            $chunks = $response->viewData('componentChunks');
            $this->assertCount(1, $chunks);
            $this->assertSame($visibleIds, $chunks->flatten(1)->pluck('component.id')->all());
            $steps = $response->viewData('processes')->where('tdrs_id', $pin->id);
            $this->assertSame(range(1, 8), $steps->pluck('number_line')->all());
            $this->assertCount(8, $response->viewData('processNames')->whereNotNull('id'));
        }
        $this->assertSame($before, Tdr::where('workorder_id', $wo->id)->get()->map->getAttributes()->all());
        $this->assertSame(8, $pin->tdrProcesses()->count());
        $this->assertTrue($oldPin->fresh()->component->trashed());
    }

    public function test_only_hidden_history_does_not_create_sp_columns(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['user_id' => $admin->id]);
        $part = Component::create(['manual_id' => $wo->unit->manual_id,
            'ipl_num' => '1-20A', 'part_number' => 'ARCHIVED-ONLY', 'name' => 'Archived only']);
        Tdr::create(['workorder_id' => $wo->id, 'component_id' => $part->id,
            'serial_number' => 'ARCHIVED-ONLY-SN', 'use_tdr' => true, 'use_process_forms' => true]);
        $part->delete();
        $this->actingAs($admin)->get(route('tdrs.show', $wo->id))->assertOk()
            ->assertViewHas('spFormColumnsCount', 0)->assertViewHas('hasProcessFormTdrs', false);
        foreach (['tdrs.specProcessForm', 'tdrs.specProcessFormEmp'] as $route) {
            $response = $this->get(route($route, $wo->id))->assertOk()->assertDontSee('ARCHIVED-ONLY-SN');
            $this->assertCount(0, $response->viewData('tdr_ws'));
        }
    }

    public function test_sp_forms_print_unnumbered_ec_for_new_routes_and_preserve_legacy_numbering(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['user_id' => $admin->id]);
        $part = function (string $number) use ($wo): Tdr {
            return Tdr::create([
                'workorder_id' => $wo->id,
                'component_id' => $this->createComponent($wo->unit->manual, ['part_number' => $number])->id,
                'use_tdr' => true,
                'use_process_forms' => true,
            ]);
        };
        $new = $part('NEW-EC-PART');
        $legacy = $part('LEGACY-EC-PART');
        $legacy->forceFill(['standalone_ec_workflow' => false])->save();

        $machining = ProcessName::whereIdentityName('Machining')->first()
            ?? ProcessName::create(['name' => 'Machining', 'process_sheet_name' => 'MACHINING']);
        $ec = ProcessName::whereIdentityName('EC')->first()
            ?? ProcessName::create(['name' => 'EC', 'process_sheet_name' => 'EC']);
        $quarantine = ProcessName::whereIdentityName('Quarantine')->first()
            ?? ProcessName::create(['name' => 'Quarantine', 'process_sheet_name' => 'QUARANTINE']);
        $inspection = ProcessName::create(['name' => 'EC Test Inspection', 'sp_sort_order' => 30,
            'process_sheet_name' => 'INSPECT', 'show_in_process_picker' => true]);
        $machining->update(['sp_sort_order' => 10, 'show_in_process_picker' => true]);
        $quarantine->update(['sp_sort_order' => 20, 'show_in_process_picker' => true]);
        $ec->update(['sp_sort_order' => 25, 'show_in_process_picker' => true]);
        $steps = function (Tdr $tdr, array $names) use ($ec) {
            return collect($names)->values()->map(fn ($name, $index) => $tdr->tdrProcesses()->create([
                'process_names_id' => $name->id,
                'processes' => [],
                'sort_order' => $index + 1,
                'standalone_ec_only' => $name->is($ec),
                'ec' => $name->is($ec),
                'repair_order' => $name->is($ec) ? 'AT' : null,
            ]));
        };
        $newSteps = $steps($new, [$machining, $ec, $quarantine, $ec, $inspection]);
        $steps($legacy, [$machining, $ec, $inspection]);
        $this->actingAs($admin);
        $routes = ['tdrs.specProcessForm', 'tdrs.specProcessFormEmp'];

        foreach ($routes as $route) {
            $response = $this->get(route($route, $wo->id))->assertOk();
            $result = $response->viewData('processes');
            $this->assertSame([1, 2, 3], $result->where('tdrs_id', $new->id)->pluck('number_line')->all());
            $this->assertSame(2, $result->where('tdrs_id', $legacy->id)->where('process_name_id', $ec->id)->sole()['number_line']);
            $doc = new \DOMDocument();
            @$doc->loadHTML($response->getContent());
            $xpath = new \DOMXPath($doc);
            foreach ([1 => 'left', 3 => 'right'] as $index => $slot) {
                $cell = $xpath->query('//*[@data-sp-ec-process-id="'.$newSteps[$index]->id.'"]')->item(0);
                $this->assertSame('', $cell?->getAttribute('data-sp-number-lines'));
                $this->assertSame($slot, $cell->getAttribute('data-sp-slot'));
                $this->assertSame('EC', trim($cell->textContent));
            }
        }

        $ec->update(['sp_sort_order' => 0, 'show_in_process_picker' => false]);
        foreach ($routes as $route) {
            $this->get(route($route, $wo->id))->assertOk()
                ->assertSee('data-sp-ec-process-id="'.$newSteps[1]->id.'"', false)
                ->assertSee('data-sp-ec-process-id="'.$newSteps[3]->id.'"', false);
        }
    }
}
