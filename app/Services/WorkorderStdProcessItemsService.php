<?php

namespace App\Services;

use App\Models\Code;
use App\Models\Component;
use App\Models\Manual;
use App\Models\ManualPartGroup;
use App\Models\Necessary;
use App\Models\StdProcess;
use App\Models\Tdr;
use App\Models\Workorder;
use App\Models\WorkorderStdAdjustment;
use App\Models\WorkorderStdProcessItem;
use App\Services\ManualIplBranchRuleResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class WorkorderStdProcessItemsService
{
    private const KIT_TYPES = [StdProcess::STD_NDT, StdProcess::STD_CAD, StdProcess::STD_PAINT];

    private ?Workorder $snapshotWorkorder = null;
    private bool $snapshotPrepared = false;
    private ?PartGroupCoverageResolver $snapshotCoverage = null;
    private ?PartVariantGrouping $snapshotGrouping = null;
    private ?\Closure $snapshotKitQuantities = null;

    public function forSnapshot(Workorder $workorder, PartGroupCoverageResolver $coverage, PartVariantGrouping $grouping, \Closure $kitQuantities): self
    {
        $snapshot = clone $this;
        $snapshot->snapshotWorkorder = $workorder;
        $snapshot->snapshotPrepared = false;
        $snapshot->snapshotCoverage = $coverage;
        $snapshot->snapshotGrouping = $grouping;
        $snapshot->snapshotKitQuantities = $kitQuantities;
        return $snapshot;
    }

    /**
     * Rebuild one workorder's reduced STD list from component flags minus current TDR exclusions.
     * Preview retains fully excluded rows in memory only, without changing the stored work list.
     * @return array<int, array<string, mixed>>
     */
    public function rebuild(Workorder $workorder, bool $previewExcluded = false, string|array|null $previewStd = null): array
    {
        $requestedTypes = $previewStd === null ? StdProcess::validStdValues() : array_unique((array) $previewStd);
        if ($previewStd !== null) {
            if (!$previewExcluded) throw new \InvalidArgumentException('A scoped STD preview must be read-only.');
            foreach ($requestedTypes as $type) StdProcess::assertValidStd($type);
        }
        if ($workorder->relationLoaded('unit')
            && (int) ($workorder->unit?->id ?? 0) !== (int) $workorder->unit_id) {
            $workorder->unsetRelation('unit');
        }
        if ($workorder->relationLoaded('instruction')
            && (int) ($workorder->instruction?->id ?? 0) !== (int) $workorder->instruction_id) {
            $workorder->unsetRelation('instruction');
        }

        $workorder->loadMissing(['unit.manuals', 'instruction']);
        $branchResolver = app(ManualIplBranchRuleResolver::class);

        return DB::transaction(function () use ($workorder, $branchResolver, $previewExcluded, $requestedTypes): array {
            if (! $previewExcluded) {
                WorkorderStdProcessItem::query()
                    ->where('workorder_id', $workorder->id)
                    ->delete();
            }

            $manualIds = $workorder->usedManualIds();
            if ($manualIds === []) {
                return [];
            }

            $manualsById = Manual::query()
                ->whereIn('id', $manualIds)
                ->get()
                ->keyBy(fn (Manual $manual): int => (int) $manual->id);
            [$excludedQtyByComponent, $excludedQtyByBaseIpl] = $this->excludedQuantities($workorder);
            $excludedQtyByAlternative = $this->excludedQtyByAlternative($excludedQtyByComponent, $manualIds);
            $reviewPaint = $workorder->usesStdReview() && in_array(StdProcess::STD_PAINT, $requestedTypes, true);
            $paintOrders = $reviewPaint ? $this->purchaseExclusions($workorder, $manualIds) : [];
            $now = now();
            $insertRows = [];
            $sortOrderByStd = array_fill_keys(StdProcess::validStdValues(), 1);
            $scopeResolver = app(WorkorderPartScopeResolver::class);
            $coverageResolver = $this->snapshotWorkorder === $workorder
                ? $this->snapshotCoverage
                : app(PartGroupCoverageResolver::class);
            $unselectedIplVariants = $coverageResolver->unselectedIplVariants($workorder);

            foreach ($manualIds as $manualId) {
                /** @var Manual|null $manual */
                $manual = $manualsById->get($manualId);
                if (! $manual) {
                    continue;
                }

                if (! $previewExcluded) {
                    StdProcess::syncFromComponentFlagsForManualWhenCountsDiffer($manual);
                }

                foreach ($requestedTypes as $std) {
                    [$byComponent, $byIpl, $byAlternative] = $reviewPaint && $std === StdProcess::STD_PAINT
                        ? $paintOrders : [$excludedQtyByComponent, $excludedQtyByBaseIpl, $excludedQtyByAlternative];
                    $scopeQuantities = $scopeResolver->componentQuantities($workorder, $std);
                    $scopeComponentIds = $scopeQuantities !== null ? array_keys($scopeQuantities) : null;
                    $manualRows = $this->manualStdRowsForManualStd($manualId, $std);
                    $flagColumn = $this->componentFlagColumnForStd($std);

                    $eligibleRows = [];

                    foreach ($manualRows as $manualRow) {
                        $component = $manualRow->component;
                        if (! $component || ! (bool) $component->{$flagColumn}) {
                            continue;
                        }

                        if ($scopeComponentIds !== null
                            && ! in_array((int) $component->id, $scopeComponentIds, true)) {
                            continue;
                        }

                        if (! $branchResolver->allowsComponentForUnit($workorder->unit, (string) ($component->ipl_num ?? ''), $manualId)) {
                            continue;
                        }

                        $rowEff = $manualRow->eff_code ?? $component->eff_code;
                        $sideExclusion = '';
                        if (! StdProcess::stdRowEffMatchesUnit($rowEff, (string) ($workorder->unit->eff_code ?? ''))) {
                            $sideExclusion = $previewExcluded && in_array($std, [StdProcess::STD_NDT, StdProcess::STD_CAD], true)
                                ? $this->oppositeSideReason($rowEff, (string) $workorder->unit->eff_code)
                                : '';
                            if ($sideExclusion === '') {
                                continue;
                            }
                        }

                        $eligibleRows[] = [
                            'manual_row' => $manualRow,
                            'component' => $component,
                            'row_eff' => $rowEff,
                            'side_exclusion_reason' => $sideExclusion,
                        ];
                    }

                    // Opposite-side preview rows must not displace a universal working row.
                    $workingRows = array_values(array_filter($eligibleRows, fn (array $row) => $row['side_exclusion_reason'] === ''));
                    $sideRows = array_values(array_filter($eligibleRows, fn (array $row) => $row['side_exclusion_reason'] !== ''));
                    $eligibleRows = array_merge(
                        $this->preferEffSpecificVariants($workingRows, $unselectedIplVariants),
                        $this->preferEffSpecificVariants($sideRows, $unselectedIplVariants)
                    );
                    foreach ($eligibleRows as $eligibleRow) {
                        /** @var StdProcess $manualRow */
                        $manualRow = $eligibleRow['manual_row'];
                        /** @var Component $component */
                        $component = $eligibleRow['component'];
                        $rowEff = $eligibleRow['row_eff'];

                        // Use the received quantities when the workorder has an explicit scope.
                        $baseQty = $scopeQuantities !== null
                            ? max(1, (int) ($scopeQuantities[(int) $component->id] ?? 1))
                            : $this->baseQty($component, $manualRow);
                        $excludedSourceQty = $this->excludedPartQuantity($component, $manualId, $std, $byComponent, $byIpl, $byAlternative);

                        $excludedQty = min($baseQty, $excludedSourceQty);
                        $remainingQty = $baseQty - $excludedQty;
                        if ($eligibleRow['side_exclusion_reason'] !== '') {
                            $remainingQty = 0;
                        }

                        if ($remainingQty <= 0 && ! $previewExcluded) {
                            continue;
                        }

                        $insertRows[] = [
                            'workorder_id' => $workorder->id,
                            'manual_id' => $manualId,
                            'component_id' => $component->id,
                            'std_process_id' => $manualRow?->id,
                            'std_type' => $std,
                            'ipl_num' => (string) ($component->ipl_num ?? ''),
                            'part_number' => (string) ($component->part_number ?? ''),
                            'description' => (string) ($component->name ?? ''),
                            'process' => (string) $manualRow->process,
                            'base_qty' => $baseQty,
                            'excluded_qty' => $excludedQty,
                            'remaining_qty' => $remainingQty,
                            'manual' => (string) ($component->manual?->number ?? $manual->number ?? ''),
                            'eff_code' => StdProcess::normalizeEffCodeForStorage($rowEff),
                            'sort_order' => $sortOrderByStd[$std]++,
                            'created_at' => $now,
                            'updated_at' => $now,
                            ...($previewExcluded ? ['side_exclusion_reason' => $eligibleRow['side_exclusion_reason']] : []),
                        ];
                    }
                }
            }

            foreach ($previewExcluded ? [] : array_chunk($insertRows, 500) as $chunk) {
                WorkorderStdProcessItem::query()->insert($chunk);
            }
            return $insertRows;
        });
    }

    protected function scopedSnapshotNeedsRebuild(Workorder $workorder): bool
    {
        $rows = WorkorderStdProcessItem::query()
            ->where('workorder_id', $workorder->id)
            ->get(['component_id', 'std_type', 'base_qty']);
        $resolver = app(WorkorderPartScopeResolver::class);

        return $rows->contains(function (WorkorderStdProcessItem $item) use ($resolver, $workorder): bool {
            $scopeQuantities = $resolver->componentQuantities($workorder, (string) $item->std_type);
            $componentId = (int) $item->component_id;

            return $scopeQuantities !== null && (
                ! isset($scopeQuantities[$componentId])
                || (int) $item->base_qty !== max(1, (int) $scopeQuantities[$componentId])
            );
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function snapshotRowsForWorkorder(Workorder $workorder, string $std, bool $includeExcluded = false): array
    {
        StdProcess::assertValidStd($std);

        $isSnapshot = $this->snapshotWorkorder === $workorder;
        // An empty result is prepared too. Do not rebuild it for every STD type.
        if (! $includeExcluded && (! $isSnapshot || ! $this->snapshotPrepared)) {
            $hasRows = $this->hasRowsForWorkorder((int) $workorder->id);
            $scopeQuantities = $hasRows
                ? app(WorkorderPartScopeResolver::class)->componentQuantities($workorder)
                : null;
            $scopedSnapshotNeedsRebuild = $scopeQuantities !== null
                && $this->scopedSnapshotNeedsRebuild($workorder);

            if (! $hasRows || $scopedSnapshotNeedsRebuild) {
                $this->rebuild($workorder);
            }
            if ($isSnapshot) $this->snapshotPrepared = true;
        }

        $coverage = ($isSnapshot ? $this->snapshotCoverage : app(PartGroupCoverageResolver::class))->coverageForWorkorder($workorder, $std);
        $items = $includeExcluded
            ? collect($this->rebuild($workorder, true, $std))->where('std_type', $std)
                ->map(fn (array $row) => (new WorkorderStdProcessItem())->forceFill($row))
            : WorkorderStdProcessItem::query()
            ->where('workorder_id', $workorder->id)
            ->where('std_type', $std)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $exclusionReasons = $includeExcluded ? $this->tdrExclusionReasons($workorder, $std, $items) : [];
        [$kitQuantities, $mandatoryKitQuantities] = in_array($std, self::KIT_TYPES, true) && $items->isNotEmpty()
            ? $this->kitQuantities($workorder)
            : [[], []];
        $rows = $items
            ->map(function (WorkorderStdProcessItem $item) use ($coverage, $exclusionReasons, $kitQuantities, $mandatoryKitQuantities): array {
                $row = $item->toSnapshotRow();
                $covered = $coverage[(int) $item->component_id] ?? null;
                $assyPartNumber = trim((string) ($covered['assy_part_number'] ?? ''));
                $row['assy_excluded'] = $assyPartNumber !== ''
                    && (int) $covered['covered_qty'] >= (int) $item->base_qty;
                if ($item->side_exclusion_reason) {
                    $row['group_required_qty'] = (int) $item->base_qty;
                    $row['group_crossed_out'] = true;
                    $row['side_excluded'] = true;
                    $row['group_crossout_reason'] = $item->side_exclusion_reason;
                    $row['qty'] = 0;
                    return $row;
                }
                $kitQty = min((int) $item->base_qty, $kitQuantities[(int) $item->component_id] ?? 0);
                $mandatoryKitQty = $mandatoryKitQuantities[(int) $item->component_id] ?? 0;
                if ($mandatoryKitQty > 0 && $mandatoryKitQty >= (int) $item->base_qty) {
                    $row['group_required_qty'] = (int) $item->base_qty;
                    $row['group_crossed_out'] = true;
                    $row['kit_excluded'] = true;
                    $row['group_crossout_reason'] = 'KIT';
                    $row['qty'] = 0;
                    return $row;
                }
                if ((int) $item->remaining_qty <= 0) {
                    $row['group_required_qty'] = (int) $item->base_qty;
                    $row['group_crossed_out'] = true;
                    $row['group_crossout_reason'] = $exclusionReasons[(int) $item->component_id] ?? 'Excluded';
                    if ($row['assy_excluded']) {
                        $row['group_crossout_reason'] = 'ASSY '.$assyPartNumber;
                    }
                    $row['qty'] = 0;
                    // TDR exclusions can cover an entire IPL family. Do not bring
                    // back its unselected alternatives just because they also have zero remaining QTY.
                    $row['tdr_excluded'] = ! $covered || (int) $covered['covered_qty'] < (int) $item->base_qty;
                    return $row;
                }
                // TDR and KIT may describe the same replacement; do not subtract it twice.
                $row['qty'] = $this->quantityAfterKit((int) $row['qty'], (int) $item->base_qty, $kitQty);
                if (! $covered) {
                    return $row;
                }

                $requiredQty = max(1, (int) $row['qty']);
                $coveredQty = min($requiredQty, (int) $covered['covered_qty']);
                $row['group_required_qty'] = $requiredQty;
                $row['group_covered_qty'] = $coveredQty;
                $row['group_remaining_qty'] = max(0, $requiredQty - $coveredQty);
                $row['group_crossed_out'] = $coveredQty >= $requiredQty;
                $row['group_crossout_reason'] = (string) $covered['reason'];
                if ($row['assy_excluded']) {
                    $row['group_crossout_reason'] = 'ASSY '.$assyPartNumber;
                }
                $row['qty'] = $row['group_crossed_out'] ? 0 : $row['group_remaining_qty'];

                return $row;
            });
        if ($workorder->usesStdReview()) {
            $rows = $std === StdProcess::STD_PAINT
                ? $this->appendReceivedPaint($workorder, $rows)
                : $this->applyReviewAdjustments($workorder, $std, $rows, $coverage);
        }
        $rows = $rows
            // Process sheets contain work to perform, not rejected alternatives.
            // Filter before grouping/pagination; KIT keeps its own crossout display.
            ->reject(fn (array $row): bool => ! empty($row['group_crossed_out'])
                && empty($row['manual_crossed_out'])
                && (! $includeExcluded || (empty($row['tdr_excluded']) && empty($row['side_excluded']) && empty($row['kit_excluded']) && empty($row['assy_excluded']))))
            ->values()
            ->all();

        return StdProcess::sortRowsForSnapshot(($isSnapshot ? $this->snapshotGrouping : app(PartVariantGrouping::class))->annotateStdRows($rows, $std));
    }

    /** Fresh read-only applicability. Labels, display grouping and sorting cannot change whether work remains. */
    public function applicablePreviewTypes(Workorder $workorder, array $types): array
    {
        if ($workorder->usesStdReview()) {
            return array_values(array_filter($types, fn (string $type): bool => collect(
                $this->snapshotRowsForWorkorder($workorder, $type, true)
            )->contains(fn (array $row): bool => empty($row['group_crossed_out']) && (int) $row['qty'] > 0)));
        }

        $candidates = collect($this->rebuild($workorder, true, $types))
            ->filter(fn (array $row) => $row['remaining_qty'] > 0)
            ->groupBy('std_type');
        if ($candidates->isEmpty()) return [];

        $isSnapshot = $this->snapshotWorkorder === $workorder;
        $resolver = $isSnapshot ? $this->snapshotCoverage : app(PartGroupCoverageResolver::class)->forSnapshot($workorder);
        [$kit, $mandatoryKit] = $candidates->keys()->intersect(self::KIT_TYPES)->isNotEmpty()
            ? $this->kitQuantities($workorder)
            : [[], []];

        return $candidates->filter(function (Collection $rows, string $type) use ($workorder, $resolver, $kit, $mandatoryKit) {
            $coverage = $resolver->coverageForWorkorder($workorder, $type);
            $usesKit = in_array($type, self::KIT_TYPES, true);

            return $rows->contains(function (array $row) use ($coverage, $kit, $mandatoryKit, $usesKit) {
                $id = (int) $row['component_id'];
                $qty = $this->quantityAfterKit($row['remaining_qty'], $row['base_qty'], $usesKit ? ($kit[$id] ?? 0) : 0);

                return $qty > ($coverage[$id]['covered_qty'] ?? 0)
                    && (! $usesKit || ($mandatoryKit[$id] ?? 0) < $row['base_qty']);
            });
        })->keys()->all();
    }

    private function kitQuantities(Workorder $workorder): array
    {
        if (! $workorder->isOverhaul() || (! $workorder->isCompleteUnitScope() && ! $workorder->usesAssemblyOverhaulStd())) {
            return [[], []];
        }

        $isSnapshot = $this->snapshotWorkorder === $workorder;
        $parts = app(WorkorderPartsList::class);
        $active = $isSnapshot ? ($this->snapshotKitQuantities)(false) : $parts->kitReplacementQuantities($workorder);
        $resolver = $isSnapshot ? $this->snapshotCoverage : app(PartGroupCoverageResolver::class)->forSnapshot($workorder);
        if ($resolver->coverageForKit($workorder) === $resolver->coverageForKit($workorder, forStdExclusions: true)) {
            return [$active, $active];
        }

        // Keep partial quantities based on actual supply so the same parts are not deducted twice.
        $mandatory = $isSnapshot ? ($this->snapshotKitQuantities)(true)
            : $parts->kitReplacementQuantities($workorder, forStdExclusions: true);

        return [$active, $mandatory];
    }

    private function quantityAfterKit(int $remainingQty, int $baseQty, int $kitQty): int
    {
        return min($remainingQty, $baseQty - min($baseQty, $kitQty));
    }

    public function reviewCapacities(Workorder $workorder, string $std, Collection $components, ?array $coverage = null): Collection
    {
        $manualIds = $workorder->usedManualIds();
        $scope = app(WorkorderPartScopeResolver::class);
        $scopeQty = $scope->componentQuantities($workorder, $std);
        $coverage ??= app(PartGroupCoverageResolver::class)->coverageForWorkorder($workorder, $std);
        $branch = app(ManualIplBranchRuleResolver::class);
        [$byComponent, $byIpl, $byAlternative] = $this->purchaseExclusions($workorder, $manualIds);

        return $components->filter(fn (Component $part): bool => in_array((int) $part->manual_id, $manualIds, true)
            && trim((string) $part->ipl_num) !== ''
            && (! $part->is_bush || $std === StdProcess::STD_STRESS)
            && ($scopeQty === null || isset($scopeQty[$part->id]))
            && StdProcess::stdRowEffMatchesUnit($part->eff_code, (string) $workorder->unit?->eff_code)
            && $branch->allowsComponentForUnit($workorder->unit, (string) $part->ipl_num, (int) $part->manual_id))
            ->mapWithKeys(function (Component $part) use ($std, $scopeQty, $coverage, $byComponent, $byIpl, $byAlternative): array {
                $base = $scopeQty === null ? $this->baseQty($part, null) : (int) $scopeQty[$part->id];
                $ordered = $this->excludedPartQuantity($part, (int) $part->manual_id, $std, $byComponent, $byIpl, $byAlternative);

                return [$part->id => max(0, $base - max($ordered, $coverage[$part->id]['covered_qty'] ?? 0))];
            });
    }

    private function applyReviewAdjustments(Workorder $workorder, string $std, Collection $rows, array $coverage): Collection
    {
        $adjustments = WorkorderStdAdjustment::where('workorder_id', $workorder->id)->where('std_type', $std)->get();
        if ($adjustments->isEmpty()) return $rows;

        $added = $adjustments->whereNotNull('added_qty');
        $parts = Component::with('manual:id,number')->whereKey($added->pluck('component_id'))->get()->keyBy('id');
        $capacities = $parts->isEmpty() ? collect() : $this->reviewCapacities($workorder, $std, $parts, $coverage);
        $rows = $rows->keyBy(fn (array $row): string => $row['manual_id'].':'.$row['component_id']);

        foreach ($adjustments as $adjustment) {
            $key = $adjustment->manual_id.':'.$adjustment->component_id;
            $row = $rows->get($key);
            $part = $parts->get($adjustment->component_id);
            if ($adjustment->added_qty !== null && $part && (int) $part->manual_id === (int) $adjustment->manual_id
                && $capacities->has($part->id) && empty($row['side_excluded'])) {
                $qty = min($adjustment->added_qty, (int) $capacities[$part->id]);
                $row = $this->reviewPartRow($workorder, $std, $part, (string) $adjustment->process, $adjustment->added_qty, $qty);
                $row['review_added'] = true;
                if ($qty === 0) {
                    $row['group_crossed_out'] = true;
                    $row['group_crossout_reason'] = 'No quantity available';
                    $row['tdr_excluded'] = true;
                }
            }
            if (! $row) continue;
            if ($adjustment->crossed_out && (empty($row['group_crossed_out']) || ! empty($row['review_added']))) {
                $row['manual_crossed_out'] = true;
                $row['group_crossed_out'] = true;
                $row['group_required_qty'] = max((int) $row['qty'], (int) ($row['base_qty'] ?? 0));
                $row['group_crossout_reason'] = 'Manually crossed out';
                $row['qty'] = 0;
            }
            $rows->put($key, $row);
        }

        return $rows->values();
    }

    private function appendReceivedPaint(Workorder $workorder, Collection $rows): Collection
    {
        if (! DB::table('workorder_part_receipts')->where('workorder_id', $workorder->id)->where('paint_required_qty', '>', 0)->exists()) {
            return $rows;
        }
        $receipts = app(WorkorderPartsList::class)->rows($workorder)->filter(fn ($part) => $part->paint_required_qty > 0);
        $parts = Component::with('manual:id,number')->whereKey($receipts->pluck('paint_component_id')->unique())->get()->keyBy('id');
        foreach ($receipts as $receipt) {
            $part = $parts->get($receipt->paint_component_id);
            if (! $part) continue;
            $existing = $rows->search(fn (array $row): bool => (int) $row['component_id'] === (int) $part->id
                && empty($row['group_crossed_out']) && $row['process'] === $receipt->paint_process);
            if ($existing !== false) {
                $row = $rows->get($existing);
                $row['qty'] += $receipt->paint_required_qty;
                $row['received_for_paint'] = true;
                $rows->put($existing, $row);
            } else {
                $row = $this->reviewPartRow($workorder, StdProcess::STD_PAINT, $part, $receipt->paint_process,
                    $receipt->paint_required_qty, $receipt->paint_required_qty);
                $row['received_for_paint'] = true;
                $row['separate_receipt_paint'] = true;
                $rows->push($row);
            }
        }

        return $rows;
    }

    private function reviewPartRow(Workorder $workorder, string $std, Component $part, string $process, int $base, int $qty): array
    {
        return (new WorkorderStdProcessItem())->forceFill([
            'workorder_id' => $workorder->id, 'manual_id' => $part->manual_id, 'component_id' => $part->id,
            'std_type' => $std, 'ipl_num' => $part->ipl_num, 'part_number' => $part->part_number,
            'description' => $part->name, 'process' => $process, 'base_qty' => $base,
            'excluded_qty' => $base - $qty, 'remaining_qty' => $qty, 'manual' => $part->manual?->number,
            'eff_code' => $part->eff_code,
        ])->toSnapshotRow() + ['base_qty' => $base];
    }

    /** Defect labels for preview only; does not change exclusion quantities or stored snapshots. */
    private function tdrExclusionReasons(Workorder $workorder, string $std, Collection $items): array
    {
        $byComponent = [];
        $byIpl = [];
        $tdrs = Tdr::originalStdParts()->where('workorder_id', $workorder->id)->whereNotNull('component_id')
            ->whereHas('component', fn ($query) => $query->whereNull('components.deleted_at'))
            ->with(['component:id,manual_id,ipl_num', 'necessaries:id,name', 'codes:id,name'])
            ->get(['component_id', 'necessaries_id', 'codes_id', 'result_status']);
        foreach ($tdrs as $tdr) {
            $necessary = strtolower((string) $tdr->necessaries?->name);
            $code = trim((string) $tdr->codes?->name);
            if (!$tdr->isScrapped() && ! in_array($necessary, ['repair', 'missing', 'order new'], true)
                && ! in_array(strtolower($code), ['repair', 'missing'], true)) {
                continue;
            }
            // Missing can also be recorded in Necessary without a defect code.
            $reason = $tdr->isScrapped() ? 'Scrap' : ($code !== '' ? $this->shortDefectLabel($code)
                : ($necessary === 'missing' ? 'Missing' : 'Excluded'));
            $byComponent[(int) $tdr->component_id][$reason] = true;
            if ($tdr->component) {
                foreach ($this->baseIplKeys((string) $tdr->component->ipl_num) as $key) {
                    $byIpl[$this->manualBaseIplKey((int) $tdr->component->manual_id, $key)][$reason] = true;
                }
            }
        }

        $byAlternative = [];
        $groups = ManualPartGroup::whereIn('manual_id', $items->pluck('manual_id')->unique())
            ->where('type', ManualPartGroup::TYPE_ALTERNATIVE)
            ->where('behavior', ManualPartGroup::BEHAVIOR_CHOOSE_ONE)
            ->whereHas('options', fn ($q) => $q->whereIn('component_id', array_keys($byComponent)))
            ->with('options.component:id,manual_id')->get();
        foreach ($groups as $group) {
            if (! $group->appliesTo($std)) continue;
            $ids = $group->options->filter(fn ($option) => $option->component
                && (int) $option->component->manual_id === (int) $group->manual_id)->pluck('component_id');
            $reasons = [];
            foreach ($ids as $id) $reasons += $byComponent[(int) $id] ?? [];
            foreach ($ids as $id) $byAlternative[(int) $id] = ($byAlternative[(int) $id] ?? []) + $reasons;
        }

        return $items->mapWithKeys(function ($item) use ($byComponent, $byIpl, $byAlternative): array {
            $id = (int) $item->component_id;
            // Prefer this exact part's defect over a sibling's different defect.
            $reasons = $byComponent[$id] ?? [];
            if ($reasons === []) {
                $reasons = $byAlternative[$id] ?? [];
                foreach ($this->baseIplKeys((string) $item->ipl_num) as $key) {
                    $reasons += $byIpl[$this->manualBaseIplKey((int) $item->manual_id, $key)] ?? [];
                }
            }
            return [$id => count($reasons) === 1 ? array_key_first($reasons) : ($reasons ? 'Multiple' : 'Excluded')];
        })->all();
    }

    private function shortDefectLabel(string $name): string
    {
        return match (strtolower($name)) {
            'service bulletin' => 'SB',
            'due for restoration' => 'Restoration',
            'reference instruction letter' => 'RIL',
            default => preg_split('/\s+/u', $name, 2)[0],
        };
    }

    public function hasRowsForWorkorder(int $workorderId): bool
    {
        return WorkorderStdProcessItem::query()
            ->where('workorder_id', $workorderId)
            ->exists();
    }

    private function oppositeSideReason(?string $rowEff, string $unitEff): string
    {
        $side = static function (?string $eff): ?string {
            $tokens = array_unique(array_map(static fn ($token) => match (strtoupper($token)) {
                'L', 'LH' => 'LH',
                'R', 'RH' => 'RH',
                default => '',
            }, StdProcess::effCodeTokens($eff)));
            return count($tokens) === 1 && $tokens[0] !== '' ? $tokens[0] : null;
        };
        $unitSide = $side($unitEff);
        $rowSide = $side($rowEff);
        return $unitSide && $rowSide && $unitSide !== $rowSide
            ? $rowSide.' part excluded: '.$unitSide.' unit'
            : '';
    }

    public function invalidateForManual(int $manualId): void
    {
        if ($manualId <= 0) {
            return;
        }

        WorkorderStdProcessItem::query()
            ->whereIn('workorder_id', Workorder::query()
                ->select('workorders.id')
                ->join('units', 'units.id', '=', 'workorders.unit_id')
                ->join('manuals as primary_manuals', 'primary_manuals.id', '=', 'units.manual_id')
                ->where(function ($query) use ($manualId): void {
                    $query->where('units.manual_id', $manualId)
                        ->orWhereJsonContains('primary_manuals.additional_manual_ids', $manualId);
                }))
            ->delete();
    }

    /**
     * @return array<string, array<int, int>>
     */
    protected function excludedQtyByAlternative(array $excludedQtyByComponent, array $manualIds): array
    {
        // Reuse the same Repair / Missing / Order New exclusions, counted once per TDR row.
        if ($excludedQtyByComponent === []) {
            return [];
        }

        $result = [];
        $groups = ManualPartGroup::query()->whereIn('manual_id', $manualIds)
            ->where('type', ManualPartGroup::TYPE_ALTERNATIVE)
            ->where('behavior', ManualPartGroup::BEHAVIOR_CHOOSE_ONE)
            ->whereHas('options', fn ($query) => $query->whereIn('component_id', array_keys($excludedQtyByComponent)))
            ->with('options.component:id,manual_id')->get();
        foreach ($groups as $group) {
            $ids = $group->options->filter(fn ($option): bool => $option->component
                && (int) $option->component->manual_id === (int) $group->manual_id)
                ->pluck('component_id')->unique();
            $qty = $ids->sum(fn ($id): int => (int) ($excludedQtyByComponent[$id] ?? 0));
            foreach (StdProcess::validStdValues() as $std) {
                if (! $group->appliesTo($std)) {
                    continue;
                }
                foreach ($ids as $id) {
                    // The same exclusion also matches its component/IPL; never subtract twice.
                    $result[$std][$id] = max($result[$std][$id] ?? 0, $qty);
                }
            }
        }

        return $result;
    }

    private function purchaseExclusions(Workorder $workorder, array $manualIds): array
    {
        [$byComponent, $byIpl] = $this->excludedQuantities($workorder, purchasesOnly: true);

        return [$byComponent, $byIpl, $this->excludedQtyByAlternative($byComponent, $manualIds)];
    }

    private function excludedPartQuantity(Component $component, int $manualId, string $std, array $byComponent, array $byIpl, array $byAlternative): int
    {
        $qty = max($byComponent[$component->id] ?? 0, $byAlternative[$std][$component->id] ?? 0);
        foreach ($this->baseIplKeys((string) $component->ipl_num) as $key) {
            $qty = max($qty, $byIpl[$this->manualBaseIplKey($manualId, $key)] ?? 0);
        }

        return $qty;
    }

    private function excludedQuantities(Workorder $workorder, bool $purchasesOnly = false): array
    {
        $necessaryIds = Necessary::whereIn(DB::raw('LOWER(name)'), ['repair', 'missing', 'order new'])->pluck('id');
        $codeIds = Code::whereIn(DB::raw('LOWER(name)'), ['repair', 'missing'])->pluck('id');

        $byComponent = [];
        $byIpl = [];
        $rows = Tdr::originalStdParts()->whereNotNull('component_id')
            // Historical TDR relations include archived parts. They must not
            // subtract work from a current component sharing the same IPL.
            // Keep active Missing/Order New even when hidden from the repair table.
            ->whereHas('component', fn ($query) => $query->whereNull('components.deleted_at'))
            ->when($purchasesOnly,
                function ($query) use ($workorder): void {
                    $orderNew = (int) Necessary::where('name', 'Order New')->value('id');
                    $missingCode = Code::missing()?->id;
                    $missingAction = Necessary::where('name', 'Missing')->value('id');
                    $query->where('workorder_id', $workorder->id)
                        ->where(fn ($orders) => $orders
                            ->where('result_status', Tdr::RESULT_SCRAPPED)
                            // Older Order New rows may only have component_id or lack a defect code.
                            // They still consume one original, even if no PRL row can be printed.
                            ->orWhere(fn ($prl) => $prl->withActivePrlComponent()
                                ->where(fn ($q) => $q->where('necessaries_id', $orderNew)
                                    ->when($missingCode, fn ($q) => $q->orWhere('codes_id', $missingCode))))
                            ->when($missingAction, fn ($missing) => $missing->orWhere('necessaries_id', $missingAction)));
                },
                fn ($query) => $query->where('workorder_id', $workorder->id)
                    ->where(fn ($q) => $q->where('result_status', Tdr::RESULT_SCRAPPED)
                        ->orWhereIn('necessaries_id', $necessaryIds)->orWhereIn('codes_id', $codeIds)))
            ->with('component:id,manual_id,ipl_num')->get(['component_id', 'qty']);
        foreach ($rows as $tdr) {
            $componentId = (int) $tdr->component_id;
            $qty = max(1, (int) ($tdr->qty ?? 1));
            $byComponent[$componentId] = ($byComponent[$componentId] ?? 0) + $qty;

            $manualId = (int) ($tdr->component?->manual_id ?? 0);
            if ($manualId <= 0) continue;
            foreach ($this->baseIplKeys((string) $tdr->component->ipl_num) as $baseKey) {
                $key = $this->manualBaseIplKey($manualId, $baseKey);
                $byIpl[$key] = ($byIpl[$key] ?? 0) + $qty;
            }
        }

        return [$byComponent, $byIpl];
    }

    /**
     * @return Collection<int, StdProcess>
     */
    protected function manualStdRowsForManualStd(int $manualId, string $std): Collection
    {
        return StdProcess::query()
            ->where('manual_id', $manualId)
            ->where('std', $std)
            ->whereNotNull('component_id')
            ->with('component.manual:id,number')
            ->orderBy('id')
            ->get();
    }

    /**
     * A universal multiline row is a fallback for an IPL variant group. When an
     * EFF-specific row from the same manual and process matches the Unit, keep the
     * specific row only so the same physical position is not emitted twice.
     * Unselected IPL alternatives cannot displace the selected generic row.
     *
     * @param  array<int, array{manual_row: StdProcess, component: Component, row_eff: mixed}>  $rows
     * @param  array<int, array>  $unselectedIplVariants
     * @return array<int, array{manual_row: StdProcess, component: Component, row_eff: mixed}>
     */
    protected function preferEffSpecificVariants(array $rows, array $unselectedIplVariants): array
    {
        $specificKeys = [];

        foreach ($rows as $row) {
            if (isset($unselectedIplVariants[$row['component']->id])
                || StdProcess::normalizeEffCodeForStorage($row['row_eff']) === null) {
                continue;
            }

            $process = trim((string) $row['manual_row']->process);
            foreach ($this->baseIplKeys((string) ($row['component']->ipl_num ?? '')) as $baseIpl) {
                $specificKeys[$baseIpl . '|' . $process] = true;
            }
        }

        if ($specificKeys === []) {
            return $rows;
        }

        return array_values(array_filter($rows, function (array $row) use ($specificKeys): bool {
            if (StdProcess::normalizeEffCodeForStorage($row['row_eff']) !== null) {
                return true;
            }

            $process = trim((string) $row['manual_row']->process);
            foreach ($this->baseIplKeys((string) ($row['component']->ipl_num ?? '')) as $baseIpl) {
                if (isset($specificKeys[$baseIpl . '|' . $process])) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @return array<int, string>
     */
    protected function baseIplKeys(string $ipl): array
    {
        $lines = preg_split('/\R+/', trim($ipl)) ?: [];
        $keys = [];

        foreach ($lines as $line) {
            $line = strtoupper(trim($line));
            if ($line === '') {
                continue;
            }

            // Repair sleeves have their own quantity; their TDR must not consume the parent part.
            if (($sleeveKey = PartVariantGrouping::repairSleeveIplKey($line)) !== null) {
                $keys[] = $sleeveKey;
                continue;
            }

            if (preg_match('/^(\d+[A-Z]*-\d+)[A-Z]+$/', $line, $matches)) {
                $keys[] = $matches[1];
                continue;
            }

            $keys[] = $line;
        }

        return array_values(array_unique($keys));
    }

    protected function manualBaseIplKey(int $manualId, string $baseIpl): string
    {
        return $manualId . '|' . strtoupper(trim($baseIpl));
    }

    protected function baseQty(Component $component, ?StdProcess $manualRow): int
    {
        $unitsAssy = max(1, (int) ($component->units_assy ?? 1));

        if (! $manualRow) {
            return $unitsAssy;
        }

        $stdQty = max(1, (int) $manualRow->qty);

        return min($stdQty, $unitsAssy);
    }

    protected function defaultProcessForStd(int $manualId, string $std): string
    {
        if ($std === StdProcess::STD_NDT) {
            return '1';
        }

        $values = StdProcess::processPicklistValuesForManual($manualId, $std);

        return (string) ($values[0] ?? '1');
    }

    protected function componentFlagColumnForStd(string $std): string
    {
        return match ($std) {
            StdProcess::STD_NDT => 'ndt_list',
            StdProcess::STD_CAD => 'cad_list',
            StdProcess::STD_STRESS => 'stress_relief_list',
            StdProcess::STD_PAINT => 'paint_list',
            default => throw new \InvalidArgumentException("Invalid std type: {$std}"),
        };
    }

}
