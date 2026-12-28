<?php

namespace Tests\Feature;

use App\Models\{Component, ManualProcess, Process, ProcessName, Tdr, TdrProcess, MachiningWorkStep};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\{BuildsDomainData, TestCase};

class TdrMachiningTransitionTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    private function fixture(array $kinds = ['AT', 'Bake', 'EC']): array
    {
        $user = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['user_id' => $user->id]);
        $part = Component::create(['manual_id' => $wo->unit->manual_id, 'part_number' => 'MACH-SWITCH', 'name' => 'Rod']);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $part->id]);
        // AT/EC switching belongs to routes saved before standalone EC.
        $tdr->forceFill(['standalone_ec_workflow' => false])->save();
        $this->actingAs($user);
        $names = [];
        foreach (['AT', 'EC', 'Bake', 'Companion', 'Outside'] as $kind) {
            $name = match ($kind) { 'Bake' => 'Bake', 'Companion' => 'EC', default => "Machining ($kind)" };
            $names[$kind] = ProcessName::firstOrCreate(['name' => $name], ['process_sheet_name' => 'MACHINING', 'form_number' => 'QA', 'print_form' => true]);
        }
        $rows = collect();
        foreach ($kinds as $i => $kind) {
            $spec = Process::create(['process_names_id' => $names[$kind]->id, 'process' => "Operation $i $kind"]);
            ManualProcess::create(['manual_id' => $part->manual_id, 'processes_id' => $spec->id]);
            $rows->push(TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $names[$kind]->id,
                'processes' => [$spec->id], 'description' => "Instruction $i", 'sort_order' => $i + 1, 'ec' => $kind === 'EC']));
        }
        return [$tdr, $names, $rows];
    }

    private function change(TdrProcess $row, ProcessName $name)
    {
        return $this->putJson(route('tdr-processes.update', $row), ['tdrs_id' => $row->tdrs_id,
            'processes' => [['process_names_id' => $name->id, 'process' => $row->processes]],
            'description' => $row->description, 'specification_descriptions' => $row->specification_descriptions ?? []]);
    }

    public function test_merged_descriptions_survive_editing_without_relaxing_limits_for_other_repairs(): void
    {
        [$tdr, $names, $rows] = $this->fixture(['AT']);
        $row = $rows->first();
        $id = $row->processes[0];
        $first = str_repeat('Я', 500);
        $second = str_repeat('B', 450);
        $row->update(['description' => $first, 'specification_descriptions' => [$id => $first]]);
        $merged = \App\Services\TdrMachiningSelection::append([
            'tdrs_id' => $tdr->id, 'process_names_id' => $names['AT']->id,
            'processes' => [$id], 'description' => $second, 'specification_descriptions' => [$id => $second],
        ]);
        $this->assertSame($row->id, $merged->id);
        $long = $first."\n".$second;
        $this->assertSame($long, $merged->description);
        $this->assertSame($long, $merged->descriptionForSpecification($id));
        foreach (['tdr-processes.editForm', 'tdr-processes.edit'] as $route) {
            $this->get(route($route, $row))->assertOk()->assertSee('maxlength="951"', false)
                ->assertSee('specificationLimits:', false);
        }
        $this->change($merged, $names['AT'])->assertSuccessful();
        $browserText = $first."\r\n".$second;
        $this->putJson(route('tdr-processes.update', $row), [
            'tdrs_id' => $tdr->id, 'processes' => [['process_names_id' => $names['AT']->id, 'process' => [$id]]],
            'description' => $browserText, 'specification_descriptions' => [$id => $browserText],
        ])->assertSuccessful();
        $this->assertSame($long, $row->fresh()->description);

        $other = Process::create(['process_names_id' => $names['AT']->id, 'process' => 'Another repair']);
        ManualProcess::create(['manual_id' => $tdr->component->manual_id, 'processes_id' => $other->id]);
        $url = route('tdr-processes.update', $row);
        $payload = ['tdrs_id' => $tdr->id,
            'processes' => [['process_names_id' => $names['AT']->id, 'process' => [$id, $other->id]]],
            'specification_descriptions' => [$other->id => $first.'X']];
        $this->putJson($url, $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('specification_descriptions.'.$other->id);
        $this->assertSame([$id], $row->fresh()->processes);
        $payload['specification_descriptions'][$other->id] = $first;
        $this->putJson($url, $payload)->assertSuccessful();
        $row->refresh();
        $this->assertSame($long, $row->description);
        $this->assertSame($long, $row->specification_descriptions[$id]);
        $this->assertSame($first, $row->specification_descriptions[$other->id]);
    }

    public function test_long_legacy_descriptions_are_not_erased_or_extended_by_an_unrelated_edit(): void
    {
        [$tdr, $names, $rows] = $this->fixture(['AT']);
        $row = $rows->first();
        $id = $row->processes[0];
        $legacy = str_repeat('L', 610)."\r\n".str_repeat('K', 200);
        $row->update(['description' => $legacy, 'specification_descriptions' => [$id => $legacy]]);
        $url = route('tdr-processes.update', $row);
        $payload = ['tdrs_id' => $tdr->id, 'notes' => 'Edited',
            'processes' => [['process_names_id' => $names['AT']->id, 'process' => [$id]]]];
        $this->putJson($url, $payload)->assertSuccessful();
        $row->refresh();
        $this->assertSame('Edited', $row->notes);
        $this->assertSame($legacy, $row->description);
        $this->assertSame($legacy, $row->specification_descriptions[$id]);
        $this->putJson($url, $payload + ['description' => $legacy.'XYZ',
            'specification_descriptions' => [$id => $legacy.'XYZ']])->assertUnprocessable()
            ->assertJsonValidationErrors(['description', 'specification_descriptions.'.$id]);
        $this->assertSame($legacy, $row->fresh()->description);
    }

    public function test_editors_can_remove_one_specification_without_deleting_the_process_or_its_history(): void
    {
        foreach (['Admin', 'Manager', 'Technician', 'Team Leader'] as $role) {
            [$tdr, $names, $rows] = $this->fixture(['EC', 'Bake']);
            $row = $rows[0];
            $retainedSpec = $row->processes[0];
            $removedSpec = Process::create(['process_names_id' => $names['EC']->id, 'process' => 'Machining as per EC']);
            ManualProcess::create(['manual_id' => $tdr->component->manual_id, 'processes_id' => $removedSpec->id]);
            $row->update([
                'processes' => [$retainedSpec, $removedSpec->id],
                'specification_descriptions' => [$retainedSpec => 'Keep this description', $removedSpec->id => 'Remove with specification'],
                'repair_order' => 'AT', 'date_start' => '2026-12-01', 'in_traveler' => true, 'traveler_group' => 1,
            ]);
            $user = $this->createUserWithRole($role);
            $this->actingAs($user)->withSession([
                'auth.version' => (int) $user->auth_version,
                'password_hash_web' => $user->getAuthPassword(),
            ]);
            $this->get(route('tdr-processes.editForm', ['id' => $row->id, 'modal' => 1]))->assertOk();
            $this->putJson(route('tdr-processes.update', $row), [
                'tdrs_id' => $tdr->id,
                'processes' => [['process_names_id' => $names['EC']->id, 'process' => [$retainedSpec]]],
                'specification_descriptions' => [$retainedSpec => 'Keep this description'],
            ])->assertOk();
            $row->refresh();
            $this->assertSame([$retainedSpec], $row->processes);
            $this->assertSame([$retainedSpec => 'Keep this description'], $row->specification_descriptions);
            $this->assertSame('2026-12-01', $row->date_start->toDateString());
            $this->assertSame('AT', $row->repair_order);
            $this->assertSame(1, (int) $row->traveler_group);
            $this->assertDatabaseHas('tdr_processes', ['id' => $rows[1]->id]);
            $this->assertDatabaseHas('processes', ['id' => $removedSpec->id]);
        }
    }

    public function test_variant_switch_creates_then_removes_only_undated_matching_companion(): void
    {
        [$tdr, $names, $rows] = $this->fixture(['AT']);
        $row = $rows[0];
        $unrelated = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $names['Companion']->id, 'processes' => [999999], 'sort_order' => 2]);
        $this->get(route('tdr-processes.editForm', $row))->assertOk()->assertSee('data-machining-variant', false);
        $this->change($row, $names['EC'])->assertOk();
        $row->refresh();
        $this->assertSame($names['EC']->id, $row->process_names_id);
        $companion = TdrProcess::where('tdrs_id', $tdr->id)->whereNotIn('id', [$row->id, $unrelated->id])->sole();
        $this->assertSame($row->processes, $companion->processes);
        $this->getJson(route('processes.getProcesses', ['manualId' => $tdr->component->manual_id, 'processNameId' => $names['AT']->id, 'tdrProcessId' => $row->id]))
            ->assertOk()->assertJsonFragment(['id' => $row->processes[0]]);
        $this->change($row, $names['AT'])->assertOk();
        $this->assertDatabaseMissing('tdr_processes', ['id' => $companion->id]);
        $this->assertDatabaseHas('tdr_processes', ['id' => $unrelated->id]);
        $this->assertSame($names['AT']->id, $row->fresh()->process_names_id);
        $this->assertSame($rows[0]->processes, $row->fresh()->processes);
    }

    public static function dateFields(): array { return [['date_start'], ['date_finish'], ['date_promise']]; }

    /** @dataProvider dateFields */
    public function test_downgrade_preserves_dated_ec_exactly(string $field): void
    {
        [$tdr, $names, $rows] = $this->fixture(['EC']);
        $row = $rows[0];
        $ec = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $names['Companion']->id,
            'processes' => $row->processes, $field => '2026-12-08', 'repair_order' => 'R9001', 'sort_order' => 2]);
        $before = $ec->fresh()->getRawOriginal();
        $this->change($row, $names['AT'])->assertOk();
        $this->assertSame($before, $ec->fresh()->getRawOriginal());
        $this->assertSame($names['AT']->id, $row->fresh()->process_names_id);
        $this->change($row->fresh(), $names['EC'])->assertOk();
        $this->assertSame(2, TdrProcess::where('tdrs_id', $tdr->id)->count());
    }

    public function test_traveler_variant_switch_retains_group_and_shared_ec_is_not_removed(): void
    {
        [$tdr, $names, $rows] = $this->fixture(['AT']);
        $row = $rows[0]; $row->update(['in_traveler' => true, 'traveler_group' => 2]);
        $this->change($row, $names['EC'])->assertOk();
        $this->assertSame(2, $row->fresh()->traveler_group);
        $other = $row->fresh()->replicate(); $other->sort_order = 3; $other->save();
        $ec = TdrProcess::where('tdrs_id', $tdr->id)->where('process_names_id', $names['Companion']->id)->sole();
        $this->change($row->fresh(), $names['AT'])->assertOk();
        $this->assertDatabaseHas('tdr_processes', ['id' => $ec->id]);
        $this->change($other, $names['AT'])->assertOk();
        $this->assertDatabaseMissing('tdr_processes', ['id' => $ec->id]);
    }

    public function test_move_requires_confirmation_then_merges_one_row_and_preserves_child_records(): void
    {
        [$tdr, $names, $rows] = $this->fixture();
        if ($dir = getenv('MACHINING_TRANSITION_QA_EXPORT')) {
            file_put_contents($dir.'/machining-before-merge.html', $this->get(route('tdr-processes.processesBody', $tdr))->assertOk()->getContent());
        }
        $rows[0]->update(['working_steps_count' => 2]);
        $rows[2]->update(['working_steps_count' => 3]);
        $before = $rows->map(fn ($row) => $row->fresh()->getRawOriginal())->all();
        $child = MachiningWorkStep::create(['tdr_process_id' => $rows[2]->id, 'step_index' => 1, 'description' => 'Finished operation', 'date_finish' => '2026-12-07']);
        $order = [$rows[0]->id, $rows[2]->id, $rows[1]->id];
        $url = route('tdr-processes.update-order');
        $preview = $this->postJson($url, ['process_ids' => $order])->assertStatus(409)->assertJsonPath('confirmation_required', true);
        $this->assertSame($before, $rows->map(fn ($r) => $r->fresh()->getRawOriginal())->all());
        $this->postJson($url, ['process_ids' => $order, 'merge_token' => $preview->json('merge_token')])->assertOk()->assertJsonPath('merged', true);
        $target = $rows[0]->fresh();
        $this->assertSame($names['EC']->id, $target->process_names_id);
        $this->assertSame(array_merge($rows[0]->processes, $rows[2]->processes), $target->processes);
        $this->assertSame('Instruction 0', $target->descriptionForSpecification($rows[0]->processes[0]));
        $this->assertSame('Instruction 2', $target->descriptionForSpecification($rows[2]->processes[0]));
        $this->assertDatabaseMissing('tdr_processes', ['id' => $rows[2]->id]);
        $this->assertSame($target->id, $child->fresh()->tdr_process_id);
        $this->assertSame(3, $child->fresh()->step_index);
        $this->assertEquals(5, $target->working_steps_count);
        $this->assertSame('2026-12-07', $child->fresh()->date_finish->format('Y-m-d'));
        $this->assertSame(3, $rows[1]->fresh()->sort_order);
        $this->assertSame(2, TdrProcess::where('tdrs_id', $tdr->id)->where('process_names_id', $names['Companion']->id)->sole()->sort_order);
        $this->assertSame(1, TdrProcess::where('tdrs_id', $tdr->id)->where('process_names_id', $names['Companion']->id)->count());
        $this->assertDatabaseHas('activity_log', ['event' => 'machining_merged', 'subject_id' => $target->id]);
        if ($dir = getenv('MACHINING_TRANSITION_QA_EXPORT')) {
            file_put_contents($dir.'/machining-after-merge.html', $this->get(route('tdr-processes.processesBody', $tdr))->assertOk()->getContent());
            file_put_contents($dir.'/machining-transition-edit.html', $this->get(route('tdr-processes.editForm', $target))->assertOk()->getContent());
            file_put_contents($dir.'/machining-transition-picker.json', $this->getJson(route('processes.getProcesses', ['manualId' => $tdr->component->manual_id, 'processNameId' => $names['EC']->id, 'tdrProcessId' => $target->id]))->assertOk()->getContent());
        }
    }

    public function test_stale_confirmation_cannot_merge_changed_rows(): void
    {
        [$tdr, $names, $rows] = $this->fixture(['AT', 'Bake', 'AT']);
        $order = [$rows[0]->id, $rows[2]->id, $rows[1]->id]; $url = route('tdr-processes.update-order');
        $token = $this->postJson($url, ['process_ids' => $order])->assertStatus(409)->json('merge_token');
        $rows[2]->update(['description' => 'Edited meanwhile']);
        $this->postJson($url, ['process_ids' => $order, 'merge_token' => $token])->assertStatus(409)->assertJsonPath('confirmation_required', true);
        $this->assertSame(3, TdrProcess::where('tdrs_id', $tdr->id)->count());
        $this->assertSame(3, $rows[2]->fresh()->sort_order);
    }

    public function test_edit_places_new_or_existing_ec_before_the_next_process_preserving_dates(): void
    {
        [$tdr, $names, $rows] = $this->fixture(['AT', 'Bake']);
        $this->change($rows[0], $names['EC'])->assertOk();
        $ec = TdrProcess::where('tdrs_id', $tdr->id)->where('process_names_id', $names['Companion']->id)->sole();
        $this->assertSame([$rows[0]->id, $ec->id, $rows[1]->id], TdrProcess::where('tdrs_id', $tdr->id)->orderBy('sort_order')->pluck('id')->all());
        $rows[1]->update(['sort_order' => 2]);
        $ec->update(['sort_order' => 3, 'date_finish' => '2026-12-08', 'repair_order' => 'R123']);
        $this->change($rows[0]->fresh(), $names['EC'])->assertOk();
        $this->assertSame([$rows[0]->id, $ec->id, $rows[1]->id], TdrProcess::where('tdrs_id', $tdr->id)->orderBy('sort_order')->pluck('id')->all());
        $this->assertSame('2026-12-08', $ec->fresh()->date_finish->format('Y-m-d'));
        $this->assertSame('R123', $ec->fresh()->repair_order);
    }

    public function test_conflicting_ro_and_missing_rows_reject_without_any_write(): void
    {
        [$tdr, $names, $rows] = $this->fixture();
        $rows[0]->update(['repair_order' => 'R1']); $rows[2]->update(['repair_order' => 'R2']);
        $before = $rows->map(fn ($r) => $r->fresh()->getRawOriginal())->all();
        $this->postJson(route('tdr-processes.update-order'), ['process_ids' => [$rows[0]->id, $rows[2]->id, $rows[1]->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('process_ids');
        $this->postJson(route('tdr-processes.update-order'), ['process_ids' => [$rows[0]->id, $rows[2]->id]])->assertStatus(409);
        $this->assertSame($before, $rows->map(fn ($r) => $r->fresh()->getRawOriginal())->all());
    }

    public function test_existing_adjacent_pair_and_traveler_boundary_do_not_trigger_merge(): void
    {
        [$tdr, $names, $rows] = $this->fixture(['AT', 'AT', 'Bake']);
        $this->postJson(route('tdr-processes.update-order'), ['process_ids' => [$rows[2]->id, $rows[0]->id, $rows[1]->id]])->assertOk()->assertJsonPath('merged', false);
        $rows[1]->update(['in_traveler' => true, 'traveler_group' => 1]);
        $this->postJson(route('tdr-processes.update-order'), ['process_ids' => [$rows[0]->id, $rows[1]->id, $rows[2]->id]])->assertOk()->assertJsonPath('merged', false);
        $this->assertSame(3, TdrProcess::where('tdrs_id', $tdr->id)->count());
    }

    public function test_merge_role_lock_and_different_dates_leave_all_rows_unchanged(): void
    {
        [$tdr, $names, $rows] = $this->fixture();
        $rows[2]->update(['repair_order' => 'R9001']);
        $order = [$rows[0]->id, $rows[2]->id, $rows[1]->id];
        $before = $rows->map(fn ($r) => $r->fresh()->getRawOriginal())->all();
        foreach (['Technician', 'Team Leader'] as $role) {
            $this->flushSession();
            $this->actingAs($this->createUserWithRole($role));
            $this->postJson(route('tdr-processes.update-order'), ['process_ids' => $order])
                ->assertUnprocessable()->assertJsonValidationErrors('process_ids');
        }
        $this->assertSame($before, $rows->map(fn ($r) => $r->fresh()->getRawOriginal())->all());
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Admin'));
        $rows[0]->update(['date_start' => '2026-12-06']);
        $rows[2]->update(['date_start' => '2026-12-07']);
        $this->postJson(route('tdr-processes.update-order'), ['process_ids' => $order])
            ->assertUnprocessable()->assertJsonValidationErrors('process_ids');
        $this->assertSame(3, TdrProcess::where('tdrs_id', $tdr->id)->count());
        $this->assertSame('2026-12-07', $rows[2]->fresh()->date_start->format('Y-m-d'));
    }
}
