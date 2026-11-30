<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../RO/quantum_ro_presence.php';

class QuantumRoPresenceTest extends TestCase
{
    public function test_only_exact_missing_detail_is_reported_even_when_other_detail_is_filtered_from_export(): void
    {
        $checks = [['rod_auto_key' => 34660, 'token' => 'old'], ['rod_auto_key' => 34661, 'token' => 'new']];
        $missing = quantumDeletedSourceRows($checks, function ($sql) {
            $this->assertSame('SELECT ROD_AUTO_KEY FROM QCTL.RO_DETAIL WHERE ROD_AUTO_KEY IN (34660,34661)', $sql);
            return [['ROD_AUTO_KEY' => '34661']];
        });
        $this->assertSame([$checks[0]], $missing);
    }

    public function test_failure_in_later_chunk_returns_no_partial_confirmations(): void
    {
        $checks = array_map(fn ($id) => ['rod_auto_key' => $id, 'token' => 'proof'], range(1, 501));
        $calls = 0;
        $this->expectException(\RuntimeException::class);
        quantumDeletedSourceRows($checks, function () use (&$calls) {
            if (++$calls === 2) throw new \RuntimeException('Oracle unavailable');
            return [];
        });
    }

    public function test_invalid_result_is_not_treated_as_deletion(): void
    {
        $this->expectException(\RuntimeException::class);
        quantumDeletedSourceRows([['rod_auto_key' => 34660, 'token' => 'proof']], fn () => false);
    }
}
