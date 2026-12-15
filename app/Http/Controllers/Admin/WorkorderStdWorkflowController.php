<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProcessName;
use App\Models\ProcessVendorCheck;
use App\Models\ProcessVendorRepairOrder;
use App\Models\StdProcess;
use App\Models\TdrProcess;
use App\Models\Workorder;
use App\Services\ProcessVendorQueue;
use App\Services\WorkorderStdListProcessesService;
use App\Services\WorkorderStdProcessItemsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WorkorderStdWorkflowController extends Controller
{
    public function preview(
        Request $request,
        Workorder $workorder,
        TdrPrintFormController $forms,
        WorkorderStdProcessItemsService $items,
        ProcessVendorQueue $queue,
    ) {
        abort_unless($workorder->canApplyStdReview($request->user()), 403);

        $candidate = clone $workorder;
        $candidate->std_workflow_version = Workorder::STD_REVIEW_V1;
        $reviewRows = $forms->prlReviewRows($candidate);
        $prl = [
            'current' => $forms->prlPrintRows($workorder)->count(),
            'ordinary' => $forms->prlPrintRows($candidate)->count(),
            'review' => $reviewRows->count(),
        ];
        $orders = $reviewRows->whereNotNull('review_tdr_id');
        $processQty = collect(StdProcess::validStdValues())->mapWithKeys(fn (string $type): array => [
            $type => collect($items->snapshotRowsForWorkorder($candidate, $type, true))->sum('qty'),
        ]);
        $queueRows = $queue->shippingState($queue->rows([$workorder->id], $candidate))
            ->reject(fn (array $row): bool => (bool) $row['repair_order_id'])
            ->countBy('source');
        $existingHistory = $this->hasExistingHistory($workorder);

        $view = $request->boolean('fragment') ? 'admin.tdrs.partials.std-workflow-summary' : 'admin.tdrs.std-workflow-preview';

        return response()->view($view, compact('workorder', 'prl', 'orders', 'processQty', 'queueRows', 'existingHistory'))
            ->header('Cache-Control', 'no-store, private');
    }

    public function apply(Request $request, Workorder $workorder, WorkorderStdProcessItemsService $items)
    {
        DB::transaction(function () use ($request, $workorder, $items): void {
            $locked = Workorder::whereKey($workorder->id)->lockForUpdate()->firstOrFail();
            if ($locked->canEditStdReview($request->user())) {
                return;
            }
            abort_unless($locked->canApplyStdReview($request->user()), 403);
            if ($this->hasExistingHistory($locked)) {
                throw ValidationException::withMessages([
                    'std_workflow_version' => 'This work order has an existing STD repair order or process dates. Review that history before changing its STD workflow.',
                ]);
            }

            $previous = $locked->stdWorkflowVersion();
            $locked->forceFill(['std_workflow_version' => Workorder::STD_REVIEW_V1])->save();
            $items->rebuild($locked);
            activity('workorder')
                ->performedOn($locked)->causedBy($request->user())
                ->event('std_workflow_changed')
                ->withProperties(['previous' => $previous, 'current' => $locked->stdWorkflowVersion()])
                ->log('STD Review applied');
        });

        if ($request->expectsJson()) {
            return response()->json(['applied' => true]);
        }

        return redirect()->route('tdrs.show', $workorder->id)->with('success', 'STD Review applied to this work order.');
    }

    private function hasExistingHistory(Workorder $workorder): bool
    {
        $reserved = ProcessVendorCheck::where('workorder_id', $workorder->id)
            ->where('item_key', 'like', 'std:'.$workorder->id.':%')
            ->whereIn('repair_order_id', ProcessVendorRepairOrder::whereNull('cancelled_at')->select('id'))
            ->exists();
        if ($reserved) {
            return true;
        }

        $history = fn ($query) => $query
            ->whereNotNull('date_start')->orWhereNotNull('date_finish')->orWhereNotNull('date_promise')
            ->orWhereRaw("TRIM(COALESCE(repair_order, '')) <> ''");
        if ($workorder->stdProcesses()->where($history)->exists()) {
            return true;
        }

        return TdrProcess::whereHas('tdr', fn ($tdr) => $tdr->where('workorder_id', $workorder->id))
            ->whereIn('process_names_id', ProcessName::whereIdentityNames(array_values(WorkorderStdListProcessesService::NAME_BY_KEY))->select('id'))
            ->where($history)->exists();
    }
}
