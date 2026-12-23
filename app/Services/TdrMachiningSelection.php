<?php

namespace App\Services;

use App\Models\{ProcessName, TdrProcess};
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class TdrMachiningSelection
{
    public static function kind(?ProcessName $name): ?string
    {
        return match (ProcessName::normalizedNameKey($name?->identityName())) {
            'machining', 'machiningat' => 'AT',
            'machiningec' => 'EC',
            default => null,
        };
    }

    private static function group(array $row): int
    {
        return filter_var($row['in_traveler'] ?? false, FILTER_VALIDATE_BOOLEAN)
            ? ((int) ($row['traveler_group'] ?? 1) ?: 1) : 0;
    }

    private static function text(...$values): ?string
    {
        $parts = array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $values), fn ($v) => $v !== '')));
        return $parts ? implode("\n", $parts) : null;
    }

    private static function merge(array $left, array $right, bool $rightIsEc): array
    {
        $descriptions = [];
        foreach ([$left, $right] as $row) {
            foreach (TdrProcess::normalizeStoredProcessIds($row['processes'] ?? []) as $id) {
                $description = $row['specification_descriptions'][$id] ?? $row['description'] ?? '';
                $descriptions[$id] = self::text($descriptions[$id] ?? '', $description) ?? '';
            }
        }
        $left['processes'] = array_keys($descriptions);
        $left['specification_descriptions'] = $descriptions;
        $left['description'] = self::text($left['description'] ?? '', $right['description'] ?? '');
        $left['notes'] = self::text($left['notes'] ?? '', $right['notes'] ?? '');
        // The existing Notes column is VARCHAR(255); never truncate on merge.
        if (mb_strlen($left['notes'] ?? '') > 255) {
            throw ValidationException::withMessages(['processes' => 'Combined Machining Notes exceed 255 characters. Shorten Notes before combining.']);
        }
        foreach (['ec', 'requires_fig', 'requires_zone'] as $flag) {
            $left[$flag] = filter_var($left[$flag] ?? false, FILTER_VALIDATE_BOOLEAN)
                || filter_var($right[$flag] ?? false, FILTER_VALIDATE_BOOLEAN);
        }
        if ($rightIsEc) {
            $left['process_names_id'] = $right['process_names_id'];
            $left['ec'] = true;
        }
        return $left;
    }

    /** Combine only consecutive incoming rows in the same Traveler context. */
    public static function coalesce(array $rows): array
    {
        // A Traveler is one visible block even if imported steps interleave it
        // with standalone work. Use that same order in preview and persistence.
        $groups = [];
        foreach ($rows as $row) {
            if ($group = self::group($row)) $groups[$group][] = $row;
        }
        $ordered = []; $seen = [];
        foreach ($rows as $row) {
            $group = self::group($row);
            if (!$group) $ordered[] = $row;
            elseif (!isset($seen[$group])) {
                $seen[$group] = true;
                array_push($ordered, ...$groups[$group]);
            }
        }
        $names = ProcessName::whereIn('id', array_column($rows, 'process_names_id'))->get()->keyBy('id');
        $result = [];
        foreach ($ordered as $row) {
            $last = array_key_last($result);
            $kind = self::kind($names[$row['process_names_id']] ?? null);
            if ($last !== null && $kind && self::kind($names[$result[$last]['process_names_id']] ?? null)
                && self::group($result[$last]) === self::group($row)) {
                $result[$last] = self::merge($result[$last], $row, $kind === 'EC');
            } else {
                $result[] = $row;
            }
        }
        return $result;
    }

    /** Caller holds the parent TDR lock. No existing rows are deleted. */
    public static function append(array $attributes): TdrProcess
    {
        $kind = self::kind(ProcessName::find($attributes['process_names_id']));
        $rows = TdrProcess::with('processName')->where('tdrs_id', $attributes['tdrs_id'])
            ->where('ignore_row', false)->orderBy('sort_order')->orderBy('id')->lockForUpdate()->get();
        $groups = $rows->filter(fn ($row) => $row->in_traveler)->groupBy(fn ($row) => $row->traveler_group ?: 1);
        $incomingGroup = self::group($attributes);
        if ($incomingGroup && $groups->has($incomingGroup)) {
            // Adding to an existing Traveler appends inside its visible block.
            $last = $groups[$incomingGroup]->last();
        } else {
            // Match assembleTravelerBlocks: each group sits at its first member.
            $seen = []; $last = null;
            foreach ($rows as $row) {
                $group = $row->in_traveler ? ($row->traveler_group ?: 1) : 0;
                if (!$group) $last = $row;
                elseif (!isset($seen[$group])) { $seen[$group] = true; $last = $groups[$group]->last(); }
            }
        }
        if (!$kind || !$last || !self::kind($last->processName)
            || self::group($last->toArray()) !== self::group($attributes)) {
            return TdrProcess::create($attributes);
        }
        // Adding to a row must respect the same RO permission as editing it.
        if ($last->hasAssignedExternalRo() && auth()->user()?->roleIs(['Technician', 'Team Leader'])) {
            throw ValidationException::withMessages(['processes' => 'The adjacent Machining has an assigned RO. Only Admin or Manager can add its specifications.']);
        }
        $merged = self::merge($last->toArray(), $attributes, $kind === 'EC');
        $last->fill(array_intersect_key($merged, array_flip([
            'process_names_id', 'processes', 'specification_descriptions', 'description', 'notes', 'ec', 'requires_fig', 'requires_zone',
        ])))->save();
        return $last->unsetRelation('processName');
    }

    /** Only runs made adjacent by this move require consolidation. */
    public static function reorderPlan(Collection $current, array $ids): array
    {
        $byId = $current->keyBy('id');
        $runs = function (array $order) use ($byId): array {
            $runs = []; $run = []; $lastGroup = null;
            foreach ($order as $id) {
                $row = $byId[$id];
                $group = self::group($row->toArray());
                if (!self::kind($row->processName) || ($run && $lastGroup !== $group)) {
                    if (count($run) > 1) $runs[] = $run;
                    $run = [];
                }
                if (self::kind($row->processName)) $run[] = $id;
                $lastGroup = $group;
            }
            if (count($run) > 1) $runs[] = $run;
            return $runs;
        };
        $sorted = $current->whereIn('id', $ids)->sortBy([['sort_order', 'asc'], ['id', 'asc']]);
        $groups = $sorted->filter(fn ($row) => $row->in_traveler)->groupBy(fn ($row) => $row->traveler_group ?: 1);
        $oldOrder = []; $seen = [];
        foreach ($sorted as $row) {
            $group = self::group($row->toArray());
            if (!$group) $oldOrder[] = $row->id;
            elseif (!isset($seen[$group])) { $seen[$group] = true; array_push($oldOrder, ...$groups[$group]->pluck('id')->all()); }
        }
        $edge = fn ($a, $b) => min($a, $b).':'.max($a, $b);
        $oldEdges = [];
        foreach ($runs($oldOrder) as $run) {
            for ($i = 1; $i < count($run); $i++) $oldEdges[$edge($run[$i-1], $run[$i])] = true;
        }
        return array_values(array_filter($runs($ids), function ($run) use ($edge, $oldEdges) {
            for ($i = 1; $i < count($run); $i++) if (!isset($oldEdges[$edge($run[$i-1], $run[$i])])) return true;
            return false;
        }));
    }

    public static function reorderAttributes(Collection $rows): array
    {
        $merged = $rows->first()->toArray();
        $metadata = ['repair_order', 'vendor_id', 'date_start', 'date_finish', 'date_promise',
            'date_start_user_id', 'date_finish_user_id', 'date_start_user', 'date_finish_user',
            'concession_number', 'concession_date', 'concession_oem'];
        foreach ($rows as $index => $row) {
            if ($row->hasAssignedExternalRo() && auth()->user()?->roleIs(['Technician', 'Team Leader'])) {
                throw ValidationException::withMessages(['process_ids' => 'A Machining with an assigned RO can only be merged by Admin or Manager.']);
            }
            if ($index === 0) continue;
            foreach ($metadata as $key) {
                $left = $merged[$key] ?? null; $right = $row->toArray()[$key] ?? null;
                if ($left !== null && $left !== '' && $right !== null && $right !== '' && (string) $left !== (string) $right) {
                    throw ValidationException::withMessages(['process_ids' => "Cannot merge Machining: different {$key} values. Resolve them before moving these rows together."]);
                }
                if ($left === null || $left === '') $merged[$key] = $right;
            }
            foreach (['rule_process_ids', 'phase_rule_process_ids'] as $key) {
                $merged[$key] = array_values(array_unique(array_merge($merged[$key] ?? [], $row->$key ?? [])));
            }
            $merged = self::merge($merged, $row->toArray(), self::kind($row->processName) === 'EC');
        }
        $allowed = array_merge($metadata, ['process_names_id', 'processes', 'specification_descriptions',
            'description', 'notes', 'ec', 'requires_fig', 'requires_zone', 'rule_process_ids', 'phase_rule_process_ids']);
        return array_intersect_key($merged, array_flip($allowed));
    }

    /** Caller locks the full TDR and verifies the confirmation token. */
    public static function mergeReordered(Collection $rows, array $attributes): array
    {
        $target = $rows->first();
        $removed = $rows->skip(1)->pluck('id')->all();
        $requests = TdrProcess::whereIn('ec_source_machining_id', $rows->pluck('id')->all())->lockForUpdate()->get();
        if ($requests->load('ecRepairLinks')->flatMap(fn ($ec) => $ec->ecRepairIds())->duplicates()->isNotEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['processes' => 'These Machining rows have separate EC requests for the same repair specification.']);
        }
        activity('tdr_process')->performedOn($target)->causedBy(auth()->user())->event('machining_merged')
            ->withProperties(['sources' => $rows->map->getRawOriginal()->all(), 'result' => $attributes])
            ->log('Adjacent Machining merged after reorder confirmation');
        $target->fill($attributes)->save();
        $stepIndex = max((int) $target->working_steps_count, (int) $target->machiningWorkSteps()->max('step_index'));
        foreach ($rows->skip(1) as $row) {
            $offset = $stepIndex;
            foreach ($row->machiningWorkSteps()->orderBy('step_index')->orderBy('id')->get() as $step) {
                $newIndex = $offset + (int) $step->step_index;
                $step->update(['tdr_process_id' => $target->id, 'step_index' => $newIndex]);
                $stepIndex = max($stepIndex, $newIndex);
            }
            $stepIndex = max($stepIndex, $offset + (int) $row->working_steps_count);
        }
        if ($stepIndex) $target->update(['working_steps_count' => $stepIndex]);
        \App\Models\WorkorderStdProcess::whereIn('source_tdr_process_id', $removed)->update(['source_tdr_process_id' => $target->id]);
        TdrProcess::whereKey($requests->modelKeys())->update(['ec_source_machining_id' => $target->id]);
        foreach (DB::table('tdr_traveler_template_applications')->where('tdr_id', $target->tdrs_id)->get() as $application) {
            $ids = json_decode($application->process_ids, true) ?: [];
            if (array_intersect($ids, $removed)) {
                $ids = array_values(array_unique(array_map(fn ($id) => in_array($id, $removed) ? $target->id : $id, $ids)));
                DB::table('tdr_traveler_template_applications')->where('id', $application->id)->update(['process_ids' => json_encode($ids)]);
            }
        }
        foreach ($rows->skip(1) as $row) $row->delete();
        return $removed;
    }
}
