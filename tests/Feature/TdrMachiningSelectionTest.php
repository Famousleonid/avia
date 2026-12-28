<?php

namespace Tests\Feature;

use App\Models\{Component, ManualProcess, Process, ProcessName, Tdr, TdrProcess};
use App\Services\TdrMachiningSelection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\{BuildsDomainData, TestCase};

class TdrMachiningSelectionTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public static function legacyPairs(): array
    {
        return [['AT', 'EC'], ['AT', 'AT'], ['EC', 'EC']];
    }

    /** @dataProvider legacyPairs */
    public function test_legacy_pair_remains_editable_without_rewriting_history(string $first, string $second): void
    {
        foreach (['Admin', 'Technician', 'Team Leader'] as $role) {
            $user = $this->createUserWithRole($role);
            $wo = $this->createWorkorder(['user_id' => $user->id]);
            $part = Component::create(['manual_id' => $wo->unit->manual_id, 'part_number' => 'LEGACY-'.$role, 'name' => 'Rod']);
            $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $part->id]);
            $tdr->forceFill(['standalone_ec_workflow' => false])->save();
            $this->flushSession(); $this->actingAs($user);
            $rows = [];
            foreach ([$first, $second] as $kind) {
                $name = ProcessName::firstOrCreate(['name' => "Machining ($kind)"], ['process_sheet_name' => 'MACHINING', 'form_number' => 'QA']);
                $spec = Process::create(['process_names_id' => $name->id, 'process' => 'Old '.$kind]);
                $rows[] = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $name->id, 'processes' => [$spec->id],
                    'created_at' => '2026-12-06 10:00:00', 'repair_order' => 'AT', 'date_start' => '2026-11-19',
                    'date_finish' => '2026-11-23', 'in_traveler' => true, 'traveler_group' => 1]);
            }
            foreach ($rows as $row) {
                $row->forceFill(['created_at' => '2026-12-06 10:00:00'])->save();
                $before = $row->fresh();
                $newSpec = Process::create(['process_names_id' => $row->process_names_id, 'process' => 'Revised specification']);
                $this->get(route('tdr-processes.editForm', $row))->assertOk();
                $this->putJson(route('tdr-processes.update', $row), ['tdrs_id' => $tdr->id,
                    'processes' => [['process_names_id' => $row->process_names_id, 'process' => [$newSpec->id]]],
                    'description' => 'Edited legacy description', 'notes' => 'Edited legacy note'])->assertOk();
                $after = $row->fresh();
                $this->assertSame([$newSpec->id], $after->processes);
                $this->assertSame('Edited legacy description', $after->description);
                $this->assertSame('Edited legacy note', $after->notes);
                foreach (['process_names_id', 'repair_order', 'date_start', 'date_finish', 'created_at', 'traveler_group'] as $key) {
                    $this->assertEquals($before->$key, $after->$key);
                }
            }
            $this->assertSame(2, TdrProcess::where('tdrs_id', $tdr->id)->count());
        }
    }

    private function fixture(): array
    {
        $user = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['user_id' => $user->id]);
        $part = Component::create(['manual_id' => $wo->unit->manual_id, 'part_number' => 'MACH-QA', 'name' => 'Rod']);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $part->id]);
        $tdr->forceFill(['standalone_ec_workflow' => false])->save();
        $this->actingAs($user);
        $choices = [];
        foreach (['AT', 'EC', 'Outside', 'NDT'] as $kind) {
            $name = ProcessName::firstOrCreate(['name' => $kind === 'NDT' ? 'NDT-1' : "Machining ($kind)"],
                ['process_sheet_name' => 'MACHINING', 'form_number' => 'QA', 'print_form' => true]);
            $spec = Process::create(['process_names_id' => $name->id, 'process' => "Specification $kind"]);
            ManualProcess::create(['manual_id' => $wo->unit->manual_id, 'processes_id' => $spec->id]);
            $choices[$kind] = ['process_names_id' => $name->id, 'processes' => [$spec->id], 'description' => "Description $kind"];
        }
        return [$tdr, $choices];
    }

    public static function adjacentRuns(): array
    {
        return [[['AT', 'AT'], 'AT'], [['AT', 'EC'], 'EC'], [['EC', 'AT'], 'EC'],
            [['EC', 'EC'], 'EC'], [['AT', 'AT', 'EC'], 'EC'], [['EC', 'AT', 'AT'], 'EC']];
    }

    /** @dataProvider adjacentRuns */
    public function test_adjacent_batch_is_one_database_row_with_all_descriptions(array $kinds, string $winner): void
    {
        [$tdr, $choices] = $this->fixture();
        $rows = []; $ids = [];
        foreach ($kinds as $i => $kind) {
            $spec = Process::create(['process_names_id' => $choices[$kind]['process_names_id'], 'process' => "Specification step $i"]);
            $ids[] = $spec->id;
            $rows[] = array_merge($choices[$kind], ['processes' => [$spec->id], 'description' => "Description step $i", 'notes' => "Note $i"]);
        }
        $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $tdr->id, 'processes' => $rows])->assertOk();
        $machining = TdrProcess::where('tdrs_id', $tdr->id)->whereIn('process_names_id',
            [$choices['AT']['process_names_id'], $choices['EC']['process_names_id']])->get();
        $this->assertCount(1, $machining);
        $row = $machining->sole();
        $this->assertSame($choices[$winner]['process_names_id'], $row->process_names_id);
        $this->assertSame($ids, $row->processes);
        foreach ($ids as $i => $id) $this->assertSame("Description step $i", $row->descriptionForSpecification($id));
        $this->assertSame(implode("\n", array_map(fn ($i) => "Note $i", array_keys($ids))), $row->notes);
        $body = $this->get(route('tdr-processes.processesBody', ['tdrId' => $tdr->id]))->assertOk();
        $print = $this->get(route('tdr-processes.travelForm', $tdr->id))->assertOk();
        foreach (array_keys($ids) as $i) {
            $body->assertSee("Specification step $i")->assertSee("Description step $i");
            $print->assertSee("Specification step $i")->assertSee("Description step $i");
        }
    }

    public function test_append_promotes_existing_at_without_losing_metadata_and_editor_keeps_at_specs(): void
    {
        [$tdr, $choices] = $this->fixture();
        $store = fn ($rows) => $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $tdr->id, 'processes' => $rows]);
        $store([$choices['AT']])->assertOk();
        $row = TdrProcess::where('tdrs_id', $tdr->id)->sole();
        $row->update(['repair_order' => 'AT', 'date_start' => '2026-12-01']);
        $created = $row->created_at;
        $store([$choices['EC']])->assertOk();
        $row->refresh();
        $this->assertSame($choices['EC']['process_names_id'], $row->process_names_id);
        $ids = [$choices['AT']['processes'][0], $choices['EC']['processes'][0]];
        $this->assertSame($ids, $row->processes);
        $this->assertEquals($created, $row->created_at);
        $this->assertSame('AT', $row->repair_order);
        $this->assertSame('2026-12-01', $row->date_start->format('Y-m-d'));
        $response = $this->getJson(route('processes.getProcesses', ['manualId' => $tdr->component->manual_id,
            'processNameId' => $row->process_names_id, 'tdrProcessId' => $row->id]))->assertOk();
        $this->assertEqualsCanonicalizing($ids, array_column($response->json('existingProcesses'), 'id'));
        $editor = $this->get(route('tdr-processes.editForm', $row))->assertOk()->assertSee('Specification AT')->assertSee('Specification EC');
        if ($directory = getenv('MACHINING_MERGE_QA_EXPORT')) {
            file_put_contents($directory.'/machining-merged-edit.html', $editor->getContent());
            file_put_contents($directory.'/machining-merged-picker.json', $response->getContent());
        }
        $this->putJson(route('tdr-processes.update', $row), ['tdrs_id' => $tdr->id,
            'processes' => [['process_names_id' => $row->process_names_id, 'process' => $ids]],
            'specification_descriptions' => [$ids[0] => 'Edited AT', $ids[1] => 'Edited EC']])->assertOk();
        $this->assertSame($ids, $row->fresh()->processes);
        $this->assertSame('Edited AT', $row->fresh()->descriptionForSpecification($ids[0]));
        $this->get(route('tdr-processes.show', ['tdr_process' => $row->id, 'omit_form_header_date' => 1]))
            ->assertOk()->assertSee('Specification AT')->assertSee('Specification EC')->assertSee('Edited AT')->assertSee('Edited EC');
    }

    public function test_other_processes_outside_and_traveler_boundaries_allow_separate_rows(): void
    {
        [$tdr, $choices] = $this->fixture();
        $rows = [$choices['AT'], $choices['NDT'], $choices['AT'], $choices['Outside'], $choices['AT'],
            array_merge($choices['AT'], ['in_traveler' => true, 'traveler_group' => 1]),
            array_merge($choices['AT'], ['in_traveler' => true, 'traveler_group' => 2]), $choices['AT']];
        $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $tdr->id, 'processes' => $rows])->assertOk();
        $saved = TdrProcess::where('tdrs_id', $tdr->id)->orderBy('sort_order')->get();
        $this->assertCount(8, $saved);
        $this->assertSame(array_column($rows, 'process_names_id'), $saved->pluck('process_names_id')->all());
        $this->assertSame([null, null, null, null, null, 1, 2, null], $saved->pluck('traveler_group')->all());
    }

    public function test_same_specification_keeps_both_descriptions_and_ec_priority(): void
    {
        [$tdr, $choices] = $this->fixture();
        $first = array_merge($choices['EC'], ['tdrs_id' => $tdr->id, 'in_traveler' => true, 'traveler_group' => 1, 'sort_order' => 1]);
        $row = TdrProcess::create($first);
        $next = array_merge($choices['AT'], ['tdrs_id' => $tdr->id, 'in_traveler' => true, 'traveler_group' => 1]);
        $merged = TdrMachiningSelection::append($next);
        $next['description'] = 'Second AT description';
        TdrMachiningSelection::append($next);
        $this->assertSame($row->id, $merged->id);
        $this->assertSame($choices['EC']['process_names_id'], $merged->process_names_id);
        $this->assertSame(1, TdrProcess::where('tdrs_id', $tdr->id)->count());
        $this->assertSame("Description AT\nSecond AT description", $row->fresh()->descriptionForSpecification($choices['AT']['processes'][0]));
    }

    public function test_appending_to_external_ro_obeys_existing_structure_lock(): void
    {
        [$tdr, $choices] = $this->fixture();
        $row = TdrProcess::create(array_merge($choices['AT'], ['tdrs_id' => $tdr->id, 'sort_order' => 1, 'repair_order' => 'R9701']));
        $before = $row->fresh()->getAttributes();
        $this->actingAs($this->createUserWithRole('Technician'));
        $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $tdr->id, 'processes' => [$choices['EC']]])
            ->assertUnprocessable()->assertJsonValidationErrors('processes');
        $this->assertSame($before, $row->fresh()->getAttributes());
        $this->assertSame(1, TdrProcess::where('tdrs_id', $tdr->id)->count());
    }

    public function test_append_uses_visible_traveler_block_order_on_legacy_interleaved_route(): void
    {
        [$tdr, $choices] = $this->fixture();
        $first = TdrProcess::create(array_merge($choices['NDT'], ['tdrs_id' => $tdr->id, 'sort_order' => 1, 'in_traveler' => true, 'traveler_group' => 1]));
        $at = TdrProcess::create(array_merge($choices['AT'], ['tdrs_id' => $tdr->id, 'sort_order' => 2]));
        $lastMember = TdrProcess::create(array_merge($choices['NDT'], ['tdrs_id' => $tdr->id, 'sort_order' => 3, 'in_traveler' => true, 'traveler_group' => 1]));
        $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $tdr->id, 'processes' => [$choices['EC']]])->assertOk();
        $this->assertSame($choices['EC']['process_names_id'], $at->fresh()->process_names_id);
        $this->assertSame(2, $at->fresh()->sort_order);
        $this->assertSame(1, $first->fresh()->sort_order);
        $this->assertSame(3, $lastMember->fresh()->sort_order);
        $this->assertSame(4, TdrProcess::where('tdrs_id', $tdr->id)->count()); // Three original rows and EC companion.
    }

    public function test_failed_later_batch_validation_rolls_back_an_earlier_merge(): void
    {
        [$tdr, $choices] = $this->fixture();
        $row = TdrProcess::create(array_merge($choices['AT'], ['tdrs_id' => $tdr->id, 'sort_order' => 1]));
        $before = $row->fresh()->getAttributes();
        $bad = array_merge($choices['NDT'], ['standalone_ec_only' => true]);
        $this->postJson(route('tdr-processes.store'), ['tdrs_id' => $tdr->id, 'processes' => [$choices['EC'], $bad]])->assertUnprocessable();
        $this->assertSame($before, $row->fresh()->getAttributes());
        $this->assertSame(1, TdrProcess::where('tdrs_id', $tdr->id)->count());
    }
}
