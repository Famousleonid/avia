<?php

namespace App\Models;

use App\Traits\HasMediaHelpers;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Spatie\MediaLibrary\MediaCollections\File;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Illuminate\Database\Eloquent\Builder;

class Workorder extends Model implements HasMedia
{
    use InteractsWithMedia, LogsActivity, SoftDeletes, HasMediaHelpers;

    public const STD_LEGACY = 'legacy';
    public const STD_DISABLED = 'disabled';
    public const STD_REVIEW_V1 = 'review_v1';

    protected $fillable = ['number', 'draft_number', 'user_id', 'unit_id', 'scope_type', 'scope_component_id', 'scope_part_group_option_id', 'not_used_manual_ids', 'instruction_id', 'external_damage','received_disassembly','nameplate_missing','disassembly_upon_arrival',
        'preliminary_test_false','part_missing','extra_parts','new_parts', 'open_at', 'wo_estimate_date', 'customer_id', 'approve_at', 'description',
        'serial_number', 'place', 'paint_queue_order', 'machining_queue_order', 'amdt', 'rm_report', 'certificate_data', 'customer_po','wo_terms','wo_estimate_amount','shipping_freight_forwarder','shipping_awb_no','shipping_shipment_at','shipping_notes','modified','is_draft','storage_rack','storage_level','storage_column',
        'arrival_box_status','arrival_box_notes','arrival_box_recorded_by','arrival_box_recorded_at','torque_values','sales_invoice_amount','sales_invoice_date',];

    protected $casts = [
        'notes_appearance' => 'array',
        'expected_completion_date' => 'date',
        'approve_at' => 'datetime',
        'approval_changed_at' => 'datetime',
        'done_at' => 'date',
        'sales_invoice_date' => 'date',
        'sales_invoice_paid_at' => 'date',
        'invoice_paid_changed_at' => 'datetime',
        'shipping_shipment_at' => 'date',
        'wo_estimate_date' => 'date',
        'wo_estimate_sent_at' => 'date',
        'work_estimate' => 'array',
        'open_at'    => 'datetime',
        'draft_number' => 'integer',
        'is_draft'   => 'boolean',
        'approve'    => 'boolean',
        'certificate_data' => 'array',
        'arrival_box_recorded_at' => 'datetime',
        'torque_values' => 'array',
        'not_used_manual_ids' => 'array',
    ];

    public $mediaUrlName = 'workorders';

    public ?string $technicianTransferNote = null;

    public function technicianTransfers(): HasMany
    {
        return $this->hasMany(WorkorderTechnicianTransfer::class)->orderBy('transferred_at')->orderBy('id');
    }

    public function scopeWithTechnicianParticipation(Builder $query, int $userId): Builder
    {
        return $query->where(function (Builder $match) use ($userId) {
            $match->where('workorders.user_id', $userId)
                ->orWhereHas('technicianTransfers', fn (Builder $history) => $history
                    ->participant($userId));
        });
    }

    public function save(array $options = [])
    {
        if (!$this->exists || !$this->isDirty('user_id')) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($options) {
            $current = static::withoutGlobalScopes()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            $from = $current->user_id ? (int) $current->user_id : null;
            $to = $this->user_id ? (int) $this->user_id : null;
            // Audit against the saved assignment and draft state, even if this model was loaded before release.
            $this->original['user_id'] = $current->user_id;
            foreach (['is_draft', 'number'] as $field) {
                if (!$this->isDirty($field)) {
                    $this->setAttribute($field, $current->getAttribute($field));
                }
                $this->original[$field] = $current->getRawOriginal($field);
            }
            $isReleasedHandover = !$current->is_draft && !$this->is_draft;
            $previousActivityId = $isReleasedHandover ? $this->activities()->where('event', 'updated')->max('id') : null;
            $saved = parent::save($options);
            if ($saved && $from !== $to) {
                if ($isReleasedHandover) {
                    $activityId = $this->activities()->where('event', 'updated')->max('id');
                    app(\App\Services\Workorders\TechnicianHistory::class)->record($this, $from, $to, $this->technicianTransferNote,
                        $activityId !== $previousActivityId ? $activityId : null);
                }
                $this->unsetRelation('technicianTransfers');
            }
            $this->technicianTransferNote = null;

            return $saved;
        });
    }


    public function tdrs()
    {
        return $this->hasMany(Tdr::class,'workorder_id');
    }

    public function stdProcesses(): HasMany
    {
        return $this->hasMany(WorkorderStdProcess::class);
    }

    public function stdProcessItems(): HasMany
    {
        return $this->hasMany(WorkorderStdProcessItem::class);
    }

    public function partGroupSelections(): HasMany
    {
        return $this->hasMany(WorkorderPartGroupSelection::class);
    }

    public function unitInspections(): HasMany
    {
        return $this->hasMany(WorkorderUnitInspection::class);
    }

    public function serviceBulletinLogs(): HasMany
    {
        return $this->hasMany(WorkorderServiceBulletinLog::class);
    }

    public function woBushingLines(): HasMany
    {
        return $this->hasMany(WoBushingLine::class);
    }

    public function woBushingProcesses(): HasManyThrough
    {
        return $this->hasManyThrough(
            WoBushingProcess::class,
            WoBushingLine::class,
            'workorder_id',
            'wo_bushing_line_id',
            'id',
            'id'
        )->where('wo_bushing_lines.selection_active', true);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function unit()
    {
        return $this->belongsTo(\App\Models\Unit::class, 'unit_id', 'id')->withTrashed();
    }

    public function scopeComponent()
    {
        return $this->belongsTo(Component::class, 'scope_component_id')->withTrashed();
    }

    public function scopePartGroupOption()
    {
        return $this->belongsTo(ManualPartGroupOption::class, 'scope_part_group_option_id')->withTrashed();
    }

    public function modifiedScopePartGroupOption()
    {
        return $this->belongsTo(ManualPartGroupOption::class, 'modified_scope_part_group_option_id')->withTrashed();
    }

    public function modifiedScopeRmReport()
    {
        return $this->belongsTo(RmReport::class, 'modified_scope_rm_report_id');
    }

    /**
     * Additional manuals come from the primary Manual. The Workorder stores
     * only which of them are disabled in not_used_manual_ids.
     *
     * @return list<int>
     */
    public function additionalManualIds(): array
    {
        return $this->unit?->manual?->additionalManualIds() ?? [];
    }

    /** @return list<int> */
    public function notUsedManualIds(): array
    {
        $additionalManualIds = $this->additionalManualIds();

        return collect($this->not_used_manual_ids ?? [])
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => in_array($id, $additionalManualIds, true))
            ->unique()
            ->values()
            ->all();
    }

    /** @return list<int> */
    public function manualPackageIds(): array
    {
        $primaryManualId = (int) ($this->unit?->manual_id ?? 0);

        return collect([$primaryManualId])
            ->merge($this->additionalManualIds())
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /** @return list<int> */
    public function usedManualIds(): array
    {
        $notUsedManualIds = $this->notUsedManualIds();

        return collect($this->manualPackageIds())
            ->reject(fn (int $id): bool => in_array($id, $notUsedManualIds, true))
            ->values()
            ->all();
    }

    public function displayDescription(): ?string
    {
        return $this->description;
    }

    public function doneUser()
    {
        return $this->belongsTo(User::class, 'done_user_id');
    }

    public function instruction()
    {
        return $this->belongsTo(Instruction::class);
    }

    public function isOverhaul(): bool
    {
        return strcasecmp(trim((string) $this->instruction?->name), 'Overhaul') === 0;
    }

    public function isRepair(): bool
    {
        return strcasecmp(trim((string) $this->instruction?->name), 'Repair') === 0;
    }

    public function usesStdProcesses(): bool
    {
        if ($this->is_draft || ! $this->hasStdProcessScope()) {
            return false;
        }

        return $this->isOverhaul() || $this->stdWorkflowVersion() === self::STD_REVIEW_V1;
    }

    public function usesAssemblyOverhaulStd(): bool
    {
        return ! $this->is_draft && $this->scope_type === Unit::SCOPE_PART_GROUP_OPTION
            && $this->isOverhaul()
            && $this->hasStdProcessScope();
    }

    public function hasStdProcessScope(): bool
    {
        if ($this->isCompleteUnitScope()) {
            return true;
        }

        if ($this->scope_type === Unit::SCOPE_COMPONENT && $this->isRepair()) {
            $part = $this->scopeComponent;

            return $part && ! $part->trashed() && in_array((int) $part->manual_id, $this->usedManualIds(), true);
        }

        if ($this->scope_type !== Unit::SCOPE_PART_GROUP_OPTION || (! $this->isOverhaul() && ! $this->isRepair())) {
            return false;
        }

        $option = $this->modified_scope_part_group_option_id
            ? $this->modifiedScopePartGroupOption : $this->scopePartGroupOption;
        $group = $option?->group;
        return $option !== null && ! $option->trashed() && (bool) $option->component_id
            && $group?->type === ManualPartGroup::TYPE_ASSY
            && in_array((int) $group->manual_id, $this->usedManualIds(), true);
    }

    public function stdWorkflowVersion(): string
    {
        if ($this->exists && ! array_key_exists('std_workflow_version', $this->getAttributes())) {
            $version = static::withoutGlobalScopes()->whereKey($this->getKey())->value('std_workflow_version');
            $this->setAttribute('std_workflow_version', $version)->syncOriginalAttribute('std_workflow_version');
        }

        return $this->getAttribute('std_workflow_version') ?? self::STD_LEGACY;
    }

    public function usesStdReview(): bool
    {
        return $this->usesStdProcesses() && ! $this->isOverhaul();
    }

    public function canEditStdReview(?User $user): bool
    {
        return $this->usesStdReview() && $this->hasStdReviewEditAccess($user);
    }

    public function canApplyStdReview(?User $user): bool
    {
        return ! $this->is_draft && ! $this->isOverhaul() && $this->hasStdProcessScope() && ! $this->usesStdReview()
            && $this->hasStdReviewEditAccess($user) && ($this->isRepair() || $this->instructionAllowsStd());
    }

    public function isCompleteUnitScope(): bool
    {
        // Older workorders represent Complete Unit with a null Work Scope.
        return ($this->scope_type ?? Unit::SCOPE_FULL_UNIT) === Unit::SCOPE_FULL_UNIT;
    }

    private function hasStdReviewEditAccess(?User $user): bool
    {
        return ! $this->isDone()
            && $user?->roleIs(['Admin', 'Manager', 'Technician', 'Team Leader'])
            && $user->can('workorders.view', $this);
    }

    private function instructionAllowsStd(): bool
    {
        $instruction = $this->instruction;
        if ((int) $instruction?->id !== (int) $this->instruction_id
            || ($instruction?->exists && ! array_key_exists('use_std_processes', $instruction->getAttributes()))) {
            $instruction = $this->instruction()->first();
            $this->setRelation('instruction', $instruction);
        }

        return (bool) $instruction?->use_std_processes;
    }

    private function assignStdWorkflowVersion(): void
    {
        $this->std_workflow_version = match (true) {
            $this->isOverhaul() => self::STD_LEGACY,
            ! $this->instructionAllowsStd() => self::STD_DISABLED,
            $this->hasStdProcessScope() => self::STD_REVIEW_V1,
            default => self::STD_DISABLED,
        };
    }

    /**
     * Overhaul requires orig (factory) limits; everything else uses wear limits.
     * Instructions: Overhaul → false, Repair/Test & inspect/60M/96M → true.
     */
    public function usesWearLimits(): bool
    {
        return $this->instruction?->name !== 'Overhaul';
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function main()
    {
        return $this->hasMany(Main::class);
    }

    public function marketingFiles()
    {
        return $this->hasMany(MarketingWoFile::class);
    }

    public function estimateOpenReminder()
    {
        return $this->hasOne(MarketingWoEstimateOpenReminder::class);
    }

    public function registerMediaConversions(\Spatie\MediaLibrary\MediaCollections\Models\Media $media = null): void
    {
        // Document scans are shown from their originals, without photo thumbnails.
        if ($media?->collection_name === 'pdfs') {
            return;
        }
        $this->addMediaConversion('thumb')
            ->width(80)
            ->height(80)
            ->nonOptimized();

    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(MarketingWoFile::COLLECTION)
            ->useDisk('private')
            ->acceptsFile(function (File $file) {
                return in_array(strtolower($file->mimeType ?? ''), [
                    'application/pdf',
                    'image/jpeg',
                    'image/png',
                    'image/webp',
                    'application/msword',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/vnd.ms-excel',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'text/csv',
                    'text/plain',
                ], true);
            });

        $this->addMediaCollection('quality')
            ->acceptsFile(function (File $file) {
                return in_array(strtolower($file->mimeType ?? ''), [
                    'application/pdf',
                    'image/jpeg',
                    'image/png',
                    'application/msword',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/vnd.ms-excel',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'text/csv',
                    'text/plain',
                ], true);
            });
    }

    public function scanDocuments(): MorphMany
    {
        return $this->media()
            ->where('collection_name', 'quality')
            ->where('disk', 'private')
            ->where('mime_type', 'application/pdf')
            ->whereNotNull('custom_properties->scan_import_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('workorder')
            ->logOnly([
                'number',
                'is_draft',
                'unit_id',
                'scope_type',
                'scope_component_id',
                'scope_part_group_option_id',
                'modified_scope_part_group_option_id',
                'modified_scope_rm_report_id',
                'modified',
                'not_used_manual_ids',
                'customer_id',
                'instruction_id',
                'user_id',
                'approve_at',
                'done_at',
                'done_user_id',
                'wo_estimate_date',
                'expected_completion_date',
                'approve_name',
                'description',
                'serial_number',
                'wo_terms',
                'wo_estimate_amount',
                'wo_estimate_sent_at',
                'sales_invoice_amount',
                'sales_invoice_date',
                'sales_invoice_paid_at',
                'shipping_shipment_at',
                'shipping_freight_forwarder',
                'shipping_awb_no',
                'shipping_notes',
            ])
            ->logExcept(['created_at','updated_at'])
            ->logOnlyDirty()                // логировать ТОЛЬКО изменившиеся поля
            ->dontSubmitEmptyLogs();        // не создавать пустые записи
    }

    public function approvalTooltip(): ?string
    {
        $date = format_project_date($this->approval_changed_at ?? $this->approve_at);
        if ($date === null) {
            return null;
        }

        $actor = $this->approval_changed_at !== null ? $this->approval_changed_by : $this->approve_name;

        return $actor ? $date.' · '.$actor : $date;
    }

    public function invoicePaidTooltip(): ?string
    {
        if ($this->invoice_paid_changed_at === null) {
            return null;
        }

        return $this->invoice_paid_changed_by.' · '.$this->invoice_paid_changed_at->format('d/M/Y H:i');
    }

    public function isDone(): bool
    {
        return $this->done_at !== null;
    }

    public function isDoneInList(): bool
    {
        return $this->isDone() || (bool) ($this->getAttributes()['final_inspection_submitted'] ?? false);
    }

    public function doneDate()
    {
        return $this->done_at;
    }

    public function toolEntries(): HasMany
    {
        return $this->hasMany(WorkorderTool::class);
    }

    protected static function booted(): void
    {
        static::addGlobalScope('exclude_drafts', function (Builder $builder) {
            $builder->where('is_draft', false);
        });

        static::creating(function (self $workorder): void {
            $workorder->not_used_manual_ids ??= [];
            $workorder->scope_type ??= Unit::SCOPE_FULL_UNIT;
            if (! $workorder->is_draft) {
                $workorder->assignStdWorkflowVersion();
            }
        });

        static::updating(function (self $workorder): void {
            if ($workorder->isDirty('unit_id')) {
                $workorder->not_used_manual_ids = [];
                $workorder->scope_type = Unit::SCOPE_FULL_UNIT;
                $workorder->scope_component_id = null;
                $workorder->scope_part_group_option_id = null;
            }

            if ($workorder->isDirty('is_draft') && ! $workorder->is_draft && $workorder->std_workflow_version === null) {
                $workorder->assignStdWorkflowVersion();
            } elseif (! $workorder->is_draft && $workorder->isDirty('instruction_id')
                && $workorder->std_workflow_version === self::STD_DISABLED
                && $workorder->isOverhaul()) {
                // An explicit change of Instruction to Overhaul uses the standard Overhaul path.
                $workorder->std_workflow_version = self::STD_LEGACY;
            }
        });
    }

    public function scopeOnlyDrafts(Builder $query): Builder
    {
        return $query
            ->withoutGlobalScope('exclude_drafts')
            ->where('is_draft', true);
    }

    public function scopeWithDrafts(Builder $query): Builder
    {
        return $query->withoutGlobalScope('exclude_drafts');
    }

    /** Workorders with no saved completion date. */
    public function scopeNotCompleted(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('done_at'));
    }

    /**
     * Есть хотя бы одна строка Machining с заполненной датой отправки (Date Sent):
     * TDR Machining с date_start или бушинг batch/process machining с датой на соответствующей записи.
     */
    public function scopeWhereMachiningHasDateSent(Builder $query): Builder
    {
        return $query->where(function (Builder $w) {
            $machiningPnIds = ProcessName::machiningMachiningEcMergeProcessNameIds();
            $w->whereHas('tdrs.tdrProcesses', function ($tp) use ($machiningPnIds) {
                if ($machiningPnIds === []) {
                    $tp->whereRaw('1 = 0');

                    return;
                }
                $tp->whereIn('process_names_id', $machiningPnIds)
                    ->whereNotNull('tdr_processes.date_start');
            })->orWhereHas('woBushingProcesses', function ($wbp) {
                $wbp->where(function ($dates) {
                    $dates->where(function ($batchPath) {
                        $batchPath->whereNotNull('wo_bushing_processes.batch_id')
                            ->whereHas('batch', fn ($batch) => $batch->whereNotNull('date_start'));
                    })->orWhere(function ($singlePath) {
                        $singlePath->whereNull('wo_bushing_processes.batch_id')
                            ->whereNotNull('wo_bushing_processes.date_start');
                    });
                })->whereHas('process', function ($proc) {
                    $proc->join('process_names', 'process_names.id', '=', 'processes.process_names_id')
                        ->whereRaw(
                            'INSTR(LOWER(TRIM(CONCAT(COALESCE(process_names.identity_name, ""), " ", COALESCE(processes.process, "")))), ?) > 0',
                            ['machining']
                        );
                });
            });
        });
    }

    /**
     * WO попадает на экран Machining: не черновик, не закрыт по WO, есть Date Sent по machining.
     */
    public function isOpenForMachiningBoard(): bool
    {
        if ($this->done_at !== null || (bool) $this->is_draft) {
            return false;
        }

        return static::query()->whereKey($this->getKey())->whereMachiningHasDateSent()->exists();
    }

    public static function createDraft(array $attributes = []): self
    {
        // На случай редких коллизий (если два человека одновременно)
        $attempts = 0;

        while ($attempts < 5) {
            $attempts++;

            $last = self::withTrashed() // ✅ учитываем deleted_at
            ->withoutGlobalScope('exclude_drafts')
                ->whereNotNull('draft_number')
                ->whereBetween('draft_number', [1, 99999])
                ->max('draft_number');

            $next = (int)($last ?? 0) + 1;

            if ($next > 99999) {
                throw new \RuntimeException('Draft number range 1..99999 exhausted');
            }

            try {
                $wo = new self();
                $wo->fill($attributes);
                $wo->number = $next;
                $wo->draft_number = $next;
                $wo->is_draft = true;

                if (empty($wo->user_id) && auth()->check()) {
                    $wo->user_id = auth()->id();
                }

                $wo->save();

                return $wo;

            } catch (QueryException $e) {
                // MySQL duplicate key
                if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                    usleep(150000);
                    continue;
                }
                throw $e;
            }
        }

        throw new \RuntimeException('Could not allocate a draft number, try again.');
    }


    public static function nextDraftNumber(): int
    {
        $last = self::withTrashed() // ✅ учитываем deleted_at
        ->withoutGlobalScope('exclude_drafts')
            ->whereNotNull('draft_number')
            ->whereBetween('draft_number', [1, 99999])
            ->lockForUpdate()
            ->max('draft_number');

        $next = (int)($last ?? 0) + 1;

        if ($next > 99999) {
            throw new \RuntimeException('Draft number range 1..99999 exhausted');
        }

        return $next;
    }

    public function getStorageLocationAttribute(): ?string
    {
        if (!$this->storage_rack && !$this->storage_level && !$this->storage_column) return null;

        $parts = [];

        if ($this->storage_rack) {
            $parts[] = 'Rack: ' . $this->storage_rack;
        }

        if ($this->storage_level) {
            $parts[] = 'Level: ' . $this->storage_level;
        }

        if ($this->storage_column) {
            $parts[] = 'Column: ' . $this->storage_column;
        }

        return empty($parts) ? null : implode(' _ ', $parts);
    }
}
