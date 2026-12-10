<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\ManualPartLock;
use App\Models\StdProcess;
use App\Models\WorkorderStdProcessItem;
use App\Services\WorkorderStdProcessItemsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\BuildsDomainData;
use Tests\TestCase;

class ComponentEffCodeInlineTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    private function part(): Component
    {
        return Component::create(['manual_id' => $this->createManual()->id,
            'ipl_num' => '2-1090', 'part_number' => 'EFF-PART', 'name' => 'Guide',
            'eff_code' => '980', 'units_assy' => '2', 'ndt_list' => true, 'paint_list' => true]);
    }

    public function test_edit_and_clear_sync_std_and_refresh_ndt_without_changing_other_fields(): void
    {
        $this->actingAs($this->createUserWithRole('Admin'));
        $part = $this->part();
        $before = $part->getAttributes();
        $wo = $this->createWorkorder(['unit_id' => $this->createUnit([
            'manual_id' => $part->manual_id, 'eff_code' => 'L'])->id]);
        StdProcess::where('component_id', $part->id)->where('std', 'ndt')->update(['process' => '4']);
        $service = app(WorkorderStdProcessItemsService::class);
        $this->assertEmpty($service->snapshotRowsForWorkorder($wo, 'ndt', true));
        foreach ([['980', 'L'], ['L', '']] as [$previous, $value]) {
            $service->rebuild($wo);
            $this->patchJson(route('components.updateEffCode', $part), [
                'eff_code' => $value, 'previous_eff_code' => $previous, 'name' => 'Ignored'])
                ->assertOk()->assertJsonPath('eff_code', $value === '' ? null : $value);
            $this->assertFalse(WorkorderStdProcessItem::where('workorder_id', $wo->id)->exists());
            $this->assertEquals([$value === '' ? null : $value], StdProcess::where('component_id', $part->id)
                ->pluck('eff_code')->unique()->values()->all());
            $rows = $service->snapshotRowsForWorkorder($wo, 'ndt', true);
            $this->assertCount(1, $rows);
            $this->assertSame('4', $rows[0]['process']);
            $this->assertSame(2, (int) $rows[0]['qty']);
        }
        foreach (['name', 'part_number', 'ipl_num', 'units_assy', 'manual_id', 'ndt_list', 'paint_list'] as $field) {
            $this->assertEquals($before[$field], $part->fresh()->getAttributes()[$field]);
        }
    }

    public function test_stale_or_invalid_edits_cannot_overwrite_eff(): void
    {
        $this->actingAs($this->createUserWithRole('Admin'));
        $part = $this->part();
        $url = route('components.updateEffCode', $part);
        $this->patchJson($url, ['eff_code' => 'L', 'previous_eff_code' => '990'])
            ->assertStatus(409)->assertJsonPath('eff_code', '980');
        foreach (['A', 'LH', 'L / R', 'ACEGJLN', '980'] as $value) {
            $this->patchJson($url, ['eff_code' => $value, 'previous_eff_code' => '980'])
                ->assertUnprocessable()->assertJsonValidationErrors('eff_code');
        }
        $this->patchJson($url, ['eff_code' => 'L'])->assertUnprocessable();
        $this->patchJson($url, ['previous_eff_code' => '980'])->assertUnprocessable();
        $this->assertSame('980', $part->fresh()->eff_code);
    }

    public function test_manual_permissions_and_parts_lock_are_enforced(): void
    {
        $user = $this->createUserWithRole('Manager');
        $other = $this->createUserWithRole('Manager');
        $part = $this->part();
        $other->permittedManuals()->attach($part->manual_id);
        $this->actingAs($user);
        $url = route('components.updateEffCode', $part);
        $payload = ['eff_code' => 'L', 'previous_eff_code' => '980'];
        $this->patchJson($url, $payload)->assertForbidden();
        $user->permittedManuals()->attach($part->manual_id);
        $lock = ManualPartLock::create(['manual_id' => $part->manual_id,
            'locked_by_user_id' => $other->id, 'locked_at' => now()]);
        $this->patchJson($url, $payload)->assertForbidden()->assertJsonPath('reason', 'manual_parts_locked');
        $this->assertSame('980', $part->fresh()->eff_code);
        $lock->delete();
        $this->patchJson($url, $payload)->assertOk();
    }

    public function test_shared_parts_row_exposes_editor_only_when_unlocked(): void
    {
        $user = $this->createUserWithRole('Manager');
        $this->actingAs($user);
        $part = $this->part();
        $render = fn () => view('admin.components.partials.index-rows', [
            'components' => collect([$part->fresh()]), 'showEffCodeColumn' => true])->render();
        $this->assertStringContainsString('data-eff-url=', $render());
        ManualPartLock::create(['manual_id' => $part->manual_id,
            'locked_by_user_id' => $user->id, 'locked_at' => now()]);
        $this->assertStringNotContainsString('data-eff-url=', $render());
    }
}
