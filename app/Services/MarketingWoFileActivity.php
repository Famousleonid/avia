<?php

namespace App\Services;

use App\Models\MarketingWoFile;
use App\Models\User;

class MarketingWoFileActivity
{
    public function record(
        MarketingWoFile $file,
        string $event,
        string $description,
        ?User $actor = null,
        array $properties = [],
    ): void {
        $file->loadMissing('workorder.customer');

        $entry = activity('marketing')->performedOn($file)->event($event);
        if ($actor) {
            $entry->causedBy($actor);
        } else {
            $entry->causedByAnonymous();
        }

        $entry->withProperties([
            'customer' => (string) ($file->workorder->customer?->name ?? ''),
            'customer_id' => $file->workorder->customer_id,
            'workorder' => 'W'.$file->workorder->number,
            'file' => $file->display_name,
            'category' => $file->categoryLabel(),
            ...$properties,
        ])->log($description);
    }
}
