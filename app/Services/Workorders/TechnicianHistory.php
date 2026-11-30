<?php

namespace App\Services\Workorders;

use App\Models\User;
use App\Models\Workorder;
use App\Models\WorkorderTechnicianTransfer;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

class TechnicianHistory
{
    /** Keep the complete assignment audit, but project only actual technicians into the visible chain. */
    public function chain(Workorder $workorder): \Illuminate\Support\Collection
    {
        $chain = collect();
        if ($workorder->is_draft || $workorder->technicianTransfers->isEmpty()) {
            return $chain;
        }

        $workorder->loadMissing(['technicianTransfers.fromUser.role', 'technicianTransfers.toUser.role']);
        $release = $this->draftRelease($workorder);
        $transfers = $workorder->technicianTransfers;
        if ($release) {
            $transfers = $transfers->filter(fn (WorkorderTechnicianTransfer $transfer) => $transfer->source_activity_id
                ? $transfer->source_activity_id > $release->id
                : $transfer->transferred_at->gt($release->created_at));
        }
        // A release that kept the draft assignee did not establish a new assignment.
        $carriedDraftOwner = $release && !array_key_exists('user_id', $release->getExtraProperty('attributes', []));
        $lastId = null;
        $lastName = null;
        foreach ($transfers as $transfer) {
            // An explicit previous technician wins if older audit entries are missing.
            if (!$carriedDraftOwner && $this->isParticipant($transfer->fromUser)) {
                $lastId = (int) $transfer->from_user_id;
                $lastName = $transfer->from_name;
            }
            $carriedDraftOwner = false;
            if (!$this->isParticipant($transfer->toUser)) {
                continue;
            }
            $nextId = (int) $transfer->to_user_id;
            if ($lastId !== null && $lastId !== $nextId) {
                $entry = clone $transfer;
                $entry->from_user_id = $lastId;
                $entry->from_name = $lastName;
                $chain->push($entry);
            }
            $lastId = $nextId;
            $lastName = $transfer->to_name;
        }

        return $chain;
    }

    private function draftRelease(Workorder $workorder): ?Activity
    {
        return $workorder->activities()->where('event', 'updated')
            ->where(fn ($changes) => $changes->whereNotNull('properties->old->is_draft')
                ->orWhereNotNull('properties->old->number'))
            ->latest('id')->get(['id', 'created_at', 'properties'])
            ->first(function (Activity $activity) use ($workorder): bool {
                $oldDraft = $activity->getExtraProperty('old.is_draft');
                $newDraft = $activity->getExtraProperty('attributes.is_draft');
                if ($oldDraft !== null) {
                    return (bool) $oldDraft && $newDraft !== null && !(bool) $newDraft;
                }

                // Older logs only captured the transition from a draft number to a WO number.
                $oldNumber = (int) $activity->getExtraProperty('old.number');
                $newNumber = (int) $activity->getExtraProperty('attributes.number');

                return $oldNumber > 0 && $oldNumber < 100000 && $newNumber >= 100000
                    && (!$workorder->draft_number || $oldNumber === $workorder->draft_number);
            });
    }

    public function isParticipant(?User $user): bool
    {
        return $user?->role !== null && !$user->roleIs(['Admin', 'Shipping']);
    }

    public function record(Workorder $workorder, ?int $from, ?int $to, ?string $note, ?int $activityId = null): void
    {
        if (!$from || $from === $to) {
            return; // Initial assignment is not a handover.
        }

        $stages = app(WorkStageService::class);
        $key = $stages->keysForWorkorders(collect([$workorder]))->get($workorder->id);
        WorkorderTechnicianTransfer::create([
            'workorder_id' => $workorder->id,
            'from_user_id' => $from,
            'to_user_id' => $to,
            'from_name' => $this->name($from),
            'to_name' => $this->name($to),
            'changed_by_id' => auth()->id(),
            'changed_by_name' => auth()->user()?->selection_name,
            'transferred_at' => now(),
            'stage_name' => $key ? $stages->workflowStages()->get($key)?->name : null,
            'note' => $note,
            'source_activity_id' => $activityId,
        ]);
    }

    private function name(?int $id): ?string
    {
        return $id ? (User::withoutGlobalScopes()->find($id)?->selection_name ?? 'User #'.$id) : null;
    }

    /** Import only explicit ID changes; never guess a date or reconstruct a past stage from today's data. */
    public function importActivityHistory(): void
    {
        DB::table('activity_log')->where('subject_type', (new Workorder)->getMorphClass())
            ->where('event', 'updated')->orderBy('id')->chunkById(500, function ($logs): void {
                foreach ($logs as $log) {
                    $properties = json_decode($log->properties, true);
                    $old = $properties['old'] ?? [];
                    $new = $properties['attributes'] ?? [];
                    if (!array_key_exists('user_id', $old) || !array_key_exists('user_id', $new)
                        || !ctype_digit((string) $old['user_id']) || !(int) $old['user_id']
                        || ($new['user_id'] !== null && !ctype_digit((string) $new['user_id']))) {
                        continue;
                    }
                    $from = (int) $old['user_id'];
                    $to = $new['user_id'] ? (int) $new['user_id'] : null;
                    if ($from === $to || !DB::table('workorders')->where('id', $log->subject_id)->exists()) {
                        continue;
                    }
                    $actor = $log->causer_type === (new User)->getMorphClass() ? $log->causer_id : null;
                    DB::table('workorder_technician_transfers')->insertOrIgnore([
                        'workorder_id' => $log->subject_id,
                        'from_user_id' => $from, 'to_user_id' => $to,
                        'from_name' => $this->name($from), 'to_name' => $this->name($to),
                        'changed_by_id' => $actor, 'changed_by_name' => $this->name($actor),
                        'transferred_at' => $log->created_at,
                        'source_activity_id' => $log->id,
                    ]);
                }
            });
    }
}
