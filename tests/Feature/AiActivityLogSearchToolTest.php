<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\Tdr;
use App\Models\User;
use App\Models\Workorder;
use App\Services\Ai\AiAgentService;
use App\Services\Ai\Tools\SearchActivityLogsTool;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\BuildsDomainData;
use Tests\TestCase;

class AiActivityLogSearchToolTest extends TestCase
{
    use BuildsDomainData;
    use DatabaseTransactions;

    public function test_approval_history_returns_only_logged_approval_changes_with_both_values_and_pagination(): void
    {
        Notification::fake();
        $admin = $this->createUserWithRole('Admin');
        $seller = $this->createUserWithRole('Manager', ['name' => 'Sales Editor']);
        $workorder = $this->createWorkorder(['number' => 890001]);
        $other = $this->createWorkorder(['number' => 890002]);
        $this->actingAs($seller);

        $workorder->forceFill(['approve_at' => '2026-11-12', 'approve_name' => $seller->name])->save();
        $workorder->forceFill(['approve_at' => null, 'approve_name' => null])->save();
        $workorder->forceFill(['approve_at' => '2026-11-15', 'approve_name' => $seller->name])->save();
        $workorder->update(['description' => 'Unrelated change']);
        $other->forceFill(['approve_at' => '2026-11-16', 'approve_name' => $seller->name])->save();
        activity('workorder')->performedOn($other)->causedBy($seller)->event('updated')->withProperties([
            'workorder_id' => $workorder->id,
            'old' => ['approve_at' => '2026-11-16'],
            'attributes' => ['approve_at' => '2026-11-17'],
        ])->log('Unrelated approval on another WO');

        $tool = app(SearchActivityLogsTool::class);
        $filters = ['area' => 'workorder_approval', 'workorder_number' => 'W890001', 'limit' => 2];
        $result = $tool->run($admin, $filters);

        $this->assertSame(2, $result['count']);
        $this->assertTrue($result['has_more']);
        $this->assertIsInt($result['next_before_activity_id']);
        $this->assertSame(['Sales Editor', 'Sales Editor'], array_column($result['matches'], 'actor'));
        $this->assertNotEmpty($result['matches'][0]['occurred_at']);
        $this->assertSame([890001], $result['matches'][0]['workorder_numbers']);
        $this->assertSame('2026-11-15', substr($result['matches'][0]['approval_change']['after'], 0, 10));
        $this->assertSame('2026-11-12', substr($result['matches'][1]['approval_change']['before'], 0, 10));
        $this->assertNull($result['matches'][1]['approval_change']['after']);
        $this->assertTrue($result['matches'][1]['approval_change']['after_recorded']);

        $older = $tool->run($admin, $filters + ['before_activity_id' => $result['next_before_activity_id']]);
        $this->assertSame(1, $older['count']);
        $this->assertFalse($older['has_more']);
        $this->assertNull($older['matches'][0]['approval_change']['before']);
        $this->assertTrue($older['matches'][0]['approval_change']['before_recorded']);
        $this->assertSame('2026-11-12', substr($older['matches'][0]['approval_change']['after'], 0, 10));
        $this->assertFalse($tool->run($seller, $filters)['ok']);
    }

    public function test_agent_can_fetch_approval_history_and_distinguish_missing_values_from_a_clear(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['number' => 890003]);
        activity('workorder')->performedOn($workorder)->event('updated')->withProperties([
            'old' => ['approve_at' => '2026-11-12'],
        ])->log('Legacy incomplete approval entry');

        Http::fakeSequence()
            ->push([
                'id' => 'approval-response-1',
                'output' => [[
                    'type' => 'function_call',
                    'call_id' => 'approval-call',
                    'name' => 'searchActivityLogs',
                    'arguments' => json_encode(['area' => 'workorder_approval', 'workorder_number' => '890003']),
                ]],
            ], 200)
            ->push(['id' => 'approval-response-2', 'output_text' => 'The new date is unavailable in the log.'], 200);

        $result = app(AiAgentService::class)->handle($admin, 'approval-audit-agent', 'Кто менял Approval Date на этом WO?', [
            'current_workorder' => ['id' => $workorder->id, 'number' => $workorder->number],
        ]);

        $this->assertSame('The new date is unavailable in the log.', $result['reply']);
        Http::assertSent(fn ($request) => str_contains((string) data_get($request->data(), 'input.0.content', ''), 'area: workorder_approval'));
        Http::assertSent(function ($request): bool {
            if (data_get($request->data(), 'input.0.type') !== 'function_call_output') {
                return false;
            }
            $output = json_decode(data_get($request->data(), 'input.0.output'), true);

            return $output['count'] === 1
                && data_get($output, 'matches.0.actor') === 'System / unknown user'
                && data_get($output, 'matches.0.approval_change') === [
                    'before' => '2026-11-12', 'after' => null, 'before_recorded' => true, 'after_recorded' => false,
                ];
        });
    }

    public function test_bushing_document_history_includes_legacy_uploads_and_replacements_for_shared_part(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $uploader = $this->createUserWithRole('Technician', ['name' => 'First uploader']);
        $editor = $this->createUserWithRole('Team Leader', ['name' => 'File editor']);
        $wo = $this->createWorkorder();
        $part = $this->createComponentForWorkorder($wo, 'BUSH-DOC-1', '1-65');
        $bushing = \App\Models\WoBushing::create(['workorder_id' => $wo->id]);
        \App\Models\WoBushingLine::create(['wo_bushing_id' => $bushing->id, 'workorder_id' => $wo->id,
            'component_id' => $part->id, 'qty' => 1, 'qty_remaining' => 1, 'selection_active' => true]);
        activity('component')->performedOn($part)->causedBy($uploader)
            ->withProperties(['media_id' => 10, 'file' => 'original.png'])->log('Bushing document added');
        activity('component')->performedOn($part)->causedBy($editor)
            ->withProperties(['old' => [['media_id' => 10, 'file' => 'original.png']],
                'attributes' => ['media_id' => 11, 'file' => 'new.pdf']])->log('Bushing document replaced');
        $other = $this->createComponentForWorkorder($wo, 'BUSH-DOC-2', '1-70');
        activity('component')->performedOn($other)->causedBy($editor)
            ->withProperties(['file' => 'unrelated.png'])->log('Bushing document added');

        $result = app(SearchActivityLogsTool::class)->run($admin, ['area' => 'bushing_documents', 'workorder_id' => $wo->id]);
        $this->assertSame(2, $result['count']);
        $this->assertSame('File editor', $result['matches'][0]['actor']);
        $this->assertSame(['original.png'], $result['matches'][0]['attachment']['previous_files']);
        $this->assertSame('new.pdf', $result['matches'][0]['attachment']['file']);
        $this->assertSame('First uploader', $result['matches'][1]['actor']);
        $this->assertSame('uploaded', $result['matches'][1]['attachment']['action']);
        $this->assertSame('original.png', $result['matches'][1]['attachment']['file']);
        $this->assertNotEmpty($result['matches'][1]['occurred_at']);
        $this->assertSame(['BUSH-DOC-1'], $result['matches'][1]['part_numbers']);
        $byPart = app(SearchActivityLogsTool::class)->run($admin, ['area' => 'bushings', 'part_number' => 'BUSH-DOC-1']);
        $this->assertSame(2, $byPart['count']);
        $this->assertFalse(app(SearchActivityLogsTool::class)->run($uploader, ['area' => 'bushing_documents'])['ok']);
    }

    public function test_system_admin_can_combine_workorder_part_actor_event_and_date_filters(): void
    {
        $systemAdmin = $this->createUserWithRole('Admin');
        $actor = $this->createUserWithRole('Technician', [
            'name' => 'Audit Technician',
            'email' => 'audit.technician@example.test',
        ]);
        $workorder = $this->createWorkorder(['number' => 812345]);
        $otherWorkorder = $this->createWorkorder(['number' => 812346]);
        $component = $this->createComponentForWorkorder($workorder, '1840-0302', '8-230');
        $otherComponent = $this->createComponentForWorkorder($workorder, '1840-0999', '8-231');

        $matchingTdr = $this->createTdrWithoutAudit($workorder, $component);
        $otherPartTdr = $this->createTdrWithoutAudit($workorder, $otherComponent);
        $otherWorkorderTdr = $this->createTdrWithoutAudit($otherWorkorder, $component);

        $this->createTdrActivity($matchingTdr, $actor, now()->subHour());
        $this->createTdrActivity($otherPartTdr, $actor, now()->subHour());
        $this->createTdrActivity($otherWorkorderTdr, $actor, now()->subHour());

        $result = app(SearchActivityLogsTool::class)->run($systemAdmin, [
            'workorder_number' => 'WO 812345',
            'part_number' => '1840-0302',
            'exact_part_number' => true,
            'actor' => 'Audit Technician',
            'event' => 'created',
            'area' => 'parts',
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['count']);
        $this->assertSame('Audit Technician', $result['matches'][0]['actor']);
        $this->assertSame('created', $result['matches'][0]['event']);
        $this->assertSame([812345], $result['matches'][0]['workorder_numbers']);
        $this->assertContains('1840-0302', $result['matches'][0]['part_numbers']);
        $this->assertContains('part', $result['matches'][0]['changed_fields']);
        $this->assertStringContainsString('/mains/', (string) $result['matches'][0]['open_url']);

        $prefixedResult = app(SearchActivityLogsTool::class)->run($systemAdmin, [
            'workorder_number' => 'W812345',
            'part_number' => '1840-0302',
            'event' => 'created',
        ]);
        $this->assertSame(1, $prefixedResult['count']);
    }

    public function test_tool_finds_bushing_part_number_inside_before_after_snapshot(): void
    {
        $systemAdmin = $this->createUserWithRole('Admin');
        $actor = $this->createUserWithRole('Technician', ['name' => 'Bushing Auditor']);
        $workorder = $this->createWorkorder(['number' => 823456]);

        Activity::query()->create([
            'log_name' => 'workorder',
            'description' => 'Bushing data updated',
            'event' => 'updated',
            'subject_type' => Workorder::class,
            'subject_id' => $workorder->id,
            'causer_type' => User::class,
            'causer_id' => $actor->id,
            'properties' => [
                'source' => 'wo_bushings',
                'snapshot_before' => ['rows' => []],
                'snapshot_after' => [
                    'rows' => [
                        ['component_id' => 999999, 'part_number' => 'BUSH-OS-300', 'qty' => 2],
                    ],
                ],
                'attributes' => ['bushing_save' => 'Updated: 1 row(s), qty 2'],
            ],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = app(SearchActivityLogsTool::class)->run($systemAdmin, [
            'workorder_number' => '823456',
            'part_number' => 'BUSH-OS-300',
            'area' => 'bushings',
            'event' => 'updated',
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['count']);
        $this->assertSame('Bushings', $result['matches'][0]['area']);
        $this->assertSame('Bushing Auditor', $result['matches'][0]['actor']);
        $this->assertContains('BUSH-OS-300', $result['matches'][0]['part_numbers']);
    }

    public function test_tool_finds_who_added_parts_to_a_specific_manual(): void
    {
        $systemAdmin = $this->createUserWithRole('Admin');
        $actor = $this->createUserWithRole('Technician', ['name' => 'Manual Parts Editor']);
        $manual = $this->createManual(['number' => '32-11-01RM']);
        $otherManual = $this->createManual(['number' => '32-11-02']);

        $component = Component::withoutEvents(fn (): Component => Component::query()->create([
            'manual_id' => $manual->id,
            'part_number' => 'MANUAL-PN-100',
            'name' => 'Manual Audit Part',
            'ipl_num' => '8-100',
            'eff_code' => 'ALL',
        ]));
        $otherComponent = Component::withoutEvents(fn (): Component => Component::query()->create([
            'manual_id' => $otherManual->id,
            'part_number' => 'MANUAL-PN-100',
            'name' => 'Other Manual Audit Part',
            'ipl_num' => '8-100',
            'eff_code' => 'ALL',
        ]));

        foreach ([$component, $otherComponent] as $loggedComponent) {
            Activity::query()->create([
                'log_name' => 'component',
                'description' => 'created',
                'event' => 'created',
                'subject_type' => Component::class,
                'subject_id' => $loggedComponent->id,
                'causer_type' => User::class,
                'causer_id' => $actor->id,
                'properties' => [
                    'attributes' => [
                        'manual_id' => $loggedComponent->manual_id,
                        'part_number' => $loggedComponent->part_number,
                        'name' => $loggedComponent->name,
                        'ipl_num' => $loggedComponent->ipl_num,
                    ],
                ],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $result = app(SearchActivityLogsTool::class)->run($systemAdmin, [
            'manual_number' => 'CMM 32-11-01',
            'area' => 'components',
            'event' => 'created',
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['count']);
        $this->assertSame('Manual Parts Editor', $result['matches'][0]['actor']);
        $this->assertSame(['32-11-01RM'], $result['matches'][0]['manual_numbers']);
        $this->assertContains('MANUAL-PN-100', $result['matches'][0]['part_numbers']);
        $this->assertStringContainsString('/manuals/', (string) $result['matches'][0]['manual_url']);
    }

    public function test_tdr_add_part_endpoint_logs_source_workorder_and_actor_for_ai_search(): void
    {
        $systemAdmin = $this->createUserWithRole('Admin', ['name' => 'TDR Parts Editor']);
        $workorder = $this->createWorkorder([
            'number' => 834567,
            'user_id' => $systemAdmin->id,
        ]);

        $response = $this->actingAs($systemAdmin)->postJson(route('components.storeFromInspection'), [
            'current_wo' => $workorder->id,
            'manual_id' => $workorder->unit->manual_id,
            'name' => 'Part Entered From TDR',
            'part_number' => 'TDR-ADD-PN-500',
            'ipl_num' => '8-500',
            'redirect' => route('tdrs.show', $workorder->id),
        ]);

        $response->assertOk()->assertJsonPath('success', true);
        $component = Component::query()
            ->where('manual_id', $workorder->unit->manual_id)
            ->where('part_number', 'TDR-ADD-PN-500')
            ->firstOrFail();
        $activity = Activity::query()
            ->where('log_name', 'component')
            ->where('event', 'created')
            ->where('subject_type', Component::class)
            ->where('subject_id', $component->id)
            ->latest('id')
            ->firstOrFail();
        $properties = $activity->properties->toArray();

        $this->assertSame($systemAdmin->id, (int) $activity->causer_id);
        $this->assertSame('tdr_add_part', $properties['source'] ?? null);
        $this->assertSame($workorder->id, (int) ($properties['workorder_id'] ?? 0));

        $result = app(SearchActivityLogsTool::class)->run($systemAdmin, [
            'workorder_number' => 'W834567',
            'part_number' => 'TDR-ADD-PN-500',
            'area' => 'components',
            'event' => 'created',
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['count']);
        $this->assertSame('TDR Add Part', $result['matches'][0]['area']);
        $this->assertSame('tdr_add_part', $result['matches'][0]['source']);
        $this->assertSame('TDR Parts Editor', $result['matches'][0]['actor']);
        $this->assertSame([834567], $result['matches'][0]['workorder_numbers']);
    }

    public function test_activity_log_tool_rejects_non_system_admin(): void
    {
        $roleOnlyAdmin = $this->createUserWithRole('Admin', ['is_admin' => 0]);

        $result = app(SearchActivityLogsTool::class)->run($roleOnlyAdmin, [
            'workorder_number' => '812345',
        ]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('System Admin', $result['message']);
    }

    public function test_activity_log_search_scans_past_more_than_the_old_candidate_limit_for_an_exact_part_number(): void
    {
        $systemAdmin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['number' => 845678]);
        $target = $this->createComponentForWorkorder($workorder, 'PN-THOROUGH-100', '8-100');
        $other = $this->createComponentForWorkorder($workorder, 'PN-THOROUGH-OTHER', '8-101');

        Activity::query()->create([
            'log_name' => 'component',
            'description' => 'Target historical change',
            'event' => 'updated',
            'subject_type' => Component::class,
            'subject_id' => $target->id,
            'causer_type' => User::class,
            'causer_id' => $systemAdmin->id,
            'properties' => ['attributes' => ['part_number' => 'PN-THOROUGH-100']],
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);

        $noise = [];
        for ($i = 0; $i < 601; $i++) {
            $noise[] = [
                'log_name' => 'component',
                'description' => 'Similar but non-exact part number',
                'event' => 'updated',
                'subject_type' => Component::class,
                'subject_id' => $other->id,
                'causer_type' => User::class,
                'causer_id' => $systemAdmin->id,
                'properties' => json_encode(['attributes' => ['part_number' => 'PN-THOROUGH-100-X']], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        Activity::query()->insert($noise);

        $result = app(SearchActivityLogsTool::class)->run($systemAdmin, [
            'part_number' => 'PN-THOROUGH-100',
            'exact_part_number' => true,
            'event' => 'updated',
            'limit' => 20,
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['count']);
        $this->assertContains('PN-THOROUGH-100', $result['matches'][0]['part_numbers']);
    }

    public function test_ai_agent_registers_and_executes_activity_log_search_tool(): void
    {
        $systemAdmin = $this->createUserWithRole('Admin');

        Http::fakeSequence()
            ->push([
                'id' => 'activity-response-1',
                'output' => [[
                    'type' => 'function_call',
                    'call_id' => 'activity-call-1',
                    'name' => 'searchActivityLogs',
                    'arguments' => json_encode([
                        'event' => 'created',
                        'area' => 'parts',
                        'limit' => 5,
                    ]),
                ]],
            ], 200)
            ->push([
                'id' => 'activity-response-2',
                'output_text' => 'Audit search completed.',
            ], 200);

        $result = app(AiAgentService::class)->handle(
            user: $systemAdmin,
            sessionKey: 'activity-log-tool-registration',
            userMessage: 'Who added parts today?',
            pageContext: [],
            confirmAction: []
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('Audit search completed.', $result['reply']);
        Http::assertSent(function ($request): bool {
            $tools = collect($request->data()['tools'] ?? []);
            $systemPrompt = (string) data_get($request->data(), 'input.0.content', '');

            return $tools->contains(fn (array $tool): bool => ($tool['name'] ?? null) === 'searchActivityLogs')
                && str_contains($systemPrompt, 'full matching log history');
        });
    }

    public function test_ai_agent_does_not_expose_admin_only_tools_to_a_technician(): void
    {
        $technician = $this->createUserWithRole('Technician');

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response([
                'id' => 'technician-response',
                'output_text' => 'I can help with your visible workorders.',
            ], 200),
        ]);

        $result = app(AiAgentService::class)->handle(
            user: $technician,
            sessionKey: 'technician-role-tools',
            userMessage: 'What can you do?',
            pageContext: [],
            confirmAction: []
        );

        $this->assertTrue($result['ok']);
        Http::assertSent(function ($request): bool {
            $toolNames = collect($request->data()['tools'] ?? [])->pluck('name');
            $systemPrompt = (string) data_get($request->data(), 'input.0.content', '');

            return $toolNames->contains('findWorkorder')
                && ! $toolNames->contains('searchActivityLogs')
                && ! $toolNames->contains('searchWorkorders')
                && ! $toolNames->contains('lookupManualEditPermissions')
                && ! $toolNames->contains('listManualRevisionChecksDue')
                && ! str_contains($systemPrompt, 'searchActivityLogs');
        });
    }

    private function createComponentForWorkorder(Workorder $workorder, string $partNumber, string $iplNumber): Component
    {
        return Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => $partNumber,
            'name' => 'Audit Part '.$partNumber,
            'ipl_num' => $iplNumber,
            'eff_code' => 'ALL',
        ]);
    }

    private function createTdrWithoutAudit(Workorder $workorder, Component $component): Tdr
    {
        return Tdr::withoutEvents(fn (): Tdr => Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'NSN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]));
    }

    private function createTdrActivity(Tdr $tdr, User $actor, $createdAt): Activity
    {
        return Activity::query()->create([
            'log_name' => 'tdr',
            'description' => 'created',
            'event' => 'created',
            'subject_type' => Tdr::class,
            'subject_id' => $tdr->id,
            'causer_type' => User::class,
            'causer_id' => $actor->id,
            'properties' => [
                'attributes' => [
                    'workorder_id' => $tdr->workorder_id,
                    'component_id' => $tdr->component_id,
                    'qty' => $tdr->qty,
                ],
            ],
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
