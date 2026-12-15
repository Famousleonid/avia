<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Tdr extends Model
{
    use HasFactory, LogsActivity;

    public const TYPE_COMPONENT_TDR = 'component_tdr';
    public const TYPE_UNIT_INSPECTION = 'unit_inspection';
    public const TYPE_STD_LIST_CARRIER = 'std_list_carrier';
    public const TYPE_ORDER_NEW = 'order_new';
    public const TYPE_MANUFACTURE_ORDER = 'manufacture_order';
    public const TYPE_MANUFACTURE_REPAIR = 'manufacture_repair';
    public const TYPE_TRANSFER_CLONE = 'transfer_clone';
    public const TYPE_UNKNOWN = 'unknown';

    public const RESULT_SCRAPPED = 'scrapped';

    public const RESULT_OPTIONS = [
        self::RESULT_SCRAPPED,
    ];

    public const TYPE_OPTIONS = [
        self::TYPE_COMPONENT_TDR,
        self::TYPE_UNIT_INSPECTION,
        self::TYPE_STD_LIST_CARRIER,
        self::TYPE_ORDER_NEW,
        self::TYPE_MANUFACTURE_ORDER,
        self::TYPE_MANUFACTURE_REPAIR,
        self::TYPE_TRANSFER_CLONE,
        self::TYPE_UNKNOWN,
    ];

    protected $fillable = [
        'tdr_type',
        'manufacture_pair_id',
        'workorder_id',
        'component_id',
        'order_component_id',
        'manual_service_bulletin_id',
        'order_component_assembly_id',
        'serial_number',
        'assy_serial_number',
        'codes_id',
        'conditions_id',
        'necessaries_id',
        'description',
        'qty',
        'sort_order',
        'po_num',
        'received',
        'use_tdr',
        'use_process_forms',
        'result_status',
        'scrap_reason',
        'replaced_by_tdr_id',
        'source_rule_id', // §5: rule that auto-raised this Order New (linked part order)
        'source_tdr_id',  // §5: the carrier part's repair TDR this auto-order belongs to
        'last_synced_measurement_id',
    ];

    protected $casts = [
        'received'           => 'date',
        'use_tdr'            => 'boolean',
        'use_process_forms'  => 'boolean',
        'replaced_by_tdr_id' => 'integer',
        'sort_order'         => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (Tdr $tdr): void {
            if ($tdr->sort_order || ! $tdr->workorder_id) {
                return;
            }

            $tdr->sort_order = ((int) static::query()
                ->where('workorder_id', $tdr->workorder_id)
                ->max('sort_order')) + 1;
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('tdr')
            ->logOnly($this->fillable)
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function scopeForWorkorder($query, int $workorderId)
    {
        return $query->where('workorder_id', $workorderId);
    }

    public function scopeVisibleInActiveTable($query)
    {
        // Match tdr-body: archived components remain readable for historical
        // records, but must not enter the current WO's SP summary.
        return $query->where('use_tdr', true)
            ->where('use_process_forms', true)
            ->where(function ($query) {
                $query->whereNull('component_id')
                    ->orWhereHas('component', fn ($component) => $component->whereNull('components.deleted_at'));
            });
    }

    public function scopeInDisplayOrder($query)
    {
        return $query
            ->orderByRaw('CASE WHEN sort_order = 0 THEN id ELSE sort_order END')
            ->orderBy('id');
    }

    public function scopeOfType($query, string $type)
    {
        return $query->where('tdr_type', $type);
    }

    public function scopeComponentTdrs($query)
    {
        return $query->where('tdr_type', self::TYPE_COMPONENT_TDR);
    }

    public function scopeUnitInspections($query)
    {
        return $query->where('tdr_type', self::TYPE_UNIT_INSPECTION);
    }

    public function scopeStdListCarriers($query)
    {
        return $query->where('tdr_type', self::TYPE_STD_LIST_CARRIER);
    }

    public function scopeOrderNewRows($query)
    {
        return $query->where('tdr_type', self::TYPE_ORDER_NEW);
    }

    public function scopeOrderedParts($query, int $workorderId, int $orderNewNecessaryId, ?int $missingCodeId = null)
    {
        return $query
            ->where('workorder_id', $workorderId)
            ->where('necessaries_id', $orderNewNecessaryId)
            ->whereNotNull('order_component_id')
            ->when($missingCodeId !== null, fn ($query) => $query->where('codes_id', '!=', $missingCodeId));
    }

    public function scopePrlParts($query, int $workorderId, int $orderNewNecessaryId, ?int $missingCodeId = null)
    {
        return $query
            ->where('workorder_id', $workorderId)
            ->where(function ($query) use ($orderNewNecessaryId, $missingCodeId): void {
                $query->where(function ($orderedParts) use ($orderNewNecessaryId, $missingCodeId): void {
                    $orderedParts
                        ->where('necessaries_id', $orderNewNecessaryId)
                        ->whereNotNull('order_component_id')
                        ->when($missingCodeId !== null, fn ($query) => $query->where('codes_id', '!=', $missingCodeId));
                });

                if ($missingCodeId !== null) {
                    // Missing parts are Order New by definition and belong on the PRL,
                    // including legacy rows which only have component_id populated.
                    $query->orWhere('codes_id', $missingCodeId);
                }
            });
    }

    public function scopeWithActivePrlComponent($query)
    {
        return $query->where(function ($query): void {
            $query->whereHas('orderComponent')
                ->orWhere(function ($query): void {
                    $query->whereNull('order_component_id')
                        ->whereHas('component', fn ($component) => $component->whereNull('components.deleted_at'));
                });
        })->where(function ($query): void {
            $query->whereNull('order_component_assembly_id')->orWhereHas('orderComponentAssembly');
        });
    }

    public function scopeManufactureOrderRows($query)
    {
        return $query->where('tdr_type', self::TYPE_MANUFACTURE_ORDER);
    }

    public function scopeManufactureRepairRows($query)
    {
        return $query->where('tdr_type', self::TYPE_MANUFACTURE_REPAIR);
    }

    public function scopeUnknownRows($query)
    {
        return $query->where('tdr_type', self::TYPE_UNKNOWN);
    }

    public function scopeLegacyBlankWorkorderRows($query)
    {
        return $query->where(function ($query): void {
            $query->whereNull('tdr_type')->orWhere('tdr_type', self::TYPE_UNKNOWN);
        })
            ->whereNull('component_id')
            ->whereNull('order_component_id')
            ->whereNull('codes_id')
            ->whereNull('conditions_id')
            ->whereNull('necessaries_id')
            ->where(function ($query): void {
                $query->whereNull('description')->orWhere('description', '');
            });
    }

    public function isComponentTdr(): bool
    {
        return $this->tdr_type === self::TYPE_COMPONENT_TDR;
    }

    public function isUnitInspection(): bool
    {
        return $this->tdr_type === self::TYPE_UNIT_INSPECTION;
    }

    public function isStdListCarrier(): bool
    {
        return $this->tdr_type === self::TYPE_STD_LIST_CARRIER;
    }

    public function isOrderNew(): bool
    {
        return $this->tdr_type === self::TYPE_ORDER_NEW;
    }

    public function isManufactureOrder(): bool
    {
        return $this->tdr_type === self::TYPE_MANUFACTURE_ORDER;
    }

    public function isManufactureRepair(): bool
    {
        return $this->tdr_type === self::TYPE_MANUFACTURE_REPAIR;
    }

    public function isManufacturePairMember(): bool
    {
        return $this->isManufactureOrder() || $this->isManufactureRepair();
    }

    public function isUnknownType(): bool
    {
        return $this->tdr_type === self::TYPE_UNKNOWN;
    }

    public function inferType(?string $manufactureCodeId = null, ?string $orderNewNecessaryId = null, ?string $repairNecessaryId = null): string
    {
        $description = trim((string) $this->description);
        if ($this->component_id === null && $description === 'STD List carrier') {
            return self::TYPE_STD_LIST_CARRIER;
        }

        if ($this->component_id === null && $this->conditions_id !== null) {
            return self::TYPE_UNIT_INSPECTION;
        }

        $codeId = $this->codes_id !== null ? (string) $this->codes_id : null;
        $necessaryId = $this->necessaries_id !== null ? (string) $this->necessaries_id : null;

        if ($manufactureCodeId !== null && $codeId === $manufactureCodeId) {
            if ($orderNewNecessaryId !== null && $necessaryId === $orderNewNecessaryId) {
                return self::TYPE_MANUFACTURE_ORDER;
            }

            if ($repairNecessaryId !== null && $necessaryId === $repairNecessaryId) {
                return self::TYPE_MANUFACTURE_REPAIR;
            }
        }

        if ($this->component_id !== null && $orderNewNecessaryId !== null && $necessaryId === $orderNewNecessaryId) {
            return self::TYPE_ORDER_NEW;
        }

        if ($this->component_id !== null) {
            return self::TYPE_COMPONENT_TDR;
        }

        return self::TYPE_UNKNOWN;
    }

    public function workorder()
    {
        return $this->belongsTo(Workorder::class, 'workorder_id');
    }
    //
    public function component()
    {
        // A TDR is a historical WO record. A part removed from the manual must
        // remain readable on its existing process and print forms.
        return $this->belongsTo(Component::class)->withTrashed();
    }

    public function orderComponent()
    {
        return $this->belongsTo(Component::class, 'order_component_id');
    }

    public function reviewServiceBulletin()
    {
        return $this->belongsTo(ManualServiceBulletin::class, 'manual_service_bulletin_id');
    }

    public function orderComponentAssembly()
    {
        return $this->belongsTo(ComponentAssembly::class, 'order_component_assembly_id');
    }

    public function conditions()
    {
        return $this->belongsTo(Condition::class, 'conditions_id');
    }

    public function necessaries()
    {
        return $this->belongsTo(Necessary::class, 'necessaries_id');
    }

    public function codes()
    {
        return $this->belongsTo(Code::class, 'codes_id');
    }
    public function tdrProcesses()
    {
        return $this->hasMany(TdrProcess::class, 'tdrs_id')->orderBy('sort_order');
    }

    /** The replacement "Order New" TDR created after this component was scrapped. */
    public function replacedByTdr()
    {
        return $this->belongsTo(Tdr::class, 'replaced_by_tdr_id');
    }

    /** The original component TDR that this "Order New" TDR replaces (inverse). */
    public function replacesScrapTdr()
    {
        return $this->hasOne(Tdr::class, 'replaced_by_tdr_id');
    }

    public function isScrapped(): bool
    {
        return $this->result_status === self::RESULT_SCRAPPED;
    }
}



