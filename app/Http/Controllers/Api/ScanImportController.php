<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PrintMark;
use App\Models\ProjectSetting;
use App\Services\PrintMarkService;
use App\Services\WorkorderScanAttachments;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ScanImportController extends Controller
{
    public function reportSchedule(Request $request): JsonResponse
    {
        $now = now()->timestamp;
        $data = $request->validate([
            'next_run_at' => ['required', 'integer', 'min:'.($now - 60), 'max:'.($now + 660)],
        ]);

        ProjectSetting::query()->upsert([[
            'key' => ProjectSetting::SCAN_FOLDER_SCHEDULE,
            'value' => json_encode(['next_run_at' => (int) $data['next_run_at']], JSON_THROW_ON_ERROR),
        ]], ['key'], ['value']);

        return response()->json(['next_run_at' => (int) $data['next_run_at']]);
    }

    public function store(Request $request, PrintMarkService $printMarks, WorkorderScanAttachments $attachments): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'import_id' => ['required', 'uuid'],
            'qr' => ['required', 'string', 'max:128'],
            'pdf' => ['required', 'file', 'mimes:pdf', 'max:20480'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Invalid scan upload.', 'errors' => $validator->errors()], 422);
        }

        $pdf = $request->file('pdf');
        $originalName = $pdf->getClientOriginalName();
        if (! Str::startsWith($originalName, '=') || strtolower($pdf->getClientOriginalExtension()) !== 'pdf'
            || Str::length($originalName) > 255 || ! mb_check_encoding($originalName, 'UTF-8')
            || preg_match('/[\x00-\x1f\x7f]/', $originalName)) {
            return response()->json(['message' => 'Expected a PDF filename starting with =.'], 422);
        }

        $token = $printMarks->tokenFromPublicUrl($validator->validated()['qr']);
        if ($token === null) {
            return response()->json(['message' => 'Expected an AVIA print QR URL.', 'code' => 'invalid_print_qr'], 422);
        }

        $fileHash = hash_file('sha256', $pdf->getPathname());
        if ($fileHash === false) {
            return response()->json(['message' => 'Unable to read the uploaded PDF.'], 503);
        }

        $importId = strtolower($validator->validated()['import_id']);
        $fingerprint = hash('sha256', $token . "\0" . $originalName . "\0" . $fileHash);
        $reviewFingerprint = $attachments->reviewFingerprint($originalName, $fileHash);

        return $attachments->withReceipt($importId, $fingerprint, function ($receipt, &$media) use ($fingerprint, $reviewFingerprint, $token, $pdf, $originalName, $attachments) {
            if (! hash_equals($receipt->fingerprint, $fingerprint)
                && ! ($receipt->completed_at !== null && hash_equals($receipt->fingerprint, $reviewFingerprint))) {
                return response()->json(['message' => 'This import ID belongs to a different upload.'], 409);
            }

            if ($receipt->completed_at !== null) {
                if ($receipt->media_id === null) {
                    return response()->json(['message' => 'The imported attachment was deleted.'], 410);
                }

                return $this->receiptResponse($receipt, false);
            }

            $mark = PrintMark::query()->with('workorder')->where('token', $token)->first();
            $workorder = $mark?->workorder;
            $processName = trim((string) $mark?->form_name);
            if ($workorder === null || $processName === '') {
                // Roll the unused import ID back so a corrected scan can be submitted.
                throw new HttpResponseException(response()->json([
                    'message' => 'The QR did not resolve to a work order and process.',
                    'code' => 'unresolved_print_mark',
                ], 422));
            }

            $saved = $attachments->attach(
                $receipt, $workorder, $pdf, $mark->workorder_number, $processName, $originalName, ['print_mark_id' => $mark->id], $media,
            );

            return $this->receiptResponse($saved, true);
        });
    }

    private function receiptResponse(object $receipt, bool $created): JsonResponse
    {
        return response()->json([
            'import_id' => $receipt->id,
            'media_id' => $receipt->media_id,
            'workorder_id' => $receipt->workorder_id,
            'workorder_number' => $receipt->workorder_number,
            'process_name' => $receipt->process_name,
            'original_name' => $receipt->original_name,
            'replayed' => ! $created,
        ], $created ? 201 : 200);
    }
}
