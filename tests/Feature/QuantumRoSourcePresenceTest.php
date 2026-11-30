<?php

namespace Tests\Feature;

use App\Models\QuantumRoLine;
use App\Services\QuantumRoBufferApplyService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\BuildsDomainData;
use Tests\TestCase;

class QuantumRoSourcePresenceTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsDomainData;

    private function source(): array
    {
        config()->set('services.quantum_sync.token', 'presence-test');
        $rod = random_int(80000000, 90000000);
        $row = ['rod_auto_key' => $rod, 'pn' => '2821-0111', 'ro_number' => 'R9732', 'wo_number' => 'W108037', 'bom_ref' => 'CHR'];
        $this->withToken('presence-test')->postJson('/api/quantum/ro-sync', ['rows' => [$row]])->assertOk();
        $line = QuantumRoLine::where('source_uid', 'rod:'.$rod)->firstOrFail();
        $line->forceFill(['apply_status' => 'unresolved', 'apply_message' => 'TDR P/N mismatch: prior evidence',
            'applied_target_table' => 'tdr_processes', 'applied_target_id' => 7017,
            'applied_targets' => [['table' => 'tdr_processes', 'id' => 7017, 'values' => ['repair_order' => 'R9732']]],
        ])->save();
        return [$line->refresh(), $row];
    }

    private function proof(QuantumRoLine $line): array
    {
        $response = $this->withToken('presence-test')->getJson('/api/quantum/ro-sync/state')->assertOk();
        return collect($response->json('state.source_presence_checks'))->firstWhere('rod_auto_key', $line->rod_auto_key);
    }

    private function confirm(array $proof, array $rows = [])
    {
        return $this->withToken('presence-test')->postJson('/api/quantum/ro-sync', ['rows' => $rows, 'deleted_source_rows' => [$proof]]);
    }

    public function test_exact_confirmation_archives_warning_preserves_evidence_and_is_idempotent(): void
    {
        [$line] = $this->source();
        $proof = $this->proof($line);
        $before = $line->getAttributes();
        $this->confirm($proof)->assertOk()->assertJsonPath('stats.warnings_archived', 1);
        $line->refresh();
        $this->assertSame(QuantumRoLine::SOURCE_DELETED, $line->apply_status);
        foreach (['apply_message', 'applied_targets', 'applied_target_id', 'applied_source_hash', 'applied_at', 'raw_payload', 'last_seen_at', 'source_hash'] as $key) {
            $this->assertSame($before[$key], $line->getAttributes()[$key], $key);
        }
        $this->assertDatabaseHas('activity_log', ['subject_id' => $line->id, 'subject_type' => QuantumRoLine::class, 'event' => 'source_deleted']);
        $this->confirm($proof)->assertOk()->assertJsonPath('stats.warnings_archived', 0);
        $this->assertSame(1, DB::table('activity_log')->where('subject_id', $line->id)->where('subject_type', QuantumRoLine::class)->where('event', 'source_deleted')->count());
        // Null applied hash would normally requeue the row: archived rows must be skipped.
        app(QuantumRoBufferApplyService::class)->apply(10000, true);
        $this->assertSame(QuantumRoLine::SOURCE_DELETED, $line->fresh()->apply_status);
        $this->assertStringContainsString('Deleted in Quantum', view('admin.vendor_tracking.partials.quantum_recent_rows', ['quantumRecentRows' => collect([$line])])->render());
        $response = $this->actingAs($this->createUserWithRole('Admin'))->getJson(route('vendor-tracking.quantum-lines.find-workorder', ['workorder' => '108037']))
            ->assertOk()->assertJsonPath('unparsed_total', 0)->assertJsonPath('found', true);
        $this->assertStringContainsString('Deleted in Quantum', $response->json('html'));
        $this->assertStringNotContainsString('TDR P/N mismatch', $response->json('unparsed_html'));
    }

    public function test_incremental_absence_and_legacy_bridge_do_not_archive(): void
    {
        [$line] = $this->source();
        $this->withToken('presence-test')->postJson('/api/quantum/ro-sync', ['rows' => []])->assertOk()->assertJsonPath('stats.warnings_archived', 0);
        $this->assertSame('unresolved', $line->fresh()->apply_status);
        $this->postJson('/api/quantum/ro-sync', ['rows' => [], 'deleted_source_rows' => [['rod_auto_key' => $line->rod_auto_key, 'token' => 'forged']]])->assertOk()->assertJsonPath('stats.warnings_archived', 0);
    }

    public function test_newer_sync_and_same_request_presence_override_old_absence(): void
    {
        [$line, $row] = $this->source();
        $proof = $this->proof($line);
        $this->confirm($proof, [$row])->assertOk()->assertJsonPath('stats.warnings_archived', 0);
        $this->confirm($proof)->assertOk()->assertJsonPath('stats.warnings_archived', 0);
        $this->assertSame('unresolved', $line->fresh()->apply_status);
    }

    public function test_expired_or_wrong_identity_confirmation_is_ignored(): void
    {
        [$line] = $this->source();
        $proof = $this->proof($line);
        $wrong = $proof; $wrong['rod_auto_key']++;
        $this->confirm($wrong)->assertOk()->assertJsonPath('stats.warnings_archived', 0);
        $this->travel(16)->minutes();
        $this->confirm($proof)->assertOk()->assertJsonPath('stats.warnings_archived', 0);
        $this->travelBack();
        $this->assertSame('unresolved', $line->fresh()->apply_status);
    }

    public function test_reappearing_unchanged_source_requeues_without_discarding_target_snapshots(): void
    {
        [$line, $row] = $this->source();
        $snapshot = $line->applied_targets;
        $this->confirm($this->proof($line))->assertOk()->assertJsonPath('stats.warnings_archived', 1);
        $this->withToken('presence-test')->postJson('/api/quantum/ro-sync', ['rows' => [$row]])->assertOk()->assertJsonPath('stats.rows_unchanged', 1);
        $line->refresh();
        $this->assertSame('pending', $line->apply_status);
        $this->assertSame($snapshot, $line->applied_targets);
        $this->assertDatabaseHas('activity_log', ['subject_id' => $line->id, 'subject_type' => QuantumRoLine::class, 'event' => 'source_reappeared']);
    }

    public function test_successfully_applied_or_manually_dismissed_rows_are_not_archived_by_old_proof(): void
    {
        foreach (['applied', 'dismissed'] as $status) {
            [$line] = $this->source();
            $proof = $this->proof($line);
            $line->forceFill(['apply_status' => $status])->save();
            $this->confirm($proof)->assertOk()->assertJsonPath('stats.warnings_archived', 0);
            $this->assertSame($status, $line->fresh()->apply_status);
        }
    }
}
