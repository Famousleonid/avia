<?php

namespace Tests\Feature;

use App\Services\QuantumKitIssues;
use Tests\TestCase;

class QuantumKitIssuesTest extends TestCase
{
    public function test_protected_snapshot_counts_active_kit_quantities_once_and_keeps_unknown_separate(): void
    {
        $path = storage_path('framework/testing/kit-issues-'.uniqid().'.json');
        $issues = new class($path) extends QuantumKitIssues {
            public function __construct(private string $testPath) {}
            public function path(): string { return $this->testPath; }
        };
        $this->app->instance(QuantumKitIssues::class, $issues);
        config(['services.quantum_sync.token' => 'kit-test-token']);
        $url = route('api.quantum.kit-issues.store');
        $payload = [
            'version' => 1, 'exported_at' => now()->utc()->toIso8601String(), 'wo_count' => 2, 'part_count' => 5,
            'workorders' => ['W108217' => ['SAME-PN' => 7, 'BUSH-1' => 6, 'BUSH-2' => 0, 'UNSELECTED' => 9, 'CROSSED' => 9], 'W108218' => []],
        ];
        $rows = collect([
            $this->kitRow(4, 'SAME-PN'), $this->kitRow(4, 'SAME-PN'), $this->kitRow(4, 'ABSENT'),
            $this->kitRow(4, 'BUSH-1', [['part_number' => 'BUSH-1', 'qty' => 2], ['part_number' => 'BUSH-2', 'qty' => 2], ['part_number' => 'UNSELECTED'],
                ['part_number' => 'CROSSED', 'crossed_out' => true]]),
        ]);
        try {
            $this->postJson($url, $payload)->assertUnauthorized();
            $this->assertNull($issues->progress('108217', $rows)['exported_at']);
            $this->withToken('kit-test-token')->postJson($url, $payload)->assertOk()->assertJsonPath('workorders', 2);
            $progress = $issues->progress('108217', $rows);
            $this->assertSame(16, $progress['required']);
            $this->assertEquals(9, $progress['issued']);
            $this->assertEquals(56.3, $progress['percent']);
            $this->assertSame([4.0, 3.0, null, 2.0], array_column($progress['rows'], 'issued'));
            $this->assertSame(1, $progress['unmatched']);
            $this->assertFalse($issues->progress('108219', $rows)['available']);
            $this->assertTrue($issues->progress('108218', $rows)['available']);
            $this->assertNull($issues->progress('108217', collect()));

            $prl = collect([
                $this->kitRow(2, 'MS15001-1'), $this->kitRow(2, 'SAME-PN'), $this->kitRow(5, 'SAME-PN'),
                $this->kitRow(2, 'BUSH-2'), $this->kitRow(1, 'ABSENT'),
            ]);
            $this->assertSame([], $issues->forParts('108217', $prl)['reserves']);
            $payload['workorders']['W108217']['AS15001-1P'] = 0;
            $payload['part_count']++;
            $payload['reserved'] = ['W108217' => ['AS15001-1P' => 2, 'SAME-PN' => 6]];
            $payload['reserved_count'] = 2;
            $payload['manufacturer_alternates'] = ['AS15001-1P' => ['MS15001-1']];
            $this->postJson($url, $payload)->assertOk();
            $reserves = $issues->forParts('108217', $prl)['reserves'];
            $this->assertSame([2.0, 2.0, 4.0, 0.0], array_column($reserves, 'qty'));
            $this->assertSame('AS15001-1P', $reserves[0]['pn']);
            $this->assertArrayNotHasKey(4, $reserves);
            $prl->push($this->kitRow(2, 'AS15001-1P'));
            $exactReserves = $issues->forParts('108217', $prl)['reserves'];
            $this->assertArrayNotHasKey(0, $exactReserves);
            $this->assertSame(2.0, $exactReserves[5]['qty']);

            $this->assertNull($issues->forParts('108217', $prl)['purchase_orders']);
            $poLines = [['1840-0098', 'P17760', 1, 0, '2027-01-25'], ['1840-0098', 'P17771', 2, 1, null]];
            $payload['purchases'] = ['W108217' => $poLines];
            $payload['purchase_count'] = 2;
            $this->postJson($url, $payload)->assertOk();
            $this->assertEquals($poLines, $issues->forParts('108217', $prl)['purchase_orders']);
            $this->assertSame([], $issues->forParts('108218', $prl)['purchase_orders']);
            $this->assertNull($issues->forParts('108219', $prl)['purchase_orders']);

            $invalidPo = $payload;
            $invalidPo['purchases']['W108217'][0][4] = '2027-02-30';
            $this->postJson($url, $invalidPo)->assertUnprocessable()->assertJsonValidationErrors('purchases');
            $invalidPo = $payload;
            $invalidPo['purchase_count']++;
            $this->postJson($url, $invalidPo)->assertUnprocessable()->assertJsonValidationErrors('purchases');
            $this->assertEquals($poLines, $issues->forParts('108217', $prl)['purchase_orders']);

            $invalid = $payload;
            $invalid['reserved_count']++;
            $this->postJson($url, $invalid)->assertUnprocessable()->assertJsonValidationErrors('reserved');

            $payload['exported_at'] = now()->subHour()->utc()->toIso8601String();
            $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('exported_at');
            $payload['part_count'] = 7;
            $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('workorders');
            $this->assertEquals(9, $issues->progress('108217', $rows)['issued']);
        } finally {
            foreach ([$path, $path.'.lock'] as $file) {
                if (is_file($file)) unlink($file);
            }
        }
    }

    public function test_wo108241_hyphen_variants_show_reserved_one_and_matched_zero(): void
    {
        $rows = collect([
            $this->kitRow(1, '17222-4'), $this->kitRow(1, 'S32926002499N'),
            $this->kitRow(1, '295-33200-954-9750'), $this->kitRow(1, 'NAS1601-231'),
            $this->kitRow(2, 'MS27595-231'), $this->kitRow(1, 'NAS1611-143'),
        ]);
        $reserves = $this->fixtureReserves($rows, [
            '17222-4' => 0, 'S32926-0024-99N' => 0, '295332009549750' => 0,
            'NAS1611-231' => 0, 'MS27595-231' => 0, 'NAS1611-143A' => 0,
        ], [
            'S32926-0024-99N' => 1, 'NAS1611-231' => 1, 'MS27595-231' => 2, 'NAS1611-143A' => 1,
        ], ['NAS1611-231' => ['NAS1601-231'], 'NAS1611-143A' => ['NAS1611-143']]);
        $this->assertSame([0.0, 1.0, 0.0, 1.0, 2.0, 1.0], array_column($reserves, 'qty'));
        $this->assertSame('S32926-0024-99N', $reserves[1]['pn']);
        $this->assertSame('295332009549750', $reserves[2]['pn']);
        $this->assertSame(['total' => 7, 'covered' => 5.0], QuantumKitIssues::reserveProgress($rows, $reserves));

        $displayRows = $rows->map(function ($row, $key) {
            $row->component->name = 'Part';
            $row->options = collect();
            foreach (['orderComponent', 'tdr_id', 'transfer_id', 'received_qty', 'received', 'po_num'] as $field) $row->$field = null;
            $row->id = 'tdr:'.$key;
            $row->crossed_out = false;
            return $row;
        });
        $html = view('admin.mains.partials.parts-content', [
            'current_workorder' => (object) ['number' => 108241], 'prl_parts' => $displayRows,
            'orderedQty' => 6, 'receivedQty' => 0, 'requiredUnits' => 7, 'quantumReserves' => $reserves,
        ])->render();
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        $xpath = new \DOMXPath($dom);
        $this->assertSame('1', trim($xpath->query('//tbody/tr[2]/td[5]')->item(0)->textContent));
        $this->assertSame('0', trim($xpath->query('//tbody/tr[3]/td[5]')->item(0)->textContent));
    }

    public function test_hyphen_matching_keeps_exact_priority_and_does_not_double_count(): void
    {
        // Put the relaxed spelling first deliberately; the exact row still gets priority.
        $rows = collect([$this->kitRow(2, 'AB12'), $this->kitRow(2, 'AB-12')]);
        $reserves = $this->fixtureReserves($rows, ['AB-12' => 0], ['AB-12' => 3]);
        $this->assertSame([1.0, 2.0], array_column($reserves, 'qty'));

        $rows = collect([
            $this->kitRow(2, 'AB12', [['part_number' => 'AB12', 'qty' => 1], ['part_number' => 'AB-12', 'qty' => 1]]),
            $this->kitRow(2, 'AB-12'),
        ]);
        $reserves = $this->fixtureReserves($rows, ['AB-12' => 0], ['AB-12' => 3]);
        $this->assertSame([2.0, 1.0], array_column($reserves, 'qty'));
        $this->assertSame('AB-12', $reserves[0]['pn']);
    }

    public function test_hyphen_matching_rejects_ambiguous_and_unrelated_numbers(): void
    {
        $rows = collect([
            $this->kitRow(1, 'ABC'), $this->kitRow(1, 'A-BC'), $this->kitRow(1, 'AB-C'),
            $this->kitRow(1, 'ABC-A'), $this->kitRow(1, 'AB/C'), $this->kitRow(1, 'AB C'),
            $this->kitRow(1, 'MISSING'),
        ]);
        $reserves = $this->fixtureReserves($rows, ['A-BC' => 0, 'AB-C' => 0], ['A-BC' => 1, 'AB-C' => 2]);
        $this->assertSame([1, 2], array_keys($reserves));
        $this->assertSame([1.0, 2.0], array_column($reserves, 'qty'));
        $this->assertSame([], $this->fixtureReserves(collect([$this->kitRow(1, 'AB12')]), [], []));
        $this->assertSame(1.0, $this->fixtureReserves(collect([$this->kitRow(1, ' ab12 ')]), ['AB-12' => 0], ['AB-12' => 1])[0]['qty']);
    }

    private function fixtureReserves($rows, array $parts, array $reserved, array $alternates = []): array
    {
        $path = storage_path('framework/testing/kit-hyphens-'.uniqid().'.json');
        $issues = new class($path) extends QuantumKitIssues {
            public function __construct(private string $testPath) {}
            public function path(): string { return $this->testPath; }
        };
        \Illuminate\Support\Facades\File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, json_encode([
            'exported_at' => '2026-12-04T19:31:55+00:00',
            'workorders' => ['W108241' => $parts], 'reserved' => ['W108241' => $reserved],
            'manufacturer_alternates' => $alternates,
        ]));
        try {
            return $issues->forParts('108241', $rows)['reserves'];
        } finally {
            unlink($path);
        }
    }

    private function kitRow(int $qty, string $number, array $options = []): object
    {
        return (object) [
            'qty' => $qty, 'component' => (object) ['ipl_num' => '1-1', 'part_number' => $number, 'kit' => false],
            'options' => $options,
        ];
    }
}
