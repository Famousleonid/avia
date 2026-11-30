<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $lastChanges = DB::table('activity_log')
            ->where('log_name', 'workorder')
            ->where('subject_type', \App\Models\Workorder::class)
            ->where('event', 'updated')
            ->where(fn ($query) => $query->whereJsonContainsKey('properties->attributes->approve_at')
                ->orWhereJsonContainsKey('properties->attributes->approve_name'))
            ->selectRaw('subject_id, MAX(id) as activity_id')
            ->groupBy('subject_id');

        DB::table('workorders as wo')
            ->joinSub($lastChanges, 'approval', 'approval.subject_id', '=', 'wo.id')
            ->join('activity_log as entry', 'entry.id', '=', 'approval.activity_id')
            ->leftJoin('users as actor', fn ($join) => $join->on('actor.id', '=', 'entry.causer_id')
                ->where('entry.causer_type', '=', \App\Models\User::class))
            ->whereNotNull('entry.created_at')
            ->select('wo.id', 'wo.approve_at', 'wo.approve_name', 'entry.properties', 'entry.created_at', 'actor.name as actor_name')
            ->chunkById(500, function ($workorders): void {
                foreach ($workorders as $workorder) {
                    $attributes = json_decode($workorder->properties, true)['attributes'] ?? [];
                    if (! array_key_exists('approve_at', $attributes)) {
                        continue;
                    }

                    $loggedDate = $attributes['approve_at'];
                    try {
                        $sameDate = $loggedDate === null ? $workorder->approve_at === null
                            : ($workorder->approve_at !== null && Carbon::parse($loggedDate)->equalTo(Carbon::parse($workorder->approve_at)));
                    } catch (\InvalidArgumentException) {
                        continue;
                    }
                    if (! $sameDate || (array_key_exists('approve_name', $attributes) && $attributes['approve_name'] !== $workorder->approve_name)) {
                        continue;
                    }

                    DB::table('workorders')->where('id', $workorder->id)
                        ->whereNull('approval_changed_at')
                        ->where('approve_at', $workorder->approve_at)
                        ->where('approve_name', $workorder->approve_name)
                        ->update([
                            'approval_changed_by' => $workorder->approve_name ?: $workorder->actor_name,
                            'approval_changed_at' => $workorder->created_at,
                        ]);
                }
            }, 'wo.id', 'id');
    }

    public function down(): void
    {
        // The approval metadata is removed with its columns.
    }
};
