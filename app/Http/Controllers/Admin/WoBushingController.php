<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\WoBushing;
use App\Models\Workorder;
use App\Models\Component;
use App\Models\Process;
use App\Models\ProcessName;
use App\Models\StdProcess;
use App\Models\Tdr;
use App\Models\Vendor;
use App\Models\Manual;
use App\Models\WoBushingBatch;
use App\Models\WoBushingLine;
use App\Models\WoBushingProcess;
use App\Services\BushingRouteBatches;
use App\Services\WoBushingRelationalSync;
use App\Services\WorkorderPartScopeResolver;
use App\Support\WoBushingProcessColumnKey;
use App\Support\BushingPrlGrouping;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class WoBushingController extends Controller
{
    public function __construct(
        private WoBushingRelationalSync $woBushingSync
    ) {
    }

    private function bushingSnapshot(?WoBushing $woBushing): array
    {
        if (! $woBushing || ! $woBushing->exists) {
            return [
                'line_count' => 0,
                'total_qty' => 0,
                'process_count' => 0,
                'rows' => [],
            ];
        }

        $woBushing->load([
            'lines.component:id,ipl_num,part_number',
            'lines.processes.process.process_name:id,name,identity_name',
        ]);

        $rows = [];
        $totalQty = 0;
        $processCount = 0;

        foreach ($woBushing->lines as $line) {
            $processes = $line->processes
                ->map(function (WoBushingProcess $row): string {
                    $processName = trim((string) ($row->process?->process_name?->name ?? ''));
                    $processText = trim((string) ($row->process?->process ?? ''));

                    return trim(($processName !== '' ? $processName . ': ' : '') . ($processText !== '' ? $processText : 'Process #' . $row->process_id));
                })
                ->filter()
                ->values()
                ->all();

            $totalQty += (int) $line->qty;
            $processCount += count($processes);

            $rows[] = [
                'line_id' => (int) $line->id,
                'component_id' => (int) $line->component_id,
                'ipl' => (string) ($line->component?->ipl_num ?? ''),
                'part_number' => (string) ($line->component?->part_number ?? ''),
                'codes_id' => $line->codes_id,
                'qty' => (int) $line->qty,
                'do_not_order' => (bool) $line->do_not_order,
                'processes' => $processes,
            ];
        }

        return [
            'wo_bushing_id' => (int) $woBushing->id,
            'line_count' => count($rows),
            'total_qty' => $totalQty,
            'process_count' => $processCount,
            'rows' => $rows,
        ];
    }

    private function payloadBushingSummary(array $bushDataArray): array
    {
        $rows = [];
        $totalQty = 0;
        $processCount = 0;

        foreach ($bushDataArray as $row) {
            $processes = $row['processes'] ?? [];
            $rowProcessCount = 0;

            foreach (['machining', 'stress_relief', 'passivation', 'cad', 'anodizing', 'xylan'] as $field) {
                if (! empty($processes[$field])) {
                    $rowProcessCount++;
                }
            }

            $ndtCount = is_array($processes['ndt'] ?? null)
                ? count(array_filter($processes['ndt']))
                : (! empty($processes['ndt'] ?? null) ? 1 : 0);
            $rowProcessCount += $ndtCount;

            $qty = (int) ($row['qty'] ?? 0);
            $totalQty += $qty;
            $processCount += $rowProcessCount;

            $rows[] = [
                'component_id' => (int) ($row['bushing'] ?? 0),
                'qty' => $qty,
                'do_not_order' => (bool) ($row['do_not_order'] ?? false),
                'need_processes' => (bool) ($row['need_processes'] ?? false),
                'process_count' => $rowProcessCount,
            ];
        }

        return [
            'line_count' => count($rows),
            'total_qty' => $totalQty,
            'process_count' => $processCount,
            'rows' => $rows,
        ];
    }

    private function bushingSummaryText(array $snapshot): string
    {
        return sprintf(
            '%d row(s), qty %d, %d process row(s)',
            (int) ($snapshot['line_count'] ?? 0),
            (int) ($snapshot['total_qty'] ?? 0),
            (int) ($snapshot['process_count'] ?? 0)
        );
    }

    private function logBushingSaveResult(
        Workorder $workorder,
        string $action,
        string $description,
        ?array $before,
        array $after,
        array $payloadSummary,
        string $status = 'success',
        ?string $message = null
    ): void {
        $beforeSummary = $before ? $this->bushingSummaryText($before) : null;
        $afterSummary = $this->bushingSummaryText($after);
        $actionLabel = ucfirst($action);

        activity('workorder')
            ->causedBy(auth()->user())
            ->performedOn($workorder)
            ->event($status === 'success' ? $action : 'bushing_' . $status)
            ->withProperties(array_filter([
                'source' => 'wo_bushings',
                'action' => $action,
                'status' => $status,
                'message' => $message,
                'payload_summary' => $payloadSummary,
                'snapshot_before' => $before,
                'snapshot_after' => $after,
                'attributes' => [
                    'bushing_save' => $message ?: ($actionLabel . ': ' . $afterSummary),
                ],
                'old' => [
                    'bushing_save' => $beforeSummary ? 'Before: ' . $beforeSummary : null,
                ],
            ], fn ($value) => $value !== null))
            ->log($description);
    }

    private function countTdrSpecProcessPages(Workorder $workorder): int
    {
        $quarantineProcessNameId = ProcessName::whereIdentityName('Quarantine')->value('id');
        $columns = Tdr::where('workorder_id', $workorder->id)
            ->where('use_process_forms', true)
            ->with('tdrProcesses:id,tdrs_id,process_names_id')
            ->get()
            ->sum(function (Tdr $tdr) use ($quarantineProcessNameId): int {
                if ($quarantineProcessNameId && $tdr->tdrProcesses->contains('process_names_id', (int) $quarantineProcessNameId)) {
                    return 2;
                }

                return 1;
            });

        return max(1, (int) ceil($columns / 6));
    }

    /**
     * Process name rows that share the Bushing "Stress Relief" column (bake vs plain stress relief).
     *
     * @return list<string>
     */
    private static function stressReliefProcessNames(): array
    {
        return ['Bake (Stress relief)', 'Stress Relief'];
    }

    /**
     * Bushing setup is limited to these two NDT variants.
     *
     * @return list<string>
     */
    private static function bushingNdtProcessNames(): array
    {
        return ['NDT-1', 'NDT-4'];
    }

    /**
     * Process-name ids accepted by each selector in both Bushing create and edit forms.
     *
     * @return array<string, list<int>>
     */
    private function bushingProcessNameIdsByField(): array
    {
        return [
            'machining' => ProcessName::identityIds(ProcessName::BUSHING_MACHINING_NAMES),
            'stress_relief' => ProcessName::identityIds(self::stressReliefProcessNames()),
            'ndt' => ProcessName::identityIds(self::bushingNdtProcessNames()),
            'passivation' => ProcessName::identityIds('Passivation'),
            'cad' => ProcessName::identityIds('Cad plate'),
            'anodizing' => ProcessName::identityIds('Anodizing'),
            'xylan' => ProcessName::identityIds('Xylan coating'),
        ];
    }

    private function resolveProcessKey(?string $processName, ?string $processCode = null): string
    {
        return WoBushingProcessColumnKey::resolve(
            (string) $processName,
            (string) ($processCode ?? '')
        );
    }

    /**
     * Labels used by the bushing special process print form.
     *
     * @return array<string, string>
     */
    private static function bushingProcessPrintLabels(): array
    {
        return [
            'machining' => 'Machining',
            'stress_relief' => 'Bake (Stress relief)',
            'ndt' => 'NDT',
            'passivation' => 'Passivation',
            'cad' => 'CAD',
            'anodizing' => 'Anodizing',
            'xylan' => 'Xylan',
        ];
    }

    private function resolveBatchProcessKey(WoBushingBatch $batch): string
    {
        $stored = trim((string) ($batch->process_column_key ?? ''));
        if ($stored !== '') {
            return $stored;
        }

        return WoBushingProcessColumnKey::fromProcess($batch->process);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function batchLabelsByProcessForWorkorder(int $workorderId): array
    {
        return app(\App\Services\BushingRouteBatches::class)->labels($workorderId);
    }

    private function hasBushingSpecProcessBatches(?WoBushing $woBushing): bool
    {
        if (! $woBushing) {
            return false;
        }

        return WoBushingProcess::query()
            ->whereHas('line', fn ($query) => $query->where('wo_bushing_id', $woBushing->id))
            ->with('process.process_name')
            ->get()
            ->contains(fn (WoBushingProcess $process): bool => array_key_exists(
                WoBushingProcessColumnKey::fromProcess($process->process),
                self::bushingProcessPrintLabels()
            ));
    }

    private function buildBushingSpecProcessGroups(Workorder $workorder): array
    {
        return app(\App\Services\BushingSpecProcessGroups::class)->build($workorder);
    }

    private function buildProcessAssignments(?WoBushing $woBushing): array
    {
        if (! $woBushing) {
            return [];
        }

        $lines = $woBushing->lines()->with([
            'processes.process.process_name',
            'processes.batch',
        ])->get();

        $rows = [];
        foreach ($lines as $line) {
            $lineId = (int) $line->id;
            foreach ($line->processes as $wp) {
                $name = $wp->process?->process_name?->identityName();
                $code = $wp->process?->process;
                $key = $this->resolveProcessKey($name, $code);
                if ($key === 'other') {
                    continue;
                }
                $batch = $wp->batch;
                $dateStartSet = $batch
                    ? ! empty($batch->date_start)
                    : ! empty($wp->date_start);
                $dateFinishSet = $batch
                    ? ! empty($batch->date_finish)
                    : ! empty($wp->date_finish);

                $rows[$lineId][$key] = [
                    'wo_process_id' => (int) $wp->id,
                    'batch_id' => $wp->batch_id ? (int) $wp->batch_id : null,
                    'route_number' => $batch?->route_number,
                    'locked' => $dateStartSet,
                    'finished' => $dateStartSet && $dateFinishSet,
                ];
            }
        }

        return $rows;
    }

    private function bushingGroupsForWorkorder(Workorder $workorder)
    {
        return $this->bushingGroupsForManual((int) $workorder->unit->manual_id, $workorder);
    }

    private function bushingGroupIpl(Component $component): string
    {
        $groupIpl = trim((string) $component->bush_ipl_num);

        return $groupIpl !== ''
            ? $groupIpl
            : trim((string) $component->ipl_num);
    }

    private function bushingGroupsForManual(int $manualId, ?Workorder $workorder = null)
    {
        $manualIds = $workorder ? $workorder->usedManualIds() : [$manualId];
        $bushings = Component::whereIn('manual_id', $manualIds)
            ->bushingCandidates()
            ->get()
            ->sort(function (Component $left, Component $right): int {
                $iplCompare = StdProcess::compareIplValues(
                    (string) ($left->ipl_num ?? ''),
                    (string) ($right->ipl_num ?? '')
                );

                if ($iplCompare !== 0) {
                    return $iplCompare;
                }

                $groupCompare = StdProcess::compareIplValues(
                    (string) ($left->bush_ipl_num ?? ''),
                    (string) ($right->bush_ipl_num ?? '')
                );

                if ($groupCompare !== 0) {
                    return $groupCompare;
                }

                $partCompare = strnatcasecmp((string) $left->part_number, (string) $right->part_number);

                return $partCompare !== 0
                    ? $partCompare
                    : ((int) $left->id) <=> ((int) $right->id);
            })
            ->values();

        if ($workorder) {
            $bushings = app(WorkorderPartScopeResolver::class)
                ->filterTdrComponents($bushings, $workorder);
            $allowed = app(\App\Services\WorkorderBushingSelection::class)->families($workorder)->flatten(1)->pluck('id');
            $bushings = $bushings->whereIn('id', $allowed);
        }

        return BushingPrlGrouping::groups($bushings)
            ->mapWithKeys(fn ($family, string $key): array => [str_starts_with($key, 'part-group|')
                || count($manualIds) > 1 ? $key : $this->bushingGroupIpl($family->first()) => $family])
            ->sort(function ($leftGroup, $rightGroup): int {
                $left = $leftGroup->first();
                $right = $rightGroup->first();

                return StdProcess::compareIplValues(
                    (string) ($left?->ipl_num ?? ''),
                    (string) ($right?->ipl_num ?? '')
                );
            });
    }

    /**
     * A bushing group may be split between the original and one or more
     * oversizes, but the ordered quantity may not exceed the original
     * bushing quantity required by the assembly.
     *
     * @param  array<string, array<string, mixed>>  $groupBushingsData
     */
    private function validateBushingReplacementCodes(array $groups): void
    {
        $validCodes = \App\Models\Code::whereNotNull('code')->where('code', '!=', '')->pluck('id')->all();
        foreach ($groups as $key => $group) {
            if (!is_array($group)) continue;
            $selected = [];
            if (isset($group['items'])) {
                foreach ($group['items'] as $id => $item) {
                    if (!empty($item['selected'])) $selected[$id] = $item['codes_id'] ?? null;
                }
            } else {
                foreach ($group['components'] ?? [] as $id) $selected[$id] = $group['codes'][$id] ?? null;
            }
            foreach ($selected as $id => $code) {
                if (!$code || !in_array((int) $code, $validCodes)) {
                    $ipl = Component::whereKey($id)->value('ipl_num') ?: $id;
                    throw ValidationException::withMessages(['group_bushings' => 'Select a replacement code for bushing '.$ipl.' before saving.']);
                }
            }
        }
    }

    private function validateBushingGroupOrderQuantities(array $groupBushingsData): void
    {
        $orderedRows = collect($groupBushingsData)
            ->flatMap(function ($groupData) {
                if (! is_array($groupData) || ! is_array($groupData['items'] ?? null)) {
                    return [];
                }

                return collect($groupData['items'])
                    ->filter(fn ($item): bool => is_array($item)
                        && ! empty($item['selected'])
                        && empty($item['do_not_order']))
                    ->map(fn (array $item, $componentId): array => [
                        'component_id' => (int) $componentId,
                        'qty' => max(1, (int) ($item['qty'] ?? 1)),
                    ]);
            })
            ->filter(fn (array $row): bool => $row['component_id'] > 0)
            ->values();

        if ($orderedRows->isEmpty()) {
            return;
        }

        $components = Component::query()
            ->whereKey($orderedRows->pluck('component_id')->unique()->all())
            ->bushingCandidates()
            ->get(['id', 'manual_id', 'ipl_num', 'bush_ipl_num', 'units_assy'])
            ->keyBy('id');

        $keys = app(\App\Services\PartVariantGrouping::class)->explicitKeys($components->pluck('manual_id')->all(), 'bushing');
        $orderedGroups = $orderedRows
            ->filter(fn (array $row): bool => $components->has($row['component_id']))
            ->groupBy(function (array $row) use ($components, $keys): string {
                $component = $components->get($row['component_id']);

                return BushingPrlGrouping::groupKeyForComponent($component, $keys);
            });

        $manualIds = $components->pluck('manual_id')->map(fn ($id): int => (int) $id)->unique()->all();
        $groupComponents = BushingPrlGrouping::groups(Component::query()
            ->bushingCandidates()
            ->whereIn('manual_id', $manualIds)
            ->get(['id', 'manual_id', 'ipl_num', 'bush_ipl_num', 'units_assy']));

        foreach ($orderedGroups as $groupIdentity => $rows) {
            $members = $groupComponents->get($groupIdentity, collect());
            $initial = $members->first(fn (Component $component): bool =>
                trim((string) $component->ipl_num) === $this->bushingGroupIpl($component)
            );
            $maximumQty = BushingPrlGrouping::capacity($members);
            $orderedQty = (int) $rows->sum('qty');

            if ($orderedQty <= $maximumQty) {
                continue;
            }

            $groupIpl = $members->isNotEmpty()
                ? $this->bushingGroupIpl($initial ?? $members->first())
                : trim((string) strrchr($groupIdentity, '|'), '|');
            throw ValidationException::withMessages([
                'group_bushings' => __('Bushing group :group: total ordered QTY is :ordered. Maximum allowed QTY is :maximum.', [
                    'group' => $groupIpl !== '' ? $groupIpl : $groupIdentity,
                    'ordered' => $orderedQty,
                    'maximum' => $maximumQty,
                ]),
            ]);
        }
    }

    private function validateBushingComponentsInScope(Workorder $workorder, array $groupBushingsData): void
    {
        $componentIds = collect($groupBushingsData)
            ->flatMap(function ($group): array {
                if (! is_array($group['items'] ?? null)) {
                    return [];
                }

                return collect($group['items'])
                    ->filter(fn ($item): bool => filter_var($item['selected'] ?? false, FILTER_VALIDATE_BOOLEAN))
                    ->keys()
                    ->all();
            })
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique();

        $outside = $componentIds->first(fn (int $id): bool =>
            ! app(WorkorderPartScopeResolver::class)->allowsTdrComponent($workorder, $id)
        );
        $eligible = app(\App\Services\WorkorderBushingSelection::class)->families($workorder)->flatten(1)->pluck('id');
        if ($componentIds->diff($eligible)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'group_bushings' => __('A selected part is not a bushing or a member of a Bushing group.'),
            ]);
        }
        if ($outside !== null) {
            throw ValidationException::withMessages([
                'group_bushings' => __('A selected bushing is outside this workorder Work Scope.'),
            ]);
        }
        $selection = app(\App\Services\WorkorderBushingSelection::class)->snapshot($workorder);
        foreach (collect($selection['groups'])->flatMap(fn ($group) => $group['options']) as $option) {
            if ($componentIds->contains($option['id']) && $option['locked'] && !$option['selected']) {
                throw ValidationException::withMessages(['group_bushings' => $option['reason']]);
            }
        }
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        //
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View
     */
    public function create($id)
    {
        $current_wo = Workorder::findOrFail($id);
        $manual_id = $current_wo->unit->manual_id;
        $manualIds = $current_wo->usedManualIds();

        $bushings = $this->bushingGroupsForWorkorder($current_wo);

        // Get processes for each process type for this manual
        $machiningProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityNames(ProcessName::BUSHING_MACHINING_NAMES);
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $stressReliefProcesses = Process::whereHas('process_name', function ($query) {
                $query->whereIdentityNames(self::stressReliefProcessNames());
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $ndtProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityNames(self::bushingNdtProcessNames());
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $passivationProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Passivation');
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $cadProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Cad plate');
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $anodizingProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Anodizing');
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $xylanProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Xylan coating');
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        // Get all manuals for dropdown
        $manuals = Manual::all();

        $bushingProcessComments = \App\Models\ManualProcess::whereIn('manual_id', $manualIds)
            ->pluck('process_comment', 'processes_id');

        return view('admin.wo_bushings.create', compact(
            'bushingProcessComments',
            'current_wo',
            'bushings',
            'machiningProcesses',
            'stressReliefProcesses',
            'ndtProcesses',
            'passivationProcesses',
            'cadProcesses',
            'anodizingProcesses',
            'xylanProcesses',
            'manuals'
        ));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $request->validate([
            'workorder_id' => 'required|exists:workorders,id',
            'group_bushings' => 'array',
            'group_bushings.*.items.*.selected' => 'nullable|boolean',
            'group_bushings.*.items.*.qty' => 'nullable|integer|min:1',
            'group_bushings.*.items.*.do_not_order' => 'nullable|boolean',
            'group_bushings.*.items.*.codes_id' => 'nullable|integer|exists:codes,id',
            'group_bushings.*.codes.*' => 'nullable|integer|exists:codes,id',
        ]);

        $workorderId = $request->workorder_id;
        $groupBushingsData = $request->group_bushings ?? [];
        $workorder = Workorder::findOrFail($workorderId);
        $this->validateBushingReplacementCodes($groupBushingsData);
        $this->validateBushingComponentsInScope($workorder, $groupBushingsData);
        $this->validateBushingGroupOrderQuantities($groupBushingsData);

        // Check if WoBushing already exists for this workorder
        $existingWoBushing = WoBushing::where('workorder_id', $workorderId)->first();
        $isAjax = $request->ajax();

        if ($existingWoBushing) {
            if ($request->filled('draft_token')) {
                return $this->update($request, $existingWoBushing->id);
            }
            $snapshot = $this->bushingSnapshot($existingWoBushing);
            $this->logBushingSaveResult(
                $workorder,
                'create',
                'Bushing data create rejected',
                $snapshot,
                $snapshot,
                [],
                'rejected',
                'Create rejected: bushing data already exists for this Work Order.'
            );

            if ($isAjax) {
                return response()->json(['success' => false, 'message' => __('Bushings data already exists for this Work Order. Please use Edit to modify.')]);
            }
            return redirect()->route('wo_bushings.show', $workorderId)
                ->with('warning', 'Bushings data already exists for this Work Order. Please use Edit to modify.');
        }

        $bushDataArray = $this->woBushingSync->buildBushDataArrayFromGroups($groupBushingsData);
        $payloadSummary = $this->payloadBushingSummary($bushDataArray);

        if (empty($bushDataArray)) {
            $this->logBushingSaveResult(
                $workorder,
                'create',
                'Bushing data create rejected',
                null,
                $this->bushingSnapshot(null),
                $payloadSummary,
                'rejected',
                'Create rejected: no selected bushing components were received.'
            );

            if ($isAjax ?? $request->ajax()) {
                return response()->json(['success' => false, 'message' => __('Please select at least one component before submitting.')]);
            }
            return redirect()->back()
                ->with('error', 'Please select at least one component before submitting.')
                ->withInput();
        }

        try {
            $woBushing = DB::transaction(function () use ($workorderId, $groupBushingsData) {
                $woBushing = WoBushing::create([
                    'workorder_id' => $workorderId,
                ]);

                $this->woBushingSync->syncFromGroupBushings($woBushing, $groupBushingsData);

                return $woBushing;
            });
            $woBushing->refresh();
            $after = $this->bushingSnapshot($woBushing);
            $this->logBushingSaveResult(
                $workorder,
                'created',
                'Bushing data created',
                null,
                $after,
                $payloadSummary
            );
        } catch (Throwable $e) {
            $this->logBushingSaveResult(
                $workorder,
                'create',
                'Bushing data create failed',
                null,
                $this->bushingSnapshot(null),
                $payloadSummary,
                'failed',
                'Create failed: ' . $e->getMessage()
            );

            throw $e;
        }

        if ($isAjax ?? $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => __('Bushing data saved (:rows rows, :processes process rows).', [
                    'rows' => $after['line_count'] ?? 0,
                    'processes' => $after['process_count'] ?? 0,
                ]),
                'line_count' => $after['line_count'] ?? 0,
                'process_count' => $after['process_count'] ?? 0,
            ]);
        }
        return redirect()->route('wo_bushings.show', $workorderId)
            ->with('success', 'Bushings data created successfully!');
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        $current_wo = Workorder::findOrFail($id);
        $manual_id = $current_wo->unit->manual_id;
        $manualIds = $current_wo->usedManualIds();

        $bushings = $this->bushingGroupsForWorkorder($current_wo);

        // Get processes for each process type for this manual
        $machiningProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityNames(ProcessName::BUSHING_MACHINING_NAMES);
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $stressReliefProcesses = Process::whereHas('process_name', function ($query) {
                $query->whereIdentityNames(self::stressReliefProcessNames());
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $ndtProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityNames(self::bushingNdtProcessNames());
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $passivationProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Passivation');
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $cadProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Cad plate');
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $anodizingProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Anodizing');
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $xylanProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Xylan coating');
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $woBushing = WoBushing::where('workorder_id', $current_wo->id)->with('lines')->first();
        $linesExist = $woBushing && $woBushing->lines->isNotEmpty();
        $bushData = $linesExist ? $this->woBushingSync->resolveBushDataForViews($woBushing) : [];
        $processAssignments = $this->buildProcessAssignments($woBushing);
        $hasBushingSpecProcessBatches = $this->hasBushingSpecProcessBatches($woBushing);

        // Get all vendors
        $vendors = Vendor::all();

        $bushingProcessComments = \App\Models\ManualProcess::whereIn('manual_id', $manualIds)
            ->pluck('process_comment', 'processes_id');

        return view('admin.wo_bushings.show', compact(
            'bushingProcessComments',
            'current_wo',
            'bushings',
            'machiningProcesses',
            'stressReliefProcesses',
            'ndtProcesses',
            'passivationProcesses',
            'cadProcesses',
            'anodizingProcesses',
            'xylanProcesses',
            'woBushing',
            'bushData',
            'linesExist',
            'processAssignments',
            'hasBushingSpecProcessBatches',
            'vendors'
        ));
    }

    /**
     * Return partial HTML for Bushing Processes tab (embedded in TDR show).
     *
     * @param int $workorder_id
     * @return \Illuminate\Contracts\View\View
     */
    public function partial($workorder_id)
    {
        $current_wo = Workorder::findOrFail($workorder_id);
        $manual_id = $current_wo->unit->manual_id;
        $manualIds = $current_wo->usedManualIds();
        $bushingProcessNameIdsByField = $this->bushingProcessNameIdsByField();

        $bushings = $this->bushingGroupsForWorkorder($current_wo);

        $machiningProcesses = Process::whereHas('process_name', fn($q) => $q->whereIdentityNames(ProcessName::BUSHING_MACHINING_NAMES))
            ->whereHas('manuals', fn($q) => $q->whereIn('manual_id', $manualIds))
            ->with('process_name')->get();

        $stressReliefProcesses = Process::whereHas('process_name', fn($q) => $q->whereIdentityNames(self::stressReliefProcessNames()))
            ->whereHas('manuals', fn($q) => $q->whereIn('manual_id', $manualIds))
            ->with('process_name')->get();

        $ndtProcesses = Process::whereHas('process_name', fn($q) => $q->whereIdentityNames(self::bushingNdtProcessNames()))
            ->whereHas('manuals', fn($q) => $q->whereIn('manual_id', $manualIds))
            ->with('process_name')->get();

        $passivationProcesses = Process::whereHas('process_name', fn($q) => $q->whereIdentityName('Passivation'))
            ->whereHas('manuals', fn($q) => $q->whereIn('manual_id', $manualIds))
            ->with('process_name')->get();

        $cadProcesses = Process::whereHas('process_name', fn($q) => $q->whereIdentityName('Cad plate'))
            ->whereHas('manuals', fn($q) => $q->whereIn('manual_id', $manualIds))
            ->with('process_name')->get();

        $anodizingProcesses = Process::whereHas('process_name', fn($q) => $q->whereIdentityName('Anodizing'))
            ->whereHas('manuals', fn($q) => $q->whereIn('manual_id', $manualIds))
            ->with('process_name')->get();

        $xylanProcesses = Process::whereHas('process_name', fn($q) => $q->whereIdentityName('Xylan coating'))
            ->whereHas('manuals', fn($q) => $q->whereIn('manual_id', $manualIds))
            ->with('process_name')->get();

        $woBushing = WoBushing::where('workorder_id', $current_wo->id)->with('lines')->first();
        $linesExist = $woBushing && $woBushing->lines->isNotEmpty();
        $bushData = $linesExist ? $this->woBushingSync->resolveBushDataForViews($woBushing) : [];
        $processAssignments = $this->buildProcessAssignments($woBushing);
        $hasBushingSpecProcessBatches = $this->hasBushingSpecProcessBatches($woBushing);

        $vendors = Vendor::all();
        $manuals = Manual::all();

        $returnTo = route('tdrs.show', ['id' => $current_wo->id]);

        $bushingProcessComments = \App\Models\ManualProcess::whereIn('manual_id', $manualIds)
            ->pluck('process_comment', 'processes_id');

        return view('admin.wo_bushings.partial', compact(
            'bushingProcessComments',
            'current_wo',
            'bushings',
            'returnTo',
            'manuals',
            'machiningProcesses',
            'stressReliefProcesses',
            'ndtProcesses',
            'passivationProcesses',
            'cadProcesses',
            'anodizingProcesses',
            'xylanProcesses',
            'woBushing',
            'bushData',
            'linesExist',
            'processAssignments',
            'hasBushingSpecProcessBatches',
            'bushingProcessNameIdsByField',
            'vendors'
        ));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        $woBushing = WoBushing::findOrFail($id);
        $current_wo = $woBushing->workorder;
        $manual_id = $current_wo->unit->manual_id;
        $manualIds = $current_wo->usedManualIds();

        $bushingProcessNameIdsByField = $this->bushingProcessNameIdsByField();

        $bushings = $this->bushingGroupsForWorkorder($current_wo);

        // Get processes for each process type for this manual
        $machiningProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityNames(ProcessName::BUSHING_MACHINING_NAMES);
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $stressReliefProcesses = Process::whereHas('process_name', function ($query) {
                $query->whereIdentityNames(self::stressReliefProcessNames());
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $ndtProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityNames(self::bushingNdtProcessNames());
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $passivationProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Passivation');
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $cadProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Cad plate');
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $anodizingProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Anodizing');
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $xylanProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Xylan coating');
            })
            ->whereHas('manuals', function($query) use ($manualIds) {
                $query->whereIn('manual_id', $manualIds);
            })
            ->with('process_name')
            ->get();

        $woBushing->load('lines');
        $linesExist = $woBushing->lines->isNotEmpty();
        $bushData = $this->woBushingSync->resolveBushDataForViews($woBushing);
        $editState = $this->woBushingSync->editState($woBushing);
        $retainedManualLines = $editState['lines']->whereIn('id', $editState['retained']);
        $historyLines = $editState['lines']->whereIn('id', $editState['protected']);
        $appendSourcesByLine = collect();
        if (request()->user()?->isSystemAdmin()) {
            $routes = app(BushingRouteBatches::class);
            $appendSourcesByLine = $historyLines->whereNotIn('id', $editState['retained'])
                ->mapWithKeys(fn (WoBushingLine $line) => [$line->id => $routes->supplementSources($line)]);
        }
        $draftToken = $editState['token'];
        $bushData = array_values(array_filter($bushData,
            fn ($row) => !in_array($row['line_id'] ?? 0, $editState['protected'])));

        $bushingProcessComments = \App\Models\ManualProcess::whereIn('manual_id', $manualIds)
            ->pluck('process_comment', 'processes_id');

        return view('admin.wo_bushings.edit', compact(
            'historyLines', 'draftToken', 'retainedManualLines', 'appendSourcesByLine',
            'bushingProcessComments',
            'current_wo',
            'woBushing',
            'bushings',
            'machiningProcesses',
            'stressReliefProcesses',
            'ndtProcesses',
            'passivationProcesses',
            'cadProcesses',
            'anodizingProcesses',
            'xylanProcesses',
            'bushData',
            'linesExist',
            'bushingProcessNameIdsByField'
        ));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        $request->validate([
            'draft_token' => 'nullable|string|size:64',
            'group_bushings' => 'array',
            'group_bushings.*.items.*.selected' => 'nullable|boolean',
            'group_bushings.*.items.*.qty' => 'nullable|integer|min:1',
            'group_bushings.*.items.*.do_not_order' => 'nullable|boolean',
            'group_bushings.*.items.*.codes_id' => 'nullable|integer|exists:codes,id',
            'group_bushings.*.codes.*' => 'nullable|integer|exists:codes,id',
        ]);

        $woBushing = WoBushing::findOrFail($id);
        $workorder = $woBushing->workorder ?: Workorder::findOrFail($woBushing->workorder_id);
        $groupBushingsData = $request->group_bushings ?? [];
        $this->validateBushingReplacementCodes($groupBushingsData);
        $this->validateBushingComponentsInScope($workorder, $groupBushingsData);
        $draftToken = $request->input('draft_token');
        if ($draftToken === null && $this->woBushingSync->editState($woBushing)['protected']) {
            throw ValidationException::withMessages(['group_bushings' => __('Reopen the bushing list. Historical rows cannot be edited.')]);
        }
        $before = $this->bushingSnapshot($woBushing);

        if (empty($groupBushingsData)) {
            $this->logBushingSaveResult(
                $workorder,
                'update',
                'Bushing data update rejected',
                $before,
                $before,
                [],
                'rejected',
                'Update rejected: no bushing groups were received.'
            );

            if ($request->ajax()) {
                return response()->json(['success' => false, 'message' => __('Please select at least one group before submitting.')]);
            }
            return redirect()->back()
                ->with('error', 'Please select at least one group before submitting.')
                ->withInput();
        }

        $bushDataArray = $this->woBushingSync->buildBushDataArrayFromGroups($groupBushingsData);
        $payloadSummary = $this->payloadBushingSummary($bushDataArray);

        if (empty($bushDataArray) && $draftToken === null) {
            $this->logBushingSaveResult(
                $workorder,
                'update',
                'Bushing data update rejected',
                $before,
                $before,
                $payloadSummary,
                'rejected',
                'Update rejected: no selected bushing components were received.'
            );

            if ($request->ajax()) {
                return response()->json(['success' => false, 'message' => __('Please select at least one component in the selected groups.')]);
            }
            return redirect()->back()
                ->with('error', 'Please select at least one component in the selected groups.')
                ->withInput();
        }

        try {
            $this->woBushingSync->syncFromGroupBushings($woBushing, $groupBushingsData, $draftToken,
                function ($historyLines) use ($groupBushingsData, $draftToken) {
                    $combined = $groupBushingsData;
                    if ($draftToken !== null) {
                        foreach ($combined as &$group) {
                            foreach ($group['items'] ?? [] as $componentId => $item) {
                                $group['items'][$componentId]['do_not_order'] = false;
                            }
                        }
                        unset($group);
                        foreach ($historyLines as $line) {
                            $combined[] = ['items' => [$line->component_id => ['selected' => 1, 'qty' => $line->qty]]];
                        }
                    }
                    $this->validateBushingGroupOrderQuantities($combined);
                });
            $woBushing->refresh();
            $after = $this->bushingSnapshot($woBushing);
            $this->logBushingSaveResult(
                $workorder,
                'updated',
                'Bushing data updated',
                $before,
                $after,
                $payloadSummary
            );
        } catch (Throwable $e) {
            $this->logBushingSaveResult(
                $workorder,
                'update',
                'Bushing data update failed',
                $before,
                $before,
                $payloadSummary,
                'failed',
                'Update failed: ' . $e->getMessage()
            );

            throw $e;
        }

        if ($request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => __('Bushing data saved (:rows rows, :processes process rows).', [
                    'rows' => $after['line_count'] ?? 0,
                    'processes' => $after['process_count'] ?? 0,
                ]),
                'line_count' => $after['line_count'] ?? 0,
                'process_count' => $after['process_count'] ?? 0,
            ]);
        }
        return redirect()->route('wo_bushings.show', $woBushing->workorder_id)
            ->with('success', 'Bushings data updated successfully!');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        //
    }

    /**
     * Display form for specific process name.
     *
     * @param  int  $id
     * @param  int  $processNameId
     * @return \Illuminate\Contracts\View\View
     */
    public function processesForm($id, $processNameId, Request $request)
    {
        $woBushing = WoBushing::findOrFail($id);
        $current_wo = Workorder::findOrFail($woBushing->workorder_id);
        $processName = ProcessName::findOrFail($processNameId);

        if (!ProcessName::canPrintProcessForm($processName)) {
            return redirect()->back()->with('error', __('There is no form for this process.'));
        }

        $vendorId = $request->input('vendor_id');
        $selectedVendor = null;
        if ($vendorId) {
            $selectedVendor = Vendor::find($vendorId);
        }

        $manual_id = $current_wo->unit->manual_id;
        $manualIds = $current_wo->usedManualIds();
        $components = Component::whereIn('manual_id', $manualIds)->get();
        $manualProcesses = \App\Models\ManualProcess::whereIn('manual_id', $manualIds)
            ->pluck('processes_id');

        $viewData = [
            'current_wo' => $current_wo,
            'components' => $components,
            'wo_bushing' => $woBushing,
            'manuals' => \App\Models\Manual::where('id', $manual_id)->get(),
            'manual_id' => $manual_id,
            'process_name' => $processName,
            'selectedVendor' => $selectedVendor,
            'machining_header_manual_libs' => ProcessName::isMachiningPrintedForm($processName)
                ? Manual::orderedLibValuesForManualIds(Manual::manualIdsForWorkorder((int) $current_wo->id))
                : [],
        ];

        $bushData = $this->woBushingSync->resolveBushDataForViews($woBushing);
        $processKey = $this->resolveProcessKey($processName->identityName(), $processName->process_sheet_name);
        $batchLabelsByProcess = $this->batchLabelsByProcessForWorkorder((int) $current_wo->id);
        $batchMetaByComponentAndProcess = [];
        $lineComponentIds = $woBushing->lines()
            ->pluck('component_id', 'id')
            ->mapWithKeys(fn ($componentId, $lineId) => [(int) $lineId => (int) $componentId])
            ->all();

        foreach ($this->buildProcessAssignments($woBushing) as $lineId => $assignments) {
            $componentId = $lineComponentIds[(int) $lineId] ?? 0;
            if ($componentId <= 0 || ! is_array($assignments)) {
                continue;
            }

            foreach ($assignments as $assignmentKey => $assignment) {
                $batchId = (int) ($assignment['batch_id'] ?? 0);
                if ($batchId <= 0) {
                    continue;
                }

                $batchMetaByComponentAndProcess[$componentId][$assignmentKey] = [
                    'batch_id' => $batchId,
                    'batch_label' => $batchLabelsByProcess[$assignmentKey][$batchId] ?? 'B?',
                ];
            }
        }

        $rawBatchIds = $request->input('bushing_batch_ids', []);
        $filterBushingBatchIds = array_values(array_unique(array_filter(array_map(
            'intval',
            is_array($rawBatchIds) ? $rawBatchIds : [$rawBatchIds]
        ))));
        $filterBushingBatchIds = array_slice($filterBushingBatchIds, 0, 1);
        $allowedBatchIds = array_flip($filterBushingBatchIds);

        $filterBushingComponentIds = null;
        if ($request->has('bushing_component_ids')) {
            $raw = $request->input('bushing_component_ids', []);
            $filterBushingComponentIds = array_values(array_unique(array_filter(array_map('intval', is_array($raw) ? $raw : [$raw]))));
        }

        $selectedBatchLabels = [];
        foreach ($filterBushingBatchIds as $batchId) {
            $label = $batchLabelsByProcess[$processKey][$batchId] ?? null;
            if ($label) {
                $selectedBatchLabels[] = $label;
            }
        }
        $viewData['formHeaderRepairOrder'] = implode(', ', array_values(array_unique($selectedBatchLabels)));

        $applyBushingBatchFilter = function (array $rows) use (
            $processKey,
            $batchMetaByComponentAndProcess,
            $allowedBatchIds,
            $filterBushingComponentIds
        ) {
            $allowedComponentIds = $filterBushingComponentIds === null
                ? null
                : array_flip($filterBushingComponentIds);

            $filtered = [];
            foreach ($rows as $row) {
                $c = $row['component'] ?? null;
                if (! $c) {
                    continue;
                }

                if ($allowedComponentIds !== null && ! isset($allowedComponentIds[(int) $c->id])) {
                    continue;
                }

                $batchMeta = $batchMetaByComponentAndProcess[(int) $c->id][$processKey] ?? null;
                if (! $batchMeta) {
                    continue;
                }

                if (! isset($allowedBatchIds[(int) $batchMeta['batch_id']])) {
                    continue;
                }

                $row['batch_id'] = (int) $batchMeta['batch_id'];
                $row['batch_label'] = $batchMeta['batch_label'];
                $filtered[] = $row;
            }

            return array_values($filtered);
        };

        if ($processName->process_sheet_name == 'NDT') {
            $processNames = ProcessName::whereIdentityNames([
                'NDT-1',
                'NDT-4',
                'Eddy Current Test',
                'BNI'
            ])->where('print_form', true)->pluck('id', 'identity_name');

            $ndt_ids = [
                'ndt1_name_id' => $processNames['NDT-1'] ?? null,
                'ndt4_name_id' => $processNames['NDT-4'] ?? null,
                'ndt6_name_id' => $processNames['Eddy Current Test'] ?? null,
                'ndt5_name_id' => $processNames['BNI'] ?? null
            ];

            $getNdtNumber = function($processName) {
                if (strpos($processName->identityName(), 'NDT-') === 0) {
                    return substr($processName->identityName(), 4);
                } elseif ($processName->identityName() === 'Eddy Current Test') {
                    return '6';
                } elseif ($processName->identityName() === 'BNI') {
                    return '5';
                }
                return substr($processName->identityName(), -1);
            };

            $tableData = [];
            $componentNdtMap = [];

            if ($bushData && is_array($bushData)) {
                foreach ($bushData as $bushItem) {
                    if (isset($bushItem['bushing']) && isset($bushItem['processes']['ndt']) && !empty($bushItem['processes']['ndt'])) {
                        $component = Component::find($bushItem['bushing']);
                        if ($component) {
                            $componentId = $component->id;

                            if (!isset($componentNdtMap[$componentId])) {
                                $componentNdtMap[$componentId] = [
                                    'component' => $component,
                                    'qty' => $bushItem['qty'] ?? 1,
                                    'ndt_numbers' => [],
                                    'processes' => []
                                ];
                            }

                            $ndtProcessIds = is_array($bushItem['processes']['ndt'])
                                ? $bushItem['processes']['ndt']
                                : [$bushItem['processes']['ndt']];

                            foreach ($ndtProcessIds as $ndtProcessId) {
                                $process = Process::find($ndtProcessId);
                                if ($process) {
                                    $specificProcessName = ProcessName::find($process->process_names_id);
                                    if ($specificProcessName) {
                                        $ndtNumber = $getNdtNumber($specificProcessName);
                                        if (!in_array($ndtNumber, $componentNdtMap[$componentId]['ndt_numbers'])) {
                                            $componentNdtMap[$componentId]['ndt_numbers'][] = $ndtNumber;
                                        }
                                        $componentNdtMap[$componentId]['processes'][$process->id] = $process;
                                    }
                                }
                            }
                        }
                    }
                }
            }

            foreach ($componentNdtMap as $componentData) {
                if (empty($componentData['ndt_numbers'])) {
                    continue;
                }

                $ndtNumbers = $componentData['ndt_numbers'];
                usort($ndtNumbers, function($a, $b) {
                    return (int)$a <=> (int)$b;
                });

                $combinedNdtNumber = implode(' / ', $ndtNumbers);

                $firstProcess = collect($componentData['processes'])->first();

                $tableData[] = [
                    'component' => $componentData['component'],
                    'wo_bushing' => $woBushing,
                    'qty' => $componentData['qty'],
                    'combined_ndt_number' => $combinedNdtNumber,
                    'ndt_selected_processes' => array_values($componentData['processes']),
                    'process' => $firstProcess,
                    'process_name' => $firstProcess ? ProcessName::find($firstProcess->process_names_id) : null
                ];
            }

            $tableData = $applyBushingBatchFilter($tableData);
            // Print only specifications saved on the bushings actually included
            // in this batch/component selection, not the manual's whole catalog.
            $ndt_processes = collect($tableData)->flatMap(fn ($row) => $row['ndt_selected_processes'])
                ->unique('id')->values();
            $multipleSpecs = $ndt_processes->groupBy('process_names_id')
                ->filter(fn ($specs) => $specs->count() > 1)->keys()->all();
            foreach ($tableData as &$row) {
                // Keep the standard NDT method number; disambiguate different
                // specifications of that method beside the affected part.
                $row['ndt_specification_text'] = collect($row['ndt_selected_processes'])
                    ->filter(fn ($spec) => in_array($spec->process_names_id, $multipleSpecs))
                    ->map(fn ($spec) => $getNdtNumber($spec->process_name).': '.$spec->process)
                    ->implode("\n");
            }
            unset($row);

            return view('admin.wo_bushings.processesForm', array_merge($viewData, [
                'ndt_processes' => $ndt_processes,
                'ndt_use_selected_specifications' => true,
                'table_data' => $tableData
            ], $ndt_ids));
        }

        $process_components = Process::whereIn('id', $manualProcesses)
            ->where('process_names_id', $processNameId)
            ->get();

        $tableData = [];
        if ($bushData) {
            foreach ($bushData as $bushItem) {
                if (isset($bushItem['bushing']) && isset($bushItem['processes'])) {
                    $component = Component::find($bushItem['bushing']);
                    if ($component) {
                        $processes = $bushItem['processes'];
                        $processId = null;

                        switch ($processName->identityName()) {
                            case 'Machining':
                            case 'Machining (AT)':
                                $processId = data_get($processes, 'machining');
                                break;
                            case 'Bake (Stress relief)':
                            case 'Stress Relief':
                                $processId = data_get($processes, 'stress_relief');
                                break;
                            case 'Passivation':
                                $processId = data_get($processes, 'passivation');
                                break;
                            case 'Cad plate':
                                $processId = data_get($processes, 'cad');
                                break;
                            case 'Anodizing':
                                $processId = data_get($processes, 'anodizing');
                                break;
                            case 'Xylan coating':
                                $processId = data_get($processes, 'xylan');
                                break;
                        }

                        if ($processId) {
                            $process = Process::find($processId);
                            if ($process) {
                                $specificProcessName = ProcessName::find($process->process_names_id);
                                $tableData[] = [
                                    'process_name' => $specificProcessName,
                                    'process' => $process,
                                    'component' => $component,
                                    'wo_bushing' => $woBushing,
                                    'qty' => $bushItem['qty'] ?? 1
                                ];
                            }
                        }
                    }
                }
            }
        }

        $tableData = $applyBushingBatchFilter($tableData);

        return view('admin.wo_bushings.processesForm', array_merge($viewData, [
            'process_components' => $process_components,
            'table_data' => $tableData
        ]));
    }

    /**
     * Display special process form for bushings grouped by processes.
     *
     * @param  int  $id
     * @return \Illuminate\Contracts\View\View
     */
    public function specProcessForm($id)
    {
        $woBushing = WoBushing::findOrFail($id);
        $current_wo = Workorder::findOrFail($woBushing->workorder_id);

        $manual_id = $current_wo->unit->manual_id;
        $components = Component::where('manual_id', $manual_id)->get();
        $manuals = \App\Models\Manual::where('id', $manual_id)->get();

        $processGroups = $this->buildBushingSpecProcessGroups($current_wo);

        $spPageOffset = $this->countTdrSpecProcessPages($current_wo);
        $bushingPageCount = max(1, (int) ceil(max(1, count($processGroups)) / 6));
        $combinedSpecPageTotal = $spPageOffset + $bushingPageCount;

        $processNames = ProcessName::whereIdentityNames([
            'Machining',
            'Bake (Stress relief)',
            'NDT-1',
            'NDT-4',
            'Eddy Current Test',
            'BNI',
            'Passivation',
            'Cad plate',
            'Anodizing',
            'Xylan coating'
        ])->get();

        return view('admin.wo_bushings.specProcessForm', compact(
            'current_wo',
            'woBushing',
            'components',
            'manuals',
            'manual_id',
            'processGroups',
            'processNames',
            'spPageOffset',
            'combinedSpecPageTotal'
        ));
    }

    /**
     * Get bushings from another manual via AJAX
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function getBushingsFromManual(Request $request)
    {
        $request->validate([
            'manual_id' => 'required|exists:manuals,id',
            'current_manual_id' => 'required|exists:manuals,id',
        ]);

        $manual_id = $request->manual_id;
        $current_manual_id = $request->current_manual_id;

        $bushings = $this->bushingGroupsForManual((int) $manual_id);

        // Get processes for each process type for the current manual (not the selected one)
        $machiningProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityNames(ProcessName::BUSHING_MACHINING_NAMES);
            })
            ->whereHas('manuals', function($query) use ($current_manual_id) {
                $query->where('manual_id', $current_manual_id);
            })
            ->with('process_name')
            ->get();

        $stressReliefProcesses = Process::whereHas('process_name', function ($query) {
                $query->whereIdentityNames(self::stressReliefProcessNames());
            })
            ->whereHas('manuals', function($query) use ($current_manual_id) {
                $query->where('manual_id', $current_manual_id);
            })
            ->with('process_name')
            ->get();

        $ndtProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityNames(self::bushingNdtProcessNames());
            })
            ->whereHas('manuals', function($query) use ($current_manual_id) {
                $query->where('manual_id', $current_manual_id);
            })
            ->with('process_name')
            ->get();

        $passivationProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Passivation');
            })
            ->whereHas('manuals', function($query) use ($current_manual_id) {
                $query->where('manual_id', $current_manual_id);
            })
            ->with('process_name')
            ->get();

        $cadProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Cad plate');
            })
            ->whereHas('manuals', function($query) use ($current_manual_id) {
                $query->where('manual_id', $current_manual_id);
            })
            ->with('process_name')
            ->get();

        $anodizingProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Anodizing');
            })
            ->whereHas('manuals', function($query) use ($current_manual_id) {
                $query->where('manual_id', $current_manual_id);
            })
            ->with('process_name')
            ->get();

        $xylanProcesses = Process::whereHas('process_name', function($query) {
                $query->whereIdentityName('Xylan coating');
            })
            ->whereHas('manuals', function($query) use ($current_manual_id) {
                $query->where('manual_id', $current_manual_id);
            })
            ->with('process_name')
            ->get();

        // Format data for response
        $formattedBushings = [];
        foreach ($bushings as $bushIplNum => $bushingGroup) {
            $groupData = [
                'bush_ipl_num' => $bushIplNum ?: 'no_ipl',
                'components' => []
            ];
            foreach ($bushingGroup as $bushing) {
                $groupData['components'][] = [
                    'id' => $bushing->id,
                    'ipl_num' => $bushing->ipl_num,
                    'part_number' => $bushing->part_number,
                ];
            }
            $formattedBushings[] = $groupData;
        }

        return response()->json([
            'success' => true,
            'bushings' => $formattedBushings,
            'processes' => [
                'machining' => $machiningProcesses->map(function($p) {
                    return ['id' => $p->id, 'process' => $p->process];
                }),
                'stress_relief' => $stressReliefProcesses->map(function($p) {
                    return ['id' => $p->id, 'process' => $p->process];
                }),
                'ndt' => $ndtProcesses->map(function($p) {
                    return ['id' => $p->id, 'name' => $p->process_name->name];
                }),
                'passivation' => $passivationProcesses->map(function($p) {
                    return ['id' => $p->id, 'process' => $p->process];
                }),
                'cad' => $cadProcesses->map(function($p) {
                    return ['id' => $p->id, 'process' => $p->process];
                }),
                'anodizing' => $anodizingProcesses->map(function($p) {
                    return ['id' => $p->id, 'process' => $p->process];
                }),
                'xylan' => $xylanProcesses->map(function($p) {
                    return ['id' => $p->id, 'process' => $p->process];
                }),
            ]
        ]);
    }

    public function splitBatch(Request $request, WoBushing $woBushing)
    {
        $data = $request->validate([
            'wo_bushing_process_ids' => ['required', 'array', 'min:1'],
            'wo_bushing_process_ids.*' => ['required', 'integer', 'distinct'],
        ]);
        $label = app(\App\Services\BushingRouteBatches::class)->split($woBushing, $data['wo_bushing_process_ids']);
        return response()->json(['success' => true, 'label' => $label]);
    }

    public function appendBatchProcess(Request $request, WoBushing $woBushing, BushingRouteBatches $routes)
    {
        abort_unless($request->user()?->isSystemAdmin(), 403);
        $data = $request->validate([
            'draft_token' => 'required|string|size:64',
            'line_id' => 'required|integer|min:1',
            'source_process_id' => 'required|integer|min:1',
            'process_id' => 'required|integer|min:1',
        ]);

        return DB::transaction(function () use ($request, $woBushing, $routes, $data) {
            WoBushing::whereKey($woBushing->id)->lockForUpdate()->firstOrFail();
            $lineIds = $woBushing->lines()->orderBy('id')->lockForUpdate()->pluck('id');
            WoBushingProcess::whereIn('wo_bushing_line_id', $lineIds)->orderBy('id')->lockForUpdate()->get();
            WoBushingBatch::where('workorder_id', $woBushing->workorder_id)->orderBy('id')->lockForUpdate()->get();

            $state = $this->woBushingSync->editState($woBushing);
            abort_unless(hash_equals($state['token'], $data['draft_token']), 422,
                __('Bushing data changed. Reopen the list before saving.'));
            $line = $state['lines']->find($data['line_id']);
            abort_unless($line && !in_array($line->id, $state['retained'], true), 422,
                __('Select a bushing from the current CMM.'));
            $source = $routes->supplementSources($line)->firstWhere('id', (int) $data['source_process_id']);
            abort_unless($source, 422, __('Select an existing batch with an assigned RO.'));

            $process = Process::with('process_name')->whereHas('manuals', fn ($query) =>
                $query->where('manual_id', $line->component->manual_id))->find($data['process_id']);
            $column = WoBushingProcessColumnKey::fromProcess($process);
            abort_unless($process && in_array((int) $process->process_names_id, $this->bushingProcessNameIdsByField()[$column] ?? [], true),
                422, __('Select a bushing process specification from the current CMM.'));
            abort_if($line->processes->contains(fn ($row) => WoBushingProcessColumnKey::fromProcess($row->process) === $column),
                422, __('This bushing already has an operation in that process column.'));

            $sourceBatch = $source->batch;
            $sourceColumn = $this->resolveBatchProcessKey($sourceBatch);
            $batch = WoBushingBatch::create([
                'workorder_id' => $woBushing->workorder_id,
                'process_id' => $process->id,
                'process_column_key' => $column,
                'route_number' => $sourceBatch->route_number,
                'route_label' => $routes->labels((int) $woBushing->workorder_id)[$sourceColumn][$sourceBatch->id] ?? $sourceBatch->route_label,
                'manual_partition' => $sourceBatch->manual_partition,
                'supplements_batch_id' => $sourceBatch->supplements_batch_id ?: $sourceBatch->id,
            ]);
            $operation = $line->processes()->create(['process_id' => $process->id, 'batch_id' => $batch->id, 'qty' => $source->qty]);
            activity()->performedOn($woBushing->workorder)->causedBy($request->user())
                ->withProperties([
                    'source' => 'wo_bushings', 'line_id' => $line->id, 'component_id' => $line->component_id,
                    'source_batch_id' => $sourceBatch->id, 'batch_id' => $batch->id,
                    'wo_bushing_process_id' => $operation->id, 'process_id' => $process->id, 'qty' => $operation->qty,
                ])->log('Process added to an existing bushing batch');

            return response()->json([
                'message' => __('Process added to the bushing batch.'),
                'process_name' => $process->process_name->name,
                'column' => $column,
                'draft_token' => $this->woBushingSync->editState($woBushing)['token'],
            ]);
        });
    }

    public function createBatch(Request $request, WoBushing $woBushing)
    {
        $data = $request->validate([
            'wo_bushing_process_ids' => ['required', 'array', 'min:1'],
            'wo_bushing_process_ids.*' => ['integer', 'exists:wo_bushing_processes,id'],
        ]);

        $ids = collect($data['wo_bushing_process_ids'])->map(fn ($v) => (int) $v)->unique()->values();
        $workorder = $woBushing->workorder ?: Workorder::findOrFail($woBushing->workorder_id);
        $before = $this->bushingSnapshot($woBushing);
        $payloadSummary = [
            'selected_process_ids' => $ids->all(),
            'selected_count' => $ids->count(),
        ];

        try {
            DB::transaction(function () use ($ids, $woBushing) {
                $rows = WoBushingProcess::query()
                    ->whereIn('id', $ids)
                    ->whereHas('line', fn ($q) => $q->where('wo_bushing_id', $woBushing->id))
                    ->with('process')
                    ->lockForUpdate()
                    ->get();

                if ($rows->count() !== $ids->count()) {
                    abort(422, 'Some selected rows are invalid.');
                }

                foreach ($rows as $row) {
                    abort_if($row->batch?->route_number || app(\App\Services\BushingRouteBatches::class)->hasHistory($row) || ($row->batch && app(\App\Services\BushingRouteBatches::class)->hasHistory($row->batch)), 422, 'Route batches are automatic; existing RO batches cannot be regrouped.');
                }

                $columnKeys = $rows->map(fn (WoBushingProcess $wp) => WoBushingProcessColumnKey::fromProcess($wp->process));
                if ($columnKeys->unique()->count() !== 1) {
                    abort(422, 'Batch must contain only one process column (header).');
                }
                $processColumnKey = $columnKeys->first();
                if ($processColumnKey === 'other') {
                    abort(422, 'Invalid process for selected rows.');
                }

                $unavailable = $rows->filter(function (WoBushingProcess $wp) {
                    if (empty($wp->batch_id)) {
                        return false;
                    }
                    $batch = $wp->batch()->first();
                    return ! empty($batch?->date_start);
                });
                if ($unavailable->isNotEmpty()) {
                    abort(422, 'Some selected rows are already sent and locked.');
                }

                $canonicalProcessId = (int) $rows->first()->process_id;

                $batch = WoBushingBatch::create([
                    'workorder_id' => $woBushing->workorder_id,
                    'process_id' => $canonicalProcessId,
                    'process_column_key' => $processColumnKey,
                ]);

                WoBushingProcess::query()
                    ->whereIn('id', $rows->pluck('id'))
                    ->update(['batch_id' => $batch->id]);

                WoBushingBatch::query()
                    ->where('workorder_id', $woBushing->workorder_id)
                    ->whereNull('date_start')
                    ->whereNull('repair_order')
                    ->whereNull('legacy_number')
                    ->whereNull('route_number')
                    ->whereDoesntHave('woBushingProcesses')
                    ->delete();
            });

            $woBushing->refresh();
            $after = $this->bushingSnapshot($woBushing);
            $this->logBushingSaveResult(
                $workorder,
                'batch_created',
                'Bushing batch created',
                $before,
                $after,
                $payloadSummary
            );
        } catch (Throwable $e) {
            $this->logBushingSaveResult(
                $workorder,
                'batch_create',
                'Bushing batch create failed',
                $before,
                $before,
                $payloadSummary,
                'failed',
                'Batch create failed: ' . $e->getMessage()
            );

            throw $e;
        }

        return response()->json(['success' => true]);
    }

    public function ungroupBatch(Request $request, WoBushing $woBushing)
    {
        $data = $request->validate([
            'wo_bushing_process_ids' => ['required', 'array', 'min:1'],
            'wo_bushing_process_ids.*' => ['integer', 'exists:wo_bushing_processes,id'],
        ]);

        $ids = collect($data['wo_bushing_process_ids'])->map(fn ($v) => (int) $v)->unique()->values();
        $workorder = $woBushing->workorder ?: Workorder::findOrFail($woBushing->workorder_id);
        $before = $this->bushingSnapshot($woBushing);
        $payloadSummary = [
            'selected_process_ids' => $ids->all(),
            'selected_count' => $ids->count(),
        ];

        try {
            DB::transaction(function () use ($ids, $woBushing) {
                $rows = WoBushingProcess::query()
                    ->whereIn('id', $ids)
                    ->whereHas('line', fn ($q) => $q->where('wo_bushing_id', $woBushing->id))
                    ->with('batch')
                    ->lockForUpdate()
                    ->get();

                if ($rows->count() !== $ids->count()) {
                    abort(422, 'Some selected rows are invalid.');
                }

                foreach ($rows as $row) {
                    abort_if($row->batch?->route_number || app(\App\Services\BushingRouteBatches::class)->hasHistory($row) || ($row->batch && app(\App\Services\BushingRouteBatches::class)->hasHistory($row->batch)), 422, 'Route batches are automatic; existing RO batches cannot be ungrouped.');
                }

                $batchIds = $rows->pluck('batch_id')->filter()->unique()->values();

                foreach ($rows as $wp) {
                    if (! $wp->batch_id) {
                        continue;
                    }
                    if (! empty($wp->batch?->date_start)) {
                        abort(422, 'Cannot ungroup sent rows.');
                    }
                    $wp->batch_id = null;
                    $wp->save();
                }

                if ($batchIds->isNotEmpty()) {
                    $stillUsed = WoBushingProcess::query()
                        ->whereIn('batch_id', $batchIds)
                        ->pluck('batch_id')
                        ->filter()
                        ->unique()
                        ->values();
                    $toDelete = $batchIds->diff($stillUsed);
                    if ($toDelete->isNotEmpty()) {
                        WoBushingBatch::query()->whereIn('id', $toDelete)->delete();
                    }
                }
            });

            $woBushing->refresh();
            $after = $this->bushingSnapshot($woBushing);
            $this->logBushingSaveResult(
                $workorder,
                'batch_ungrouped',
                'Bushing batch ungrouped',
                $before,
                $after,
                $payloadSummary
            );
        } catch (Throwable $e) {
            $this->logBushingSaveResult(
                $workorder,
                'batch_ungroup',
                'Bushing batch ungroup failed',
                $before,
                $before,
                $payloadSummary,
                'failed',
                'Batch ungroup failed: ' . $e->getMessage()
            );

            throw $e;
        }

        return response()->json(['success' => true]);
    }
}
