<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WorkorderScanReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ScanReviewController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'import_id' => ['required', 'uuid'],
            'original_name' => ['required', 'string', 'max:255', 'regex:~\A=[^/\\\\\x00-\x1f\x7f]*\.pdf\z~iu'],
            'reason' => ['required', Rule::in(array_keys(WorkorderScanReview::REASONS))],
            'pdf' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
        ]);
        $id = strtolower($validated['import_id']);
        $pdf = $request->file('pdf');
        $hash = $pdf === null ? null : hash_file('sha256', $pdf->getPathname());
        abort_if($hash === false, 503, 'Could not read the review PDF.');

        return DB::transaction(function () use ($id, $validated, $pdf, $hash) {
            $now = now();
            $created = WorkorderScanReview::query()->insertOrIgnore([
                'id' => $id,
                'original_name' => $validated['original_name'],
                'reason' => $validated['reason'],
                'created_at' => $now,
                'updated_at' => $now,
            ]) === 1;
            $review = WorkorderScanReview::query()->lockForUpdate()->findOrFail($id);
            if ($review->original_name !== $validated['original_name']
                || ($hash !== null && $review->file_sha256 !== null && ! hash_equals($review->file_sha256, $hash))) {
                return response()->json(['message' => 'This review ID already refers to a different scan.'], 409);
            }

            if ($pdf !== null) {
                $disk = Storage::disk('private');
                $review->file_sha256 = $hash;
                $path = $review->pdfPath();
                if ($review->isDirty('file_sha256') || ! $disk->exists($path)) {
                    abort_unless($disk->putFileAs(dirname($path), $pdf, basename($path)), 503, 'Could not store the review PDF.');
                    $review->save();
                }
            }

            return response()->json([
                'import_id' => $review->getKey(),
                'has_pdf' => $review->file_sha256 !== null,
            ], $created ? 201 : 200);
        });
    }
}
