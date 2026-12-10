<?php

namespace App\Services;

use App\Models\Workorder;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

final class WorkorderScanAttachments
{
    public function withReceipt(string $id, string $fingerprint, Closure $save): mixed
    {
        $media = null;
        try {
            return DB::transaction(function () use ($id, $fingerprint, $save, &$media) {
                DB::table('workorder_scan_imports')->upsert([
                    'id' => $id,
                    'fingerprint' => $fingerprint,
                ], ['id'], ['id']);
                $receipt = DB::table('workorder_scan_imports')->where('id', $id)->lockForUpdate()->first();

                return $save($receipt, $media);
            });
        } catch (Throwable $failure) {
            if ($media !== null) {
                try {
                    // A database rollback leaves any file already written by Media Library in place.
                    $committed = DB::table('workorder_scan_imports')->where('id', $id)
                        ->where('media_id', $media->getKey())->exists();
                    if (! $committed) {
                        Storage::disk($media->disk)->delete($media->getPathRelativeToRoot());
                    }
                } catch (Throwable $cleanupFailure) {
                    report($cleanupFailure);
                }
            }
            throw $failure;
        }
    }

    public function attach(
        object $receipt,
        Workorder $workorder,
        UploadedFile|string $pdf,
        string $workorderNumber,
        string $processName,
        string $originalName,
        array $sourceProperties,
        ?Media &$media,
    ): object {
        $media = $workorder->addMedia($pdf)
            ->preservingOriginal()
            ->usingName($processName)
            ->usingFileName($receipt->id.'.pdf')
            ->withCustomProperties($sourceProperties + [
                'scan_import_id' => $receipt->id,
                'process_name' => $processName,
                'original_name' => $originalName,
            ])
            ->toMediaCollection('quality', 'private');

        $data = [
            'fingerprint' => $receipt->fingerprint,
            'media_id' => $media->getKey(),
            'workorder_id' => $workorder->getKey(),
            'workorder_number' => $workorderNumber,
            'process_name' => $processName,
            'original_name' => $originalName,
            'completed_at' => now(),
        ];
        DB::table('workorder_scan_imports')->where('id', $receipt->id)->update($data);

        return (object) ($data + ['id' => $receipt->id]);
    }

    public function reviewFingerprint(string $name, string $fileHash): string
    {
        return hash('sha256', "review\0".$name."\0".$fileHash);
    }
}
