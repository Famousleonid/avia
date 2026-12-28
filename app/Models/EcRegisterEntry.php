<?php

namespace App\Models;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class EcRegisterEntry extends Model
{
    use SoftDeletes;

    public const DOCUMENT_CATEGORY = 'ec_approved';
    public const DOCUMENT_SOURCE = 'ec_register';
    public const MACHINING_SOURCE = 'machining_ec';
    public const STANDALONE_SOURCE = 'standalone_ec';
    public const ORDER_NEW_EVENT = 'Repair closed · Order New';
    public const DOCUMENT_DIRECTIONS = ['preparation' => 'Preparation', 'send' => 'Send', 'received' => 'Received'];
    public const DOCUMENT_GROUPS = ['preparation' => 'Preparation', 'send' => 'Sent Package', 'received' => 'Received Response'];
    public const DOCUMENT_LABELS = self::DOCUMENT_DIRECTIONS + ['legacy' => 'PDF'];
    public const DATE_STATE_RANK = 'CASE WHEN issue_date IS NOT NULL THEN 3 WHEN sent_on IS NOT NULL THEN 2 ELSE 1 END';
    public const WO_SORT = "CAST(COALESCE(LEFT(REGEXP_SUBSTR(workorder_number, '[0-9]+'), 12), '0') AS UNSIGNED)";
    private const FORM_SOURCE_ROW_PATTERN = '^form-120:([0-9]+)$';
    public const SHEET_FIELDS = [
        'form_line' => 'Sec',
        'type' => 'Type',
        'description' => 'Description',
        'assembly_part_number' => 'End Assy / Part No.',
        'affected_part_number' => 'Affected Part No.',
        'applicability' => 'Applicability',
        'applicability_variant' => 'Applicability variant',
        'approval_number' => 'Approval No.',
        'issue_date' => 'Issue Date',
        'workorder_number' => 'WO No.',
        'notes' => 'Notes',
    ];
    public const INLINE_FIELDS = ['sent_on', 'approval_number', 'issue_date', 'workorder_number', 'notes'];
    public const REGISTER_COLUMNS = [
        'A' => 'form_line',
        'B' => 'type',
        'customer' => 'customer',
        'C' => 'description',
        'D' => 'assembly_part_number',
        'E' => 'affected_part_number',
        'F' => 'applicability',
        'G' => 'applicability_variant',
        'sent_on' => 'sent_on',
        'H' => 'approval_number',
        'I' => 'issue_date',
        'J' => 'workorder_number',
        'K' => 'notes',
    ];
    public const REGISTER_LABELS = self::SHEET_FIELDS + ['customer' => 'Customer', 'sent_on' => 'Sent Date'];
    public const STATUSES = [
        'draft' => 'Draft',
        'sent' => 'Sent',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'not_required' => 'Not required',
    ];
    public const APPROVAL_ACTIONS = ['text' => 'Display only'] + self::STATUSES;
    public const DEFAULT_APPROVAL_CHOICES = [
        ['label' => 'Submitted', 'action' => 'sent'],
        ['label' => 'Approved', 'action' => 'approved'],
        ['label' => 'Denied', 'action' => 'rejected'],
        ['label' => 'Denied by customer', 'action' => 'rejected'],
        ['label' => 'Denied by OEM', 'action' => 'rejected'],
        ['label' => 'Not required', 'action' => 'not_required'],
    ];
    public const CORRESPONDENCE_FILTERS = ['waiting' => 'Sent, awaiting reply', 'received' => 'Received'];
    public const FEE_RULES = ['nullable', 'regex:/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/'];

    protected $fillable = [
        'workorder_id', 'tdr_process_id', 'workorder_number', 'form_line', 'type', 'description',
        'assembly_part_number', 'affected_part_number', 'affected_serial_number', 'applicability', 'applicability_variant',
        'approval_number', 'approval_choice', 'issue_date', 'issue_date_text', 'sent_on', 'received_on', 'status', 'notes', 'ec_fee', 'sample_key', 'version', 'cell_colors',
    ];

    protected $casts = ['issue_date' => 'date', 'sent_on' => 'date', 'received_on' => 'date', 'version' => 'integer',
        'cell_colors' => 'array', 'approval_choice' => 'array', 'ec_fee' => 'decimal:2'];

    public static function knownSerial(?string $value): ?string
    {
        $serial = trim($value ?? '');

        return in_array(strtoupper($serial), ['', 'NSN', 'N/S/N', 'N/A', 'UNKNOWN', '-', '—'], true) ? null : $serial;
    }

    public static function legacyApprovalAction(?string $value): ?string
    {
        return match (strtolower(Str::squish($value ?? ''))) {
            'submitted', 'sent' => 'sent',
            'denied', 'denied by customer', 'denied by oem',
            'declined', 'declined by customer', 'declined by oem', 'rejected' => 'rejected',
            'not required' => 'not_required',
            default => null,
        };
    }

    public function approvalNotRequired(): bool
    {
        return $this->status === 'not_required' || self::legacyApprovalAction($this->approval_number) === 'not_required';
    }

    public function approvalLabel(): ?string
    {
        if ($this->approval_choice) {
            return $this->approval_choice['label'] === $this->approval_number ? null : $this->approval_choice['label'];
        }

        return match ($this->status) {
            'rejected' => self::legacyApprovalAction($this->approval_number) === 'rejected' ? null : 'Denied',
            'not_required' => self::legacyApprovalAction($this->approval_number) === 'not_required' ? null : 'Not required',
            'sent' => self::legacyApprovalAction($this->approval_number) === 'sent' ? null : 'Submitted',
            default => null,
        };
    }

    public function scopeVisible(Builder $query): Builder
    {
        return app()->environment('local', 'testing') ? $query : $query->whereNull('sample_key');
    }

    public function scopeInEntryOrder(Builder $query, ?string $sort = null): Builder
    {
        if ($sort !== null) {
            [$column, $order] = explode(':', $sort, 2);
            $direction = $order === 'desc' ? 'DESC' : 'ASC';
            $expression = match ($column) {
                'wo' => 'NULLIF('.self::WO_SORT.', 0)',
                'sec' => 'NULLIF(form_line, 0)',
                'description' => "NULLIF(TRIM(description), '')",
            };
            $query->orderByRaw("($expression) IS NULL, $expression $direction");
        }

        $sourceRow = "CASE WHEN sample_key REGEXP ? THEN CAST(SUBSTRING_INDEX(sample_key, ':', -1) AS UNSIGNED) END";

        return $query->orderByRaw("($sourceRow) IS NULL, $sourceRow", [self::FORM_SOURCE_ROW_PATTERN, self::FORM_SOURCE_ROW_PATTERN])
            ->orderBy('created_at')->orderBy('id');
    }

    public function scopeInDateStatusOrder(Builder $query): Builder
    {
        return $query->orderByRaw(self::DATE_STATE_RANK.' DESC')
            ->orderByDesc('issue_date')->orderByDesc('sent_on')->orderByDesc('id');
    }

    public static function nextFormLine(string $type): int
    {
        return (int) static::query()->visible()->where('type', $type)->max('form_line') + 1;
    }

    public static function withFormLineLock(Closure $operation): mixed
    {
        $connection = DB::connection();
        $key = 'avia:ec-form-line:'.sha1($connection->getDatabaseName());
        $lock = $connection->selectOne('SELECT GET_LOCK(?, 5) AS acquired', [$key], false);
        if ((int) $lock->acquired !== 1) {
            throw ValidationException::withMessages(['form_line' => 'The EC register is busy. Try saving this row again.']);
        }

        try {
            return $connection->transaction($operation);
        } finally {
            $connection->selectOne('SELECT RELEASE_LOCK(?)', [$key], false);
        }
    }

    public function formSourceRow(): ?int
    {
        return preg_match('/'.self::FORM_SOURCE_ROW_PATTERN.'/D', $this->sample_key ?? '', $parts) ? (int) $parts[1] : null;
    }

    public function scopeWithCorrespondence(Builder $query): Builder
    {
        [$received, $bindings] = self::receivedCondition();

        return $query->addSelect('ec_register_entries.*')->selectRaw("CASE WHEN $received THEN 'received' END AS correspondence", $bindings);
    }

    public function scopeWhereCorrespondence(Builder $query, string $state): Builder
    {
        [$received, $bindings] = self::receivedCondition();
        if ($state === 'received') {
            return $query->whereRaw("($received)", $bindings);
        }

        return $query->where(fn (Builder $group) => $group
            ->where(fn (Builder $original) => $original->whereNotNull('sent_on')->whereNull('issue_date')
                ->where('status', '!=', 'not_required')
                ->whereRaw("TRIM(COALESCE(issue_date_text, '')) = ''")
                ->whereRaw("NOT ($received)", $bindings))
            ->orWhereHas('revisions', self::waitingRevision(...)));
    }

    private static function receivedCondition(): array
    {
        $received = DB::table('media')->selectRaw('1')
            ->where('media.model_type', (new Workorder())->getMorphClass())
            ->whereColumn('media.model_id', 'ec_register_entries.workorder_id')
            ->whereColumn('media.custom_properties->ec_register_entry_id', 'ec_register_entries.id')
            ->where('media.collection_name', 'pdfs')
            ->where('media.custom_properties->source', self::DOCUMENT_SOURCE)
            ->where('media.custom_properties->direction', 'received');

        return [
            "received_on IS NOT NULL OR issue_date IS NOT NULL OR status IN ('approved', 'rejected') OR EXISTS ({$received->toSql()})",
            $received->getBindings(),
        ];
    }

    public function worksheetFilterIds(?string $customer): array
    {
        $number = $this->workorder_number;
        $values = [
            'customer' => $customer,
            'C' => $this->description,
            'D' => $this->assembly_part_number,
            'E' => $this->affected_part_number,
            'F' => $this->applicability,
            'G' => $this->applicability_variant,
            'H' => $this->approval_number,
            'I' => $this->issue_date?->format('d/M/Y') ?? $this->issue_date_text,
            'J' => preg_match('/^(?:WO?\s*)?(\d{1,12})$/iD', $number ?? '', $parts) ? 'W '.(int) $parts[1] : $number,
            'JRaw' => $number,
            'K' => $this->notes,
        ];

        return array_map(fn ($value) => substr(hash('sha256', (string) $value), 0, 32), $values);
    }

    public function scopeWithWorksheetDocuments(Builder $query): Builder
    {
        return $query->with([
            'workorder.customer',
            'workorder.media' => fn ($media) => $media->where('collection_name', 'pdfs')
                ->where('custom_properties->source', self::DOCUMENT_SOURCE)
                ->whereIn('custom_properties->direction', array_keys(self::DOCUMENT_LABELS))
                ->orderBy('id'),
        ])->withExists(['orderNewEvent', 'events as standalone_managed' => self::standaloneCreationEvent(...),
            'tdrProcess as part_scrapped' => fn ($query) => $query->whereHas('tdr',
                fn ($tdr) => $tdr->where('result_status', Tdr::RESULT_SCRAPPED))]);
    }

    public static function worksheetDocumentLink(Media $media): array
    {
        return [
            'id' => $media->id,
            'name' => $media->name,
            'originalName' => $media->getCustomProperty('original_name'),
            'displayName' => $media->getCustomProperty('ec_display_name')
                ?: $media->getCustomProperty('original_name') ?: $media->name,
            'linked' => \App\Services\EcDocumentLibrary::isLink($media),
            'direction' => $media->getCustomProperty('direction'),
            'date' => format_project_date($media->created_at),
            'url' => route('workorders.pdf.show', ['workorderId' => $media->model_id, 'mediaId' => $media->id]),
            'downloadUrl' => route('workorders.pdf.download', ['workorderId' => $media->model_id, 'mediaId' => $media->id]),
        ];
    }

    public function worksheetDocuments(): array
    {
        return $this->workorder?->media
            ->filter(fn (Media $media) => (string) $media->getCustomProperty('ec_register_entry_id') === (string) $this->id)
            ->map(self::worksheetDocumentLink(...))
            ->values()->all() ?? [];
    }

    /** Derived only. Undo restores the original status without rewriting correspondence. */
    public function isUnsentDraft(): bool
    {
        return $this->type === 'CONC' && $this->status === 'draft' && !$this->sent_on && !$this->received_on
            && !$this->issue_date && blank($this->issue_date_text) && blank($this->approval_number)
            && !$this->approval_choice && !$this->correspondence
            && !($this->revisions_count ?? $this->revisions->count());
    }

    public function worksheetRow(array $format, bool $visible): array
    {
        $workorder = $this->workorder;
        $customer = $workorder?->customer?->name;
        $values = [];
        foreach (self::REGISTER_COLUMNS as $field) {
            $values[$field] = match ($field) {
                'issue_date', 'sent_on' => format_project_date($this->$field),
                'customer' => $customer,
                default => $this->$field,
            };
        }

        return [
            'id' => (string) $this->id, 'version' => $this->version, 'status' => $this->status,
            'correspondence' => $this->correspondence, 'approvalLabel' => $this->approvalLabel(),
            'sourceRow' => $this->formSourceRow(), 'addedAt' => $this->getRawOriginal('created_at'),
            'values' => $values, 'format' => $format,
            'issueDate' => $this->issue_date?->toDateString(), 'issueDateText' => $this->issue_date_text,
            'sentOn' => $this->sent_on?->toDateString(), 'customerId' => $workorder?->customer_id,
            'workorder' => $workorder ? [
                'id' => $workorder->id, 'number' => $workorder->number, 'url' => route('mains.show', $workorder),
            ] : null,
            'documents' => $this->worksheetDocuments(),
            'revisionCount' => $this->revisions_count ?? 0, 'revisionWaiting' => (bool) $this->revision_waiting,
            'orderNew' => (bool) $this->order_new_event_exists,
            'scrapped' => (bool) $this->part_scrapped,
            'unsentDraft' => $this->isUnsentDraft(),
            'removesStandaloneProcess' => (bool) $this->standalone_managed && $this->tdr_process_id !== null,
            'ids' => $this->worksheetFilterIds($customer), 'colors' => $this->cell_colors, 'visible' => $visible,
        ];
    }

    public function workorder(): BelongsTo
    {
        return $this->belongsTo(Workorder::class);
    }

    public function tdrProcess(): BelongsTo
    {
        return $this->belongsTo(TdrProcess::class);
    }

    /** Related Repair / Process as shown on the EC card, including historical closures. */
    public function relatedRepairLines(): array
    {
        $closure = $this->orderNewEvent;
        $step = $this->tdrProcess;
        $lines = $closure ? ($closure->details['repair_lines'] ?? []) : ($step?->ecRepairLines() ?? []);
        if ($lines) return $lines;

        if ($closure) {
            $name = $closure->details['repair'] ?? $closure->details['description'] ?? null;
            $description = $closure->details['repair_description'] ?? null;
        } else {
            $repair = $step?->ecSourceSpecification;
            $name = $repair?->process ?? $step?->description;
            $description = $repair ? $step->ecSourceMachining?->descriptionForSpecification($repair->id) : null;
        }
        $line = collect([$name, $description])->filter(fn ($value) => filled($value))->implode(' · ');

        return filled($line) ? [$line] : [];
    }

    public function revisionDocuments(): Builder
    {
        return Media::query()
            ->where('model_type', (new Workorder())->getMorphClass())
            ->where('model_id', $this->workorder_id)
            ->where('collection_name', 'pdfs')
            ->where('custom_properties->source', self::DOCUMENT_SOURCE)
            ->whereNull('custom_properties->ec_register_entry_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(EcRegisterEvent::class, 'entry_id');
    }

    public function orderNewEvent(): HasOne
    {
        return $this->hasOne(EcRegisterEvent::class, 'entry_id')->where('action', self::ORDER_NEW_EVENT);
    }

    /** Closed repair history remains visible in Form #120, but is never a spare process link. */
    public function scopeForActiveRoutes(Builder $query): Builder
    {
        return $query->whereDoesntHave('orderNewEvent');
    }

    public function totalEcFeeCents(): ?int
    {
        // Both models cast fees to two decimal places. A missing fee differs from an explicit zero.
        $fees = $this->revisions->pluck('ec_fee')->push($this->ec_fee)->filter(fn ($fee) => $fee !== null);

        return $fees->isEmpty() ? null : $fees->sum(fn ($fee) => (int) str_replace('.', '', $fee));
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(EcRegisterRevision::class, 'entry_id');
    }

    public function canAddRevision(): bool
    {
        return $this->type === 'CONC' && $this->workorder_id !== null && $this->tdr_process_id !== null
            && $this->workorder && !$this->workorder->done_at && !$this->workorder->is_draft
            && $this->tdrProcess?->tdr?->workorder_id === $this->workorder_id
            && !$this->tdrProcess->tdr->isScrapped()
            && (!$this->tdrProcess?->tdrs_id || !\App\Services\EcRepairHold::forPart($this->tdrProcess->tdrs_id));
    }

    public function scopeWithRevisionSummary(Builder $query): Builder
    {
        return $query->withCount('revisions')->withExists(['revisions as revision_waiting' => self::waitingRevision(...)]);
    }

    private static function waitingRevision(Builder $query): Builder
    {
        return $query->whereNotNull('sent_on')->whereNull('received_on');
    }

    public function scopeManagedByMachining(Builder $query): Builder
    {
        return $query->whereHas('events', fn ($events) => $events->where('action', 'Created')
            ->where('details->source', self::MACHINING_SOURCE));
    }

    public static function standaloneCreationEvent(Builder $query): Builder
    {
        return $query->where('action', 'Created')->where('details->source', self::STANDALONE_SOURCE);
    }

    public function scopeManagedByStandaloneEc(Builder $query): Builder
    {
        return $query->whereHas('events', self::standaloneCreationEvent(...));
    }

    public function latestDeletion(): HasOne
    {
        return $this->hasOne(EcRegisterEvent::class, 'entry_id')
            ->ofMany(['id' => 'max'], fn ($events) => $events->where('action', 'Deleted'));
    }

    public function dateAuditTitle(string $field): ?string
    {
        $value = $this->$field?->toDateString();
        if (!$value) {
            return null;
        }

        $event = $this->events->first(function (EcRegisterEvent $event) use ($field, $value): bool {
            if ($event->action === 'Imported') {
                return true;
            }

            $details = $event->action === 'Updated' ? ($event->details['after'] ?? []) : $event->details;
            return substr((string) ($details[$field] ?? ''), 0, 10) === $value;
        });

        return $event
            ? $event->actor.' · '.$event->created_at->format('d/M/Y H:i')
            : 'Date entry history unavailable';
    }

    public function documents()
    {
        return Media::query()
            ->where('model_type', (new Workorder())->getMorphClass())
            ->where('model_id', $this->workorder_id)
            ->where('collection_name', 'pdfs')
            ->where('custom_properties->source', self::DOCUMENT_SOURCE)
            ->where('custom_properties->ec_register_entry_id', $this->id)
            ->orderBy('id');
    }

    public function recordEvent(string $action, array $details, ?User $user = null, string $fallbackActor = 'Sandbox sample import'): void
    {
        $this->events()->create([
            'user_id' => $user?->id,
            'actor' => $user?->name ?? $fallbackActor,
            'action' => $action,
            'details' => $details,
        ]);
    }
}
