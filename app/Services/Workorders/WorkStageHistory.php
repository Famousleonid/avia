<?php

namespace App\Services\Workorders;

use App\Models\Main;
use App\Models\User;
use App\Models\Workorder;
use App\Services\Media\WorkorderPhotoStorageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

class WorkStageHistory
{
    public function __construct(private WorkStageService $stages) {}

    public function forWorkorder(Workorder $workorder): array
    {
        $catalog = $this->stages->workflowStages();
        $taskStages = $this->stages->taskStages();
        $rows = $workorder->main()->whereIn('task_id', $taskStages->keys())
            ->get(['id', 'task_id', 'date_finish', 'ignore_row'])->keyBy('id')->toBase();
        $photo = WorkorderPhotoStorageService::photosOutsideReceiving([$workorder->id])
            ->orderBy('created_at')->orderBy('id')->first(['id', 'created_at']);
        $approval = $workorder->approve_at;
        $photosPresent = $photo !== null;
        $photoDate = $photo?->created_at;
        $logs = $this->activity($workorder, $rows->keys());
        $userType = (new User)->getMorphClass();
        $actors = User::withTrashed()->whereIn('id', $logs->where('causer_type', $userType)->pluck('causer_id')->filter()->unique())
            ->get(['id', 'name', 'selection_name_order'])->keyBy('id');

        $events = $logs->map(fn (Activity $log) => ['at' => $log->created_at, 'id' => $log->id, 'log' => $log]);
        if ($photoDate && !$logs->contains('log_name', 'work_stage_photo')) {
            $events->push(['at' => $photoDate, 'id' => 0, 'log' => null]);
        }

        $current = $this->currentStage($taskStages, $rows, $approval, $photosPresent, $photoDate);
        $history = [];

        // Start with the saved state so a pruned older log cannot invent an earlier transition.
        foreach ($events->sortBy([['at', 'desc'], ['id', 'desc']]) as $event) {
            $log = $event['log'];
            if ($log === null || $log->log_name === 'work_stage_photo') {
                $photosPresent = $log !== null && $log->getExtraProperty('present') === false;
                $photoDate = $photosPresent ? $log->getExtraProperty('photo_date') : null;
            } elseif ($log->log_name === 'workorder') {
                $approval = $log->getExtraProperty('old.approve_at');
            } else {
                $this->undoTaskChange($log, $rows, $taskStages);
            }

            $previous = $this->currentStage($taskStages, $rows, $approval, $photosPresent, $photoDate);
            if (($previous['key'] ?? null) !== ($current['key'] ?? null)) {
                $actor = $log?->causer_type === $userType ? $actors->get($log->causer_id) : null;
                $history[] = [
                    'from' => $catalog->get($previous['key'] ?? '')?->name,
                    'stage' => $catalog->get($current['key'] ?? '')?->name,
                    'date' => format_project_date($event['at']),
                    'time' => $log ? $event['at']?->format('H:i') : null,
                    'author' => $actor?->selection_name,
                    'recorded_only' => $log === null,
                ];
            }
            $current = $previous;
        }

        if ($current !== null) {
            $history[] = [
                'from' => null,
                'stage' => $catalog->get($current['key'])?->name,
                'date' => format_project_date($current['date']),
                'time' => null,
                'author' => null,
                'recorded_only' => true,
            ];
        }

        return $history;
    }

    private function currentStage(Collection $taskStages, Collection $rows, mixed $approval, bool $photosPresent, mixed $photoDate): ?array
    {
        return $this->stages->recordedStage($taskStages, $rows->sortKeysDesc(), $approval)
            ?? ($photosPresent ? ['key' => 'disassembly', 'date' => $photoDate] : null);
    }

    private function activity(Workorder $workorder, Collection $mainIds): Collection
    {
        return Activity::query()->where(function (Builder $query) use ($workorder, $mainIds): void {
            $query->where(function (Builder $wo) use ($workorder): void {
                $wo->where('subject_type', $workorder->getMorphClass())->where('subject_id', $workorder->id)
                    ->where(fn (Builder $source) => $source->where('log_name', 'work_stage_photo')->where('event', 'presence_changed')
                        ->orWhere(fn (Builder $approval) => $approval->where('log_name', 'workorder')
                            ->whereIn('event', ['created', 'updated'])
                            ->where(fn (Builder $change) => $change->whereNotNull('properties->attributes->approve_at')
                                ->orWhereNotNull('properties->old->approve_at'))));
            })->orWhere(function (Builder $main) use ($workorder, $mainIds): void {
                $main->where('log_name', 'main')->where('subject_type', (new Main)->getMorphClass())
                    ->whereIn('event', ['created', 'updated', 'deleted', 'ignore_row_toggled'])
                    ->where(fn (Builder $match) => $match->where('properties->workorder_id', $workorder->id)
                        ->orWhereIntegerInRaw('subject_id', $mainIds->all()));
            });
        })->get(['id', 'log_name', 'subject_id', 'event', 'causer_type', 'causer_id', 'properties', 'created_at'])->toBase();
    }

    private function undoTaskChange(Activity $log, Collection $rows, Collection $taskStages): void
    {
        $id = $log->subject_id;
        if ($log->event === 'created') {
            $rows->forget($id);
            return;
        }

        $current = $rows->get($id)?->getAttributes() ?? [];
        $old = $log->getExtraProperty('old', []);
        $values = $log->event === 'deleted' ? ($old ?: $log->getExtraProperty('attributes', [])) : $old;
        $previous = array_replace($current, $values);
        if ($taskStages->has($previous['task_id'] ?? 0)) {
            $rows->put($id, new Main($previous));
        } else {
            $rows->forget($id);
        }
    }
}
