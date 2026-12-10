<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\LogCard;
use App\Models\Main;
use App\Models\Task;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class MobileLogCardAppendTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    private function fixture(): array
    {
        $user = $this->createUserWithRole('Technician');
        $wo = $this->createWorkorder(['user_id' => $user->id]);
        $parts = collect(['1-10', '1-20', '1-20A', '1-30'])->map(fn ($ipl) => Component::create([
            'manual_id' => $wo->unit->manual_id, 'ipl_num' => $ipl,
            'part_number' => 'APPEND-'.$ipl, 'name' => 'Log Card test part',
            'units_assy' => $ipl === '1-30' ? 2 : 1, 'log_card' => true,
        ]));
        $this->actingAs($user)->postJson(route('mobile.log-card.store', $wo->id), ['rows' => [[
            'component_id' => $parts[0]->id, 'serial_number' => 'KEEP-SN',
            'reason' => 'KEEP-REASON', 'new_serial_number' => 'KEEP-NEW',
            'assy_selection_explicit' => true, 'manual_part_group_choice' => 'component',
        ]]])->assertOk();
        $card = LogCard::where('workorder_id', $wo->id)->firstOrFail();

        return [$wo, $parts, $card];
    }

    public function test_append_retains_latest_saved_rows_qa_and_outgoing_data_and_does_not_create_another_card(): void
    {
        [$wo, $parts, $card] = $this->fixture();
        $stored = json_decode($card->component_data, true);
        $stored[1]['serial_number'] = 'LATEST-SN';
        $stored[1]['qa_note'] = 'Keep QA';
        $stored[1]['included'] = '0';
        $card->update(['component_data' => json_encode($stored),
            'component_data_out' => [['serial_number' => 'OUT-SN']],
            'destruction_certificate_data' => ['selected_keys' => ['KEEP']]]);
        $parts[0]->update(['log_card' => false]);
        $out = $card->fresh()->component_data_out;
        $certificate = $card->fresh()->destruction_certificate_data;

        $this->get(route('mobile.log-card', $wo))->assertOk()
            ->assertSee('data-update-url="'.route('mobile.log-card.update', $wo->id).'"', false);
        $this->putJson(route('mobile.log-card.update', $wo->id), ['append_only' => true, 'rows' => [[
            'component_id' => $parts[1]->id, 'serial_number' => 'ADDED-SN',
            'assy_selection_explicit' => true, 'manual_part_group_choice' => 'component',
        ]]])->assertOk()->assertJsonPath('data.rows_count', 2);
        $after = collect(json_decode($card->fresh()->component_data, true));
        $this->assertEquals($stored[1], $after->firstWhere('component_id', (string) $parts[0]->id));
        $this->assertSame('ADDED-SN', $after->firstWhere('component_id', (string) $parts[1]->id)['serial_number']);
        $this->assertSame($out, $card->fresh()->component_data_out);
        $this->assertSame($certificate, $card->fresh()->destruction_certificate_data);
        $this->assertSame(1, LogCard::where('workorder_id', $wo->id)->count());
    }

    public function test_append_picker_excludes_saved_groups_but_allows_the_second_quantity_instance(): void
    {
        [$wo, $parts, $card] = $this->fixture();
        $row = ['component_id' => $parts[3]->id, 'unit_index' => 1, 'units_assy' => '2'];
        $this->putJson(route('mobile.log-card.update', $wo->id), ['append_only' => true, 'rows' => [$row]])->assertOk();
        $template = $this->getJson(route('mobile.log-card.template', [$wo->id, 'append_only' => 1]))->assertOk()->json('data');
        $this->assertFalse(collect($template['groups'])->flatMap(fn ($group) => $group['variants'])->contains('component_id', $parts[0]->id));
        $this->assertCount(1, $template['separate']);
        $this->assertSame(2, $template['separate'][0]['unit_index']);
        $row['unit_index'] = 2;
        $row['serial_number'] = 'SECOND';
        $this->putJson(route('mobile.log-card.update', $wo->id), ['append_only' => true, 'rows' => [$row]])->assertOk();
        $this->assertCount(3, collect(json_decode($card->fresh()->component_data, true))->where('row_type', '!=', 'manual'));
    }

    public function test_duplicate_retry_and_two_variants_are_rejected_without_changing_saved_data(): void
    {
        [$wo, $parts, $card] = $this->fixture();
        $before = $card->component_data;
        $this->putJson(route('mobile.log-card.update', $wo->id), ['append_only' => true, 'rows' => [
            ['component_id' => $parts[0]->id, 'serial_number' => 'OVERWRITE'],
        ]])->assertStatus(422);
        $this->putJson(route('mobile.log-card.update', $wo->id), ['append_only' => true, 'rows' => [
            ['component_id' => $parts[1]->id], ['component_id' => $parts[2]->id],
        ]])->assertStatus(422);
        $this->assertSame($before, $card->fresh()->component_data);
    }

    public function test_append_from_an_additional_manual_keeps_the_existing_assembly_and_serials(): void
    {
        [$wo, $parts, $card] = $this->fixture();
        $group = \App\Models\ManualPartGroup::create([
            'manual_id' => $parts[0]->manual_id, 'code' => 'APPEND-ASSY', 'name' => 'Saved assembly',
            'type' => 'assy', 'behavior' => 'bundle',
        ]);
        $parent = Component::create(['manual_id' => $parts[0]->manual_id, 'part_number' => 'KEEP-ASSY',
            'name' => 'Assembly', 'ipl_num' => '1-1', 'units_assy' => 1]);
        $option = $group->options()->create(['component_id' => $parent->id, 'part_number' => 'KEEP-ASSY', 'ipl_num' => '1-1']);
        $option->coverages()->create(['component_id' => $parts[0]->id, 'qty' => 1]);
        $this->putJson(route('mobile.log-card.update', $wo->id), ['rows' => [[
            'component_id' => $parts[0]->id, 'manual_part_group_id' => $group->id,
            'manual_part_group_choice' => 'component', 'assy_selection_explicit' => true, 'assy_option_id' => $option->id,
            'serial_number' => 'PART-SN', 'assy_serial_number' => 'ASSY-SN',
        ]]])->assertOk();
        $before = collect(json_decode($card->fresh()->component_data, true))->firstWhere('component_id', (string) $parts[0]->id);
        $manual = $this->createManual();
        $wo->unit->manual->update(['additional_manual_ids' => [$manual->id]]);
        $other = Component::create(['manual_id' => $manual->id, 'name' => 'Other manual part',
            'part_number' => $parts[0]->part_number, 'ipl_num' => '1-10', 'units_assy' => 1, 'log_card' => true]);
        $this->putJson(route('mobile.log-card.update', $wo->id), ['append_only' => true, 'rows' => [[
            'component_id' => $other->id, 'serial_number' => 'OTHER-MANUAL-SN',
        ]]])->assertOk()->assertJsonPath('data.rows_count', 2);
        $after = collect(json_decode($card->fresh()->component_data, true));
        $this->assertEquals($before, $after->firstWhere('component_id', (string) $parts[0]->id));
        $this->assertSame('ASSY-SN', $before['assy_serial_number']);
        $this->assertSame('KEEP-ASSY', $before['assy_part_number']);
        $this->assertCount(2, $after->where('row_type', 'manual'));
        $this->assertSame('OTHER-MANUAL-SN', $after->firstWhere('component_id', (string) $other->id)['serial_number']);
    }

    public function test_append_rejects_a_part_from_an_unrelated_manual(): void
    {
        [$wo, $parts, $card] = $this->fixture();
        $other = Component::create(['manual_id' => $this->createManual()->id,
            'name' => 'Other', 'part_number' => 'OTHER', 'ipl_num' => '1-40', 'log_card' => true]);
        $before = $card->component_data;
        $this->putJson(route('mobile.log-card.update', $wo->id), ['append_only' => true,
            'rows' => [['component_id' => $other->id]]])->assertStatus(422);
        $this->assertSame($before, $card->fresh()->component_data);
    }

    public function test_inspection_lock_prevents_mobile_append(): void
    {
        [$wo, $parts, $card] = $this->fixture();
        $general = \App\Models\GeneralTask::create(['name' => 'Append test inspection', 'sort_order' => 1]);
        $task = Task::create(['name' => 'Post Disassembly inspection', 'general_task_id' => $general->id, 'task_has_start_date' => 0]);
        Main::create(['workorder_id' => $wo->id, 'general_task_id' => $general->id, 'task_id' => $task->id, 'date_finish' => now()]);
        $before = $card->component_data;
        $this->getJson(route('mobile.log-card.data', $wo->id))->assertOk()->assertJsonPath('data.read_only', true);
        $this->putJson(route('mobile.log-card.update', $wo->id), ['append_only' => true,
            'rows' => [['component_id' => $parts[1]->id]]])->assertStatus(423);
        $this->assertSame($before, $card->fresh()->component_data);
    }
}
