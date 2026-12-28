<?php

namespace Tests\Feature;

use App\Models\{Component, Process, ProcessName, Tdr, TdrProcess};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\{BuildsDomainData, TestCase};

class TdrProcessOrderTest extends TestCase
{
    use DatabaseTransactions, BuildsDomainData;

    private function fixture(): array
    {
        $user = $this->createUserWithRole('Technician');
        $wo = $this->createWorkorder(['user_id' => $user->id]);
        $component = Component::create(['manual_id' => $wo->unit->manual_id, 'part_number' => 'ORDER-QA', 'name' => 'Order QA', 'ipl_num' => '1-10', 'eff_code' => 'ALL']);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $component->id, 'qty' => 1, 'use_tdr' => true, 'use_process_forms' => true]);
        $name = ProcessName::create(['name' => 'Order process QA', 'process_sheet_name' => 'QA', 'form_number' => 'QA']);
        $rows = collect([0, 1, 1, 0, 2, 2])->map(function ($group, $index) use ($tdr, $name) {
            return TdrProcess::create([
                'tdrs_id' => $tdr->id, 'process_names_id' => $name->id, 'sort_order' => $index + 1,
                'in_traveler' => $group > 0, 'traveler_group' => $group ?: null,
                'repair_order' => 'R' . (9000 + $group), 'date_start' => '2026-11-01', 'date_finish' => '2026-11-02',
                'description' => 'FIG. ' . ($index + 1),
            ]);
        });
        $this->actingAs($user);
        return [$tdr, $rows];
    }

    public function test_technician_moves_whole_travelers_preserving_every_other_field(): void
    {
        [$tdr, $rows] = $this->fixture();
        $before = $rows->map(fn ($row) => $row->fresh()->getRawOriginal());
        $ids = collect([4, 5, 3, 1, 2, 0])->map(fn ($i) => $rows[$i]->id)->all();
        $this->postJson(route('tdr-processes.update-order'), ['process_ids' => $ids])->assertOk()->assertJsonPath('success', true);
        $this->assertSame($ids, TdrProcess::where('tdrs_id', $tdr->id)->orderBy('sort_order')->pluck('id')->all());
        foreach ($rows as $i => $row) {
            $after = $row->fresh()->getRawOriginal();
            unset($after['sort_order'], $after['updated_at']);
            $expected = $before[$i];
            unset($expected['sort_order'], $expected['updated_at']);
            $this->assertSame($expected, $after);
        }
        $html = $this->get(route('tdr-processes.processesBody', $tdr))->assertOk()->getContent();
        $this->assertSame(4, substr_count($html, 'class="traveler-block-row"'));
        $this->assertStringNotContainsString('traveler-summary-row', $html);
        $this->assertStringContainsString('data-traveler-ro-locked="1"', $html);
        $dom = new \DOMDocument(); @$dom->loadHTML($html); $xpath = new \DOMXPath($dom);
        $this->assertSame(0, $xpath->query('//td[contains(@class,"traveler-select-cell")]//i[contains(@class,"bi-check-circle-fill")]')->length);
        $this->assertSame(4, $xpath->query('//td[contains(@class,"traveler-select-cell")]//i[contains(@class,"bi-lock-fill")]')->length);
        $this->assertStringContainsString('FIG. 3', $html);
    }

    public function test_grouped_process_can_be_edited_without_changing_group_or_companion_ec(): void
    {
        [$tdr, $rows] = $this->fixture();
        $tdr->forceFill(['standalone_ec_workflow' => false])->save();
        $admin = $this->createUserWithRole('Admin');
        $this->flushSession();
        $this->actingAs($admin);
        $machining = ProcessName::firstOrCreate(['name' => 'Machining (EC)'], ['process_sheet_name' => 'MACHINING']);
        $ec = ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC', 'form_number' => 'QA']);
        $oldSpec = Process::create(['process_names_id' => $machining->id, 'process' => 'Old machining specification']);
        $newSpec = Process::create(['process_names_id' => $machining->id, 'process' => 'New machining specification']);
        $step = $rows[1];
        $step->update(['process_names_id' => $machining->id, 'processes' => [$oldSpec->id], 'ec' => true, 'notes' => 'Old note']);
        $rows[0]->update(['process_names_id' => $ec->id, 'processes' => [$oldSpec->id]]);
        $before = TdrProcess::where('tdrs_id', $tdr->id)->get()->keyBy('id')->map(fn ($row) => $row->getRawOriginal());
        $this->get(route('tdr-processes.editForm', $step))->assertOk()->assertSee('inTraveler: true', false);
        $html = $this->get(route('tdr-processes.processesBody', $tdr))->assertOk()->getContent();
        $this->assertStringContainsString('load-edit-process" data-tdr-process-id="'.$step->id.'"', $html);
        $this->putJson(route('tdr-processes.update', $step), [
            'tdrs_id' => $tdr->id,
            'processes' => [['process_names_id' => $machining->id, 'process' => [$newSpec->id], 'ec' => true]],
            'description' => 'Changed FIG. 6201', 'notes' => 'Changed traveler note',
            'specification_descriptions' => [$newSpec->id => 'Zone A'],
        ])->assertOk();
        $changed = $step->fresh();
        $this->assertSame([$newSpec->id], $changed->processes);
        $this->assertSame('Changed traveler note', $changed->notes);
        foreach (TdrProcess::where('tdrs_id', $tdr->id)->get() as $row) {
            $expected = $before[$row->id];
            $actual = $row->getRawOriginal();
            if ($row->id === $step->id) {
                foreach (['processes', 'description', 'notes', 'specification_descriptions', 'updated_at'] as $key) {
                    unset($expected[$key], $actual[$key]);
                }
            }
            $this->assertSame($expected, $actual);
        }
        $this->assertSame(6, TdrProcess::where('tdrs_id', $tdr->id)->count());
    }

    public function test_technician_edits_unassigned_traveler_but_not_assigned_ro_or_ec_removal(): void
    {
        [$tdr, $rows] = $this->fixture();
        $step = $rows[1];
        $spec = Process::create(['process_names_id' => $step->process_names_id, 'process' => 'Traveler specification']);
        $step->update(['processes' => [$spec->id]]);
        $payload = ['tdrs_id' => $tdr->id, 'processes' => [['process_names_id' => $step->process_names_id, 'process' => [$spec->id]]], 'description' => 'Updated FIG. 6200'];
        $this->putJson(route('tdr-processes.update', $step), $payload)->assertForbidden();
        $step->update(['repair_order' => null]);
        $this->get(route('tdr-processes.editForm', $step))->assertOk();
        $this->putJson(route('tdr-processes.update', $step), $payload)->assertOk();
        $this->assertTrue($step->fresh()->in_traveler);
        $this->assertSame(1, $step->fresh()->traveler_group);
        $this->assertSame('Updated FIG. 6200', $step->fresh()->description);
        $step->update(['standalone_ec_only' => true]);
        $this->putJson(route('tdr-processes.update', $step), $payload)->assertUnprocessable();
        $this->assertNotNull($step->fresh());
    }

    public function test_internal_at_does_not_lock_structure_but_external_ro_still_does(): void
    {
        foreach (['Technician', 'Team Leader'] as $role) {
            [$tdr, $rows] = $this->fixture();
            $this->flushSession();
            $this->actingAs($this->createUserWithRole($role));
            foreach ($rows as $row) $row->update(['repair_order' => 'AT']);
            $rows[0]->update(['repair_order' => ' at ']);
            $spec = Process::create(['process_names_id' => $rows[0]->process_names_id, 'process' => 'Internal work']);
            $rows[0]->update(['processes' => [$spec->id]]);
            $html = $this->get(route('tdr-processes.processesBody', $tdr))->assertOk()->getContent();
            $this->assertStringNotContainsString('data-process-ro-locked=', $html);
            $this->assertStringNotContainsString('data-traveler-ro-locked=', $html);
            $this->get(route('tdr-processes.editForm', $rows[0]))->assertOk();
            $payload = ['tdrs_id' => $tdr->id, 'processes' => [['process_names_id' => $rows[0]->process_names_id,
                'process' => [$spec->id]]], 'description' => 'Internal work updated'];
            $this->putJson(route('tdr-processes.update', $rows[0]), $payload)->assertOk();
            $this->assertSame(' at ', $rows[0]->fresh()->repair_order);
            $this->postJson(route('tdr-processes.traveler-ungroup', $tdr->id), ['traveler_group' => 1])->assertOk();
            $this->postJson(route('tdr-processes.traveler-group', $tdr->id), ['process_ids' => [$rows[1]->id, $rows[2]->id]])->assertOk();
            $rows[2]->update(['repair_order' => 'R9701']);
            $this->postJson(route('tdr-processes.traveler-ungroup', $tdr->id), ['process_ids' => [$rows[1]->id]])->assertForbidden();
            $html = $this->get(route('tdr-processes.processesBody', $tdr))->assertOk()->getContent();
            $this->assertStringContainsString('data-process-ro-locked="edit"', $html);
            $this->assertStringContainsString('data-traveler-ro-locked="1"', $html);
            $rows[0]->update(['repair_order' => 'R9702']);
            $this->get(route('tdr-processes.editForm', $rows[0]))->assertForbidden();
            $this->putJson(route('tdr-processes.update', $rows[0]), $payload)->assertForbidden();
            $this->postJson(route('tdr-processes.traveler-group', $tdr->id), ['process_ids' => [$rows[0]->id, $rows[3]->id]])->assertForbidden();
            $url = route('tdr-processes.destroy-selected', $tdr);
            $this->deleteJson($url, ['rows' => [['tdr_process_id' => $rows[0]->id, 'specification_id' => $spec->id]]])->assertForbidden();
            $rows[0]->update(['repair_order' => 'AT']);
            $this->deleteJson($url, ['rows' => [['tdr_process_id' => $rows[0]->id, 'specification_id' => $spec->id]]])->assertNoContent();
            $this->assertNull($rows[0]->fresh());
            $this->assertSame('R9701', $rows[2]->fresh()->repair_order);
        }
    }

    public function test_rejects_split_reversed_incomplete_and_duplicate_traveler_members_atomically(): void
    {
        [$tdr, $rows] = $this->fixture();
        $original = $rows->pluck('id')->all();
        foreach ([[0, 1, 3, 2, 4, 5], [0, 2, 1, 3, 4, 5], [0, 1, 3, 4, 5], [0, 3, 4, 5]] as $indices) {
            $ids = array_map(fn ($i) => $rows[$i]->id, $indices);
            $this->postJson(route('tdr-processes.update-order'), ['process_ids' => $ids])->assertStatus(409);
            $this->assertSame($original, TdrProcess::where('tdrs_id', $tdr->id)->orderBy('sort_order')->pluck('id')->all());
        }
        $this->postJson(route('tdr-processes.update-order'), ['process_ids' => [$rows[0]->id, $rows[0]->id]])->assertUnprocessable();
    }
}
