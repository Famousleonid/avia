<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\PaintAircraft;
use App\Models\ProcessName;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\UserFeatureAccess;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\BuildsDomainData;
use Tests\TestCase;

class MobilePaintToolsTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_mobile_paint_dates_only_accept_finish_for_both_row_types(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['approve_at' => '2026-11-01']);
        $component = Component::create(['manual_id' => $wo->unit->manual_id, 'part_number' => 'QA-FINISH', 'name' => 'Paint part']);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $component->id, 'use_tdr' => true]);
        $name = ProcessName::firstOrCreate(['name' => 'Paint'], ['process_sheet_name' => 'PAINT', 'form_number' => 'PAINT']);
        $part = TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $name->id, 'date_start' => '2026-11-01']);
        $std = \App\Models\WorkorderStdProcess::create(['workorder_id' => $wo->id, 'std_type' => 'paint', 'process_name_id' => $name->id, 'date_start' => '2026-11-01']);
        $this->actingAs($admin)->get(route('mobile.paint'))->assertOk()
            ->assertDontSee('name="date_start"', false)->assertDontSee('mobilePaintThemeToggle', false)
            ->assertSee('id="js-hide-closed-rows" checked', false)->assertSee('id="js-date-start-only" checked', false);
        foreach (['std' => $std, 'part' => $part] as $kind => $model) {
            $url = route('mobile.paint.finish', ['kind' => $kind, 'process' => $model->id]);
            $data = ['paint_workorder_id' => $wo->id, 'date_finish' => '2026-11-02'];
            foreach (['2026-11-03', null] as $start) {
                $this->patchJson($url, $data + ['date_start' => $start])->assertUnprocessable();
                $this->assertNull($model->fresh()->date_finish);
            }
            $this->patchJson($url, $data + ['date_promise' => null])->assertUnprocessable();
            $this->patchJson($url, array_replace($data, ['paint_workorder_id' => $wo->id + 99999]))->assertUnprocessable();
            $this->patchJson($url, $data)->assertOk()->assertJsonPath('date_finish', '2026-11-02');
            $this->assertSame('2026-11-01', $model->fresh()->date_start->toDateString());
            $this->patchJson($url, array_replace($data, ['date_finish' => null]))->assertOk();
            $this->assertNull($model->fresh()->date_finish);
        }
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Paint', ['is_admin' => false, 'team_id' => null]))
            ->patchJson($url, $data)->assertForbidden();
        $this->assertNull($part->fresh()->date_finish);
    }

    public function test_admin_and_manager_can_find_paint_in_the_mobile_menu_and_return_to_all_workorders(): void
    {
        foreach (['Admin', 'Manager'] as $role) {
            $user = $this->createUserWithRole($role, ['is_admin' => false]);
            $this->flushSession();
            $this->actingAs($user)->get(route('mobile.index'))->assertOk()
                ->assertSee('data-mobile-paint-link', false)->assertSee(route('mobile.paint'), false);
            $this->get(route('mobile.paint'))->assertOk()->assertSee('data-mobile-paint-back', false)
                ->assertSee('All WO')->assertDontSee('id="mobilePaintQueueModal"', false);
        }
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Technician'))->get(route('mobile.index'))->assertOk()
            ->assertDontSee('data-mobile-paint-link', false);
        $this->get(route('mobile.paint'))->assertForbidden();
        $this->flushSession();
        $this->actingAs($this->createUserWithRole('Paint'))->get(route('mobile.index'))->assertRedirect(route('mobile.paint'));
    }

    public function test_mobile_priority_requires_its_own_grant_and_revocation_is_enforced(): void
    {
        $system = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['approve_at' => '2026-11-01']);
        foreach (['Paint', 'Manager', 'Admin'] as $role) {
            $user = $this->createUserWithRole($role, ['is_admin' => false]);
            $this->flushSession();
            $this->actingAs($user)->get(route('mobile.paint'))->assertOk()
                ->assertSee('mobilePaintDocumentsButton')->assertDontSee('id="mobilePaintQueueModal"', false);
            $payload = ['workorder_id' => $wo->id, 'position' => 1];
            $this->postJson(route('mobile.paint.position'), $payload)->assertForbidden();
            $this->assertNull($wo->fresh()->paint_queue_order);
            $this->flushSession();
            $this->actingAs($system)->get(route('admin.access.index'))->assertOk()
                ->assertSee('data-access-feature="paint.mobile_queue"', false);
            $this->post(route('admin.access.store'), ['feature_key' => 'paint.mobile_queue', 'user_ids' => [$user->id]])->assertRedirect();
            $this->flushSession();
            $this->actingAs($user->fresh())->get(route('mobile.paint'))->assertOk()
                ->assertSee('id="mobilePaintQueueModal"', false);
            $this->postJson(route('mobile.paint.position'), $payload)->assertOk()->assertJsonPath('success', true);
            $this->assertSame(0, $wo->fresh()->paint_queue_order);
            $this->postJson(route('mobile.paint.position'), ['workorder_id' => $wo->id, 'position' => 0])->assertOk();
            $access = UserFeatureAccess::where('feature_key', 'paint.mobile_queue')->where('user_id', $user->id)->firstOrFail();
            $this->flushSession();
            $this->actingAs($system)->delete(route('admin.access.destroy', $access))->assertRedirect();
            $this->flushSession();
            $this->actingAs($user->fresh())->postJson(route('mobile.paint.position'), $payload)->assertForbidden();
            $this->assertNull($wo->fresh()->paint_queue_order);
        }
    }

    public function test_mobile_queue_moves_and_removes_the_shared_workorder_position_and_validates_input(): void
    {
        $user = $this->createUserWithRole('Paint');
        $this->grantFeatureAccess($user, 'paint.mobile_queue');
        $a = $this->createWorkorder(['approve_at' => '2026-11-01', 'paint_queue_order' => 0]);
        $b = $this->createWorkorder(['approve_at' => '2026-11-01', 'paint_queue_order' => 1]);
        $this->actingAs($user)->postJson(route('mobile.paint.position'), ['workorder_id' => $b->id, 'position' => 1])->assertOk();
        $this->assertSame(0, $b->fresh()->paint_queue_order);
        $this->assertSame(1, $a->fresh()->paint_queue_order);
        foreach ([-1, 'invalid', 1.5, null] as $position) {
            $this->postJson(route('mobile.paint.position'), ['workorder_id' => $a->id, 'position' => $position])->assertUnprocessable();
        }
        $this->assertSame(1, $a->fresh()->paint_queue_order);
        $this->postJson(route('mobile.paint.position'), ['workorder_id' => $b->id, 'position' => 0])->assertOk();
        $this->assertNull($b->fresh()->paint_queue_order);
        $this->assertSame(0, $a->fresh()->paint_queue_order);
        $a->forceFill(['done_at' => '2026-11-02'])->save();
        $this->postJson(route('mobile.paint.position'), ['workorder_id' => $a->id, 'position' => 2])->assertUnprocessable();
    }

    public function test_mobile_grant_alone_does_not_grant_paint_page_access_and_closed_work_cannot_rejoin(): void
    {
        $technician = $this->createUserWithRole('Technician');
        $this->grantFeatureAccess($technician, 'paint.mobile_queue');
        $wo = $this->createWorkorder(['approve_at' => '2026-11-01']);
        $this->actingAs($technician)->postJson(route('mobile.paint.position'), ['workorder_id' => $wo->id, 'position' => 1])->assertForbidden();
        $paint = $this->createUserWithRole('Paint');
        $this->grantFeatureAccess($paint, 'paint.mobile_queue');
        $component = Component::create(['manual_id' => $wo->unit->manual_id, 'part_number' => 'QA-PAINT', 'name' => 'Paint', 'ipl_num' => '1', 'eff_code' => 'ALL']);
        $tdr = Tdr::create(['workorder_id' => $wo->id, 'component_id' => $component->id, 'serial_number' => 'QA', 'assy_serial_number' => '', 'qty' => 1, 'use_tdr' => true]);
        $processName = ProcessName::firstOrCreate(['name' => 'Paint'], ['process_sheet_name' => 'PAINT', 'form_number' => 'PAINT']);
        TdrProcess::create(['tdrs_id' => $tdr->id, 'process_names_id' => $processName->id, 'date_start' => '2026-11-01', 'date_finish' => '2026-11-02']);
        $this->flushSession();
        $this->actingAs($paint)->postJson(route('mobile.paint.position'), ['workorder_id' => $wo->id, 'position' => 1])->assertUnprocessable();
        $this->assertNull($wo->fresh()->paint_queue_order);
    }

    public function test_mobile_documents_use_the_same_aircraft_files_and_upload_to_the_selected_aircraft(): void
    {
        Storage::fake('private');
        $user = $this->createUserWithRole('Paint');
        $aircraft = PaintAircraft::create(['name' => 'E190']);
        $this->actingAs($user)->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)');
        $this->get(route('mobile.paint'))->assertOk()->assertSee('mobilePaintDocumentsModal')
            ->assertDontSee('id="mobilePaintQueueModal"', false);
        $media = $aircraft->addMedia(UploadedFile::fake()->image('scan.png'))->toMediaCollection('paint_documents', 'private');
        $this->getJson(route('paint.documents.aircraft'))->assertOk()->assertJsonPath('items.0.name', 'E190');
        $this->getJson(route('paint.documents.index', $aircraft))->assertOk()->assertJsonCount(1, 'items');
        $this->get(route('paint.documents.show', [$aircraft, $media]))->assertOk();
        $selected = PaintAircraft::create(['name' => 'CRJ 900']);
        $upload = $this->postJson(route('paint.documents.store', $selected), [
            'file' => UploadedFile::fake()->image('Phone photo.jpg'),
        ])->assertCreated();
        $this->assertDatabaseHas('media', ['id' => $upload->json('id'), 'model_id' => $selected->id,
            'model_type' => $selected->getMorphClass(), 'collection_name' => 'paint_documents', 'disk' => 'private']);
        $this->getJson(route('paint.documents.index', $selected))->assertJsonCount(1, 'items')->assertJsonPath('documents_count', 2);
        $this->getJson(route('paint.documents.index', $aircraft))->assertJsonCount(1, 'items');
    }
}
