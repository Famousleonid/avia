<?php

namespace Tests\Feature;

use App\Models\RmReport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Activitylog\Models\Activity;
use Tests\BuildsDomainData;
use Tests\TestCase;

class RmReportArchiveTest extends TestCase
{
    use BuildsDomainData, DatabaseTransactions;

    public function test_archive_preserves_existing_links_editor_overrides_and_print_but_blocks_new_selection(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $wo = $this->createWorkorder(['user_id' => $admin->id]);
        $other = $this->createWorkorder(['unit_id' => $wo->unit_id, 'user_id' => $admin->id]);
        $record = RmReport::create(['manual_id' => $wo->unit->manual_id, 'part_description' => 'Historical sleeve',
            'mod_repair' => 'Repair', 'description' => 'Original repair', 'ident_method' => 'Original marking']);
        $payload = ['workorder_id' => $wo->id, 'selected_records' => json_encode([$record->id]),
            'notes' => ['Preserve note'], 'editor_rows' => [['key' => 'record:'.$record->id,
                'part_description' => 'WO sleeve', 'mod_repair' => 'Repair',
                'description' => 'WO-specific repair', 'ident_number' => 'ABC123', 'deleted' => false]]];
        $this->actingAs($admin)->putJson(route('rm_reports.update', $wo), $payload)->assertOk();
        $before = $wo->fresh()->rm_report;
        $this->deleteJson(route('rm_reports.destroy', $record), ['workorder_id' => $wo->id])->assertOk();
        $this->assertSame($before, $wo->fresh()->rm_report);
        $this->assertNotNull($record->fresh()->archived_at);
        $this->assertSame('Original repair', $record->fresh()->description);
        $this->get(route('rm_reports.partial', $wo))->assertOk()->assertSee('Archived — retained for this WO')
            ->assertSee('id="record_'.$record->id.'"', false)
            ->assertDontSee('window.rmPartialEditRecord('.$record->id.')', false)
            ->assertDontSee('window.rmPartialDeleteRecord('.$record->id.')', false);
        $this->get(route('rm_reports.partial', $other))->assertOk()->assertDontSee('Historical sleeve');
        $this->getJson(route('rm_reports.show', $other), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertJsonCount(0, 'data');
        $this->putJson(route('rm_reports.update', $wo), $payload)->assertOk();
        $saved = json_decode($wo->fresh()->rm_report, true);
        $this->assertEquals($record->id, $saved['rm_records'][0]['id']);
        $this->assertSame('ABC123', collect($saved['editor_rows'])->firstWhere('key', 'record:'.$record->id)['ident_number']);
        $this->get(route('rm_reports.rmRecordForm', $wo))->assertOk()->assertSee('WO-specific repair')->assertSee('ABC123');

        $newPayload = ['workorder_id' => $other->id, 'selected_records' => json_encode([$record->id])];
        $otherBefore = $other->fresh()->rm_report;
        $this->putJson(route('rm_reports.update', $other), $newPayload)->assertUnprocessable()->assertJsonValidationErrors('selected_records');
        $this->postJson(route('rm_reports.save.to.workorder'), $newPayload)->assertUnprocessable();
        $this->assertSame($otherBefore, $other->fresh()->rm_report);
        $this->postJson(route('rm_reports.save.to.workorder'), [
            'workorder_id' => $wo->id, 'selected_records' => json_encode([$record->id]), 'notes' => ['Updated note'],
        ])->assertRedirect();
        $this->assertEquals($record->id, json_decode($wo->fresh()->rm_report, true)['rm_records'][0]['id']);

        $this->putJson(route('rm_reports.updateRecord', $record), [
            'workorder_id' => $wo->id, 'part_description' => 'Changed', 'mod_repair' => 'Repair',
            'mod_repair_description' => 'Changed',
        ])->assertUnprocessable();
        $this->assertSame('Original repair', $record->fresh()->description);
        $this->putJson(route('rm_reports.update', $wo), ['workorder_id' => $wo->id, 'selected_records' => '[]'])->assertOk();
        $this->putJson(route('rm_reports.update', $wo), $payload)->assertUnprocessable();
    }

    public function test_bulk_archive_is_atomic_respects_protection_and_keeps_references(): void
    {
        $manager = $this->createUserWithRole('Manager', ['is_admin' => false]);
        $wo = $this->createWorkorder(['user_id' => $manager->id]);
        $base = ['manual_id' => $wo->unit->manual_id, 'part_description' => 'Sleeve', 'mod_repair' => 'Repair', 'description' => 'Repair'];
        $ordinary = RmReport::create($base);
        $protected = RmReport::create($base + ['is_admin_template' => true]);
        $wo->update(['rm_report' => json_encode(['rm_records' => [['id' => $ordinary->id], ['id' => $protected->id]]])]);
        $before = $wo->fresh()->rm_report;
        $payload = ['workorder_id' => $wo->id, 'selected_records' => json_encode([$ordinary->id, $protected->id])];
        $this->actingAs($manager)->deleteJson(route('rm_reports.destroy.multiple'), $payload)->assertForbidden();
        $this->assertNull($ordinary->fresh()->archived_at);
        $this->assertNull($protected->fresh()->archived_at);
        $admin = $this->createUserWithRole('Admin');
        $this->actingAs($admin)->withSession(['auth.version' => (int) $admin->auth_version, 'password_hash_web' => $admin->getAuthPassword()]);
        $this->deleteJson(route('rm_reports.destroy.multiple'), $payload)->assertRedirect();
        $this->assertNotNull($ordinary->fresh()->archived_at);
        $this->assertNotNull($protected->fresh()->archived_at);
        $this->assertSame($before, $wo->fresh()->rm_report);
        $logs = fn () => Activity::where('subject_type', RmReport::class)->where('subject_id', $ordinary->id)->where('event', 'updated');
        $this->assertEquals($admin->id, $logs()->sole()->causer_id);
        $this->deleteJson(route('rm_reports.destroy', $ordinary))->assertOk();
        $this->assertSame(1, $logs()->count());
        $this->get(route('rm_reports.partial', $wo))->assertOk()
            ->assertSeeInOrder(['data-record-id="'.$protected->id.'"', 'data-record-id="'.$ordinary->id.'"'], false)
            ->assertSee('data-protected-lock', false);
    }
}
