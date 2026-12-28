<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\EcRegisterEntry;
use App\Models\ProjectSetting;
use App\Models\TdrProcess;
use App\Models\UserUiSetting;
use App\Models\Workorder;
use App\Services\EcApprovalPresets;
use App\Services\EcDocumentLibrary;
use App\Services\EcForm120;
use App\Services\EcPartProcesses;
use App\Services\EcRepairHold;
use App\Services\EcScrap;
use App\Services\EcStandaloneRegister;
use App\Services\EcWorkorderFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

class EcRegisterController extends Controller
{
    private const TEXT_FILTER_COLUMNS = [
        'C' => 'description', 'D' => 'assembly_part_number', 'E' => 'affected_part_number',
        'H' => 'approval_number', 'J' => 'workorder_number', 'K' => 'notes',
    ];
    private const SHEET_COLUMNS = [
        'customer' => '(SELECT customers.name FROM workorders JOIN customers ON customers.id = workorders.customer_id'
            .' WHERE workorders.id = ec_register_entries.workorder_id AND workorders.deleted_at IS NULL AND workorders.is_draft = 0)',
        'C' => 'description',
        'D' => 'assembly_part_number',
        'E' => 'affected_part_number',
        'F' => 'applicability',
        'G' => 'applicability_variant',
        'H' => 'approval_number',
        'I' => "COALESCE(DATE_FORMAT(issue_date, '%d/%b/%Y'), issue_date_text)",
        'J' => "CASE WHEN UPPER(workorder_number) REGEXP '^(WO?[[:space:]]*)?[0-9]{1,12}$' THEN CONCAT('W ', "
            .EcRegisterEntry::WO_SORT.") ELSE workorder_number END",
        'K' => 'notes',
    ];

    public function __construct(private readonly EcApprovalPresets $approvalPresets)
    {
    }

    public function index(Request $request, EcForm120 $form)
    {
        $filters = $this->registerFilters($request);
        $json = $request->expectsJson();
        $returnPosition = $this->worksheetPosition($request->query('worksheet_position'));
        $preferences = $json ? [] : UserUiSetting::query()->where('user_id', $request->user()->id)
            ->where('scope', UserUiSetting::EC_FILTERS_SCOPE)->whereIn('key', ['correspondence', 'position'])
            ->pluck('value', 'key');
        if (!$json && !$returnPosition && !array_intersect_key($filters, EcRegisterEntry::CORRESPONDENCE_FILTERS)) {
            $saved = $preferences['correspondence'] ?? [];
            if (($saved['received'] ?? false) === true) {
                $filters['received'] = 1;
            } elseif (($saved['waiting'] ?? false) === true) {
                $filters['waiting'] = 1;
            }
        }
        $all = EcRegisterEntry::query()->visible();
        $query = $this->filteredRegister(clone $all, $filters);
        $matching = !$json && $filters ? $query->pluck('id')->flip() : null;
        $entries = ($json ? $query : $all)->withCorrespondence()->withWorksheetDocuments()->withRevisionSummary()
            ->inEntryOrder($filters['sort'] ?? null)->get();
        $total = $matching?->count() ?? $entries->count();
        $sampleClasses = $this->sampleClasses($form, $entries);
        if ($json) {
            $render = fn (string $type) => view('admin.ec.register.sheet-rows', [
                'entries' => $entries->where('type', $type),
                'sampleClasses' => $sampleClasses,
            ])->render();

            return response()->json(['total' => $total, 'next' => null, 'rows' => [
                'CONC' => $render('CONC'), 'RDA' => $render('RDA'),
            ]]);
        }

        $customers = Customer::withTrashed()
            ->where(fn (Builder $query) => $query->whereNull('deleted_at')
                ->orWhereHas('workorders', fn (Builder $orders) => $orders
                    ->whereIn('workorders.id', EcRegisterEntry::query()->visible()->select('workorder_id'))))
            ->orderBy('name')->orderBy('id')->pluck('name', 'id');

        return view('admin.ec.register.index', [
            'filters' => $filters,
            'position' => $returnPosition ?? ($preferences['position'] ?? null),
            'total' => $total,
            'worksheetRows' => $entries->map(fn (EcRegisterEntry $entry) => $entry->worksheetRow(
                $sampleClasses[$entry->id] ?? [], !$matching || $matching->has($entry->id),
            )),
            'customers' => $customers,
            'approvalPresets' => $this->approvalPresets->current(),
        ] + $this->themeSettings($request));
    }

    public function updateApprovalPresets(Request $request): JsonResponse
    {
        if (is_array($request->input('options'))) {
            $request->merge(['options' => $this->approvalPresets->normalize($request->input('options'))]);
        }
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'options' => ['present', 'array', 'max:30'],
            'options.*' => ['required', 'array:label,action'],
            'options.*.label' => ['required', 'string', 'max:100', 'distinct:ignore_case', 'not_regex:/[\r\n]/'],
            'options.*.action' => ['required', Rule::in(array_keys(EcRegisterEntry::APPROVAL_ACTIONS))],
        ]);
        $options = array_values($data['options']);

        return DB::transaction(function () use ($data, $options): JsonResponse {
            DB::table('project_settings')->insertOrIgnore([
                'key' => EcApprovalPresets::SETTING,
                'value' => json_encode($this->approvalPresets->defaults(), JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $setting = ProjectSetting::query()->where('key', EcApprovalPresets::SETTING)->lockForUpdate()->firstOrFail();
            $current = $this->approvalPresets->current($setting->value);
            if ((int) $data['revision'] !== $current['revision']) {
                return response()->json([
                    'message' => 'The choices changed since you opened this list. Load the saved choices before applying your edits.',
                    'current' => $current,
                ], 409);
            }
            $setting->value = ['revision' => $current['revision'] + 1, 'options' => $options];
            $setting->save();

            return response()->json($setting->value);
        });
    }

    private function worksheetPosition(mixed $value): ?array
    {
        if (!is_string($value) || !preg_match('/\A([1-9]\d{0,19}),(\d{1,9}),(\d{1,9}),(-?\d{1,9})\z/', $value, $parts)) {
            return null;
        }

        return ['id' => $parts[1], 'top' => (int) $parts[2], 'left' => (int) $parts[3], 'offset' => (int) $parts[4], 'select' => true];
    }

    private function worksheetReturnUrl(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        parse_str($value, $query);
        if (!$this->worksheetPosition($query['worksheet_position'] ?? null)) {
            return null;
        }

        return route('ec.register.index', $this->registerFilters(new Request($query)) + [
            'worksheet_position' => $query['worksheet_position'],
        ]);
    }

    private function themeSettings(Request $request): array
    {
        $theme = UserUiSetting::query()
            ->where('user_id', $request->user()->id)
            ->where('scope', UserUiSetting::EC_APPEARANCE_SCOPE)
            ->where('key', 'theme')
            ->value('value');

        return [
            'pageThemeSettingsScope' => UserUiSetting::EC_APPEARANCE_SCOPE,
            'pageTheme' => $theme === 'dark' ? 'dark' : 'light',
        ];
    }

    public function export(Request $request, EcForm120 $form)
    {
        $filters = $this->registerFilters($request);
        $entries = $this->filteredRegister(EcRegisterEntry::query()->visible(), $filters)
            ->inEntryOrder($filters['sort'] ?? null)->get();

        return response($form->renderRegister($entries, config('archive.ec_form_120_template')), 200, [
            'Content-Type' => 'application/vnd.ms-excel',
            'Content-Disposition' => 'attachment; filename="EC Register.xls"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function columnValues(Request $request)
    {
        $input = $request->validate([
            'column' => ['required', Rule::in(array_keys(self::SHEET_COLUMNS))],
            'find' => 'nullable|string|max:150',
        ]);
        $filters = $this->registerFilters($request);
        unset($filters['columns'][$input['column']]);
        $expression = $this->sheetValueExpression($input['column']);
        $query = $this->filteredRegister(EcRegisterEntry::query()->visible(), $filters);
        if (($search = trim($input['find'] ?? '')) !== '') {
            if ($input['column'] === 'J' && preg_match('/^WO?\s*(\d+)$/iD', $search, $number)) {
                $search = $number[1];
            }
            $query->whereRaw("$expression LIKE ?", ['%'.addcslashes($search, '\\%_').'%']);
        }
        $values = $query->selectRaw("DISTINCT BINARY $expression AS filter_value")
            ->orderBy('filter_value')->limit(61)->pluck('filter_value');

        return response()->json([
            'values' => $values->take(60)->map(fn (string $value) => [
                'id' => substr(hash('sha256', $value), 0, 32),
                'label' => $value,
            ])->values(),
            'more' => $values->count() > 60,
        ]);
    }

    private function registerFilters(Request $request): array
    {
        $this->normalizeDates($request, ['from', 'to', 'sent_from', 'sent_to']);
        $columns = $request->input('columns');
        if (is_array($columns)) {
            unset($columns['A'], $columns['B']);
            $request->merge(['columns' => $columns]);
        }

        $filters = $request->validate([
            'q' => 'nullable|string|max:150',
            'sort' => 'nullable|in:wo:asc,wo:desc,sec:asc,sec:desc,description:asc,description:desc',
            'wo_sort' => 'nullable|in:asc,desc',
            'status' => ['nullable', Rule::in(array_keys(EcRegisterEntry::STATUSES))],
            'type' => 'nullable|in:CONC,RDA',
            'applicability' => 'nullable|string|max:150',
            'customer' => 'nullable|integer|min:1',
            'waiting' => 'nullable|boolean',
            'received' => 'nullable|boolean',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'sent_from' => 'nullable|date_format:Y-m-d',
            'sent_to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('sent_from'), 'after_or_equal:sent_from')],
            'columns' => 'nullable|array:'.implode(',', array_keys(self::SHEET_COLUMNS)),
            'columns.*' => ['required', 'string', 'regex:/\A(?:i|[ix][a-f0-9]{32}(?:,[a-f0-9]{32}){0,59})\z/'],
            'text' => 'nullable|array:'.implode(',', array_keys(self::TEXT_FILTER_COLUMNS)),
            'text.*' => 'nullable|string|max:150',
        ]);
        if (!empty($filters['received'])) {
            unset($filters['waiting']);
        }
        if (!isset($filters['sort']) && isset($filters['wo_sort'])) {
            $filters['sort'] = 'wo:'.$filters['wo_sort'];
        }
        unset($filters['wo_sort']);

        return $filters;
    }

    private function filteredRegister(Builder $query, array $filters): Builder
    {
        if (($search = trim($filters['q'] ?? '')) !== '') {
            $pattern = $this->searchPattern($search);
            $query->where(function ($match) use ($search, $pattern): void {
                foreach (['workorder_number', 'approval_number', 'description', 'assembly_part_number', 'affected_part_number'] as $column) {
                    $match->orWhere($column, 'like', $pattern);
                }
                $match->orWhere('approval_choice->label', 'like', $pattern);
                $number = preg_replace('/^WO?\s*(?=\d)/i', '', $search);
                if ($number !== $search) {
                    $match->orWhere('workorder_number', 'like', $this->searchPattern($number));
                }
            });
        }
        foreach ($filters['text'] ?? [] as $column => $value) {
            $term = trim($value ?? '');
            if ($term !== '') {
                if ($column === 'J') {
                    $term = preg_replace('/^WO?\s*(?=\d)/i', '', $term);
                }
                $pattern = $this->searchPattern($term);
                $query->where(function ($match) use ($column, $pattern): void {
                    $match->where(self::TEXT_FILTER_COLUMNS[$column], 'like', $pattern);
                    if ($column === 'H') $match->orWhere('approval_choice->label', 'like', $pattern);
                });
            }
        }
        foreach (['status', 'type', 'applicability'] as $column) {
            if (!empty($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }
        if (isset($filters['customer'])) {
            $query->whereHas('workorder', fn (Builder $orders) => $orders->where('customer_id', $filters['customer']));
        }
        if (!empty($filters['received'])) {
            $query->whereCorrespondence('received');
        } elseif (!empty($filters['waiting'])) {
            $query->whereCorrespondence('waiting');
        }
        foreach (['from' => '>=', 'to' => '<='] as $filter => $operator) {
            if (!empty($filters[$filter])) {
                $query->where('issue_date', $operator, $filters[$filter]);
            }
        }
        foreach (['sent_from' => '>=', 'sent_to' => '<='] as $filter => $operator) {
            if (!empty($filters[$filter])) {
                $query->where('sent_on', $operator, $filters[$filter]);
            }
        }

        foreach ($filters['columns'] ?? [] as $letter => $selection) {
            if ($selection === 'i') {
                $query->whereRaw('1 = 0');
                continue;
            }
            $value = $this->sheetValueExpression($letter);
            $hash = DB::raw("LEFT(SHA2($value, 256), 32)");
            $values = explode(',', substr($selection, 1));
            $exclude = $selection[0] === 'x';
            if ($letter === 'J') {
                $legacy = DB::raw("LEFT(SHA2(COALESCE(workorder_number, ''), 256), 32)");
                $query->where(fn ($group) => $group->whereIn($hash, $values, 'and', $exclude)
                    ->whereIn($legacy, $values, $exclude ? 'and' : 'or', $exclude));
            } else {
                $query->whereIn($hash, $values, 'and', $exclude);
            }
        }

        return $query;
    }

    private function sheetValueExpression(string $letter): string
    {
        return 'COALESCE(CAST('.self::SHEET_COLUMNS[$letter]." AS CHAR), '')";
    }

    private function searchPattern(string $term): string
    {
        return '%'.addcslashes($term, '\\%_').'%';
    }

    public function workorders(Request $request)
    {
        $prefix = $request->validate(['q' => 'nullable|digits_between:1,12'])['q'] ?? null;

        return Workorder::query()->when($prefix !== null, fn ($orders) => $orders->where('number', 'like', $prefix.'%'))
            ->orderByDesc('number')->limit(12)->pluck('number');
    }

    public function workorderPreview(Request $request)
    {
        $number = $request->validate(['number' => 'required|string|max:100'])['number'];
        $order = $this->resolveWorkorder($number);

        return response()->json(['workorder_number' => (string) $order->number] + $this->workorderDetails($order));
    }

    private function workorderDetails(Workorder $order): array
    {
        $parts = $order->tdrs()
            ->whereHas('tdrProcesses.processName', fn ($query) => $query->whereIdentityName('EC'))
            ->with(['component', 'orderComponent'])->limit(2)->get();

        return EcWorkorderFields::forWorkorder($order, $parts->count() === 1 ? $parts->first() : null);
    }

    public function create(Request $request)
    {
        $entry = new EcRegisterEntry(['type' => 'CONC', 'status' => 'draft']);
        $source = $request->filled('source') ? $this->sourceProcess($request->integer('source')) : null;
        if ($source) {
            $existing = EcRegisterEntry::query()->visible()->where('tdr_process_id', $source->id)->first();
            if ($existing) {
                return redirect()->route('ec.register.edit', $existing);
            }

            $tdr = $source->tdr;
            $component = $tdr->component ?? $tdr->orderComponent;
            $manual = $tdr->workorder->unit?->manual;
            $entry->fill([
                'description' => $component?->name ?: ($source->description ?: $tdr->description),
                'assembly_part_number' => $component?->assy_part_number ?: $tdr->workorder->unit?->part_number,
                'affected_part_number' => $component?->part_number,
                'affected_serial_number' => EcRegisterEntry::knownSerial($tdr->serial_number),
                'applicability' => $manual?->plane?->type,
                'workorder_number' => (string) $tdr->workorder->number,
                'approval_number' => $source->concession_number,
                'issue_date' => $source->concession_date,
                'notes' => $source->notes,
            ]);
        }

        return view('admin.ec.register.edit', compact('entry', 'source') + [
            'approvalPresets' => $this->approvalPresets->current(),
        ] + $this->themeSettings($request));
    }

    public function store(Request $request, EcForm120 $form)
    {
        $inline = $request->boolean('inline');
        $data = $this->validatedEntry($request);
        $choice = $this->approvalPresets->selected($request);
        $options = $request->validate([
            'source' => 'nullable|integer|min:1',
            'draft_token' => ['required_if:inline,1', 'nullable', 'regex:/\A[a-f0-9]{32}\z/'],
        ]);
        $sourceId = $inline ? null : ($options['source'] ?? null);
        $draftToken = $options['draft_token'] ?? null;
        $filters = $request->boolean('inline') ? $this->registerFilters(new Request($request->query())) : [];
        $entry = EcRegisterEntry::withFormLineLock(function () use ($request, $data, $sourceId, $draftToken, $inline, $choice) {
            if ($draftToken) {
                $request->user()->newQuery()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                $created = EcRegisterEntry::withTrashed()->visible()->whereHas('events', fn ($events) => $events
                    ->where('user_id', $request->user()->id)->where('action', 'Created')
                    ->where('details->draft_token', $draftToken))->first();
                if ($created) {
                    $created->fill($data);
                    $this->applyApprovalWorkflow($created, $choice);
                    if ($created->trashed() || $created->isDirty()) {
                        throw ValidationException::withMessages(['description' => 'This row was already saved. Reopen its record before applying further changes.']);
                    }
                    return $created;
                }
            }

            $source = $sourceId ? $this->sourceProcess($sourceId, true) : null;
            $entry = $source ? EcRegisterEntry::query()->visible()->where('tdr_process_id', $source->id)->first() : null;
            if ($entry) {
                return $entry;
            }

            $workorder = $this->resolveWorkorder($data['workorder_number'] ?? null);
            if ($source && $source->tdr->workorder_id !== $workorder?->id) {
                throw ValidationException::withMessages(['workorder_number' => 'Use the Work Order from the selected EC process.']);
            }
            if ($source) {
                $data['affected_serial_number'] = EcRegisterEntry::knownSerial($source->tdr->serial_number);
            }
            if ($inline) {
                $data += $workorder ? array_filter($this->workorderDetails($workorder), fn ($value) => $value !== null) : [];
                $data += ['type' => 'CONC', 'status' => 'draft', 'description' => ''];
            }
            $data['form_line'] = EcRegisterEntry::nextFormLine($data['type']);
            $entry = new EcRegisterEntry($data + [
                'workorder_id' => $workorder?->id,
                'tdr_process_id' => $source?->id,
            ]);
            $this->applyApprovalWorkflow($entry, $choice);
            $entry->save();
            $entry->recordEvent('Created', $entry->getAttributes() + ['draft_token' => $draftToken], $request->user());
            EcRepairHold::notify($entry, null, null, $request->user());

            return $entry;
        });

        $prompt = $entry->wasRecentlyCreated ? \App\Services\EcScrap::prompt($entry) : null;
        if (!$inline && $request->expectsJson() && $request->boolean('card_continue')) {
            return $this->savedCardResponse($request, $entry);
        }
        return $inline ? $this->inlineResponse($entry, $form, $filters, $prompt)
            : redirect()->route('ec.register.edit', $entry)->with('ec_notice', 'EC record saved.');
    }

    public function edit(Request $request, int $entry)
    {
        $entry = EcRegisterEntry::query()->visible()->withCorrespondence()->with(['workorder', 'orderNewEvent', 'tdrProcess.tdr',
            'tdrProcess.ecSourceMachining', 'tdrProcess.ecSourceSpecification',
            'revisions' => fn ($revisions) => $revisions->orderBy('number')])->findOrFail($entry);
        $selection = $request->query('revision');
        $revision = null;
        if ($selection === 'new') {
            abort_unless($entry->canAddRevision(), 404);
        } elseif ($selection !== null) {
            abort_unless(is_string($selection) && ctype_digit($selection), 404);
            $revision = $entry->revisions->find($selection);
            abort_unless($revision, 404);
        }
        $documents = !$entry->workorder || $selection === 'new' ? collect()
            : ($revision ? $entry->revisionDocuments()->where('custom_properties->ec_register_revision_id', $revision->id)->get()
                : $entry->documents()->get());

        return view('admin.ec.register.edit', [
            'entry' => $entry,
            'embedded' => $request->boolean('card_window'),
            'revision' => $revision,
            'selection' => $selection,
            'approvalPresets' => $this->approvalPresets->current(),
            'worksheetUrl' => $this->worksheetReturnUrl($request->query('worksheet_query')),
            'documents' => $documents,
            'history' => $request->user()->roleIs('Admin') ? $entry->events()
                ->whereNot(fn ($query) => $query->where('action', 'Updated')
                    ->whereNull('user_id')->where('actor', 'Form #120 colors import'))
                ->latest('id')->get() : collect(),
        ] + $this->themeSettings($request));
    }

    public function partProcesses(int $entry, EcPartProcesses $processes, ?int $tdr = null)
    {
        $card = EcRegisterEntry::visible()->with('workorder', 'tdrProcess.tdr.component')->findOrFail($entry);
        abort_unless($card->type === 'CONC', 404);
        $problem = $processes->linkProblem($card);
        // A stale link to a specific TDR must never return another part's route.
        if ($tdr !== null) abort_unless(!$problem && $card->tdrProcess->tdrs_id === $tdr, 404);

        $data = $problem ? [] : $processes->forCard($card);
        return response()->view('admin.ec.register.part-processes', compact('card', 'problem') + $data)
            ->header('Cache-Control', 'private, no-store');
    }

    public function library(int $entry, EcDocumentLibrary $library): JsonResponse
    {
        $record = EcRegisterEntry::query()->visible()->with('workorder')->findOrFail($entry);
        abort_unless($record->workorder, 404);

        return response()->json(['workorder_id' => $record->workorder_id, 'documents' => $library->list($record->workorder)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function row(int $entry, EcForm120 $form): JsonResponse
    {
        return response()->json(['row' => $this->worksheetRowMarkup($entry, $form)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function scrap(Request $request, int $entry, \App\Services\EcScrap $scrap): JsonResponse
    {
        $data = $request->validate([
            'confirmed' => 'required|accepted', 'token' => 'required|string|size:64',
            'revision_id' => 'nullable|integer|min:1', 'decision' => 'required|in:scrap_only,order_new',
            'assembly_id' => 'nullable|integer|min:1|prohibited_unless:decision,order_new',
            'expected_order_id' => 'nullable|integer|min:0|prohibited_unless:decision,order_new',
            'confirm_archived_order' => 'nullable|integer|min:1|prohibited_unless:decision,order_new',
            'scrapped_on' => 'required|date_format:Y-m-d|before_or_equal:today',
        ] + \Illuminate\Support\Arr::only(\App\Services\TdrScrapDetails::rules(), [
            'scrap_reason', 'description', 'performed', 'performed.*', 'performed.*.*',
            'traveler_performed', 'traveler_performed.*', 'traveler_performed.*.*',
        ]));

        return response()->json($scrap->confirm($entry, $request->user(), $data));
    }

    public function update(Request $request, int $entry, EcForm120 $form)
    {
        $inline = $request->boolean('inline');
        $worksheetUrl = $inline ? null : $this->worksheetReturnUrl($request->input('worksheet_query'));
        $data = $this->validatedEntry($request);
        $choice = $this->approvalPresets->selected($request);
        $request->validate([
            'clear_approval_rejection' => ['sometimes', 'boolean', 'prohibits:approval_choice,clear_approval_choice'],
            'clear_approval_choice' => ['sometimes', 'boolean', 'prohibits:approval_choice'],
        ]);
        $clearRejection = $request->boolean('clear_approval_rejection');
        $version = $request->validate(['version' => 'required|integer|min:1'])['version'];
        $filters = $request->boolean('inline') ? $this->registerFilters(new Request($request->query())) : [];
        $entry = DB::transaction(function () use ($request, $entry, $data, $version, $inline, $choice, $clearRejection) {
            $entry = EcRegisterEntry::query()->visible()->lockForUpdate()->findOrFail($entry);
            if ($entry->version !== (int) $version) {
                throw ValidationException::withMessages(['version' => 'This record changed. Reopen it before saving again.']);
            }
            if ($entry->tdr_process_id || $entry->orderNewEvent) {
                unset($data['affected_serial_number']);
            }
            $woNumber = $data['workorder_number'] ?? null;
            if (array_key_exists('workorder_number', $data) && ($woNumber !== $entry->workorder_number || (!$entry->workorder_id && $woNumber))) {
                $workorder = $this->resolveWorkorder($woNumber, $woNumber !== $entry->workorder_number);
                if ($workorder?->id !== $entry->workorder_id && ($entry->tdr_process_id || $entry->orderNewEvent || $entry->documents()->exists() || $entry->revisions()->exists()
                    || EcRegisterEntry::query()->whereKey($entry->id)->managedByMachining()->exists())) {
                    throw ValidationException::withMessages(['workorder_number' => 'This record is linked to an EC process, PDF or revision on its Work Order.']);
                }
                $entry->workorder_id = $workorder?->id;
                if ($inline && $workorder) {
                    foreach ($this->workorderDetails($workorder) as $field => $value) {
                        if ($value !== null && ($entry->$field === null || $entry->$field === '')) {
                            $data[$field] = $value;
                        }
                    }
                }
            }

            if (array_key_exists('issue_date', $data) && $data['issue_date'] !== $entry->issue_date?->toDateString()) {
                $entry->issue_date_text = null;
            }
            $previous = EcScrap::denial($entry, null);
            if ($request->boolean('clear_approval_choice') &&
                ($previous || $entry->status === 'rejected' || !$entry->approvalLabel() || $entry->status !== ($data['status'] ?? $entry->status))) {
                throw ValidationException::withMessages(['approval_choice' => 'Reopen this EC record to review the decision.']);
            }
            $entry->fill($data);
            if ($clearRejection) {
                $this->clearApprovalRejection($entry);
            } elseif ($request->boolean('clear_approval_choice')) {
                // A refusal must use its own history-aware action. Keep dates and OEM numbers intact.
                if (($entry->approval_choice['action'] ?? null) !== 'text') {
                    $entry->status = $entry->sent_on && $entry->status !== 'sent' ? 'sent' : 'draft';
                }
                $entry->approval_choice = null;
            } else {
                $this->applyApprovalWorkflow($entry, $choice);
            }
            EcRepairHold::guardDecision($entry);
            $changed = $entry->getDirty();
            if ($changed) {
                $before = array_intersect_key($entry->getRawOriginal(), $changed);
                $entry->version++;
                $entry->save();
                $entry->recordEvent('Updated', ['before' => $before, 'after' => $changed], $request->user());
                EcRepairHold::notify($entry, null, $previous, $request->user());
            }

            return $entry;
        });

        $prompt = $entry->wasChanged(['status', 'approval_choice', 'approval_number'])
            ? \App\Services\EcScrap::prompt($entry) : null;
        if (!$inline && $request->expectsJson() && $request->boolean('card_continue')) {
            return $this->savedCardResponse($request, $entry);
        }
        if (!$inline && ($request->boolean('card_window') || $prompt)) {
            return redirect()->route('ec.register.edit', ['entry' => $entry,
                'card_window' => $request->boolean('card_window') ? 1 : null,
                'worksheet_query' => $request->input('worksheet_query')])
                ->with('ec_notice', 'EC record saved.');
        }

        return $request->boolean('inline') ? $this->inlineResponse($entry, $form, $filters, $prompt)
            : redirect($worksheetUrl ?? route('ec.register.edit', $entry))->with('ec_notice', 'EC record saved.');
    }

    private function savedCardResponse(Request $request, EcRegisterEntry $entry): JsonResponse
    {
        return response()->json(['saved' => true, 'url' => route('ec.register.edit', [
            'entry' => $entry,
            'card_window' => $request->boolean('card_window') ? 1 : null,
            'worksheet_query' => $request->input('worksheet_query'),
        ])]);
    }

    private function clearApprovalRejection(EcRegisterEntry $entry): void
    {
        $wasRejected = $entry->getRawOriginal('status') === 'rejected';
        $legacyRejection = EcRegisterEntry::legacyApprovalAction($entry->getRawOriginal('approval_number')) === 'rejected';
        if (!$wasRejected && !$legacyRejection) {
            throw ValidationException::withMessages(['clear_approval_rejection' => 'This EC record has no rejection to clear.']);
        }

        $before = $wasRejected ? $entry->events()->where('action', 'Updated')->where('details->after->status', 'rejected')
            ->latest('id')->first()?->details['before'] ?? [] : [];
        $previousStatus = $before['status'] ?? null;
        $previousChoice = $before['approval_choice'] ?? null;
        if (is_string($previousChoice)) $previousChoice = json_decode($previousChoice, true);

        if (EcRegisterEntry::legacyApprovalAction($entry->approval_number) === 'rejected') {
            $entry->approval_number = null;
        }
        if (!isset(EcRegisterEntry::STATUSES[$previousStatus]) || $previousStatus === 'rejected' ||
            ($previousStatus === 'approved' && (!$entry->issue_date || $this->receivedApprovalNumber($entry->approval_number) === ''))) {
            $previousStatus = $entry->sent_on ? 'sent' : 'draft';
            $previousChoice = null;
        }
        $entry->status = $previousStatus;
        $entry->approval_choice = $previousChoice;
    }

    private function applyApprovalWorkflow(EcRegisterEntry $entry, ?array $choice = null): void
    {
        $manualStatus = $entry->isDirty('status') && ($entry->exists || $entry->status !== 'draft');
        $legacyAction = EcRegisterEntry::legacyApprovalAction($entry->approval_number);
        if ($choice) {
            $entry->approval_choice = $choice['action'] === 'sent' ? $choice + ['source' => 'manual'] : $choice;
            if ($choice['action'] !== 'text') {
                $entry->status = $choice['action'];
                if ($legacyAction) {
                    $entry->approval_number = null;
                }
            }
        } elseif ($manualStatus) {
            $entry->approval_choice = $entry->status === 'sent' ? $this->submittedChoice('manual') : null;
            if ($legacyAction) {
                $entry->approval_number = null;
            }
        } elseif ($legacyAction === 'sent' && in_array($entry->status, ['draft', 'sent'], true)) {
            $entry->status = 'sent';
            if (($entry->approval_choice['action'] ?? null) === 'sent') $entry->approval_choice = null;
        } elseif ($entry->isDirty('sent_on') && !$entry->sent_on && $entry->status === 'sent' &&
            !in_array($legacyAction, ['rejected', 'not_required'], true)) {
            if (!$this->hasManualSubmission($entry)) {
                $entry->status = 'draft';
                if (($entry->approval_choice['action'] ?? null) === 'sent') $entry->approval_choice = null;
            }
        } elseif ($entry->isDirty('approval_number') && in_array($entry->status, ['draft', 'sent'], true) &&
            in_array($previousAction = EcRegisterEntry::legacyApprovalAction($entry->getRawOriginal('approval_number')), ['rejected', 'not_required'], true)) {
            $entry->status = $previousAction;
            $entry->approval_choice = ['label' => trim($entry->getRawOriginal('approval_number')), 'action' => $previousAction];
        } elseif ($entry->isDirty(['sent_on', 'issue_date', 'approval_number']) &&
            !in_array($entry->status, ['approved', 'rejected', 'not_required'], true) &&
            !in_array($legacyAction, ['rejected', 'not_required'], true)) {
            if (($entry->status !== 'sent' || $entry->isDirty(['issue_date', 'approval_number'])) &&
                $this->receivedApprovalNumber($entry->approval_number) !== '' && $entry->issue_date) {
                $entry->status = 'approved';
                $entry->approval_choice = null;
            } elseif ($entry->sent_on && $entry->status !== 'sent') {
                $entry->status = 'sent';
                $entry->approval_choice ??= $this->submittedChoice('sent_date');
            }
        }

        if ($entry->status === 'approved') {
            validator(['approval_number' => $this->receivedApprovalNumber($entry->approval_number), 'issue_date' => $entry->issue_date], [
                'approval_number' => 'required', 'issue_date' => 'required',
            ])->validate();
        }
    }

    private function submittedChoice(string $source): array
    {
        $choice = collect($this->approvalPresets->current()['options'])->firstWhere('action', 'sent')
            ?? ['label' => 'Submitted', 'action' => 'sent'];

        return $choice + ['source' => $source];
    }

    private function hasManualSubmission(EcRegisterEntry $entry): bool
    {
        $choice = $entry->approval_choice;
        if (($choice['action'] ?? null) !== 'sent') return false;
        if (isset($choice['source'])) return $choice['source'] === 'manual';

        // Older choices have no source. A date-driven choice was saved with its Sent Date.
        $event = $entry->events()->whereRaw("JSON_CONTAINS_PATH(details, 'one', '$.approval_choice', '$.after.approval_choice')")
            ->whereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(details, '$.before.status')), '') <> 'rejected'")
            ->latest('id')->first();
        $change = $event?->details['after'] ?? $event?->details ?? [];

        return empty($change['sent_on']);
    }

    public function destroy(Request $request, int $entry, EcStandaloneRegister $standalone)
    {
        $data = $request->validate(['version' => 'required|integer|min:1', 'remove_process' => 'sometimes|boolean']);
        $standalone->archiveFromRegister($entry, (int) $data['version'], $request->boolean('remove_process'), $request->user());

        return response()->noContent();
    }

    public function upload(Request $request, EcDocumentLibrary $library, int $entry)
    {
        $data = $request->validate([
            'direction' => ['required', Rule::in(array_keys(EcRegisterEntry::DOCUMENT_DIRECTIONS))],
            'workorder_id' => 'sometimes|required|integer|min:1',
            'approval_number' => 'sometimes|required|string|max:100',
            'version' => 'required_with:approval_number|integer|min:1',
            'pdf' => 'required_without:library_pdf_id|prohibits:library_pdf_id|file|mimes:pdf|mimetypes:application/pdf|max:51200',
            'library_pdf_id' => 'sometimes|required|integer|min:1',
        ]);
        $media = null;
        $approval = null;
        $warning = null;
        try {
            $media = DB::transaction(function () use ($request, $library, $entry, $data, &$media, &$approval, &$warning) {
                $entry = EcRegisterEntry::query()->visible()->lockForUpdate()->findOrFail($entry);
                $workorder = $entry->workorder()->lockForUpdate()->first();
                if (!$workorder) {
                    throw ValidationException::withMessages(['pdf' => 'Link a Work Order before attaching a PDF.']);
                }
                if (isset($data['workorder_id']) && (int) $data['workorder_id'] !== $workorder->id) {
                    throw ValidationException::withMessages(['pdf' => 'The linked Work Order changed. Refresh the worksheet and drop the PDF again.']);
                }
                $number = $this->receivedApprovalNumber($entry->approval_number);
                $submitted = $data['direction'] === 'received' ? ($data['approval_number'] ?? null) : null;
                if ($submitted !== null) {
                    if ($entry->version !== (int) $data['version'] || ($number !== '' && $number !== $submitted)) {
                        throw ValidationException::withMessages(['approval_number' => 'The EC row changed. Refresh the worksheet before attaching this PDF.']);
                    }
                    $number = $this->receivedApprovalNumber($submitted);
                }
                if ($data['direction'] === 'received' && $number === '') {
                    throw ValidationException::withMessages([
                        $submitted === null ? 'pdf' : 'approval_number' => 'Enter the concession number in Approval No. to attach a received PDF.',
                    ]);
                }

                $source = isset($data['library_pdf_id']) ? $library->file($workorder, $data['library_pdf_id']) : null;
                $file = $source ?? $data['pdf'];
                $originalName = $source ? $library->originalName($source) : $data['pdf']->getClientOriginalName();
                $hash = $library->fingerprint($source ? $library->filePath($source) : $file->getPathname());
                $duplicate = $library->duplicate($entry->documents(), $data['direction'], $hash);
                if ($duplicate) {
                    $warning = $library->duplicateMessage($data['direction']);
                    if ($submitted !== null && $this->receivedApprovalNumber($entry->approval_number) === '') {
                        $warning .= ' Enter its number in Approval No. in the worksheet.';
                    }
                    return $duplicate;
                }
                if ($submitted !== null && $this->receivedApprovalNumber($entry->approval_number) === '') {
                    $entry->approval_number = $number;
                    $this->applyApprovalWorkflow($entry);
                    EcRepairHold::guardDecision($entry);
                    $changed = $entry->getDirty();
                    $before = array_intersect_key($entry->getRawOriginal(), $changed);
                    $entry->version++;
                    $entry->save();
                    $entry->recordEvent('Updated', [
                        'before' => $before,
                        'after' => $changed,
                    ], $request->user());
                    $approval = [
                        'number' => $number,
                        'version' => $entry->version,
                        'filterId' => $entry->worksheetFilterIds(null)['H'],
                        'status' => $entry->status,
                        'label' => $entry->approvalLabel(),
                    ];
                }
                $name = match ($data['direction']) {
                    'preparation' => 'Preparation',
                    'send' => 'Send',
                    'received' => 'EC '.preg_replace('/^EC\s+/i', '', $number),
                };
                $fileName = preg_replace('/[^A-Za-z0-9._ -]/', '-', Str::ascii($name));
                $media = $library->attach($workorder, $file, $name, $fileName.'.pdf', [
                        'source' => EcRegisterEntry::DOCUMENT_SOURCE,
                        'doc_kind' => EcRegisterEntry::DOCUMENT_CATEGORY,
                        'ec_register_entry_id' => $entry->id,
                        'direction' => $data['direction'],
                        'document_name' => $name,
                        'original_name' => $originalName,
                        'sha256' => $hash,
                    ]);
                $entry->recordEvent('PDF attached', ['name' => $name, 'media_id' => $media->id], $request->user());

                return $media;
            });
        } catch (Throwable $error) {
            if ($media instanceof Media && !EcDocumentLibrary::isLink($media)) {
                $disk = Storage::disk($media->disk);
                $disk->delete($media->getPathRelativeToRoot());
            }
            throw $error;
        }

        return $this->worksheetDocumentResponse($media, $entry, $approval, $warning);
    }

    private function receivedApprovalNumber(?string $value): string
    {
        $number = trim((string) $value);

        return EcRegisterEntry::legacyApprovalAction($number) ? '' : $number;
    }

    public function updateDocument(Request $request, EcDocumentLibrary $library, int $entry)
    {
        $revisionId = $request->route('revision');
        $data = $request->validate([
            'name' => ['required_without:direction', 'prohibits:direction', 'string', 'max:255', 'not_regex:/[\x00-\x1F\x7F]/u'],
            'direction' => ['required_without:name', Rule::in(array_keys(EcRegisterEntry::DOCUMENT_DIRECTIONS))],
            'version' => $revisionId !== null ? 'required|integer|min:1' : 'prohibited',
        ]);

        return DB::transaction(function () use ($entry, $revisionId, $request, $data, $library) {
            $record = EcRegisterEntry::query()->visible()->whereHas('workorder')->lockForUpdate()->findOrFail($entry);
            $revision = null;
            if ($revisionId !== null) {
                abort_unless($record->type === 'CONC', 404);
                $revision = $record->revisions()->lockForUpdate()->findOrFail($revisionId);
                abort_if($revision->version !== (int) $data['version'], 409, 'The revision changed. Reopen it before editing a PDF.');
            }
            $documents = $revision
                ? $record->revisionDocuments()->where('custom_properties->ec_register_revision_id', $revision->id)
                : $record->documents()->whereNull('custom_properties->ec_register_revision_id');
            $media = (clone $documents)->where('mime_type', 'application/pdf')->lockForUpdate()
                ->findOrFail($request->route('document'));
            $rename = isset($data['name']);
            $key = $rename ? 'ec_display_name' : 'direction';
            $before = $rename ? EcRegisterEntry::worksheetDocumentLink($media)['displayName'] : $media->getCustomProperty('direction');
            $after = $rename ? trim($data['name']) : $data['direction'];
            if ($before !== $after) {
                if (!$rename) {
                    if (!$revision && $after === 'received' && $this->receivedApprovalNumber($record->approval_number) === '') {
                        throw ValidationException::withMessages(['direction' => 'Enter the concession number in Approval No. first.']);
                    }
                    $library->checkDestination($documents, $media, $after);
                }
                $media->setCustomProperty($key, $after);
                // Keep the archive filename and the WO library source intact.
                $media->setCustomProperty('document_name', EcRegisterEntry::worksheetDocumentLink($media)['displayName'])->save();
                $revision?->increment('version');
                $record->recordEvent(($revision ? 'Revision ' : '').($rename ? 'PDF renamed' : 'PDF moved'), [
                    'media_id' => $media->id, 'revision_id' => $revision?->id, 'number' => $revision?->number,
                    'before' => [$key => $before], 'after' => [$key => $after],
                ], $request->user());
            }

            return $revision
                ? response()->json(EcRegisterEntry::worksheetDocumentLink($media) + ['version' => $revision->version])
                : $this->worksheetDocumentResponse($media, $entry);
        });
    }

    public function categorizeDocument(Request $request, EcDocumentLibrary $library, int $entry, int $document)
    {
        $direction = $request->validate([
            'direction' => ['required', Rule::in(array_keys(EcRegisterEntry::DOCUMENT_DIRECTIONS))],
        ])['direction'];

        $media = DB::transaction(function () use ($request, $entry, $document, $direction, $library) {
            $record = EcRegisterEntry::query()->visible()->whereHas('workorder')->lockForUpdate()->findOrFail($entry);
            $media = $record->documents()->where('mime_type', 'application/pdf')->lockForUpdate()->findOrFail($document);
            $previous = $media->getCustomProperty('direction');
            if ($previous === $direction) {
                return $media;
            }

            abort_unless($previous === 'legacy', 409, 'This PDF already has a category. Refresh the worksheet.');
            $library->checkDestination($record->documents(), $media, $direction);
            $media->setCustomProperty('direction', $direction)->save();
            $record->recordEvent('PDF categorized', [
                'media_id' => $media->id,
                'before' => ['direction' => $previous],
                'after' => ['direction' => $direction],
            ], $request->user());

            return $media;
        });

        return $this->worksheetDocumentResponse($media, $entry);
    }

    public function destroyDocument(Request $request, int $entry, int $document)
    {
        $correspondence = DB::transaction(function () use ($request, $entry, $document) {
            $record = EcRegisterEntry::query()->visible()->whereHas('workorder')->lockForUpdate()->findOrFail($entry);
            $media = $record->documents()->whereIn('custom_properties->direction', array_keys(EcRegisterEntry::DOCUMENT_LABELS))
                ->lockForUpdate()->findOrFail($document);
            \App\Services\EcOemCorrection::guardEvidence($record, $media->id);
            $record->recordEvent(EcDocumentLibrary::isLink($media) ? 'PDF detached' : 'PDF deleted', [
                'media_id' => $media->id,
                'name' => $media->name,
                'original_name' => $media->getCustomProperty('original_name'),
                'direction' => $media->getCustomProperty('direction'),
            ], $request->user());
            $media->delete();

            return EcRegisterEntry::query()->withCorrespondence()->findOrFail($entry)->correspondence;
        });

        return response()->json(['correspondence' => $correspondence]);
    }

    private function worksheetDocumentResponse(Media $media, int $entry, ?array $approval = null, ?string $warning = null)
    {
        return response()->json(EcRegisterEntry::worksheetDocumentLink($media) + [
            'correspondence' => EcRegisterEntry::query()->visible()->withCorrespondence()->find($entry)?->correspondence,
        ] + ($approval ? ['approval' => $approval] : []) + ($warning ? ['duplicate' => true, 'message' => $warning] : []));
    }

    private function sourceProcess(int $id, bool $lock = false): TdrProcess
    {
        return TdrProcess::query()->with('tdr.workorder', 'tdr.component', 'tdr.orderComponent')
            ->whereHas('processName', fn ($query) => $query->whereIdentityName('EC'))
            ->whereHas('tdr.workorder')->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($id);
    }

    private function resolveWorkorder(?string $number, bool $strict = true): ?Workorder
    {
        if (!$number) {
            return null;
        }
        $workorder = preg_match('/^(?:WO?\s*)?(\d{1,12})$/iD', $number, $parts)
            ? Workorder::query()->where('number', $parts[1])->first() : null;
        if (!$workorder && $strict) {
            throw ValidationException::withMessages(['workorder_number' => 'Enter an existing Work Order number.']);
        }

        return $workorder;
    }

    private function validatedEntry(Request $request): array
    {
        $this->normalizeDates($request, ['issue_date', 'sent_on', 'received_on']);

        $inline = $request->boolean('inline');
        $rules = [
            'inline' => 'nullable|boolean',
            'approval_number' => ($inline ? '' : 'required_if:status,approved|').'nullable|string|max:100',
            'sent_on' => 'nullable|date_format:Y-m-d',
            'received_on' => 'nullable|date_format:Y-m-d',
            'issue_date' => ($inline ? '' : 'required_if:status,approved|').'nullable|date_format:Y-m-d',
            'workorder_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:4000',
            'cell_colors' => 'nullable|array:'.implode(',', array_values(EcRegisterEntry::REGISTER_COLUMNS)),
            'cell_colors.*' => 'array:background,text,bold',
            'cell_colors.*.background' => ['sometimes', 'required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'cell_colors.*.text' => ['sometimes', 'required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'cell_colors.*.bold' => 'sometimes|required|boolean',
        ];
        $formRules = [
            'ec_fee' => EcRegisterEntry::FEE_RULES,
            'description' => 'required|string|max:500',
            'type' => 'required|in:CONC,RDA',
            'assembly_part_number' => 'nullable|string|max:150',
            'affected_part_number' => 'nullable|string|max:150',
            'affected_serial_number' => 'nullable|string|max:255',
            'applicability' => 'nullable|string|max:150',
            'applicability_variant' => 'nullable|string|max:150',
            'status' => ['required', Rule::in(array_keys(EcRegisterEntry::STATUSES))],
        ];
        $data = $request->validate($rules + ($inline ? [] : $formRules));
        unset($data['inline']);
        if (array_key_exists('affected_serial_number', $data)) {
            $data['affected_serial_number'] = EcRegisterEntry::knownSerial($data['affected_serial_number']);
        }
        if ($inline) {
            if (preg_match('/^(?:WO?\s*)?(\d{1,12})$/iD', $data['workorder_number'] ?? '', $number)) {
                $data['workorder_number'] = 'W '.(int) $number[1];
            }
        }

        return $data;
    }

    private function sampleClasses(EcForm120 $form, iterable $entries): array
    {
        return collect($entries)->contains(fn (EcRegisterEntry $entry) => str_starts_with($entry->sample_key ?? '', 'form-120:'))
            ? $form->sampleClasses($entries, config('archive.ec_form_120_template')) : [];
    }

    private function inlineResponse(EcRegisterEntry $entry, EcForm120 $form, array $filters, ?array $prompt = null)
    {
        $query = $this->filteredRegister(EcRegisterEntry::query()->visible(), $filters);

        return response()->json([
            'row' => $this->worksheetRowMarkup($entry->id, $form),
            'scrapPrompt' => $prompt,
            'visible' => (clone $query)->whereKey($entry->id)->exists(),
            'total' => $query->count(),
        ]);
    }

    private function worksheetRowMarkup(int $id, EcForm120 $form): string
    {
        $entry = EcRegisterEntry::query()->visible()->withCorrespondence()->withWorksheetDocuments()
            ->withRevisionSummary()->findOrFail($id);
        $styles = $this->sampleClasses($form, [$entry]);

        return view('admin.ec.register.sheet-row', ['entry' => $entry, 'format' => $styles[$id] ?? []])->render();
    }

    private function normalizeDates(Request $request, array $fields): void
    {
        foreach ($fields as $field) {
            if ($request->filled($field) && is_string($request->input($field))) {
                try {
                    $raw = $request->input($field);
                    $parsed = parse_project_date($raw);
                    $display = format_project_date($parsed);
                    if ($parsed !== $raw && strcasecmp(str_replace('.', '/', $raw), $display ?? '') !== 0) {
                        throw new \InvalidArgumentException();
                    }
                    $request->merge([$field => $parsed]);
                } catch (\InvalidArgumentException $error) {
                    throw ValidationException::withMessages([$field => 'Enter a date as dd/Mmm/yyyy.']);
                }
            }
        }
    }
}
