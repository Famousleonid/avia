<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProjectSetting;
use App\Models\Workorder;
use App\Models\WorkorderScanReview;
use App\Services\WorkorderScanAttachments;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class ScanReviewController extends Controller
{
    public function index(): View
    {
        return view('admin.system.scan-reviews', [
            'reviews' => WorkorderScanReview::query()->whereNotIn('id', DB::table('workorder_scan_imports')
                ->select('id')->whereNotNull('completed_at')->whereNotNull('media_id'))
                ->latest()->orderByDesc('id')->paginate(25),
            'scanStatus' => $this->scanStatus(),
        ]);
    }

    public function status(): JsonResponse
    {
        return response()->json($this->scanStatus(), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function assign(Request $request, WorkorderScanReview $review, WorkorderScanAttachments $attachments): JsonResponse
    {
        $data = $request->validate([
            'workorder_number' => ['required', 'regex:/\A[wW]?[0-9]{1,10}\z/'],
            'process_name' => ['required', 'string', 'max:160', 'not_regex:/[\x00-\x1f\x7f]/'],
        ]);
        $number = (int) ltrim($data['workorder_number'], 'Ww');
        $workorder = Workorder::query()->where('number', $number)->first();
        if ($workorder === null) {
            throw ValidationException::withMessages(['workorder_number' => 'Work order W'.$number.' was not found.']);
        }
        $this->authorize('workorders.view', $workorder);
        abort_unless($review->pdfPath(), 422, 'The PDF is unavailable in AVIA.');

        $id = $review->getKey();
        $fingerprint = $attachments->reviewFingerprint($review->original_name, $review->file_sha256);
        $process = $data['process_name'];
        $workorderNumber = 'W'.$workorder->number;
        $actor = $request->user()->getKey();

        return $attachments->withReceipt($id, $fingerprint, function ($receipt, &$media) use ($review, $attachments, $workorder, $workorderNumber, $process, $fingerprint, $actor) {
            if ($receipt->completed_at !== null && $receipt->media_id !== null) {
                abort_unless((int) $receipt->workorder_id === (int) $workorder->getKey() && $receipt->process_name === $process,
                    409, 'This scan is already attached to '.$receipt->workorder_number.' / '.$receipt->process_name.'.');
            } else {
                $path = Storage::disk('private')->path($review->pdfPath());
                abort_unless(is_file($path) && is_readable($path), 422, 'The PDF is unavailable in AVIA.');
                abort_unless(hash_file('sha256', $path) === $review->file_sha256, 503, 'Could not verify the stored PDF.');

                $receipt->fingerprint = $fingerprint;
                $attachments->attach(
                    $receipt, $workorder, $path, $workorderNumber, $process, $review->original_name,
                    ['scan_assigned_by_user_id' => $actor], $media,
                );
            }

            return response()->json(['message' => 'PDF attached to '.$workorderNumber.' / '.$process.'.']);
        });
    }

    private function scanStatus(): array
    {
        $schedule = ProjectSetting::valueFor(ProjectSetting::SCAN_FOLDER_SCHEDULE);

        return [
            'uploaded_count' => DB::table('workorder_scan_imports')->whereNotNull('completed_at')->count(),
            'next_run_at' => $schedule['next_run_at'] ?? null,
            'server_time' => now()->getTimestampMs(),
        ];
    }

    public function show(WorkorderScanReview $review): BinaryFileResponse
    {
        abort_unless($review->pdfPath(), 404);
        $path = Storage::disk('private')->path($review->pdfPath());
        abort_unless(is_file($path) && is_readable($path), 404);

        return response()->file($path, [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ])->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $review->original_name, 'scan.pdf');
    }
}
