<?php

namespace App\Services;

use App\Models\ManualPartGroup;
use App\Models\Component;

/** Shared display identity for KIT, STD forms and their counters. */
class PartVariantGrouping
{
    private ?array $snapshotValues = null;

    /** Shared by readers and the write guard, including the bushing projection. */
    public static function effectiveScopes(string $type, ?array $scopes): array
    {
        if (! in_array($type, [ManualPartGroup::TYPE_ALTERNATIVE, ManualPartGroup::TYPE_OVERSIZE], true)) return [];
        $scopes = $scopes ?: ManualPartGroup::validScopes();
        if ($type === ManualPartGroup::TYPE_OVERSIZE || in_array('prl', $scopes, true)) $scopes[] = 'bushing';
        return array_values(array_unique($scopes));
    }

    /** Reuse catalogue reads only inside a single read-only calculation. */
    public function forSnapshot(): self
    {
        $snapshot = clone $this;
        $snapshot->snapshotValues = [];
        return $snapshot;
    }

    private function snapshotValue(string $key, callable $calculate)
    {
        if ($this->snapshotValues === null) return $calculate();
        if (!array_key_exists($key, $this->snapshotValues)) $this->snapshotValues[$key] = $calculate();
        return $this->snapshotValues[$key];
    }

    /** RS means repair sleeve, a separate part rather than an IPL alternative. */
    public static function repairSleeveIplKey(string $ipl): ?string
    {
        $ipl = strtoupper(trim($ipl));
        return preg_match('/^(\d+[A-Z]*-\d+[A-Z]*)\s*RS$/', $ipl, $matches)
            ? $matches[1].'RS'
            : null;
    }

    public static function iplFamily(string $ipl): string
    {
        $ipl = strtoupper(trim($ipl));
        if (($sleeveKey = self::repairSleeveIplKey($ipl)) !== null) {
            return $sleeveKey;
        }
        return preg_replace('/(?<=\d)[A-Z]+$/', '', $ipl) ?? $ipl;
    }

    /** @return array<int, string> Component ID => explicit group identity. */
    public function explicitKeys(array $manualIds, string $scope): array
    {
        $manualIds = array_values(array_unique(array_map('intval', $manualIds)));
        sort($manualIds);
        return $this->snapshotValue('keys:'.$scope.':'.json_encode($manualIds),
            fn () => $this->calculateExplicitKeys($manualIds, $scope));
    }

    private function calculateExplicitKeys(array $manualIds, string $scope): array
    {
        $keys = [];
        $owners = [];
        if ($manualIds === []) {
            return $keys;
        }
        $groups = $this->snapshotValue('groups:'.json_encode($manualIds), fn () => ManualPartGroup::query()
            ->whereIn('manual_id', array_unique($manualIds))
            ->whereIn('type', [ManualPartGroup::TYPE_ALTERNATIVE, ManualPartGroup::TYPE_OVERSIZE])
            ->with('options:id,manual_part_group_id,component_id')
            ->get());
        foreach ($groups as $group) {
            if (! in_array($scope, self::effectiveScopes($group->type, $group->applies_to), true)) {
                continue;
            }
            foreach ($group->options as $option) {
                $id = (int) $option->component_id;
                if ($id <= 0) {
                    continue;
                }
                $key = 'part-group|'.$group->manual_id.'|'.$group->id;
                if (isset($keys[$id]) && $keys[$id] !== $key) {
                    throw new \App\Exceptions\PartVariantGroupConflictException($id, [$owners[$id], (int) $group->id], $scope);
                }
                $keys[$id] = $key;
                $owners[$id] = (int) $group->id;
            }
        }
        // Letter variants inherit a position's explicit alternative identity.
        // Do not arbitrarily bridge two explicitly different bushing families.
        $parts = $this->snapshotValue('parts:'.json_encode($manualIds),
            fn () => Component::whereIn('manual_id', $manualIds)->get(['id', 'manual_id', 'ipl_num']));
        foreach ($parts->groupBy(fn ($p) => $p->manual_id.'|'.self::iplFamily($p->ipl_num)) as $family) {
            $familyKeys = $family->map(fn ($p) => $keys[(int) $p->id] ?? null)->filter()->unique();
            if ($familyKeys->count() === 1) {
                foreach ($family as $part) {
                    $keys[(int) $part->id] ??= $familyKeys->first();
                }
            }
        }
        return $keys;
    }

    /** No P/N-based merging: identical P/Ns at different IPLs remain separate. */
    public function componentKeys($components, string $scope = 'prl'): array
    {
        $components = collect($components);
        $explicit = $this->explicitKeys($components->pluck('manual_id')->filter()->all(), $scope);
        return $components->mapWithKeys(function ($component) use ($explicit): array {
            $id = (int) $component->id;
            $family = self::iplFamily((string) $component->ipl_num);
            return [$id => $explicit[$id] ?? 'ipl|'.$component->manual_id.'|'.($family ?: 'component-'.$id)];
        })->all();
    }

    public function annotateStdRows(array $rows, string $scope): array
    {
        $explicit = $this->explicitKeys(array_column($rows, 'manual_id'), $scope);
        foreach ($rows as &$row) {
            $row['variant_group_key'] = $explicit[(int) ($row['component_id'] ?? 0)] ?? null;
            unset($row['kit_prl_choice_group']);
        }
        unset($row);
        return $rows;
    }

    public static function stdKey(array $row): string
    {
        if (! empty($row['separate_receipt_paint'])) {
            return 'receipt-paint|'.$row['component_id'].'|'.$row['process'];
        }

        $manual = (int) ($row['manual_id'] ?? 0) > 0
            ? 'id:'.$row['manual_id'] : 'number:'.trim((string) ($row['manual'] ?? ''));
        $identity = trim((string) ($row['variant_group_key'] ?? ''));
        if ($identity === '') {
            $family = self::iplFamily((string) ($row['ipl_num'] ?? ''));
            $identity = 'ipl|'.$manual.'|'.($family ?: 'component-'.($row['component_id'] ?? 0));
        }
        $crossed = ! empty($row['group_crossed_out']);
        $reason = $crossed ? trim((string) ($row['group_crossout_reason'] ?? '')) : '';
        return $identity.'|'.($crossed ? 'crossed' : 'open').($reason !== '' ? '|reason:'.$reason : '');
    }
}
