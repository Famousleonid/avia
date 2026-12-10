<?php

namespace App\Services;

use App\Models\{Component, ManualPartGroup};
use Illuminate\Validation\ValidationException;

class PartVariantGroupWriteGuard
{
    /** Caller holds the manual row lock until the complete group/options save commits. */
    public function validate(int $manualId, array $data, ?int $exceptGroupId = null): void
    {
        $scopes = PartVariantGrouping::effectiveScopes($data['type'], $data['applies_to']);
        if ($scopes === []) return; // ASSY/KIT composition may legitimately reuse parts.
        $ids = $data['component_ids'];
        $groups = ManualPartGroup::where('manual_id', $manualId)
            ->whereIn('type', [ManualPartGroup::TYPE_ALTERNATIVE, ManualPartGroup::TYPE_OVERSIZE])
            ->when($exceptGroupId, fn ($query) => $query->where('id', '<>', $exceptGroupId))
            ->whereHas('options', fn ($query) => $query->whereIn('component_id', $ids))
            ->with(['options' => fn ($query) => $query->whereIn('component_id', $ids)])
            ->orderBy('id')->get();
        $parts = Component::whereIn('id', $ids)->get()->keyBy('id');
        $errors = [];
        foreach ($groups as $group) {
            $overlap = array_intersect($scopes, PartVariantGrouping::effectiveScopes($group->type, $group->applies_to));
            if ($overlap === []) continue;
            $labels = implode(', ', array_map('strtoupper', $overlap));
            foreach ($group->options as $option) {
                $part = $parts->get($option->component_id);
                $errors[] = "Cannot save: P/N {$part?->part_number}, IPL {$part?->ipl_num} already belongs to group #{$group->id} \"{$group->name}\" in {$labels}. Edit that group or remove this part from the new selection. A component can belong to only one variant group in the same scope.";
            }
        }
        if ($errors !== []) throw ValidationException::withMessages(['component_ids' => $errors]);
    }
}
