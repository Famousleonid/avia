<?php

namespace Tests\Feature;

use App\Models\{Component, EcRegisterEntry, ProcessName, QuantumRoLine, Tdr, TdrProcess};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class MainQuantumRoTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_corrected_return_serial_merges_main_fitting_columns_without_losing_ro_history(): void
    {
        $lines = collect([
            new QuantumRoLine(['pn' => '2821-0111', 'serial_number' => 'L1755', 'bom_ref' => 'CR', 'ro_number' => 'R9499']),
            new QuantumRoLine(['pn' => '2821-0111', 'serial_number' => 'L1645', 'bom_ref' => 'CHR', 'ro_number' => 'R9500']),
            new QuantumRoLine(['pn' => '2821-0111', 'serial_number' => 'L1645', 'bom_ref' => 'NEI', 'ro_number' => 'R9610']),
        ]);
        $builder = app(\App\Services\QuantumRoMatrix::class);
        $this->assertCount(2, $builder->build($lines)['columns']);
        $lines->first()->serial_number = 'L1645';
        $matrix = $builder->build($lines);
        $this->assertCount(1, $matrix['columns']);
        $this->assertSame('L1645', array_values($matrix['columns'])[0]['serial']);
        $orders = collect($matrix['rows'])->flatMap(fn ($row) => collect($row['cells'])->flatten(1))->pluck('ro_number')->sort()->values()->all();
        $this->assertSame(['R9499', 'R9500', 'R9610'], $orders);
    }

    public function test_ro_details_are_scoped_to_the_exact_wo_and_keep_their_own_dates(): void
    {
        $wo = $this->createWorkorder(['number' => 887321]);
        foreach ([
            ['W887321', 'applied', 'PART-A', '2026-09-20'],
            ['  w887321 ', 'unresolved', 'PART-B', null],
            ['887321', 'dismissed', 'PART-C', '2026-09-22'],
            ['W8873210', 'applied', 'OTHER-WO', '2026-09-25'],
        ] as [$number, $status, $pn, $returned]) {
            QuantumRoLine::create([
                'source_uid' => 'main-ro-test:' . $pn, 'source_hash' => str_repeat('a', 64),
                'wo_number' => $number, 'ro_number' => 'R-TEST', 'pn' => $pn,
                'vendor_name' => '<script>vendor</script>', 'apply_status' => $status,
                'apply_message' => $status === 'unresolved' ? 'TDR S/N mismatch: Quantum S/N: Q-SN; TDR S/N: T-SN' : null,
                'out_date' => '2026-09-10', 'returned_date' => $returned,
                'last_seen_at' => '2026-09-28 09:30:00',
            ]);
        }
        $user = $this->createUserWithRole('Manager');
        $response = $this->actingAs($user)
            ->withSession(['auth.version' => (int) $user->auth_version, 'password_hash_web' => $user->getAuthPassword()])
            ->getJson(route('mains.quantum-ro-lines', $wo))->assertOk();
        $html = $response->json('html');
        $this->assertStringContainsString('Quantum S/N: Q-SN; TDR S/N: T-SN', $html);
        foreach (['PART-A', 'PART-B', 'PART-C', '10/Sep/2026', '20/Sep/2026', '22/Sep/2026', 'Part No.', '&lt;script&gt;'] as $value) {
            $this->assertStringContainsString($value, $html);
        }
        $this->assertStringNotContainsString('OTHER-WO', $html);
        $this->assertStringNotContainsString('<script>', $html);
        preg_match('/<td data-ro-pn="PART-B"[^>]*>.*?<\/td>/s', $html, $row);
        $this->assertNotEmpty($row);
        $this->assertStringNotContainsString('20/Sep/2026', $row[0]);
        $this->assertStringContainsString('Returned: <span>-</span>', $row[0]);
        $this->assertSame(3, substr_count($html, 'class="main-ro-entry"'));
        $this->assertStringContainsString('main-ro-pending', $row[0]);
        $this->assertStringNotContainsString('main-ro-returned', $row[0]);
        $this->assertSame(2, substr_count($html, 'main-ro-returned'));
        $this->assertSame(1, substr_count($html, 'main-ro-pending'));
    }

    public function test_matrix_keeps_serials_and_multiple_ro_details_separate(): void
    {
        \App\Models\ProcessName::create(['name' => 'Matrix process', 'process_sheet_name' => 'Matrix process', 'code' => 'QATEST', 'sp_sort_order' => 1]);
        $lines = collect([
            new QuantumRoLine(['pn' => 'PART-1', 'serial_number' => 'SN1', 'bom_ref' => 'QATEST', 'ro_number' => 'R1']),
            new QuantumRoLine(['pn' => 'PART-1', 'serial_number' => 'SN2', 'bom_ref' => 'QATEST', 'ro_number' => 'R2']),
            new QuantumRoLine(['pn' => 'PART-1', 'serial_number' => 'SN1', 'bom_ref' => 'QATEST', 'ro_number' => 'R3']),
            new QuantumRoLine(['pn' => 'PART-1', 'serial_number' => 'SN1', 'bom_ref' => 'T2', 'ro_number' => 'R4']),
        ]);
        $matrix = app(\App\Services\QuantumRoMatrix::class)->build($lines);
        $this->assertCount(2, $matrix['columns']);
        $this->assertCount(2, $matrix['rows']);
        $this->assertSame('Matrix process', $matrix['rows'][0]['label']);
        $cells = array_values($matrix['rows'][0]['cells']);
        $this->assertSame(['R1', 'R3'], array_map(fn ($line) => $line->ro_number, $cells[0]));
        $this->assertSame('R2', $cells[1][0]->ro_number);
        $this->assertSame('Traveler 2', $matrix['rows'][1]['label']);
    }

    public function test_planned_steps_are_numbered_per_detail_and_completion_includes_unsent_work(): void
    {
        $first = \App\Models\ProcessName::create(['name' => 'Plan First', 'process_sheet_name' => 'QA', 'code' => 'PLAN1', 'sp_sort_order' => 1, 'show_in_process_picker' => true]);
        $second = \App\Models\ProcessName::create(['name' => 'Plan Second', 'process_sheet_name' => 'QA', 'code' => 'PLAN2', 'sp_sort_order' => 2, 'show_in_process_picker' => true]);
        $ec = ProcessName::query()->firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC', 'show_in_process_picker' => true]);
        $ril = ProcessName::query()->firstOrCreate(['name' => 'RIL'], ['process_sheet_name' => 'RIL', 'show_in_process_picker' => true]);
        $part = new \App\Models\Component(['part_number' => 'PART-PLAN', 'name' => 'Planned part']);
        $tdr = new \App\Models\Tdr(['serial_number' => 'SN1']);
        $make = function ($id, $name, $attrs = []) {
            $process = new \App\Models\TdrProcess(array_merge(['sort_order' => $id, 'ignore_row' => false], $attrs));
            $process->id = $id;
            return $process->setRelation('processName', $name);
        };
        $tdr->setRelation('component', $part)->setRelation('tdrProcesses', collect([
            $make(1, $first, ['date_start' => '2026-10-01', 'date_finish' => '2026-10-02']),
            $make(2, $second, ['ignore_row' => true]),
            $make(3, $ec, ['in_traveler' => true, 'traveler_group' => 1]),
            $make(4, $ec, ['in_traveler' => true, 'traveler_group' => 2]),
            $make(5, $second),
            $make(6, $ril, ['in_traveler' => true, 'traveler_group' => 3]),
            $make(7, $second, ['in_traveler' => true, 'traveler_group' => 1]),
            $make(8, $first, ['in_traveler' => true, 'traveler_group' => 1]),
        ]));
        $lines = collect([
            new QuantumRoLine(['pn' => 'PART-PLAN', 'serial_number' => 'SN1', 'bom_ref' => 'PLAN1', 'ro_number' => 'R1', 'returned_date' => '2026-10-02']),
            new QuantumRoLine(['pn' => 'PART-PLAN', 'serial_number' => 'SN2', 'bom_ref' => 'PLAN1', 'ro_number' => 'R2', 'returned_date' => '2026-10-02']),
        ]);
        $matrix = app(\App\Services\QuantumRoMatrix::class)->build($lines, collect([$tdr]));
        $key = json_encode(['PART-PLAN', 'SN1']);
        $this->assertFalse($matrix['columns'][$key]['complete']);
        $this->assertTrue($matrix['columns'][json_encode(['PART-PLAN', 'SN2'])]['complete']);
        $rows = collect($matrix['rows'])->keyBy('label');
        $this->assertTrue($rows->has('EC'));
        $this->assertArrayNotHasKey('pending', $rows['EC']);
        $this->assertTrue($rows->has('RIL'));
        $this->assertArrayNotHasKey('pending', $rows['RIL']);
        $this->assertFalse($rows->has('Traveler 2'));
        $this->assertFalse($rows->has('Traveler 3'));
        $this->assertSame([2], $rows['Traveler 1']['pending'][$key]);
        $this->assertSame([3], $rows['Plan Second']['pending'][$key]);
        foreach ($tdr->tdrProcesses as $process) $process->date_finish = '2026-10-03';
        $finished = app(\App\Services\QuantumRoMatrix::class)->build($lines, collect([$tdr]));
        $this->assertTrue($finished['columns'][$key]['complete']);
        $lines->last()->returned_date = null;
        $unfinishedRo = app(\App\Services\QuantumRoMatrix::class)->build($lines, collect([$tdr]));
        $this->assertFalse($unfinishedRo['columns'][json_encode(['PART-PLAN', 'SN2'])]['complete']);
    }

    public function test_ro_endpoint_shows_unsent_detail_without_any_quantum_lines(): void
    {
        $wo = $this->createWorkorder();
        $part = \App\Models\Component::create(['manual_id' => $wo->unit->manual_id, 'part_number' => 'PLAN-ONLY', 'name' => 'No RO yet', 'ipl_num' => '1-1']);
        $tdr = \App\Models\Tdr::create(['workorder_id' => $wo->id, 'component_id' => $part->id, 'serial_number' => 'PLAN-SN', 'qty' => 1]);
        $name = \App\Models\ProcessName::create(['name' => 'Planned operation', 'process_sheet_name' => 'QA', 'show_in_process_picker' => true]);
        $ril = ProcessName::query()->firstOrCreate(['name' => 'RIL'], ['process_sheet_name' => 'RIL', 'show_in_process_picker' => true]);
        $next = ProcessName::create(['name' => 'Planned finishing', 'process_sheet_name' => 'QA', 'show_in_process_picker' => true]);
        \App\Models\TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $name->id, 'sort_order' => 1]);
        TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $ril->id, 'sort_order' => 2]);
        TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $next->id, 'sort_order' => 3]);
        $user = $this->createUserWithRole('Manager');
        $html = $this->actingAs($user)->getJson(route('mains.quantum-ro-lines', $wo))->assertOk()->json('html');
        $this->assertStringContainsString('PLAN-ONLY', $html);
        $this->assertStringContainsString('Planned operation', $html);
        $this->assertStringContainsString('Process 1: not sent, RO not assigned', $html);
        $this->assertMatchesRegularExpression('/<th scope="row">RIL<\/th>\s*<td[^>]*>\s*<span class="main-ro-orders">\s*<\/span>/', $html);
        $this->assertMatchesRegularExpression('/<th scope="row">Planned finishing<\/th>\s*<td[^>]*>\s*<span class="main-ro-orders">\s*<span[^>]*>2<\/span>/', $html);
        $this->assertStringNotContainsString('Process 3: not sent, RO not assigned', $html);
        $this->assertStringNotContainsString('main-ro-part-complete', $html);
    }

    public function test_not_required_closes_only_the_ec_and_marks_its_linked_machining_in_ro_envelope(): void
    {
        $wo = $this->createWorkorder();
        $part = Component::create(['manual_id' => $wo->unit->manual_id, 'part_number' => 'NR-PART', 'name' => 'Cylinder', 'ipl_num' => '1-1']);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $part->id, 'serial_number' => 'NR-SN', 'qty' => 1]);
        $ecName = ProcessName::query()->firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC', 'show_in_process_picker' => true]);
        $machiningName = ProcessName::query()->firstOrCreate(['name' => 'Machining (EC)'], ['process_sheet_name' => 'Machining', 'show_in_process_picker' => true]);
        $machining = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $machiningName->id,
            'processes' => [123], 'sort_order' => 1, 'repair_order' => 'AT', 'date_start' => '2026-12-03']);
        $companion = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $ecName->id,
            'processes' => [123], 'sort_order' => 2]);
        $entry = EcRegisterEntry::create(['workorder_id' => $wo->id, 'tdr_process_id' => $companion->id,
            'description' => $part->name, 'affected_part_number' => $part->part_number, 'approval_number' => '  nOt  ReQuIrEd  ']);
        $manager = $this->createUserWithRole('Manager');
        $read = fn () => $this->actingAs($manager)->getJson(route('mains.quantum-ro-lines', $wo))->assertOk()->json('html');

        $html = $read();
        $this->assertSame(2, substr_count($html, 'main-ro-ec-not-required'));
        $this->assertStringContainsString('Details for Machining (EC) — Not required', $html);
        $this->assertStringContainsString('>AT</button>', $html);
        $this->assertStringNotContainsString('bi-arrow-right', $html);
        $this->assertStringNotContainsString('main-ro-part-complete', $html);

        $machining->update(['date_finish' => '2026-12-06']);
        $entry->update(['sent_on' => '2026-12-02']);
        $html = $read();
        $this->assertSame(2, substr_count($html, 'main-ro-ec-not-required'));
        $this->assertStringContainsString('Sent: <span>02/Dec/2026</span>', $html);
        $this->assertStringNotContainsString('bi-arrow-right', $html);
        $this->assertSame(3, substr_count($html, 'main-ro-part-complete'));
        $this->assertNull($companion->fresh()->date_finish);

        $secondEc = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $ecName->id,
            'processes' => [123], 'sort_order' => 3, 'standalone_ec_only' => true]);
        $entry->update(['approval_number' => 'Submitted']);
        EcRegisterEntry::create(['workorder_id' => $wo->id, 'tdr_process_id' => $secondEc->id,
            'description' => $part->name, 'affected_part_number' => $part->part_number, 'approval_number' => 'Not required']);
        $html = $read();
        $this->assertSame(1, substr_count($html, 'main-ro-ec-not-required'));
        $this->assertStringNotContainsString('Details for Machining (EC) — Not required', $html);
        $this->assertStringContainsString('bi-arrow-right', $html);

        $entry->update(['approval_number' => 'Not required']);
        $secondEc->update(['standalone_ec_only' => false]);
        $html = $read();
        $this->assertSame(2, substr_count($html, 'main-ro-ec-not-required'));
        $this->assertStringNotContainsString('Details for Machining (EC) — Not required', $html);
    }

    public function test_ec_status_in_ro_envelope_follows_its_register_entry_and_exact_serial(): void
    {
        $wo = $this->createWorkorder();
        $part = Component::create(['manual_id' => $wo->unit->manual_id, 'part_number' => 'EC-PART', 'name' => 'Cylinder Tube', 'ipl_num' => '1-1']);
        $name = ProcessName::query()->firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC', 'show_in_process_picker' => true]);
        $processes = [];
        foreach (['SN-1', 'SN-2'] as $serial) {
            $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $part->id, 'serial_number' => $serial, 'qty' => 1]);
            $processes[] = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $name->id, 'sort_order' => 1]);
        }
        $entry = EcRegisterEntry::create(['workorder_id' => $wo->id, 'tdr_process_id' => $processes[0]->id,
            'description' => $part->name, 'affected_part_number' => $part->part_number,
            'approval_number' => 'CONC-120']);
        $unlinked = EcRegisterEntry::create(['workorder_id' => $wo->id, 'description' => $part->name, 'affected_part_number' => $part->part_number,
            'approval_number' => 'Ambiguous EC', 'issue_date' => '2026-12-03']);
        $user = $this->createUserWithRole('Manager');
        $read = fn () => $this->actingAs($user)->getJson(route('mains.quantum-ro-lines', $wo))->assertOk()->json('html');
        $emptyCell = fn ($serial) => '/<td data-ro-pn="EC-PART" data-ro-serial="'.$serial.'"[^>]*>\s*<span class="main-ro-orders">\s*<\/span>\s*<\/td>/';

        $draft = $read();
        $this->assertMatchesRegularExpression($emptyCell('SN-1'), $draft);
        $this->assertMatchesRegularExpression($emptyCell('SN-2'), $draft);
        $this->assertStringNotContainsString('main-ro-part-complete', $draft);

        $entry->update(['sent_on' => '2026-12-02']);
        $sent = $read();
        $this->assertMatchesRegularExpression('/main-ro-number main-ro-ec main-ro-ec-sent"\s+aria-expanded="false"\s+aria-label="Details for EC — Sent, awaiting reply"/', $sent);
        $this->assertMatchesRegularExpression('/<i class="bi bi-arrow-right" aria-hidden="true"><\/i>\s*<\/button>/', $sent);
        $this->assertStringContainsString('Sent: <span>02/Dec/2026</span>', $sent);
        $this->assertMatchesRegularExpression($emptyCell('SN-2'), $sent);
        $this->assertStringNotContainsString('Ambiguous EC', $sent);
        $this->assertStringNotContainsString('main-ro-part-complete', $sent);

        $entry->update(['status' => 'rejected']);
        $undated = $read();
        $this->assertStringContainsString('bi bi-arrow-right', $undated);
        $this->assertStringNotContainsString('bi bi-box-arrow-in-left', $undated);

        $entry->update(['status' => 'approved', 'issue_date' => '2026-12-04']);
        $received = $read();
        $this->assertMatchesRegularExpression('/main-ro-number main-ro-ec main-ro-returned"\s+aria-expanded="false"\s+aria-label="Details for EC — Received"/', $received);
        $this->assertMatchesRegularExpression('/<i class="bi bi-box-arrow-in-left" aria-hidden="true"><\/i>\s*<\/button>/', $received);
        $this->assertStringContainsString('Issue Date: <span>04/Dec/2026</span>', $received);
        $this->assertSame(3, substr_count($received, 'class="main-ro-part-complete"'));
        $this->assertMatchesRegularExpression($emptyCell('SN-2'), $received);
        $this->assertNull($processes[0]->fresh()->date_start);
        $this->assertNull($processes[0]->fresh()->date_finish);

        $entry->delete();
        $this->assertStringNotContainsString('Ambiguous EC', $read());
        $processes[0]->delete();
        $unlinked->update(['approval_number' => 'Unlinked EC']);
        $this->assertStringContainsString('Approval No. <span>Unlinked EC</span>', $read());
    }

    public function test_internal_operations_show_at_with_their_own_dates_and_status(): void
    {
        $wo = $this->createWorkorder();
        $part = \App\Models\Component::create(['manual_id' => $wo->unit->manual_id, 'part_number' => 'LOCAL-AT', 'name' => 'Repair Sleeve', 'ipl_num' => '1-1']);
        $tdr = \App\Models\Tdr::create(['workorder_id' => $wo->id, 'component_id' => $part->id, 'serial_number' => 'NSN', 'qty' => 1]);
        $name = \App\Models\ProcessName::create(['name' => 'QA Internal', 'process_sheet_name' => 'QA', 'show_in_process_picker' => true]);
        $process = \App\Models\TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $name->id, 'repair_order' => 'AT',
            'date_start' => '2026-07-28', 'date_finish' => '2026-08-01', 'sort_order' => 1]);
        $user = $this->createUserWithRole('Manager');
        $read = fn () => $this->actingAs($user)->getJson(route('mains.quantum-ro-lines', $wo))->assertOk()->json('html');
        $html = $read();
        $this->assertStringContainsString('>AT</button>', $html);
        $this->assertStringContainsString('28/Jul/2026', $html);
        $this->assertStringContainsString('01/Aug/2026', $html);
        $this->assertSame(3, substr_count($html, 'class="main-ro-part-complete"'));
        $this->assertStringContainsString('main-ro-returned', $html);
        $process->update(['repair_order' => null, 'date_finish' => null]);
        $html = $read();
        $this->assertStringContainsString('>AT</button>', $html);
        $this->assertStringContainsString('main-ro-pending', $html);
        $this->assertStringNotContainsString('main-ro-part-complete', $html);
        $this->assertStringContainsString('Returned: <span>-</span>', $html);
        $process->update(['date_start' => null]);
        $html = $read();
        $this->assertStringNotContainsString('>AT</button>', $html);
        $this->assertStringContainsString('Process 1: not sent, RO not assigned', $html);
    }

    public function test_external_or_source_backed_operations_are_not_invented_as_at(): void
    {
        $name = \App\Models\ProcessName::create(['name' => 'QA External', 'process_sheet_name' => 'QA', 'code' => 'QAEXT', 'show_in_process_picker' => true]);
        $part = new \App\Models\Component(['part_number' => 'PART-EXT', 'name' => 'External part']);
        $tdr = new \App\Models\Tdr(['serial_number' => 'SN1']);
        $process = new \App\Models\TdrProcess(['date_start' => '2026-07-28', 'sort_order' => 1]);
        $process->id = 123;
        $process->setRelation('processName', $name);
        $tdr->setRelation('component', $part)->setRelation('tdrProcesses', collect([$process]));
        $line = new QuantumRoLine(['pn' => 'PART-EXT', 'serial_number' => 'SN1', 'bom_ref' => 'QAEXT', 'ro_number' => 'R123']);
        $builder = app(\App\Services\QuantumRoMatrix::class);
        $matrix = $builder->build(collect([$line]), collect([$tdr]));
        $this->assertEmpty($matrix['rows'][0]['internal'] ?? []);
        $process->vendor_id = 123;
        $this->assertEmpty($builder->build(collect(), collect([$tdr]))['rows']);
        $process->vendor_id = null;
        $process->repair_order = 'R124';
        $this->assertEmpty($builder->build(collect(), collect([$tdr]))['rows']);
        $process->repair_order = 'AT';
        $matrix = $builder->build(collect([$line]), collect([$tdr]));
        $key = json_encode(['PART-EXT', 'SN1']);
        $this->assertCount(1, $matrix['rows'][0]['cells'][$key]);
        $this->assertCount(1, $matrix['rows'][0]['internal'][$key]);
    }

    public function test_applied_ro_with_empty_serial_joins_the_actual_tdr_part_column(): void
    {
        $wo = $this->createWorkorder();
        $part = \App\Models\Component::create(['manual_id' => $wo->unit->manual_id, 'part_number' => '300-QA-SLEEVE', 'name' => 'Repair Sleeve', 'ipl_num' => '1-1']);
        $tdr = \App\Models\Tdr::create(['workorder_id' => $wo->id, 'component_id' => $part->id, 'serial_number' => 'NSN', 'qty' => 1]);
        foreach (['AT', 'R-QA-NDT', 'R-QA-CAD'] as $index => $ro) {
            $name = \App\Models\ProcessName::create(['name' => 'QA Sleeve '.$index, 'code' => 'SLEEVE'.$index, 'process_sheet_name' => 'QA', 'show_in_process_picker' => true]);
            $process = \App\Models\TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $name->id, 'sort_order' => $index,
                'repair_order' => $ro, 'date_start' => '2026-07-28', 'date_finish' => $index ? '2026-08-20' : null]);
            if ($index) QuantumRoLine::create([
                'source_uid' => 'sleeve-matrix:'.$index, 'source_hash' => str_repeat('b', 64), 'wo_number' => 'W'.$wo->number,
                'pn' => $part->part_number, 'serial_number' => null, 'description' => 'Quantum sleeve', 'bom_ref' => $name->code,
                'ro_number' => $ro, 'out_date' => '2026-08-12', 'returned_date' => '2026-08-21', 'apply_status' => 'applied',
                'applied_target_table' => 'tdr_processes', 'applied_target_id' => $process->id,
                'applied_targets' => $index === 1 ? [['table' => 'tdr_processes', 'id' => $process->id]] : null,
            ]);
        }
        $html = $this->actingAs($this->createUserWithRole('Manager'))->getJson(route('mains.quantum-ro-lines', $wo))->assertOk()->json('html');
        $this->assertSame(3, substr_count($html, '<th scope="col"'));
        $this->assertSame(3, substr_count($html, 'data-ro-serial="NSN"'));
        foreach (['AT', 'R-QA-NDT', 'R-QA-CAD'] as $ro) $this->assertStringContainsString('>'.$ro.'</button>', $html);
        $this->assertStringContainsString('12/Aug/2026', $html);
        $this->assertStringContainsString('21/Aug/2026', $html);
        $this->assertStringNotContainsString('20/Aug/2026', $html);
        $this->assertStringNotContainsString('main-ro-part-complete', $html);
    }

    public function test_missing_serial_resolution_requires_one_verified_applied_identity(): void
    {
        $name = \App\Models\ProcessName::create(['name' => 'QA Link', 'code' => 'QALINK', 'process_sheet_name' => 'QA', 'show_in_process_picker' => true]);
        $makeTdr = function ($id, $serial) use ($name) {
            $process = new \App\Models\TdrProcess(['repair_order' => 'AT', 'date_finish' => '2026-08-01']);
            $process->id = $id;
            $process->setRelation('processName', $name);
            return (new \App\Models\Tdr(['serial_number' => $serial]))
                ->setRelation('component', new \App\Models\Component(['part_number' => 'P-LINK', 'name' => 'Linked part']))
                ->setRelation('tdrProcesses', collect([$process]));
        };
        $tdrs = collect([$makeTdr(101, 'SN1'), $makeTdr(102, 'SN2')]);
        $base = ['pn' => 'P-LINK', 'bom_ref' => 'QALINK', 'ro_number' => 'R1', 'apply_status' => 'applied',
            'applied_targets' => [['table' => 'tdr_processes', 'id' => 101]], 'returned_date' => '2026-08-01'];
        $builder = app(\App\Services\QuantumRoMatrix::class);
        foreach ([
            ['serial_number' => 'SN-OTHER'],
            ['apply_status' => 'unresolved'],
            ['applied_targets' => [['table' => 'tdr_processes', 'id' => 999]]],
            ['applied_targets' => [['table' => 'tdr_processes', 'id' => 101], ['table' => 'tdr_processes', 'id' => 102]]],
            ['pn' => 'P-OTHER'],
        ] as $override) {
            $line = new QuantumRoLine(array_replace($base, $override));
            $matrix = $builder->build(collect([$line]), $tdrs);
            $this->assertCount(3, $matrix['columns']);
            $key = json_encode([$line->pn, $line->serial_number ?: '']);
            $this->assertSame($line, $matrix['rows'][0]['cells'][$key][0]);
        }
        $matrix = $builder->build(collect([new QuantumRoLine($base)]), $tdrs);
        $this->assertCount(2, $matrix['columns']);
        $this->assertArrayHasKey(json_encode(['P-LINK', 'SN1']), $matrix['rows'][0]['cells']);
    }

    public function test_empty_state_and_authentication(): void
    {
        $wo = $this->createWorkorder(['number' => 887322]);
        $this->getJson(route('mains.quantum-ro-lines', $wo))->assertUnauthorized();
        $user = $this->createUserWithRole('Admin');
        $response = $this->actingAs($user)
            ->withSession(['auth.version' => (int) $user->auth_version, 'password_hash_web' => $user->getAuthPassword()])
            ->getJson(route('mains.quantum-ro-lines', $wo))->assertOk();
        $this->assertStringContainsString('No synchronized RO lines', $response->json('html'));
    }

    public function test_allowed_roles_can_see_the_tab_and_read_ro_data(): void
    {
        $wo = $this->createWorkorder(['number' => 887323]);
        foreach (['Admin', 'Manager', 'Technician', 'Team Leader', 'Paint'] as $role) {
            $user = $this->createUserWithRole($role);
            $this->actingAs($user)->withSession([
                'auth.version' => (int) $user->auth_version,
                'password_hash_web' => $user->getAuthPassword(),
            ]);
            $allowed = in_array($role, ['Admin', 'Manager', 'Technician', 'Team Leader'], true);
            $this->getJson(route('mains.quantum-ro-lines', $wo))->assertStatus($allowed ? 200 : 403);
            $page = $this->get(route('mains.show', $wo))->assertOk();
            $page->assertViewHas('mainTabs', fn ($tabs) => in_array('ro', $tabs, true) === $allowed);
            if ($allowed) {
                $page->assertSee('id="main-ro-panel"', false)->assertSee('data-main-tab="ro" role="tab"', false);
            } else {
                $page->assertDontSee('id="main-ro-panel"', false)
                    ->assertDontSee('data-main-tab="ro" role="tab"', false);
            }
        }
    }
}
