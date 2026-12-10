<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Workorder;
use App\Models\WorkorderDispositionReport;
use App\Services\Workorders\DispositionReportPdf;
use App\Services\Workorders\DispositionReportXls;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DispositionReportController extends Controller
{
    public function show(Workorder $workorder): View
    {
        abort_unless(WorkorderDispositionReport::enabledFor($workorder), 404);
        $report = WorkorderDispositionReport::find($workorder->id);
        $draft = $report?->draft ?? WorkorderDispositionReport::initialDraft($workorder);
        unset($draft['pdf_layout_version']);

        return view('admin.disposition-report.editor', [
            'workorder' => $workorder,
            'sections' => WorkorderDispositionReport::SECTIONS,
            'draft' => $draft,
            'revision' => $report?->revision ?? 0,
        ]);
    }

    public function save(Request $request, Workorder $workorder): JsonResponse
    {
        abort_unless(WorkorderDispositionReport::enabledFor($workorder), 404);
        $data = $this->validateDraft($request, ['revision' => ['required', 'integer', 'min:0']]);
        $draft = $this->normalizeDraft($data['draft']);
        $report = DB::transaction(function () use ($workorder, $data, $draft, $request) {
            // Lock the parent even when two users are saving the first report.
            Workorder::whereKey($workorder->id)->lockForUpdate()->firstOrFail();
            $report = WorkorderDispositionReport::find($workorder->id);
            $this->checkRevision($report, (int) $data['revision']);
            $this->photos($workorder, $draft);
            // MySQL can return JSON object keys in a different order.
            $savedDraft = $report?->draft;
            unset($savedDraft['pdf_layout_version']);
            if ($report && $savedDraft == $draft) {
                return $report;
            }

            $report ??= new WorkorderDispositionReport(['workorder_id' => $workorder->id, 'revision' => 0]);
            $report->fill([
                'revision' => $report->revision + 1,
                'draft' => $draft,
                'updated_by' => $request->user()->id,
            ])->saveOrFail();

            return $report;
        });

        return response()->json(['revision' => $report->revision]);
    }

    public function preview(Request $request, Workorder $workorder, DispositionReportPdf $renderer): Response
    {
        abort_unless(WorkorderDispositionReport::enabledFor($workorder), 404);
        $draft = $this->normalizeDraft($this->validateDraft($request)['draft']);

        return response($renderer->render($workorder, $draft, $this->photos($workorder, $draft), $this->pagePlan($request)), 200, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function layout(Request $request, Workorder $workorder, DispositionReportPdf $renderer): JsonResponse
    {
        abort_unless(WorkorderDispositionReport::enabledFor($workorder), 404);
        $draft = $this->normalizeDraft($this->validateDraft($request)['draft']);

        return response()->json($renderer->layout($workorder, $draft, $this->photos($workorder, $draft)))
            ->header('Cache-Control', 'private, no-store');
    }

    private function validateDraft(Request $request, array $extraRules = []): array
    {
        $height = ['sometimes', 'integer', 'between:56,'.WorkorderDispositionReport::MAX_TEXT_HEIGHT];

        return $request->validate($extraRules + [
            'draft' => ['required', 'array:component,part_number,serial_number,sections,signer,report_date'],
            'draft.component' => ['present', 'nullable', 'string', 'max:160'],
            'draft.part_number' => ['present', 'nullable', 'string', 'max:100'],
            'draft.serial_number' => ['present', 'nullable', 'string', 'max:100'],
            'draft.signer' => ['present', 'nullable', 'string', 'max:120'],
            'draft.report_date' => ['present', 'nullable', 'date_format:Y-m-d'],
            'draft.sections' => ['required', 'array:'.implode(',', array_keys(WorkorderDispositionReport::SECTIONS)), 'required_array_keys:'.implode(',', array_keys(WorkorderDispositionReport::SECTIONS))],
            'draft.sections.*' => ['required', 'array:text,findings,text_height'],
            'draft.sections.*.text' => ['present', 'nullable', 'string', 'max:'.WorkorderDispositionReport::MAX_TEXT_LENGTH],
            'draft.sections.*.text_height' => $height,
            'draft.sections.*.findings' => ['present', 'array', 'max:30'],
            'draft.sections.*.findings.*' => ['required', 'array:text,photos,text_height'],
            'draft.sections.*.findings.*.text' => ['present', 'nullable', 'string', 'max:750'],
            'draft.sections.*.findings.*.text_height' => $height,
            'draft.sections.*.findings.*.photos' => ['required', 'array', 'size:2', function ($attribute, $value, $fail) {
                if (! is_array($value) || ! array_is_list($value)) {
                    $fail('The two photo slots must be in order.');
                }
            }],
            'draft.sections.*.findings.*.photos.*' => ['nullable', 'array:media_id,arrows', 'required_array_keys:media_id,arrows'],
            'draft.sections.*.findings.*.photos.*.media_id' => ['integer', 'min:1'],
            'draft.sections.*.findings.*.photos.*.arrows' => ['array', 'max:12'],
            'draft.sections.*.findings.*.photos.*.arrows.*' => ['required', 'array:x1,y1,x2,y2', 'required_array_keys:x1,y1,x2,y2'],
            'draft.sections.*.findings.*.photos.*.arrows.*.*' => ['required', 'numeric', 'between:0,100'],
        ]);

    }

    public function exportPdf(Request $request, Workorder $workorder, DispositionReportPdf $renderer): Response
    {
        return $this->export($request, $workorder, 'pdf', fn ($draft, $photos) => $renderer->render($workorder, $draft, $photos, $this->pagePlan($request)));
    }

    private function pagePlan(Request $request): ?array
    {
        return $request->validate([
            'pages' => ['sometimes', 'required', 'array', 'max:400'],
            'pages.*' => ['array', 'max:100'],
            'pages.*.*' => ['required', 'array:key,y,from,to'],
            'pages.*.*.key' => ['required', 'string', 'max:64'],
            'pages.*.*.y' => ['required', 'numeric', 'between:0,747'],
            'pages.*.*.from' => ['sometimes', 'required', 'numeric', 'between:0,100000'],
            'pages.*.*.to' => ['sometimes', 'required', 'numeric', 'between:0,100000'],
        ])['pages'] ?? null;
    }

    public function exportXls(Request $request, Workorder $workorder, DispositionReportXls $renderer): Response
    {
        return $this->export($request, $workorder, 'xls', fn ($draft, $photos) => $renderer->render($draft, $photos));
    }

    private function export(Request $request, Workorder $workorder, string $format, \Closure $render): Response
    {
        abort_unless(WorkorderDispositionReport::enabledFor($workorder), 404);
        $revision = (int) $request->validate(['revision' => ['required', 'integer', 'min:1']])['revision'];
        $report = WorkorderDispositionReport::find($workorder->id);
        $this->checkRevision($report, $revision);
        $bytes = $render($report->draft, $this->photos($workorder, $report->draft));
        abort_unless($bytes !== '', 500, 'Unable to generate the disposition file.');
        return response($bytes, 200, [
            'Content-Type' => WorkorderDispositionReport::EXPORT_TYPES[$format],
            'Content-Disposition' => 'attachment; filename="'.WorkorderDispositionReport::fileName($workorder, $format).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function checkRevision(?WorkorderDispositionReport $report, int $revision): void
    {
        abort_if(($report?->revision ?? 0) !== $revision, 409, 'This report was changed in another tab. Your changes are still on this screen.');
    }

    private function normalizeDraft(array $draft): array
    {
        foreach (['component', 'part_number', 'serial_number', 'signer', 'report_date'] as $key) {
            $draft[$key] = (string) $draft[$key];
        }
        foreach ($draft['sections'] as &$section) {
            $section['text'] = (string) $section['text'];
            if (isset($section['text_height'])) {
                $section['text_height'] = (int) $section['text_height'];
            }
            $section['findings'] = array_values($section['findings']);
            foreach ($section['findings'] as &$finding) {
                $finding['text'] = (string) $finding['text'];
                if (isset($finding['text_height'])) {
                    $finding['text_height'] = (int) $finding['text_height'];
                }
                foreach ($finding['photos'] as &$photo) {
                    if ($photo !== null) {
                        $photo = ['media_id' => (int) $photo['media_id'], 'arrows' => array_values($photo['arrows'])];
                    }
                }
                unset($photo);
            }
            unset($finding);
        }
        unset($section);

        return $draft;
    }

    private function photos(Workorder $workorder, array $draft): Collection
    {
        $placements = collect($draft['sections'])->pluck('findings')->collapse()->pluck('photos')->collapse()->filter();
        if ($placements->count() > 60) {
            throw ValidationException::withMessages(['draft.sections' => 'Choose up to 60 photos for a report.']);
        }
        $ids = $placements->pluck('media_id')->unique()->values();
        $media = $workorder->media()->whereIn('id', $ids)->whereIn('collection_name', array_keys(config('workorder_media.groups')))
            ->whereIn('mime_type', ['image/jpeg', 'image/png', 'image/webp', 'image/gif'])->get()->keyBy('id');
        if ($media->count() !== $ids->count()) {
            throw ValidationException::withMessages(['draft.sections' => 'One or more photos are unavailable for this workorder. Remove or replace them and try again.']);
        }

        return $media;
    }
}
