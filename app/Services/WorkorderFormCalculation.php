<?php

namespace App\Services;

use App\Http\Controllers\Admin\TdrPrintFormController;
use App\Models\Workorder;

/** Disposable context for one read of a WO's form counters. Never a singleton. */
class WorkorderFormCalculation
{
    private Workorder $workorder;
    private TdrPrintFormController $print;
    private WorkorderStdProcessItemsService $std;
    public PartVariantGrouping $grouping;
    private array $kitQuantities = [];

    public function __construct(Workorder $workorder)
    {
        $this->workorder = $workorder;
        $coverage = app(PartGroupCoverageResolver::class)->forSnapshot($workorder);
        $this->grouping = app(PartVariantGrouping::class)->forSnapshot();
        $this->print = app(TdrPrintFormController::class)->forSnapshot($workorder, $coverage, $this->grouping);
        $this->std = app(WorkorderStdProcessItemsService::class)->forSnapshot(
            $workorder, $coverage, $this->grouping, fn (bool $forStdExclusions) => $this->kitQuantities($forStdExclusions)
        );
    }

    private function kitQuantities(bool $forStdExclusions): array
    {
        return $this->kitQuantities[(int) $forStdExclusions] ??= app(WorkorderPartsList::class)->kitReplacementQuantities(
            $this->workorder, $this->print->kitRows($this->workorder, forStdExclusions: $forStdExclusions)
        );
    }

    public function kitCount(): int
    {
        return $this->print->kitRows($this->workorder, includeExtraBushings: true)
            ->reject(fn (array $row): bool => ! empty($row['kit_extra_part']) || ! empty($row['kit_extra_bushing']))
            ->count();
    }

    public function stdRows(string $scope): array
    {
        return $this->std->snapshotRowsForWorkorder($this->workorder, $scope);
    }

    public function applicableStdTypes(array $types): array
    {
        return $this->std->applicablePreviewTypes($this->workorder, $types);
    }

    public function printedPrlRows(?\Illuminate\Support\Collection $assemblyDeductions = null)
    {
        return $this->print->prlPrintRows($this->workorder, $assemblyDeductions);
    }
}
