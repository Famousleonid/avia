<?php

namespace Tests\Feature;

use App\Models\Workorder;
use App\Models\WorkorderTechnicianTransfer;
use App\Services\Workorders\TechnicianHistory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Blade;
use Tests\BuildsDomainData;
use Tests\TestCase;

class WorkorderTechnicianHistoryTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_transfers_preserve_dates_and_returning_technician_has_a_separate_entry(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $a = $this->createUserWithRole('Technician');
        $b = $this->createUserWithRole('Team Leader');
        $this->actingAs($admin);
        $wo = $this->createWorkorder(['user_id' => $a->id]);
        $wo->forceFill(['done_at' => '2026-11-01'])->save();
        $this->assertCount(0, $wo->technicianTransfers);
        $wo->technicianTransferNote = 'Assembly <remaining>';
        $wo->update(['user_id' => $b->id]);
        $first = $wo->technicianTransfers()->first();
        $this->assertSame($a->id, (int) $first->from_user_id);
        $this->assertSame($b->id, (int) $first->to_user_id);
        $this->assertSame($admin->id, (int) $first->changed_by_id);
        $this->assertSame('Assembly <remaining>', $first->note);
        $wo->update(['description' => 'Updated description', 'user_id' => $b->id]);
        $this->assertSame(1, $wo->technicianTransfers()->count());
        $wo->update(['user_id' => $a->id]);
        $this->assertSame(2, $wo->technicianTransfers()->count());
        $this->assertSame('2026-11-01', $wo->fresh()->done_at->toDateString());
        $html = Blade::render('@include("admin.mains.partials.technician-history", ["workorder" => $wo])', ['wo' => $wo->fresh(['technicianTransfers', 'user'])]);
        $this->assertStringContainsString('Assembly &lt;remaining&gt;', $html);
        app(TechnicianHistory::class)->importActivityHistory();
        $this->assertSame(2, $wo->technicianTransfers()->count());
    }

    public function test_history_failure_rolls_back_assignment_and_activity(): void
    {
        $a = $this->createUserWithRole('Technician');
        $b = $this->createUserWithRole('Technician');
        $wo = $this->createWorkorder(['user_id' => $a->id]);
        $count = DB::table('activity_log')->count();
        $this->mock(TechnicianHistory::class)->shouldReceive('record')->once()->andThrow(new \RuntimeException('Unavailable'));
        try {
            $wo->update(['user_id' => $b->id]);
            $this->fail('Save must fail with its history.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unavailable', $e->getMessage());
        }
        $this->assertSame($a->id, (int) $wo->fresh()->user_id);
        $this->assertSame($count, DB::table('activity_log')->count());
    }

    public function test_draft_creation_and_release_are_not_technician_handovers(): void
    {
        $manager = $this->createUserWithRole('Manager', ['name' => 'Draft author']);
        $a = $this->createUserWithRole('Technician');
        $b = $this->createUserWithRole('Team Leader');
        $this->actingAs($manager);
        $draft = $this->createWorkorder(['is_draft' => true, 'number' => 521, 'draft_number' => 521, 'user_id' => $manager->id]);
        $history = app(TechnicianHistory::class);

        $draft->update(['user_id' => $b->id]);
        $this->assertCount(0, $history->chain($draft));
        $beforeRelease = $draft->fresh();
        $draft->update(['is_draft' => false, 'number' => 108521, 'user_id' => $a->id]);
        $this->assertCount(0, $history->chain($draft));
        $this->assertSame(0, $draft->technicianTransfers()->count());
        $this->assertSame($a->id, (int) $draft->fresh()->user_id);

        $beforeRelease->update(['user_id' => $manager->id]);
        $draft->refresh();
        $this->assertFalse($draft->is_draft);
        $this->assertSame(108521, (int) $draft->number);
        $chain = $history->chain($draft);
        $this->assertSame([$a->id], $chain->pluck('from_user_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([$manager->id], $chain->pluck('to_user_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_releasing_without_an_assignment_change_does_not_count_the_carried_draft_owner(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $technician = $this->createUserWithRole('Technician');
        $draft = $this->createWorkorder(['is_draft' => true, 'number' => 522, 'draft_number' => 522, 'user_id' => $manager->id]);
        $draft->update(['is_draft' => false, 'number' => 108522]);
        $draft->update(['user_id' => $technician->id]);

        $this->assertCount(0, app(TechnicianHistory::class)->chain($draft));
        $this->assertSame(1, $draft->technicianTransfers()->count());
    }

    public function test_legacy_draft_release_is_hidden_without_deleting_the_imported_audit(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $a = $this->createUserWithRole('Technician');
        $b = $this->createUserWithRole('Team Leader');
        $wo = $this->createWorkorder(['number' => 108523, 'draft_number' => 523, 'user_id' => $a->id]);
        DB::table('activity_log')->insert([
            'log_name' => 'workorder', 'event' => 'updated', 'description' => 'updated',
            'subject_type' => Workorder::class, 'subject_id' => $wo->id,
            'properties' => json_encode([
                'old' => ['number' => 523, 'user_id' => $manager->id],
                'attributes' => ['number' => 108523, 'user_id' => $a->id],
            ]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $history = app(TechnicianHistory::class);
        $history->importActivityHistory();
        $this->assertSame(1, $wo->technicianTransfers()->count());
        $this->assertCount(0, $history->chain($wo));
        $html = Blade::render('@include("admin.mains.partials.technician-history", ["workorder" => $wo])', ['wo' => $wo]);
        $this->assertStringNotContainsString('technicianHistoryModal', $html);

        $wo->update(['user_id' => $b->id]);
        $chain = $history->chain($wo);
        $this->assertCount(1, $chain);
        $this->assertSame($a->id, (int) $chain->first()->from_user_id);
        $this->assertSame($b->id, (int) $chain->first()->to_user_id);
        $this->assertSame(2, $wo->technicianTransfers()->count());
    }

    public function test_admin_and_shipping_are_skipped_in_chain_and_historical_search(): void
    {
        $admin = $this->createUserWithRole('Admin', ['name' => 'ExcludedAdminUnique']);
        $shipping = $this->createUserWithRole('Shipping', ['name' => 'ExcludedShippingUnique']);
        $a = $this->createUserWithRole('Technician');
        $b = $this->createUserWithRole('Team Leader');
        $this->actingAs($admin);
        $wo = $this->createWorkorder(['user_id' => $admin->id]);
        $service = app(TechnicianHistory::class);
        $wo->update(['user_id' => $shipping->id]);
        $wo->update(['user_id' => $a->id]);
        $this->assertCount(0, $service->chain($wo));
        $wo->update(['user_id' => $admin->id]);
        $wo->update(['user_id' => $a->id]);
        $this->assertCount(0, $service->chain($wo));
        $wo->update(['user_id' => $shipping->id]);
        $wo->update(['user_id' => $b->id]);
        $chain = $service->chain($wo);
        $this->assertCount(1, $chain);
        $this->assertSame($a->id, (int) $chain->first()->from_user_id);
        $this->assertSame($b->id, (int) $chain->first()->to_user_id);
        $this->assertSame($admin->name, $chain->first()->changed_by_name);
        $this->assertSame(6, $wo->technicianTransfers()->count());
        foreach ([$admin, $shipping] as $excluded) {
            $this->assertFalse(Workorder::whereKey($wo->id)->withTechnicianParticipation($excluded->id)->exists());
            $this->getJson(route('workorders.index', ['fragment' => 1, 'only_my' => 0, 'q' => $excluded->name]))
                ->assertOk()->assertJsonPath('total_count', 0);
            $this->getJson(route('workorders.index', ['fragment' => 1, 'only_my' => 0, 'technik_id' => $excluded->id]))
                ->assertOk()->assertJsonPath('total_count', 0);
        }
        $this->assertTrue(Workorder::whereKey($wo->id)->withTechnicianParticipation($a->id)->exists());
        $wo->update(['user_id' => $a->id]);
        $this->assertCount(2, $service->chain($wo));
        $wo->update(['user_id' => $shipping->id]);
        $this->assertCount(2, $service->chain($wo));
        // Current assignments remain available; only historical participation ignores these roles.
        $this->assertTrue(Workorder::whereKey($wo->id)->withTechnicianParticipation($shipping->id)->exists());
        $html = Blade::render('@include("admin.mains.partials.technician-history", ["workorder" => $wo])', ['wo' => $wo]);
        $this->assertStringNotContainsString($shipping->name, $html);
        $this->assertStringContainsString('Changed by: '.$admin->name, $html);
    }

    public function test_stale_model_records_actual_previous_owner(): void
    {
        $a = $this->createUserWithRole('Technician');
        $b = $this->createUserWithRole('Technician');
        $c = $this->createUserWithRole('Technician');
        $wo = $this->createWorkorder(['user_id' => $a->id]);
        $stale = $wo->fresh();
        $wo->update(['user_id' => $b->id]);
        $stale->update(['user_id' => $c->id]);
        $last = $wo->technicianTransfers()->reorder()->latest('id')->first();
        $this->assertSame($b->id, (int) $last->from_user_id);
        $this->assertSame($c->id, (int) $last->to_user_id);
    }

    public function test_history_search_keeps_orders_unique_and_my_workorder_uses_current_owner_only(): void
    {
        $a = $this->createUserWithRole('Technician', ['name' => 'FormerUnique Technician']);
        $b = $this->createUserWithRole('Team Leader');
        $wo = $this->createWorkorder(['user_id' => $a->id]);
        $wo->update(['user_id' => $b->id]);
        $wo->update(['user_id' => $a->id]);
        $wo->update(['user_id' => $b->id]);
        $this->actingAs($this->createUserWithRole('Manager'));
        $base = ['fragment' => 1, 'only_my' => 0, 'only_active' => 0];
        $this->getJson(route('workorders.index', array_merge($base, ['technik_id' => $a->id])))
            ->assertOk()->assertJsonPath('total_count', 0);
        foreach ([['technik_id' => $b->id], ['q' => $a->name]] as $filter) {
            $result = $this->getJson(route('workorders.index', array_merge($base, $filter)))->assertOk()->assertJsonPath('total_count', 1);
            $this->assertSame(1, preg_match_all('/<tr\b[^>]*\bdata-id="'.$wo->id.'"/', $result->json('html')));
        }
        $this->flushSession();
        $this->actingAs($a);
        $this->getJson(route('workorders.index', ['fragment' => 1, 'only_my' => 1]))->assertJsonPath('total_count', 0);
        $this->getJson(route('workorders.index', ['fragment' => 1, 'only_my' => 1, 'include_my_history' => 1]))->assertJsonPath('total_count', 0);
        $this->get(route('workorders.index'))->assertOk()->assertSee('My workorder')
            ->assertDontSee('id="includeMyHistoryCheckbox"', false);
        $this->flushSession();
        $this->actingAs($b)->getJson(route('workorders.index', ['fragment' => 1, 'only_my' => 1]))->assertJsonPath('total_count', 1);
        $this->getJson(route('workorders.index', array_merge($base, ['technik_id' => $a->id, 'q' => 'no-match-ever'])))->assertJsonPath('total_count', 0);
    }

    public function test_selected_technician_filters_current_assignments_before_count_and_pagination(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $selected = $this->createUserWithRole('Technician');
        $other = $this->createUserWithRole('Technician');
        $currentIds = [];
        foreach (range(1, 12) as $n) {
            $wo = $this->createWorkorder(['user_id' => $selected->id]);
            if ($n === 1) {
                $wo->update(['user_id' => $other->id]);
                $wo->update(['user_id' => $selected->id]);
            }
            $currentIds[] = $wo->id;
        }
        $transferred = $this->createWorkorder(['user_id' => $selected->id]);
        $transferred->update(['user_id' => $other->id]);
        $unrelated = $this->createWorkorder(['user_id' => $other->id]);
        $params = ['fragment' => 1, 'technik_id' => $selected->id, 'only_my' => 0, 'only_active' => 0, 'per_page' => 10];
        $first = $this->actingAs($admin)->getJson(route('workorders.index', $params))
            ->assertOk()->assertJsonPath('total_count', 12)->assertJsonPath('loaded_count', 10)->assertJsonPath('has_more', true);
        $second = $this->getJson(route('workorders.index', array_merge($params, ['cursor' => $first->json('next_cursor')])))
            ->assertOk()->assertJsonPath('total_count', 12)->assertJsonPath('loaded_count', 2)->assertJsonPath('has_more', false);
        $html = $first->json('html').$second->json('html');
        foreach ($currentIds as $id) {
            $this->assertSame(1, preg_match_all('/<tr\b[^>]*\bdata-id="'.$id.'"/', $html));
        }
        $this->assertStringNotContainsString('data-id="'.$transferred->id.'"', $html);
        $this->assertStringNotContainsString('data-id="'.$unrelated->id.'"', $html);
        $this->get(route('workorders.index', ['technik_id' => $selected->id, 'only_my' => 0, 'only_active' => 0]))
            ->assertOk()->assertDontSee('data-id="'.$transferred->id.'"', false)
            ->assertDontSee('data-id="'.$unrelated->id.'"', false);
    }

    public function test_import_is_idempotent_and_does_not_guess_missing_history(): void
    {
        $a = $this->createUserWithRole('Technician');
        $b = $this->createUserWithRole('Technician');
        $wo = $this->createWorkorder(['user_id' => $b->id]);
        $id = DB::table('activity_log')->insertGetId([
            'log_name' => 'workorder', 'event' => 'updated', 'description' => 'updated',
            'subject_type' => Workorder::class, 'subject_id' => $wo->id,
            'properties' => json_encode(['old' => ['user_id' => $a->id], 'attributes' => ['user_id' => $b->id]]),
            'created_at' => '2026-01-02 13:45:00', 'updated_at' => '2026-01-02 13:45:00',
        ]);
        $service = app(TechnicianHistory::class);
        $service->importActivityHistory();
        $service->importActivityHistory();
        $this->assertSame(1, $wo->technicianTransfers()->count());
        $entry = $wo->technicianTransfers()->first();
        $this->assertSame($id, (int) $entry->source_activity_id);
        $this->assertSame('2026-01-02 13:45:00', $entry->transferred_at->format('Y-m-d H:i:s'));
        $this->assertNull($entry->stage_name);
        $this->assertNull($entry->changed_by_id);
        $untouched = $this->createWorkorder(['user_id' => $a->id]);
        $html = Blade::render('@include("admin.mains.partials.technician-history", ["workorder" => $wo])', ['wo' => $untouched]);
        $this->assertStringNotContainsString('technicianHistoryModal', $html);
    }

    public function test_manager_handover_uses_existing_update_permissions_and_preserves_task_authorship(): void
    {
        $manager = $this->createUserWithRole('Manager');
        $a = $this->createUserWithRole('Technician');
        $b = $this->createUserWithRole('Team Leader');
        $wo = $this->createWorkorder(['user_id' => $a->id]);
        $group = \App\Models\GeneralTask::firstOrCreate(['name' => 'Disassembly']);
        $task = \App\Models\Task::create(['name' => 'Historical work', 'general_task_id' => $group->id]);
        $main = \App\Models\Main::create(['workorder_id' => $wo->id, 'task_id' => $task->id,
            'general_task_id' => $group->id, 'user_id' => $a->id, 'date_finish' => '2026-11-01']);
        $payload = ['unit_id' => $wo->unit_id, 'customer_id' => $wo->customer_id,
            'instruction_id' => $wo->instruction_id, 'user_id' => $b->id, 'technician_transfer_note' => 'Continue assembly'];
        $this->actingAs($manager)->put(route('workorders.update', $wo), $payload)->assertRedirect(route('workorders.index'));
        $this->assertSame($b->id, (int) $wo->fresh()->user_id);
        $this->assertSame('Continue assembly', $wo->technicianTransfers()->first()->note);
        $this->assertSame($a->id, (int) $main->fresh()->user_id);
        $this->assertSame('2026-11-01', substr((string) $main->fresh()->date_finish, 0, 10));
        foreach ([$a, $b] as $shopUser) {
            $this->flushSession();
            $this->actingAs($shopUser)->put(route('workorders.update', $wo), array_merge($payload, ['user_id' => $manager->id]))->assertForbidden();
        }
        $this->assertSame($b->id, (int) $wo->fresh()->user_id);
        $this->assertSame(1, $wo->technicianTransfers()->count());
    }
}
