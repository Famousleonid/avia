<?php

namespace App\Services\Workorders;

use App\Models\Main;
use App\Models\Task;
use App\Models\User;
use App\Models\Workorder;

class FinalInspectionCompletion
{
    public function saveTask(Main $main, Task $task, User $actor, bool $hasFinish): Main
    {
        if (!$hasFinish || $task->workflowName() !== Task::FINAL_INSPECTION || $task->archived_at !== null
            || $task->generalTask?->catalog_removed_at !== null) {
            $main->save();

            return $main;
        }

        return $main->getConnection()->transaction(function () use ($main, $actor): Main {
            $workorder = Workorder::whereKey($main->workorder_id)->lockForUpdate()->firstOrFail();
            $current = Main::where('workorder_id', $workorder->id)->where('task_id', $main->task_id)
                ->latest('id')->lockForUpdate()->first();
            $previousFinish = $current?->date_finish?->toDateString();

            // Use the locked row if another request inserted or edited it in the meantime.
            if ($current && (!$main->exists || $current->is($main))) {
                $changes = $main->exists ? $main->getDirty() : $main->getAttributes();
                $changes['date_finish'] = $main->date_finish;
                if ($previousFinish !== $main->date_finish?->toDateString()) {
                    $changes['user_id'] = $actor->id;
                }
                $main = $current->fill($changes);
            }

            $main->save();
            if ($main->ignore_row || ($current && !$current->is($main))) {
                return $main;
            }

            $finish = $main->date_finish?->toDateString();
            $done = $workorder->done_at?->toDateString();
            if ($done !== $finish && ($finish !== null || $done === $previousFinish)) {
                $workorder->forceFill([
                    'done_at' => $finish,
                    'done_user_id' => $finish === null ? null : $actor->id,
                ])->save();
            }

            return $main;
        });
    }
}
