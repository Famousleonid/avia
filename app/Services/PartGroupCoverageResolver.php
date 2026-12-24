<?php

namespace App\Services;

use App\Models\Component;
use App\Models\ManualPartGroup;
use App\Models\ManualPartGroupOption;
use App\Models\StdProcess;
use App\Models\Tdr;
use App\Models\Workorder;
use App\Models\WorkorderPartGroupSelection;
use App\Models\WoBushingLine;
use Illuminate\Support\Collection;

class PartGroupCoverageResolver
{
    private ?Workorder $snapshotWorkorder = null;
    private array $snapshotValues = [];

    /** A disposable, read-only calculation; never bind this instance as a singleton. */
    public function forSnapshot(Workorder $workorder): self
    {
        $snapshot = clone $this;
        $snapshot->snapshotWorkorder = $workorder;
        $snapshot->snapshotValues = [];
        return $snapshot;
    }

    private function snapshotValue(Workorder $workorder, string $key, callable $calculate)
    {
        if ($this->snapshotWorkorder !== $workorder) return $calculate();
        if (!array_key_exists($key, $this->snapshotValues)) {
            $this->snapshotValues[$key] = $calculate();
        }
        return $this->snapshotValues[$key];
    }

    /**
     * KIT supply excludes a bundle's own head and shares nested bushing supply
     * across ordered sizes. Other forms retain the full composition.
     * @return array<int, array{covered_qty:int, reason:string, group_id:int, option_id:int}>
     */
    public function coverageForWorkorder(Workorder $workorder, string $scope, bool $excludeSelectedHead = false, bool $includeBushingChoices = true): array
    {
        return $this->snapshotValue($workorder, 'coverage:'.json_encode([$scope, $excludeSelectedHead, $includeBushingChoices]),
            fn () => $this->calculateCoverage($workorder, $scope, $excludeSelectedHead, $includeBushingChoices));
    }

    public function coverageForKit(Workorder $workorder, bool $includeBushingChoices = true, bool $forStdExclusions = false): array
    {
        $coverage = $this->coverageForWorkorder(
            $workorder, ManualPartGroup::SCOPE_PRL, excludeSelectedHead: true, includeBushingChoices: $includeBushingChoices
        );
        if (! $forStdExclusions) {
            return $coverage;
        }

        // ASSY supply satisfies purchasing but preserves the mandatory KIT replacement in STD.
        // Unlimited coverage marks an unselected IPL alternative, which still stays excluded.
        return array_filter($coverage, static fn (array $entry): bool =>
            ! isset($entry['assy_part_number']) || $entry['covered_qty'] === PHP_INT_MAX);
    }

    /** Excluded IPL alternatives when a TDR replacement or Log Card variant is selected. */
    public function unselectedIplVariants(Workorder $workorder): array
    {
        return $this->snapshotValue($workorder, 'automatic', fn () => $this->automaticIplCoverage($workorder));
    }

    /** @return array<int, ManualPartGroupOption> Assembly links keyed by their saved ID. */
    public function prlAssemblyOptions(Workorder $workorder, Collection $orders): array
    {
        $assemblyOrders = $orders->filter(fn (Tdr $order): bool => $order->orderComponentAssembly !== null);
        if ($assemblyOrders->isEmpty()) {
            return [];
        }

        $groups = $this->groups($workorder)->filter(fn (ManualPartGroup $group): bool =>
            $group->type === ManualPartGroup::TYPE_ASSY && $group->appliesTo(ManualPartGroup::SCOPE_PRL)
        );
        $options = $groups->flatMap(fn (ManualPartGroup $group) => $group->options);
        $heads = Component::whereKey($options->pluck('component_id')->filter()->unique()->all())
            ->get(['id', 'manual_id', 'ipl_num', 'part_number'])->keyBy('id');
        $options = $options->filter(fn ($option): bool =>
            $option->component_id === null || $heads->has($option->component_id)
        );
        $matches = [];
        foreach ($assemblyOrders->unique('order_component_assembly_id') as $order) {
            $assembly = $order->orderComponentAssembly;
            $manualId = ($order->orderComponent ?? $order->component)?->manual_id;
            $candidates = $options->filter(fn ($option): bool =>
                (int) $groups->get($option->manual_part_group_id)->manual_id === (int) $manualId
            );
            $linked = $candidates->filter(fn ($option): bool =>
                $option->coverages->contains('legacy_component_assembly_id', $assembly->id)
            );
            $matched = $linked->isNotEmpty() ? $linked : $candidates->filter(function ($option) use ($heads, $assembly, $manualId): bool {
                $head = $heads->get($option->component_id);

                return $head && (int) $head->manual_id === (int) $manualId
                    && filled($assembly->assy_part_number) && filled($assembly->assy_ipl_num)
                    && strcasecmp(trim($head->part_number), trim($assembly->assy_part_number)) === 0
                    && Component::normalizeIpl($head->ipl_num) === Component::normalizeIpl($assembly->assy_ipl_num);
            });
            if ($matched->count() === 1) {
                $matches[$assembly->id] = $matched->first();
            }
        }

        return $matches;
    }

    public function coverageForPrlOrders(Workorder $workorder, Collection $orders, array $assemblyOptions): array
    {
        return $this->calculateCoverage($workorder, ManualPartGroup::SCOPE_PRL, false, $workorder->isOverhaul(), $orders, $assemblyOptions);
    }

    /** Orderable ASSY heads whose configured PRL composition supplies this exact item. */
    public function replacementAssemblyIds(Workorder $workorder, int $componentId): array
    {
        $groups = $this->groups($workorder);
        $assemblies = $groups->filter(fn ($group) => $group->type === ManualPartGroup::TYPE_ASSY
            && $group->appliesTo(ManualPartGroup::SCOPE_PRL));
        if ($assemblies->isEmpty()) {
            return [];
        }
        $selected = $this->explicitSelections($workorder, $assemblies, true);
        $options = $groups->flatMap(fn ($group) => $group->options)->keyBy('id');
        $families = $this->bundleIplFamilies($workorder, $groups);
        $configured = app(WorkorderAssyConfiguration::class)->selectedCoverageIds($workorder);
        $heads = [];
        foreach ($assemblies as $group) {
            foreach ($group->options as $option) {
                if (!$option->component_id || $option->component_id === $componentId
                    || (isset($selected[$group->id]) && $selected[$group->id]['option_id'] !== $option->id)) {
                    continue;
                }
                $supply = [];
                foreach ($this->bundleMembers($option, ManualPartGroup::SCOPE_PRL, $families, $configured) as $member) {
                    $this->expandBundleMember($supply, $member, 1, ManualPartGroup::SCOPE_PRL, '', $group, $option,
                        $groups, $options, [$option->id => true], $families, $configured, true);
                }
                // PHP_INT_MAX is a crossed-out alternative, not physical supply.
                if (isset($supply[$componentId]) && $supply[$componentId]['covered_qty'] < PHP_INT_MAX) {
                    $heads[$option->component_id] = $option->component_id;
                }
            }
        }

        return array_values($heads);
    }

    public function eligibleAssemblyHeads(Workorder $wo, int $componentId): Collection
    {
        $ids = $this->replacementAssemblyIds($wo, $componentId);
        if (!$ids) {
            return collect();
        }
        $heads = Component::whereKey($ids)->whereIn('manual_id', $wo->usedManualIds())->where('np', false)
            ->where('is_bush', false)->orderBy('ipl_num')->orderBy('id')->get();
        $allowed = app(WorkorderPartScopeResolver::class)->filterTdrComponents($heads, $wo);
        $branches = app(ManualIplBranchRuleResolver::class);

        return $allowed->filter(fn ($head) => filled($head->part_number)
            && StdProcess::stdRowEffMatchesUnit((string) $head->eff_code, (string) $wo->unit->eff_code)
            && $branches->allowsComponentForUnit($wo->unit, (string) $head->ipl_num, (int) $head->manual_id));
    }

    /** Scrap only retires the assembly's demand without creating an order or mutating its members. */
    private function scrapOnlyAssemblies(Workorder $wo, Collection $groups): array
    {
        $options = $groups->where('type', ManualPartGroup::TYPE_ASSY)
            ->where('behavior', ManualPartGroup::BEHAVIOR_BUNDLE)
            ->flatMap(fn ($group) => $group->options)->whereNotNull('component_id');
        if ($options->isEmpty()) {
            return [];
        }

        // A replacement order already contributes through the normal order selection.
        $scraps = $wo->tdrs()->where('result_status', Tdr::RESULT_SCRAPPED)
            ->whereNull('replaced_by_tdr_id')->with('component')->get()->groupBy('component_id');
        $retired = [];
        foreach ($scraps as $componentId => $parts) {
            $matches = $options->where('component_id', $componentId);
            if ($matches->isEmpty() && $parts->first()->component?->np) {
                $heads = $this->eligibleAssemblyHeads($wo, $componentId);
                if ($heads->count() > 1) {
                    $heads = $heads->where('part_number', $wo->unit->part_number);
                }
                $matches = $options->whereIn('component_id', $heads->pluck('id'));
            }
            // Never retire all possible assemblies of a shared component.
            if ($matches->count() !== 1) {
                continue;
            }
            $option = $matches->first();
            $qty = $parts->sum(fn ($part) => max(1, (int) $part->qty));
            $retired[$option->id] = [
                'option_id' => $option->id, 'head' => $option->component_id,
                'qty' => ($retired[$option->id]['qty'] ?? 0) + $qty,
            ];
        }
        return $retired;
    }

    private function groups(Workorder $workorder): Collection
    {
        return $this->snapshotValue($workorder, 'groups', fn () => ManualPartGroup::query()
            ->whereIn('manual_id', $workorder->usedManualIds())
            ->with([
                'options.coverages',
                'serviceBulletin:id,ac_mfg_service_bulletin_no,oem_service_bulletin_no',
            ])
            ->get()
            ->keyBy('id'));
    }

    private function calculateCoverage(
        Workorder $workorder, string $scope, bool $excludeSelectedHead, bool $includeBushingChoices,
        ?Collection $prlOrders = null, array $assemblyOptions = []
    ): array
    {
        if (! in_array($scope, ManualPartGroup::validScopes(), true)) {
            throw new \InvalidArgumentException("Invalid part group scope: {$scope}");
        }

        $allGroups = $this->groups($workorder);
        $groups = $allGroups->filter(fn (ManualPartGroup $group): bool => $group->appliesTo($scope));
        $assyOnly = $prlOrders !== null && ! $workorder->isOverhaul();
        if ($assyOnly) {
            $groups = $groups->where('type', ManualPartGroup::TYPE_ASSY);
        }

        $prlOrderedIds = $prlOrders?->map(fn (Tdr $order): int => (int) ($order->order_component_assembly_id
            ? ($assemblyOptions[$order->order_component_assembly_id]->component_id ?? 0)
            : ($order->order_component_id ?? $order->component_id)))->filter()->unique()->all();
        $automaticCoverage = $assyOnly ? [] : ($prlOrderedIds === null
            ? $this->unselectedIplVariants($workorder)
            : $this->automaticIplCoverage($workorder, $prlOrderedIds));
        if ($groups->isEmpty()) {
            return $automaticCoverage;
        }

        $optionsById = $allGroups
            ->flatMap(fn (ManualPartGroup $group) => $group->options)
            ->keyBy('id');

        $selected = $this->explicitSelections($workorder, $groups, $prlOrders !== null);
        $selected = $prlOrders === null
            ? $this->inferSelectionsFromTdrs($workorder, $groups, $selected)
            : $this->inferPrlSelections($prlOrders, $assemblyOptions, $groups, $selected);
        $coverage = ($includeBushingChoices ? $this->bushingCoverageFromLines($workorder, $groups) : []) + $automaticCoverage;
        $iplFamilies = $this->snapshotValue($workorder, 'families', fn () => $this->bundleIplFamilies($workorder, $allGroups));
        $configuredMembers = $this->snapshotValue($workorder, 'configuration', fn () => app(WorkorderAssyConfiguration::class)->selectedCoverageIds($workorder));
        $replacementHeads = [];
        $purchasing = $scope === ManualPartGroup::SCOPE_PRL && ($excludeSelectedHead || $prlOrders !== null);
        if ($purchasing && $selected) {
            $replacementHeads = $this->snapshotValue($workorder, 'scrap-assemblies', function () use ($workorder) {
                // A retained ASSY still supplies its bushings after the serial number is released.
                $orders = $workorder->tdrs()->orderNewRows()->where(fn ($rows) => $rows
                    ->whereHas('replacedParts', fn ($query) => $query->where('result_status', Tdr::RESULT_SCRAPPED)
                        ->whereHas('component', fn ($part) => $part->where('np', true)))
                    ->orWhereIn('tdrs.id', fn ($kept) => $kept->from('tdr_scraps')
                        ->join('tdrs as original', 'original.id', '=', 'tdr_scraps.tdr_id')
                        ->join('components as part', 'part.id', '=', 'original.component_id')
                        ->where('original.workorder_id', $workorder->id)->where('part.np', true)
                        ->where('tdr_scraps.undo_order_action', 'keep')->select('tdr_scraps.replacement_id')))
                    ->with(['orderComponentAssembly', 'component', 'orderComponent',
                        'replacedParts' => fn ($rows) => $rows->where('result_status', Tdr::RESULT_SCRAPPED)
                            ->select('id', 'replaced_by_tdr_id', 'qty')])->get();
                $legacy = $this->prlAssemblyOptions($workorder, $orders);
                $allocated = [];
                foreach ($orders as $order) {
                    $head = $order->order_component_assembly_id
                        ? ($legacy[$order->order_component_assembly_id]->component_id ?? null)
                        : $order->order_component_id;
                    if ($head) {
                        $allocated[$head] = ($allocated[$head] ?? 0)
                            + $order->replacedParts->sum(fn ($row) => max(1, (int) $row->qty));
                    }
                }
                return $allocated;
            });
        }
        if ($purchasing) {
            $retired = $this->snapshotValue($workorder, 'scrap-only-assemblies',
                fn () => $this->scrapOnlyAssemblies($workorder, $groups));
            foreach ($retired as $item) {
                $groupId = $optionsById[$item['option_id']]->manual_part_group_id;
                $existing = $selected[$groupId] ?? null;
                if ($existing && $existing['option_id'] !== $item['option_id']) {
                    continue;
                }
                // An unallocated ASSY may already cover this demand. Only allocations
                // to other scrapped serials are known to be separate units.
                $allocated = $replacementHeads[$item['head']] ?? 0;
                $item['qty'] = max($existing['qty'] ?? 0, $allocated + $item['qty']);
                $item['scrap_only'] = !$allocated;
                $selected[$groupId] = $item;
                $replacementHeads[$item['head']] = $allocated;
            }
        }
        $selectedBushingQuantities = ($excludeSelectedHead || $replacementHeads)
            ? WoBushingLine::query()->where(function ($query) use ($workorder): void {
                $query->where('workorder_id', $workorder->id)
                    ->orWhereHas('woBushing', fn ($bushing) => $bushing->where('workorder_id', $workorder->id));
            })->where('do_not_order', false)->where('selection_active', true)->get()->groupBy('component_id')
                ->map(fn ($lines): int => $lines->sum(fn ($line): int => max(1, (int) $line->qty)))->all()
            : [];

        $replacementGroups = $replacementHeads
            ? $this->withReferencedBushingSizes($allGroups, array_keys($selectedBushingQuantities)) : $allGroups;
        $orderedAssemblies = [];
        foreach ($selected as $groupId => $selection) {
            /** @var ManualPartGroup|null $group */
            $group = $groups->get((int) $groupId);
            if (! $group) {
                continue;
            }

            /** @var ManualPartGroupOption|null $option */
            $option = $group->options->firstWhere('id', (int) $selection['option_id']);
            if (! $option) {
                continue;
            }

            // Bushing groups are quantity pools, not choose-one groups. Their
            // selected sizes are resolved together from WoBushingLine below.
            if ($group->type === ManualPartGroup::TYPE_OVERSIZE) {
                continue;
            }

            $selectionQty = max(1, (int) $selection['qty']);
            $reason = ($selection['scrap_only'] ?? false)
                ? 'Scrapped with ASSY '.$option->part_number
                : $this->coverageReason($group, $option);

            if ($group->behavior === ManualPartGroup::BEHAVIOR_CHOOSE_ONE) {
                foreach ($group->options as $candidate) {
                    $componentId = (int) ($candidate->component_id ?? 0);
                    if ($componentId <= 0 || $candidate->id === $option->id) {
                        continue;
                    }

                    $this->addCoverage($coverage, $componentId, PHP_INT_MAX, $reason, $group, $option);
                }

                continue;
            }

            $reconcileAssy = $prlOrders !== null && $group->type === ManualPartGroup::TYPE_ASSY && $option->component_id;
            $isReplacement = isset($replacementHeads[$option->component_id]);
            $bundleGroups = $isReplacement ? $replacementGroups : $allGroups;
            $demand = $excludeSelectedHead || $isReplacement ? $selectedBushingQuantities : [];
            $members = $this->bundleMembers($option, $scope, $iplFamilies, $configuredMembers);
            $expand = function (array &$target, int $qty) use ($members, $scope, $reason, $group, $option,
                $bundleGroups, $optionsById, $iplFamilies, $configuredMembers, $excludeSelectedHead, $reconcileAssy, $demand) {
                foreach ($members as $member) {
                    $this->expandBundleMember($target, $member, $qty, $scope, $reason, $group, $option,
                        $bundleGroups, $optionsById, [(int) $option->id => true], $iplFamilies, $configuredMembers,
                        $excludeSelectedHead || $reconcileAssy, $demand);
                }
            };
            if ($reconcileAssy) {
                $unitSupply = [];
                $expand($unitSupply, 1);
                $orderedAssemblies[] = ['option' => $option, 'qty' => $selectionQty, 'supplied' => $unitSupply, 'expand' => $expand];
            } else {
                $expand($coverage, $selectionQty);
            }
        }
        $this->addPrlAssemblySupply($coverage, $orderedAssemblies);

        return $assyOnly
            ? $coverage
            : $this->excludeBundleIplAlternatives($workorder, $groups, $coverage, $prlOrderedIds);
    }

    /** Resolve an ungrouped size only by its exact, unique original IPL in the same manual.
     * Never change the catalogue or the cached groups used for other orders and STD. */
    private function withReferencedBushingSizes(Collection $groups, array $ids): Collection
    {
        $assigned = $groups->flatMap(fn ($group) => $group->options->pluck('component_id'))->all();
        $loose = array_diff($ids, $assigned);
        if (!$loose) {
            return $groups;
        }
        $originals = [];
        foreach ($groups->where('type', ManualPartGroup::TYPE_OVERSIZE) as $group) {
            foreach ($group->options->where('option_kind', 'original') as $original) {
                $originals[$group->manual_id][strtoupper(trim((string) $original->ipl_num))][] = $group->id;
            }
        }
        $result = clone $groups;
        foreach (Component::whereKey($loose)->where('is_bush', true)->get(['id', 'manual_id', 'bush_ipl_num']) as $size) {
            $ipl = strtoupper(trim((string) $size->bush_ipl_num));
            $matches = $originals[$size->manual_id][$ipl] ?? [];
            if ($ipl === '' || count($matches) !== 1) {
                continue;
            }
            $group = clone $result->get($matches[0]);
            $options = clone $group->options;
            $options->push(new ManualPartGroupOption(['component_id' => $size->id]));
            $result->put($group->id, $group->setRelation('options', $options));
        }
        return $result;
    }

    private function inferPrlSelections(Collection $orders, array $assemblyOptions, Collection $groups, array $explicit): array
    {
        $optionsByComponent = $groups->reject(fn ($group) => $group->type === ManualPartGroup::TYPE_OVERSIZE)
            ->flatMap(fn ($group) => $group->options)->whereNotNull('component_id')->groupBy('component_id');
        $selected = $explicit;
        foreach ($orders as $order) {
            $assemblyId = $order->order_component_assembly_id;
            $options = $assemblyId
                ? collect([$assemblyOptions[$assemblyId] ?? null])->filter()
                : $optionsByComponent->get($order->order_component_id ?? $order->component_id, []);
            foreach ($options as $option) {
                $groupId = $option->manual_part_group_id;
                if (isset($explicit[$groupId]) || (isset($selected[$groupId]) && $selected[$groupId]['option_id'] !== $option->id)) {
                    continue;
                }
                $selected[$groupId] = [
                    'option_id' => $option->id,
                    'qty' => ($selected[$groupId]['qty'] ?? 0) + max(1, (int) $order->qty),
                ];
            }
        }

        return $selected;
    }

    private function addPrlAssemblySupply(array &$coverage, array $assemblies): void
    {
        while ($assemblies !== []) {
            $processed = false;
            foreach ($assemblies as $index => $assembly) {
                ['option' => $option, 'qty' => $qty] = $assembly;
                $head = $option->component_id;
                // Apply parent supply first, then expand only the still-needed child assemblies.
                $hasPendingParent = collect($assemblies)->except($index)->contains(fn (array $other): bool =>
                    isset($other['supplied'][$head]) && $other['supplied'][$head]['covered_qty'] < PHP_INT_MAX
                );
                if ($hasPendingParent) {
                    continue;
                }
                $covered = $coverage[$head]['covered_qty'] ?? 0;
                $needed = max(0, $qty - ($covered === PHP_INT_MAX ? 0 : $covered));
                if ($needed > 0) {
                    // Allocate actual supply once across all chosen sizes, after parent ASSY deductions.
                    $assembly['expand']($coverage, $needed);
                }
                unset($assemblies[$index]);
                $processed = true;
            }
            if (! $processed) {
                // Cyclic catalogue data is insufficient to deduct any of these pending orders.
                return;
            }
        }
    }

    /**
     * Receiving a part through an ordered bundle is also an order of its IPL
     * position. Exact composition flags restrict supplied P/Ns, not exclusion
     * of unselected letter variants in the work lists.
     */
    private function excludeBundleIplAlternatives(Workorder $workorder, Collection $groups, array $coverage, ?array $orderedIds = null): array
    {
        $supplied = collect($coverage)->filter(fn (array $entry): bool =>
            $entry['covered_qty'] > 0 && $entry['covered_qty'] < PHP_INT_MAX
            && $groups->get((int) $entry['group_id'])?->behavior === ManualPartGroup::BEHAVIOR_BUNDLE
        );
        if ($supplied->isEmpty()) {
            return $coverage;
        }

        // Bushings have a separate Original/Oversize quantity-pool rule.
        $bushingIds = $groups->where('type', ManualPartGroup::TYPE_OVERSIZE)
            ->flatMap(fn ($group) => $group->options->pluck('component_id'))->filter();
        $parts = \App\Models\Component::whereIn('manual_id', $workorder->usedManualIds())
            ->whereNotIn('id', \App\Models\Component::query()->bushingCandidates()->select('components.id'))
            ->whereNotIn('id', $bushingIds)
            ->get(['id', 'manual_id', 'ipl_num']);
        $orderedIds ??= Tdr::where('workorder_id', $workorder->id)->whereNotNull('order_component_id')
            ->pluck('order_component_id')->map(fn ($id) => (int) $id)->all();

        foreach ($parts->groupBy(function ($part): string {
            $ipl = PartVariantGrouping::iplFamily((string) $part->ipl_num);
            return $part->manual_id.'|'.($ipl !== '' ? $ipl : 'component-'.$part->id);
        }) as $family) {
            $member = $family->first(fn ($part): bool => $supplied->has((int) $part->id));
            if (! $member) {
                continue;
            }
            foreach ($family as $variant) {
                $id = (int) $variant->id;
                if (isset($coverage[$id]) || in_array($id, $orderedIds, true)) {
                    continue;
                }
                $coverage[$id] = array_replace($supplied->get((int) $member->id), [
                    'covered_qty' => PHP_INT_MAX,
                    'reason' => 'IPL alternative not selected; '.$supplied->get((int) $member->id)['reason'],
                ]);
            }
        }

        return $coverage;
    }

    /** Letter suffixes are variants of one IPL position, without a manual group. */
    private function automaticIplCoverage(Workorder $workorder, ?array $orderedIds = null): array
    {
        $orderedIds ??= Tdr::where('workorder_id', $workorder->id)->whereNotNull('order_component_id')
            ->pluck('order_component_id')->map(fn ($id) => (int) $id)->all();
        $logCardData = \App\Models\LogCard::where('workorder_id', $workorder->id)->value('component_data');
        $logCardRows = is_string($logCardData) ? json_decode($logCardData, true) : $logCardData;
        $positionedManuals = collect(is_array($logCardRows) ? $logCardRows : [])
            ->filter(fn ($row) => is_array($row) && filled($row['log_card_position'] ?? null) && ! empty($row['component_id']))
            ->pluck('manual_id')->map(fn ($id) => (int) $id)->unique();
        $positionedManuals = $positionedManuals->diff([(int) ($workorder->unit?->manual_id ?? 0)]);
        $logCardIds = collect(is_array($logCardRows) ? $logCardRows : [])
            ->filter(fn ($row): bool => is_array($row) && ! empty($row['included']) && ! empty($row['component_id']))
            ->pluck('component_id')->map(fn ($id) => (int) $id)->unique()->all();
        if ($orderedIds === [] && $logCardIds === []) {
            return [];
        }
        $parts = \App\Models\Component::whereIn('manual_id', $workorder->usedManualIds())
            ->whereNotIn('id', \App\Models\Component::query()->bushingCandidates()->select('components.id'))
            ->get(['id', 'manual_id', 'ipl_num', 'part_number']);
        $coverage = [];
        foreach ($parts->groupBy(fn ($p) => $p->manual_id.'|'.PartVariantGrouping::iplFamily($p->ipl_num)) as $family) {
            // This resolver subtracts variants globally. A replacement in one child position
            // cannot establish which variants remain valid in the other position.
            if ($positionedManuals->contains((int) $family->first()->manual_id)) {
                continue;
            }
            $selected = $family->whereIn('id', $orderedIds);
            // A replacement ordered in TDR takes precedence over the received
            // Log Card variant. Otherwise use the actual installed variant.
            if ($selected->isEmpty()) {
                $selected = $family->whereIn('id', $logCardIds);
            }
            if ($selected->isEmpty()) {
                continue;
            }
            foreach ($family->whereNotIn('id', $selected->pluck('id')->all()) as $part) {
                $coverage[(int) $part->id] = [
                    'covered_qty' => PHP_INT_MAX, 'group_id' => 0, 'option_id' => 0,
                    'reason' => 'IPL alternative not selected; selected P/N: '.$selected->pluck('part_number')->implode(', '),
                ];
            }
        }
        return $coverage;
    }

    /** @param Collection<int, ManualPartGroup> $groups */
    private function explicitSelections(Workorder $workorder, Collection $groups, bool $activeComponentsOnly = false): array
    {
        return WorkorderPartGroupSelection::query()
            ->where('workorder_id', $workorder->id)
            ->whereIn('manual_part_group_id', $groups->keys()->all())
            ->when($activeComponentsOnly, fn ($query) => $query->whereHas('option', fn ($option) =>
                $option->where(fn ($part) => $part->whereNull('component_id')->orWhereHas('component'))
            ))
            ->get()
            ->mapWithKeys(fn (WorkorderPartGroupSelection $selection): array => [
                (int) $selection->manual_part_group_id => [
                    'option_id' => (int) $selection->manual_part_group_option_id,
                    'qty' => max(1, (int) $selection->qty),
                ],
            ])
            ->all();
    }

    /**
     * Ordering an option component in TDR activates its group for that WO.
     * Legacy component-assembly links remain supported without rewriting history.
     *
     * @param Collection<int, ManualPartGroup> $groups
     */
    private function inferSelectionsFromTdrs(Workorder $workorder, Collection $groups, array $selected): array
    {
        $assemblyOptionByLegacyId = [];
        $optionByComponentId = [];

        foreach ($groups as $group) {
            foreach ($group->options as $option) {
                if ($group->type !== ManualPartGroup::TYPE_OVERSIZE
                    && (int) ($option->component_id ?? 0) > 0) {
                    $optionByComponentId[(int) $option->component_id][] = [$group, $option];
                }
                foreach ($option->coverages as $coverage) {
                    if ((int) ($coverage->legacy_component_assembly_id ?? 0) > 0) {
                        $assemblyOptionByLegacyId[(int) $coverage->legacy_component_assembly_id] = [$group, $option];
                    }
                }
            }
        }

        Tdr::query()
            ->where('workorder_id', $workorder->id)
            ->where(function ($query): void {
                $query->whereNotNull('order_component_id')
                    ->orWhereNotNull('order_component_assembly_id');
            })
            ->get(['order_component_id', 'order_component_assembly_id', 'qty'])
            ->each(function (Tdr $tdr) use (&$selected, $assemblyOptionByLegacyId, $optionByComponentId): void {
                $matches = [];
                $assemblyId = (int) ($tdr->order_component_assembly_id ?? 0);
                if ($assemblyId > 0 && isset($assemblyOptionByLegacyId[$assemblyId])) {
                    $matches[] = $assemblyOptionByLegacyId[$assemblyId];
                }

                $componentId = (int) ($tdr->order_component_id ?? 0);
                foreach ($optionByComponentId[$componentId] ?? [] as $match) {
                    $matches[] = $match;
                }

                foreach ($matches as [$group, $option]) {
                    if (isset($selected[$group->id])) {
                        continue;
                    }
                    $selected[(int) $group->id] = [
                        'option_id' => (int) $option->id,
                        'qty' => max(1, (int) ($tdr->qty ?? 1)),
                    ];
                }
            });

        return $selected;
    }

    /** @param Collection<int, ManualPartGroup> $groups */
    private function bushingCoverageFromLines(Workorder $workorder, Collection $groups): array
    {
        $coverage = [];
        $optionsByComponentId = [];
        foreach ($groups->where('type', ManualPartGroup::TYPE_OVERSIZE) as $group) {
            foreach ($group->options as $option) {
                $componentId = (int) ($option->component_id ?? 0);
                if ($componentId > 0) {
                    $optionsByComponentId[$componentId][] = [$group, $option];
                }
            }
        }

        if ($optionsByComponentId === []) {
            return $coverage;
        }

        $selectedComponentIdsByGroup = [];
        WoBushingLine::query()
            ->where(function ($query) use ($workorder): void {
                $query->where('workorder_id', $workorder->id)
                    ->orWhereHas('woBushing', fn ($woBushing) => $woBushing->where('workorder_id', $workorder->id));
            })
            ->where('do_not_order', false)
            ->whereIn('component_id', array_keys($optionsByComponentId))
            ->get(['component_id', 'qty'])
            ->each(function (WoBushingLine $line) use (&$selectedComponentIdsByGroup, $optionsByComponentId): void {
                foreach ($optionsByComponentId[(int) $line->component_id] ?? [] as [$group, $option]) {
                    $selectedComponentIdsByGroup[(int) $group->id][(int) $option->component_id] = true;
                }
            });

        foreach ($groups->where('type', ManualPartGroup::TYPE_OVERSIZE) as $group) {
            $selectedComponentIds = $selectedComponentIdsByGroup[(int) $group->id] ?? [];
            if ($selectedComponentIds === []) {
                continue;
            }

            $selectedOptions = $group->options
                ->filter(fn (ManualPartGroupOption $option): bool => isset($selectedComponentIds[(int) $option->component_id]));
            $referenceOption = $selectedOptions->first();
            if (! $referenceOption) {
                continue;
            }

            $selectedPartNumbers = $selectedOptions
                ->pluck('part_number')
                ->map(fn ($partNumber): string => trim((string) $partNumber))
                ->filter()
                ->unique()
                ->implode(', ');
            $reason = trim('Bushing size not selected; ordered P/N '.$selectedPartNumbers);

            foreach ($group->options as $candidate) {
                $componentId = (int) ($candidate->component_id ?? 0);
                if ($componentId <= 0 || isset($selectedComponentIds[$componentId])) {
                    continue;
                }

                $this->addCoverage($coverage, $componentId, PHP_INT_MAX, $reason, $group, $referenceOption);
            }
        }

        return $coverage;
    }

    /** Ordinary letter variants share a position, never a P/N or another manual. */
    private function bundleIplFamilies(Workorder $workorder, Collection $groups): array
    {
        return $this->bundleIplFamiliesForManuals($workorder->usedManualIds(), $groups);
    }

    /** Shared by coverage and Log Card composition; explicit subsets stay restricted. */
    public function bundleIplFamiliesForManuals(array $manualIds, Collection $groups): array
    {
        $bushingIds = $groups->where('type', ManualPartGroup::TYPE_OVERSIZE)
            ->flatMap(fn ($group) => $group->options->pluck('component_id'))->filter()->all();
        $parts = \App\Models\Component::whereIn('manual_id', $manualIds)
            ->where('is_bush', false)->whereNotIn('id', $bushingIds)
            ->get(['id', 'manual_id', 'ipl_num']);
        $explicitAlternatives = $groups->where('type', ManualPartGroup::TYPE_ALTERNATIVE)
            ->map(fn ($group) => $group->options->pluck('component_id')->filter()->map(fn ($id) => (int) $id)->all());
        $families = [];
        foreach ($parts->groupBy(function ($part): string {
            $ipl = PartVariantGrouping::iplFamily((string) $part->ipl_num);
            return $part->manual_id.'|'.($ipl !== '' ? $ipl : 'component-'.$part->id);
        }) as $family) {
            $ids = $family->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            // A deliberately restricted subset (e.g. A/B versus C/D) is not
            // permission to cross-cover the other configuration's variants.
            $restricted = $explicitAlternatives->contains(function ($optionIds) use ($ids): bool {
                $overlap = array_intersect($ids, $optionIds);
                return $overlap !== [] && count($overlap) < count($ids);
            });
            foreach ($ids as $id) {
                $families[$id] = $restricted ? [$id] : $ids;
            }
        }
        return $families;
    }

    /** Count directly listed letter variants once per assembly, not once per P/N.
     * Separate nested assembly occurrences remain additive.
     */
    private function bundleMembers(ManualPartGroupOption $option, string $scope, array $families, array $configuredMembers): Collection
    {
        return app(WorkorderAssyConfiguration::class)->members($option, $configuredMembers, $scope)
            ->groupBy(function ($member) use ($families): string {
                $id = (int) $member->component_id;
                return $member->expandsIplFamily() && isset($families[$id])
                    ? 'ipl:'.$families[$id][0] : 'member:'.$member->id;
            })
            ->map(fn ($members) => $members->sortByDesc('qty')->first())->values();
    }

    private function expandBundleMember(
        array &$coverage,
        $member,
        int $parentQty,
        string $scope,
        string $reason,
        ManualPartGroup $selectedGroup,
        ManualPartGroupOption $selectedOption,
        Collection $groups,
        Collection $optionsById,
        array $optionPath,
        array $iplFamilies,
        array $configuredMembers,
        bool $excludeSelectedHead = false,
        array $selectedBushingQuantities = []
    ): void {
        if (! $member->appliesTo($scope)) {
            return;
        }

        $memberQty = max(1, (int) $member->qty) * max(1, $parentQty);
        $componentId = (int) ($member->component_id ?? 0);
        if ($componentId > 0) {
            // The head of a nested ASSY is the chosen physical P/N, not the
            // entire letter family of other possible child assemblies.
            $owningOption = $optionsById->get((int) $member->manual_part_group_option_id);
            $isAssyHead = $componentId === (int) ($owningOption?->component_id ?? 0)
                && $groups->get((int) ($owningOption?->manual_part_group_id ?? 0))?->type === ManualPartGroup::TYPE_ASSY;
            $memberIds = $member->expandsIplFamily() && ! $isAssyHead
                ? ($iplFamilies[$componentId] ?? [$componentId]) : [$componentId];
            foreach ($memberIds as $variantId) {
                // A selected bundle is the supply, not a duplicate of itself.
                // Do not erase coverage from a different/nested assembly.
                if ($excludeSelectedHead && count($optionPath) === 1
                    && $variantId === (int) $selectedOption->component_id) {
                    continue;
                }
                $this->addCoverage($coverage, $variantId, $memberQty, $reason, $selectedGroup, $selectedOption);
            }
            if ($isAssyHead) {
                foreach ($iplFamilies[$componentId] ?? [] as $variantId) {
                    if ($variantId !== $componentId) {
                        $this->addCoverage($coverage, $variantId, PHP_INT_MAX,
                            'IPL alternative not selected; included ASSY P/N '.$owningOption->part_number,
                            $selectedGroup, $selectedOption);
                    }
                }
            }

            return;
        }

        $coveredOptionId = (int) ($member->covered_manual_part_group_option_id ?? 0);
        /** @var ManualPartGroupOption|null $coveredOption */
        $coveredOption = $optionsById->get($coveredOptionId);
        if (! $coveredOption || isset($optionPath[$coveredOptionId])) {
            return;
        }

        /** @var ManualPartGroup|null $coveredGroup */
        $coveredGroup = $groups->get((int) $coveredOption->manual_part_group_id);
        if (! $coveredGroup) {
            return;
        }

        if ($coveredGroup->type === ManualPartGroup::TYPE_OVERSIZE) {
            $selectedSizes = $coveredGroup->options->filter(fn ($option): bool => isset($selectedBushingQuantities[(int) $option->component_id]));
            $sharedSupply = $memberQty;
            foreach ($coveredGroup->options->sortBy('component_id') as $bushingOption) {
                $bushingComponentId = (int) ($bushingOption->component_id ?? 0);
                if ($bushingComponentId <= 0) {
                    continue;
                }

                $coveredQty = $memberQty;
                if ($selectedSizes->isNotEmpty()) {
                    // One supplied family quantity is shared by the chosen sizes.
                    // Existing coverage from other bundles also consumes demand.
                    $demand = $selectedBushingQuantities[$bushingComponentId] ?? 0;
                    $remaining = max(0, $demand - ($coverage[$bushingComponentId]['covered_qty'] ?? 0));
                    $coveredQty = min($sharedSupply, $remaining);
                    $sharedSupply -= $coveredQty;
                    if ($coveredQty === 0) continue;
                }

                $this->addCoverage(
                    $coverage,
                    $bushingComponentId,
                    $coveredQty,
                    $reason,
                    $selectedGroup,
                    $selectedOption
                );
            }

            return;
        }

        if ($coveredGroup->type === ManualPartGroup::TYPE_ALTERNATIVE) {
            $coveredIds = [];
            foreach ($coveredGroup->options as $alternativeOption) {
                $alternativeComponentId = (int) ($alternativeOption->component_id ?? 0);
                if ($alternativeComponentId <= 0) {
                    continue;
                }

                foreach ($iplFamilies[$alternativeComponentId] ?? [$alternativeComponentId] as $variantId) {
                    if (! isset($coveredIds[$variantId])) {
                        $this->addCoverage($coverage, $variantId, $memberQty, $reason, $selectedGroup, $selectedOption);
                        $coveredIds[$variantId] = true;
                    }
                }
            }

            return;
        }

        if ($coveredGroup->type !== ManualPartGroup::TYPE_ASSY) {
            return;
        }

        $optionPath[$coveredOptionId] = true;

        foreach ($this->bundleMembers($coveredOption, $scope, $iplFamilies, $configuredMembers) as $nestedMember) {
            $this->expandBundleMember(
                $coverage,
                $nestedMember,
                $memberQty,
                $scope,
                $reason,
                $selectedGroup,
                $selectedOption,
                $groups,
                $optionsById,
                $optionPath,
                $iplFamilies,
                $configuredMembers,
                $excludeSelectedHead,
                $selectedBushingQuantities
            );
        }
    }

    private function coverageReason(ManualPartGroup $group, ManualPartGroupOption $option): string
    {
        $partNumber = trim((string) $option->part_number);

        if ($group->type === ManualPartGroup::TYPE_KIT) {
            return trim('Included in KIT '.$partNumber);
        }

        if ($group->type === ManualPartGroup::TYPE_ASSY) {
            return trim('Included in ASSY '.$partNumber);
        }

        return trim('Alternative not selected; selected P/N '.$partNumber);
    }

    private function addCoverage(
        array &$coverage,
        int $componentId,
        int $qty,
        string $reason,
        ManualPartGroup $group,
        ManualPartGroupOption $option
    ): void {
        if (! isset($coverage[$componentId])) {
            $coverage[$componentId] = [
                'covered_qty' => 0,
                'reason' => $reason,
                'group_id' => (int) $group->id,
                'option_id' => (int) $option->id,
                'assy_part_number' => $group->type === ManualPartGroup::TYPE_ASSY
                    ? (string) $option->part_number : null,
            ];
        }

        $coverage[$componentId]['covered_qty'] = $qty === PHP_INT_MAX
            || $coverage[$componentId]['covered_qty'] === PHP_INT_MAX
            ? PHP_INT_MAX
            : min(PHP_INT_MAX, $coverage[$componentId]['covered_qty'] + $qty);
    }
}
