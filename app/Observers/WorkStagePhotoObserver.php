<?php

namespace App\Observers;

use App\Models\Workorder;
use App\Services\Media\WorkorderPhotoStorageService;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class WorkStagePhotoObserver
{
    public function created(Media $media): void
    {
        $this->recordPresence($media, true);
    }

    public function deleted(Media $media): void
    {
        $this->recordPresence($media, false);
    }

    private function recordPresence(Media $media, bool $present): void
    {
        if ($media->model_type !== (new Workorder)->getMorphClass()
            || !str_starts_with((string) $media->mime_type, 'image/')
            || !in_array($media->collection_name, WorkorderPhotoStorageService::nonReceivingCollections(), true)) {
            return;
        }

        if (WorkorderPhotoStorageService::photosOutsideReceiving([(int) $media->model_id])->whereKeyNot($media->id)->exists()) {
            return;
        }

        $workorder = Workorder::withDrafts()->find($media->model_id);
        if (!$workorder) {
            return;
        }

        activity('work_stage_photo')->performedOn($workorder)->event('presence_changed')
            ->withProperties(['present' => $present, 'photo_date' => $media->created_at?->toDateString()])
            ->log('Work Stage photo presence changed');
    }
}
