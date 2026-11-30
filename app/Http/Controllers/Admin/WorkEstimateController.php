<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Workorder;
use App\Services\WorkEstimate;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class WorkEstimateController extends Controller
{
    public function __construct(private WorkEstimate $estimate)
    {
    }

    public function edit(Workorder $workorder): Response
    {
        Gate::authorize('workorders.view', $workorder);
        $draft = $this->estimate->draftForDisplay($workorder->work_estimate ?? $this->estimate->initialDraft($workorder));

        return response()->view('admin.work-estimates.edit', compact('workorder', 'draft'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, Workorder $workorder): JsonResponse
    {
        Gate::authorize('workorders.view', $workorder);
        $paperHeaderKeys = array_keys(WorkEstimate::PAPER_HEADER_FIELDS);
        $rules = [
            'revision' => 'required|integer|min:0',
            'header' => 'required|array:to,ship_to,reference,phone,email,part_number,description,serial_number,quantity,date,currency,'.implode(',', $paperHeaderKeys),
            'header.to' => 'present|nullable|string|max:1000',
            'header.ship_to' => 'present|nullable|string|max:1000',
            'header.reference' => 'present|nullable|string|max:140',
            'header.phone' => 'present|nullable|string|max:100',
            'header.email' => 'present|nullable|string|max:200',
            'header.part_number' => 'present|nullable|string|max:140',
            'header.description' => 'present|nullable|string|max:250',
            'header.serial_number' => 'present|nullable|string|max:100',
            'header.quantity' => 'required|integer|min:0|max:999999',
            'header.date' => 'present|nullable|date_format:Y-m-d',
            'header.currency' => ['present', 'nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'sections' => 'required|array:symptoms,faults,corrective_actions,tariff_surcharge,terms',
            'sections.symptoms' => 'present|nullable|string|max:12000',
            'sections.faults' => 'present|nullable|string|max:12000',
            'sections.corrective_actions' => 'present|nullable|string|max:12000',
            'sections.tariff_surcharge' => 'sometimes|nullable|string|max:12000',
            'sections.terms' => 'present|nullable|string|max:12000',
            'lines' => 'present|array|max:'.WorkEstimate::MAX_LINES,
            'lines.*' => 'required|array:part_number,description,quantity,condition,category,unit_price',
            'lines.*.part_number' => 'present|nullable|string|max:120',
            'lines.*.description' => 'required|string|max:300',
            'lines.*.quantity' => 'required|integer|min:0|max:99999',
            'lines.*.condition' => 'present|nullable|string|max:12',
            'lines.*.category' => 'present|nullable|string|max:60',
            'lines.*.unit_price' => ['present', 'nullable', 'regex:/^\d{1,8}(?:\.\d{1,2})?$/'],
        ];
        foreach ($paperHeaderKeys as $key) {
            $rules['header.'.$key] = 'sometimes|nullable|string|max:100';
        }
        $draft = $request->validate($rules);

        $draft['lines'] = $this->estimate->repairLinesFirst($draft['lines']);
        foreach ($draft['lines'] as &$line) {
            $line['quantity'] = (int) $line['quantity'];
            $line['unit_price'] = $line['unit_price'] === null ? null : (string) $line['unit_price'];
        }
        unset($line);

        $revision = DB::transaction(function () use ($workorder, $draft): int {
            $locked = Workorder::query()->lockForUpdate()->findOrFail($workorder->id);
            $savedRevision = $locked->work_estimate['revision'] ?? 0;
            abort_unless($savedRevision === (int) $draft['revision'], 409,
                __('The estimate was updated in another session. Reload before saving again.'));

            $draft['revision'] = $savedRevision + 1;
            $draft['header'] += array_intersect_key($locked->work_estimate['header'] ?? [], WorkEstimate::PAPER_HEADER_FIELDS);
            $draft['sections'] += array_intersect_key($locked->work_estimate['sections'] ?? [], ['tariff_surcharge' => true]);
            $locked->work_estimate = $draft;
            $locked->save();

            activity('work_estimate')->performedOn($locked)->event('saved')
                ->withProperties(['revision' => $draft['revision'], 'line_count' => count($draft['lines'])])
                ->log('Work Estimate saved');

            return $draft['revision'];
        });

        return response()->json(['revision' => $revision]);
    }

    public function pdf(Workorder $workorder, bool $inline = false): Response
    {
        $data = $this->documentData($workorder);
        $pdf = Pdf::loadView('admin.work-estimates.document', $data)->setPaper('letter');
        $filename = 'Work-Estimate-WO-'.$workorder->number.'.pdf';

        return ($inline ? $pdf->stream($filename) : $pdf->download($filename))
            ->header('Cache-Control', 'private, no-store');
    }

    public function print(Workorder $workorder): Response
    {
        return response()->view('admin.work-estimates.document', $this->documentData($workorder) + ['printing' => true])
            ->header('Cache-Control', 'private, no-store');
    }

    private function documentData(Workorder $workorder): array
    {
        Gate::authorize('workorders.view', $workorder);
        $draft = $workorder->work_estimate;
        abort_unless($draft, 404);
        $draft = $this->estimate->draftForDisplay($draft);

        return compact('workorder', 'draft');
    }
}
