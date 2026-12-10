<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketingWoEstimateOpenReminder extends Model
{
    protected $primaryKey = 'workorder_id';

    public $incrementing = false;

    protected $fillable = ['workorder_id', 'recipients', 'sent_at', 'mail_error'];

    protected $casts = ['recipients' => 'array', 'sent_at' => 'datetime'];

    public function workorder(): BelongsTo
    {
        return $this->belongsTo(Workorder::class);
    }
}
