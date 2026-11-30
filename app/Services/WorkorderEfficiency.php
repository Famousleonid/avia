<?php

namespace App\Services;

use App\Models\Main;
use App\Models\Workorder;
use App\Services\Media\WorkorderPhotoStorageService;
use Carbon\CarbonImmutable;

class WorkorderEfficiency
{
    public function partFamily(string $number): string
    {
        $number = preg_replace('/\s+/', '', mb_strtoupper($number));
        // Keep the full base number; only the final dash suffix identifies a variant.
        $lastDash = strrpos($number, '-');
        return $lastDash === false ? $number : substr($number, 0, $lastDash);
    }

    public function report(?string $partNumber): array
    {
        $calendar = new OntarioWorkingDays();
        // Match Workorder::isOverhaul without relying on a database-specific instruction ID.
        $overhauls = Workorder::query()->whereHas('instruction', fn ($q) =>
            $q->whereRaw('LOWER(TRIM(name)) = ?', ['overhaul']));
        // Only numbers used in overhaul headers, including retired units.
        $storedNumbers = (clone $overhauls)->join('units', 'units.id', '=', 'workorders.unit_id')
            ->whereNotNull('units.part_number')->where('units.part_number', '<>', '')
            ->distinct()->orderBy('units.part_number')->pluck('units.part_number');
        $families = $storedNumbers->groupBy(fn ($number) => $this->partFamily($number));
        $partNumbers = $families->keys()->sort()->values();
        $partNumber = $partNumber ? preg_replace('/\s+/', '', mb_strtoupper($partNumber)) : null;
        // Select options already contain family keys, which may themselves contain dashes.
        if ($partNumber !== null && !$families->has($partNumber)) {
            $partNumber = $this->partFamily($partNumber);
        }
        $matchingNumbers = $families->get($partNumber, collect());
        $workorders = (clone $overhauls)->with(['user' => fn ($q) => $q->withTrashed()])
            ->whereHas('unit', fn ($q) => $q->whereIn('part_number', $matchingNumbers))
            ->when(!$partNumber, fn ($q) => $q->whereRaw('1 = 0'))
            ->orderBy('number')->orderBy('id')->get();
        $submissionNames = ['3. WO Submitted to inspection', 'WO Submitted to inspection'];
        $inspectionName = 'Post Disassembly inspection';
        $workorderIds = $workorders->modelKeys();
        $stages = $workorders->isEmpty() ? collect() : Main::with('task:id,name')->whereIntegerInRaw('workorder_id', $workorderIds)
            ->whereHas('task', fn ($q) => $q->whereIn('name', [...$submissionNames, $inspectionName]))
            ->orderByDesc('id')->get(['id', 'workorder_id', 'task_id', 'date_finish', 'ignore_row'])->groupBy('workorder_id');
        $firstPhotos = $workorders->isEmpty() ? collect() : WorkorderPhotoStorageService::photosOutsideReceiving($workorderIds)
            ->selectRaw('model_id, MIN(created_at) as first_photo_at')
            ->groupBy('model_id')->pluck('first_photo_at', 'model_id');
        $rows = [];
        $allDays = [];
        foreach ($workorders as $wo) {
            $key = $wo->user_id ?: 0;
            $rows[$key] ??= ['name' => $wo->user?->selection_name ?: 'Unassigned', 'cells' => [], 'days' => []];
            $inspectionStages = $stages->get($wo->id, collect())->unique('task_id')
                ->filter(fn ($row) => !$row->ignore_row && $row->date_finish);
            $inspection = $inspectionStages->first(fn ($row) => in_array($row->task->name, $submissionNames, true))
                ?? $inspectionStages->first(fn ($row) => $row->task->name === $inspectionName);
            $firstPhoto = $firstPhotos->get($wo->id);
            $start = $firstPhoto === null ? $wo->open_at?->copy()->startOfDay() : CarbonImmutable::parse($firstPhoto)->startOfDay();
            $finish = $inspection?->date_finish;
            $days = null;
            $note = 'Dates not completed';
            if ($start && $finish) {
                $startLabel = $firstPhoto === null ? 'WO Open date' : 'First photo';
                $note = $startLabel.' → '.$inspection->task->name.': '.format_project_date($start).' → '.format_project_date($finish);
                if ($finish->gte($start)) {
                    $days = $calendar->between($start, $finish);
                } else {
                    $note .= ' (invalid date range)';
                }
            }
            $rows[$key]['cells'][$wo->id] = compact('days', 'note');
            if ($days !== null) {
                $rows[$key]['days'][] = $days;
                $allDays[] = $days;
            }
        }
        foreach ($rows as &$row) {
            $row['average'] = count($row['days']) ? array_sum($row['days']) / count($row['days']) : null;
        }
        unset($row);
        $rows = collect($rows)->sortBy('name')->values();
        $average = count($allDays) ? array_sum($allDays) / count($allDays) : null;
        return compact('partNumbers', 'partNumber', 'workorders', 'rows', 'average');
    }
}
