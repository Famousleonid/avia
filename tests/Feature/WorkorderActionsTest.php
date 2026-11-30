<?php

namespace Tests\Feature;

use App\Models\GeneralTask;
use App\Models\ProcessName;
use App\Models\Task;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\UserFeatureAccess;
use App\Models\Workorder;
use App\Models\WorkorderStdProcess;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Activitylog\Models\Activity;
use Tests\BuildsDomainData;
use Tests\TestCase;

class WorkorderActionsTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_main_rejects_ignore_only_creation(): void
    {
        $manager = $this->createUserWithRole('Manager');
        [$workorder, $task] = $this->createDateActorTask();

        $this->actingAs($manager)
            ->postJson(route('mains.store'), [
                'workorder_id' => $workorder->id,
                'task_id' => $task->id,
                'ignore_row' => true,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('mains', ['workorder_id' => $workorder->id, 'task_id' => $task->id]);
    }

    public function test_main_preserves_previously_ignored_tasks_and_dates(): void
    {
        $dateEditor = $this->createUserWithRole('Manager');
        $manager = $this->createUserWithRole('Manager');
        [$workorder, $task] = $this->createDateActorTask();

        $main = \App\Models\Main::query()->create([
            'workorder_id' => $workorder->id,
            'general_task_id' => $task->general_task_id,
            'task_id' => $task->id,
            'user_id' => $dateEditor->id,
            'date_start' => '2026-09-01',
            'ignore_row' => true,
        ]);

        $this->actingAs($manager)->get(route('mains.show', $workorder))
            ->assertOk()->assertSee('This row is ignored')->assertDontSee('task-ignore-cell');
        $this->patchJson(route('mains.update', $main), ['ignore_row' => false])->assertForbidden();
        $this->patchJson(route('mains.update', $main), ['date_finish' => '2026-09-02'])->assertForbidden();
        $this->postJson(route('mains.store'), [
            'workorder_id' => $workorder->id, 'task_id' => $task->id, 'date_finish' => '2026-09-02',
        ])->assertForbidden();

        $main->refresh();
        $this->assertTrue($main->ignore_row);
        $this->assertSame($dateEditor->id, $main->user_id);
        $this->assertSame('2026-09-01', $main->date_start->toDateString());
        $this->assertNull($main->date_finish);
    }

    public function test_user_who_clears_last_dates_remains_as_date_user(): void
    {
        $previousEditor = $this->createUserWithRole('Manager');
        $dateClearer = $this->createUserWithRole('Manager');
        [$workorder, $task] = $this->createDateActorTask();

        $main = \App\Models\Main::query()->create([
            'workorder_id' => $workorder->id,
            'general_task_id' => $task->general_task_id,
            'task_id' => $task->id,
            'user_id' => $previousEditor->id,
            'date_start' => '2026-09-01',
            'date_finish' => '2026-09-02',
            'ignore_row' => false,
        ]);

        $this->actingAs($dateClearer)
            ->patchJson(route('mains.update', $main), [
                'date_start' => null,
                'date_finish' => null,
            ])
            ->assertOk()
            ->assertJsonPath('date_start', null)
            ->assertJsonPath('date_finish', null)
            ->assertJsonPath('user_name', $dateClearer->selection_name);

        $main->refresh();
        $this->assertNull($main->date_start);
        $this->assertNull($main->date_finish);
        $this->assertSame($dateClearer->id, $main->user_id);
    }

    private function createDateActorTask(): array
    {
        $workorder = $this->createWorkorder();
        $generalTask = GeneralTask::query()->create([
            'name' => 'Date actor '.uniqid(),
            'sort_order' => 1,
        ]);
        $task = Task::query()->create([
            'name' => 'Tracked date task '.uniqid(),
            'general_task_id' => $generalTask->id,
            'task_has_start_date' => true,
        ]);

        return [$workorder, $task];
    }

    public function test_user_who_clears_approval_date_remains_on_main_row(): void
    {
        $manager = $this->createUserWithRole('Manager');
        UserFeatureAccess::create(['feature_key' => 'marketing', 'user_id' => $manager->id]);
        $workorder = $this->createWorkorder();
        $generalTask = GeneralTask::query()->create([
            'name' => 'Approval clear '.uniqid(),
            'sort_order' => 1,
        ]);
        $approvedTask = Task::query()->create([
            'name' => 'Approved',
            'general_task_id' => $generalTask->id,
            'task_has_start_date' => false,
        ]);

        $this->actingAs($manager);
        $this->patchJson(route('marketing.workorders.approval.update', $workorder), [
            'approve_date' => '2026-09-03',
        ])->assertOk();

        $this->patchJson(route('marketing.workorders.approval.update', $workorder), [
            'approve_date' => null,
        ])->assertOk()->assertJsonPath('workorder.approval_date.iso', null);

        $main = \App\Models\Main::query()
            ->where('workorder_id', $workorder->id)
            ->where('task_id', $approvedTask->id)
            ->firstOrFail();

        $this->assertNull($main->date_finish);
        $this->assertSame($manager->id, $main->user_id);
    }

    public function test_sales_manager_can_approve_workorder_and_main_record_is_created(): void
    {
        $manager = $this->createUserWithRole('Manager');
        UserFeatureAccess::create(['feature_key' => 'marketing', 'user_id' => $manager->id]);
        $workorder = $this->createWorkorder();
        $generalTask = GeneralTask::query()->create([
            'name' => 'Approval',
            'sort_order' => 1,
        ]);
        $approvedTask = Task::query()->create([
            'name' => 'Approved',
            'general_task_id' => $generalTask->id,
            'task_has_start_date' => 0,
        ]);

        $this->actingAs($manager)
            ->postJson(route('mains.store'), [
                'workorder_id' => $workorder->id,
                'task_id' => $approvedTask->id,
                'date_finish' => '2026-04-09',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_finish');

        $this->assertNull($workorder->fresh()->approve_at);
        $this->assertDatabaseMissing('mains', [
            'workorder_id' => $workorder->id,
            'task_id' => $approvedTask->id,
        ]);

        $response = $this->actingAs($manager)->patchJson(route('marketing.workorders.approval.update', $workorder), [
            'approve_date' => '2026-04-10',
        ]);

        $response->assertOk();
        $response->assertJsonPath('ok', true);
        $response->assertJsonPath('workorder.approval_date.iso', '2026-04-10');
        $response->assertJsonPath('workorder.status', 'OVH in Process');

        $workorder->refresh();

        $this->assertNotNull($workorder->approve_at);
        $this->assertSame($manager->name, $workorder->approve_name);
        $this->assertDatabaseHas('mains', [
            'workorder_id' => $workorder->id,
            'task_id' => $approvedTask->id,
            'general_task_id' => $generalTask->id,
            'user_id' => $manager->id,
        ]);
        $this->assertDatabaseMissing('workorder_general_task_statuses', [
            'workorder_id' => $workorder->id,
            'general_task_id' => $generalTask->id,
        ]);
    }

    public function test_main_task_writes_outside_technician_stages_require_admin_or_manager(): void
    {
        [$workorder, $task] = $this->createDateActorTask();
        $data = [
            'workorder_id' => $workorder->id,
            'task_id' => $task->id,
            'date_start' => '2026-07-21',
            'date_finish' => '2026-07-22',
        ];

        foreach (['Technician', 'Team Leader'] as $role) {
            $user = $this->createUserWithRole($role)->refresh();
            $this->actingAs($user)->withSession(['auth.version' => $user->auth_version, 'password_hash_web' => $user->getAuthPassword()])
                ->postJson(route('mains.store'), $data)
                ->assertForbidden();
        }
        $this->assertDatabaseMissing('mains', ['workorder_id' => $workorder->id, 'task_id' => $task->id]);

        $manager = $this->createUserWithRole('Manager')->refresh();
        $this->actingAs($manager)->withSession(['auth.version' => $manager->auth_version, 'password_hash_web' => $manager->getAuthPassword()])
            ->postJson(route('mains.store'), $data)
            ->assertOk();
        $main = \App\Models\Main::query()
            ->where('workorder_id', $workorder->id)
            ->where('task_id', $task->id)
            ->firstOrFail();

        foreach (['Technician', 'Team Leader'] as $role) {
            $user = $this->createUserWithRole($role)->refresh();
            $this->actingAs($user)->withSession(['auth.version' => $user->auth_version, 'password_hash_web' => $user->getAuthPassword()])
                ->patchJson(route('mains.update', $main), ['date_finish' => '2026-07-23'])
                ->assertForbidden();
        }
        $this->assertSame('2026-07-22', $main->fresh()->date_finish?->format('Y-m-d'));

        $admin = $this->createUserWithRole('Admin')->refresh();
        $this->actingAs($admin)->withSession(['auth.version' => $admin->auth_version, 'password_hash_web' => $admin->getAuthPassword()])
            ->patchJson(route('mains.update', $main), ['date_finish' => '2026-07-23'])
            ->assertOk();
        $this->assertSame('2026-07-23', $main->fresh()->date_finish?->format('Y-m-d'));
    }

    public function test_main_renders_notes_without_loading_tasks_for_shop_roles(): void
    {
        $workorder = $this->createWorkorder();
        $disassembly = GeneralTask::query()->create([
            'name' => 'Disassembly',
            'sort_order' => 1,
        ]);
        $approved = GeneralTask::query()->create([
            'name' => 'Approved',
            'sort_order' => 2,
        ]);

        Task::query()->create([
            'name' => 'WO Submitted for Quote',
            'general_task_id' => $disassembly->id,
            'task_has_start_date' => false,
        ]);
        Task::query()->create([
            'name' => 'Visible Disassembly Task',
            'general_task_id' => $disassembly->id,
            'task_has_start_date' => false,
        ]);
        Task::query()->create([
            'name' => 'Approved Stage Internal Task',
            'general_task_id' => $approved->id,
            'task_has_start_date' => false,
        ]);

        foreach (['Technician', 'Team Leader'] as $role) {
            $user = $this->createUserWithRole($role)->refresh();
            $this->actingAs($user)->withSession(['auth.version' => $user->auth_version, 'password_hash_web' => $user->getAuthPassword()])->postJson('/user-ui-settings', [
                'scope' => 'mains.show', 'key' => 'activeTab:'.$workorder->id, 'value' => 'tasks',
            ])->assertOk();

            \Illuminate\Support\Facades\DB::enableQueryLog();
            try {
                $response = $this->get(route('mains.show', $workorder));
                $queries = collect(\Illuminate\Support\Facades\DB::getQueryLog())->pluck('query');
            } finally {
                \Illuminate\Support\Facades\DB::disableQueryLog();
                \Illuminate\Support\Facades\DB::flushQueryLog();
            }

            $response->assertOk();
            $response->assertViewHas('initialMainTab', 'tasks');
            $response->assertSee('main-notes-only');
            $response->assertSee('Workorder Notes');
            $response->assertSee('js/mains/process-dates.js');
            $response->assertDontSee('js/mains/general-tasks.js');
            $response->assertDontSee('woNotesLogModal');
            $response->assertDontSee('Visible Disassembly Task');
            $response->assertDontSee('WO Submitted for Quote');
            $response->assertDontSee('Approved Stage Internal Task');
            $response->assertDontSee('data-gt-id="'.$approved->id.'"', false);
            $this->assertFalse($queries->contains(fn ($sql) => preg_match('/\bfrom `(tasks|mains)`/i', $sql) === 1));
        }

        foreach (['Manager', 'Admin'] as $role) {
            $user = $this->createUserWithRole($role)->refresh();
            $response = $this->actingAs($user)->withSession(['auth.version' => $user->auth_version, 'password_hash_web' => $user->getAuthPassword()])
                ->get(route('mains.show', $workorder));

            $response->assertOk();
            $response->assertSee('Tasks / Notes');
            $response->assertSee('js/mains/general-tasks.js');
            $response->assertSee('WO Submitted for Quote');
            $response->assertSee('Approved Stage Internal Task');
            $response->assertSee('data-gt-id="'.$approved->id.'"', false);
        }
    }

    public function test_manager_approval_stage_color_requires_approved_task(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $workorder = $this->createWorkorder();
        $generalTask = GeneralTask::query()->create([
            'name' => 'Approval color '.uniqid(),
            'sort_order' => 0,
        ]);
        $approvedTask = Task::query()->create([
            'name' => 'Approved',
            'general_task_id' => $generalTask->id,
            'task_has_start_date' => false,
        ]);
        $quoteTask = Task::query()->create([
            'name' => 'Quote Sent to Customer',
            'general_task_id' => $generalTask->id,
            'task_has_start_date' => false,
        ]);

        \App\Models\Main::query()->create([
            'workorder_id' => $workorder->id,
            'general_task_id' => $generalTask->id,
            'task_id' => $quoteTask->id,
            'user_id' => $manager->id,
            'date_finish' => '2026-07-08',
        ]);

        $notApprovedResponse = $this->actingAs($manager)->get(route('mains.show', $workorder));

        $notApprovedResponse->assertOk()->assertSee('Quote Sent to Customer');
        $this->assertMatchesRegularExpression(
            '/class="[^"]*js-gt-btn btn-outline-danger[^"]*"\s+data-gt-id="'.$generalTask->id.'"/',
            $notApprovedResponse->getContent()
        );

        UserFeatureAccess::create(['feature_key' => 'marketing', 'user_id' => $manager->id]);
        $this->actingAs($manager)
            ->patchJson(route('marketing.workorders.approval.update', $workorder), ['approve_date' => '2026-07-09'])
            ->assertOk()
            ->assertJsonPath('workorder.approval_date.iso', '2026-07-09');

        $approvedResponse = $this->get(route('mains.show', $workorder));

        $approvedResponse->assertOk();
        $this->assertMatchesRegularExpression(
            '/class="[^"]*js-gt-btn btn-outline-success[^"]*"\s+data-gt-id="'.$generalTask->id.'"/',
            $approvedResponse->getContent()
        );

        $this->assertDatabaseHas('mains', [
            'workorder_id' => $workorder->id,
            'task_id' => $approvedTask->id,
            'date_finish' => '2026-07-09',
        ]);
    }

    public function test_authenticated_user_can_update_notes_and_manager_can_read_logs(): void
    {
        $author = $this->createUserWithRole('Technician');
        $manager = $this->createUserWithRole('Manager');
        $workorder = $this->createWorkorder();

        $updateResponse = $this->actingAs($author)->patchJson(route('workorders.notes.update', $workorder), [
            'notes' => 'Initial note body',
        ]);

        $updateResponse->assertOk();
        $updateResponse->assertJsonPath('success', true);
        $updateResponse->assertJsonPath('notes', 'Initial note body');
        $updateResponse->assertJsonPath('user', $author->name);

        $workorder->refresh();
        $this->assertSame('Initial note body', $workorder->notes);

        $this->assertTrue(Activity::query()
            ->where('subject_type', Workorder::class)
            ->where('subject_id', $workorder->id)
            ->where('log_name', 'workorders')
            ->where('description', 'workorder_notes_created')
            ->exists());

        $logsResponse = $this->actingAs($manager)->withSession([
            'auth.version' => (int) $manager->auth_version,
            'password_hash_web' => $manager->getAuthPassword(),
        ])->getJson(route('workorders.notes.logs', $workorder));

        $logsResponse->assertOk();
        $logsResponse->assertJsonPath('success', true);
        $logsResponse->assertJsonPath('data.0.user', $author->name);
        $logsResponse->assertJsonPath('data.0.new', 'Initial note body');
    }

    public function test_technician_cannot_read_notes_logs(): void
    {
        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder();

        $response = $this->actingAs($technician)->get(route('workorders.notes.logs', $workorder));

        $response->assertForbidden();
    }

    public function test_mains_process_dates_must_follow_previous_process_dates(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $workorder = $this->createWorkorder();
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
        ]);
        $processName = ProcessName::query()->firstOrCreate(
            ['name' => 'Sequence Test'],
            [
                'process_sheet_name' => 'TEST',
                'form_number' => '000',
                'show_in_process_picker' => true,
            ]
        );

        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'sort_order' => 1,
            'date_start' => '2026-05-10',
            'date_finish' => '2026-05-12',
        ]);
        $second = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'sort_order' => 2,
        ]);

        $this->actingAs($manager)
            ->patchJson(route('tdrprocesses.updateDate', $second), ['date_start' => '2026-05-11'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_start');

        $admin = $this->createUserWithRole('Admin', ['is_admin' => true]);
        $this->actingAs($admin)
            ->patchJson(route('tdrprocesses.updateDate', $second), ['date_start' => '2026-05-11'])
            ->assertOk()
            ->assertJsonPath('date_start', '2026-05-11');

        $this->actingAs($manager)
            ->patchJson(route('tdrprocesses.updateDate', $second), ['date_start' => '2026-05-12'])
            ->assertOk()
            ->assertJsonPath('date_start', '2026-05-12');

        $second->forceFill(['date_finish' => '2026-05-14'])->save();

        $this->actingAs($manager)
            ->patchJson(route('tdrprocesses.updateDate', $second), ['date_start' => '2026-05-13'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_start');
    }

    public function test_mains_process_sequence_ignores_sequence_exempt_ec_rows(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $workorder = $this->createWorkorder();
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
        ]);
        $processName = ProcessName::query()->firstOrCreate(
            ['name' => 'Sequence Normal Test'],
            [
                'process_sheet_name' => 'TEST',
                'form_number' => '000',
                'show_in_process_picker' => true,
            ]
        );
        $ecProcessName = ProcessName::query()->firstOrCreate(
            ['name' => 'EC'],
            [
                'process_sheet_name' => 'EC',
                'form_number' => 'EC',
                'show_in_process_picker' => true,
            ]
        );
        $ecProcessName->forceFill(['sequence_exempt' => true])->save();

        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'sort_order' => 1,
            'date_start' => '2026-04-08',
            'date_finish' => '2026-04-08',
        ]);
        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $ecProcessName->id,
            'sort_order' => 2,
            'date_start' => '2026-04-17',
            'date_finish' => null,
        ]);
        $next = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'sort_order' => 3,
        ]);

        $this->actingAs($manager)
            ->patchJson(route('tdrprocesses.updateDate', $next), ['date_start' => '2026-04-09'])
            ->assertOk()
            ->assertJsonPath('date_start', '2026-04-09');
    }

    public function test_mains_show_hides_tdr_processes_without_process_name(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manual = $this->createManual();
        $unit = $this->createUnit(['manual_id' => $manual->id]);
        $workorder = $this->createWorkorder([
            'user_id' => $admin->id,
            'unit_id' => $unit->id,
        ]);
        $component = $this->createComponent($manual, [
            'name' => 'Main Null Guard Component',
            'part_number' => 'NULL-GUARD-PN',
            'ipl_num' => '1-1',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
            'serial_number' => 'NULL-GUARD-SN',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $processName = ProcessName::query()->create([
            'name' => 'Visible Null Guard Process ' . uniqid(),
            'process_sheet_name' => 'TEST',
            'form_number' => '000',
            'show_in_process_picker' => true,
        ]);
        $visible = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'sort_order' => 1,
            'repair_order' => 'VISIBLE-NULL-GUARD-RO',
        ]);
        $orphan = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => null,
            'sort_order' => 2,
            'repair_order' => 'ORPHAN-NULL-GUARD-RO',
        ]);

        $response = $this->actingAs($admin)->get(route('mains.show', $workorder));

        $response
            ->assertOk()
            ->assertSee('VISIBLE-NULL-GUARD-RO')
            ->assertSee('data-qa-process-id="' . $visible->id . '"', false)
            ->assertDontSee('ORPHAN-NULL-GUARD-RO')
            ->assertDontSee('data-qa-process-id="' . $orphan->id . '"', false);
    }

    public function test_tdr_process_date_clear_is_written_to_dedicated_activity_log(): void
    {
        $manager = $this->createUserWithRole('Admin', ['is_admin' => true]);
        $workorder = $this->createWorkorder(['number' => 880611]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
        ]);
        $processName = ProcessName::query()->firstOrCreate(
            ['name' => 'Date Audit Sequence Test'],
            [
                'process_sheet_name' => 'TEST',
                'form_number' => 'AUDIT',
                'show_in_process_picker' => true,
            ]
        );
        $process = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'date_start' => '2026-06-03',
            'date_finish' => '2026-06-04',
        ]);

        $this->actingAs($manager)
            ->patchJson(route('tdrprocesses.updateDate', $process), [
                'date_start' => null,
            ])
            ->assertOk()
            ->assertJsonPath('date_start', null)
            ->assertJsonPath('date_finish', null);

        $activity = Activity::query()
            ->where('log_name', 'tdr_process_date_change')
            ->where('subject_type', TdrProcess::class)
            ->where('subject_id', $process->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($activity);
        $props = $activity->properties->toArray();

        $this->assertSame('tdr_process_update_date', $props['source']);
        $this->assertSame($workorder->number, $props['workorder_number']);
        $this->assertSame($process->id, $props['tdr_process_id']);
        $this->assertSame(['date_start'], $props['received_fields']);
        $this->assertSame(['date_start'], $props['empty_fields']);
        $this->assertTrue($props['auto_cleared_finish']);
        $this->assertSame('2026-06-03', $props['old']['date_start']);
        $this->assertSame('2026-06-04', $props['old']['date_finish']);
        $this->assertNull($props['new']['date_start']);
        $this->assertNull($props['new']['date_finish']);
    }

    public function test_mains_std_process_returned_date_requires_sent_date_and_same_or_later_date(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $workorder = $this->createWorkorder();
        $processName = ProcessName::query()->firstOrCreate(
            ['name' => 'STD Sequence Test'],
            [
                'process_sheet_name' => 'TEST',
                'form_number' => '000',
                'show_in_process_picker' => true,
            ]
        );

        $std = WorkorderStdProcess::query()->create([
            'workorder_id' => $workorder->id,
            'std_type' => 'ndt',
            'process_name_id' => $processName->id,
            'date_start' => null,
            'date_finish' => null,
        ]);

        $this->actingAs($manager)
            ->patchJson(route('workorder_std_processes.updateDate', $std), ['date_finish' => '2026-05-09'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_finish');

        $std->forceFill(['date_start' => '2026-05-10'])->save();

        $this->actingAs($manager)
            ->patchJson(route('workorder_std_processes.updateDate', $std), ['date_finish' => '2026-05-09'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_finish');

        $this->actingAs($manager)
            ->patchJson(route('workorder_std_processes.updateDate', $std), ['date_finish' => '2026-05-10'])
            ->assertOk()
            ->assertJsonPath('date_finish', '2026-05-10');
    }

    public function test_std_ignore_toggle_returns_existing_dates_for_live_restore(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $workorder = $this->createWorkorder();
        $processName = ProcessName::query()->firstOrCreate(
            ['name' => 'STD Stress relief List'],
            [
                'process_sheet_name' => 'STD',
                'form_number' => 'STRESS',
                'show_in_process_picker' => false,
            ]
        );

        $std = WorkorderStdProcess::query()->create([
            'workorder_id' => $workorder->id,
            'std_type' => 'stress',
            'process_name_id' => $processName->id,
            'date_start' => '2026-05-10',
            'date_finish' => '2026-05-12',
            'date_start_user' => 'Quantum',
            'date_finish_user' => 'Quantum',
            'ignore_row' => true,
        ]);

        $this->actingAs($manager)
            ->patchJson(route('workorder_std_processes.updateIgnoreRow', $std), ['ignore_row' => false])
            ->assertOk()
            ->assertJsonPath('ignore_row', false)
            ->assertJsonPath('date_start', '2026-05-10')
            ->assertJsonPath('date_finish', '2026-05-12')
            ->assertJsonPath('repair_order', 'AT')
            ->assertJsonPath('date_start_user', 'Quantum')
            ->assertJsonPath('date_finish_user', 'Quantum');
    }

    public function test_is_admin_bypasses_std_process_sequence_guard(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $admin = $this->createUserWithRole('Admin', ['is_admin' => true]);
        $workorder = $this->createWorkorder();
        WorkorderStdProcess::query()->where('workorder_id', $workorder->id)->delete();
        $firstProcessName = ProcessName::query()->firstOrCreate(
            ['name' => 'STD Admin Sequence Test'],
            [
                'process_sheet_name' => 'TEST',
                'form_number' => '000',
                'show_in_process_picker' => true,
            ]
        );
        $secondProcessName = ProcessName::query()->firstOrCreate(
            ['name' => 'STD Admin Sequence Test 2'],
            [
                'process_sheet_name' => 'TEST',
                'form_number' => '001',
                'show_in_process_picker' => true,
            ]
        );

        WorkorderStdProcess::query()->create([
            'workorder_id' => $workorder->id,
            'std_type' => 'ndt',
            'process_name_id' => $firstProcessName->id,
            'date_start' => '2026-05-10',
            'date_finish' => '2026-05-12',
        ]);
        $second = WorkorderStdProcess::query()->create([
            'workorder_id' => $workorder->id,
            'std_type' => 'cad',
            'process_name_id' => $secondProcessName->id,
        ]);

        $this->actingAs($manager)
            ->patchJson(route('workorder_std_processes.updateDate', $second), ['date_start' => '2026-05-11'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_start');

        $this->actingAs($admin)
            ->patchJson(route('workorder_std_processes.updateDate', $second), ['date_start' => '2026-05-11'])
            ->assertOk()
            ->assertJsonPath('date_start', '2026-05-11');
    }

    public function test_allowed_tdr_process_dates_can_be_edited_by_technician_and_write_text_user(): void
    {
        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder();
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
        ]);
        $firstProcessName = ProcessName::query()->firstOrCreate(
            ['name' => 'Manual Date Guard First'],
            [
                'process_sheet_name' => 'TEST',
                'form_number' => '000',
                'show_in_process_picker' => true,
            ]
        );
        $machiningEcName = ProcessName::query()->firstOrCreate(
            ['name' => 'Machining (EC)'],
            [
                'process_sheet_name' => 'MACHINING',
                'form_number' => '018',
                'show_in_process_picker' => true,
            ]
        );

        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $firstProcessName->id,
            'sort_order' => 1,
            'date_start' => '2026-05-10',
            'date_finish' => '2026-05-12',
        ]);
        $editable = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $machiningEcName->id,
            'sort_order' => 2,
        ]);

        $this->actingAs($technician)
            ->patchJson(route('tdrprocesses.updateDate', $editable), [
                'date_start' => '2026-05-09',
                'date_finish' => '2026-05-08',
            ])
            ->assertOk()
            ->assertJsonPath('date_start', '2026-05-09')
            ->assertJsonPath('date_finish', '2026-05-08')
            ->assertJsonPath('repair_order', 'AT')
            ->assertJsonPath('date_start_user', $technician->name)
            ->assertJsonPath('date_finish_user', $technician->name);

        $editable->refresh();

        $this->assertSame($technician->id, $editable->date_start_user_id);
        $this->assertSame($technician->id, $editable->date_finish_user_id);
        $this->assertSame($technician->name, $editable->date_start_user);
        $this->assertSame($technician->name, $editable->date_finish_user);
        $this->assertSame('AT', $editable->repair_order);

        $this->actingAs($technician)
            ->patchJson(route('tdrprocesses.updateDate', $editable), [
                'date_start' => null,
                'date_finish' => null,
            ])
            ->assertOk()
            ->assertJsonPath('date_start', null)
            ->assertJsonPath('date_finish', null)
            ->assertJsonPath('repair_order', null);

        $editable->refresh();

        $this->assertNull($editable->date_start);
        $this->assertNull($editable->date_finish);
        $this->assertNull($editable->repair_order);
    }

    public function test_quarantine_process_dates_can_be_edited_by_technician(): void
    {
        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder();
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
        ]);
        $quarantineName = ProcessName::query()->firstOrCreate(
            ['name' => 'Quarantine'],
            [
                'process_sheet_name' => 'QUARANTINE',
                'form_number' => 'QTN',
                'show_in_process_picker' => true,
            ]
        );
        $quarantine = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $quarantineName->id,
            'sort_order' => 1,
        ]);

        $this->actingAs($technician)
            ->patchJson(route('tdrprocesses.updateDate', $quarantine), [
                'date_start' => '2026-05-09',
                'date_finish' => '2026-05-08',
            ])
            ->assertOk()
            ->assertJsonPath('date_start', '2026-05-09')
            ->assertJsonPath('date_finish', '2026-05-08')
            ->assertJsonPath('repair_order', 'AT')
            ->assertJsonPath('date_start_user', $technician->name)
            ->assertJsonPath('date_finish_user', $technician->name);

        $quarantine->refresh();

        $this->assertSame($technician->id, $quarantine->date_start_user_id);
        $this->assertSame($technician->id, $quarantine->date_finish_user_id);
        $this->assertSame('AT', $quarantine->repair_order);
    }

    public function test_anodizing_at_process_dates_can_be_edited_by_technician_while_plain_anodizing_remains_quantum_managed(): void
    {
        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder();
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
        ]);
        $plainAnodizingName = ProcessName::query()->firstOrCreate(
            ['name' => 'Anodizing'],
            [
                'process_sheet_name' => 'ANODIZING',
                'form_number' => '021',
                'show_in_process_picker' => true,
            ]
        );
        $anodizingAtName = ProcessName::query()->firstOrCreate(
            ['name' => 'Anodizing AT'],
            [
                'process_sheet_name' => 'ANODIZING',
                'form_number' => '021',
                'show_in_process_picker' => true,
            ]
        );
        $anodizingAt = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $anodizingAtName->id,
            'sort_order' => 1,
        ]);

        $this->assertFalse($plainAnodizingName->allowsManualDateEditing());
        $this->assertTrue($anodizingAtName->allowsManualDateEditing());

        $this->actingAs($technician)
            ->patchJson(route('tdrprocesses.updateDate', $anodizingAt), [
                'date_start' => '2026-05-09',
                'date_finish' => '2026-05-08',
            ])
            ->assertOk()
            ->assertJsonPath('date_start', '2026-05-09')
            ->assertJsonPath('date_finish', '2026-05-08')
            ->assertJsonPath('repair_order', 'AT')
            ->assertJsonPath('date_start_user', $technician->name)
            ->assertJsonPath('date_finish_user', $technician->name);

        $anodizingAt->refresh();

        $this->assertSame($technician->id, $anodizingAt->date_start_user_id);
        $this->assertSame($technician->id, $anodizingAt->date_finish_user_id);
        $this->assertSame('AT', $anodizingAt->repair_order);
    }

    public function test_renamed_machining_at_dates_remain_editable_by_technician(): void
    {
        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder();
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
        ]);
        $name = ProcessName::query()->firstOrCreate(
            ['name' => 'Machining'],
            ['process_sheet_name' => 'MACHINING', 'form_number' => '018']
        );
        $process = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $name->id,
            'sort_order' => 1,
        ]);
        $name->update(['name' => 'Machining (AT)']);
        $this->assertTrue($name->allowsManualDateEditing());
        $this->assertFalse(ProcessName::allowsManualDateEditingForName('Machining (OUT)'));
        $this->actingAs($technician)
            ->patchJson(route('tdrprocesses.updateDate', $process), [
                'date_start' => '2026-05-09',
                'date_finish' => '2026-05-08',
            ])
            ->assertOk()
            ->assertJsonPath('repair_order', 'AT');
        $process->refresh();
        $this->assertSame('2026-05-09', $process->date_start->format('Y-m-d'));
        $this->assertSame('2026-05-08', $process->date_finish->format('Y-m-d'));
        $this->assertSame($technician->id, $process->date_start_user_id);
        $this->assertSame($technician->id, $process->date_finish_user_id);
    }

    public function test_exact_ec_process_dates_can_only_be_edited_by_manager_or_admin(): void
    {
        $technician = $this->createUserWithRole('Technician');
        $manager = $this->createUserWithRole('Manager');
        $roleAdmin = $this->createUserWithRole('Admin', ['is_admin' => false]);
        $workorder = $this->createWorkorder();
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'tdr_type' => Tdr::TYPE_COMPONENT_TDR,
        ]);
        $ecName = ProcessName::query()->firstOrCreate(
            ['name' => 'EC'],
            [
                'process_sheet_name' => 'EC',
                'form_number' => 'EC',
                'show_in_process_picker' => true,
            ]
        );

        $blockedEc = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $ecName->id,
            'sort_order' => 1,
        ]);

        $this->actingAs($technician)
            ->patchJson(route('tdrprocesses.updateDate', $blockedEc), [
                'date_start' => '2026-05-09',
                'date_finish' => '2026-05-08',
            ])
            ->assertForbidden()
            ->assertJsonPath('success', false);

        $blockedEc->refresh();

        $this->assertNull($blockedEc->date_start);
        $this->assertNull($blockedEc->date_finish);
        $this->assertNull($blockedEc->repair_order);

        $managerEc = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $ecName->id,
            'sort_order' => 2,
        ]);

        $this->actingAs($manager)
            ->patchJson(route('tdrprocesses.updateDate', $managerEc), [
                'date_start' => '2026-05-09',
                'date_finish' => '2026-05-08',
            ])
            ->assertOk()
            ->assertJsonPath('date_start', '2026-05-09')
            ->assertJsonPath('date_finish', '2026-05-08')
            ->assertJsonPath('repair_order', 'AT')
            ->assertJsonPath('date_start_user', $manager->name)
            ->assertJsonPath('date_finish_user', $manager->name);

        $managerEc->refresh();

        $this->assertSame($manager->id, $managerEc->date_start_user_id);
        $this->assertSame($manager->id, $managerEc->date_finish_user_id);
        $this->assertSame('AT', $managerEc->repair_order);

        $adminEc = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $ecName->id,
            'sort_order' => 3,
        ]);

        $this->actingAs($roleAdmin)
            ->patchJson(route('tdrprocesses.updateDate', $adminEc), [
                'date_start' => '2026-05-10',
            ])
            ->assertOk()
            ->assertJsonPath('date_start', '2026-05-10')
            ->assertJsonPath('repair_order', 'AT')
            ->assertJsonPath('date_start_user', $roleAdmin->name);
    }

    public function test_allowed_std_process_dates_can_be_edited_by_technician_and_write_text_user(): void
    {
        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder();
        WorkorderStdProcess::query()->where('workorder_id', $workorder->id)->delete();
        $stressName = ProcessName::query()->firstOrCreate(
            ['name' => 'STD Stress relief List'],
            [
                'process_sheet_name' => 'STD',
                'form_number' => 'STRESS',
                'show_in_process_picker' => false,
            ]
        );
        $std = WorkorderStdProcess::query()->create([
            'workorder_id' => $workorder->id,
            'std_type' => 'stress',
            'process_name_id' => $stressName->id,
            'date_start' => null,
            'date_finish' => null,
        ]);

        $this->actingAs($technician)
            ->patchJson(route('workorder_std_processes.updateDate', $std), ['date_finish' => '2026-05-09'])
            ->assertOk()
            ->assertJsonPath('date_start', null)
            ->assertJsonPath('date_finish', '2026-05-09')
            ->assertJsonPath('repair_order', 'AT')
            ->assertJsonPath('date_finish_user', $technician->name);

        $std->refresh();

        $this->assertNull($std->date_start);
        $this->assertSame($technician->id, $std->date_finish_user_id);
        $this->assertSame($technician->name, $std->date_finish_user);
        $this->assertSame('AT', $std->repair_order);

        $this->actingAs($technician)
            ->patchJson(route('workorder_std_processes.updateDate', $std), [
                'date_start' => null,
                'date_finish' => null,
            ])
            ->assertOk()
            ->assertJsonPath('date_start', null)
            ->assertJsonPath('date_finish', null)
            ->assertJsonPath('repair_order', null);

        $std->refresh();

        $this->assertNull($std->date_start);
        $this->assertNull($std->date_finish);
        $this->assertNull($std->repair_order);
    }
}
