<?php

namespace App\Services;

use App\Models\{ProcessName, TdrProcess};
use Illuminate\Validation\ValidationException;

final class TdrMachiningEc
{
    /** Called inside the parent TDR transaction, after saving the source. */
    public static function sync(TdrProcess $source, array $oldIds): void
    {
        $source->unsetRelation('processName');
        $needsEc = TdrMachiningSelection::kind($source->processName) === 'EC';
        $ecName = ProcessName::whereIdentityName('EC')->first();
        if (!$ecName && !$needsEc) return;
        $ecName ??= ProcessName::create(['name' => 'EC', 'process_sheet_name' => 'EC', 'form_number' => 'EC', 'sequence_exempt' => true]);
        $newIds = TdrProcess::normalizeStoredProcessIds($source->processes);
        $others = TdrProcess::with('processName')->where('tdrs_id', $source->tdrs_id)->where('id', '!=', $source->id)->orderBy('id')->lockForUpdate()->get();
        $neededElsewhere = $others->filter(fn ($row) => ! $row->processName?->hasIdentity(['EC'])
            && ($row->ec || TdrMachiningSelection::kind($row->processName) === 'EC'))
            ->flatMap(fn ($row) => TdrProcess::normalizeStoredProcessIds($row->processes))->unique()->all();
        $companions = $others->filter(fn ($row) => (int) $row->process_names_id === (int) $ecName->id && !$row->standalone_ec_only);
        $covered = [];
        foreach ($companions as $row) {
            $ids = TdrProcess::normalizeStoredProcessIds($row->processes);
            if (!array_intersect($ids, array_merge($oldIds, $newIds))) continue;
            // Dates, including Promise, protect the entire recorded EC operation.
            if ($row->date_start || $row->date_finish || $row->date_promise) {
                $covered = array_merge($covered, $ids);
                continue;
            }
            $keep = array_values(array_filter($ids, fn ($id) => !in_array($id, $oldIds, true) || in_array($id, $neededElsewhere, true)));
            if ($needsEc) $keep = array_values(array_unique(array_merge($keep, $newIds)));
            if ($keep === $ids) { $covered = array_merge($covered, $ids); continue; }
            if ($row->hasAssignedExternalRo() && auth()->user()?->roleIs(['Technician', 'Team Leader'])) {
                throw ValidationException::withMessages(['processes' => 'The linked EC has an assigned RO. Only Admin or Manager can change it.']);
            }
            if (!$keep) $row->delete();
            else $row->update(['processes' => $keep,
                'specification_descriptions' => TdrProcess::selectedSpecificationDescriptions($keep, $row->specification_descriptions ?? [])]);
            $covered = array_merge($covered, $keep);
        }
        $missing = array_values(array_diff($newIds, $covered));
        if ($needsEc && $missing) {
            TdrProcess::create(['tdrs_id' => $source->tdrs_id, 'process_names_id' => $ecName->id,
                'processes' => $missing, 'description' => $source->description,
                'specification_descriptions' => TdrProcess::selectedSpecificationDescriptions($missing, $source->specification_descriptions ?? []),
                'sort_order' => (TdrProcess::where('tdrs_id', $source->tdrs_id)->max('sort_order') ?? 0) + 1,
                'ec' => false, 'standalone_ec_only' => false, 'in_traveler' => false]);
        }
        if ($needsEc) self::placeAfterSource($source, $ecName->id, $newIds);
    }

    private static function placeAfterSource(TdrProcess $source, int $ecNameId, array $specIds): void
    {
        $rows = TdrProcess::where('tdrs_id', $source->tdrs_id)->orderBy('sort_order')->orderBy('id')->lockForUpdate()->get();
        $linked = $rows->filter(fn ($row) => (int) $row->process_names_id === $ecNameId
            && !$row->standalone_ec_only && !$row->in_traveler
            && array_intersect($specIds, TdrProcess::normalizeStoredProcessIds($row->processes)));
        if ($linked->isEmpty()) return;
        // Do not split or change membership of an existing Traveler block.
        $anchor = $source->in_traveler
            ? $rows->filter(fn ($row) => $row->in_traveler && ($row->traveler_group ?: 1) === ($source->traveler_group ?: 1))->last()
            : $source;
        $ordered = collect();
        foreach ($rows->whereNotIn('id', $linked->pluck('id')) as $row) {
            $ordered->push($row);
            if ($row->id === $anchor->id) foreach ($linked as $ec) $ordered->push($ec);
        }
        foreach ($ordered as $index => $row) {
            if ((int) $row->sort_order !== $index + 1) $row->update(['sort_order' => $index + 1]);
        }
    }
}
