<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Component;
use App\Models\StdProcess;
use App\Models\Workorder;
use App\Models\WorkorderStdAdjustment;
use App\Services\WorkorderStdProcessItemsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WorkorderStdReviewController extends Controller
{
    public function candidates(Request $request, Workorder $workorder, string $std, WorkorderStdProcessItemsService $items): JsonResponse
    {
        $this->authorizeReview($request, $workorder, $std);
        $data = $request->validate(['ipl' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9 -]+$/i']]);
        $parts = Component::with('manual:id,number')->whereIn('manual_id', $workorder->usedManualIds())
            ->where('ipl_num', 'like', trim($data['ipl']).'%')->orderBy('ipl_num')->limit(50)->get();
        $capacities = $items->reviewCapacities($workorder, $std, $parts);
        $adjustments = WorkorderStdAdjustment::where('workorder_id', $workorder->id)->where('std_type', $std)
            ->whereIn('component_id', $parts->modelKeys())->get()->keyBy('component_id');
        $manualOptions = [];

        return response()->json(['parts' => $parts->filter(fn (Component $part) => ($capacities[$part->id] ?? 0) > 0)
            ->map(function (Component $part) use ($std, $capacities, $adjustments, &$manualOptions): array {
                $manualOptions[$part->manual_id] ??= StdProcess::processPicklistOptionsForManual((int) $part->manual_id, $std);
                $adjustment = $adjustments->get($part->id);

                return ['id' => $part->id, 'ipl' => $part->ipl_num, 'part_number' => $part->part_number,
                    'description' => $part->name, 'cmm' => $part->manual?->number, 'max_qty' => $capacities[$part->id],
                    'qty' => min($adjustment?->added_qty ?? $capacities[$part->id], $capacities[$part->id]),
                    'selected_process' => $adjustment?->process, 'processes' => $manualOptions[$part->manual_id],
                ];
            })->values()]);
    }

    public function update(Request $request, Workorder $workorder, string $std, Component $component, WorkorderStdProcessItemsService $items): JsonResponse
    {
        $this->authorizeReview($request, $workorder, $std);
        $data = $request->validate([
            'action' => ['required', Rule::in(['quantity', 'crossout'])],
            'qty' => ['required_if:action,quantity', 'integer', 'min:1'],
            'process' => ['required_if:action,quantity', 'string', 'max:1000'],
            'crossed_out' => ['required_if:action,crossout', 'boolean'],
        ]);
        abort_unless(in_array((int) $component->manual_id, $workorder->usedManualIds(), true), 422);

        DB::transaction(function () use ($request, $workorder, $std, $component, $items, $data): void {
            $workorder = Workorder::whereKey($workorder->id)->lockForUpdate()->firstOrFail();
            $this->authorizeReview($request, $workorder, $std);
            if ($data['action'] === 'quantity') {
                $max = $items->reviewCapacities($workorder, $std, collect([$component]))->get($component->id, 0);
                $request->validate(['qty' => ['max:'.$max, 'integer'], 'process' => [
                    Rule::in(StdProcess::processPicklistValuesForManual((int) $component->manual_id, $std)),
                ]]);
                $values = ['added_qty' => (int) $data['qty'], 'process' => $data['process'], 'crossed_out' => false];
            } else {
                $row = collect($items->snapshotRowsForWorkorder($workorder, $std, true))->first(fn (array $row): bool =>
                    (int) $row['component_id'] === (int) $component->id && (int) $row['manual_id'] === (int) $component->manual_id);
                abort_unless($row && (empty($row['group_crossed_out']) || ! empty($row['manual_crossed_out'])), 422,
                    'This position is excluded by the workorder rules. Reload the form.');
                $values = ['crossed_out' => (bool) $data['crossed_out']];
            }
            WorkorderStdAdjustment::updateOrCreate([
                'workorder_id' => $workorder->id, 'std_type' => $std,
                'component_id' => $component->id, 'manual_id' => $component->manual_id,
            ], $values + ['user_id' => $request->user()->id]);
        });

        return response()->json(['ok' => true]);
    }

    private function authorizeReview(Request $request, Workorder $workorder, string $std): void
    {
        abort_unless(in_array($std, ['ndt', 'cad', 'stress'], true), 404);
        abort_unless($workorder->canEditStdReview($request->user()), 403);
    }
}
