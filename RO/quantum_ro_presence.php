<?php

// Exact RO_DETAIL existence check, independent of the incremental export's
// dates, REF, WO links and vendor filters. A failed query must throw, never
// return an empty result. No confirmations escape a partially failed check.
function quantumDeletedSourceRows(array $checks, callable $select): array
{
    $deleted = [];
    foreach (array_chunk($checks, 500) as $chunk) {
        $ids = [];
        foreach ($chunk as $check) {
            $id = filter_var($check['rod_auto_key'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || ! is_string($check['token'] ?? null)) {
                throw new RuntimeException('Invalid source presence check');
            }
            $ids[] = $id;
        }
        $rows = $select('SELECT ROD_AUTO_KEY FROM QCTL.RO_DETAIL WHERE ROD_AUTO_KEY IN (' . implode(',', array_unique($ids)) . ')');
        if (! is_array($rows)) {
            throw new RuntimeException('Incomplete source presence result');
        }
        $present = [];
        foreach ($rows as $row) {
            if (! isset($row['ROD_AUTO_KEY']) || ! in_array((int) $row['ROD_AUTO_KEY'], $ids, true)) {
                throw new RuntimeException('Invalid source presence result');
            }
            $present[(int) $row['ROD_AUTO_KEY']] = true;
        }
        foreach ($chunk as $check) {
            if (! isset($present[(int) $check['rod_auto_key']])) {
                $deleted[] = $check;
            }
        }
    }
    return $deleted;
}
