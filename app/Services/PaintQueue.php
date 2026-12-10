<?php

namespace App\Services;

use App\Models\Workorder;
use Illuminate\Support\Facades\DB;

class PaintQueue
{
    public function __construct(private PaintIndexRowsBuilder $rows) {}

    public function removeIfCompleted(int $workorderId): bool
    {
        return DB::transaction(function () use ($workorderId): bool {
            $workorder = Workorder::query()->whereKey($workorderId)->lockForUpdate()->first();

            if ($workorder?->paint_queue_order === null || ! $this->rows->isWorkorderPaintFullyClosed($workorder)) {
                return false;
            }

            $oldPosition = (int) $workorder->paint_queue_order;
            Workorder::query()->whereKey($workorderId)->update(['paint_queue_order' => null]);

            Workorder::query()
                ->whereNotNull('approve_at')
                ->whereNull('done_at')
                ->where('is_draft', false)
                ->where('paint_queue_order', '>', $oldPosition)
                ->decrement('paint_queue_order');

            return true;
        }, 3);
    }
}
