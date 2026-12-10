<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Workorder;
use App\Models\WorkorderDispositionReport;
use Illuminate\Http\Request;

class WorkorderReportsController extends Controller
{
    public function index(Request $request, ?string $kind = null)
    {
        $user = $request->user();
        $canEstimate = $user->can('workorders.estimate');
        $canDisposition = $user->can('feature.disposition_report');
        abort_unless($user->can('workorders.view') && ($canEstimate || $canDisposition), 403);
        if ($kind === null) {
            return redirect()->route($canEstimate ? 'workorders.status.estimates' : 'workorders.status.disposition', $request->only('number'));
        }
        abort_unless(in_array($kind, ['estimate', 'disposition'], true), 404);
        abort_unless($kind === 'estimate' ? $canEstimate : $canDisposition, 403);
        $listRoute = $kind === 'estimate' ? 'workorders.status.estimates' : 'workorders.status.disposition';
        $data = $request->validate([
            'number' => ['nullable', 'string', 'max:20', 'regex:/^[wW\s\d]*$/'],
            'page' => ['nullable', 'integer', 'min:1'],
            'workorder' => ['nullable', 'integer', 'min:1'],
            'cursor' => ['nullable', 'string', 'max:512'],
        ]);
        $number = preg_replace('/\D/', '', $data['number'] ?? '');
        if ($kind === 'disposition' && $request->boolean('suggestions')) {
            $matches = $number === '' ? collect() : Workorder::query()->where('is_draft', false)
                ->where('number', 'like', '%'.$number.'%')
                ->orderByRaw('CASE WHEN number = ? THEN 0 WHEN number LIKE ? THEN 1 ELSE 2 END', [$number, $number.'%'])
                ->orderByDesc('number')->orderByDesc('id')->with(['customer', 'unit'])->limit(15)->get()
                ->filter(fn (Workorder $workorder) => $user->can('workorders.view', $workorder))
                ->map(fn (Workorder $workorder) => [
                    'number' => 'W'.$workorder->number,
                    'customer' => $workorder->customer?->name,
                    'part_number' => $workorder->unit?->part_number,
                    'serial_number' => $workorder->serial_number,
                    'url' => route($listRoute, ['workorder' => $workorder->id]),
                ])->values();

            return response()->json($matches)->header('Cache-Control', 'private, no-store');
        }
        $selected = null;
        $showSelectedRow = false;
        if ($kind === 'disposition' && $number === '' && !isset($data['workorder'])) {
            $workorders = null;

            return ($request->boolean('rows')
                ? response()->json(['html' => '', 'next' => null])
                : response()->view('admin.workorders.reports', compact('workorders', 'number', 'kind', 'listRoute', 'selected', 'showSelectedRow')))
                ->header('Cache-Control', 'private, no-store');
        }

        $eligible = Workorder::query()->where('is_draft', false)->with(['customer', 'unit']);
        if ($kind === 'disposition') {
            $eligible->addSelect([
                'disposition_revision' => WorkorderDispositionReport::query()->select('revision')
                    ->whereColumn('workorder_id', 'workorders.id'),
            ]);
            if (isset($data['workorder'])) {
                $selected = (clone $eligible)->findOrFail($data['workorder']);
            } elseif ($number !== '') {
                $selected = (clone $eligible)->where('number', $number)->first();
            }
            if ($selected) {
                abort_unless($user->can('workorders.view', $selected), 403);
                $showSelectedRow = empty($data['cursor']);
            }
        }

        $query = $eligible;
        if ($selected) {
            $partNumber = $selected->unit?->part_number;
            $query->whereKeyNot($selected->id);
            if (filled($partNumber)) {
                $query->whereHas('unit', fn ($unit) => $unit->where('part_number', $partNumber));
            } else {
                $query->whereKey([]);
            }
        } elseif ($number !== '') {
            $query->where('number', 'like', '%'.$number.'%');
        }
        $query->orderByDesc('number')->orderByDesc('id');
        if ($kind === 'disposition') {
            $workorders = $query->cursorPaginate(30)->appends($request->only('number', 'workorder'));
            if ($request->boolean('rows')) {
                return response()->json([
                    'html' => view('admin.workorders.partials.report-rows', compact('workorders', 'kind', 'selected', 'showSelectedRow', 'listRoute'))->render(),
                    'next' => $workorders->nextPageUrl(),
                ])->header('Cache-Control', 'private, no-store');
            }
        } else {
            $workorders = $query->paginate(30)->withQueryString();
        }

        return response()->view('admin.workorders.reports', compact('workorders', 'number', 'kind', 'listRoute', 'selected', 'showSelectedRow'))
            ->header('Cache-Control', 'private, no-store');
    }
}
