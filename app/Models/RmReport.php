<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class RmReport extends Model
{
    use HasFactory, LogsActivity;
    protected $fillable = [
        'is_admin_template',
        'manual_id',
        'manual_service_bulletin_id',
        'source_assy_option_id',
        'target_assy_option_id',
        'part_description',
        'mod_repair',
        'description',
        'ident_method',

    ];

    protected $casts = ['is_admin_template' => 'boolean', 'archived_at' => 'datetime'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('rm_report')
            ->logOnly([...$this->fillable, 'archived_at'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function scopeTemplatesFirst($query)
    {
        return $query->orderByDesc('is_admin_template')->orderBy('id');
    }

    // No global archive scope: historical WO links and printed forms must still resolve.
    public function scopeAvailableForWorkorder($query, Workorder $workorder)
    {
        $savedIds = collect(data_get(json_decode((string) $workorder->rm_report, true), 'rm_records', []))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $query->where(fn ($q) => $q->whereNull('archived_at')->orWhereIn('id', $savedIds));
    }

    public function serviceBulletin(): BelongsTo
    {
        return $this->belongsTo(ManualServiceBulletin::class, 'manual_service_bulletin_id');
    }

    public function sourceAssyOption(): BelongsTo
    {
        return $this->belongsTo(ManualPartGroupOption::class, 'source_assy_option_id')->withTrashed();
    }

    public function targetAssyOption(): BelongsTo
    {
        return $this->belongsTo(ManualPartGroupOption::class, 'target_assy_option_id')->withTrashed();
    }

    public function changesAssemblyScope(): bool
    {
        return $this->mod_repair === 'SB'
            && $this->source_assy_option_id !== null
            && $this->target_assy_option_id !== null;
    }
}
