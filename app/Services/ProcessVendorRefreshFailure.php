<?php

namespace App\Services;

use App\Exceptions\PartVariantGroupConflictException;
use App\Models\{Component, Manual, ManualPartGroup, Workorder};

/** Public diagnostic payload: never expose exception messages, SQL or stack traces. */
class ProcessVendorRefreshFailure
{
    public static function describe(\Throwable $error, ?int $workorderId): array
    {
        $result = ['failed_at' => now()->toIso8601String(), 'code' => 'refresh_failed',
            'message' => 'The server could not rebuild the queue.',
            'action' => 'Ask an administrator to check the server error log, then retry Refresh.'];
        try {
            if ($workorderId) {
                $wo = Workorder::find($workorderId);
                $result['workorder'] = ['id' => $workorderId, 'number' => $wo?->number];
            }
            if ($error instanceof PartVariantGroupConflictException) {
                $part = Component::withTrashed()->find($error->componentId);
                $manual = $part ? Manual::withTrashed()->find($part->manual_id) : null;
                $result['code'] = 'part_group_overlap';
                $result['message'] = 'The same component belongs to multiple active variant groups in the same scope.';
                $result['action'] = 'Open the manual → Parts → Part Groups. Review the groups below and keep this component in one correct variant group for this scope. Check saved WO selections before removing a duplicate. Then click Refresh. No group has been changed automatically.';
                $result['scope'] = $error->scope;
                $result['component'] = ['id' => $error->componentId, 'part_number' => $part?->part_number, 'ipl' => $part?->ipl_num, 'name' => $part?->name];
                $result['manual'] = $manual ? ['id' => $manual->id, 'number' => $manual->number,
                    'url' => route('manuals.show', $manual->id).'#nav-parts'] : null;
                $result['groups'] = ManualPartGroup::with('options.component')->whereIn('id', $error->groupIds)->get()->map(fn ($group) => [
                    'id' => $group->id, 'name' => $group->name,
                    'parts' => $group->options->map(fn ($option) => ['part_number' => $option->component?->part_number ?? $option->part_number,
                        'ipl' => $option->component?->ipl_num ?? $option->ipl_num])->values()->all(),
                ])->all();
            }
        } catch (\Throwable) {
            // A database outage must not replace the original failure with a diagnostic failure.
        }
        return $result;
    }
}
