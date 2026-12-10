<?php

namespace App\Models;

use App\Traits\HasMediaHelpers;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Component extends Model implements  hasMedia
{
    use  InteractsWithMedia, HasMediaHelpers, LogsActivity, SoftDeletes;

    protected $fillable = [
        'part_number',
        'assy_part_number',
        'name',
        'ipl_num',
        'assy_ipl_num',
        'eff_code',
        'units_assy',
        'log_card',
        'manual_id',
        'img',
        'assy_img',
        'bush_ipl_num',
        'is_bush',
        'kit',
        'np',
        'kit_e',
        'ndt_list',
        'cad_list',
        'stress_relief_list',
        'paint_list',
    ];

    protected $casts = [
        'log_card' => 'boolean',
        'is_bush' => 'boolean',
        'kit' => 'boolean',
        'np' => 'boolean',
        'kit_e' => 'boolean',
        'ndt_list' => 'boolean',
        'cad_list' => 'boolean',
        'stress_relief_list' => 'boolean',
        'paint_list' => 'boolean',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('component')
            ->logOnly([
                'part_number',
                'name',
                'ipl_num',
                'manual_id',
                'kit',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        if (auth()->check()) {
            $activity->causer()->associate(auth()->user());
        }

        if (array_key_exists('kit', (array) $activity->properties->get('attributes', []))) {
            // Preserve the identity at the time of the change, even if the part,
            // manual or user is renamed/deleted later.
            $manual = Manual::withTrashed()->find($this->manual_id);
            $activity->properties = $activity->properties->merge([
                'component_snapshot' => [
                    'manual_id' => $this->manual_id,
                    'manual_number' => $manual?->number,
                    'manual_lib' => $manual?->lib,
                    'ipl_num' => $this->ipl_num,
                    'part_number' => $this->part_number,
                ],
                'causer_name' => auth()->user()?->selection_name,
            ]);
        }

        if ($eventName !== 'created' || ! request()->routeIs('components.storeFromInspection')) {
            return;
        }

        $workorderId = request()->integer('current_wo');
        if ($workorderId <= 0) {
            return;
        }

        $activity->properties = $activity->properties->merge([
            'source' => 'tdr_add_part',
            'workorder_id' => $workorderId,
        ]);
    }


    public function manual()
    {
        return $this->belongsTo(Manual::class,'manual_id')->withTrashed();
    }

    public function assemblies(): HasMany
    {
        return $this->hasMany(ComponentAssembly::class)
            ->withIdentifier()
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function allAssemblies(): HasMany
    {
        return $this->hasMany(ComponentAssembly::class)->orderBy('sort_order')->orderBy('id');
    }

    public function logCardUnitCount(): int
    {
        // The catalogue also stores text quantities such as RF and AR.
        $quantity = trim((string) $this->units_assy);

        return ctype_digit($quantity) ? max(1, (int) $quantity) : 1;
    }

    public function partGroupOptions(): HasMany
    {
        return $this->hasMany(ManualPartGroupOption::class);
    }

    public function scopeBushingCandidates($query)
    {
        return $query->where(fn ($q) => $q->where('is_bush', true)
            ->orWhereHas('partGroupOptions.group', fn ($group) => $group
                ->where('type', ManualPartGroup::TYPE_OVERSIZE)
                ->whereColumn('manual_part_groups.manual_id', 'components.manual_id')));
    }

    public function partGroupCoverages(): HasMany
    {
        return $this->hasMany(ManualPartGroupCoverage::class);
    }

    protected static function booted(): void
    {
        static::saving(function (Component $component): void {
            foreach (['kit', 'np', 'kit_e'] as $flag) {
                if (! $component->isDirty($flag) && ! $component->isDirty('manual_id')) {
                    continue;
                }
                $before = $component->exists && (bool) $component->getOriginal($flag);
                $after = (bool) $component->{$flag};
                if ($before === $after && ! ($after && $component->isDirty('manual_id'))) {
                    continue;
                }
                $manualIds = array_filter([$component->manual_id, $component->getOriginal('manual_id')]);
                foreach (Manual::whereIn('id', $manualIds)->pluck('part_flag_locks') as $rawLocks) {
                    $locks = json_decode($rawLocks ?? '[]', true) ?: [];
                    if (isset($locks[$flag])) {
                        throw ValidationException::withMessages([
                            $flag => strtoupper($flag).' column is locked. Unlock it in the manual before changing this flag.',
                        ]);
                    }
                }
            }
            $component->ipl_num = static::normalizeIpl($component->ipl_num);

            if (! $component->manual_id || $component->ipl_num === '') {
                return;
            }

            if (
                $component->exists
                && ! $component->isDirty('manual_id')
                && ! $component->isDirty('ipl_num')
            ) {
                return;
            }

            $duplicate = static::query()
                ->where('manual_id', $component->manual_id)
                ->where('ipl_num', $component->ipl_num)
                ->when($component->exists, fn ($query) => $query->whereKeyNot($component->getKey()))
                ->first(['id', 'part_number', 'name', 'ipl_num']);

            if (! $duplicate) {
                return;
            }

            throw ValidationException::withMessages([
                'ipl_num' => sprintf(
                    'Component IPL "%s" already exists in this manual as #%d (%s %s).',
                    $component->ipl_num,
                    $duplicate->id,
                    trim((string) $duplicate->part_number) ?: '-',
                    trim((string) $duplicate->name) ?: '-'
                ),
            ]);
        });
    }

    public static function normalizeIpl(?string $ipl): string
    {
        return trim((string) $ipl);
    }

    public function tdrs()
    {
        return $this->hasMany(\App\Models\Tdr::class, 'component_id', 'id');
    }

    public function primaryImageMedia(): ?Media
    {
        return $this->getFirstMediaFromCollection('components')
            ?? $this->getFirstMediaFromCollection('component');
    }

    public function primaryImageThumbnailUrl(): string
    {
        $media = $this->primaryImageMedia();

        return $this->generateMediaUrl($media, 'thumb', $media?->collection_name ?? 'components');
    }

    public function primaryImageBigUrl(): string
    {
        $media = $this->primaryImageMedia();

        return $this->generateMediaUrl($media, '', $media?->collection_name ?? 'components');
    }

    public function replacePrimaryImage($file): Media
    {
        $this->clearMediaCollection('components');
        $this->clearMediaCollection('component');

        $media = $this->addMedia($file)->toMediaCollection('components');
        $this->unsetRelation('media');

        return $media;
    }

    public function registerAllMediaConversions(): void
    {
        $this->addMediaConversion('thumb')
            ->performOnCollections('components', 'component')
            ->fit('crop', 100, 100)
            ->nonOptimized();
    }

}
