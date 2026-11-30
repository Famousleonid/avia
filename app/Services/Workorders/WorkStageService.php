<?php

namespace App\Services\Workorders;

use App\Models\Main;
use App\Models\Task;
use App\Models\Workorder;
use App\Models\WorkStage;
use App\Services\Media\WorkorderPhotoStorageService;
use Illuminate\Support\Collection;

class WorkStageService
{
    // Evaluate in workflow order from last to first. Older workorders can be missing intermediate dates.
    private const MILESTONES = [
        'final_inspection' => [Task::FINAL_INSPECTION],
        'final_assembly_test' => ['wo submitted for final inspection', 'submitted for final inspection'],
        'ovh_in_process' => [], // Uses workorders.approve_at.
        'wait_approval' => ['in quotation'],
        'in_quotation' => ['wait records'],
        'wait_records' => ['post disassembly inspection'],
    ];

    public function workflowStages(): Collection
    {
        return WorkStage::whereNotNull('workflow_key')->orderBy('sort_order')->orderBy('id')
            ->get(['workflow_key', 'name', 'text_color'])->keyBy('workflow_key');
    }

    /** @param Collection<int, Workorder> $workorders */
    public function keysForWorkorders(Collection $workorders): Collection
    {
        return $this->resolveStages($workorders, false)->map(fn (?array $stage) => $stage['key'] ?? null);
    }

    /** @param Collection<int, Workorder> $workorders */
    public function stagesForWorkorders(Collection $workorders): Collection
    {
        return $this->resolveStages($workorders, true);
    }

    private function resolveStages(Collection $workorders, bool $withDates): Collection
    {
        if ($workorders->isEmpty()) {
            return collect();
        }

        $taskStages = $this->taskStages();
        $rows = $taskStages->isEmpty() ? collect() : Main::query()
            ->whereIntegerInRaw('workorder_id', $workorders->pluck('id')->all())
            ->whereIn('task_id', $taskStages->keys())
            ->orderByDesc('id')->get(['workorder_id', 'task_id', 'date_finish', 'ignore_row'])
            ->groupBy('workorder_id');

        $stages = $workorders->mapWithKeys(function (Workorder $workorder) use ($taskStages, $rows): array {
            return [$workorder->id => $this->recordedStage($taskStages, $rows->get($workorder->id, collect()), $workorder->approve_at)];
        });

        $withoutStage = $stages->filter(fn (?array $stage) => $stage === null);
        if ($withoutStage->isNotEmpty()) {
            $photos = WorkorderPhotoStorageService::photosOutsideReceiving($withoutStage->keys()->all());
            $withPhotos = $withDates
                ? $photos->selectRaw('model_id, MIN(created_at) as entered_at')->groupBy('model_id')->pluck('entered_at', 'model_id')
                : $photos->distinct()->pluck('model_id', 'model_id');

            foreach ($withPhotos as $id => $date) {
                $stages->put($id, ['key' => 'disassembly', 'date' => $withDates ? $date : null]);
            }
        }

        return $stages;
    }

    public function taskStages(): Collection
    {
        $stageByTaskName = [];
        foreach (self::MILESTONES as $stage => $names) {
            foreach ($names as $name) {
                $stageByTaskName[$name] = $stage;
            }
        }

        return Task::query()->inDisplayOrder()->get(['id', 'name', 'archived_at'])
            ->sortBy(fn (Task $task) => $task->archived_at !== null)
            ->mapWithKeys(function (Task $task) use ($stageByTaskName): array {
                $stage = $stageByTaskName[$task->workflowName()] ?? null;

                return $stage === null ? [] : [$task->id => $stage];
            });
    }

    /** Rows are ordered newest first, as the latest row for each task wins. */
    public function recordedStage(Collection $taskStages, Collection $rows, mixed $approval): ?array
    {
        $byTask = $rows->unique('task_id')->keyBy('task_id');
        $finished = ['ovh_in_process' => $approval];
        foreach ($taskStages as $taskId => $stage) {
            $row = $byTask->get($taskId);
            if ($row && !array_key_exists($stage, $finished)) {
                // A cleared current row takes precedence over an archived row for the same milestone.
                $finished[$stage] = $row->ignore_row ? null : $row->date_finish;
            }
        }

        foreach (array_keys(self::MILESTONES) as $stage) {
            if (($finished[$stage] ?? null) !== null) {
                return ['key' => $stage, 'date' => $finished[$stage]];
            }
        }

        return null;
    }
}
