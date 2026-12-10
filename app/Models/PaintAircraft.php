<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class PaintAircraft extends Model implements HasMedia
{
    use InteractsWithMedia, LogsActivity;

    protected $table = 'paint_aircraft';
    protected $fillable = ['name'];

    public static function documentCount(): int
    {
        return \Spatie\MediaLibrary\MediaCollections\Models\Media::query()
            ->where('model_type', (new static)->getMorphClass())
            ->whereIn('model_id', static::query()->select('id'))
            ->where('collection_name', 'paint_documents')->count();
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('paint_documents')->useDisk('private');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('paint_documents')
            ->logOnly(['name'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }
}
