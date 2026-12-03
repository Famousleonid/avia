<?php

namespace App\Services;

use App\Models\{ProcessName, TdrProcess, User, Workorder, WoBushingProcess};
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

class WorkorderStatus
{
    public function __construct(private WorkorderPartsList $partsList, private WorkorderCompletionForecast $forecast) {}

    public function forWorkorder(Workorder $wo): array
    {
        $tdrs = $this->tdrs($wo);
        $bushings = $this->bushingProcesses([$wo->id], true);
        $std = $wo->approve_at ? $wo->stdProcesses()->with('processName')->get() : collect();

        return ['workorder' => $wo] + $this->completion($wo, $std, $tdrs, $bushings, true)
            + $this->processRows($tdrs, $bushings) + ['ec' => $this->ecRows($wo)] + $this->replacementParts($wo);
    }

    public function summaries(ModelCollection $workorders, ?Collection $processProgress = null): Collection
    {
        $processProgress ??= $this->processProgress($workorders);
        $ecdHistory = $this->completionDateHistory($workorders->modelKeys());

        return $workorders->map(fn (Workorder $wo) => [
            'workorder' => $wo,
            'process_progress' => $processProgress->get($wo->id),
            'ecd_history' => $ecdHistory->get($wo->id),
            'ecd_tone' => $this->manualEcdTone($wo->expected_completion_date),
        ]);
    }

    public function manualEcdTone(?Carbon $date): ?string
    {
        if (!$date) return null;

        $today = today();
        if ($date->lte($today->copy()->addDays(2))) return 'danger';

        return $date->lte($today->addDays(10)) ? 'warning' : null;
    }

    public function completionDateHistory(array $workorderIds): Collection
    {
        if (!$workorderIds) return collect();

        $ecdAttribute = 'properties->attributes->expected_completion_date';
        $changes = Activity::where('subject_type', (new Workorder())->getMorphClass())
            ->whereIntegerInRaw('subject_id', $workorderIds)
            ->whereJsonContainsKey($ecdAttribute)
            ->where(fn ($query) => $query->where('event', 'updated')->orWhere(fn ($creation) =>
                $creation->where('event', 'created')->whereNotNull($ecdAttribute)))
            ->latest('created_at')->latest('id')
            ->get(['id', 'subject_id', 'causer_type', 'causer_id', 'created_at'])
            ->unique('subject_id')->keyBy('subject_id');
        $changes->load(['causer' => fn (MorphTo $causer) => $causer->constrain([
            User::class => fn ($users) => $users->withTrashed()->select('id', 'name'),
        ])]);

        return collect($workorderIds)->mapWithKeys(function ($id) use ($changes) {
            $change = $changes->get($id);
            if (!$change) return [$id => 'No recorded ECD changes'];

            $name = $change->causer?->name ?: 'Unknown user';
            $time = $change->created_at?->format('d/M/Y H:i T') ?? 'Unknown time';

            return [$id => 'Last changed by '.$name.' · '.$time];
        });
    }

    public function processProgress(ModelCollection $workorders): Collection
    {
        $this->loadTdrRoutes($workorders);
        $bushings = $this->bushingProcesses($workorders->modelKeys(), false)
            ->groupBy(fn (WoBushingProcess $process) => $process->line->workorder_id);

        return $workorders->toBase()->mapWithKeys(fn (Workorder $wo) => [
            $wo->id => $this->summarizeProcesses($wo, $bushings->get($wo->id, collect())),
        ]);
    }

    private function summarizeProcesses(Workorder $workorder, Collection $bushings): array
    {
        $partCounts = $workorder->tdrs->map(fn ($tdr) => $this->forecast->tdrOperationCounts($tdr->tdrProcesses));
        $trackedBushings = $bushings->filter(fn ($row) => $this->included($row->process?->process_name));
        $remainingParts = $partCounts->sum('remaining');
        $remainingBushings = $trackedBushings->filter(fn ($row) => !$row->batch->date_finish)->count();

        return [
            'remaining_parts' => $remainingParts,
            'remaining_bushings' => $remainingBushings,
            'total_remaining' => $remainingParts + $remainingBushings,
            'has_processes' => $workorder->tdrs->isNotEmpty() || $bushings->isNotEmpty(),
            'has_tracked_processes' => $partCounts->sum('total') > 0 || $trackedBushings->isNotEmpty(),
        ];
    }

    public function forecastDetails(Workorder $wo): array
    {
        $orders = new ModelCollection([$wo]);
        $this->loadStdRoutes($orders);
        $this->loadTdrRoutes($orders, true);

        $completion = $this->completion($wo, $wo->stdProcesses, $wo->tdrs, $this->bushingProcesses([$wo->id], true), true);
        $steps = collect($completion['forecast_routes'])->pluck('steps')->collapse();
        $lastReturn = $steps->isNotEmpty() && $steps->every(fn ($step) => (bool) $step['finish'])
            ? $steps->max(fn ($step) => Carbon::parse($step['finish'])) : null;

        return ['workorder' => $wo, 'last_return' => $lastReturn] + $completion;
    }

    public function processDetails(Workorder $wo): array
    {
        return ['workorder' => $wo]
            + $this->processRows($this->tdrs($wo), $this->bushingProcesses([$wo->id], true))
            + ['ec' => $this->ecRows($wo)];
    }

    public function replacementParts(Workorder $wo): array
    {
        $parts = $this->partsList->rows($wo)->reject(fn ($r) => $r->crossed_out);
        $pendingParts = $parts->map(function ($r) {
            $ordered = max(0, (int) $r->qty);
            $received = min($ordered, max(0, (int) $r->received_qty));
            return ['ipl' => $r->component->ipl_num, 'pn' => $r->component->part_number,
                'name' => $r->component->name, 'kit' => $r->component->kit,
                'ordered' => $ordered, 'received' => $received, 'missing' => $ordered - $received];
        })->where('missing', '>', 0)->values();

        return [
            'parts' => $pendingParts,
            'ordered_qty' => $parts->sum(fn ($r) => max(0, (int) $r->qty)),
            'missing_qty' => $pendingParts->sum('missing'),
        ];
    }

    private function loadStdRoutes(ModelCollection $workorders): void
    {
        $workorders->load([
            'stdProcesses' => fn ($query) => $query->whereIn('std_type', ['ndt', 'cad'])->with('processName'),
        ]);
    }

    private function loadTdrRoutes(ModelCollection $workorders, bool $includeBreakdown = false): void
    {
        $workorders->load([
            'tdrs' => fn ($query) => $query->select('id', 'workorder_id', 'component_id')->whereHas('tdrProcesses')->with([
                'tdrProcesses' => fn ($query) => $query->select('id', 'tdrs_id', 'process_names_id', 'sort_order', 'ignore_row', 'in_traveler', 'traveler_group', 'date_finish')->with('processName'),
            ]),
            ...($includeBreakdown ? ['tdrs.component'] : []),
        ]);
    }

    private function tdrs(Workorder $wo): Collection
    {
        return $wo->tdrs()->whereHas('tdrProcesses')->with(['component', 'tdrProcesses.processName', 'tdrProcesses.vendor'])->get();
    }

    private function bushingProcesses(array $workorderIds, bool $includeDetails): Collection
    {
        if (!$workorderIds) return collect();

        return WoBushingProcess::whereHas('line', fn ($q) => $q->whereIn('workorder_id', $workorderIds))
            ->whereHas('batch')->with($includeDetails
                ? ['line.component', 'process.process_name', 'batch.vendor']
                : ['line', 'process.process_name', 'batch'])->get();
    }

    private function bushingRoutes(Collection $bushings): Collection
    {
        return $bushings->groupBy(fn ($p) => $p->wo_bushing_line_id.':'.($p->batch->route_number ?? 'legacy-'.$p->batch_id));
    }

    private function completion(Workorder $wo, Collection $std, Collection $tdrs, Collection $bushings, bool $includeBreakdown): array
    {
        if (!$wo->approve_at) return ['duration_days' => null, 'isd' => null, 'forecast_routes' => []];

        $routes = collect(['STD lists' => $this->forecast->stdOperations($wo, $std)]);
        foreach ($tdrs as $tdr) {
            $operations = $this->forecast->tdrOperations($tdr->tdrProcesses, false);
            if ($includeBreakdown) {
                $routes->put('Part #'.$tdr->id.' / ('.$tdr->component?->ipl_num.') '.$tdr->component?->part_number, $operations);
            } else {
                $routes->push($operations);
            }
        }
        foreach ($this->bushingRoutes($bushings) as $route) {
            $route = $route->sortBy(fn ($p) => $p->process?->process_name ? $this->bushingOrder($p->process->process_name) : 999999);
            $operations = $this->forecast->bushingOperations($route);
            if ($includeBreakdown) {
                $first = $route->first();
                $routes->put('Bushing #'.$first->wo_bushing_line_id.' / ('.$first->line->component?->ipl_num.') '.$first->line->component?->part_number.' / '.($first->batch->route_label ?: 'B'.($first->batch->route_number ?? $first->batch_id)), $operations);
            } else {
                $routes->push($operations);
            }
        }

        $completion = $this->forecast->calculate($wo, $routes, $includeBreakdown);

        return ['duration_days' => $completion['days'], 'isd' => $completion['date'], 'forecast_routes' => $completion['routes']];
    }

    private function processRows(Collection $tdrs, Collection $bushings): array
    {
        $routes = collect();
        foreach ($tdrs as $tdr) {
            $operations = $this->forecast->tdrOperations($tdr->tdrProcesses, includeExcluded: true);
            if ($operations->isEmpty()) continue;

            $routes->push(['ipl' => $tdr->component?->ipl_num, 'pn' => $tdr->component?->part_number,
                'name' => $tdr->component?->name, 'qty' => $tdr->qty, 'kind' => 'Part',
                'operations' => $operations]);
        }
        $bushings = $bushings->filter(fn ($p) => $p->process?->process_name !== null);
        // The route number identifies a portion across its process-specific batches.
        foreach ($this->bushingRoutes($bushings) as $group) {
            $group = $group->sortBy(fn ($p) => $this->bushingOrder($p->process->process_name));
            $first = $group->first();
            $c = $first->line->component;
            $routes->push(['ipl' => $c?->ipl_num, 'pn' => $c?->part_number, 'name' => $c?->name,
                'qty' => $group->max('qty'), 'kind' => 'Bushing'.($first->batch->route_number ? ' · '.($first->batch->route_label ?: 'B'.$first->batch->route_number) : ''),
                'operations' => $group->map(fn ($p) => ['name' => $p->process->process_name->name,
                    'days' => max(0, (int) $p->process->process_name->std_days),
                    'start' => $p->batch->date_start, 'finish' => $p->batch->date_finish,
                    'ro' => $p->batch->repair_order, 'vendor' => $p->batch->vendor?->name])->values()]);
        }

        $today = Carbon::today();
        $routes = $routes->map(function ($row) use ($today) {
            $operations = $row['operations']->map(function ($process) use ($today) {
                $process['name'] = trim($process['name']);
                $due = !$process['finish'] && $process['start'] && $process['days'] > 0
                    ? Carbon::parse($process['start'])->startOfDay()->addDays($process['days']) : null;

                return $process + ['sent' => (bool) $process['start'], 'since' => $process['start'], 'due' => $due,
                    'remaining_days' => $due ? (int) $today->diffInDays($due, false) : null];
            });
            [$completed, $pending] = $operations->partition(fn ($process) => (bool) $process['finish']);
            $current = $pending->filter(fn ($process) => $process['sent'])->keys()->last() ?? $pending->keys()->first();
            $earlier = $current === null ? 0 : $pending->keys()->search($current);
            // Preserve the saved sequence within each group and the key of the current step.
            $row['operations'] = $completed->union($pending);
            $row['pending'] = $pending->values();
            $row['current_index'] = $current;
            $row['current'] = $current === null ? null : $operations[$current];
            $row['ahead'] = max(0, $pending->count() - $earlier - 1);
            $row['earlier_pending'] = $earlier;
            $row['done'] = $completed->count();
            $row['total'] = $operations->count();
            return $row;
        })->sortByDesc('ahead')->values();

        // Count a part/route portion once, even when several operations are pending.
        $pendingProcesses = $routes->filter(fn ($row) => $row['pending']->isNotEmpty());
        $sentProcesses = $pendingProcesses->filter(fn ($r) => $r['pending']->contains('sent', true))->values();
        return ['processes' => $routes, 'process_total_qty' => $routes->sum(fn ($row) => max(0, (int) $row['qty'])),
            'sent_processes' => $sentProcesses,
            'sent_qty' => $sentProcesses->sum('qty'), 'unfinished_qty' => $pendingProcesses->sum('qty'),
            'pending_operations' => $pendingProcesses->sum(fn ($r) => $r['pending']->count())];
    }

    private function ecRows(Workorder $wo): Collection
    {
        return TdrProcess::query()
            ->whereHas('tdr', fn ($q) => $q->where('workorder_id', $wo->id))
            ->whereHas('processName', fn ($q) => $q->whereIdentityName('EC'))
            ->with(['tdr.component', 'tdr.orderComponent'])->orderBy('id')->get();
    }

    private function bushingOrder(ProcessName $name): int
    {
        $key = ProcessName::normalizedNameKey($name->identityName());
        if (str_starts_with($key, 'machining')) return 0;
        if (str_starts_with($key, 'ndt')) return 10;
        return match ($key) { 'passivation' => 20, 'cadplate' => 30, 'anodizing', 'anodizingat' => 40, 'xylan', 'xylancoating' => 50, default => 100 };
    }

    private function included(?ProcessName $name): bool
    {
        return $name && $name->show_in_process_picker !== false
            && !in_array(ProcessName::normalizedNameKey($name->identityName()), ['paint', 'stdpaintlist', 'stressrelief', 'stdstressrelieflist', 'inspect', 'traveler'], true);
    }
}
