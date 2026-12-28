<?php

namespace App\Services;

use App\Models\{ProcessName, Workorder};
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Calculation rules live here; adapters preserve the real process/group dates. */
class WorkorderCompletionForecast
{
    public function includes(?ProcessName $name): bool
    {
        if (!$name) return false;
        $key = ProcessName::normalizedNameKey($name->identityName());
        if (in_array($key, config('workorder_completion.excluded_processes', []), true)) return false;
        return $key === 'traveler' || $name->show_in_process_picker !== false;
    }

    public function days(?ProcessName $name, ?string $identity = null): int
    {
        $key = ProcessName::normalizedNameKey($identity ?? $name?->identityName());
        $days = max(0, (int) $name?->std_days);
        return $days > 0 ? $days : max(0, (int) config('workorder_completion.fallback_days.'.$key, 0));
    }

    public function tdrOperations(Collection $rows, bool $includeShipment = true, bool $includeExcluded = false): Collection
    {
        return $this->tdrOperationGroups($rows->sortBy([['sort_order', 'asc'], ['id', 'asc']]), $includeExcluded)
            ->map(function ($group, $key) use ($includeShipment) {
                $isTraveler = str_starts_with($key, 'traveler:');
                $first = $group->first();
                $operation = [
                    'name' => $isTraveler ? 'Traveler' : $first->processName->name,
                    // A Traveler is one shipment: use its longest member, then continue the route.
                    'days' => (int) $group->max(fn ($row) => $this->days($row->processName)),
                    'finish' => $group->every(fn ($row) => (bool) $row->date_finish)
                        ? $group->pluck('date_finish')->max() : null,
                ];
                if ($includeShipment) {
                    $shipment = $group->first(fn ($row) => $row->date_start && !$row->date_finish) ?? $first;
                    $operation['start'] = $group->pluck('date_start')->filter()->min();
                    $operation['ro'] = $shipment->repair_order;
                    $operation['vendor'] = $shipment->vendor?->name;
                }
                return $operation;
            })->values();
    }

    public function tdrOperationCounts(Collection $rows): array
    {
        $groups = $this->tdrOperationGroups($rows);

        return [
            'total' => $groups->count(),
            'remaining' => $groups->filter(fn ($group) => $group->contains(fn ($row) => !$row->date_finish))->count(),
        ];
    }

    private function tdrOperationGroups(Collection $rows, bool $includeExcluded = false): Collection
    {
        return $rows->filter(fn ($row) => !$row->ignore_row && $row->processName && ($includeExcluded || $this->includes($row->processName)))
            ->groupBy(fn ($row) => $row->in_traveler ? 'traveler:'.($row->traveler_group ?: 1) : 'process:'.$row->id);
    }

    public function bushingOperations(Collection $rows): Collection
    {
        // One batch carries the dates of all its quantities; do not multiply days by quantity.
        return $rows->filter(fn ($row) => $this->includes($row->process?->process_name))
            ->unique('batch_id')->map(fn ($row) => [
                'name' => $row->process->process_name->name,
                'days' => $this->days($row->process->process_name),
                'start' => $row->batch->date_start,
                'finish' => $row->batch->date_finish,
            ])->values();
    }

    public function stdOperations(Workorder $workorder, Collection $rows): Collection
    {
        // STD lists travel as one list, not once per member/quantity.
        $rows = $rows->filter(fn ($row) => !$row->ignore_row && in_array($row->std_type, ['ndt', 'cad'], true));
        if ($rows->isNotEmpty() && ($workorder->isRepair() || ! $workorder->usesStdProcesses())) {
            $rows = $rows->filter(fn ($row) => $row->date_start || $row->date_finish);
        }
        if ($rows->isEmpty()) return $rows;

        $types = (new WorkorderFormCalculation($workorder))->applicableStdTypes($rows->pluck('std_type')->unique()->all());

        return $rows->whereIn('std_type', $types)
            ->sortBy(fn ($row) => $row->std_type === 'ndt' ? 0 : 1)
            ->map(fn ($row) => ['name' => strtoupper($row->std_type).' STD', 'days' => $this->days($row->processName), 'finish' => $row->date_finish])->values();
    }

    public function calculate(Workorder $workorder, Collection $routes, bool $includeBreakdown = true): array
    {
        if (!$workorder->approve_at) return ['days' => null, 'date' => null, 'routes' => []];
        $routes = $routes->filter(fn ($route) => $route->isNotEmpty());
        if ($routes->isEmpty()) return ['days' => 0, 'date' => Carbon::today(), 'routes' => []];
        $approval = $workorder->approve_at->copy()->startOfDay();
        $end = $approval->copy();
        $details = [];
        foreach ($routes as $label => $operations) {
            $steps = [];
            $routeEnd = $approval->copy();
            $cursor = $approval->copy();
            $first = true;
            foreach ($operations as $operation) {
                $gap = !$first && !$operation['finish'] ? max(0, (int) config('workorder_completion.between_process_days', 2)) : 0;
                if ($operation['finish']) {
                    // Actual completion replaces the prediction at this route milestone.
                    // Following operations continue from it, so an early return saves time.
                    $cursor = Carbon::parse($operation['finish'])->startOfDay()->max($approval);
                    if ($cursor->gt($end)) $end = $cursor->copy();
                } else {
                    if (!$first) $cursor->addDays(max(0, (int) config('workorder_completion.between_process_days', 2)));
                    $cursor->addDays($operation['days']);
                }
                if ($includeBreakdown) {
                    if ($cursor->gt($routeEnd)) $routeEnd = $cursor->copy();
                    $steps[] = ['name' => $operation['name'] ?? 'Process', 'days' => $operation['days'], 'gap' => $gap, 'finish' => $operation['finish'], 'end' => $cursor->copy()];
                }
                $first = false;
            }
            if ($includeBreakdown) {
                $details[] = ['label' => $label, 'steps' => $steps, 'days' => (int) $approval->diffInDays($routeEnd), 'end' => $routeEnd];
            }
            // Routes run in parallel; operations within each route run sequentially.
            if ($cursor->gt($end)) $end = $cursor->copy();
        }
        $days = (int) $approval->diffInDays($end);
        return ['days' => $days, 'date' => $days === 0 ? Carbon::today() : $end, 'routes' => $details];
    }
}
