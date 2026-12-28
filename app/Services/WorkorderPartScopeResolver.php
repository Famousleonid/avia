<?php

namespace App\Services;

use App\Models\Component;
use App\Models\ManualPartGroup;
use App\Models\ManualPartGroupOption;
use App\Models\Unit;
use App\Models\Workorder;
use Illuminate\Support\Collection;

class WorkorderPartScopeResolver
{
    /**
     * NULL means the complete manual package is in scope. Otherwise the result
     * maps component ids to the received quantity inside the scoped article.
     *
     * @return array<int, int>|null
     */
    public function componentQuantities(Workorder $workorder, ?string $formScope = null): ?array
    {
        // An incorporated R&M assembly conversion changes the effective BOM
        // without overwriting the received Work Scope kept on the workorder.
        if ($workorder->modified_scope_part_group_option_id) {
            return $this->optionComponentQuantities(
                (int) $workorder->modified_scope_part_group_option_id,
                $formScope,
                app(WorkorderAssyConfiguration::class)->selectedCoverageIds($workorder)
            );
        }

        return match ($workorder->scope_type) {
            Unit::SCOPE_COMPONENT => $workorder->scope_component_id
                ? [(int) $workorder->scope_component_id => 1]
                : [],
            Unit::SCOPE_PART_GROUP_OPTION => $workorder->scope_part_group_option_id
                ? $this->optionComponentQuantities(
                    (int) $workorder->scope_part_group_option_id,
                    $formScope,
                    app(WorkorderAssyConfiguration::class)->selectedCoverageIds($workorder)
                )
                : [],
            default => null,
        };
    }

    public function filterComponents(Collection $components, Workorder $workorder, ?string $formScope = null): Collection
    {
        $quantities = $this->componentQuantities($workorder, $formScope);
        if ($quantities === null) {
            return $components->values();
        }

        return $components
            ->filter(fn (Component $component): bool => isset($quantities[(int) $component->id]))
            ->values();
    }

    /** @return array<int, int>|null */
    public function kitComponentQuantities(Workorder $workorder): ?array
    {
        $optionId = (int) ($workorder->modified_scope_part_group_option_id ?: $workorder->scope_part_group_option_id);
        $partQuantities = [];
        $manualIds = $workorder->usedManualIds();
        if (! $workorder->modified_scope_part_group_option_id && $workorder->scope_type === Unit::SCOPE_COMPONENT) {
            $part = $workorder->scopeComponent;
            if (! $part || ! in_array((int) $part->manual_id, $manualIds, true)) {
                return [];
            }

            $partQuantities[(int) $part->id] = 1;
            // A named KIT with the same catalog part and IPL is an explicit link to this Part scope.
            $kits = ManualPartGroupOption::query()->with('group')
                ->whereHas('group', fn ($group) => $group->where('manual_id', $part->manual_id)->where('type', ManualPartGroup::TYPE_KIT))
                ->where('part_number', $part->part_number)->where('ipl_num', $part->ipl_num)->get()
                ->filter(fn (ManualPartGroupOption $kit): bool => filled($kit->ipl_num) && $kit->group->appliesTo(ManualPartGroup::SCOPE_PRL));
            $optionId = $kits->count() === 1 ? (int) $kits->first()->id : 0;
        } elseif (! $workorder->modified_scope_part_group_option_id && $workorder->scope_type !== Unit::SCOPE_PART_GROUP_OPTION) {
            return null;
        }

        if ($optionId === 0) {
            return $partQuantities;
        }

        $selected = app(WorkorderAssyConfiguration::class)->selectedCoverageIds($workorder);
        return $partQuantities + $this->optionComponentQuantities($optionId, ManualPartGroup::SCOPE_PRL, $selected, $manualIds);
    }

    public function allowsComponent(Workorder $workorder, int $componentId, ?string $formScope = null): bool
    {
        $quantities = $this->componentQuantities($workorder, $formScope);

        return $quantities === null || isset($quantities[$componentId]);
    }

    /**
     * Picker candidates are not the effective BOM. Expand reachable catalog
     * groups for inspection without changing quantities or print coverage.
     * NULL retains the complete-manual scope. Never traverse parent ASSYs.
     *
     * @return array<int, bool>|null
     */
    public function tdrSelectableComponentIds(Workorder $workorder): ?array
    {
        $quantities = $this->componentQuantities($workorder);
        if ($quantities === null) {
            return null;
        }

        $options = ManualPartGroupOption::query()
            ->whereHas('group', fn ($q) => $q
                ->whereIn('manual_id', $workorder->usedManualIds())
                ->whereIn('type', [ManualPartGroup::TYPE_ASSY, ManualPartGroup::TYPE_ALTERNATIVE, ManualPartGroup::TYPE_OVERSIZE]))
            ->with('coverages')->get()->keyBy('id');
        $byGroup = $options->groupBy('manual_part_group_id');
        $byComponent = $options->whereNotNull('component_id')->groupBy('component_id');
        $result = [];
        $visited = [];
        $componentQueue = array_keys($quantities);
        $optionQueue = array_filter([
            (int) ($workorder->modified_scope_part_group_option_id
                ?: ($workorder->scope_type === Unit::SCOPE_PART_GROUP_OPTION ? $workorder->scope_part_group_option_id : 0)),
        ]);

        while ($componentQueue !== [] || $optionQueue !== []) {
            while ($componentQueue !== []) {
                $id = (int) array_pop($componentQueue);
                if ($id <= 0 || isset($result[$id])) {
                    continue;
                }
                $result[$id] = true;
                foreach ($byComponent->get($id, collect()) as $option) {
                    $optionQueue[] = (int) $option->id;
                }
            }
            if ($optionQueue === []) {
                continue;
            }
            $id = (int) array_pop($optionQueue);
            if (isset($visited[$id]) || ! $options->has($id)) {
                continue;
            }
            $visited[$id] = true;
            $option = $options->get($id);
            foreach ($byGroup->get($option->manual_part_group_id, collect()) as $variant) {
                if (! isset($visited[$variant->id])) {
                    $optionQueue[] = (int) $variant->id;
                }
            }
            $componentQueue[] = (int) $option->component_id;
            // All candidates, including unselected ASSY choice slots, belong
            // in the picker. The effective BOM still uses members() above.
            foreach ($option->coverages as $coverage) {
                $componentQueue[] = (int) $coverage->component_id;
                $optionQueue[] = (int) $coverage->covered_manual_part_group_option_id;
            }
        }

        return $result;
    }

    public function filterTdrComponents(Collection $components, Workorder $workorder): Collection
    {
        $ids = $this->tdrSelectableComponentIds($workorder);

        return $ids === null ? $components->values() : $components
            ->filter(fn (Component $component): bool => isset($ids[(int) $component->id]))->values();
    }

    public function allowsTdrComponent(Workorder $workorder, int $componentId): bool
    {
        $ids = $this->tdrSelectableComponentIds($workorder);

        return $ids === null || isset($ids[$componentId]);
    }

    public function displayLabelForUnit(Unit $unit): string
    {
        $unit->loadMissing(['defaultScopeComponent', 'defaultScopePartGroupOption.group']);

        if ($unit->default_scope_type === Unit::SCOPE_COMPONENT && $unit->defaultScopeComponent) {
            return sprintf(
                'Part: %s · IPL %s',
                trim((string) $unit->defaultScopeComponent->part_number),
                trim((string) $unit->defaultScopeComponent->ipl_num)
            );
        }

        if ($unit->default_scope_type === Unit::SCOPE_PART_GROUP_OPTION && $unit->defaultScopePartGroupOption) {
            $type = strtoupper((string) ($unit->defaultScopePartGroupOption->group?->type ?? 'ASSY'));

            return sprintf(
                '%s: %s · IPL %s',
                $type,
                trim((string) $unit->defaultScopePartGroupOption->part_number),
                trim((string) $unit->defaultScopePartGroupOption->ipl_num)
            );
        }

        return 'Complete Unit';
    }

    public function displayLabelForWorkorder(Workorder $workorder): string
    {
        $workorder->loadMissing(['scopeComponent', 'scopePartGroupOption.group']);

        if ($workorder->scope_type === Unit::SCOPE_COMPONENT && $workorder->scopeComponent) {
            return sprintf(
                'Part: %s · IPL %s',
                trim((string) $workorder->scopeComponent->part_number),
                trim((string) $workorder->scopeComponent->ipl_num)
            );
        }

        if ($workorder->scope_type === Unit::SCOPE_PART_GROUP_OPTION && $workorder->scopePartGroupOption) {
            $type = strtoupper((string) ($workorder->scopePartGroupOption->group?->type ?? 'ASSY'));

            return sprintf(
                '%s: %s · IPL %s',
                $type,
                trim((string) $workorder->scopePartGroupOption->part_number),
                trim((string) $workorder->scopePartGroupOption->ipl_num)
            );
        }

        return 'Complete Unit';
    }

    /** @return array<int, int> */
    private function optionComponentQuantities(int $optionId, ?string $formScope, array $configuredMembers, ?array $kitManualIds = null): array
    {
        $result = [];
        $this->collectOptionComponents($optionId, $formScope, 1, $result, [], $configuredMembers, $kitManualIds);

        return $result;
    }

    /**
     * @param  array<int, int>  $result
     * @param  array<int, bool>  $visited
     */
    private function collectOptionComponents(
        int $optionId,
        ?string $formScope,
        int $multiplier,
        array &$result,
        array $visited,
        array $configuredMembers,
        ?array $kitManualIds
    ): void {
        if (isset($visited[$optionId])) {
            return;
        }
        $visited[$optionId] = true;

        $option = ManualPartGroupOption::query()
            ->with(['group.options', 'coverages'])
            ->find($optionId);
        if (! $option) {
            return;
        }

        if ($kitManualIds !== null && (! $option->group || ! in_array((int) $option->group->manual_id, $kitManualIds, true))) {
            return;
        }

        if ($option->group?->type === ManualPartGroup::TYPE_OVERSIZE) {
            foreach ($option->group->options as $bushingOption) {
                $componentId = (int) ($bushingOption->component_id ?? 0);
                if ($componentId > 0) {
                    $result[$componentId] = max($result[$componentId] ?? 0, max(1, $multiplier));
                }
            }

            return;
        }

        if ($option->component_id) {
            $componentId = (int) $option->component_id;
            $result[$componentId] = max($result[$componentId] ?? 0, max(1, $multiplier));
        }

        $configuration = app(WorkorderAssyConfiguration::class);
        $members = $kitManualIds === null ? $configuration->members($option, $configuredMembers, $formScope)
            : $configuration->kitMembers($option, $configuredMembers);
        foreach ($members as $coverage) {
            $qty = max(1, (int) ($coverage->qty ?? 1)) * max(1, $multiplier);
            if ($coverage->component_id) {
                $componentId = (int) $coverage->component_id;
                $result[$componentId] = max($result[$componentId] ?? 0, $qty);
            }
            if ($coverage->covered_manual_part_group_option_id) {
                $this->collectOptionComponents(
                    (int) $coverage->covered_manual_part_group_option_id,
                    $formScope,
                    $qty,
                    $result,
                    $visited,
                    $configuredMembers,
                    $kitManualIds
                );
            }
        }
    }

}
