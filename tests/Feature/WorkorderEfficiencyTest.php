<?php

namespace Tests\Feature;

use App\Models\{GeneralTask, Main, Task};
use App\Services\WorkorderEfficiency;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\{BuildsDomainData, TestCase};

class WorkorderEfficiencyTest extends TestCase
{
    use DatabaseTransactions, BuildsDomainData;

    public function test_only_overhauls_contribute_to_workorders_counts_averages_and_part_options(): void
    {
        $unit = $this->createUnit(['part_number' => '4259A0000-01']);
        $variant = $this->createUnit(['part_number' => '4259A0000-02']);
        $repairOnly = $this->createUnit(['part_number' => 'REPAIRONLY-01']);
        $tech = $this->createUserWithRole('Technician');
        $repairTech = $this->createUserWithRole('Technician');
        $general = GeneralTask::firstOrCreate(['name' => 'Disassembly']);
        $task = Task::firstOrCreate(['name' => 'WO Submitted to inspection'], ['general_task_id' => $general->id]);
        $included = [];
        $excluded = [];
        foreach ([
            ['Overhaul', $unit, $tech, '2026-01-06', true],
            ['Overhaul', $variant, $tech, '2026-01-08', true],
            ['Overhaul', $unit, $tech, null, true],
            ['Repair', $unit, $tech, '2026-01-30', false],
            ['Repair', $variant, $repairTech, null, false],
            ['Test & inspect', $unit, $repairTech, '2026-01-30', false],
            ['Repair', $repairOnly, $repairTech, '2026-01-30', false],
        ] as [$instruction, $part, $user, $finish, $include]) {
            $wo = $this->createWorkorder([
                'instruction_id' => $this->createInstruction(['name' => $instruction])->id,
                'unit_id' => $part->id, 'user_id' => $user->id, 'open_at' => '2026-01-05',
            ]);
            Main::create(['workorder_id' => $wo->id, 'task_id' => $task->id,
                'general_task_id' => $general->id, 'date_finish' => $finish]);
            if ($include) {
                $included[] = $wo->id;
            } else {
                $excluded[] = $wo;
            }
        }
        $report = app(WorkorderEfficiency::class)->report('4259A0000');
        $this->assertSame($included, $report['workorders']->modelKeys());
        $this->assertCount(1, $report['rows']);
        $this->assertSame([1, 3], $report['rows']->first()['days']);
        $this->assertEquals(2, $report['average']);
        $this->assertEquals(2, $report['rows']->first()['average']);
        $this->assertNotContains('REPAIRONLY', $report['partNumbers']);
        $empty = app(WorkorderEfficiency::class)->report('REPAIRONLY-01');
        $this->assertCount(0, $empty['workorders']);
        $this->assertNull($empty['average']);
        $response = $this->actingAs($this->createUserWithRole('Admin'))
            ->get(route('workorders.status.efficiency', ['part_number' => '4259A0000']))
            ->assertOk()->assertSee('Workorders (overhaul) · working days')->assertSee('Not completed');
        foreach ($excluded as $wo) {
            $response->assertDontSee('w'.$wo->number);
            $this->assertDatabaseHas('workorders', ['id' => $wo->id, 'instruction_id' => $wo->instruction_id]);
        }
    }

    public function test_modifications_share_one_option_and_report_without_merging_different_bases(): void
    {
        $base = '2821A0000';
        $ids = [];
        foreach ([$base.'-02', $base.'- 03', $base.'-04', $base.'-4'] as $number) {
            $unit = $this->createUnit(['part_number' => $number]);
            $ids[] = $this->createWorkorder(['instruction_id' => $this->createOverhaulInstruction()->id, 'unit_id' => $unit->id])->id;
        }
        $other = $this->createUnit(['part_number' => '2821A0100-03']);
        $this->createWorkorder(['instruction_id' => $this->createOverhaulInstruction()->id, 'unit_id' => $other->id]);
        $service = app(WorkorderEfficiency::class);
        $report = $service->report($base.'-02');
        $this->assertSame($base, $report['partNumber']);
        $this->assertContains($base, $report['partNumbers']);
        $this->assertNotContains($base.'-04', $report['partNumbers']);
        $this->assertEqualsCanonicalizing($ids, $report['workorders']->modelKeys());
        $this->assertSame('2821', $service->partFamily('2821-0202'));
        $this->assertSame('2821A0100', $service->partFamily('2821A0100-03'));
        $this->assertSame('D23188000', $service->partFamily('D23188000-4'));
        $this->assertSame('D23188000', $service->partFamily('D23188000-7'));
        $this->assertSame('D22698100-3-/-5-/-7', $service->partFamily('D22698100-3-/-5-/-7-8'));
        $this->assertSame('D23197000', $service->partFamily('D23197000'));
    }

    public function test_selecting_a_multi_dash_family_keeps_its_full_base_and_matching_workorders(): void
    {
        $ids = [];
        foreach (['190-70150-003', '190-70150-004'] as $number) {
            $unit = $this->createUnit(['part_number' => $number]);
            $ids[] = $this->createWorkorder(['instruction_id' => $this->createOverhaulInstruction()->id, 'unit_id' => $unit->id])->id;
        }
        $other = $this->createUnit(['part_number' => '190-70250-003']);
        $this->createWorkorder(['instruction_id' => $this->createOverhaulInstruction()->id, 'unit_id' => $other->id]);
        $service = app(WorkorderEfficiency::class);
        $this->assertSame('190-70150', $service->partFamily('190-70150-003'));
        foreach (['190-70150', '190-70150-003'] as $selection) {
            $report = $service->report($selection);
            $this->assertSame('190-70150', $report['partNumber']);
            $this->assertContains('190-70150', $report['partNumbers']);
            $this->assertContains('190-70250', $report['partNumbers']);
            $this->assertEqualsCanonicalizing($ids, $report['workorders']->modelKeys());
        }
        $this->actingAs($this->createUserWithRole('Admin'))
            ->get(route('workorders.status.efficiency', ['part_number' => '190-70150']))
            ->assertOk()->assertViewHas('partNumber', '190-70150')
            ->assertViewHas('workorders', fn ($workorders) => $workorders->modelKeys() === $ids);
    }

    public function test_disassembly_uses_header_technician_and_working_days_excluding_unfinished_and_ignored_submissions(): void
    {
        $unit = $this->createUnit(['part_number' => 'EFF-'.uniqid()]);
        $unused = $this->createUnit(['part_number' => 'UNUSED-'.uniqid()]);
        $tech = $this->createUserWithRole('Technician');
        $other = $this->createUserWithRole('Technician');
        $general = GeneralTask::firstOrCreate(['name' => 'Disassembly']);
        $task = Task::firstOrCreate(['name' => 'WO Submitted to inspection'], ['general_task_id' => $general->id]);
        foreach ([[0, false, $tech], [4, false, $tech], [20, true, $tech], [null, false, $tech], [8, false, $other]] as [$days, $skip, $user]) {
            $wo = $this->createWorkorder(['instruction_id' => $this->createOverhaulInstruction()->id, 'unit_id' => $unit->id,
                'user_id' => $user->id, 'open_at' => '2026-01-01']);
            Main::create(['workorder_id' => $wo->id, 'task_id' => $task->id, 'general_task_id' => $general->id,
                'user_id' => $other->id,
                'date_finish' => $days === null ? null : now()->parse('2026-01-01')->addDays($days)->toDateString(), 'ignore_row' => $skip]);
        }
        $unit->delete(); // Retired catalog entries still belong to historical workorders.
        $report = app(WorkorderEfficiency::class)->report($unit->part_number);
        $this->assertCount(5, $report['workorders']);
        $this->assertContains(app(WorkorderEfficiency::class)->partFamily($unit->part_number), $report['partNumbers']);
        $this->assertNotContains(app(WorkorderEfficiency::class)->partFamily($unused->part_number), $report['partNumbers']);
        $this->assertEquals(8 / 3, $report['average']); // (0 + 2 + 6) / 3, not average of technician averages.
        $this->assertEquals(1, $report['rows']->firstWhere('name', $tech->selection_name)['average']);
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin)->get(route('workorders.status.efficiency', ['part_number' => $unit->part_number]))
            ->assertOk()->assertSee('Average, days')->assertSee('efficiency-scroll');
    }

    public function test_disassembly_starts_at_first_photo_or_open_date_and_finishes_at_submission_or_inspection(): void
    {
        $unit = $this->createUnit(['part_number' => 'EFF-FALLBACK-001']);
        $general = GeneralTask::firstOrCreate(['name' => 'Disassembly']);
        $tasks = [];
        foreach (['2. Disassembly', '3. WO Submitted to inspection', 'WO Submitted to inspection', 'Post Disassembly inspection'] as $name) {
            $tasks[$name] = Task::firstOrCreate(['name' => $name], ['general_task_id' => $general->id, 'task_has_start_date' => $name === '2. Disassembly']);
        }
        $tasks['3. WO Submitted to inspection']->forceFill(['archived_at' => now()])->save();

        // Gallery items are in insertion order so the report has to select the earliest dated photo.
        $cases = [
            [[['received', '2026-01-02'], ['repair', '2026-01-06'], ['damages', '2026-01-05'], ['logs', '2026-01-02', 'application/pdf']],
                'WO Submitted to inspection', '2026-01-08', '2026-01-07', false, 3, 'First photo → WO Submitted to inspection: 05/Jan/2026 → 08/Jan/2026'],
            [[['received', '2026-01-05']], '3. WO Submitted to inspection', '2026-01-06', '2026-01-08', false, 2,
                'WO Open date → 3. WO Submitted to inspection: 02/Jan/2026 → 06/Jan/2026'],
            [[['quality', '2026-01-07'], ['logs', '2026-01-05', 'application/pdf']], null, null, '2026-01-08', false, 4,
                'WO Open date → Post Disassembly inspection: 02/Jan/2026 → 08/Jan/2026'],
            [[['Machining', '2026-01-06']], null, null, '2026-01-08', false, 2,
                'First photo → Post Disassembly inspection: 06/Jan/2026 → 08/Jan/2026'],
            [[], null, null, null, false, null, 'Dates not completed'],
            [[], null, null, '2026-01-08', true, null, 'Dates not completed'],
            [[['final', '2026-01-09']], 'WO Submitted to inspection', '2026-01-08', '2026-01-12', false, null, 'invalid date range'],
        ];
        $expected = [];
        foreach ($cases as [$media, $submissionTask, $submitted, $inspected, $ignoreInspection, $days, $source]) {
            $wo = $this->createWorkorder(['instruction_id' => $this->createOverhaulInstruction()->id, 'unit_id' => $unit->id, 'open_at' => '2026-01-02 15:00:00']);
            foreach ($media as $file) {
                $this->insertGalleryItem($wo->getMorphClass(), $wo->id, ...$file);
            }
            foreach ([['2. Disassembly', '2026-01-06', '2026-01-06', false], [$submissionTask, null, $submitted, false], ['Post Disassembly inspection', null, $inspected, $ignoreInspection]] as [$name, $from, $to, $ignored]) {
                if ($name === null) {
                    continue;
                }
                Main::create(['workorder_id' => $wo->id, 'task_id' => $tasks[$name]->id,
                    'general_task_id' => $general->id, 'date_start' => $from, 'date_finish' => $to, 'ignore_row' => $ignored]);
            }
            $expected[$wo->id] = [$days, $source];
        }
        // A historical WO with no task rows stays incomplete until an inspection date exists.
        $missing = $this->createWorkorder(['instruction_id' => $this->createOverhaulInstruction()->id, 'unit_id' => $unit->id, 'open_at' => '2024-02-02']);
        $expected[$missing->id] = [null, 'Dates not completed'];
        $report = app(WorkorderEfficiency::class)->report('EFF-FALLBACK');
        $cells = [];
        foreach ($report['rows'] as $row) {
            $cells += $row['cells'];
        }
        foreach ($expected as $id => [$days, $source]) {
            $this->assertSame($days, $cells[$id]['days']);
            $this->assertStringContainsString($source, $cells[$id]['note']);
        }
        $this->assertEquals(2.75, $report['average']);
        $this->actingAs($this->createUserWithRole('Admin'))
            ->get(route('workorders.status.efficiency', ['part_number' => 'EFF-FALLBACK']))
            ->assertOk()->assertSee('first photo outside As received')->assertSee('WO Open date')
            ->assertSee('02/Jan/2026')->assertSee('Post Disassembly inspection');
    }

    private function insertGalleryItem(string $modelType, int $workorderId, string $collection, string $createdAt, string $mimeType = 'image/jpeg'): void
    {
        DB::table('media')->insert([
            'model_type' => $modelType, 'model_id' => $workorderId, 'collection_name' => $collection,
            'name' => 'Report fixture', 'file_name' => 'report-fixture', 'mime_type' => $mimeType,
            'disk' => 'public', 'size' => 1, 'manipulations' => '[]', 'custom_properties' => '[]',
            'generated_conversions' => '[]', 'responsive_images' => '[]', 'created_at' => $createdAt.' 14:30:00',
        ]);
    }
}
