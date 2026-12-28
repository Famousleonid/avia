<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\ManualProcess;
use App\Models\Process;
use App\Models\ProcessName;
use App\Models\ProjectSetting;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class TdrProcessTravelerGroupFormTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_part_traveler_lists_one_machining_record_and_hides_separate_ec_rows(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['user_id' => $admin->id]);
        $component = Component::create([
            'manual_id' => $wo->unit->manual_id, 'name' => 'Rod', 'part_number' => 'TRAVELER-EC-ROD', 'ipl_num' => '1-355B',
        ]);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $component->id, 'serial_number' => 'TRAVELER-EC-SN', 'qty' => 1]);
        $machiningEc = ProcessName::firstOrCreate(['name' => 'Machining (EC)'], ['process_sheet_name' => 'MACHINING']);
        $machiningAt = ProcessName::firstOrCreate(['name' => 'Machining'], ['process_sheet_name' => 'MACHINING']);
        $ec = ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'EC']);
        $atSpec = Process::create(['process_names_id' => $machiningAt->id, 'process' => 'Prepare the bore']);
        $ecSpec = Process::create(['process_names_id' => $machiningEc->id, 'process' => 'Ream the bearing housing bore']);
        $vendor = Vendor::create(['name' => 'Machining vendor']);
        $override = Vendor::create(['name' => 'Second operation vendor']);

        $machining = TdrProcess::create([
            'tdrs_id' => $tdr->id, 'process_names_id' => $machiningEc->id, 'processes' => [$ecSpec->id, $atSpec->id],
            'ec' => true, 'sort_order' => 1, 'ignore_row' => false, 'repair_order' => 'AT', 'vendor_id' => $vendor->id,
            'specification_descriptions' => [$ecSpec->id => 'Reaming description', $atSpec->id => 'Preparation description'],
        ]);
        foreach ([false, true] as $standalone) {
            TdrProcess::create([
                'tdrs_id' => $tdr->id, 'process_names_id' => $ec->id, 'processes' => [$ecSpec->id],
                'standalone_ec_only' => $standalone, 'in_traveler' => true, 'traveler_group' => 2,
                'ignore_row' => false, 'sort_order' => 2, 'description' => 'Separate EC instructions',
            ]);
        }
        $paint = ProcessName::firstOrCreate(['name' => 'Paint'], ['process_sheet_name' => 'OTHER']);
        $paintSpec = Process::create(['process_names_id' => $paint->id, 'process' => 'Apply finish']);
        TdrProcess::create([
            'tdrs_id' => $tdr->id, 'process_names_id' => $paint->id, 'processes' => [$paintSpec->id],
            'in_traveler' => true, 'traveler_group' => 1, 'ignore_row' => false, 'sort_order' => 3,
        ]);
        $before = TdrProcess::where('tdrs_id', $tdr->id)->orderBy('id')->get()->map->getAttributes()->all();

        $response = $this->actingAs($admin)
            ->withSession(['auth.version' => (int) $admin->auth_version, 'password_hash_web' => $admin->getAuthPassword()])
            ->get(route('tdr-processes.travelForm', ['id' => $tdr->id, 'traveler_group' => 1,
                'row_vendor_ids' => [$machining->id => [$atSpec->id => $override->id]],
            ]))->assertOk()->assertDontSee('Separate EC instructions');
        $dom = new \DOMDocument();
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $numberedRows = '//table[contains(@class,"traveler-process-table")]/tbody/tr[td[1][normalize-space()]]';
        $tasks = array_map(fn ($cell) => trim($cell->textContent),
            iterator_to_array($xpath->query($numberedRows.'/td[2]'), false));
        $this->assertSame(['Machining (EC)', 'Outcoming inspection', 'Paint', 'Receiving inspection'], $tasks);
        $rows = $xpath->query($numberedRows);
        $cells = $xpath->query('./td', $rows->item(0));
        $operations = $xpath->query('./ol/li', $cells->item(2));
        $this->assertCount(2, $operations);
        $this->assertStringContainsString('Ream the bearing housing bore (EC)', $operations->item(0)->textContent);
        $this->assertStringContainsString('Reaming description', $operations->item(0)->textContent);
        $this->assertStringContainsString('Prepare the bore', $operations->item(1)->textContent);
        $this->assertStringContainsString('Preparation description', $operations->item(1)->textContent);
        $this->assertStringNotContainsString('(EC)', $operations->item(1)->textContent);
        $this->assertSame('AT', trim($cells->item(3)->textContent));
        $this->assertSame([$vendor->name, $override->name], array_map(fn ($item) => trim($item->textContent),
            iterator_to_array($xpath->query('./ol/li', $cells->item(4)), false)));
        $this->assertSame('2', trim($xpath->query('./td[1]', $rows->item(1))->item(0)->textContent));
        $this->assertSame($before, TdrProcess::where('tdrs_id', $tdr->id)->orderBy('id')->get()->map->getAttributes()->all());
    }

    public function test_traveler_print_includes_whole_part_route_without_changing_group_or_ro_data(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['user_id' => $admin->id]);
        $component = Component::create(['manual_id' => $wo->unit->manual_id, 'name' => 'Tube, Sliding', 'part_number' => 'ALL-ROUTE-PN', 'ipl_num' => '13-180B']);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $component->id, 'serial_number' => 'L0070', 'qty' => 1]);
        $vendor = Vendor::create(['name' => 'Original traveler vendor']);
        $override = Vendor::create(['name' => 'Selected traveler vendor']);
        $external = Vendor::create(['name' => 'Standalone vendor']);
        $rows = collect();
        foreach ([['Machining (EC)', null, 'R-MACH', $external], ['Chrome stripping', 1, 'R-T1', $vendor], ['Chrome plating', 1, 'R-T1', $vendor], ['NDT-4', 2, 'R-T2', $vendor], ['Paint', null, null, null]] as $i => [$name, $group, $ro, $rowVendor]) {
            $pn = ProcessName::firstOrCreate(['name' => $name], ['process_sheet_name' => 'OTHER', 'form_number' => 'QA', 'print_form' => true]);
            $spec = Process::create(['process_names_id' => $pn->id, 'process' => 'Route specification '.$i]);
            $specIds = [$spec->id];
            if ($i === 2) $specIds[] = Process::create(['process_names_id' => $pn->id, 'process' => 'Second plating specification'])->id;
            $rows->push(TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $pn->id, 'processes' => $specIds,
                'sort_order' => $i, 'in_traveler' => $group !== null, 'traveler_group' => $group,
                'repair_order' => $ro, 'vendor_id' => $rowVendor?->id, 'ignore_row' => false, 'description' => 'Detail instruction '.$i]));
        }
        $ec = ProcessName::firstOrCreate(['name' => 'EC'], ['process_sheet_name' => 'OTHER', 'form_number' => 'QA']);
        $concession = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $ec->id, 'processes' => [],
            'sort_order' => 0, 'in_traveler' => false, 'ignore_row' => false, 'description' => 'Standalone concession']);
        $hidden = $rows->first()->replicate(); $hidden->ignore_row = true; $hidden->description = 'Ignored operation'; $hidden->save();
        $otherTdr = $tdr->replicate(); $otherTdr->serial_number = 'OTHER-PART'; $otherTdr->save();
        $otherRow = $rows->first()->replicate(); $otherRow->tdrs_id = $otherTdr->id; $otherRow->description = 'Another part operation'; $otherRow->save();
        $unnamed = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => null, 'processes' => [],
            'sort_order' => 8, 'in_traveler' => false, 'ignore_row' => false, 'description' => 'Unnamed inspection still prints']);
        $legacyInspections = collect();
        foreach (['outgoing', 'receiving'] as $stage) {
            $legacySpec = Process::create(['process_names_id' => null, 'process' => 'Visual/dimensional']);
            $legacyInspections->push(TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => null,
                'processes' => [$legacySpec->id], 'sort_order' => 7, 'in_traveler' => $stage === 'receiving',
                'traveler_group' => $stage === 'receiving' ? 2 : null, 'ignore_row' => false,
                'description' => 'Inspection stage: '.$stage, 'repair_order' => 'R-LEGACY', 'vendor_id' => $vendor->id]));
        }
        $vendorDefaults = [];
        foreach (['Machining (AT)', 'Stress Relief', 'Machining (Outside)'] as $name) {
            $pn = ProcessName::firstOrCreate(['name' => $name], ['process_sheet_name' => 'OTHER', 'form_number' => 'QA']);
            $vendorDefaults[$name] = TdrProcess::create([
                'tdrs_id' => $tdr->id, 'process_names_id' => $pn->id, 'processes' => [],
                'sort_order' => 0, 'in_traveler' => false, 'ignore_row' => false, 'repair_order' => 'R-EXTERNAL',
            ]);
        }
        $groupStress = $vendorDefaults['Stress Relief']->replicate();
        $groupStress->in_traveler = true;
        $groupStress->traveler_group = 1;
        $groupStress->sort_order = 2;
        $groupStress->repair_order = 'R-T1';
        $groupStress->vendor_id = $external->id;
        $groupStress->save();
        $before = TdrProcess::orderBy('id')->get()->map->getAttributes()->all();
        $this->actingAs($admin)->withSession(['auth.version' => (int) $admin->auth_version, 'password_hash_web' => $admin->getAuthPassword()]);
        foreach ([[1, $override->id], [2, $override->id], [1, null]] as [$selected, $selectedVendorId]) {
            $response = $this->get(route('tdr-processes.travelForm', ['id' => $tdr->id, 'traveler_group' => $selected, 'vendor_id' => $selectedVendorId]))->assertOk();
            $response->assertSeeInOrder(['Route specification 0', 'Route specification 1', 'Route specification 2', 'Second plating specification', 'Route specification 3', 'Route specification 4'])
                ->assertDontSee('Ignored operation')->assertDontSee('Another part operation')->assertSee('Unnamed inspection still prints');
            $dom = new \DOMDocument(); @$dom->loadHTML($response->getContent()); $xpath = new \DOMXPath($dom);
            $response->assertDontSee('Inspection stage: outgoing')->assertDontSee('Inspection stage: receiving');
            $response->assertDontSee('Standalone concession')->assertSee('Machining (EC)');
            $this->assertCount(0, $xpath->query('//tr[@data-process-id="'.$concession->id.'"]'));
            foreach ($legacyInspections as $legacyInspection) {
                $this->assertCount(0, $xpath->query('//tr[@data-process-id="'.$legacyInspection->id.'"]'));
            }
            $this->assertCount(1, $xpath->query('//tr[@data-process-id="'.$unnamed->id.'"]'));
            foreach ($vendorDefaults as $name => $row) {
                $cells = $xpath->query('//tr[@data-process-id="'.$row->id.'"]/td');
                $outside = $name === 'Machining (Outside)';
                $this->assertSame($outside ? 'R-EXTERNAL' : 'W'.$wo->number, trim($cells[3]->textContent));
                $this->assertSame($outside ? '' : 'AT', trim($cells[4]->textContent));
            }
            $cells = $xpath->query('//tr[@data-process-id="'.$groupStress->id.'"]/td');
            $this->assertSame('R-T1', trim($cells[3]->textContent));
            $this->assertSame($selected === 1 && $selectedVendorId ? $override->name : $vendor->name, trim($cells[4]->textContent));
            $this->assertSame(2, substr_count($response->getContent(), '<strong>Receiving inspection</strong>'));
            $this->assertSame(2, substr_count($response->getContent(), '<strong>Outcoming inspection</strong>'));
            foreach ($rows as $row) {
                $printed = $xpath->query('//tr[@data-process-id="'.$row->id.'"]');
                $this->assertCount(count($row->processes), $printed);
                foreach ($printed as $tr) {
                    $this->assertSame($row->in_traveler && $row->traveler_group === $selected, str_contains($tr->getAttribute('class'), 'traveler-selected'));
                    $cells = $xpath->query('./td', $tr);
                    $this->assertSame((string) $row->repair_order, trim($cells[3]->textContent));
                    $this->assertSame($row->in_traveler ? ($row->traveler_group === $selected && $selectedVendorId ? $override->name : $vendor->name) : ($row->vendor_id ? $external->name : ''), trim($cells[4]->textContent));
                }
            }
            foreach ($xpath->query('//tbody/tr[not(@data-process-id)]') as $tr) {
                $cells = $xpath->query('./td', $tr);
                $this->assertSame('', trim($cells[4]->textContent));
                if (trim($cells[1]->textContent) !== '') {
                    $this->assertSame('AT', trim($cells[3]->textContent));
                }
            }
            if (getenv('TRAVELER_ROUTE_QA_EXPORT')) file_put_contents(base_path('codex-test-runtime/traveler-whole-route-t'.$selected.'.html'), $response->getContent());
        }
        $response = $this->get(route('tdr-processes.travelForm', ['id' => $tdr->id, 'traveler_group' => 1,
            'vendor_id' => $override->id, 'row_vendor_ids' => [
                $rows[0]->id => [$rows[0]->processes[0] => $vendor->id],
                $rows[4]->id => [0 => $external->id],
                $rows[3]->id => [0 => $external->id], // Cannot override another Traveler group.
                $otherRow->id => [0 => $external->id],
                $vendorDefaults['Machining (AT)']->id => [0 => $external->id],
                $vendorDefaults['Stress Relief']->id => [0 => $external->id],
                $vendorDefaults['Machining (Outside)']->id => [0 => $external->id],
            ]]))->assertOk();
        $dom = new \DOMDocument(); @$dom->loadHTML($response->getContent()); $xpath = new \DOMXPath($dom);
        foreach ([[$rows[0], 'R-MACH', $vendor->name], [$rows[4], '', $external->name], [$rows[3], 'R-T2', $vendor->name]] as [$row, $ro, $expectedVendor]) {
            $cells = $xpath->query('//tr[@data-process-id="'.$row->id.'"]/td');
            $this->assertSame($ro, trim($cells[3]->textContent));
            $this->assertSame($expectedVendor, trim($cells[4]->textContent));
        }
        foreach ($vendorDefaults as $row) {
            $cells = $xpath->query('//tr[@data-process-id="'.$row->id.'"]/td');
            $this->assertSame('R-EXTERNAL', trim($cells[3]->textContent));
            $this->assertSame($external->name, trim($cells[4]->textContent));
        }
        $at = Vendor::firstOrCreate(['name' => 'Aviatechnik Corporation']);
        $response = $this->get(route('tdr-processes.travelForm', ['id' => $tdr->id, 'traveler_group' => 1,
            'vendor_id' => $at->id, 'row_vendor_ids' => [$rows[0]->id => [0 => $at->id]]]))->assertOk();
        $dom = new \DOMDocument();
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        foreach ([$rows[0], $rows[1]] as $row) {
            $cells = $xpath->query('//tr[@data-process-id="'.$row->id.'"]/td');
            $this->assertSame('W'.$wo->number, trim($cells[3]->textContent));
            $this->assertSame('AT', trim($cells[4]->textContent));
        }
        $this->assertSame($before, TdrProcess::orderBy('id')->get()->map->getAttributes()->all());
    }

    public function test_print_keeps_interleaved_travelers_together_like_tdr_without_writing_order(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['user_id' => $admin->id]);
        $component = Component::create(['manual_id' => $wo->unit->manual_id, 'name' => 'TORQUE LINK UPPER', 'part_number' => '49205-107', 'ipl_num' => '3-1280']);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $component->id, 'serial_number' => 'MK030379', 'qty' => 1]);
        $rows = collect();
        foreach ([null, null, 1, 1, 1, 1, 1, 1, null, 1, 1, null, 2, null, 2] as $index => $group) {
            $name = in_array($index, [1, 8]) ? 'Machining (AT)' : 'NDT-1';
            $pn = ProcessName::firstOrCreate(['name' => $name], ['process_sheet_name' => 'OTHER', 'form_number' => 'QA']);
            $spec = Process::create(['process_names_id' => $pn->id, 'process' => 'Order specification '.$index]);
            $rows->push(TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $pn->id, 'processes' => [$spec->id],
                'sort_order' => $index + 1, 'in_traveler' => $group !== null, 'traveler_group' => $group, 'ignore_row' => false,
                'repair_order' => 'R-ROW-'.$index]));
        }
        $before = $rows->map(fn ($row) => $row->fresh()->getAttributes())->all();
        $this->actingAs($admin);
        foreach ([1, 2] as $selected) {
            $response = $this->get(route('tdr-processes.travelForm', ['id' => $tdr->id, 'traveler_group' => $selected]))->assertOk();
            $dom = new \DOMDocument(); @$dom->loadHTML($response->getContent()); $xpath = new \DOMXPath($dom);
            $expected = [0, 1, 2, 3, 4, 5, 6, 7, 9, 10, 8, 11, 12, 14, 13];
            $printed = $xpath->query('//tr[@data-process-id]');
            $this->assertSame(array_map(fn ($i) => (string) $rows[$i]->id, $expected), array_map(fn ($tr) => $tr->getAttribute('data-process-id'), iterator_to_array($printed)));
            foreach ($expected as $position => $index) {
                $expectedRo = in_array($index, [1, 8], true) ? 'W'.$wo->number : 'R-ROW-'.$index;
                $this->assertSame($expectedRo, trim($xpath->query('./td', $printed[$position])[3]->textContent));
            }
            $this->assertSame(2, substr_count($response->getContent(), '<strong>Outcoming inspection</strong>'));
            $this->assertSame(2, substr_count($response->getContent(), '<strong>Receiving inspection</strong>'));
            if (getenv('TRAVELER_ORDER_QA_EXPORT')) file_put_contents(getenv('TRAVELER_ORDER_QA_EXPORT'), $response->getContent());
        }
        $this->assertSame($before, $rows->map(fn ($row) => $row->fresh()->getAttributes())->all());
    }

    public function test_traveler_group_standard_form_prints_only_grouped_ndt_processes(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $manualId = $workorder->unit->manual_id;
        $suffix = uniqid();

        $component = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'TR-GRP-PN-' . $suffix,
            'name' => 'Traveler Group Component',
            'ipl_num' => '11-240A',
            'eff_code' => 'ALL',
        ]);

        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'TR-GRP-SN-' . $suffix,
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $ndt1 = ProcessName::query()->firstOrCreate(
            ['name' => 'NDT-1'],
            ['process_sheet_name' => 'NDT', 'form_number' => 'NDT', 'print_form' => true]
        );
        $ndt1->forceFill(['print_form' => true])->save();
        $ndt4 = ProcessName::query()->firstOrCreate(
            ['name' => 'NDT-4'],
            ['process_sheet_name' => 'NDT', 'form_number' => 'NDT', 'print_form' => true]
        );
        $ndt4->forceFill(['print_form' => true])->save();

        $groupedMagnetic = Process::query()->create([
            'process_names_id' => $ndt1->id,
            'process' => 'Traveler grouped magnetic ' . $suffix,
        ]);
        $groupedPenetrant = Process::query()->create([
            'process_names_id' => $ndt4->id,
            'process' => 'Traveler grouped penetrant ' . $suffix,
        ]);
        $outsidePenetrant = Process::query()->create([
            'process_names_id' => $ndt4->id,
            'process' => 'Traveler outside penetrant ' . $suffix,
        ]);

        foreach ([$groupedMagnetic, $groupedPenetrant, $outsidePenetrant] as $process) {
            ManualProcess::query()->create([
                'manual_id' => $manualId,
                'processes_id' => $process->id,
            ]);
        }

        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $ndt1->id,
            'processes' => [$groupedMagnetic->id],
            'in_traveler' => true,
            'traveler_group' => 1,
            'ignore_row' => false,
            'sort_order' => 1,
        ]);
        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $ndt4->id,
            'processes' => [$groupedPenetrant->id],
            'in_traveler' => true,
            'traveler_group' => 1,
            'ignore_row' => false,
            'sort_order' => 2,
        ]);
        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $ndt4->id,
            'processes' => [$outsidePenetrant->id],
            'in_traveler' => true,
            'traveler_group' => 2,
            'ignore_row' => false,
            'sort_order' => 3,
        ]);

        $vendor = Vendor::query()->create(['name' => 'Traveler Form Vendor ' . $suffix]);

        $this->actingAs($admin)
            ->get(route('tdr-processes.travelerGroupStandardForm', [
                'tdrId' => $tdr->id,
                'traveler_group' => 1,
                'vendor_id' => $vendor->id,
            ]))
            ->assertOk()
            ->assertSee('NDT PROCESS SHEET')
            ->assertSee($groupedMagnetic->process)
            ->assertSee($groupedPenetrant->process)
            ->assertSee($vendor->name)
            ->assertDontSee($outsidePenetrant->process);
    }

    public function test_part_traveler_form_prints_traveler_group_marker_before_qr(): void
    {
        ProjectSetting::setBoolean(ProjectSetting::PRINT_FORMS_QR_ENABLED, true);

        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $manualId = $workorder->unit->manual_id;
        $suffix = uniqid();

        $component = Component::query()->create([
            'manual_id' => $manualId,
            'part_number' => 'TR-FORM-PN-' . $suffix,
            'name' => 'Traveler Form Component',
            'ipl_num' => '11-240A',
            'eff_code' => 'ALL',
        ]);

        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'TR-FORM-SN-' . $suffix,
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $processName = ProcessName::query()->firstOrCreate(
            ['name' => 'Machining'],
            ['process_sheet_name' => 'MACHINING', 'form_number' => 'MACH', 'print_form' => true]
        );

        $groupTwoProcess = Process::query()->create([
            'process_names_id' => $processName->id,
            'process' => 'Traveler group two process ' . $suffix,
        ]);

        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'processes' => [$groupTwoProcess->id],
            'description' => "Machining\n".$groupTwoProcess->process."\nKeep this additional instruction.",
            'in_traveler' => true,
            'traveler_group' => 2,
            'ignore_row' => false,
            'sort_order' => 1,
        ]);

        $this->withSession(['auth.version' => (int) $admin->auth_version, 'password_hash_web' => $admin->getAuthPassword()]);
        $response = $this->actingAs($admin)->get(route('tdr-processes.travelForm', [
            'id' => $tdr->id,
            'traveler_group' => 2,
        ]));

        $response
            ->assertOk()
            ->assertSee($groupTwoProcess->process)
            ->assertSee('Keep this additional instruction.')
            ->assertSeeInOrder([$groupTwoProcess->process, 'Receiving inspection'])
            ->assertSee('data-screen-placement="page"', false)
            ->assertSee('system-print-qr__label">T2</span><span class="system-print-qr__code"', false)
            ->assertSee('<thead>', false)
            ->assertSee('font-size: 14px !important', false)
            ->assertSee('right: 2mm;', false)
            ->assertSee('top: 1mm;', false);

        $this->assertSame(1, substr_count($response->getContent(), $groupTwoProcess->process));
        $this->assertDoesNotMatchRegularExpression('/class="fs-8 process-description"[^>]*>\s*Machining/', $response->getContent());

        $this->actingAs($admin)
            ->get(route('tdr-processes.processesBody', ['tdrId' => $tdr->id]))
            ->assertOk()
            ->assertSee('Form traveler')
            ->assertDontSee('Form standart');
    }

    public function test_part_traveler_places_receiving_inspection_immediately_before_ndt_6(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $suffix = uniqid();

        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'TR-NDT6-PN-' . $suffix,
            'name' => 'Traveler NDT-6 Component',
            'ipl_num' => '11-240B',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'TR-NDT6-SN-' . $suffix,
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $preNdtName = ProcessName::query()->create([
            'name' => 'Traveler before NDT-6 ' . $suffix,
            'process_sheet_name' => 'TRAVELER',
            'form_number' => 'TRV',
            'print_form' => false,
            'show_in_process_picker' => true,
        ]);
        $ndt6Name = ProcessName::query()->firstOrCreate(
            ['name' => 'NDT-6 (Eddy Current)'],
            [
                'process_sheet_name' => 'NDT',
                'form_number' => 'NDT-6',
                'print_form' => true,
                'show_in_process_picker' => true,
            ]
        );
        $beforeProcess = Process::query()->create([
            'process_names_id' => $preNdtName->id,
            'process' => 'Traveler process before receiving ' . $suffix,
        ]);
        $ndt6Process = Process::query()->create([
            'process_names_id' => $ndt6Name->id,
            'process' => 'Traveler NDT-6 instruction ' . $suffix,
        ]);

        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $preNdtName->id,
            'processes' => [$beforeProcess->id],
            'in_traveler' => true,
            'traveler_group' => 1,
            'ignore_row' => false,
            'sort_order' => 1,
        ]);
        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $ndt6Name->id,
            'processes' => [$ndt6Process->id],
            'in_traveler' => true,
            'traveler_group' => 1,
            'ignore_row' => false,
            'sort_order' => 2,
        ]);

        $this->withSession(['auth.version' => (int) $admin->auth_version, 'password_hash_web' => $admin->getAuthPassword()]);
        $response = $this->actingAs($admin)->get(route('tdr-processes.travelForm', [
            'id' => $tdr->id,
            'traveler_group' => 1,
        ]));

        $response
            ->assertOk()
            ->assertSeeInOrder([
                $beforeProcess->process,
                'Receiving inspection',
                'NDT-6 (Eddy Current)',
                $ndt6Process->process,
            ]);

        $this->assertSame(1, substr_count((string) $response->getContent(), 'Receiving inspection'));
    }
}
