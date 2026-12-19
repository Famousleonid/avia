<?php

namespace App\Services;

use App\Models\Code;
use App\Models\Component;
use App\Models\Manual;
use App\Models\Tdr;
use App\Models\Unit;
use App\Models\Workorder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class LogCardChildPositions
{
    public const LAYOUT = 'child_positions';

    public function configuration(Workorder $workorder, array $stored = []): ?array
    {
        $manual = $workorder->unit?->manual;
        if (! $manual || ! $workorder->isCompleteUnitScope()) {
            return null;
        }

        $additionalIds = $workorder->additionalManualIds();
        if ($additionalIds === []) {
            return null;
        }
        $links = config('log_card.child_positions', [])[$manual->number] ?? [];
        $manualsByNumber = Manual::query()->whereIn('id', $additionalIds)
            ->whereIn('number', array_keys($links))->get()->groupBy('number');
        $usedManualIds = $workorder->usedManualIds();
        $children = [];
        $positions = [];
        foreach ($links as $number => $link) {
            $matches = $manualsByNumber->get($number, collect());
            if ($matches->count() !== 1) {
                continue;
            }
            $childId = (int) $matches->first()->id;
            $children[$childId] = $link + ['used' => in_array($childId, $usedManualIds, true)];
            foreach ($link['positions'] as $key => $position) {
                $positions[$key] = $position + ['child_id' => $childId, 'unit_index' => 0];
            }
        }

        // Keep flat sections already recorded on an older card in their original layout.
        $flatManualIds = collect($stored)->filter(fn ($row) => is_array($row)
            && empty($row['log_card_position']))->pluck('manual_id')->map(fn ($id) => (int) $id)->all();
        $usedChildIds = array_values(array_intersect($usedManualIds, $additionalIds));
        $eligibleIds = array_values(array_diff($usedChildIds, array_keys($children), $flatManualIds));
        if ($eligibleIds !== []) {
            [$discoveredChildren, $discoveredPositions] = $this->catalogLinks(
                $workorder, (int) $manual->id, $usedChildIds, $eligibleIds, $positions
            );
            $children += $discoveredChildren;
            $positions += $discoveredPositions;
        }

        return $positions === [] ? null : [
            'primary_id' => (int) $manual->id,
            'children' => $children,
            'positions' => $positions,
        ];
    }

    private function catalogLinks(
        Workorder $workorder,
        int $primaryId,
        array $usedChildIds,
        array $eligibleIds,
        array $explicitPositions
    ): array {
        $heads = Unit::query()->whereIn('manual_id', $usedChildIds)->get(['manual_id', 'part_number'])
            ->filter(fn (Unit $head) => filled($head->part_number));
        $headsByManual = $heads->groupBy('manual_id')
            ->map(fn (Collection $units) => $units->map(fn (Unit $head) => $this->partNumber($head->part_number))->unique());
        $manualsByHead = $heads->groupBy(fn (Unit $head) => $this->partNumber($head->part_number))
            ->map(fn (Collection $units) => $units->pluck('manual_id')->map(fn ($id) => (int) $id)->unique()->values());

        $identity = app(LogCardAssemblyIdentity::class);
        $headFamiliesByManual = Component::query()->whereIn('manual_id', $eligibleIds)
            ->whereIn('part_number', $headsByManual->flatten()->unique()->all())
            ->get(['id', 'manual_id', 'ipl_num', 'part_number'])
            ->filter(fn (Component $part) => $headsByManual->get($part->manual_id, collect())
                ->containsStrict($this->partNumber($part->part_number)))
            ->groupBy('manual_id')
            ->map(fn (Collection $parts) => $parts->map(fn (Component $part) =>
                $identity->logCardFamilyKey(['ipl_num' => $part->ipl_num, 'component_id' => $part->id])));
        $links = [];
        $flaggedByManual = Component::query()->whereIn('manual_id', $eligibleIds)->where('log_card', true)
            ->get(['id', 'manual_id', 'ipl_num', 'part_number'])->groupBy('manual_id');
        foreach ($flaggedByManual as $childId => $flagged) {
            $headNumbers = $headsByManual->get($childId, collect());
            $headFamilies = $headFamiliesByManual->get($childId, collect());
            $assemblyRows = $flagged->filter(
                fn (Component $part) => $headNumbers->containsStrict($this->partNumber($part->part_number))
                    || $headFamilies->containsStrict($identity->logCardFamilyKey([
                        'ipl_num' => $part->ipl_num, 'component_id' => $part->id,
                    ]))
            );
            if ($headNumbers->isNotEmpty()) {
                $links[$childId] = ['used' => true, 'assembly_ipls' => $assemblyRows->pluck('ipl_num')->unique()->all()];
            }
        }
        if ($links === []) {
            return [[], []];
        }

        $branch = app(ManualIplBranchRuleResolver::class);
        $parts = Component::query()->where('manual_id', $primaryId)->where('log_card', true)
            ->get(['id', 'ipl_num', 'part_number', 'units_assy']);
        $partsByIpl = $parts->filter(fn (Component $part) => filled($part->ipl_num)
            && $branch->allowsComponentForUnit($workorder->unit, $part->ipl_num, $primaryId))
            ->groupBy('ipl_num');
        $explicitIpls = collect($explicitPositions)->pluck('ipls')->flatten()->all();
        $positions = [];
        $unresolvedIds = [];

        foreach ($partsByIpl as $ipl => $variants) {
            if (in_array($ipl, $explicitIpls, true)) {
                continue;
            }
            $possible = $variants->map(fn (Component $part) =>
                $manualsByHead->get($this->partNumber($part->part_number), collect()));
            $matchingIds = $possible->flatten()->unique()->values()->all();
            $quantities = $variants->map(fn (Component $part) => $part->logCardUnitCount())->unique();
            $quantity = $quantities->first();
            if (count($matchingIds) !== 1
                || $possible->contains(fn (Collection $matches) => $matches->isEmpty())
                || $quantities->count() !== 1 || ($quantity > 1 && $variants->count() !== 1)) {
                $unresolvedIds = array_merge($unresolvedIds, $matchingIds);
                continue;
            }
            $childId = $matchingIds[0];
            if (! isset($links[$childId])) {
                continue;
            }

            foreach ($quantity === 1 ? [0] : range(1, $quantity) as $unitIndex) {
                $key = 'IPL '.$ipl.($unitIndex > 0 ? ' / Unit '.$unitIndex : '');
                $positions[$key] = [
                    'child_id' => $childId,
                    'ipls' => [$ipl],
                    'unit_index' => $unitIndex,
                    'show_label' => false,
                ];
            }
        }

        // Conflicting links for the same catalog part stay in the ordinary manual sections.
        $positions = array_filter($positions, fn (array $position) => ! in_array($position['child_id'], $unresolvedIds, true));
        $links = array_intersect_key($links, array_flip(array_column($positions, 'child_id')));

        return [$links, $positions];
    }

    private function partNumber(?string $value): string
    {
        return strtoupper(trim((string) $value));
    }

    public static function active(array $rows): bool
    {
        return collect($rows)->contains(fn ($row) => ($row['log_card_layout'] ?? null) === self::LAYOUT);
    }

    public static function missing(array $row): bool
    {
        return ($row['row_type'] ?? null) === 'manual' && ! empty($row['log_card_missing']);
    }

    public static function rowKey(array $row): ?string
    {
        $position = $row['log_card_position'] ?? '';
        if ($position === '') {
            return null;
        }

        return 'position:'.$position.':'.(int) ($row['manual_id'] ?? 0).':'.(int) ($row['component_id'] ?? 0).':'.(int) ($row['unit_index'] ?? 0);
    }

    public static function label(array $row): string
    {
        $position = (string) ($row['log_card_position'] ?? '');

        return self::missing($row) && ! self::hasOutgoingReplacement($row) ? $position.' · '.__('Missing') : $position;
    }

    public static function hasOutgoingReplacement(array $row): bool
    {
        if (self::missingFromTdr($row)) {
            return filled($row['qa_serial_number'] ?? null)
                && (filled($row['qa_part_number'] ?? null) || filled($row['part_number'] ?? null));
        }

        return self::missing($row) && filled($row['qa_part_number'] ?? null) && filled($row['qa_serial_number'] ?? null);
    }

    public static function missingFromTdr(array $row): bool
    {
        return ! empty($row['log_card_tdr_missing']);
    }

    public static function description(array $row, string $description): string
    {
        $label = self::label($row);

        return $label === '' ? $description : ($description === '' ? $label : $label.' · '.$description);
    }

    public static function reference(array $row): ?string
    {
        $key = self::rowKey($row);

        return $key === null ? null : hash('sha256', $key);
    }

    public static function revision(mixed $stored): string
    {
        $rows = is_string($stored) ? json_decode($stored, true) : $stored;

        return hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE));
    }

    public static function orderRows(array $rows): array
    {
        $primaryId = (int) (collect($rows)->firstWhere('log_card_layout', self::LAYOUT)['manual_id'] ?? 0);
        if ($primaryId === 0) {
            return $rows;
        }

        $children = collect($rows)->filter(fn ($row) => ! empty($row['log_card_position'])
            && (int) ($row['manual_id'] ?? 0) !== $primaryId)->groupBy('log_card_position');
        if ($children->isEmpty()) {
            return $rows;
        }

        $ordered = [];
        foreach ($rows as $row) {
            $position = $row['log_card_position'] ?? '';
            if ($position !== '' && (int) ($row['manual_id'] ?? 0) !== $primaryId) {
                continue;
            }
            $ordered[] = $row;
            if ($position !== '' && $children->has($position)) {
                array_push($ordered, ...$children->get($position)->all());
            }
        }

        return $ordered;
    }

    public function parentPosition(Component $component, array $config, int $unitIndex = 0): ?string
    {
        if ((int) $component->manual_id !== $config['primary_id']) {
            return null;
        }

        return self::positionForRow($config['positions'], [$component->ipl_num], $unitIndex);
    }

    public static function positionForRow(array $positions, array $ipls, int $unitIndex = 0): ?string
    {
        foreach ($positions as $key => $position) {
            if ($position['unit_index'] === $unitIndex && $ipls !== [] && array_diff($ipls, $position['ipls']) === []) {
                return (string) $key;
            }
        }

        return null;
    }

    /** Catalog components that the draft presents together in one row. */
    public function detailOptions(array $row): Collection
    {
        return isset($row['assy_group']) ? $row['assy_group']['choices']->pluck('component') : collect([$row['component']]);
    }

    /** The received component determines the side; an ordered replacement never does. */
    public function missingActuators(Workorder $workorder, ?array $config, ?Code $code = null): array
    {
        if (! $config || ! ($code ??= Code::missing())) {
            return [];
        }

        // A TDR line for a repeated component does not identify its individual unit.
        $ipls = collect($config['positions'])->where('unit_index', 0)->pluck('ipls')->flatten()->all();
        $parts = Component::query()->where('manual_id', $config['primary_id'])->whereIn('ipl_num', $ipls)
            ->where('log_card', true)->whereIn('id', Tdr::query()->where('workorder_id', $workorder->id)
                ->where('codes_id', $code->id)->select('component_id'))->get(['id', 'manual_id', 'ipl_num', 'units_assy']);
        $branch = app(ManualIplBranchRuleResolver::class);

        return $parts->filter(fn (Component $part) => $part->logCardUnitCount() === 1
            && $branch->allowsComponentForUnit($workorder->unit, $part->ipl_num, $config['primary_id']))
            ->groupBy(fn (Component $part) => $this->parentPosition($part, $config))
            ->map(fn (Collection $variants) => $variants->pluck('id')->map(fn ($id) => (int) $id)->all())->all();
    }

    public function applyMissingReasons(array $rows, array $missingActuators, ?Code $code): array
    {
        $missingPositions = [];
        foreach ($rows as $row) {
            $position = $row['log_card_position'] ?? '';
            if (in_array((int) ($row['component_id'] ?? 0), $missingActuators[$position] ?? [], true)) {
                $missingPositions[$position] = true;
            }
        }

        foreach ($rows as &$row) {
            if (empty($row['component_id']) || empty($row['log_card_position'])) {
                continue;
            }
            if (isset($missingPositions[$row['log_card_position']]) && $code) {
                $row['reason'] = (string) $code->id;
                $row['log_card_tdr_missing'] = true;
                $row['serial_number'] = '';
                $row['assy_serial_number'] = '';
            } elseif (self::missingFromTdr($row)) {
                $row['reason'] = '';
                unset($row['log_card_tdr_missing']);
            }
        }
        unset($row);

        return $rows;
    }

    public function validate(array $rows, array $stored, Workorder $workorder, Collection $components, ?array $config, array $missingActuators = [], array $detailSlots = []): void
    {
        $active = self::active($rows);
        if (($stored !== [] && self::active($stored) !== $active)
            || (! $active && collect($rows)->contains(fn ($row) => isset($row['log_card_position'])
                || isset($row['log_card_missing'])))) {
            $this->invalid(__('Reload the Log Card before editing its child positions.'));
        }
        if (! $active) {
            if ($stored === [] && $config) {
                $this->invalid(__('Reload the Log Card to use the configured child positions.'));
            }
            return;
        }

        if (! $config) {
            $this->invalid(__('This work order has no configured Log Card child positions.'));
        }
        $headers = collect($rows)->where('log_card_layout', self::LAYOUT);
        if ($headers->count() !== 1 || (int) data_get($headers->first(), 'manual_id') !== $config['primary_id']
            || data_get($headers->first(), 'row_type') !== 'manual' || self::missing($headers->first())) {
            $this->invalid(__('The Log Card position layout is invalid.'));
        }

        $parents = [];
        $children = [];
        $recordedMissing = collect($stored)->filter(fn ($row) => is_array($row) && self::missing($row))
            ->pluck('log_card_position');
        foreach ($rows as $row) {
            $position = $row['log_card_position'] ?? '';
            $component = $components->get((int) ($row['component_id'] ?? 0));
            $unitIndex = (int) ($row['unit_index'] ?? 0);
            $parentPosition = $component ? $this->parentPosition($component, $config, $unitIndex) : null;
            if ($parentPosition !== null && (! $component->log_card || ! app(ManualIplBranchRuleResolver::class)
                ->allowsComponentForUnit($workorder->unit, $component->ipl_num, $config['primary_id']))) {
                $this->invalid(__('This actuator variant is unavailable for this work order.'));
            }
            if (self::missing($row) || $parentPosition !== null) {
                if (self::missing($row) && ! $recordedMissing->containsStrict($position)) {
                    $this->invalid(__('Missing actuator status is recorded outside Log Card.'));
                }
                if (! is_string($position) || ! isset($config['positions'][$position]) || isset($parents[$position])
                    || (int) ($row['manual_id'] ?? 0) !== $config['primary_id']
                    || (self::missing($row) ? isset($row['component_id']) : $position !== $parentPosition)) {
                    $this->invalid(__('Select one valid actuator or Missing for each position.'));
                }
                $parents[$position] = $row;
                continue;
            }

            $componentManualId = (int) ($component?->manual_id ?? 0);
            if ($position === '' && ! isset($config['children'][$componentManualId])) {
                continue;
            }
            if (! is_string($position)) {
                $this->invalid(__('This part is unavailable for the selected child position.'));
            }
            $childId = $config['positions'][$position]['child_id'] ?? null;
            $child = $config['children'][$childId] ?? null;
            if (! $child || ! $component
                || $componentManualId !== $childId || (int) ($row['manual_id'] ?? 0) !== $childId
                || ! $component->log_card || in_array($component->ipl_num, $child['assembly_ipls'] ?? [], true)
                || ! $child['used']) {
                $this->invalid(__('This part is unavailable for the selected child position.'));
            }
            $family = app(LogCardAssemblyIdentity::class)->logCardFamilyKey([
                'ipl_num' => $component->ipl_num, 'component_id' => $component->id,
            ]);
            $index = (int) ($row['unit_index'] ?? 0);
            $quantity = $component->logCardUnitCount();
            $key = $family.':'.$index;
            if (isset($children[$position][$key]) || ($quantity === 1 ? $index !== 0 : ($index < 1 || $index > $quantity))) {
                $this->invalid(__('Select each internal part only once per position and quantity instance.'));
            }
            $children[$position][$key] = $row;
        }

        foreach (array_keys($children) as $position) {
            if (! isset($parents[$position]) || self::missing($parents[$position]) || empty($parents[$position]['included'])) {
                $this->invalid(__('Select the actuator before including its internal parts.'));
            }

            $previous = collect($stored)->first(fn ($row) => ($row['log_card_position'] ?? '') === $position
                && (int) ($row['manual_id'] ?? 0) === $config['primary_id'] && ! empty($row['component_id']));
            if ($previous && ((int) $previous['component_id'] !== (int) $parents[$position]['component_id']
                || (! isset($missingActuators[$position]) && filled($previous['serial_number'] ?? null)
                    && trim((string) $previous['serial_number']) !== trim((string) ($parents[$position]['serial_number'] ?? ''))))) {
                $this->invalid(__('Remove the previous internal parts before changing the actuator identity.'));
            }
        }

        foreach ($missingActuators as $position => $componentIds) {
            $parent = $parents[$position] ?? [];
            if (empty($parent['included']) || ! in_array((int) ($parent['component_id'] ?? 0), $componentIds, true)) {
                $this->invalid(__('Select the actuator recorded as missing in TDR for position :position.', ['position' => $position]));
            }
            $details = collect($children[$position] ?? []);
            foreach ($detailSlots[$position] ?? [] as $slot) {
                if (! $details->contains(fn ($row) => ! empty($row['included'])
                    && (int) ($row['unit_index'] ?? 0) === $slot['unit_index']
                    && in_array((int) $row['component_id'], $slot['components'], true))) {
                    $this->invalid(__('Select the P/N for each internal part of the missing :position actuator.', ['position' => $position]));
                }
            }
        }
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['component_data' => [$message]]);
    }
}
