<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class NotificationEventEmail extends Model
{
    public function rule(): BelongsTo
    {
        return $this->belongsTo(NotificationEventRule::class, 'notification_event_rule_id');
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
