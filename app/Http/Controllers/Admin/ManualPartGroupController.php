<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Component;
use App\Models\Manual;
use App\Models\ManualPartGroup;
use App\Models\ManualPartGroupCoverage;
use App\Models\ManualPartGroupOption;
use App\Models\WorkorderPartGroupSelection;
use App\Services\WorkorderStdProcessItemsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ManualPartGroupController extends Controller
{
    public function store(Request $request, Manual $manual): JsonResponse
    {
        $this->authorizeManualUpdate($request, $manual, true);
        $group = DB::transaction(function () use ($request, $manual): ManualPartGroup {
            $manual = Manual::whereKey($manual->id)->lockForUpdate()->firstOrFail();
            $data = $this->validatedData($request, $manual);
            app(\App\Services\PartVariantGroupWriteGuard::class)->validate((int) $manual->id, $data);
            $group = ManualPartGroup::query()->create([
                'manual_id' => $manual->id,
                'manual_service_bulletin_id' => $data['manual_service_bulletin_id'] ?? null,
                'code' => $this->nextCode(),
                'name' => $data['name'],
                'behavior' => ManualPartGroup::behaviorForType($data['type']),
                'type' => $data['type'],
                'applies_to' => array_values($data['applies_to']),
                'notes' => $data['notes'] ?? null,
                'created_by_user_id' => $request->user()?->id,
            ]);

            $this->replaceOptions($group, $data, false);

            return $group;
        }, 3);

        app(WorkorderStdProcessItemsService::class)->invalidateForManual((int) $manual->id);

        return response()->json([
            'success' => true,
            'message' => 'Part group created.',
            'group' => $this->serializeGroup($group->fresh([
                'options.coverages.component',
                'options.coverages.coveredOption.group',
                'options.coverages.coveredOption.coverages',
                'serviceBulletin',
            ])),
        ]);
    }

    public function update(Request $request, Manual $manual, ManualPartGroup $partGroup): JsonResponse
    {
        $this->authorizeManualUpdate($request, $manual, true);
        $this->ensureGroupBelongsToManual($partGroup, $manual);
        DB::transaction(function () use ($request, $manual, $partGroup): void {
            $manual = Manual::whereKey($manual->id)->lockForUpdate()->firstOrFail();
            $partGroup = ManualPartGroup::whereKey($partGroup->id)->lockForUpdate()->firstOrFail();
            $data = $this->validatedData($request, $manual, $partGroup);
            app(\App\Services\PartVariantGroupWriteGuard::class)->validate((int) $manual->id, $data, (int) $partGroup->id);
            $oldBehavior = $partGroup->behavior;
            $oldType = $partGroup->type;
            $oldScopes = $partGroup->applies_to ?: [];
            $newBehavior = ManualPartGroup::behaviorForType($data['type']);

            if (in_array($oldType, [ManualPartGroup::TYPE_ASSY, ManualPartGroup::TYPE_OVERSIZE], true)
                && ! in_array($data['type'], [ManualPartGroup::TYPE_ASSY, ManualPartGroup::TYPE_OVERSIZE], true)) {
                $this->removeIncomingOptionCoverages($partGroup->options()->pluck('id')->all());
            }

            $partGroup->update([
                'manual_service_bulletin_id' => $data['manual_service_bulletin_id'] ?? null,
                'name' => $data['name'],
                'behavior' => $newBehavior,
                'type' => $data['type'],
                'applies_to' => array_values($data['applies_to']),
                'notes' => $data['notes'] ?? null,
            ]);

            if ($oldBehavior !== $newBehavior) {
                $this->removeIncomingOptionCoverages($partGroup->options()->pluck('id')->all());
                WorkorderPartGroupSelection::query()
                    ->where('manual_part_group_id', $partGroup->id)
                    ->delete();
                $partGroup->options()->delete();
            }

            $this->replaceOptions($partGroup, $data, true, $oldScopes);
        }, 3);

        app(WorkorderStdProcessItemsService::class)->invalidateForManual((int) $manual->id);

        return response()->json([
            'success' => true,
            'message' => 'Part group updated.',
            'group' => $this->serializeGroup($partGroup->fresh([
                'options.coverages.component',
                'options.coverages.coveredOption.group',
                'options.coverages.coveredOption.coverages',
                'serviceBulletin',
            ])),
        ]);
    }

    public function destroy(Request $request, Manual $manual, ManualPartGroup $partGroup): JsonResponse
    {
        $this->authorizeManualUpdate(
            $request, $manual, allowAssignedGroupDelete: in_array($partGroup->type, [
                ManualPartGroup::TYPE_ASSY, ManualPartGroup::TYPE_ALTERNATIVE, ManualPartGroup::TYPE_OVERSIZE,
            ], true)
        );
        $this->ensureGroupBelongsToManual($partGroup, $manual);
        DB::transaction(function () use ($manual, $partGroup): void {
            Manual::whereKey($manual->id)->lockForUpdate()->firstOrFail();
            $partGroup = ManualPartGroup::whereKey($partGroup->id)->lockForUpdate()->firstOrFail();
            $this->removeIncomingOptionCoverages($partGroup->options()->pluck('id')->all());
            $partGroup->delete();
        }, 3);
        app(WorkorderStdProcessItemsService::class)->invalidateForManual((int) $manual->id);

        return response()->json(['success' => true, 'message' => 'Part group deleted.']);
    }

    private function validatedData(Request $request, Manual $manual, ?ManualPartGroup $partGroup = null): array
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'type' => ['required', Rule::in(ManualPartGroup::validTypes())],
            'applies_to' => ['required', 'array', 'min:1'],
            'applies_to.*' => [Rule::in(ManualPartGroup::validScopes())],
            'manual_service_bulletin_id' => ['nullable', 'integer', 'exists:manual_service_bulletins,id'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'component_ids' => ['nullable', 'array'],
            'component_ids.*' => ['integer', 'distinct', 'exists:components,id'],
            'default_component_id' => ['nullable', 'integer'],
            'included_group_option_ids' => ['nullable', 'array'],
            'included_group_option_ids.*' => ['integer', 'distinct', 'exists:manual_part_group_options,id'],
            'included_group_qty' => ['nullable', 'array'],
            'included_group_qty.*' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'kit_default_coverage_ids' => ['sometimes', 'array'],
            'kit_default_coverage_ids.*' => ['integer', 'distinct'],
            'order_part_number' => ['nullable', 'string', 'max:100'],
            'order_ipl_num' => ['nullable', 'string', 'max:50'],
            'member_qty' => ['nullable', 'array'],
            'member_qty.*' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'member_applies_to' => ['nullable', 'array'],
            'member_applies_to.*' => ['nullable', 'array', 'min:1'],
            'member_applies_to.*.*' => [Rule::in(ManualPartGroup::validScopes())],
        ]);

        $componentIds = collect($data['component_ids'] ?? [])->map(fn ($id): int => (int) $id)->unique()->values();
        $includedOptionIds = collect($data['included_group_option_ids'] ?? [])->map(fn ($id): int => (int) $id)->unique()->values();
        $isAssy = $data['type'] === ManualPartGroup::TYPE_ASSY;
        $manualIds = $isAssy
            ? Manual::query()->whereKey($manual->manualPackageIds())->pluck('id')->all()
            : [$manual->id];
        // A removed Additional Manual should not prevent saving other changes to an existing ASSY.
        $existingCoverages = $isAssy && $partGroup?->type === ManualPartGroup::TYPE_ASSY
            ? ($partGroup->options()->first()?->coverages()->get() ?? collect())
            : collect();
        $components = Component::query()
            ->whereIn('id', $componentIds)
            ->where(function ($query) use ($manualIds, $existingCoverages): void {
                $query->whereIn('manual_id', $manualIds)
                    ->orWhereIn('id', $existingCoverages->pluck('component_id')->filter());
            })
            ->get(['id', 'manual_id', 'part_number', 'ipl_num'])
            ->keyBy('id');
        if ($components->count() !== $componentIds->count()) {
            throw ValidationException::withMessages(['component_ids' => $isAssy
                ? 'Select parts from this manual or its Additional Manuals.'
                : 'Every selected part must belong to this manual.']);
        }

        $behavior = ManualPartGroup::behaviorForType($data['type']);
        if ($behavior === ManualPartGroup::BEHAVIOR_CHOOSE_ONE && $componentIds->count() < 2) {
            throw ValidationException::withMessages(['component_ids' => 'Select at least two alternatives.']);
        }
        if ($behavior === ManualPartGroup::BEHAVIOR_CHOOSE_ONE
            && ! empty($data['default_component_id'])
            && ! $componentIds->contains((int) $data['default_component_id'])) {
            throw ValidationException::withMessages(['default_component_id' => 'The default option must be one of the selected parts.']);
        }
        if ($isAssy) {
            $assyPart = $components->get((int) ($data['default_component_id'] ?? 0));
            if (! $assyPart || (int) $assyPart->manual_id !== (int) $manual->id) {
                throw ValidationException::withMessages(['default_component_id' => 'Select the ASSY part from this manual.']);
            }
            $assyPartNumber = trim((string) $assyPart->part_number);

            if ($assyPartNumber === '') {
                throw ValidationException::withMessages(['default_component_id' => 'The selected ASSY part must have a P/N.']);
            }

            $data['order_part_number'] = $assyPartNumber;
            $data['order_ipl_num'] = trim((string) ($assyPart?->ipl_num ?? '')) ?: null;
            if (trim((string) ($data['name'] ?? '')) === ''
                || strcasecmp(trim((string) $data['name']), 'Default') === 0) {
                $data['name'] = $assyPartNumber;
            }
        }
        $data['name'] = trim((string) ($data['name'] ?? '')) ?: 'Default';
        if ($data['type'] === ManualPartGroup::TYPE_KIT && trim((string) ($data['order_part_number'] ?? '')) === '') {
            throw ValidationException::withMessages(['order_part_number' => 'New KIT P/N is required.']);
        }
        if ($data['type'] === ManualPartGroup::TYPE_ASSY && $componentIds->isEmpty()) {
            throw ValidationException::withMessages(['component_ids' => 'ASSY must contain the original part and any included parts.']);
        }
        if ($isAssy && $componentIds->isNotEmpty()) {
            $individualBushingIds = ManualPartGroupOption::query()
                ->whereIn('component_id', $componentIds)
                ->whereHas('group', fn ($group) => $group
                    ->whereIn('manual_id', $manualIds)
                    ->where('type', ManualPartGroup::TYPE_OVERSIZE))
                ->pluck('component_id')
                ->filter()
                ->unique();

            if ($individualBushingIds->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'component_ids' => 'Add the complete Bushing Original/Oversize group.',
                ]);
            }
        }
        if (! in_array($data['type'], [ManualPartGroup::TYPE_ASSY, ManualPartGroup::TYPE_KIT], true)
            && $includedOptionIds->isNotEmpty()) {
            throw ValidationException::withMessages(['included_group_option_ids' => 'Only an ASSY or KIT can include another group.']);
        }
        if ($data['type'] === ManualPartGroup::TYPE_KIT && $componentIds->isEmpty() && $includedOptionIds->isEmpty()) {
            throw ValidationException::withMessages(['component_ids' => 'KIT must contain at least one part or ASSY.']);
        }

        if ($includedOptionIds->isNotEmpty()) {
            $allowedNestedTypes = $data['type'] === ManualPartGroup::TYPE_ASSY
                ? [ManualPartGroup::TYPE_ASSY, ManualPartGroup::TYPE_OVERSIZE, ManualPartGroup::TYPE_ALTERNATIVE]
                : [ManualPartGroup::TYPE_ASSY];
            $includedOptions = ManualPartGroupOption::query()
                ->join('manual_part_groups as included_groups', 'included_groups.id', '=', 'manual_part_group_options.manual_part_group_id')
                ->whereIn('manual_part_group_options.id', $includedOptionIds)
                ->whereNull('included_groups.deleted_at')
                ->whereIn('included_groups.type', $allowedNestedTypes)
                ->where(function ($query) use ($manualIds, $existingCoverages): void {
                    $query->whereIn('included_groups.manual_id', $manualIds)
                        ->orWhereIn('manual_part_group_options.id', $existingCoverages->pluck('covered_manual_part_group_option_id')->filter());
                })
                ->orderBy('manual_part_group_options.id')
                ->lockForUpdate()
                ->get(['manual_part_group_options.id', 'manual_part_group_options.manual_part_group_id']);
            if ($includedOptions->count() !== $includedOptionIds->count()) {
                throw ValidationException::withMessages([
                    'included_group_option_ids' => $data['type'] === ManualPartGroup::TYPE_ASSY
                        ? 'Select ASSY, Alternative P/N, or Bushing Original/Oversize groups from this manual or its Additional Manuals.'
                        : 'A KIT may include only ASSY groups from this manual.',
                ]);
            }
            if ($includedOptions->pluck('manual_part_group_id')->unique()->count() !== $includedOptions->count()) {
                throw ValidationException::withMessages(['included_group_option_ids' => 'Select each included group only once.']);
            }

            $this->assertNoNestedGroupCycle($partGroup, $includedOptions->pluck('manual_part_group_id')->map(fn ($id): int => (int) $id)->all());
        }

        if (! empty($data['manual_service_bulletin_id']) && ! $manual->serviceBulletins()->whereKey($data['manual_service_bulletin_id'])->exists()) {
            throw ValidationException::withMessages(['manual_service_bulletin_id' => 'The Service Bulletin must belong to this manual.']);
        }

        $data['component_ids'] = $componentIds->all();
        $data['included_group_option_ids'] = $includedOptionIds->all();

        return $data;
    }

    private function replaceOptions(ManualPartGroup $group, array $data, bool $preserveExisting, array $oldScopes = []): void
    {
        $components = Component::query()->whereIn('id', $data['component_ids'])->get()->keyBy('id');

        if ($group->behavior === ManualPartGroup::BEHAVIOR_CHOOSE_ONE) {
            $existing = $preserveExisting
                ? $group->options()->get()->keyBy(fn (ManualPartGroupOption $option): int => (int) $option->component_id)
                : collect();
            $keptOptionIds = [];
            $originalComponentId = $data['default_component_id']
                ?? $existing->whereIn('component_id', $data['component_ids'])
                    ->firstWhere('option_kind', 'original')?->component_id
                ?? $data['component_ids'][0];

            foreach ($data['component_ids'] as $index => $componentId) {
                $component = $components->get($componentId);
                $option = $existing->get($componentId) ?: new ManualPartGroupOption([
                    'manual_part_group_id' => $group->id,
                ]);
                $option->fill([
                    'component_id' => $componentId,
                    'part_number' => (string) $component->part_number,
                    'ipl_num' => (string) $component->ipl_num,
                    'option_kind' => $group->type === ManualPartGroup::TYPE_OVERSIZE
                        ? ((int) $originalComponentId === (int) $componentId ? 'original' : 'oversize')
                        : 'alternate',
                    'is_default' => (int) ($group->type === ManualPartGroup::TYPE_OVERSIZE
                        ? $originalComponentId
                        : ($data['default_component_id'] ?? $data['component_ids'][0])) === $componentId,
                    'sort_order' => $index,
                ])->save();
                $keptOptionIds[] = (int) $option->id;
            }

            $this->removeUnusedOptions($group, $keptOptionIds);

            return;
        }

        $option = $preserveExisting ? $group->options()->first() : null;
        $option ??= new ManualPartGroupOption(['manual_part_group_id' => $group->id]);
        $option->fill([
            'component_id' => $group->type === ManualPartGroup::TYPE_ASSY
                ? (int) $data['default_component_id']
                : null,
            'part_number' => trim((string) $data['order_part_number']),
            'ipl_num' => trim((string) ($data['order_ipl_num'] ?? '')) ?: null,
            'option_kind' => $group->type === ManualPartGroup::TYPE_ASSY ? 'assy' : 'kit',
            'is_default' => true,
            'sort_order' => 0,
        ])->save();

        $this->removeUnusedOptions($group, [(int) $option->id]);
        // Imported conditional links are selected per workorder, not edited as
        // ordinary additive members in this form. Preserve them on group save.
        $keptCoverageIds = $option->coverages()->whereNotNull('choice_slot')->pluck('id')->all();
        $existingComponentCoverages = $option->coverages()->whereNotNull('component_id')->get()->keyBy('component_id');
        $existingAssyCoverages = $option->coverages()->whereNotNull('covered_manual_part_group_option_id')->get()->keyBy('covered_manual_part_group_option_id');

        foreach ($data['component_ids'] as $componentId) {
            $coverage = $existingComponentCoverages->get($componentId) ?: $option->coverages()->make([
                'component_id' => $componentId,
            ]);
            if (filled($coverage->choice_slot)) {
                continue;
            }
            $coverage->fill([
                'covered_manual_part_group_option_id' => null,
                'qty' => max(1, (int) ($data['member_qty'][$componentId] ?? 1)),
                'applies_to' => array_values($data['member_applies_to'][$componentId] ?? $data['applies_to']),
            ])->save();
            $keptCoverageIds[] = (int) $coverage->id;
        }

        foreach ($data['included_group_option_ids'] as $includedOptionId) {
            $coverage = $existingAssyCoverages->get($includedOptionId) ?: $option->coverages()->make([
                'covered_manual_part_group_option_id' => $includedOptionId,
            ]);
            if (filled($coverage->choice_slot)) {
                continue;
            }
            $scopes = $coverage->applies_to;
            if (! $scopes || (! array_diff($scopes, $oldScopes) && ! array_diff($oldScopes, $scopes))) {
                $scopes = $data['applies_to'];
            }
            $coverage->fill([
                'component_id' => null,
                'qty' => max(1, (int) ($data['included_group_qty'][$includedOptionId] ?? 1)),
                'applies_to' => array_values($scopes),
            ])->save();
            $keptCoverageIds[] = (int) $coverage->id;
        }

        $option->coverages()->whereNotIn('id', $keptCoverageIds)->delete();

        if (array_key_exists('kit_default_coverage_ids', $data)) {
            $defaults = $option->coverages()->whereNotNull('choice_slot')->whereIn('id', $data['kit_default_coverage_ids'])->get();
            if ($defaults->count() !== count($data['kit_default_coverage_ids'])
                || $defaults->unique(fn ($coverage) => trim($coverage->choice_slot))->count() !== $defaults->count()
                || $defaults->contains(fn ($coverage): bool => ! $coverage->appliesTo(ManualPartGroup::SCOPE_PRL))) {
                throw ValidationException::withMessages([
                    'kit_default_coverage_ids' => 'Select at most one PRL member per KIT choice in this group.',
                ]);
            }

            $option->coverages()->where('is_kit_default', true)->whereNotIn('id', $defaults->modelKeys())->update(['is_kit_default' => false]);
            $option->coverages()->whereIn('id', $defaults->modelKeys())->where('is_kit_default', false)->update(['is_kit_default' => true]);
        }
    }

    private function removeUnusedOptions(ManualPartGroup $group, array $keptOptionIds): void
    {
        $removedOptionIds = $group->options()->whereNotIn('id', $keptOptionIds)->pluck('id');
        if ($removedOptionIds->isEmpty()) {
            return;
        }

        WorkorderPartGroupSelection::query()
            ->whereIn('manual_part_group_option_id', $removedOptionIds)
            ->delete();
        $this->removeIncomingOptionCoverages($removedOptionIds->all());
        $group->options()->whereIn('id', $removedOptionIds)->delete();
    }

    /**
     * Reject direct and indirect nesting cycles such as ASSY A -> ASSY B -> ASSY A.
     *
     * @param  array<int, int>  $includedGroupIds
     */
    private function assertNoNestedGroupCycle(?ManualPartGroup $parentGroup, array $includedGroupIds): void
    {
        if (! $parentGroup || ! $parentGroup->exists || $includedGroupIds === []) {
            return;
        }

        $parentGroupId = (int) $parentGroup->id;
        if (in_array($parentGroupId, $includedGroupIds, true)) {
            throw ValidationException::withMessages(['included_group_option_ids' => 'A group cannot include itself.']);
        }

        $visited = [];
        $pending = $includedGroupIds;
        while ($pending !== []) {
            if (in_array($parentGroupId, $pending, true)) {
                throw ValidationException::withMessages([
                    'included_group_option_ids' => 'This selection creates a circular ASSY composition.',
                ]);
            }
            $visited = array_merge($visited, $pending);
            // Read current edges under lock so competing saves cannot create a cycle across manuals.
            $activeGroups = ManualPartGroup::query()->whereKey($pending)->orderBy('id')->lockForUpdate()->pluck('id');
            $next = ManualPartGroupCoverage::query()
                ->join('manual_part_group_options as parent_options', 'parent_options.id', '=', 'manual_part_group_coverages.manual_part_group_option_id')
                ->join('manual_part_group_options as child_options', 'child_options.id', '=', 'manual_part_group_coverages.covered_manual_part_group_option_id')
                ->whereIn('parent_options.manual_part_group_id', $activeGroups)
                ->whereNull('parent_options.deleted_at')
                ->whereNull('child_options.deleted_at')
                ->lockForUpdate()
                ->pluck('child_options.manual_part_group_id')
                ->map(fn ($id): int => (int) $id)->unique()->all();
            $pending = array_values(array_diff($next, $visited));
        }
    }

    private function removeIncomingOptionCoverages(array $optionIds): void
    {
        if ($optionIds === []) {
            return;
        }

        ManualPartGroupCoverage::query()
            ->whereIn('covered_manual_part_group_option_id', $optionIds)
            ->delete();
    }

    private function authorizeManualUpdate(
        Request $request, Manual $manual, bool $allowAssignedEdit = false, bool $allowAssignedGroupDelete = false
    ): void
    {
        $user = $request->user();
        // ASSY, Alternative and Bushing deletion accepts an explicit manual assignment.
        // Full access alone and KIT deletion keep their existing rules.
        $hasGroupAccess = $user && (
            ($allowAssignedEdit && $user->hasFullManualsAccess())
            || (($allowAssignedEdit || $allowAssignedGroupDelete)
                && $user->permittedManuals()->where('manuals.id', $manual->id)->exists())
        );
        abort_unless($user && ($user->roleIs('Admin') || $user->can('manuals.update', $manual) || $hasGroupAccess), 403);
        $manual->loadMissing('partLock');
        abort_if($manual->partLock && ! $request->user()->canManageLockedManualParts(), 423, 'Manual parts are locked.');
    }

    private function ensureGroupBelongsToManual(ManualPartGroup $group, Manual $manual): void
    {
        abort_unless((int) $group->manual_id === (int) $manual->id, 404);
    }

    private function nextCode(): string
    {
        do {
            $code = 'MPG-'.Str::upper(Str::random(8));
        } while (ManualPartGroup::withTrashed()->where('code', $code)->exists());

        return $code;
    }

    private function serializeGroup(ManualPartGroup $group): array
    {
        return [
            'id' => (int) $group->id,
            'manual_id' => (int) $group->manual_id,
            'code' => $group->code,
            'name' => $group->name,
            'type' => $group->type,
            'behavior' => $group->behavior,
            'applies_to' => $group->applies_to,
            'service_bulletin_id' => $group->manual_service_bulletin_id,
            'notes' => $group->notes,
            'options' => $group->options->map(fn (ManualPartGroupOption $option): array => [
                'id' => (int) $option->id,
                'component_id' => $option->component_id ? (int) $option->component_id : null,
                'part_number' => $option->part_number,
                'ipl_num' => $option->ipl_num,
                'option_kind' => $option->option_kind,
                'is_default' => (bool) $option->is_default,
                'coverages' => $option->coverages->map(fn ($coverage): array => [
                    'id' => (int) $coverage->id,
                    'component_id' => $coverage->component_id ? (int) $coverage->component_id : null,
                    'covered_option_id' => $coverage->covered_manual_part_group_option_id
                        ? (int) $coverage->covered_manual_part_group_option_id
                        : null,
                    'qty' => (int) $coverage->qty,
                    'choice_slot' => $coverage->choice_slot,
                    'is_kit_default' => (bool) $coverage->is_kit_default,
                    'applies_to' => $coverage->applies_to,
                    'part_number' => $coverage->component?->part_number,
                    'manual_id' => $coverage->component?->manual_id,
                    'ipl_num' => $coverage->component?->ipl_num,
                    'name' => $coverage->component?->name,
                    'covered_option' => $coverage->coveredOption ? [
                        'manual_id' => $coverage->coveredOption->group?->manual_id,
                        'part_number' => $coverage->coveredOption->part_number,
                        'ipl_num' => $coverage->coveredOption->ipl_num,
                        'group_name' => $coverage->coveredOption->group?->name,
                        'component_ids' => $coverage->coveredOption->coverages
                            ->pluck('component_id')
                            ->filter()
                            ->map(fn ($componentId): int => (int) $componentId)
                            ->values()
                            ->all(),
                    ] : null,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }
}
