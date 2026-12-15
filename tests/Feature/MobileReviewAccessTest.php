<?php

namespace Tests\Feature;

use App\Models\{Component, MachiningWorkStep, Material, Paint, ProcessName, Tdr, TdrProcess, User, WoBushingBatch, Workorder};
use App\Services\MobileReviewAccess;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Tests\{BuildsDomainData, TestCase};

class MobileReviewAccessTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
    }

    public static function clients(): array
    {
        return [['mobile'], ['android']];
    }

    private function reviewer(): User
    {
        $user = $this->createUserWithRole('Manager', ['must_change_password' => false, 'is_admin' => false]);
        config(['mobile_review.accounts' => [$user->email => ['workorder_numbers' => [100500]]]]);

        return $user;
    }

    private function login(User $user, string $client): void
    {
        $response = $this->postJson(route("api.$client.auth.login"), ['email' => $user->email, 'password' => 'password']);
        $response->assertOk();
        $this->withHeader('Authorization', 'Bearer '.$response->json('data.token'));
    }

    private function boardProcess(Workorder $wo, User $user): TdrProcess
    {
        $pn = ProcessName::firstOrCreate(['name' => 'Machining'], ['identity_name' => 'Machining']);
        $component = $this->createComponent($wo->unit->manual, ['part_number' => 'BOARD-'.$wo->number]);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $component->id, 'qty' => 1, 'use_tdr' => true]);
        $process = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $pn->id, 'processes' => [], 'date_start' => '2026-11-01', 'working_steps_count' => 1]);
        MachiningWorkStep::create(['tdr_process_id' => $process->id, 'step_index' => 1, 'machinist_user_id' => $user->id]);

        return $process;
    }

    /** @dataProvider clients */
    public function test_review_bootstrap_requires_permanent_password_and_exposes_scoped_manager_sections(string $client): void
    {
        $user = $this->reviewer();
        $user->update(['must_change_password' => true, 'temporary_password_expires_at' => null]);
        $this->login($user, $client);
        $this->getJson(route("api.$client.bootstrap"))->assertStatus(423)->assertJsonPath('code', 'password_change_required');
        $user->update(['must_change_password' => false]);
        $this->getJson(route("api.$client.bootstrap"))->assertOk()
            ->assertJsonPath('data.user.role', 'Manager')
            ->assertJsonPath('data.user.password_change_required', false)
            ->assertJsonPath('data.user.capabilities.can_use_paint', true)
            ->assertJsonPath('data.user.capabilities.can_use_machining', true)
            ->assertJsonPath('data.user.capabilities.can_create_draft', false)
            ->assertJsonPath('data.user.capabilities.can_view_all_workorders', false)
            ->assertJsonPath('data.screens.draft_create.enabled', false)
            ->assertJsonPath('data.screens.materials.editable_fields', []);
        $this->assertFalse((bool) $user->fresh()->is_admin);
        $this->getJson(route("api.$client.profile.show"))->assertOk();
        $this->getJson(route("api.$client.materials.index"))->assertOk();
    }

    /** @dataProvider clients */
    public function test_all_workorder_lists_apply_review_scope_before_building_board_rows(string $client): void
    {
        $user = $this->reviewer();
        $demo = $this->createWorkorder(['number' => 100500, 'user_id' => $user->id, 'approve_at' => now(), 'paint_queue_order' => 1]);
        $other = $this->createWorkorder(['number' => 100501, 'user_id' => $user->id, 'approve_at' => now(), 'paint_queue_order' => 2]);
        $this->boardProcess($demo, $user);
        $this->boardProcess($other, $user);
        $this->login($user, $client);
        foreach (['all', 'my', 'done', 'draft'] as $scope) {
            $response = $this->getJson(route("api.$client.workorders.index", ['scope' => $scope, 'include_done' => 1]))->assertOk();
            $this->assertEmpty(array_diff(collect($response->json('data.items'))->pluck('id')->all(), [$demo->id]));
        }
        $paint = $this->getJson(route("api.$client.paint.index"))->assertOk();
        $this->assertSame([$demo->id], collect($paint->json('data.rows'))->pluck('workorder.id')->unique()->values()->all());
        $machining = $this->getJson(route("api.$client.machining.index"))->assertOk();
        $this->assertSame([$demo->id], collect($machining->json('data.items'))->pluck('workorder.id')->all());
    }

    /** @dataProvider clients */
    public function test_direct_workorder_and_machining_urls_cannot_read_or_mutate_other_orders(string $client): void
    {
        $user = $this->reviewer();
        $demo = $this->createWorkorder(['number' => 100500, 'user_id' => $user->id]);
        $other = $this->createWorkorder(['number' => 100501, 'user_id' => $user->id]);
        $process = $this->boardProcess($other, $user);
        $step = $process->machiningWorkSteps()->firstOrFail();
        $media = $other->addMediaFromString('protected fixture')->usingFileName('protected.txt')->toMediaCollection('pdfs');
        $before = $other->fresh()->getAttributes();
        $this->login($user, $client);
        foreach (['workorders.show', 'workorders.tasks.index', 'workorders.components.index', 'workorders.processes.index', 'workorders.media.index', 'workorders.log-card.show', 'machining.workorders.show', 'machining.workorders.photos.index', 'machining.workorders.pdfs.index'] as $name) {
            $this->getJson(route("api.$client.$name", $other->id))->assertNotFound();
        }
        $this->patchJson(route("api.$client.workorders.storage.update", $other->id), ['storage_rack' => 5])->assertNotFound();
        foreach (['machining.workorders.photos.store', 'machining.workorders.doc-pdfs.store'] as $name) {
            $this->postJson(route("api.$client.$name", $other->id), [])->assertNotFound();
        }
        $this->patchJson(route("api.$client.machining.steps.update", $step->id), ['description' => 'blocked'])->assertNotFound();
        $this->deleteJson(route("api.$client.machining.workorders.media.destroy", [$other->id, $media->id]))->assertNotFound();
        $this->getJson(route("api.$client.media.file", $media->id))->assertNotFound();
        $this->assertSame($before, $other->fresh()->getAttributes());
        $this->assertDatabaseHas('media', ['id' => $media->id]);
        $this->assertNull($step->fresh()->description);
        $this->patchJson(route("api.$client.workorders.storage.update", $demo->id), ['storage_rack' => 5])->assertOk();
        $this->assertSame(5, (int) $demo->fresh()->storage_rack);
    }

    /** @dataProvider clients */
    public function test_review_lost_parts_and_messages_cannot_target_employee_data(string $client): void
    {
        Notification::fake();
        $user = $this->reviewer();
        $employee = $this->createUserWithRole('Paint');
        $mine = Paint::create(['user_id' => $user->id, 'part_number' => 'DEMO-LOST']);
        $other = Paint::create(['user_id' => $employee->id, 'part_number' => 'EMPLOYEE-LOST']);
        $ownMedia = $mine->addMediaFromString('own review image')->usingFileName('own.txt')->toMediaCollection('lost');
        $otherMedia = $other->addMediaFromString('employee image')->usingFileName('other.txt')->toMediaCollection('lost');
        $this->login($user, $client);
        $response = $this->getJson(route("api.$client.paint.index", ['tab' => 'lost']))->assertOk();
        $this->assertSame([$mine->id], collect($response->json('data.lost_parts'))->pluck('id')->all());
        $this->getJson(route("api.$client.media.file", $ownMedia->id))->assertOk();
        $this->getJson(route("api.$client.media.file", $otherMedia->id))->assertNotFound();
        $this->deleteJson(route("api.$client.paint.lost.destroy", $other->id))->assertNotFound();
        $this->postJson(route("api.$client.paint.messages.store"), ['user_id' => $employee->id, 'message' => 'blocked'])->assertForbidden();
        Notification::assertNothingSent();
        $this->assertDatabaseHas('paints', ['id' => $other->id]);
        $this->deleteJson(route("api.$client.paint.lost.destroy", $mine->id))->assertOk();
    }

    /** @dataProvider clients */
    public function test_review_cannot_create_new_workorders_units_or_change_shared_catalogs(string $client): void
    {
        $user = $this->reviewer();
        $demo = $this->createWorkorder(['number' => 100500, 'user_id' => $user->id]);
        $component = $this->createComponent($demo->unit->manual, ['name' => 'Keep component']);
        $material = Material::create(['code' => 'DEMO', 'description' => 'Keep material']);
        $woCount = Workorder::withDrafts()->count();
        $this->login($user, $client);
        $this->getJson(route("api.$client.draft.options"))->assertForbidden();
        $this->postJson(route("api.$client.drafts.store"), [])->assertForbidden();
        $this->postJson(route("api.$client.draft-units.store"), [])->assertForbidden();
        $this->postJson(route("api.$client.workorders.components.store", $demo->id), [])->assertForbidden();
        $this->patchJson(route("api.$client.components.update", $component->id), ['name' => 'blocked'])->assertForbidden();
        $this->postJson(route("api.$client.components.photo.store", $component->id), [])->assertForbidden();
        $this->patchJson(route("api.$client.materials.update", $material->id), ['description' => 'blocked'])->assertForbidden();
        $this->assertSame($woCount, Workorder::withDrafts()->count());
        $this->assertSame('Keep component', $component->fresh()->name);
        $this->assertSame('Keep material', $material->fresh()->description);
    }

    public function test_bushing_step_ownership_is_checked_as_well_as_tdr_ownership(): void
    {
        $user = $this->reviewer();
        $demo = $this->createWorkorder(['number' => 100500]);
        $other = $this->createWorkorder(['number' => 100501]);
        $service = app(MobileReviewAccess::class);
        foreach ([[$demo, true], [$other, false]] as [$wo, $allowed]) {
            $batch = new WoBushingBatch();
            $batch->setRelation('workorder', $wo);
            $step = new MachiningWorkStep();
            $step->setRelation('tdrProcess', null)->setRelation('woBushingProcess', null)->setRelation('woBushingBatch', $batch);
            $this->assertSame($allowed, $service->canAccessMachiningStep($user, $step));
        }
        $orphan = new MachiningWorkStep();
        $this->assertFalse($service->canAccessMachiningStep($user, $orphan));
        $regular = $this->createUserWithRole('Manager');
        $this->assertTrue($service->canAccessMachiningStep($regular, $orphan));
    }
}
