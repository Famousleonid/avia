<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Models\EcRegisterEntry;
use App\Models\GeneralTask;
use App\Models\Process;
use App\Models\ProcessName;
use App\Models\QuantumRoLine;
use App\Models\QuantumRoSyncRun;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\UserUiSetting;
use App\Models\Vendor;
use App\Models\WoBushing;
use App\Models\WoBushingBatch;
use App\Models\WoBushingLine;
use App\Models\WoBushingProcess;
use App\Models\WorkorderStdProcess;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\BuildsDomainData;
use Tests\TestCase;

class VendorTrackingTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsDomainData;

    public function test_vendor_tracking_uses_saved_user_filters_when_query_is_empty(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $firstVendor = Vendor::query()->create(['name' => 'Saved Filter Vendor ' . uniqid()]);
        $secondVendor = Vendor::query()->create(['name' => 'Hidden Vendor ' . uniqid()]);
        $firstWorkorder = $this->createWorkorder(['user_id' => $admin->id]);
        $secondWorkorder = $this->createWorkorder(['user_id' => $admin->id]);

        $this->createVendorTrackingTdrProcess($firstWorkorder, $firstVendor, 'SAVED-RO-1');
        $this->createVendorTrackingTdrProcess($secondWorkorder, $secondVendor, 'HIDDEN-RO-2');

        UserUiSetting::query()->create([
            'user_id' => $admin->id,
            'scope' => 'vendor-tracking.index',
            'key' => 'filters',
            'value' => [
                'vendor_id' => (string) $firstVendor->id,
                'customer_id' => '0',
                'status' => 'all',
                'sources' => ['part', 'std', 'bushing'],
                'include_vendor_null' => false,
                'workorder' => '',
                'part_number' => '',
                'repair_order' => '',
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('vendor-tracking.index'));

        $response->assertOk();
        $response->assertSee($firstVendor->name);
        $response->assertSee('SAVED-RO-1');
        $response->assertDontSee('HIDDEN-RO-2');
    }

    public function test_vendor_tracking_accepts_legacy_saved_filter_key(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $firstVendor = Vendor::query()->create(['name' => 'Legacy Filter Vendor ' . uniqid()]);
        $secondVendor = Vendor::query()->create(['name' => 'Legacy Hidden Vendor ' . uniqid()]);
        $firstWorkorder = $this->createWorkorder(['user_id' => $admin->id]);
        $secondWorkorder = $this->createWorkorder(['user_id' => $admin->id]);

        $this->createVendorTrackingTdrProcess($firstWorkorder, $firstVendor, 'LEGACY-RO-1');
        $this->createVendorTrackingTdrProcess($secondWorkorder, $secondVendor, 'LEGACY-HIDDEN-RO-2');

        UserUiSetting::query()->create([
            'user_id' => $admin->id,
            'scope' => 'vendor-tracking.index',
            'key' => 'vendorTrackingFilters',
            'value' => [
                'vendor_id' => (string) $firstVendor->id,
                'customer_id' => '0',
                'status' => 'all',
                'sources' => ['part', 'std', 'bushing'],
                'include_vendor_null' => false,
                'workorder' => '',
                'part_number' => '',
                'repair_order' => '',
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('vendor-tracking.index'));

        $response->assertOk();
        $response->assertSee($firstVendor->name);
        $response->assertSee('LEGACY-RO-1');
        $response->assertDontSee('LEGACY-HIDDEN-RO-2');
    }

    public function test_quantum_modal_shows_latest_received_rows_with_all_apply_statuses(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $suffix = (string) random_int(100000, 999999);
        $unresolvedWo = 'W8' . $suffix;

        QuantumRoLine::query()->create([
            'source_uid' => 'latest-unresolved-' . $suffix,
            'ro_number' => 'R-OLD-' . $suffix,
            'wo_number' => $unresolvedWo,
            'bom_ref' => 'BAD',
            'apply_status' => 'unresolved',
            'apply_message' => 'No STD process target for WO ' . $unresolvedWo . ', PN NDT',
            'qty_repair' => '1.0000',
            'qty_reserved' => '1.0000',
            'qty_repaired' => '0.0000',
            'source_hash' => str_repeat('a', 64),
            'last_seen_at' => Carbon::parse('2026-05-30 09:00:00'),
        ]);
        QuantumRoLine::query()->create([
            'source_uid' => 'latest-pending-' . $suffix,
            'ro_number' => 'R-PENDING-' . $suffix,
            'wo_number' => 'W107617',
            'bom_ref' => null,
            'apply_status' => null,
            'source_hash' => str_repeat('b', 64),
            'last_seen_at' => Carbon::parse('2026-05-31 09:00:00'),
        ]);
        QuantumRoLine::query()->create([
            'source_uid' => 'latest-applied-' . $suffix,
            'ro_number' => 'R-NEW-' . $suffix,
            'wo_number' => 'W107618',
            'bom_ref' => 'CP',
            'apply_status' => 'applied',
            'apply_message' => 'Applied to target',
            'applied_target_table' => 'tdr_processes',
            'applied_target_id' => 123,
            'source_hash' => str_repeat('c', 64),
            'last_seen_at' => Carbon::parse('2026-06-01 09:00:00'),
        ]);

        $response = $this->actingAs($admin)->get(route('vendor-tracking.index'));

        $response
            ->assertOk()
            ->assertSee('Quantum RO Buffer')
            ->assertSee('Latest received:')
            ->assertSee('Latest received from Quantum')
            ->assertSee('Needs attention')
            ->assertSee('Unresolved rows only &middot; completed WO excluded', false)
            ->assertSee('Audit log &middot; all statuses &middot; completed WO excluded', false)
            ->assertSee('unresolved')
            ->assertSee('pending')
            ->assertSee('id="quantumBufferSplitter"', false)
            ->assertSee('quantum-buffer-splitter-lines', false)
            ->assertSee('quantumRoBufferSplitRatio', false)
            ->assertSee('id="quantumToolbarUnparsedCount"', false)
            ->assertSee('setQuantumToolbarCount(data?.unparsed_total)', false)
            ->assertSee('id="quantumRecentVisibleToggle"', false)
            ->assertSee('id="quantumWorkorderSearch"', false)
            ->assertSee('id="quantumRepairOrderSearch"', false)
            ->assertSee('data-search-mode="ro"', false)
            ->assertSee('vendor-tracking/quantum-ro-lines/find-workorder')
            ->assertSee("event.key !== 'Enter'", false)
            ->assertSee('filterQuantumBufferRows', false)
            ->assertSee('replaceQuantumBufferRows(data)', false)
            ->assertDontSee('highlightQuantumRowsByLineIds', false)
            ->assertSee('data-quantum-ro=', false)
            ->assertDontSee('Unresolved / needs attention')
            ->assertDontSee('Dismiss visible')
            ->assertDontSee('dismiss-visible')
            ->assertDontSee('id="aiAssistantToggle"', false)
            ->assertSee('window.UserUiSettings.set(settingsScope, quantumSplitRatioKey', false)
            ->assertSee('applied')
            ->assertSee('pending')
            ->assertSee('unresolved')
            ->assertSee('<td class="text-nowrap">', false)
            ->assertSee('qty - 1 / 1 / 0', false)
            ->assertSee('<span class="quantum-message-info">No STD process target</span>', false)
            ->assertSee('<span class="quantum-message-wo">' . $unresolvedWo . '</span>', false)
            ->assertDontSee('To Repair:')
            ->assertDontSee('Reserved:')
            ->assertDontSee('Repaired:')
            ->assertDontSee('<th>Source</th>', false)
            ->assertDontSee('1.0000')
            ->assertSee('tdr_processes #123')
            ->assertDontSee('Fix incorrect Ref values')
            ->assertDontSee('1. Ref code')
            ->assertSeeInOrder([
                'R-OLD-' . $suffix,
                'Latest received from Quantum',
                'R-NEW-' . $suffix,
                'R-PENDING-' . $suffix,
                'R-OLD-' . $suffix,
            ]);
    }

    public function test_vendor_tracking_shows_quantum_sync_health_from_latest_run(): void
    {
        $admin = $this->createUserWithRole('Admin');
        Carbon::setTestNow(Carbon::parse('2026-06-25 10:00:00'));

        try {
            QuantumRoSyncRun::query()->create([
                'source' => 'quantum',
                'bridge_id' => 'test-bridge',
                'status' => 'completed',
                'rows_received' => 280,
                'rows_inserted' => 2,
                'rows_updated' => 3,
                'rows_unchanged' => 275,
                'started_at' => Carbon::parse('2026-06-25 09:40:00'),
                'finished_at' => Carbon::parse('2026-06-25 09:40:00'),
            ]);

            QuantumRoLine::query()->create([
                'source_uid' => 'sync-health-line-' . random_int(100000, 999999),
                'ro_number' => 'R-SYNC-HEALTH',
                'wo_number' => 'W107616',
                'apply_status' => 'applied',
                'source_hash' => str_repeat('d', 64),
                'last_seen_at' => Carbon::parse('2026-06-25 09:39:00'),
            ]);

            $response = $this->actingAs($admin)->get(route('vendor-tracking.index'));

            $response
                ->assertOk()
                ->assertSee('Quantum sync:')
                ->assertSee('Sync stale')
                ->assertSee('20m ago')
                ->assertSee('Last run: 25/Jun/2026 09:40')
                ->assertSee('rows: 280 received / 5 changed');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_quantum_recent_rows_endpoint_paginates_latest_rows(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $suffix = (string) random_int(100000, 999999);
        $baseSeenAt = Carbon::parse('2030-01-01 00:00:00');

        for ($i = 0; $i < 201; $i++) {
            QuantumRoLine::query()->create([
                'source_uid' => sprintf('recent-page-%s-%03d', $suffix, $i),
                'ro_number' => sprintf('R-INF-%03d-%s', $i, $suffix),
                'wo_number' => 'W107616',
                'bom_ref' => $i % 2 === 0 ? 'CP' : null,
                'apply_status' => $i % 2 === 0 ? 'applied' : null,
                'source_hash' => hash('sha256', 'recent-page-' . $suffix . '-' . $i),
                'last_seen_at' => $baseSeenAt->copy()->addMinutes($i),
            ]);
        }

        $response = $this->actingAs($admin)->getJson(route('vendor-tracking.quantum-lines.recent', [
            'page' => 2,
        ]));

        $response->assertOk()->assertJson(['success' => true]);
        $this->assertStringContainsString('R-INF-000-' . $suffix, (string) $response->json('html'));
        $this->assertStringNotContainsString('R-INF-200-' . $suffix, (string) $response->json('html'));
    }

    public function test_quantum_workorder_search_filters_both_tables_by_workorder_number(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $suffix = (string) random_int(100000, 999999);
        $targetWo = 'W987' . $suffix;

        QuantumRoLine::query()->create([
            'source_uid' => 'reason-only-find-target-' . $suffix,
            'ro_number' => 'R-REASON-ONLY-' . $suffix,
            'wo_number' => 'W-DIFFERENT-' . $suffix,
            'bom_ref' => 'CP',
            'apply_status' => 'applied',
            'apply_message' => 'No process target exists for WO ' . $targetWo,
            'source_hash' => hash('sha256', 'reason-only-find-target-' . $suffix),
            'last_seen_at' => Carbon::parse('2037-01-01 00:00:00'),
        ]);

        $targetLine = QuantumRoLine::query()->create([
            'source_uid' => 'workorder-column-find-target-' . $suffix,
            'ro_number' => 'R-WO-COLUMN-' . $suffix,
            'wo_number' => $targetWo,
            'bom_ref' => 'BAD',
            'apply_status' => 'unresolved',
            'apply_message' => 'Applied to a different target',
            'source_hash' => hash('sha256', 'workorder-column-find-target-' . $suffix),
            'last_seen_at' => Carbon::parse('2037-01-01 00:05:00'),
        ]);

        $response = $this->actingAs($admin)->getJson(route('vendor-tracking.quantum-lines.find-workorder', [
            'workorder' => preg_replace('/\D+/', '', $targetWo),
        ]));

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('found', true)
            ->assertJsonPath('line_id', $targetLine->id)
            ->assertJsonPath('line_ids.0', $targetLine->id)
            ->assertJsonPath('mode', 'wo')
            ->assertJsonPath('matched_count', 1)
            ->assertJsonPath('unparsed_total', 1)
            ->assertJsonPath('matched_value', preg_replace('/\D+/', '', $targetWo));

        $this->assertStringContainsString('R-WO-COLUMN-' . $suffix, (string) $response->json('html'));
        $this->assertStringContainsString('R-WO-COLUMN-' . $suffix, (string) $response->json('unparsed_html'));
        $this->assertStringNotContainsString('R-REASON-ONLY-' . $suffix, (string) $response->json('html'));

        $prefixedResponse = $this->actingAs($admin)->getJson(route('vendor-tracking.quantum-lines.find-workorder', [
            'workorder' => $targetWo,
        ]));

        $prefixedResponse
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('line_id', $targetLine->id)
            ->assertJsonPath('matched_count', 1);
    }

    public function test_quantum_workorder_search_returns_all_matching_line_ids(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $suffix = (string) random_int(100000, 999999);
        $targetWo = 'W8' . $suffix;

        $olderLine = QuantumRoLine::query()->create([
            'source_uid' => 'recent-find-all-older-' . $suffix,
            'ro_number' => 'R-MULTI-OLD-' . $suffix,
            'wo_number' => $targetWo,
            'bom_ref' => 'T2',
            'apply_status' => 'unresolved',
            'apply_message' => 'No target process for WO ' . $targetWo,
            'source_hash' => hash('sha256', 'recent-find-all-older-' . $suffix),
            'last_seen_at' => Carbon::parse('2038-01-01 10:00:00'),
        ]);

        $newerLine = QuantumRoLine::query()->create([
            'source_uid' => 'recent-find-all-newer-' . $suffix,
            'ro_number' => 'R-MULTI-NEW-' . $suffix,
            'wo_number' => $targetWo,
            'bom_ref' => 'CP',
            'apply_status' => 'applied',
            'apply_message' => 'Applied Quantum line for WO ' . $targetWo,
            'source_hash' => hash('sha256', 'recent-find-all-newer-' . $suffix),
            'last_seen_at' => Carbon::parse('2038-01-01 10:05:00'),
        ]);

        QuantumRoLine::query()->create([
            'source_uid' => 'recent-find-all-other-' . $suffix,
            'ro_number' => 'R-MULTI-OTHER-' . $suffix,
            'wo_number' => 'W9' . $suffix,
            'bom_ref' => 'CP',
            'apply_status' => 'applied',
            'apply_message' => 'Applied to unrelated workorder',
            'source_hash' => hash('sha256', 'recent-find-all-other-' . $suffix),
            'last_seen_at' => Carbon::parse('2038-01-01 10:10:00'),
        ]);

        $response = $this->actingAs($admin)->getJson(route('vendor-tracking.quantum-lines.find-workorder', [
            'workorder' => $targetWo,
        ]));

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('found', true)
            ->assertJsonPath('line_id', $newerLine->id)
            ->assertJsonPath('line_ids.0', $newerLine->id)
            ->assertJsonPath('line_ids.1', $olderLine->id)
            ->assertJsonPath('matched_count', 2)
            ->assertJsonPath('matched_value', $targetWo);
    }

    public function test_quantum_repair_order_search_returns_matching_line_ids(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $suffix = (string) random_int(100000, 999999);
        $targetRo = 'R8' . $suffix;

        $olderLine = QuantumRoLine::query()->create([
            'source_uid' => 'recent-find-ro-older-' . $suffix,
            'ro_number' => $targetRo,
            'wo_number' => 'W-RO-OLD-' . $suffix,
            'bom_ref' => 'T2',
            'apply_status' => 'unresolved',
            'source_hash' => hash('sha256', 'recent-find-ro-older-' . $suffix),
            'last_seen_at' => Carbon::parse('2038-01-02 10:00:00'),
        ]);

        $newerLine = QuantumRoLine::query()->create([
            'source_uid' => 'recent-find-ro-newer-' . $suffix,
            'ro_number' => $targetRo,
            'wo_number' => 'W-RO-NEW-' . $suffix,
            'bom_ref' => 'CP',
            'apply_status' => 'applied',
            'source_hash' => hash('sha256', 'recent-find-ro-newer-' . $suffix),
            'last_seen_at' => Carbon::parse('2038-01-02 10:05:00'),
        ]);

        $response = $this->actingAs($admin)->getJson(route('vendor-tracking.quantum-lines.find-workorder', [
            'mode' => 'ro',
            'repair_order' => $targetRo,
        ]));

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('found', true)
            ->assertJsonPath('mode', 'ro')
            ->assertJsonPath('line_id', $newerLine->id)
            ->assertJsonPath('line_ids.0', $newerLine->id)
            ->assertJsonPath('line_ids.1', $olderLine->id)
            ->assertJsonPath('matched_count', 2)
            ->assertJsonPath('matched_ro', $targetRo)
            ->assertJsonPath('matched_value', $targetRo);
    }

    public function test_quantum_tables_and_search_exclude_rows_for_completed_workorders(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $openWorkorder = $this->createWorkorder(['user_id' => $admin->id]);
        $completedWorkorder = $this->createWorkorder(['user_id' => $admin->id]);
        $completedWorkorder->forceFill(['done_at' => '2026-07-01'])->save();

        $openLabel = 'W' . $openWorkorder->number;
        $completedLabel = 'W' . $completedWorkorder->number;
        $suffix = (string) random_int(100000, 999999);

        foreach ([
            ['open-unresolved', $openLabel, 'R-OPEN-UNRES-' . $suffix, 'unresolved', 'No process for WO ' . $openLabel],
            ['open-applied', $openLabel, 'R-OPEN-APPLIED-' . $suffix, 'applied', 'Applied for WO ' . $openLabel],
            ['closed-unresolved', $completedLabel, 'R-CLOSED-UNRES-' . $suffix, 'unresolved', 'No process for WO ' . $completedLabel],
            ['closed-applied', $completedLabel, 'R-CLOSED-APPLIED-' . $suffix, 'applied', 'Applied for WO ' . $completedLabel],
        ] as $offset => [$key, $wo, $ro, $status, $message]) {
            QuantumRoLine::query()->create([
                'source_uid' => 'completed-filter-' . $key . '-' . $suffix,
                'ro_number' => $ro,
                'wo_number' => $wo,
                'bom_ref' => $status === 'unresolved' ? 'BAD' : 'CP',
                'apply_status' => $status,
                'apply_message' => $message,
                'source_hash' => hash('sha256', 'completed-filter-' . $key . '-' . $suffix),
                'last_seen_at' => Carbon::parse('2038-01-10 00:00:00')->addMinutes($offset),
            ]);
        }

        $page = $this->actingAs($admin)->get(route('vendor-tracking.index'));
        $page->assertOk();
        $pageHtml = (string) $page->getContent();
        $mainLink = 'href="' . route('mains.show', ['workorder' => $openWorkorder->id]) . '"';
        $this->assertStringContainsString($mainLink, $pageHtml);

        $this->assertStringContainsString('R-OPEN-UNRES-' . $suffix, $pageHtml);
        $this->assertStringContainsString('R-OPEN-APPLIED-' . $suffix, $pageHtml);
        $this->assertStringNotContainsString('R-CLOSED-UNRES-' . $suffix, $pageHtml);
        $this->assertStringNotContainsString('R-CLOSED-APPLIED-' . $suffix, $pageHtml);

        $recent = $this->actingAs($admin)->getJson(route('vendor-tracking.quantum-lines.recent'));
        $recent->assertOk();
        $recentHtml = (string) $recent->json('html');
        $this->assertStringContainsString($mainLink, $recentHtml);
        $this->assertStringContainsString('R-OPEN-UNRES-' . $suffix, $recentHtml);
        $this->assertStringContainsString('R-OPEN-APPLIED-' . $suffix, $recentHtml);
        $this->assertStringNotContainsString('R-CLOSED-UNRES-' . $suffix, $recentHtml);
        $this->assertStringNotContainsString('R-CLOSED-APPLIED-' . $suffix, $recentHtml);

        $closedSearch = $this->actingAs($admin)->getJson(route('vendor-tracking.quantum-lines.find-workorder', [
            'workorder' => $completedWorkorder->number,
        ]));
        $closedSearch
            ->assertOk()
            ->assertJsonPath('found', false)
            ->assertJsonPath('total', 0)
            ->assertJsonPath('unparsed_total', 0);

        $openSearch = $this->actingAs($admin)->getJson(route('vendor-tracking.quantum-lines.find-workorder', [
            'workorder' => $openWorkorder->number,
        ]));
        $openSearch
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('total', 2)
            ->assertJsonPath('unparsed_total', 1);
        $this->assertStringContainsString($mainLink, (string) $openSearch->json('html'));
        $this->assertStringContainsString($mainLink, (string) $openSearch->json('unparsed_html'));
    }

    public function test_quantum_not_applicable_rows_do_not_show_in_unparsed_section(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $suffix = (string) random_int(100000, 999999);

        QuantumRoLine::query()->create([
            'source_uid' => 'na-workorder-' . $suffix,
            'ro_number' => 'R-NA-' . $suffix,
            'wo_number' => 'W999999',
            'bom_ref' => 'CP',
            'apply_status' => 'N/A',
            'apply_message' => 'Workorder not found: W999999',
            'source_hash' => str_repeat('d', 64),
            'applied_source_hash' => str_repeat('d', 64),
            'last_seen_at' => Carbon::parse('2026-06-01 10:00:00'),
        ]);

        QuantumRoLine::query()->create([
            'source_uid' => 'old-workorder-' . $suffix,
            'ro_number' => 'R-OLD-WO-' . $suffix,
            'wo_number' => 'W106999',
            'bom_ref' => 'CP',
            'apply_status' => 'unresolved',
            'apply_message' => 'Workorder not found: W106999',
            'source_hash' => str_repeat('f', 64),
            'applied_source_hash' => str_repeat('f', 64),
            'last_seen_at' => Carbon::parse('2026-06-01 11:00:00'),
        ]);

        QuantumRoLine::query()->create([
            'source_uid' => 'unresolved-target-' . $suffix,
            'ro_number' => 'R-UNRES-' . $suffix,
            'wo_number' => 'W107616',
            'bom_ref' => 'BAD',
            'apply_status' => 'unresolved',
            'apply_message' => 'No target process',
            'source_hash' => str_repeat('e', 64),
            'last_seen_at' => Carbon::parse('2026-06-01 09:00:00'),
        ]);

        QuantumRoLine::query()->create([
            'source_uid' => 'eco-fee-' . $suffix,
            'ro_number' => 'R-ECO-' . $suffix,
            'wo_number' => null,
            'vendor_name' => 'Brampton Processing',
            'pn' => 'ECO FEE',
            'description' => 'Environmental fee',
            'class' => 'DETAIL_PROCESS',
            'apply_status' => 'ECO FEE',
            'apply_message' => 'ECO FEE row, no avia target needed',
            'source_hash' => str_repeat('g', 64),
            'applied_source_hash' => str_repeat('g', 64),
            'last_seen_at' => Carbon::parse('2026-06-01 12:00:00'),
        ]);

        $response = $this->actingAs($admin)->get(route('vendor-tracking.index'));

        $response->assertOk();
        $html = (string) $response->getContent();
        $unparsedStart = strpos($html, 'id="quantumUnparsedRowsBody"');
        $latestStart = strpos($html, 'Latest received from Quantum');

        $this->assertNotFalse($unparsedStart);
        $this->assertNotFalse($latestStart);

        $unparsedHtml = substr($html, $unparsedStart, $latestStart - $unparsedStart);
        $latestHtml = substr($html, $latestStart);

        $this->assertStringContainsString('R-UNRES-' . $suffix, $unparsedHtml);
        $this->assertStringNotContainsString('R-NA-' . $suffix, $unparsedHtml);
        $this->assertStringNotContainsString('R-OLD-WO-' . $suffix, $unparsedHtml);
        $this->assertStringNotContainsString('R-ECO-' . $suffix, $unparsedHtml);
        $this->assertStringContainsString('R-NA-' . $suffix, $latestHtml);
        $this->assertStringContainsString('R-OLD-WO-' . $suffix, $latestHtml);
        $this->assertStringContainsString('R-ECO-' . $suffix, $latestHtml);
        $this->assertStringContainsString('ECO FEE', $latestHtml);
        $this->assertStringContainsString('WO not found', $latestHtml);
        $this->assertStringContainsString('WO not found: old', $latestHtml);
    }

    public function test_quantum_unresolved_row_can_be_dismissed_from_needs_attention(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $suffix = (string) random_int(100000, 999999);
        $sourceHash = hash('sha256', 'dismiss-' . $suffix);

        $line = QuantumRoLine::query()->create([
            'source_uid' => 'dismiss-target-' . $suffix,
            'ro_number' => 'R-DISMISS-' . $suffix,
            'wo_number' => 'W107777',
            'bom_ref' => 'BAD',
            'apply_status' => 'unresolved',
            'apply_message' => 'No target process',
            'source_hash' => $sourceHash,
            'last_seen_at' => Carbon::parse('2026-06-01 09:00:00'),
        ]);

        $response = $this->actingAs($admin)->get(route('vendor-tracking.index'));
        $response
            ->assertOk()
            ->assertDontSee('Dismiss visible')
            ->assertDontSee('dismiss-visible')
            ->assertSee('js-quantum-dismiss-row', false)
            ->assertSee('R-DISMISS-' . $suffix);

        $dismissResponse = $this->actingAs($admin)->patchJson(route('vendor-tracking.quantum-lines.dismiss', [
            'quantumRoLine' => $line->id,
        ]));

        $dismissResponse
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('dismissed', 1)
            ->assertJsonPath('dismissed_ids.0', $line->id);

        $line->refresh();

        $this->assertSame('dismissed', $line->apply_status);
        $this->assertSame($sourceHash, $line->applied_source_hash);
        $this->assertStringContainsString('Dismissed by user: No target process', (string) $line->apply_message);
        $this->assertNotNull($line->applied_at);

        $afterResponse = $this->actingAs($admin)->get(route('vendor-tracking.index'));
        $afterHtml = (string) $afterResponse->getContent();
        $unparsedStart = strpos($afterHtml, 'id="quantumUnparsedRowsBody"');
        $latestStart = strpos($afterHtml, 'Latest received from Quantum');

        $this->assertNotFalse($unparsedStart);
        $this->assertNotFalse($latestStart);
        $this->assertStringNotContainsString('R-DISMISS-' . $suffix, substr($afterHtml, $unparsedStart, $latestStart - $unparsedStart));
        $this->assertStringContainsString('R-DISMISS-' . $suffix, substr($afterHtml, $latestStart));
        $this->assertStringContainsString('dismissed', substr($afterHtml, $latestStart));
        $this->assertStringContainsString('js-quantum-restore-row', substr($afterHtml, $latestStart));

        $restoreResponse = $this->actingAs($admin)->patchJson(route('vendor-tracking.quantum-lines.restore', [
            'quantumRoLine' => $line->id,
        ]));

        $restoreResponse
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('restored', 1)
            ->assertJsonPath('restored_id', $line->id)
            ->assertJsonPath('line.status', 'pending');

        $line->refresh();

        $this->assertSame('pending', $line->apply_status);
        $this->assertNull($line->applied_source_hash);
        $this->assertNull($line->applied_at);
    }

    public function test_applied_quantum_row_can_be_queued_for_reapply_from_recent_table(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $suffix = (string) random_int(100000, 999999);
        $sourceHash = hash('sha256', 'reapply-' . $suffix);

        $line = QuantumRoLine::query()->create([
            'source_uid' => 'reapply-target-' . $suffix,
            'ro_number' => 'R-REAPPLY-' . $suffix,
            'wo_number' => 'W107789',
            'pn' => '2821-0222',
            'bom_ref' => 'T1',
            'apply_status' => 'applied',
            'apply_message' => 'Applied to tdr_processes:2773 (10 traveler rows)',
            'source_hash' => $sourceHash,
            'applied_source_hash' => $sourceHash,
            'applied_target_table' => 'tdr_processes',
            'applied_target_id' => 2773,
            'applied_targets' => [[
                'table' => 'tdr_processes',
                'id' => 2773,
                'values' => ['repair_order' => 'R-REAPPLY-' . $suffix],
            ]],
            'applied_at' => now(),
            'last_seen_at' => now(),
        ]);

        $page = $this->actingAs($admin)->get(route('vendor-tracking.index'));
        $page
            ->assertOk()
            ->assertSee('R-REAPPLY-' . $suffix)
            ->assertSee('data-quantum-action="reapply"', false)
            ->assertSee('Reapply');

        $response = $this->actingAs($admin)->patchJson(route('vendor-tracking.quantum-lines.restore', [
            'quantumRoLine' => $line->id,
        ]));

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('restored', 1)
            ->assertJsonPath('line.status', 'pending')
            ->assertJsonPath('line.action', 'reapply');

        $line->refresh();

        $this->assertSame('pending', $line->apply_status);
        $this->assertNull($line->applied_source_hash);
        $this->assertNull($line->applied_target_table);
        $this->assertNull($line->applied_target_id);
        $this->assertSame(2773, data_get($line->applied_targets, '0.id'));
        $this->assertNull($line->applied_at);
        $this->assertStringContainsString('Reapply requested by', (string) $line->apply_message);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'quantum_ro_line',
            'event' => 'reapply_requested',
            'subject_type' => QuantumRoLine::class,
            'subject_id' => $line->id,
            'causer_id' => $admin->id,
        ]);
    }

    private function createVendorTrackingTdrProcess($workorder, Vendor $vendor, string $repairOrder): TdrProcess
    {
        $processName = ProcessName::query()->create([
            'name' => 'Vendor Tracking Process ' . uniqid(),
            'process_sheet_name' => 'VT',
            'form_number' => 'VT',
        ]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'VT-PN-' . uniqid(),
            'name' => 'Vendor Tracking Component',
            'ipl_num' => '1-1',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'VT-SN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        return TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'repair_order' => $repairOrder,
            'vendor_id' => $vendor->id,
            'date_start' => now()->toDateString(),
        ]);
    }

    public function test_vendor_tracking_excludes_completed_workorders_from_table_search_and_total(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $vendor = Vendor::query()->create(['name' => 'Open WO Vendor ' . uniqid()]);
        $openWorkorder = $this->createWorkorder(['user_id' => $admin->id]);
        $completedWorkorder = $this->createWorkorder(['user_id' => $admin->id]);
        $completedWorkorder->forceFill(['done_at' => '2026-07-01'])->save();

        $totalBefore = $this->vendorTrackingTotalRowsCount();

        $this->createVendorTrackingTdrProcess($openWorkorder, $vendor, 'OPEN-WO-RO');
        $this->createVendorTrackingTdrProcess($completedWorkorder, $vendor, 'COMPLETED-WO-RO');

        $stdProcessName = ProcessName::query()->create([
            'name' => 'Completed WO STD ' . uniqid(),
            'process_sheet_name' => 'VT',
            'form_number' => 'VT',
        ]);
        WorkorderStdProcess::query()->create([
            'workorder_id' => $completedWorkorder->id,
            'std_type' => 'ndt',
            'process_name_id' => $stdProcessName->id,
            'repair_order' => 'COMPLETED-STD-RO',
            'vendor_id' => $vendor->id,
            'date_start' => '2026-06-20',
        ]);

        $bushingProcessName = ProcessName::query()->create([
            'name' => 'Completed WO Bushing ' . uniqid(),
            'process_sheet_name' => 'VT',
            'form_number' => 'VT',
        ]);
        $bushingProcess = Process::query()->create([
            'process_names_id' => $bushingProcessName->id,
            'process' => 'Completed WO Bushing',
        ]);
        $bushingComponent = Component::query()->create([
            'manual_id' => $completedWorkorder->unit->manual_id,
            'part_number' => 'COMPLETED-BUSH-PN-' . uniqid(),
            'name' => 'Completed WO Bushing Component',
            'ipl_num' => '9-9',
            'eff_code' => 'ALL',
        ]);
        $woBushing = WoBushing::query()->create(['workorder_id' => $completedWorkorder->id]);
        $woBushingLine = WoBushingLine::query()->create([
            'wo_bushing_id' => $woBushing->id,
            'workorder_id' => $completedWorkorder->id,
            'component_id' => $bushingComponent->id,
            'qty' => 1,
            'qty_remaining' => 1,
            'group_key' => 'completed-vendor-tracking',
            'sort_order' => 1,
        ]);
        WoBushingProcess::query()->create([
            'wo_bushing_line_id' => $woBushingLine->id,
            'process_id' => $bushingProcess->id,
            'qty' => 1,
            'repair_order' => 'COMPLETED-BUSH-PROCESS-RO',
            'vendor_id' => $vendor->id,
            'date_start' => '2026-06-21',
        ]);
        WoBushingBatch::query()->create([
            'workorder_id' => $completedWorkorder->id,
            'process_id' => $bushingProcess->id,
            'process_column_key' => 'completed-vendor-tracking',
            'repair_order' => 'COMPLETED-BUSH-BATCH-RO',
            'vendor_id' => $vendor->id,
            'date_start' => '2026-06-22',
        ]);

        $this->assertSame($totalBefore + 1, $this->vendorTrackingTotalRowsCount());

        $this->actingAs($admin)
            ->get(route('vendor-tracking.index', [
                'vendor_id' => $vendor->id,
                'include_vendor_null' => 0,
                'sources' => ['part', 'std', 'bushing'],
            ]))
            ->assertOk()
            ->assertSee('OPEN-WO-RO')
            ->assertDontSee('COMPLETED-WO-RO')
            ->assertDontSee('COMPLETED-STD-RO')
            ->assertDontSee('COMPLETED-BUSH-PROCESS-RO')
            ->assertDontSee('COMPLETED-BUSH-BATCH-RO');

        $this->actingAs($admin)
            ->get(route('vendor-tracking.index', [
                'vendor_id' => $vendor->id,
                'include_vendor_null' => 0,
                'sources' => ['part', 'std', 'bushing'],
                'workorder' => (string) $completedWorkorder->number,
            ]))
            ->assertOk()
            ->assertSee('Workorder W' . $completedWorkorder->number . ' is already completed')
            ->assertSee('01/Jul/2026')
            ->assertDontSee('OPEN-WO-RO')
            ->assertDontSee('COMPLETED-WO-RO')
            ->assertDontSee('COMPLETED-STD-RO')
            ->assertDontSee('COMPLETED-BUSH-PROCESS-RO')
            ->assertDontSee('COMPLETED-BUSH-BATCH-RO');
    }

    public function test_vendor_tracking_can_sort_by_last_changed_rows(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $vendor = Vendor::query()->create(['name' => 'Changed Sort Vendor ' . uniqid()]);

        $older = $this->createVendorTrackingTdrProcess(
            $this->createWorkorder(['user_id' => $admin->id]),
            $vendor,
            'OLDER-CHANGE-RO'
        );
        $newer = $this->createVendorTrackingTdrProcess(
            $this->createWorkorder(['user_id' => $admin->id]),
            $vendor,
            'NEWER-CHANGE-RO'
        );

        $older->timestamps = false;
        $older->forceFill(['updated_at' => Carbon::parse('2026-05-01 09:00:00')])->saveQuietly();
        $newer->timestamps = false;
        $newer->forceFill(['updated_at' => Carbon::parse('2026-06-01 11:30:00')])->saveQuietly();

        $this->actingAs($admin)
            ->get(route('vendor-tracking.index', [
                'sort' => 'changed_at',
                'direction' => 'desc',
                'sort_user' => 1,
            ]))
            ->assertOk()
            ->assertSee('Changed')
            ->assertSeeInOrder([
                'NEWER-CHANGE-RO',
                'OLDER-CHANGE-RO',
            ]);
    }

    public function test_admin_can_assign_vendor_to_tdr_process_and_view_tracking(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $vendor = Vendor::query()->create(['name' => 'QA Vendor ' . uniqid()]);
        $processName = ProcessName::query()->create([
            'name' => 'QA Outside Process ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'QA-PN-' . uniqid(),
            'name' => 'QA Component',
            'ipl_num' => '1-1',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'QA-SN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $tdrProcess = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'repair_order' => 'RO-123',
            'date_start' => '2026-05-25',
            'date_finish' => '2026-05-26',
        ]);

        $this->actingAs($admin)
            ->patch(route('tdrprocesses.updateRepairOrder', $tdrProcess), [
                'vendor_id' => $vendor->id,
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'vendor_id' => $vendor->id]);

        $this->assertDatabaseHas('tdr_processes', [
            'id' => $tdrProcess->id,
            'vendor_id' => $vendor->id,
            'repair_order' => 'RO-123',
        ]);

        $this->actingAs($admin)
            ->get(route('vendor-tracking.index'))
            ->assertOk()
            ->assertSee('Vendor Tracking')
            ->assertSee($vendor->name)
            ->assertSee('RO-123');

        $response = $this->actingAs($admin)->get(route('mains.show', $workorder));

        $response
            ->assertOk()
            ->assertSee('RO')
            ->assertSee('RO-123')
            ->assertSee('25/May/2026')
            ->assertSee('26/May/2026')
            ->assertDontSee('Sent (edit)')
            ->assertDontSee('Returned (edit)')
            ->assertDontSee(route('tdrprocesses.updateDate', $tdrProcess), false);
    }

    public function test_vendor_tracking_shows_ro_and_sent_returned_dates_readonly(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $vendor = Vendor::query()->create(['name' => 'Readonly Vendor ' . uniqid()]);
        $processName = ProcessName::query()->create([
            'name' => 'Readonly Vendor Process ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'VT-RO-READONLY-' . uniqid(),
            'name' => 'Readonly Component',
            'ipl_num' => '2-1',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'VT-RO-SN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $tdrProcess = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'vendor_id' => $vendor->id,
            'repair_order' => 'RO-READ',
            'date_start' => '2026-05-25',
            'date_finish' => '2026-05-26',
            'date_promise' => '2026-05-30',
        ]);

        $response = $this->actingAs($admin)->get(route('vendor-tracking.index', [
            'repair_order' => 'RO-READ',
        ]));

        $response
            ->assertOk()
            ->assertSee('RO-READ')
            ->assertSee('25/May/2026')
            ->assertSee('26/May/2026')
            ->assertSee('data-repair-order="RO-READ"', false)
            ->assertSee('js-vendor-tracking-ro-filter', false)
            ->assertSee('name="date_promise"', false)
            ->assertSee(route('tdrprocesses.updateDate', $tdrProcess), false)
            ->assertDontSee('Sent (edit)')
            ->assertDontSee('Returned (edit)')
            ->assertDontSee('js-vendor-tracking-repair-order', false)
            ->assertDontSee('name="date_start"', false)
            ->assertDontSee('name="date_finish"', false);
    }

    public function test_main_process_windows_show_ro_and_readonly_quantum_dates(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder([
            'user_id' => $admin->id,
            'instruction_id' => $this->createOverhaulInstruction()->id,
        ]);
        GeneralTask::query()->create([
            'name' => 'QA Main Task',
            'sort_order' => 1,
            'has_start_date' => true,
        ]);

        $stdProcessName = ProcessName::query()->create([
            'name' => 'STD NDT List',
            'process_sheet_name' => 'NDT',
            'form_number' => 'NDT',
        ]);
        $stdProcess = WorkorderStdProcess::query()->create([
            'workorder_id' => $workorder->id,
            'std_type' => 'ndt',
            'process_name_id' => $stdProcessName->id,
            'repair_order' => 'STD-RO-777',
            'date_start' => '2026-05-10',
            'date_finish' => '2026-05-11',
        ]);

        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'MAIN-PN-' . uniqid(),
            'name' => 'Main Component',
            'ipl_num' => '1-1',
            'eff_code' => 'ALL',
        ]);
        $partProcessName = ProcessName::query()->create([
            'name' => 'Main Part Process ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'MAIN-SN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $tdrProcess = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $partProcessName->id,
            'repair_order' => 'PART-RO-888',
            'date_start' => '2026-05-12',
            'date_finish' => '2026-05-13',
        ]);

        $bushingProcessName = ProcessName::query()->create([
            'name' => 'Machining',
            'process_sheet_name' => 'MACH',
            'form_number' => 'MACH',
        ]);
        $bushingProcess = Process::query()->create([
            'process_names_id' => $bushingProcessName->id,
            'process' => 'Machining',
        ]);
        $woBushing = WoBushing::query()->create([
            'workorder_id' => $workorder->id,
        ]);
        $woBushingLine = WoBushingLine::query()->create([
            'wo_bushing_id' => $woBushing->id,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'qty' => 1,
            'qty_remaining' => 0,
            'group_key' => 'qa',
            'sort_order' => 1,
        ]);
        $looseBushingLine = WoBushingLine::query()->create([
            'wo_bushing_id' => $woBushing->id,
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'qty' => 1,
            'qty_remaining' => 0,
            'group_key' => 'qa-loose',
            'sort_order' => 2,
        ]);
        $woBushingBatch = WoBushingBatch::query()->create([
            'workorder_id' => $workorder->id,
            'process_id' => $bushingProcess->id,
            'process_column_key' => 'machining',
            'repair_order' => 'BUSH-BATCH-RO-999',
            'date_start' => '2026-05-14',
            'date_finish' => '2026-05-15',
        ]);
        $woBushingProcess = WoBushingProcess::query()->create([
            'wo_bushing_line_id' => $woBushingLine->id,
            'process_id' => $bushingProcess->id,
            'batch_id' => $woBushingBatch->id,
            'qty' => 1,
        ]);
        $looseWoBushingProcess = WoBushingProcess::query()->create([
            'wo_bushing_line_id' => $looseBushingLine->id,
            'process_id' => $bushingProcess->id,
            'qty' => 1,
            'repair_order' => 'BUSH-LOOSE-RO-999',
            'date_start' => '2026-05-16',
            'date_finish' => '2026-05-17',
        ]);

        $response = $this->actingAs($admin)->get(route('mains.show', $workorder));

        $response
            ->assertOk()
            ->assertSee('RO')
            ->assertSee('STD-RO-777')
            ->assertSee('PART-RO-888')
            ->assertSee('BUSH-BATCH-RO-999')
            ->assertDontSee('BUSH-LOOSE-RO-999')
            ->assertSee('10/May/2026')
            ->assertSee('11/May/2026')
            ->assertSee('12/May/2026')
            ->assertSee('13/May/2026')
            ->assertSee('14/May/2026')
            ->assertSee('15/May/2026')
            ->assertDontSee('16/May/2026')
            ->assertDontSee('17/May/2026')
            ->assertDontSee('Sent (edit)')
            ->assertDontSee('Returned (edit)')
            ->assertDontSee(route('workorder_std_processes.updateDate', $stdProcess), false)
            ->assertDontSee(route('tdrprocesses.updateDate', $tdrProcess), false)
            ->assertDontSee(route('wo_bushing_processes.updateDate', $woBushingProcess), false)
            ->assertDontSee(route('wo_bushing_processes.updateDate', $looseWoBushingProcess), false);
    }

    public function test_mains_show_renders_date_edit_forms_for_manual_date_editable_process_names(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $manager = $this->createUserWithRole('Manager');
        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder([
            'user_id' => $admin->id,
            'instruction_id' => $this->createOverhaulInstruction()->id,
        ]);

        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'MAIN-EDIT-' . uniqid(),
            'name' => 'Editable Main Component',
            'ipl_num' => '7-1',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'MAIN-EDIT-SN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $machiningEcName = ProcessName::query()->firstOrCreate(
            ['name' => 'Machining (EC)'],
            [
                'process_sheet_name' => 'MACHINING',
                'form_number' => '018',
                'show_in_process_picker' => true,
            ]
        );
        $quarantineName = ProcessName::query()->firstOrCreate(
            ['name' => 'Quarantine'],
            [
                'process_sheet_name' => 'QUARANTINE',
                'form_number' => 'QTN',
                'show_in_process_picker' => true,
            ]
        );
        $ecName = ProcessName::query()->firstOrCreate(
            ['name' => 'EC'],
            [
                'process_sheet_name' => 'EC',
                'form_number' => 'EC',
                'show_in_process_picker' => true,
            ]
        );
        $regularName = ProcessName::query()->create([
            'name' => 'Readonly Main Process ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $editableTdrProcess = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $machiningEcName->id,
            'sort_order' => 1,
            'date_start' => '2026-05-25',
        ]);
        $quarantineTdrProcess = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $quarantineName->id,
            'sort_order' => 2,
            'date_start' => '2026-05-25',
        ]);
        $machiningAtName = ProcessName::query()->firstOrCreate(
            ['name' => 'Machining (AT)'],
            ['process_sheet_name' => 'MACHINING', 'form_number' => '018']
        );
        $machiningAtProcess = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $machiningAtName->id,
        ]);
        $ecTdrProcess = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $ecName->id,
            'sort_order' => 3,
            'date_start' => '2026-05-25',
        ]);
        $entry = EcRegisterEntry::create(['workorder_id' => $workorder->id, 'tdr_process_id' => $ecTdrProcess->id,
            'description' => 'Legacy EC part', 'approval_number' => 'REGISTER-APPROVAL',
            'sent_on' => '2026-05-21', 'issue_date' => '2026-05-29']);
        $readonlyTdrProcess = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $regularName->id,
            'sort_order' => 4,
            'date_start' => '2026-05-26',
        ]);
        $stdPaintName = ProcessName::query()->firstOrCreate(
            ['name' => 'STD Paint List'],
            [
                'process_sheet_name' => 'STD',
                'form_number' => 'PAINT',
                'show_in_process_picker' => false,
            ]
        );
        $stdPaint = WorkorderStdProcess::query()->updateOrCreate(
            [
                'workorder_id' => $workorder->id,
                'process_name_id' => $stdPaintName->id,
            ],
            [
                'std_type' => 'paint',
                'date_start' => '2026-05-27',
            ]
        );

        $response = $this->actingAs($technician)->get(route('mains.show', $workorder));

        $response
            ->assertOk()
            ->assertSee(route('tdrprocesses.updateDate', $editableTdrProcess), false)
            ->assertSee(route('tdrprocesses.updateDate', $quarantineTdrProcess), false)
            ->assertSee(route('tdrprocesses.updateDate', $machiningAtProcess), false)
            ->assertSee(route('workorder_std_processes.updateDate', $stdPaint), false)
            ->assertDontSee(route('tdrprocesses.updateDate', $ecTdrProcess), false)
            ->assertDontSee(route('tdrprocesses.updateDate', $readonlyTdrProcess), false);

        $managerResponse = $this->actingAs($manager)
            ->withSession(['auth.version' => (int) $manager->auth_version, 'password_hash_web' => $manager->getAuthPassword()])
            ->get(route('mains.show', $workorder));

        $managerResponse
            ->assertOk()
            ->assertDontSee(route('tdrprocesses.updateDate', $ecTdrProcess), false)
            ->assertSee('REGISTER-APPROVAL')
            ->assertSee('21/May/2026')
            ->assertSee('29/May/2026');

        $entry->update(['issue_date' => '2026-05-30']);
        $this->get(route('mains.show', $workorder))->assertOk()
            ->assertSee('30/May/2026')->assertDontSee('29/May/2026');
    }

    public function test_vendor_tracking_groups_tdr_traveler_processes(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $vendor = Vendor::query()->create(['name' => 'Traveler Vendor ' . uniqid()]);
        $firstProcessName = ProcessName::query()->create([
            'name' => 'Traveler Process A ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $secondProcessName = ProcessName::query()->create([
            'name' => 'Traveler Process B ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'TR-PN-' . uniqid(),
            'name' => 'Traveler Component',
            'ipl_num' => '2-1',
            'eff_code' => 'ALL',
        ]);
        $firstCatalogProcess = Process::query()->create([
            'process_names_id' => $firstProcessName->id,
            'process' => 'Traveler Catalog A ' . uniqid(),
        ]);
        $secondCatalogProcess = Process::query()->create([
            'process_names_id' => $secondProcessName->id,
            'process' => 'Traveler Catalog B ' . uniqid(),
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'TR-SN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $first = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $firstProcessName->id,
            'repair_order' => 'TR-OLD',
            'vendor_id' => $vendor->id,
            'date_start' => now()->toDateString(),
            'in_traveler' => true,
            'processes' => [$firstCatalogProcess->id],
        ]);
        $second = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $secondProcessName->id,
            'repair_order' => 'TR-OLD',
            'vendor_id' => $vendor->id,
            'date_start' => null,
            'in_traveler' => true,
            'processes' => [$secondCatalogProcess->id],
        ]);
        $outsideTravelerProcessName = ProcessName::query()->create([
            'name' => 'Traveler Same Detail Outside ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $outsideTravelerProcessName->id,
            'repair_order' => 'TR-OUTSIDE',
            'vendor_id' => $vendor->id,
            'date_start' => now()->toDateString(),
            'in_traveler' => false,
        ]);

        $this->actingAs($admin)
            ->get(route('vendor-tracking.index'))
            ->assertOk()
            ->assertSee('Traveler (2)')
            ->assertSee($firstProcessName->name)
            ->assertSee($secondProcessName->name)
            ->assertSee($component->part_number)
            ->assertSee('TR-OUTSIDE')
            ->assertSee($outsideTravelerProcessName->name);

        $this->actingAs($admin)
            ->patch(route('vendor-tracking.row.update'), [
                'source_key' => 'tdr_traveler',
                'id' => $tdr->id,
                'vendor_id' => $vendor->id,
                'repair_order' => 'TR-NEW',
            ])
            ->assertOk()
            ->assertJson(['ok' => true, 'repair_order' => 'TR-OLD']);

        $this->assertDatabaseHas('tdr_processes', [
            'id' => $first->id,
            'repair_order' => 'TR-OLD',
            'vendor_id' => $vendor->id,
        ]);
        $this->assertDatabaseHas('tdr_processes', [
            'id' => $second->id,
            'repair_order' => 'TR-OLD',
            'vendor_id' => $vendor->id,
        ]);
    }

    public function test_vendor_tracking_total_count_matches_displayed_traveler_groups(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $vendor = Vendor::query()->create(['name' => 'Traveler Count Vendor ' . uniqid()]);
        $firstProcessName = ProcessName::query()->create([
            'name' => 'Traveler Count A ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $secondProcessName = ProcessName::query()->create([
            'name' => 'Traveler Count B ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'TR-COUNT-' . uniqid(),
            'name' => 'Traveler Count Component',
            'ipl_num' => '7-1',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'TR-COUNT-SN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $totalBeforeTravelerRows = $this->vendorTrackingTotalRowsCount();

        foreach ([$firstProcessName, $secondProcessName] as $processName) {
            TdrProcess::query()->create([
                'tdrs_id' => $tdr->id,
                'process_names_id' => $processName->id,
                'repair_order' => 'TR-COUNT',
                'vendor_id' => $vendor->id,
                'date_start' => now()->toDateString(),
                'in_traveler' => true,
                'traveler_group' => 1,
            ]);
        }

        $this->assertSame($totalBeforeTravelerRows + 1, $this->vendorTrackingTotalRowsCount());

        $response = $this->actingAs($admin)->get(route('vendor-tracking.index', [
            'vendor_id' => $vendor->id,
            'include_vendor_null' => 0,
            'sources' => ['part'],
        ]));

        $response->assertOk();
        $response->assertSee('Selected: &nbsp; <span class="vendor-tracking-count-number">1</span>', false);
        $response->assertSee('Traveler (2)');
    }

    private function vendorTrackingTotalRowsCount(): int
    {
        $controller = app(\App\Http\Controllers\Admin\VendorTrackingController::class);
        $method = new \ReflectionMethod($controller, 'totalRowsCount');
        $method->setAccessible(true);

        return (int) $method->invoke($controller);
    }

    public function test_vendor_tracking_traveler_group_one_update_does_not_touch_null_groups_from_other_tdrs(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $vendor = Vendor::query()->create(['name' => 'Traveler Scoped Vendor ' . uniqid()]);
        $otherVendor = Vendor::query()->create(['name' => 'Traveler Other Vendor ' . uniqid()]);
        $processName = ProcessName::query()->create([
            'name' => 'Traveler Scoped Process ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'TR-SCOPED-' . uniqid(),
            'name' => 'Traveler Scoped Component',
            'ipl_num' => '2-1',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'TR-SCOPED-SN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $otherTdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'TR-OTHER-SN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $target = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'repair_order' => 'TR-OLD',
            'in_traveler' => true,
            'traveler_group' => 1,
        ]);
        $other = TdrProcess::query()->create([
            'tdrs_id' => $otherTdr->id,
            'process_names_id' => $processName->id,
            'repair_order' => 'TR-OTHER',
            'vendor_id' => $otherVendor->id,
            'in_traveler' => true,
            'traveler_group' => null,
        ]);

        $this->actingAs($admin)
            ->patch(route('vendor-tracking.row.update'), [
                'source_key' => 'tdr_traveler',
                'id' => $tdr->id,
                'traveler_group' => 1,
                'vendor_id' => $vendor->id,
                'repair_order' => 'TR-NEW',
            ])
            ->assertOk()
            ->assertJson(['ok' => true, 'repair_order' => 'TR-OLD']);

        $this->assertDatabaseHas('tdr_processes', [
            'id' => $target->id,
            'repair_order' => 'TR-OLD',
            'vendor_id' => $vendor->id,
        ]);
        $this->assertDatabaseHas('tdr_processes', [
            'id' => $other->id,
            'repair_order' => 'TR-OTHER',
            'vendor_id' => $otherVendor->id,
        ]);
    }

    public function test_mains_show_interleaves_traveler_groups_by_parent_process_order(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $vendor = Vendor::query()->create(['name' => 'Traveler Order Vendor ' . uniqid()]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'TR-ORDER-' . uniqid(),
            'name' => 'Traveler Order Component',
            'ipl_num' => '2-2',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'TR-ORDER-SN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);

        $names = collect([
            'QA First Single',
            'QA Second Single',
            'QA Traveler One A',
            'QA Traveler One B',
            'QA Traveler Two A',
            'QA Traveler Two B',
            'QA Last Single',
        ])->mapWithKeys(function (string $name) {
            $processName = ProcessName::query()->create([
                'name' => $name . ' ' . uniqid(),
                'process_sheet_name' => 'QA',
                'form_number' => 'QA',
            ]);

            return [$name => $processName];
        });

        $makeProcess = function (string $name, int $sortOrder, bool $inTraveler = false, ?int $travelerGroup = null) use ($tdr, $names, $vendor): void {
            TdrProcess::query()->create([
                'tdrs_id' => $tdr->id,
                'process_names_id' => $names[$name]->id,
                'sort_order' => $sortOrder,
                'in_traveler' => $inTraveler,
                'traveler_group' => $travelerGroup,
                'vendor_id' => $vendor->id,
                'date_start' => '2026-04-10',
            ]);
        };

        $makeProcess('QA First Single', 1);
        $makeProcess('QA Second Single', 2);
        $makeProcess('QA Traveler One A', 3, true, 1);
        $makeProcess('QA Traveler One B', 4, true, 1);
        $makeProcess('QA Traveler Two A', 5, true, 2);
        $makeProcess('QA Traveler Two B', 6, true, 2);
        $makeProcess('QA Last Single', 7);

        $mainResponse = $this->actingAs($admin)
            ->get(route('mains.show', $workorder));

        $mainResponse
            ->assertOk()
            ->assertSeeInOrder([
                $names['QA First Single']->name,
                $names['QA Second Single']->name,
                'Traveler 1',
                $names['QA Traveler One A']->name,
                $names['QA Traveler One B']->name,
                'Traveler 2',
                $names['QA Traveler Two A']->name,
                $names['QA Traveler Two B']->name,
                $names['QA Last Single']->name,
            ])
            ->assertSee('data-main-traveler-toggle="main-traveler-' . $tdr->id . '-1"', false)
            ->assertSee('data-main-traveler-details="main-traveler-' . $tdr->id . '-1"', false)
            ->assertSee('aria-expanded="false"', false);

        $this->actingAs($admin)
            ->get(route('vendor-tracking.index', [
                'workorder' => $workorder->number,
                'part_number' => $component->part_number,
                'sources' => ['part'],
                'sort' => 'wo',
                'direction' => 'desc',
                'sort_user' => 1,
            ]))
            ->assertOk()
            ->assertSeeInOrder([
                $names['QA First Single']->name,
                $names['QA Second Single']->name,
                'Traveler (2)',
                'Traveler 2 (2)',
                $names['QA Last Single']->name,
            ]);

        $this->actingAs($admin)
            ->get(route('vendor-tracking.index', [
                'workorder' => $workorder->number,
                'part_number' => $component->part_number,
                'sources' => ['part'],
                'sort' => 'process',
                'direction' => 'asc',
                'sort_user' => 1,
            ]))
            ->assertOk()
            ->assertSeeInOrder([
                $names['QA First Single']->name,
                $names['QA Last Single']->name,
                $names['QA Second Single']->name,
                'Traveler (2)',
                'Traveler 2 (2)',
            ]);
    }

    public function test_traveler_group_requires_confirmation_and_clears_conflicting_dates_and_ro(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $vendor = Vendor::query()->create(['name' => 'Traveler Cleanup Vendor ' . uniqid()]);
        $otherVendor = Vendor::query()->create(['name' => 'Traveler Cleanup Other Vendor ' . uniqid()]);
        $firstProcessName = ProcessName::query()->create([
            'name' => 'Traveler Cleanup A ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $secondProcessName = ProcessName::query()->create([
            'name' => 'Traveler Cleanup B ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'TR-CLEAN-' . uniqid(),
            'name' => 'Traveler Cleanup Component',
            'ipl_num' => '3-1',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'TR-CLEAN-SN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $first = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $firstProcessName->id,
            'repair_order' => 'RO-A',
            'vendor_id' => $vendor->id,
            'date_start' => '2026-04-01',
            'date_finish' => null,
            'date_promise' => '2026-04-05',
        ]);
        $second = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $secondProcessName->id,
            'repair_order' => 'RO-B',
            'vendor_id' => $otherVendor->id,
            'date_start' => '2026-04-02',
            'date_finish' => null,
            'date_promise' => '2026-04-06',
        ]);

        $this->actingAs($admin)
            ->postJson(route('tdr-processes.traveler-group', ['tdrId' => $tdr->id]), [
                'process_ids' => [$first->id, $second->id],
            ])
            ->assertStatus(409)
            ->assertJson(['success' => false, 'requires_confirmation' => true]);

        $this->assertDatabaseHas('tdr_processes', [
            'id' => $first->id,
            'in_traveler' => false,
            'repair_order' => 'RO-A',
            'date_start' => '2026-04-01',
        ]);

        $this->actingAs($admin)
            ->postJson(route('tdr-processes.traveler-group', ['tdrId' => $tdr->id]), [
                'process_ids' => [$first->id, $second->id],
                'clear_conflicting_values' => true,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        foreach ([$first, $second] as $process) {
            $this->assertDatabaseHas('tdr_processes', [
                'id' => $process->id,
                'in_traveler' => true,
                'vendor_id' => null,
                'repair_order' => null,
                'date_start' => null,
                'date_finish' => null,
                'date_promise' => null,
            ]);
        }

        $createdActivity = DB::table('activity_log')
            ->where('log_name', 'tdr_traveler')
            ->where('event', 'traveler_created')
            ->where('subject_type', Tdr::class)
            ->where('subject_id', $tdr->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($createdActivity);
        $this->assertSame($admin->id, (int) $createdActivity->causer_id);
        $createdProperties = json_decode((string) $createdActivity->properties, true);
        $this->assertSame($workorder->number, $createdProperties['workorder_number']);
        $this->assertSame(1, $createdProperties['traveler_group']);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $createdProperties['process_ids']);
        $this->assertEqualsCanonicalizing(
            ['vendor_id', 'repair_order', 'date_start', 'date_finish', 'date_promise'],
            $createdProperties['cleared_fields']
        );
    }

    public function test_traveler_ungroup_clears_group_sent_dates(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $processName = ProcessName::query()->create([
            'name' => 'Traveler Ungroup A ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $otherProcessName = ProcessName::query()->create([
            'name' => 'Traveler Ungroup B ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'TR-UNGROUP-' . uniqid(),
            'name' => 'Traveler Ungroup Component',
            'ipl_num' => '5-1',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'TR-UNGROUP-SN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $first = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'in_traveler' => true,
            'traveler_group' => 2,
            'date_start' => '2026-04-10',
        ]);
        $second = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $otherProcessName->id,
            'in_traveler' => true,
            'traveler_group' => 2,
            'date_start' => '2026-04-10',
        ]);

        $this->actingAs($admin)
            ->postJson(route('tdr-processes.traveler-ungroup', ['tdrId' => $tdr->id]), [
                'traveler_group' => 2,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        foreach ([$first, $second] as $process) {
            $this->assertDatabaseHas('tdr_processes', [
                'id' => $process->id,
                'in_traveler' => false,
                'traveler_group' => null,
                'date_start' => null,
            ]);
        }

        $ungroupedActivity = DB::table('activity_log')
            ->where('log_name', 'tdr_traveler')
            ->where('event', 'traveler_ungrouped')
            ->where('subject_type', Tdr::class)
            ->where('subject_id', $tdr->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($ungroupedActivity);
        $this->assertSame($admin->id, (int) $ungroupedActivity->causer_id);
        $ungroupedProperties = json_decode((string) $ungroupedActivity->properties, true);
        $this->assertSame($workorder->number, $ungroupedProperties['workorder_number']);
        $this->assertSame([2], $ungroupedProperties['traveler_groups']);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $ungroupedProperties['process_ids']);
    }

    public function test_technician_and_team_leader_cannot_ungroup_traveler_with_assigned_ro(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $technician = $this->createUserWithRole('Technician');
        $teamLeader = $this->createUserWithRole('Team Leader');
        $workorder = $this->createWorkorder(['user_id' => $technician->id]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'TR-RO-LOCK-' . uniqid(),
            'name' => 'Traveler RO Lock Component',
            'ipl_num' => '5-2',
            'eff_code' => 'ALL',
        ]);
        $processName = ProcessName::query()->create([
            'name' => 'Traveler RO Lock Process ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $process = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'in_traveler' => true,
            'traveler_group' => 1,
            'repair_order' => 'R1234',
        ]);

        foreach ([$technician, $teamLeader] as $restrictedUser) {
            $this->flushSession();
            $this->actingAs($restrictedUser)
                ->postJson(route('tdr-processes.traveler-ungroup', ['tdrId' => $tdr->id]), [
                    'traveler_group' => 1,
                ])
                ->assertForbidden()
                ->assertJsonPath('success', false)
                ->assertJsonPath('message', 'A Traveler with an assigned RO can only be ungrouped by an Admin or Manager.');

            $this->assertDatabaseHas('tdr_processes', [
                'id' => $process->id,
                'in_traveler' => true,
                'traveler_group' => 1,
                'repair_order' => 'R1234',
            ]);
        }

        $this->flushSession();
        $this->actingAs($technician)
            ->get(route('tdr-processes.processesBody', ['tdrId' => $tdr->id]))
            ->assertOk()
            ->assertSee('data-traveler-ro-locked="1"', false)
            ->assertSee('disabled aria-disabled="true"', false);

        $this->flushSession();
        $this->actingAs($admin)
            ->postJson(route('tdr-processes.traveler-ungroup', ['tdrId' => $tdr->id]), [
                'traveler_group' => 1,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    public function test_technician_and_team_leader_cannot_structurally_change_any_process_with_assigned_ro(): void
    {
        $technician = $this->createUserWithRole('Technician');
        $teamLeader = $this->createUserWithRole('Team Leader');
        $manager = $this->createUserWithRole('Manager');
        $workorder = $this->createWorkorder(['user_id' => $technician->id]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'PROCESS-RO-LOCK-' . uniqid(),
            'name' => 'Process RO Lock Component',
            'ipl_num' => '5-3',
            'eff_code' => 'ALL',
        ]);
        $processName = ProcessName::query()->create([
            'name' => 'Process RO Lock ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $process = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'in_traveler' => false,
            'repair_order' => 'R2468',
        ]);

        foreach ([$technician, $teamLeader] as $restrictedUser) {
            $this->flushSession();
            $this->actingAs($restrictedUser)
                ->get(route('tdr-processes.editForm', ['id' => $process->id]))
                ->assertForbidden();

            $this->actingAs($restrictedUser)
                ->get(route('tdr-processes.edit', ['tdr_process' => $process->id]))
                ->assertForbidden();

            $this->actingAs($restrictedUser)
                ->putJson(route('tdr-processes.update', ['tdr_process' => $process->id]), [])
                ->assertForbidden()
                ->assertJsonPath('message', 'A process with an assigned RO can only be changed by an Admin or Manager.');

            $this->actingAs($restrictedUser)
                ->deleteJson(route('tdr-processes.destroy', ['tdr_process' => $process->id]), [
                    'tdrId' => $tdr->id,
                ])
                ->assertForbidden()
                ->assertJsonPath('message', 'A process with an assigned RO can only be deleted by an Admin or Manager.');

            $this->actingAs($restrictedUser)
                ->postJson(route('tdr-processes.traveler-group', ['tdrId' => $tdr->id]), [
                    'process_ids' => [$process->id],
                ])
                ->assertForbidden()
                ->assertJsonPath('message', 'A process with an assigned RO can only be grouped by an Admin or Manager.');

            $this->assertDatabaseHas('tdr_processes', [
                'id' => $process->id,
                'in_traveler' => false,
                'repair_order' => 'R2468',
            ]);
        }

        $this->flushSession();
        $this->actingAs($technician)
            ->get(route('tdr-processes.processesBody', ['tdrId' => $tdr->id]))
            ->assertOk()
            ->assertSee('data-process-ro-locked="grouping"', false)
            ->assertSee('data-process-ro-locked="edit"', false)
            ->assertSee('data-process-ro-locked="delete"', false)
            ->assertSee('data-process-ro-delete-tooltip', false)
            ->assertSee('data-bs-delay=\'{"show":500,"hide":100}\'', false)
            ->assertSee('Deletion is unavailable because this process has an assigned RO.', false)
            ->assertDontSee('class="btn btn-outline-primary btn-sm me-2 load-edit-process" data-tdr-process-id="'.$process->id.'"', false)
            ->assertDontSee('class="btn btn-outline-danger btn-sm ajax-delete-process" data-tdr-process-id="'.$process->id.'"', false);

        $this->flushSession();
        $this->actingAs($manager)
            ->get(route('tdr-processes.editForm', ['id' => $process->id]))
            ->assertOk();
    }

    public function test_technician_can_reorder_processes_with_assigned_ro(): void
    {
        $technician = $this->createUserWithRole('Technician');
        $workorder = $this->createWorkorder(['user_id' => $technician->id]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'PROCESS-RO-ORDER-' . uniqid(),
            'name' => 'Process RO Order Component',
            'ipl_num' => '5-4',
            'eff_code' => 'ALL',
        ]);
        $processName = ProcessName::query()->create([
            'name' => 'Process RO Order ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $first = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'repair_order' => 'R2468',
            'sort_order' => 1,
        ]);
        $second = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'repair_order' => 'R1357',
            'sort_order' => 2,
        ]);

        $this->actingAs($technician)
            ->postJson(route('tdr-processes.update-order'), [
                'process_ids' => [$second->id, $first->id],
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame(1, (int) $second->fresh()->sort_order);
        $this->assertSame(2, (int) $first->fresh()->sort_order);
    }

    public function test_individual_traveler_process_updates_apply_to_whole_group(): void
    {
        $admin = $this->createUserWithRole('Admin');
        $workorder = $this->createWorkorder(['user_id' => $admin->id]);
        $vendor = Vendor::query()->create(['name' => 'Traveler Shared Vendor ' . uniqid()]);
        $processName = ProcessName::query()->create([
            'name' => 'Traveler Shared A ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $otherProcessName = ProcessName::query()->create([
            'name' => 'Traveler Shared B ' . uniqid(),
            'process_sheet_name' => 'QA',
            'form_number' => 'QA',
        ]);
        $component = Component::query()->create([
            'manual_id' => $workorder->unit->manual_id,
            'part_number' => 'TR-SHARED-' . uniqid(),
            'name' => 'Traveler Shared Component',
            'ipl_num' => '4-1',
            'eff_code' => 'ALL',
        ]);
        $tdr = Tdr::query()->create([
            'workorder_id' => $workorder->id,
            'component_id' => $component->id,
            'serial_number' => 'TR-SHARED-SN',
            'assy_serial_number' => '',
            'qty' => 1,
            'use_tdr' => true,
            'use_process_forms' => true,
        ]);
        $first = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $processName->id,
            'in_traveler' => true,
        ]);
        $second = TdrProcess::query()->create([
            'tdrs_id' => $tdr->id,
            'process_names_id' => $otherProcessName->id,
            'in_traveler' => true,
        ]);

        $this->actingAs($admin)
            ->patchJson(route('tdrprocesses.updateRepairOrder', $first), [
                'repair_order' => 'RO-SHARED',
                'vendor_id' => $vendor->id,
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'vendor_id' => $vendor->id]);

        $this->actingAs($admin)
            ->patchJson(route('tdrprocesses.updateDate', $first), [
                'date_start' => '2026-04-10',
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'date_start' => '2026-04-10']);

        $this->actingAs($admin)
            ->patchJson(route('tdrprocesses.updateDate', $second), [
                'date_finish' => '2026-04-12',
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'date_finish' => '2026-04-12']);

        foreach ([$first, $second] as $process) {
            $this->assertDatabaseHas('tdr_processes', [
                'id' => $process->id,
                'repair_order' => 'RO-SHARED',
                'vendor_id' => $vendor->id,
                'date_start' => '2026-04-10',
                'date_finish' => '2026-04-12',
            ]);
        }
    }
}
