<?php
namespace Tests\Feature;

use App\Models\{Customer, EcRegisterEntry, Process, ProcessName, StdProcess, Tdr, TdrProcess, Workorder, WorkorderStdProcess, WoBushing, WoBushingBatch, WoBushingLine, WoBushingProcess};
use App\Services\{QuantumKitIssues, WorkorderPartsList, WorkorderStatus};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\{BuildsDomainData, TestCase};

class WorkorderStatusTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_parallel_forecast_uses_approval_and_actual_completion_dates(): void
    {
        $forecast = app(\App\Services\WorkorderCompletionForecast::class);
        $wo = $this->createWorkorder(['approve_at'=>'2026-09-01']);
        $wo->expected_completion_date = '2026-12-01';
        $wo->save();
        $operations = collect([
            ['days'=>60, 'start'=>'2026-09-20', 'finish'=>null],
            ['days'=>30, 'start'=>null, 'finish'=>null],
        ]);
        $this->assertSame(60, $forecast->calculate($wo, $operations->map(fn ($operation) => collect([$operation])))['days']);
        $operations[0] = ['days'=>60, 'start'=>'2026-09-02', 'finish'=>'2026-09-11'];
        $this->assertSame(30, $forecast->calculate($wo, $operations->map(fn ($operation) => collect([$operation])))['days']);
        $operations[1] = ['days'=>30, 'start'=>null, 'finish'=>'2026-09-06'];
        $this->assertSame('2026-09-11', $forecast->calculate($wo, $operations->map(fn ($operation) => collect([$operation])))['date']->format('Y-m-d'));
        $operations[1] = ['days'=>30, 'start'=>null, 'finish'=>'2026-11-10'];
        $this->assertSame(70, $forecast->calculate($wo, $operations->map(fn ($operation) => collect([$operation])))['days']);
        $this->assertSame('2026-12-01', $wo->fresh()->expected_completion_date->format('Y-m-d'));
        $this->assertTrue($forecast->calculate($wo, collect())['date']->isSameDay(today()));
    }

    public function test_zero_day_forecast_shows_today_with_or_without_processes(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-29 12:00:00'));
        try {
            $forecast = app(\App\Services\WorkorderCompletionForecast::class);
            $wo = $this->createWorkorder(['approve_at'=>'2026-08-01']);
            foreach ([collect(), collect([collect()]), collect([collect([['days'=>0,'finish'=>null]])])] as $routes) {
                $result = $forecast->calculate($wo, $routes);
                $this->assertSame(0, $result['days']);
                $this->assertSame('2026-09-29', $result['date']->format('Y-m-d'));
            }
            // Nonzero overdue estimates still use the approved route calculation.
            $positive = $forecast->calculate($wo, collect([collect([['days'=>22,'finish'=>null]])]));
            $this->assertSame('2026-08-23', $positive['date']->format('Y-m-d'));
            $this->mock(WorkorderPartsList::class, fn ($m) => $m->shouldReceive('rows')->andReturn(collect()));
            $card = app(WorkorderStatus::class)->forWorkorder($wo);
            $html = view('admin.workorders.partials.status-forecast', ['card' => $card, 'wo' => $wo])->render();
            $this->assertStringContainsString('29/Sep/2026', $html);
        } finally {
            $this->travelBack();
        }
    }

    public function test_traveler_group_uses_longest_member_and_actual_group_completion(): void
    {
        $wo = $this->createWorkorder(['approve_at'=>'2026-09-01']);
        $component = $this->createComponent($wo->unit->manual);
        $tdr = Tdr::create(['workorder_id'=>$wo->id,'component_id'=>$component->id,'qty'=>4]);
        $traveler = ProcessName::firstOrCreate(['name'=>'Traveler'], ['process_sheet_name'=>'Traveler','form_number'=>'TEST']);
        $traveler->update(['std_days'=>null]);
        $rows = collect();
        foreach (['Machining'=>120, 'NDT-1'=>90] as $name=>$days) {
            $type = ProcessName::firstOrCreate(['name'=>$name], ['process_sheet_name'=>$name,'form_number'=>'TEST']);
            $type->update(['std_days'=>$days, 'show_in_process_picker'=>true]);
            $rows->push(TdrProcess::create(['tdrs_id'=>$tdr->id,'process_names_id'=>$type->id,'in_traveler'=>true,'traveler_group'=>1]));
        }
        $this->mock(WorkorderPartsList::class, fn($m)=>$m->shouldReceive('rows')->andReturn(collect()));
        $status = app(WorkorderStatus::class);
        $this->assertSame(120, $status->forWorkorder($wo)['duration_days']);
        $rows[0]->update(['date_finish'=>'2026-09-11']);
        $this->assertSame(120, $status->forWorkorder($wo)['duration_days']);
        $traveler->update(['std_days'=>45]);
        $this->assertSame(120, $status->forWorkorder($wo)['duration_days']);
        $rows[1]->update(['date_finish'=>'2026-09-21']);
        $this->assertSame(20, $status->forWorkorder($wo)['duration_days']);
    }

    public function test_rod_traveler_is_one_current_shipment_followed_by_silver_plating(): void
    {
        // W107912 / 190-70974-005: all seven Traveler members share the same RO and sent date.
        $wo = $this->createWorkorder(['approve_at'=>'2026-09-08']);
        $component = $this->createComponent($wo->unit->manual, ['part_number'=>'190-70974-005', 'ipl_num'=>'1-375B', 'name'=>'ROD']);
        $tdr = Tdr::create(['workorder_id'=>$wo->id, 'component_id'=>$component->id, 'qty'=>1]);
        $vendor = \App\Models\Vendor::firstOrCreate(['name'=>'Airco Plating Co., Inc.']);
        $members = collect();
        $order = 0;
        foreach (['Chrome stripping'=>21, 'NDT-1'=>3, 'Shot peening'=>14, 'Chrome plating'=>45,
            'Chrome plating, Thin Dens'=>45, 'NDT-4'=>3, 'Passivation'=>21, 'Silver plating'=>21, 'Paint'=>5] as $name=>$days) {
            $type = ProcessName::firstOrCreate(['name'=>$name], ['process_sheet_name'=>$name, 'form_number'=>'TEST']);
            $type->update(['std_days'=>$days, 'show_in_process_picker'=>true]);
            $isTraveler = ++$order <= 7;
            $row = TdrProcess::create(['tdrs_id'=>$tdr->id, 'process_names_id'=>$type->id, 'sort_order'=>$order,
                'in_traveler'=>$isTraveler, 'traveler_group'=>$isTraveler ? 1 : null,
                'date_start'=>$isTraveler ? '2026-09-10' : null, 'repair_order'=>$isTraveler ? 'R9345' : null,
                'vendor_id'=>$isTraveler ? $vendor->id : null]);
            if ($isTraveler) $members->push($row);
        }
        $this->mock(WorkorderPartsList::class, fn ($m) => $m->shouldReceive('rows')->andReturn(collect()));
        $status = app(WorkorderStatus::class);
        $card = $status->forWorkorder($wo);
        $part = $card['processes']->first();
        $this->assertSame(68, $card['duration_days']); // max(21,3,14,45,45,3,21) + 2 transfer + 21 Silver.
        $this->assertSame('2026-11-15', $card['isd']->format('Y-m-d'));
        $this->assertSame(['Traveler', 'Silver plating', 'Paint'], $part['pending']->pluck('name')->all());
        $this->assertSame([45,21,5], $part['pending']->pluck('days')->all());
        $this->assertSame('Traveler', $part['current']['name']);
        $this->assertSame('R9345', $part['current']['ro']);
        $this->assertSame($vendor->name, $part['current']['vendor']);
        $this->assertSame(2, $part['ahead']);
        $this->assertSame(0, $part['earlier_pending']);
        $this->assertSame(1, $card['sent_qty']);
        $html = view('admin.workorders.partials.status-processes', ['card' => $card, 'rows' => $card['processes']])->render();
        $this->assertStringContainsString('Traveler', $html);
        $this->assertStringContainsString('Silver plating', $html);
        $this->assertStringNotContainsString('Passivation', $html);
        foreach (['2026-10-14'=>11, '2026-10-25'=>0, '2026-10-26'=>-1] as $today=>$remaining) {
            $this->travelTo(\Illuminate\Support\Carbon::parse($today.' 23:00:00'));
            try {
                $timed = $status->forWorkorder($wo);
                $current = $timed['processes']->first()['current'];
                $this->assertSame($remaining, $current['remaining_days']);
                $this->assertSame('2026-10-25', $current['due']->format('Y-m-d'));
                $this->assertNull($timed['processes']->first()['pending'][1]['remaining_days']);
                $timedHtml = view('admin.workorders.partials.status-processes', ['card' => $timed, 'rows' => $timed['processes']])->render();
                $this->assertStringContainsString($remaining.' days left', $timedHtml);
                $this->assertSame($remaining < 0, str_contains($timedHtml, 'class="ws-process-remaining ws-process-overdue"'));
            } finally {
                $this->travelBack();
            }
        }
        // A partial return must not release the following standalone operation.
        $members->first()->update(['date_finish'=>'2026-10-01']);
        $this->assertSame('Traveler', $status->forWorkorder($wo)['processes']->first()['current']['name']);
        foreach ($members as $member) $member->update(['date_finish'=>'2026-10-10']);
        $returned = $status->forWorkorder($wo);
        $this->assertSame('Silver plating', $returned['processes']->first()['current']['name']);
        $this->assertFalse($returned['processes']->first()['current']['sent']);
        $this->assertSame('2026-11-02', $returned['isd']->format('Y-m-d'));
    }

    public function test_independent_part_bushing_and_std_routes_use_sequential_steps(): void
    {
        $instruction = $this->createInstruction(['use_std_processes' => true]);
        $wo = $this->createWorkorder(['approve_at' => '2026-09-01', 'instruction_id' => $instruction->id]);
        $component = $this->createComponent($wo->unit->manual);
        $listComponent = $this->createComponent($wo->unit->manual, ['ipl_num' => '8-20', 'ndt_list' => true, 'cad_list' => true]);
        foreach (['ndt', 'cad'] as $type) {
            StdProcess::firstOrCreate(['manual_id' => $wo->unit->manual_id, 'component_id' => $listComponent->id, 'std' => $type], ['process' => '1', 'qty' => 1]);
        }
        $types = [];
        foreach (['Machining'=>20,'NDT-1'=>5,'STD NDT List'=>20,'STD CAD List'=>15,'STD Paint List'=>100] as $name=>$days) {
            $type = ProcessName::firstOrCreate(['name'=>$name], ['process_sheet_name'=>$name,'form_number'=>'TEST']);
            $type->update(['std_days'=>$days,'show_in_process_picker'=>!str_starts_with($name,'STD')]);
            $types[$name] = $type;
        }
        $tdr = Tdr::create(['workorder_id'=>$wo->id,'component_id'=>$component->id,'qty'=>4]);
        // Insert out of order: the saved route order must win.
        TdrProcess::create(['tdrs_id'=>$tdr->id,'process_names_id'=>$types['NDT-1']->id,'sort_order'=>2]);
        TdrProcess::create(['tdrs_id'=>$tdr->id,'process_names_id'=>$types['Machining']->id,'sort_order'=>1,'date_finish'=>'2026-09-03']);
        $std = collect();
        foreach (['cad'=>'STD CAD List','ndt'=>'STD NDT List','paint'=>'STD Paint List'] as $key=>$name) {
            $std[$key] = \App\Models\WorkorderStdProcess::create(['workorder_id'=>$wo->id,'std_type'=>$key,'process_name_id'=>$types[$name]->id]);
        }
        $b = WoBushing::create(['workorder_id'=>$wo->id]);
        $line = WoBushingLine::create(['wo_bushing_id'=>$b->id,'workorder_id'=>$wo->id,'component_id'=>$component->id,'qty'=>3,'qty_remaining'=>3]);
        $batches = [];
        foreach (['NDT-1','Machining'] as $name) {
            $p = Process::create(['process_names_id'=>$types[$name]->id,'process'=>'Instruction']);
            $batch = WoBushingBatch::create(['workorder_id'=>$wo->id,'process_id'=>$p->id,'route_number'=>1]);
            WoBushingProcess::create(['wo_bushing_line_id'=>$line->id,'process_id'=>$p->id,'batch_id'=>$batch->id,'qty'=>3]);
            $batches[$name] = $batch;
        }
        $status = app(WorkorderStatus::class);
        // Add 2 days between steps: part = 2 + 2 + 5; bushing = 20 + 2 + 5; STD = 20 + 2 + 15.
        $this->assertSame(37, $status->forWorkorder($wo)['duration_days']);
        $this->assertSame(37, $status->forecastDetails($wo)['duration_days']);
        $std['ndt']->update(['date_finish'=>'2026-09-04']);
        $this->assertSame(27, $status->forWorkorder($wo)['duration_days']);
        $batches['Machining']->update(['date_finish'=>'2026-09-05']);
        $this->assertSame(20, $status->forWorkorder($wo)['duration_days']);
        $std['cad']->update(['ignore_row'=>true]);
        $this->assertSame(11, $status->forWorkorder($wo)['duration_days']);
    }

    public function test_parts_are_sorted_by_next_descending_and_pending_steps_keep_route_order(): void
    {
        $wo = $this->createWorkorder();
        foreach ([1,3,2] as $count) {
            $component = $this->createComponent($wo->unit->manual);
            $tdr = Tdr::create(['workorder_id'=>$wo->id,'component_id'=>$component->id,'qty'=>1]);
            foreach (range($count,1) as $step) {
                $type = ProcessName::firstOrCreate(['name'=>'Route step '.$step], ['process_sheet_name'=>'Test','form_number'=>'TEST','std_days'=>$step,'show_in_process_picker'=>true]);
                TdrProcess::create(['tdrs_id'=>$tdr->id,'process_names_id'=>$type->id,'sort_order'=>$step]);
            }
        }
        $this->mock(WorkorderPartsList::class, fn($m)=>$m->shouldReceive('rows')->andReturn(collect()));
        $card = app(WorkorderStatus::class)->forWorkorder($wo);
        $this->assertSame([2,1,0],$card['processes']->pluck('ahead')->all());
        $this->assertSame(['Route step 1','Route step 2','Route step 3'],$card['processes'][0]['pending']->pluck('name')->all());
        $html = view('admin.workorders.partials.status-processes', ['card' => $card, 'rows' => $card['processes']])->render();
        $this->assertStringContainsString('aria-haspopup="dialog"',$html);
        $this->assertStringNotContainsString('class="ws-remaining-row"',$html);
    }

    public function test_manual_completion_date_is_shared_validated_authorized_and_logged(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $wo = $this->createWorkorder();
        $url = route('workorders.status.completion-date', $wo);
        $listUrl = route('workorders.status',['workorder_id'=>$wo->id,'state'=>'all']);
        $this->actingAs($manager);
        $this->assertStringContainsString('data-ecd-history="No recorded ECD changes"', $this->getJson($listUrl)->assertOk()->json('html'));
        $savedDate = $this->patchJson($url, ['expected_completion_date'=>'15/Oct/2026'])
            ->assertOk()->assertJsonPath('date','15/Oct/2026');
        $this->assertSame('2026-10-15', $wo->fresh()->expected_completion_date->format('Y-m-d'));
        $log = \Spatie\Activitylog\Models\Activity::where('subject_type', get_class($wo))->where('subject_id',$wo->id)->latest('id')->first();
        $this->assertSame($manager->id, $log->causer_id);
        $this->assertNotNull($log->properties->get('attributes')['expected_completion_date'] ?? null);
        $history = 'Last changed by '.$manager->name.' · '.$log->created_at->format('d/M/Y H:i T');
        $savedDate->assertJsonPath('ecd_history', $history);
        $this->travel(10)->minutes();
        $wo->fresh()->update(['description' => 'Edited an unrelated workorder field']);
        foreach (['31/Feb/2026','tomorrow','2026-10-15'] as $invalid) {
            $this->patchJson($url,['expected_completion_date'=>$invalid])->assertUnprocessable();
        }
        $this->patchJson($url,[])->assertUnprocessable();
        $this->assertSame('2026-10-15', $wo->fresh()->expected_completion_date->format('Y-m-d'));
        $this->mock(WorkorderPartsList::class, fn($m)=>$m->shouldReceive('rows')->andReturn(collect()));
        $response = $this->getJson($listUrl)->assertOk();
        $this->assertStringContainsString('action="'.$url.'"', $response->json('html'));
        $this->assertStringContainsString('name="expected_completion_date"', $response->json('html'));
        $this->assertStringContainsString('value="15/Oct/2026"', $response->json('html'));
        $this->assertStringContainsString('data-ecd-history="'.$history.'"', $response->json('html'));
        $this->assertStringNotContainsString('placeholder="dd/Mmm/yyyy"', $response->json('html'));
        $this->assertStringNotContainsString('data-ws-calendar', $response->json('html'));
        $clearButton = 'data-ws-clear-ecd aria-label="Clear ECD for w'.$wo->number.'" title="Clear ECD"';
        $this->assertMatchesRegularExpression('~'.preg_quote($clearButton, '~').'\s*>~', $response->json('html'));
        $clearedHistory = 'Last changed by '.$manager->name.' · '.now()->format('d/M/Y H:i T');
        $this->patchJson($url,['expected_completion_date'=>null])->assertOk()->assertJsonPath('date',null)
            ->assertJsonPath('ecd_history', $clearedHistory)->assertJsonPath('ecd_tone', null);
        $clearedCard = $this->getJson($listUrl)->assertOk()->json('html');
        $this->assertStringContainsString('data-ecd-history="'.$clearedHistory.'"', $clearedCard);
        $this->assertMatchesRegularExpression('~'.preg_quote($clearButton, '~').'\s+hidden\s*>~', $clearedCard);
        $this->travelBack();
        foreach (['Technician','Team Leader'] as $role) {
            $user = $this->createUserWithRole($role);
            $this->actingAs($user)->withSession(['auth.version'=>(int)$user->auth_version,'password_hash_web'=>$user->getAuthPassword()])
                ->patchJson($url,['expected_completion_date'=>'15/Oct/2026'])->assertForbidden();
        }
        $this->assertNull($wo->fresh()->expected_completion_date);
    }

    public function test_manual_ecd_highlighting_uses_calendar_day_boundaries(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-21 16:30:00'));
        try {
            $wo = $this->createWorkorder(['approve_at' => '2026-12-01']);
            $this->actingAs($this->createUserWithRole('Manager'));
            $saveUrl = route('workorders.status.completion-date', $wo);
            $listUrl = route('workorders.status', ['workorder_id' => $wo->id, 'state' => 'all']);

            foreach ([['01/Jan/2027', null], ['31/Dec/2026', 'warning'], ['24/Dec/2026', 'warning'],
                ['23/Dec/2026', 'danger'], ['21/Dec/2026', 'danger'], ['20/Dec/2026', 'danger'], [null, null]] as [$date, $tone]) {
                $this->patchJson($saveUrl, ['expected_completion_date' => $date])->assertOk()->assertJsonPath('ecd_tone', $tone);
                $html = $this->getJson($listUrl)->assertOk()->json('html');
                $this->assertStringContainsString('data-ecd-tone="'.$tone.'"', $html);
                $this->assertStringContainsString('data-ws-ecd>—</span>', $html);
            }
        } finally {
            $this->travelBack();
        }
    }

    public function test_ec_panel_contains_all_workorder_ec_rows_including_completed_only(): void
    {
        $wo = $this->createWorkorder();
        $other = $this->createWorkorder();
        $component = $this->createComponent($wo->unit->manual);
        $type = ProcessName::firstOrCreate(['name'=>'EC'], ['process_sheet_name'=>'EC','form_number'=>'EC']);
        foreach ([$wo,$other] as $owner) {
            $tdr = Tdr::create(['workorder_id'=>$owner->id,'component_id'=>$component->id,'qty'=>1]);
            foreach ([false,true] as $done) {
                TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $type->id, 'date_finish' => '2026-08-10']);
                EcRegisterEntry::create(['workorder_id' => $owner->id, 'description' => $component->name,
                    'approval_number' => 'EC-'.$owner->id.'-'.(int) $done, 'sent_on' => '2026-09-01',
                    'issue_date' => $done ? '2026-09-10' : null]);
            }
        }
        $this->mock(WorkorderPartsList::class, fn($m)=>$m->shouldReceive('rows')->andReturn(collect()));
        $card = app(WorkorderStatus::class)->forWorkorder($wo);
        $this->assertCount(2,$card['ec']);
        $html = $this->actingAs($this->createUserWithRole('Manager'))->getJson(route('workorders.status.panel', [$wo, 'processes']))
            ->assertOk()->assertJsonPath('panels.ec.counts.ec', 2)->assertJsonPath('panels.ec.counts.ec_label', 2)
            ->assertJsonPath('panels.ec.counts.ec_na', '')->json('panels.ec.html');
        $this->assertStringContainsString('EC-'.$wo->id.'-1',$html);
        $this->assertStringNotContainsString('EC-'.$other->id.'-1',$html);
        $this->assertStringContainsString('10/Sep/2026',$html);
        $this->assertStringContainsString('bi-arrow-right ws-ec-sent',$html);
        $this->assertStringContainsString('bi-box-arrow-in-left ws-ec-returned',$html);
    }

    public function test_ec_panel_distinguishes_an_uncreated_required_ec_from_no_requirement(): void
    {
        $wo = $this->createWorkorder();
        $component = $this->createComponent($wo->unit->manual);
        $type = ProcessName::firstOrCreate(['name' => 'Machining (AT)'], ['process_sheet_name' => 'Machining']);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $component->id, 'qty' => 1]);
        $process = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $type->id, 'ec' => true]);

        $this->actingAs($this->createUserWithRole('Manager'));
        $url = route('workorders.status.panel', [$wo, 'processes']);
        $html = $this->getJson($url)->assertOk()->assertJsonPath('panels.ec.counts.ec', 0)
            ->assertJsonPath('panels.ec.counts.ec_label', 'Required')->assertJsonPath('panels.ec.counts.ec_na', '')->json('panels.ec.html');
        $this->assertStringContainsString('EC record not created.', $html);

        $process->update(['ignore_row' => true]);
        $html = $this->getJson($url)->assertOk()->assertJsonPath('panels.ec.counts.ec_label', '')
            ->assertJsonPath('panels.ec.counts.ec_na', 'N/A')->json('panels.ec.html');
        $this->assertStringContainsString('EC not required.', $html);
    }

    public function test_workorder_list_and_panel_requests_only_return_the_requested_data(): void
    {
        $wo = $this->createWorkorder(['approve_at' => '2026-09-01']);
        $component = $this->createComponent($wo->unit->manual, ['part_number' => 'WO-PROCESS-PART']);
        $process = ProcessName::create(['name' => 'Status lazy test', 'process_sheet_name' => 'Status test', 'form_number' => 'TEST', 'std_days' => 6, 'show_in_process_picker' => true]);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $component->id, 'qty' => 2]);
        TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $process->id]);
        $part = (object) ['qty' => 8, 'received_qty' => 3, 'crossed_out' => false,
            'component' => (object) ['ipl_num' => '1-1', 'part_number' => 'REPLACEMENT-PN', 'name' => 'Test part', 'kit' => true]];
        $completed = (object) ['qty' => 2, 'received_qty' => 2, 'crossed_out' => false,
            'component' => (object) ['ipl_num' => '1-2', 'part_number' => 'RECEIVED-PRL-PN', 'name' => 'Received test part', 'kit' => false]];
        $this->mock(WorkorderPartsList::class, fn ($mock) => $mock->shouldReceive('rows')->once()->andReturn(collect([$part, $completed])));
        $this->mock(QuantumKitIssues::class, fn ($mock) => $mock->shouldReceive('forParts')->once()
            ->withArgs(fn ($number, $rows) => $number === (string) $wo->number && $rows->first() === $part)
            ->andReturn([
                'reserves' => [1 => ['qty' => 6, 'pn' => 'QUANTUM-ALTERNATE-PN']],
                'purchase_orders' => [['RECEIVED-PRL-PN', 'TEST-PO', 1, 0, '2027-01-25']],
            ]));
        $this->actingAs($this->createUserWithRole('Manager'));

        $html = $this->getJson(route('workorders.status', ['workorder_id' => $wo->id, 'state' => 'all']))->assertOk()->json('html');
        $this->assertStringContainsString('Process days: <span data-ws-days>—</span>', $html);
        $this->assertStringContainsString('title="Parts / Bushings">1/0</strong>', $html);
        $this->assertStringContainsString(route('mains.quantum-ro-lines', $wo), $html);
        $this->assertStringNotContainsString('07/Sep/2026', $html);
        $this->assertStringNotContainsString('WO-PROCESS-PART', $html);
        $this->assertStringNotContainsString('REPLACEMENT-PN', $html);
        $this->assertStringNotContainsString('EC not required.', $html);
        $this->assertStringNotContainsString('Routes run in parallel:', $html);
        $this->getJson(route('workorders.status', ['page' => 2, 'state' => 'all']))->assertOk();

        $details = $this->getJson(route('workorders.status.panel', [$wo, 'processes']))->assertOk()
            ->assertJsonPath('panels.processes.counts', ['total' => 2, 'unfinished' => 2])
            ->assertJsonPath('panels.ec.counts.ec', 0)->assertJsonPath('panels.ec.counts.ec_na', 'N/A')
            ->assertJsonMissingPath('panels.parts');
        $this->assertStringContainsString('WO-PROCESS-PART', $details->json('panels.processes.html'));
        $forecast = $this->getJson(route('workorders.status.panel', [$wo, 'forecast']))->assertOk()
            ->assertJsonPath('panels.forecast.days', 6)->assertJsonPath('panels.forecast.date', '07/Sep/2026');
        $this->assertStringContainsString('07/Sep/2026', $forecast->json('panels.forecast.html'));
        $parts = $this->getJson(route('workorders.status.panel', [$wo, 'parts']))->assertOk()
            ->assertJsonPath('panels.parts.counts', ['ordered' => 10, 'missing' => 5])->assertJsonMissingPath('panels.processes');
        $this->assertStringContainsString('REPLACEMENT-PN', $parts->json('panels.parts.html'));
        $this->assertStringContainsString('Qty Res', $parts->json('panels.parts.html'));
        $this->assertStringContainsString('RECEIVED-PRL-PN', $parts->json('panels.parts.html'));
        $this->assertStringContainsString('QUANTUM-ALTERNATE-PN', $parts->json('panels.parts.html'));
        $this->assertStringContainsString('TEST-PO', $parts->json('panels.parts.html'));
        $this->assertStringContainsString('25/Jan/2027', $parts->json('panels.parts.html'));
        $partsHtml = $parts->json('panels.parts.html');
        $this->assertStringContainsString('<strong>10 / 2</strong>', $parts->json('panels.parts.progress'));
        $this->assertStringContainsString('data-tone="low">20%', $parts->json('panels.parts.progress'));
        $this->assertStringContainsString('<td class="num">6</td>', $partsHtml);
        $this->assertStringContainsString('<strong>8 / —</strong>', $partsHtml);
        $this->assertStringNotContainsString('>Missing<', $partsHtml);
        $this->assertStringNotContainsString('>Received<', $partsHtml);
        $this->assertMatchesRegularExpression('/<section aria-label="PRL">.*<strong>2 \/ 2<\/strong>.*data-tone="complete">100%.*data-ws-prl-search/s', $partsHtml);
        $this->assertMatchesRegularExpression('/<section aria-label="PRL">.*RECEIVED-PRL-PN.*<details class="ws-parts-disclosure ws-kit-details">.*REPLACEMENT-PN/s', $partsHtml);
    }

    public function test_status_checkboxes_filter_combinations_and_restore_per_user(): void
    {
        $user = $this->createUserWithRole('Manager');
        $customer = Customer::create(['name'=>'Status combinations']);
        $active = $this->createWorkorder(['customer_id'=>$customer->id,'approve_at'=>null,'done_at'=>null]);
        $approved = $this->createWorkorder(['customer_id'=>$customer->id,'approve_at'=>'2026-09-01','done_at'=>null]);
        $completed = $this->createWorkorder(['customer_id'=>$customer->id,'approve_at'=>'2026-09-01','done_at'=>'2026-09-20']);
        $completed->forceFill(['done_at'=>'2026-09-20'])->saveQuietly();
        $this->mock(WorkorderPartsList::class, fn($m)=>$m->shouldReceive('rows')->andReturn(collect()));
        $this->actingAs($user);
        foreach (['active'=>[$active,$approved], 'approved'=>[$approved,$completed], 'completed'=>[$active,$approved,$completed],
            'active,approved'=>[$approved], 'approved,completed'=>[$approved,$completed],
            'active,completed'=>[$active,$approved], 'active,approved,completed'=>[$approved],
            'all'=>[$active,$approved,$completed], ''=>[$active,$approved,$completed]] as $state=>$expected) {
            $response = $this->getJson(route('workorders.status', ['customer_id'=>$customer->id,'state'=>$state]))->assertOk()->assertJsonPath('total',count($expected));
            foreach ($expected as $wo) $this->assertStringContainsString('data-workorder="'.$wo->id.'"', $response->json('html'));
        }
        $this->postJson(route('user-ui-settings.store'), ['scope'=>'wo-status','key'=>'state','value'=>[
            'filters'=>['customer_id'=>(string)$customer->id,'number'=>'','state'=>'approved,completed'],
        ]])->assertSuccessful();
        $this->get(route('workorders.status'))->assertOk()
            ->assertViewHas('uiState', fn($state)=>$state['filters']['state']==='approved')
            ->assertDontSee('data-workorder="'.$active->id.'"',false)
            ->assertSee('data-workorder="'.$approved->id.'"',false)
            ->assertSee('data-workorder="'.$completed->id.'"',false)
            ->assertSee('data-ws-status="active"',false)
            ->assertSee('data-ws-status="approved"',false)
            ->assertDontSee('data-ws-status="all"',false)
            ->assertDontSee('data-ws-status="completed"',false);
    }

    public function test_ec_panel_ignores_legacy_auto_open_state_and_restores_an_explicit_open(): void
    {
        $user = $this->createUserWithRole('Manager');
        $wo = $this->createWorkorder();
        $panel = 'ws-'.$wo->id.'-ec';
        $this->actingAs($user);
        $state = [
            'filters' => ['state' => 'all', 'number' => (string) $wo->number],
            'open' => ['ws-'.$wo->id.'-details', $panel],
        ];
        $setting = ['scope' => 'wo-status', 'key' => 'state'];

        $this->postJson(route('user-ui-settings.store'), $setting + ['value' => $state])->assertOk();
        $this->get(route('workorders.status'))->assertOk()
            ->assertSee('aria-controls="'.$panel.'" aria-expanded="false"', false);

        $this->postJson(route('user-ui-settings.store'), $setting + ['value' => $state + ['ecClosedByDefault' => true]])->assertOk();
        $this->get(route('workorders.status'))->assertOk()
            ->assertSee('aria-controls="'.$panel.'" aria-expanded="true"', false);
    }

    public function test_saved_filters_restore_only_the_first_fifteen_cards(): void
    {
        $user = $this->createUserWithRole('Manager');
        $otherUser = $this->createUserWithRole('Admin');
        $customer = Customer::create(['name'=>'Remembered customer']);
        for ($i=0; $i<17; $i++) $wo = $this->createWorkorder(['number'=>881100+$i, 'customer_id'=>$customer->id]);
        $this->mock(WorkorderPartsList::class, fn($m)=>$m->shouldReceive('rows')->andReturn(collect()));
        $state = ['filters'=>['customer_id'=>(string)$customer->id,'number'=>'881','state'=>'all'],
            'pages'=>2,'open'=>['ws-'.$wo->id.'-processes'],'lastWorkorder'=>(string)$wo->id,
            'scroll'=>['top'=>420,'left'=>0]];
        $this->actingAs($user)->postJson(route('user-ui-settings.store'), ['scope'=>'wo-status','key'=>'state','value'=>$state])->assertSuccessful();
        $response = $this->get(route('workorders.status'))->assertOk();
        $this->assertSame(15, substr_count($response->getContent(), 'data-workorder='));
        $response->assertSee('aria-controls="ws-'.$wo->id.'-processes" aria-expanded="true"', false)
            ->assertSee('aria-controls="ws-'.$wo->id.'-details" aria-expanded="true"', false)
            ->assertViewHas('selectedNumber', '881')
            ->assertViewHas('uiState', fn ($ui) => !array_key_exists('pages', $ui) && !array_key_exists('top', $ui['scroll']))
            ->assertViewHas('nextUrl', fn($url)=>str_contains($url, 'page=2') && str_contains($url, 'customer_id='.$customer->id));
        $secondPage = $this->getJson($response->viewData('nextUrl'))->assertOk()->assertJsonPath('total',17);
        $this->assertSame(2, substr_count($secondPage->json('html'), 'data-workorder='));
        $this->assertMatchesRegularExpression('/class="ws-halves" id="ws-\d+-details"\s+hidden/', $secondPage->json('html'));
        $secondPage->assertJsonPath('next', null);
        $this->get(route('workorders.status', ['page'=>2]))->assertOk()
            ->assertSee('data-workorder="'.$wo->id.'"', false)
            ->assertViewHas('selectedNumber', '881')
            ->assertViewHas('nextUrl', $response->viewData('nextUrl'));
        $this->get(route('workorders.status', ['number'=>'881116']))->assertOk()->assertViewHas('selectedNumber','881116');
        $this->getJson(route('workorders.status', ['number'=>'999999999']))->assertJsonPath('total',0);
        $this->assertEquals($state, \App\Models\UserUiSetting::where('user_id',$user->id)->where('scope','wo-status')->value('value'));
        $this->actingAs($otherUser)->withSession(['auth.version'=>(int)$otherUser->auth_version,'password_hash_web'=>$otherUser->getAuthPassword()])
            ->get(route('workorders.status'))->assertOk()->assertViewHas('selectedNumber','')
            ->assertDontSee('aria-controls="ws-'.$wo->id.'-processes" aria-expanded="true"', false);
    }

    public function test_access_filters_and_menu(): void
    {
        $wo = $this->createWorkorder();
        $other = $this->createWorkorder(['customer_id' => Customer::create(['name'=>'Other customer'])->id]);
        $this->mock(WorkorderPartsList::class, fn ($m) => $m->shouldReceive('rows')->andReturn(collect()));
        foreach (['Admin', 'Manager', 'Technician', 'Team Leader'] as $role) {
            $user = $this->createUserWithRole($role);
            $this->actingAs($user)->withSession(['auth.version'=>(int)$user->auth_version,'password_hash_web'=>$user->getAuthPassword()]);
            $response = $this->get(route('workorders.status', ['customer_id'=>$wo->customer_id]));
            if (in_array($role, ['Admin','Manager'])) {
                $response->assertOk()->assertSee('data-workorder="'.$wo->id.'"', false)->assertDontSee('data-workorder="'.$other->id.'"', false);
                $this->assertStringContainsString('WO Status', view('components.admin_menu_sidebar', ['themeToggleId'=>'testTheme'])->render());
                $this->get(route('workorders.status', ['customer_id'=>$wo->customer_id,'workorder_id'=>$other->id]))->assertOk()->assertSee('No workorders match');
            } else {
                $response->assertForbidden();
                $this->getJson(route('workorders.status.panel', [$wo, 'processes']))->assertForbidden();
                $this->getJson(route('workorders.status.panel', [$wo, 'parts']))->assertForbidden();
                $this->getJson(route('workorders.status.panel', [$wo, 'forecast']))->assertForbidden();
                $this->assertStringNotContainsString('WO Status', view('components.admin_menu_sidebar', ['themeToggleId'=>'testTheme'])->render());
            }
        }
    }

    public function test_json_pages_and_number_search_preserve_customer_filter(): void
    {
        $user = $this->createUserWithRole('Manager');
        $customer = Customer::create(['name'=>'Status customer']);
        for ($i=0; $i<16; $i++) $this->createWorkorder(['number'=>880100+$i,'customer_id'=>$customer->id]);
        $this->createWorkorder(['number'=>990999,'customer_id'=>Customer::create(['name'=>'Different customer'])->id]);
        $this->mock(WorkorderPartsList::class, fn($m)=>$m->shouldReceive('rows')->andReturn(collect()));
        $this->actingAs($user);
        $first = $this->getJson(route('workorders.status', ['customer_id'=>$customer->id]))->assertOk()->assertJsonPath('total',16);
        $this->assertSame(15, substr_count($first->json('html'), 'data-workorder='));
        $second = $this->getJson($first->json('next'))->assertOk()->assertJsonPath('next',null);
        $this->assertSame(1, substr_count($second->json('html'), 'data-workorder='));
        $this->getJson(route('workorders.status', ['customer_id'=>$customer->id,'number'=>'W880108']))->assertOk()->assertJsonPath('total',1);
        $this->getJson(route('workorders.status', ['customer_id'=>$customer->id,'number'=>'990999']))->assertOk()->assertJsonPath('total',0);
    }

    public function test_esd_date_color_boundaries(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-09-28 12:00:00'));
        try {
            $wo = $this->createWorkorder(['approve_at'=>'2026-09-01']);
            $part = $this->createComponent($wo->unit->manual);
            $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $part->id, 'qty' => 2]);
            $name = ProcessName::create(['name'=>'Forecast tone test', 'process_sheet_name'=>'Forecast tone test', 'form_number'=>'TEST', 'show_in_process_picker'=>true]);
            $process = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $name->id]);
            $this->actingAs($this->createUserWithRole('Manager'));
            foreach ([-1=>'overdue', 0=>'soon', 14=>'soon', 15=>'future'] as $offset=>$tone) {
                $date = today()->addDays($offset);
                $process->update(['date_finish' => $date]);
                $this->getJson(route('workorders.status.panel', [$wo, 'forecast']))->assertOk()
                    ->assertJsonPath('panels.forecast.tone', $tone)
                    ->assertJsonPath('panels.forecast.date', format_project_date($date));
            }
        } finally { $this->travelBack(); }
    }

    public function test_ecd_sort_orders_all_filtered_pages_and_restores_the_selection(): void
    {
        $user = $this->createUserWithRole('Manager');
        $customer = $this->createCustomer();
        $attributes = ['customer_id' => $customer->id, 'user_id' => $user->id,
            'unit_id' => $this->createUnit()->id, 'instruction_id' => $this->createInstruction()->id,
            'approve_at' => '2026-11-01'];
        $dates = [null, '2026-12-02', '2026-11-15', '2026-12-14', '2026-11-30'];
        $numbers = [[], [], [], [], []];
        foreach (range(0, 20) as $index) {
            $bucket = $index % count($dates);
            $number = 884500 + $index;
            $this->createWorkorder(['number' => $number] + $attributes)
                ->forceFill(['expected_completion_date' => $dates[$bucket]])->save();
            $numbers[$bucket][] = (string) $number;
        }
        $this->createWorkorder(['number' => 884599, 'approve_at' => null] + $attributes)
            ->forceFill(['expected_completion_date' => '2026-11-10'])->save();
        $this->createWorkorder(['number' => 884598, 'customer_id' => $this->createCustomer()->id] + $attributes)
            ->forceFill(['expected_completion_date' => '2026-11-11'])->save();

        $this->actingAs($user);
        $filters = ['customer_id' => (string) $customer->id, 'number' => '8845', 'state' => 'active,approved', 'sort' => 'ecd'];
        $first = $this->getJson(route('workorders.status', $filters))->assertOk()->assertJsonPath('total', 21);
        $this->assertSame(15, substr_count($first->json('html'), 'data-workorder='));
        $this->assertStringContainsString('sort=ecd', $first->json('next'));
        $second = $this->getJson($first->json('next'))->assertOk()->assertJsonPath('next', null);
        $this->assertSame(6, substr_count($second->json('html'), 'data-workorder='));
        preg_match_all('/>w(\d+)<\/a>/', $first->json('html').$second->json('html'), $parsed);
        $this->assertSame(array_merge(...array_map('array_reverse', [$numbers[2], $numbers[4], $numbers[1], $numbers[3], $numbers[0]])), $parsed[1]);

        $this->postJson(route('user-ui-settings.store'), ['scope' => 'wo-status', 'key' => 'state', 'value' => ['filters' => $filters]])->assertSuccessful();
        $restored = $this->get(route('workorders.status'))->assertOk()
            ->assertViewHas('uiState', fn ($ui) => $ui['filters']['sort'] === 'ecd')
            ->assertSee('id="wsSortEcd" name="sort" value="ecd" checked', false);
        preg_match_all('/>w(\d+)<\/a>/', $restored->getContent(), $restoredNumbers);
        $this->assertSame(array_slice($parsed[1], 0, 15), $restoredNumbers[1]);
    }

    public function test_wo_status_counts_dated_std_lists_and_keeps_undated_lists_out_of_remaining_sort(): void
    {
        $customer = Customer::create(['name' => 'STD status customer']);
        $finished = $this->createWorkorder(['customer_id' => $customer->id]);
        $started = $this->createWorkorder(['customer_id' => $customer->id]);
        $assigned = $this->createWorkorder(['customer_id' => $customer->id]);
        $ndt = ProcessName::firstOrCreate(['name' => 'STD NDT List'], ['form_number' => 'TEST', 'show_in_process_picker' => false]);
        $paint = ProcessName::firstOrCreate(['name' => 'STD Paint List'], ['form_number' => 'TEST', 'show_in_process_picker' => false]);
        $cad = ProcessName::firstOrCreate(['name' => 'STD CAD List'], ['form_number' => 'TEST', 'show_in_process_picker' => false]);
        $std = fn ($wo, $name, $type, $attributes) => WorkorderStdProcess::create($attributes + [
            'workorder_id' => $wo->id, 'process_name_id' => $name->id, 'std_type' => $type,
        ]);
        $std($finished, $ndt, 'ndt', ['date_finish' => '2026-10-16']);
        $std($finished, $cad, 'cad', []);
        $std($finished, $paint, 'paint', ['date_start' => '2026-10-15', 'ignore_row' => true]);
        $std($assigned, $ndt, 'ndt', ['date_promise' => '2026-10-16']);
        $std($started, $paint, 'paint', ['date_start' => '2026-10-15']);
        $carrier = Tdr::create(['workorder_id' => $started->id, 'tdr_type' => Tdr::TYPE_STD_LIST_CARRIER]);
        TdrProcess::create(['tdrs_id' => $carrier->id, 'process_names_id' => $paint->id, 'date_start' => '2026-10-15']);
        $assignedCarrier = Tdr::create(['workorder_id' => $assigned->id, 'tdr_type' => Tdr::TYPE_STD_LIST_CARRIER]);
        TdrProcess::create(['tdrs_id' => $assignedCarrier->id, 'process_names_id' => $cad->id]);

        $this->actingAs($this->createUserWithRole('Admin'));
        $cards = $this->getJson(route('workorders.status', ['customer_id' => $customer->id, 'state' => 'all']))
            ->assertOk()->assertJsonPath('total', 3)->json('html');
        $this->assertStringContainsString('class="ws-card ws-no-processes" data-workorder="'.$finished->id.'"', $cards);
        $this->assertStringContainsString('title="Parts / Bushings">1/0</strong>', $cards);
        $this->assertSame(1, substr_count($cards, 'No processes created'));

        $sorted = $this->getJson(route('workorders.status', ['customer_id' => $customer->id, 'state' => 'all', 'sort' => 'remaining']))
            ->assertOk()->assertJsonPath('total', 2)->json('html');
        preg_match_all('/data-workorder="(\d+)"/', $sorted, $ids);
        $this->assertSame([(string) $finished->id, (string) $started->id], $ids[1]);

        $legacyOnly = TdrProcess::create(['tdrs_id' => $assignedCarrier->id, 'process_names_id' => $paint->id, 'date_finish' => '2026-10-16']);
        $legacyCard = $this->getJson(route('workorders.status', ['workorder_id' => $assigned->id, 'state' => 'all']))
            ->assertOk()->json('html');
        $this->assertStringContainsString('class="ws-card ws-no-processes" data-workorder="'.$assigned->id.'"', $legacyCard);
        $this->assertDatabaseHas('tdr_processes', ['id' => $legacyOnly->id]);
    }

    public function test_remaining_process_sort_orders_the_full_filtered_list_before_pagination(): void
    {
        $customer = Customer::create(['name' => 'Remaining processes customer']);
        $unit = $this->createUnit();
        $owner = $this->createUserWithRole('Admin');
        $part = $this->createComponent($unit->manual);
        $name = ProcessName::create(['name' => 'Remaining process test', 'process_sheet_name' => 'Status', 'form_number' => 'TEST', 'show_in_process_picker' => true]);
        $numbers = [[], [], []];
        foreach (range(0, 23) as $index) {
            $count = $index % 4;
            $wo = $this->createWorkorder(['number' => 884400 + $index, 'customer_id' => $customer->id, 'unit_id' => $unit->id, 'user_id' => $owner->id]);
            $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $part->id, 'qty' => 7]);
            if ($count === 3) continue;

            $numbers[$count][] = (string) $wo->number;
            for ($i = 0; $i < max(1, $count); $i++) {
                TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $name->id,
                    'date_finish' => $count === 0 ? '2026-09-01' : null]);
            }
        }

        $this->actingAs($owner);
        $unfiltered = $this->getJson(route('workorders.status', ['customer_id' => $customer->id]))->assertOk()->assertJsonPath('total', 24);
        $this->assertStringContainsString('<span class="ws-secondary-data">No processes created</span>', $unfiltered->json('html'));

        $first = $this->getJson(route('workorders.status', ['customer_id' => $customer->id, 'sort' => 'remaining']))->assertOk()->assertJsonPath('total', 18);
        $this->assertStringContainsString('sort=remaining', $first->json('next'));
        $next = $this->getJson($first->json('next'))->assertOk()->assertJsonPath('next', null);
        $sortedHtml = $first->json('html').$next->json('html');
        preg_match_all('/>w(\d+)<\/a>/', $sortedHtml, $parsed);
        $this->assertSame(array_merge(...array_map('array_reverse', $numbers)), $parsed[1]);
        $this->assertStringNotContainsString('No processes created', $sortedHtml);
        $this->assertSame(count($numbers[0]), substr_count($first->json('html'), 'ws-card ws-no-processes'));

        $this->getJson(route('workorders.status', ['number' => '884423', 'customer_id' => $customer->id, 'sort' => 'remaining']))
            ->assertOk()->assertJsonPath('total', 0)->assertJsonPath('next', null);
    }

    public function test_finished_forecast_reports_last_actual_return_until_another_operation_is_open(): void
    {
        $wo = $this->createWorkorder(['approve_at' => '2026-10-23']);
        $component = $this->createComponent($wo->unit->manual);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $component->id, 'qty' => 1]);
        $process = ProcessName::create(['name' => 'Completed CAD forecast test', 'process_sheet_name' => 'CAD', 'form_number' => 'TEST',
            'std_days' => 10, 'show_in_process_picker' => true]);
        TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $process->id, 'sort_order' => 1,
            'date_finish' => '2026-11-02']);
        TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $process->id, 'sort_order' => 2,
            'date_finish' => '2026-10-30']);
        $this->actingAs($this->createUserWithRole('Manager'));

        $list = $this->getJson(route('workorders.status', ['workorder_id' => $wo->id, 'state' => 'all']))->assertOk()->json('html');
        $this->assertStringContainsString('title="Parts / Bushings">0/0</strong>', $list);
        $this->assertStringContainsString('ws-card ws-no-processes', $list);
        $url = route('workorders.status.panel', [$wo, 'forecast']);
        $finished = $this->getJson($url)->assertOk()
            ->assertJsonPath('panels.forecast.days', 10)
            ->assertJsonPath('panels.forecast.last_return', '02/Nov/2026');
        $this->assertStringContainsString('Actual process days: 10', $finished->json('panels.forecast.html'));
        $this->assertStringNotContainsString('Determines ECD', $finished->json('panels.forecast.html'));

        TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $process->id, 'sort_order' => 3]);
        $open = $this->getJson($url)->assertOk()->assertJsonPath('panels.forecast.last_return', null);
        $this->assertStringContainsString('Calculated ECD:', $open->json('panels.forecast.html'));
    }

    public function test_duration_current_step_and_missing_standards(): void
    {
        $wo = $this->createWorkorder(['approve_at'=>'2026-09-01']);
        $component = $this->createComponent($wo->unit->manual);
        $tdr = Tdr::create(['workorder_id'=>$wo->id,'component_id'=>$component->id,'qty'=>3]);
        $position = 0;
        foreach (['Machining'=>5, 'Stress Relief'=>99, 'Paint'=>88, 'INSPECT'=>77, 'NDT-1'=>7] as $name=>$days) {
            $type = ProcessName::firstOrCreate(['name'=>$name], ['process_sheet_name'=>$name,'form_number'=>'TEST','show_in_process_picker'=>true]);
            $type->update(['std_days'=>$days]);
            TdrProcess::create(['tdrs_id'=>$tdr->id,'process_names_id'=>$type->id,'sort_order'=>++$position,'date_start'=>$name==='Machining'?'2026-09-02':null]);
        }
        $this->mock(WorkorderPartsList::class, fn($m)=>$m->shouldReceive('rows')->andReturn(collect()));
        $result = app(WorkorderStatus::class)->forWorkorder($wo);
        $this->assertSame(14, $result['duration_days']);
        $this->assertSame('2026-09-15', $result['isd']->format('Y-m-d'));
        $this->assertSame(3, $result['process_total_qty']);
        $this->assertSame('Machining', $result['processes'][0]['current']['name']);
        $this->assertSame(4, $result['processes'][0]['ahead']);
        $this->assertSame([5, 99, 88, 77, 7], $result['processes'][0]['pending']->pluck('days')->all());
        ProcessName::where('name','NDT-1')->first()->update(['std_days'=>null]);
        $result = app(WorkorderStatus::class)->forWorkorder($wo);
        $this->assertSame(7, $result['duration_days']);
        $this->assertSame('2026-09-08', $result['isd']->format('Y-m-d'));
        $this->assertSame([5, 99, 88, 77, 0], $result['processes'][0]['pending']->pluck('days')->all());
        $html = view('admin.workorders.partials.status-processes', ['card' => $result, 'rows' => $result['processes']])->render();
        $this->assertStringNotContainsString('durations missing', $html);
        $this->assertStringNotContainsString('≥', $html);
        $this->assertStringContainsString('data-ws-remaining=', $html);
        $this->assertStringContainsString('Remaining processes', $html);
        $wo->approve_at = null;
        $result = app(WorkorderStatus::class)->forWorkorder($wo);
        $this->assertNull($result['duration_days']);
        $this->assertNull($result['isd']);
    }

    public function test_process_panel_shows_completed_steps_and_current_paint(): void
    {
        $wo = $this->createWorkorder(['approve_at' => '2026-10-23']);
        $component = $this->createComponent($wo->unit->manual, ['part_number' => '52203-101']);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $component->id, 'qty' => 1]);
        $cad = ProcessName::firstOrCreate(['name' => 'Cad plating'], ['process_sheet_name' => 'Cad plating', 'form_number' => 'TEST', 'show_in_process_picker' => true]);
        $paint = ProcessName::firstOrCreate(['name' => 'Paint'], ['process_sheet_name' => 'Paint', 'form_number' => 'TEST', 'show_in_process_picker' => true]);
        TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $cad->id, 'sort_order' => 1, 'date_finish' => '2026-11-02']);
        $paintStep = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $paint->id, 'sort_order' => 2, 'date_start' => '2026-11-30']);

        $this->actingAs($this->createUserWithRole('Manager'));
        $url = route('workorders.status.panel', [$wo, 'processes']);
        $pending = $this->getJson($url)->assertOk()->assertJsonPath('panels.processes.counts', ['total' => 1, 'unfinished' => 1]);
        $this->assertStringContainsString('<strong>2 / 1</strong>', $pending->json('panels.processes.progress'));
        $this->assertStringContainsString('data-tone="partial">50%', $pending->json('panels.processes.progress'));
        $html = $pending->json('panels.processes.html');
        $this->assertStringContainsString('<strong>Cad plating</strong>', $html);
        $this->assertStringContainsString('Completed · 02/Nov/2026', $html);
        $this->assertStringContainsString('<strong>Paint</strong>', $html);
        $this->assertStringContainsString('Current · In progress', $html);
        $this->assertStringContainsString('title="Parts / Bushings">0/0</strong>', $this->getJson(route('workorders.status', ['workorder_id' => $wo->id]))->assertOk()->json('html'));

        $paintStep->update(['date_finish' => '2026-12-02']);
        $finished = $this->getJson($url)->assertOk()->assertJsonPath('panels.processes.counts', ['total' => 1, 'unfinished' => 0]);
        $this->assertStringContainsString('<strong>2 / 2</strong>', $finished->json('panels.processes.progress'));
        $this->assertStringContainsString('data-tone="complete">100%', $finished->json('panels.processes.progress'));
        $completed = $finished->json('panels.processes.html');
        $this->assertStringContainsString('Completed · 02/Dec/2026', $completed);
        $this->assertStringNotContainsString('No processes recorded.', $completed);
        $this->assertStringNotContainsString('data-ws-remaining=', $completed);
    }

    public function test_process_panel_puts_completed_steps_first_and_keeps_the_pending_sequence(): void
    {
        $wo = $this->createWorkorder();
        $component = $this->createComponent($wo->unit->manual);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $component->id, 'qty' => 1]);
        $names = ['Cad stripping', 'Cad plating', 'Stress Relief'];
        foreach ($names as $index => $name) {
            $process = ProcessName::firstOrCreate(['name' => $name], ['process_sheet_name' => $name,
                'form_number' => 'TEST', 'show_in_process_picker' => true]);
            TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $process->id,
                'sort_order' => $index + 2, 'date_finish' => $index === 2 ? '2026-11-04' : null]);
        }

        $html = $this->actingAs($this->createUserWithRole('Manager'))->getJson(route('workorders.status.panel', [$wo, 'processes']))
            ->assertOk()->json('panels.processes.html');
        preg_match_all('~<li class="ws-route-step"[^>]*>\s*<strong>([^<]+)</strong>\s*<span[^>]*>([^<]+)</span>~', $html, $rows);
        $this->assertSame(['Stress Relief', 'Cad stripping', 'Cad plating'], $rows[1]);
        $this->assertSame(['Completed · 04/Nov/2026', 'Current', '—'], $rows[2]);
        $this->assertStringNotContainsString('Not started', $html);
        $this->assertSame($names, $tdr->tdrProcesses()->with('processName')->get()->map(fn ($row) => trim($row->processName->name))->all());
    }

    public function test_route_quantities_include_paint_and_skip_ignored_rows(): void
    {
        $wo = $this->createWorkorder();
        $component = $this->createComponent($wo->unit->manual);
        $tdr = Tdr::create(['workorder_id'=>$wo->id,'component_id'=>$component->id,'qty'=>2]);
        foreach (['Paint','INSPECT','NDT-1','Machining','Cad plate'] as $name) {
            $type = ProcessName::firstOrCreate(['name'=>$name], ['process_sheet_name'=>$name,'form_number'=>'TEST','show_in_process_picker'=>true]);
            if ($name === 'Paint') $type->update(['name'=>'Renamed coating']);
            TdrProcess::create(['tdrs_id'=>$tdr->id,'process_names_id'=>$type->id,'date_start'=>$name==='NDT-1'?'2026-09-01':null,'date_finish'=>$name==='Machining'?'2026-09-01':null,'ignore_row'=>$name==='Cad plate']);
        }
        $b = WoBushing::create(['workorder_id'=>$wo->id]);
        $line = WoBushingLine::create(['wo_bushing_id'=>$b->id,'workorder_id'=>$wo->id,'component_id'=>$component->id,'qty'=>3,'qty_remaining'=>3]);
        foreach (['NDT-1','Machining'] as $name) {
            $p = Process::create(['process_names_id'=>ProcessName::where('name',$name)->value('id'),'process'=>'Instruction']);
            $batch = WoBushingBatch::create(['workorder_id'=>$wo->id,'process_id'=>$p->id,'route_number'=>1,'date_finish'=>$name==='Machining'?'2026-09-02':null]);
            WoBushingProcess::create(['wo_bushing_line_id'=>$line->id,'process_id'=>$p->id,'batch_id'=>$batch->id,'qty'=>3]);
        }
        $completed = Tdr::create(['workorder_id'=>$wo->id,'component_id'=>$component->id,'qty'=>4]);
        TdrProcess::create(['tdrs_id'=>$completed->id,'process_names_id'=>ProcessName::where('name','NDT-1')->value('id'),'date_finish'=>'2026-09-02']);
        $parts = collect([[5,2,false],[4,4,false],[8,0,true],[2,null,false]])->map(fn($r)=>(object)[
            'qty'=>$r[0], 'received_qty'=>$r[1], 'crossed_out'=>$r[2],
            'component'=>(object)['ipl_num'=>'1-1', 'part_number'=>'TEST', 'name'=>'Part', 'kit'=>true],
        ]);
        $this->mock(WorkorderPartsList::class, fn($m)=>$m->shouldReceive('rows')->andReturn($parts));
        $result = app(WorkorderStatus::class)->forWorkorder($wo);
        $this->assertSame(9, $result['process_total_qty']);
        $this->assertSame(5, $result['unfinished_qty']);
        $this->assertSame(2, $result['sent_qty']);
        $this->assertSame(11, $result['ordered_qty']);
        $this->assertSame(5, $result['missing_qty']);
        $progress = app(WorkorderStatus::class)->processProgress(Workorder::whereKey($wo->id)->get())->get($wo->id);
        $this->assertSame(4, $result['pending_operations']);
        $this->assertSame(2, $progress['total_remaining']);

        $this->actingAs($this->createUserWithRole('Manager'));
        $url = route('workorders.status', ['workorder_id' => $wo->id, 'state' => 'all']);
        $html = $this->getJson($url)->assertOk()->json('html');
        $this->assertStringContainsString('title="Parts / Bushings">1/1</strong>', $html);
        $this->assertStringNotContainsString('ws-card ws-no-processes', $html);

        $bushingOnly = $this->createWorkorder(['unit_id' => $wo->unit_id]);
        $bushingOnlySelection = WoBushing::create(['workorder_id' => $bushingOnly->id]);
        $bushingOnlyLine = WoBushingLine::create(['wo_bushing_id' => $bushingOnlySelection->id, 'workorder_id' => $bushingOnly->id,
            'component_id' => $component->id, 'qty' => 3, 'qty_remaining' => 3]);
        $ndt = Process::where('process_names_id', ProcessName::where('name', 'NDT-1')->value('id'))->firstOrFail();
        $openBatch = WoBushingBatch::create(['workorder_id' => $bushingOnly->id, 'process_id' => $ndt->id, 'route_number' => 1]);
        WoBushingProcess::create(['wo_bushing_line_id' => $bushingOnlyLine->id, 'process_id' => $ndt->id, 'batch_id' => $openBatch->id, 'qty' => 3]);
        $html = $this->getJson(route('workorders.status', ['workorder_id' => $bushingOnly->id, 'state' => 'all', 'sort' => 'remaining']))->assertOk()->json('html');
        $this->assertStringContainsString('title="Parts / Bushings">0/1</strong>', $html);
        $this->assertStringNotContainsString('No processes created', $html);
    }
}
