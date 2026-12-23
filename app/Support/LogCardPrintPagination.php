<?php

namespace App\Support;

use Closure;

class LogCardPrintPagination
{
    public function paginate(iterable $rows, int $firstLimit, int $nextLimit, ?Closure $rowUnits = null): array
    {
        $rowUnits ??= static fn () => 1;
        $blocks = [];
        $previousPosition = '';
        foreach ($rows as $row) {
            $position = (string) ($row['log_card_position'] ?? '');
            if ($position !== '' && $position === $previousPosition) {
                $blocks[array_key_last($blocks)][] = $row;
            } else {
                $blocks[] = [$row];
            }
            $previousPosition = $position;
        }

        $pages = [];
        $pageRows = [];
        $usedUnits = 0;
        $limit = $firstLimit;
        $hasPartRows = false;
        $finishPage = function () use (&$pages, &$pageRows, &$usedUnits, &$limit, &$hasPartRows, $nextLimit): void {
            $pages[] = ['rows' => $pageRows, 'blank_count' => max(0, $limit - $usedUnits)];
            $pageRows = [];
            $usedUnits = 0;
            $limit = $nextLimit;
            $hasPartRows = false;
        };

        foreach ($blocks as $block) {
            $units = array_map($rowUnits, $block);
            $blockUnits = array_sum($units);
            if (count($block) > 1 && $hasPartRows && $usedUnits + $blockUnits > $limit && $blockUnits <= $nextLimit) {
                $finishPage();
            }

            foreach ($block as $index => $row) {
                if ($pageRows !== [] && $usedUnits + $units[$index] > $limit) {
                    $finishPage();
                }
                $pageRows[] = $row;
                $usedUnits += $units[$index];
                $hasPartRows = $hasPartRows || ($row['row_type'] ?? '') !== 'manual';
            }
        }

        $finishPage();

        return $pages;
    }
}
