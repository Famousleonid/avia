<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Component;
use App\Models\EcRegisterEntry;
use App\Models\ProcessName;
use App\Models\GeneralTask;
use App\Models\MachiningWorkStep;
use App\Models\Main;
use App\Models\Manual;
use App\Models\Process;
use App\Models\QuantumRoLine;
use App\Models\StdProcess;
use App\Models\Task;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\Training;
use App\Models\User;
use App\Models\WoBushingBatch;
use App\Models\WoBushingProcess;
use App\Models\Workorder;
use App\Services\MachiningWorkorderQueueRelease;
use App\Services\EcPartProcesses;
use App\Services\QuantumKitIssues;
use App\Services\WorkorderPartsList;
use App\Services\Workorders\FinalInspectionCompletion;
use App\Services\Workorders\WorkorderVisibilityService;
use App\Services\WorkorderStdListProcessesService;
use App\Support\WoBushingProcessColumnKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;


class MainController extends Controller
{
    public function __construct(private WorkorderVisibilityService $workorderVisibility)
    {
    }

    public function resolveWorkorderNumber(Request $request)
    {
        $data = $request->validate([
            'number' => ['required', 'string', 'max:20'],
        ]);

        $value = trim((string) $data['number']);
        $compact = preg_replace('/[\s#-]+/', '', $value) ?? $value;

        if (preg_match('/^w(?:o)?(\d+)$/i', $compact, $matches) === 1) {
            $compact = $matches[1];
        }

        if (preg_match('/^\d{1,10}$/', $compact) !== 1 || (int) $compact < 1) {
            return response()->json([
                'ok' => false,
                'message' => __('Enter a valid workorder number.'),
            ], 422);
        }

        // Use the normal Workorder scope: draft WOs cannot be opened through
        // the /mains/{workorder} route and therefore must not resolve here.
        $workorder = Workorder::query()
            ->where('number', (int) $compact)
            ->first(['id', 'number']);

        if (! $workorder) {
            return response()->json([
                'ok' => false,
                'message' => __('Workorder not found.'),
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'url' => route('mains.show', $workorder),
            'workorder' => [
                'id' => (int) $workorder->id,
                'number' => (string) $workorder->number,
            ],
        ]);
    }

    public function photos(Workorder $workorder)
    {
        $workorder = Workorder::withDrafts()->findOrFail($workorder->id);

        return view('admin.mains.photos', [
            'workorder' => $workorder,
        ]);
    }

    public function parts(Workorder $workorder)
    {
        $summaryOnly = request()->boolean('summary');
        $partsList = app(WorkorderPartsList::class);
        $prl_parts = $summaryOnly ? $partsList->requirements($workorder) : $partsList->rows($workorder);
        $activeParts = $prl_parts->reject(fn ($part) => $part->crossed_out);
        $quantumReserves = $activeParts->isEmpty() ? [] : app(QuantumKitIssues::class)
            ->forParts((string) $workorder->number, $activeParts)['reserves'];
        $reservePercentages = [];
        $reserveRequired = [];
        foreach (['kit' => true, 'prl' => false] as $group => $isKit) {
            $parts = $activeParts->filter(fn ($part) => (bool) $part->component->kit === $isKit);
            ['total' => $total, 'covered' => $covered] = QuantumKitIssues::reserveProgress($parts, $quantumReserves);
            $reserveRequired[$group] = $total > 0;
            $reservePercentages[$group] = $reserveRequired[$group] && $covered !== null ? floor(1000 * $covered / $total) / 10 : null;
        }
        $coverage = compact('reservePercentages', 'reserveRequired');
        if ($summaryOnly) {
            return response()->json($coverage)->header('Cache-Control', 'no-store');
        }

        $orderedQty = $prl_parts->count();
        $receivedQty = $activeParts->filter(fn ($part) => !empty($part->received)
            && trim((string) $part->po_num) !== '' && $part->received_qty !== null
            && (int) $part->received_qty === (int) $part->qty)->count();

        return response()->json([
            'html' => view('admin.mains.partials.parts-content', [
                'current_workorder' => $workorder,
                'prl_parts' => $prl_parts,
                'orderedQty' => $orderedQty,
                'receivedQty' => $receivedQty,
                'quantumReserves' => $quantumReserves,
                'requiredUnits' => $activeParts->sum('qty'),
            ])->render(),
            'orderedQty' => $orderedQty,
            'receivedQty' => $receivedQty,
        ] + $coverage)->header('Cache-Control', 'no-store');
    }

    public function quantumRoLines(Workorder $workorder, \App\Services\QuantumRoMatrix $matrixBuilder)
    {
        abort_unless(auth()->user()?->roleIs(['Admin', 'Manager', 'Technician', 'Team Leader']), 403);

        // Keep every source detail, including unresolved/dismissed lines. Applying
        // a line to a local process is independent of its presence in the buffer.
        $number = (string) $workorder->number;
        $lines = QuantumRoLine::query()
            ->whereIn(DB::raw('UPPER(TRIM(wo_number))'), [$number, 'W' . $number])
            ->orderByDesc('out_date')
            ->orderByDesc('ro_number')
            ->orderBy('rod_auto_key')
            ->get(['ro_number', 'pn', 'description', 'serial_number', 'bom_ref',
                'vendor_name', 'out_date', 'returned_date', 'last_seen_at',
                'apply_status', 'apply_message', 'applied_target_table', 'applied_target_id', 'applied_targets']);

        $tdrs = $workorder->tdrs()
            ->whereHas('component', fn ($query) => $query->whereIn('manual_id', $workorder->usedManualIds()))
            ->with(['component', 'tdrProcesses.processName'])->orderBy('id')->get();
        $ecEntries = EcRegisterEntry::query()->visible()->forActiveRoutes()->whereBelongsTo($workorder)
            ->with(['revisions' => fn ($revisions) => $revisions->orderBy('number')])->get();
        $matrix = $matrixBuilder->build($lines, $tdrs, $ecEntries);

        return response()->json([
            'html' => view('admin.mains.partials.quantum-ro-lines', compact('workorder', 'lines', 'matrix'))->render(),
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $finishOnly = $this->workorderVisibility->usesSubmissionDatesOnly($user);
        abort_unless($finishOnly || $user->roleIs(['Admin', 'Manager']), 403);
        abort_if($request->has('ignore_row'), 403, 'Only task dates can be edited here.');
        $hasStart = $request->has('date_start');
        $hasFinish = $request->has('date_finish');
        if ($finishOnly) {
            abort_unless($hasFinish && !$hasStart, 403);
        }
        abort_unless($hasStart || $hasFinish, 422, 'A task date is required.');

        $data = $request->validate([
            'workorder_id' => ['required', 'exists:workorders,id'],
            'task_id'      => ['required', 'exists:tasks,id'],
            'date_start'   => ['nullable', 'date'],
            'date_finish'  => ['nullable', 'date'],
        ]);

        $task = Task::with('generalTask')->findOrFail($data['task_id']);
        abort_unless($this->workorderVisibility->canEditDesktopTask($user, $task), 403);
        abort_if($task->archived_at !== null, 409, 'This task is archived.');
        if ($finishOnly) {
            abort_unless(Workorder::whereKey($data['workorder_id'])->exists(), 403);
        }

        if ($task->name === 'Approved') {
            if ($request->ajax() || $request->expectsJson()) {
                return response()->json([
                    'message' => 'Edit the approval date in Sales → WO → Approval Date.',
                    'errors' => [
                        'date_finish' => ['Edit the approval date in Sales → WO → Approval Date.'],
                    ],
                ], 422);
            }

            return back()->withErrors([
                'date_finish' => 'Edit the approval date in Sales → WO → Approval Date.',
            ]);
        }

        $main = Main::query()
            ->where('workorder_id', $data['workorder_id'])
            ->where('task_id', $task->id)
            ->when($task->workflowName() === Task::FINAL_INSPECTION, fn ($query) => $query->latest('id'))
            ->first();
        abort_if($main?->ignore_row, 403, 'This task row was ignored.');

        app(\App\Services\Workorders\SubmissionTrainingGuard::class)->check(
            $user, Workorder::findOrFail($data['workorder_id']), $task, $data
        );

        $beforeStart = optional($main?->date_start)->format('Y-m-d');
        $beforeFinish = optional($main?->date_finish)->format('Y-m-d');

        $resolved = Main::validateAndResolveDates(
            $data,
            $task,
            $main,
            false,
            $hasStart,
            $hasFinish,
            $finishOnly
        );

        if (!$main) {
            $main = new Main();
            $main->workorder_id     = $data['workorder_id'];
            $main->task_id          = $task->id;
            $main->general_task_id  = $task->general_task_id;
        }

        $dateWasChanged = ($hasStart && $beforeStart !== optional($resolved['date_start'])->format('Y-m-d'))
            || ($hasFinish && $beforeFinish !== optional($resolved['date_finish'])->format('Y-m-d'));

        if ($dateWasChanged) {
            $main->user_id = auth()->id();
        }

        $main->date_start       = $resolved['date_start'];
        $main->date_finish      = $resolved['date_finish'];
        $main = app(FinalInspectionCompletion::class)->saveTask($main, $task, $user, $hasFinish);

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Record saved.',
                'main_id' => $main->id,
                'date_start' => optional($main->date_start)?->format('Y-m-d'),
                'date_finish' => optional($main->date_finish)?->format('Y-m-d'),
                'user_name' => $main->user?->selection_name ?? '',
                'general_task_all_finished' => $this->isGeneralTaskAllFinished($main, $user),
            ]);
        }

        return back()->with('success', 'Record saved.');
    }

    public function scrapProcesses(Workorder $workorder, int $scrap, EcPartProcesses $processes)
    {
        // Bind to the active notice, so an old tab cannot open a later scrap of the same part.
        $record = DB::table('tdr_scraps')->where('id', $scrap)
            ->whereNull('undone_at')->first();
        abort_unless($record, 404);
        $part = $workorder->tdrs()->where('result_status', Tdr::RESULT_SCRAPPED)
            ->with('component')->findOrFail($record->tdr_id);
        $part->setRelation('workorder', $workorder);
        $data = $processes->forPart($part, auth()->user()->can('ec.access'));
        abort_unless($data['scrap']?->id === $scrap, 404);
        if ($record->replacement_id && $record->replacement_id === $part->replaced_by_tdr_id) {
            $order = $workorder->tdrs()->orderNewRows()->find($record->replacement_id);
            $data['replacementNumber'] = $order?->orderComponentAssembly?->assy_part_number
                ?: ($order?->orderComponent?->part_number ?? (!$order?->order_component_id ? $order?->component?->part_number : null));
        }

        return response()->view('admin.ec.register.part-processes', ['problem' => null, 'card' => null] + $data)
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Workorder $workorder, Request $request)
    {
        // Если binding уже возвращает Workorder::withDrafts(), то withDrafts() ниже можно убрать.
        $current_workorder = Workorder::withDrafts()
            ->with([
                'customer', 'user', 'instruction',
                'technicianTransfers',
                'unit.manual.media',
            ])
            ->findOrFail($workorder->id);

        // Keep current WO context in session for AI widget fallback.
        $request->session()->put('ai_current_workorder_context', [
            'id' => (int)$current_workorder->id,
            'number' => (int)$current_workorder->number,
            'manual_id' => (int)($current_workorder->unit?->manual_id ?? 0),
        ]);

        $users = User::query()->withoutReviewAccounts()->get()
            ->sortBy(fn (User $user) => mb_strtolower($user->selection_name))
            ->values();

        $user = $request->user();
        $canManageTasks = $user->roleIs(['Admin', 'Manager']);
        $general_tasks = $current_workorder->is_draft ? collect() : $this->workorderVisibility->desktopGeneralTasksFor($user);
        $tasks = $this->workorderVisibility->desktopTasksFor($user, $general_tasks);
        $tasksByGeneral = $tasks->groupBy('general_task_id');
        if (!$canManageTasks) {
            $general_tasks = $general_tasks->whereIn('id', $tasksByGeneral->keys())->values();
        }
        $showTasks = $general_tasks->isNotEmpty();

        // Only this WO's UI state is needed before the first paint.
        $woId = (string) $current_workorder->id;
        // Keep the existing tab key so saved choices and QA links still work.
        $stdTabAvailable = $current_workorder->isCompleteUnitScope() || $current_workorder->usesStdProcesses();
        $mainTabs = ['overview', 'tasks', ...($stdTabAvailable ? ['std'] : []), 'parts', 'bushings'];
        if ($user->roleIs(['Admin', 'Manager', 'Technician', 'Team Leader'])) $mainTabs[] = 'ro';
        $settingsKeys = ["activeTab:{$woId}", 'avia_show_all_right', 'notesFormattingOpen'];
        if ($showTasks) $settingsKeys[] = "generalTaskTab:{$woId}";
        $mainUiSettings = \App\Models\UserUiSetting::query()
            ->where('user_id', $user->id)->where('scope', 'mains.show')
            ->whereIn('key', array_merge($settingsKeys,
                array_map(fn ($tab) => "panelWidth:{$woId}:{$tab}", $mainTabs)))
            ->pluck('value', 'key')->all();
        $userUiSettingsInitial = ['mains.show' => (object) $mainUiSettings];
        $initialMainTab = $mainUiSettings["activeTab:{$woId}"] ?? 'overview';
        if (!in_array($initialMainTab, $mainTabs, true)) $initialMainTab = 'overview';
        $mainsByTask = collect();
        $initialGeneralTask = '';
        $gtAllFinished = [];

        if ($showTasks) {
            if ($canManageTasks && $tasks->contains('name', 'Approved')) {
                $this->syncWaitingApproveMain($current_workorder);
            }
            $mainsByTask = Main::query()->when($canManageTasks, fn ($query) => $query->with('user'))
                ->where('workorder_id', $current_workorder->id)
                ->whereIn('task_id', $tasks->pluck('id'))
                ->get()
                ->keyBy('task_id');

            $initialGeneralTask = (string) ($mainUiSettings["generalTaskTab:{$woId}"] ?? '');
            if (!$general_tasks->contains(fn ($gt) => (string) $gt->id === $initialGeneralTask)) {
                $initialGeneralTask = (string) ($general_tasks->first()?->id ?? '');
            }

            foreach ($tasksByGeneral as $generalTaskId => $stageTasks) {
                $gtAllFinished[$generalTaskId] = GeneralTask::tasksFinished($stageTasks, $mainsByTask);
            }
        }

        // Components & TDRs
        $components = collect();
        $usedManualIds = $current_workorder->usedManualIds();

        if ($usedManualIds !== []) {
            $components = Component::query()
                ->whereIn('manual_id', $usedManualIds)
                ->whereHas('tdrs', function ($q) use ($current_workorder ) {
                    $q->where('workorder_id', $current_workorder->id)
                        ->whereHas('tdrProcesses', function ($qq)  {
                        });
                })
                ->with(['tdrs' => function ($q) use ($current_workorder) {
                    $q->where('workorder_id', $current_workorder->id)
                        ->with(['tdrProcesses' => function ($qq) {
                            $qq->with([
                                'processName',
                                'updatedBy',
                                'dateStartUpdatedBy:id,name,selection_name_order',
                                'dateFinishUpdatedBy:id,name,selection_name_order',
                                'vendor:id,name',
                            ])
                                ->orderBy('sort_order')
                                ->orderBy('id');
                        }])
                        ->orderBy('id');
                }])
                ->orderBy('name')
                ->get();
        }

        // Manual images (thumb/big)
        $manual = optional($current_workorder->unit)->manual;
        $additionalManualLibValues = [];
        if ($manual) {
            $additionalManualIds = collect(Manual::manualIdsForWorkorder((int) $current_workorder->id))
                ->reject(fn (int $manualId): bool => $manualId === (int) $manual->id)
                ->values()
                ->all();
            $additionalManualLibValues = Manual::orderedLibValuesForManualIds($additionalManualIds);
        }
        $imgThumb = asset('img/noimage.png');
        $imgFull = null;

        if ($manual) {
            $m = $manual->getFirstMedia('manuals');

            if ($m) {
                $imgFull = route('image.show.big', [
                    'mediaId' => $m->id,
                    'modelId' => $manual->id,
                    'mediaName' => 'manuals',
                ]);

                $imgThumb = route('image.show.thumb', [
                    'mediaId' => $m->id,
                    'modelId' => $manual->id,
                    'mediaName' => 'manuals',
                ]);
            }
        }

        $imgThumb = $imgThumb ?? asset('img/noimage.png');

        // Total image count across all configured workorder media groups
        $photoGroups = array_keys(config('workorder_media.groups', ['photos' => 'Photos']));
        $photoTotalCount = $current_workorder->media()->whereIn('collection_name', $photoGroups)
            ->where('mime_type', 'like', 'image/%')->count();
        $documentCount = app(\App\Services\EcDocumentLibrary::class)->rows($current_workorder)->count();

        // Training
        $user_wo = $current_workorder->user_id;
        $manual_id = $current_workorder->unit->manual_id ?? null;
        $bushingGuide = \App\Models\ManualBushingGuide::forManual($manual_id);
        $manualDrawingCount = $current_workorder->unit?->manual?->media()
            ->where('collection_name', ManualDrawingController::COLLECTION)->count() ?? 0;

        $trainings = null;
        if ($manual_id) {
            $form_type = 112;
            $trainings = Training::where('manuals_id', $manual_id)
                ->where('user_id', $user_wo)
                ->where('form_type', $form_type)
                ->orderBy('date_training', 'desc')
                ->first();
        }

        $historyLimit = 10;

        $trainingAuthLatest = Training::query()
            ->where('manuals_id', $manual_id)
            ->where('user_id', auth()->id())
            ->orderByDesc('date_training')
            ->first();

        $trainingHistoryAuth = Training::query()
            ->where('manuals_id', $manual_id)
            ->where('user_id', auth()->id())
            ->orderByDesc('date_training')
            ->limit($historyLimit)
            ->get(['date_training', 'form_type']);

        $trainingWoLatest = Training::query()
            ->where('manuals_id', $manual_id)
            ->where('user_id', $current_workorder->user_id)
            ->orderByDesc('date_training')
            ->first();


        $trainingHistoryWo = Training::query()
            ->where('manuals_id', $manual_id)
            ->where('user_id', $current_workorder->user_id)
            ->orderByDesc('date_training')
            ->limit($historyLimit)
            ->get(['date_training', 'form_type']);

        $stdListTdrProcesses = app(WorkorderStdListProcessesService::class)
            ->resolveForWorkorder($current_workorder);

        $wpCollection = WoBushingProcess::query()
            ->whereHas('line', fn ($q) => $q->where('workorder_id', $current_workorder->id))
            ->whereNotNull('batch_id')
            ->whereHas('batch')
            ->with(['line.component', 'process.process_name', 'batch', 'vendor'])
            ->get();

        $bushingTotalPcs = (int) $wpCollection->groupBy(function (WoBushingProcess $wp) {
            $lid = (int) ($wp->wo_bushing_line_id ?? 0);

            return $lid > 0 ? 'line_'.$lid : 'wp_'.$wp->id;
        })->map(fn ($wps) => (int) $wps->max('qty'))->sum();

        $bushingBatchLabels = app(\App\Services\BushingRouteBatches::class)->labels((int) $current_workorder->id);
        $bushingProcessGroupedRows = $wpCollection->groupBy(function (WoBushingProcess $wp) {
            $key = WoBushingProcessColumnKey::fromProcess($wp->process);
            if ($key === 'other') {
                return 'other_'.$wp->process_id;
            }

            return $key;
        })->map(function ($group) use ($bushingBatchLabels) {
            $first = $group->first();
            $groupKey = WoBushingProcessColumnKey::fromProcess($first->process);
            if ($groupKey === 'other') {
                $p = $first->process;
                $pn = $p?->process_name;
                $prName = trim((string) ($pn->name ?? ''));
                $prNum = trim((string) ($p->process ?? ''));
                $label = trim(($prName !== '' ? $prName : 'Process').($prNum !== '' ? ' '.$prNum : ''));
            } else {
                $label = $this->bushingProcessGroupLabel($groupKey);
            }

            $batches = $group->groupBy(function (WoBushingProcess $wp) {
                if (! empty($wp->batch_id)) {
                    return 'batch_'.$wp->batch_id;
                }
                $lineId = (int) ($wp->wo_bushing_line_id ?? 0);

                return $lineId > 0 ? 'single_line_'.$lineId : 'single_wp_'.$wp->id;
            })->map(function ($batchRows) use ($bushingBatchLabels, $groupKey) {
                $firstWp = $batchRows->first();
                $batch = $firstWp->batch;
                $isBatch = ! empty($firstWp->batch_id);

                $lineItems = $batchRows->map(function (WoBushingProcess $wp) {
                    $c = $wp->line?->component;

                    return [
                        'id' => (int) $wp->id,
                        'qty' => (int) $wp->qty,
                        'part_number' => trim((string) ($c?->part_number ?? '')),
                        'ipl_num' => trim((string) ($c?->ipl_num ?? '')),
                        'name' => trim((string) ($c?->name ?? '')),
                        'process_detail' => $this->bushingLineProcessDetail($wp),
                    ];
                })->sort(function (array $left, array $right): int {
                    $iplCompare = StdProcess::compareIplValues(
                        (string) ($left['ipl_num'] ?? ''),
                        (string) ($right['ipl_num'] ?? '')
                    );

                    if ($iplCompare !== 0) {
                        return $iplCompare;
                    }

                    $partCompare = strnatcasecmp(
                        (string) ($left['part_number'] ?? ''),
                        (string) ($right['part_number'] ?? '')
                    );

                    return $partCompare !== 0
                        ? $partCompare
                        : ((int) ($left['id'] ?? 0)) <=> ((int) ($right['id'] ?? 0));
                })->values();

                if (! $isBatch && $lineItems->count() > 1) {
                    $firstLine = $lineItems->first();
                    $mergedDetail = $lineItems->pluck('process_detail')
                        ->map(fn ($d) => trim((string) $d))
                        ->filter()
                        ->unique()
                        ->implode(', ');
                    // Одна линия бушинга — одно количество; у каждого процесса своё поле qty, не суммируем.
                    $mergedQty = (int) $lineItems->max(fn (array $r) => (int) ($r['qty'] ?? 0));
                    $lineItems = collect([[
                        'id' => (int) $firstLine['id'],
                        'qty' => $mergedQty,
                        'part_number' => $firstLine['part_number'],
                        'ipl_num' => $firstLine['ipl_num'],
                        'name' => $firstLine['name'],
                        'process_detail' => $mergedDetail,
                    ]]);
                }

                $processRows = null;
                if (! $isBatch) {
                    $processRows = $batchRows->map(function (WoBushingProcess $wp) {
                        return [
                            'id' => (int) $wp->id,
                            'repair_order' => (string) ($wp->repair_order ?? ''),
                            'vendor_id' => $wp->vendor_id ? (int) $wp->vendor_id : null,
                            'date_start' => $wp->date_start,
                            'date_finish' => $wp->date_finish,
                        ];
                    })->values()->all();
                }

                $batchQty = (int) $batchRows->sum('qty');
                if (! $isBatch && $batchRows->count() > 1) {
                    $batchQty = (int) $batchRows->max('qty');
                }

                return [
                    'is_batch' => $isBatch,
                    'batch_label' => $bushingBatchLabels[$groupKey][$firstWp->batch_id] ?? 'B',
                    'id' => $isBatch ? (int) $firstWp->batch_id : (int) $firstWp->id,
                    'qty' => $batchQty,
                    'repair_order' => $isBatch ? (string) ($batch?->repair_order ?? '') : (string) ($firstWp->repair_order ?? ''),
                    'vendor_id' => $isBatch
                        ? ($batch?->vendor_id ? (int) $batch->vendor_id : null)
                        : ($firstWp->vendor_id ? (int) $firstWp->vendor_id : null),
                    'date_start' => $isBatch ? $batch?->date_start : $firstWp->date_start,
                    'date_finish' => $isBatch ? $batch?->date_finish : $firstWp->date_finish,
                    'line_items' => $lineItems,
                    'process_rows' => $processRows,
                ];
            })->sort(function (array $left, array $right): int {
                $batchCompare = strnatcasecmp((string) ($left['batch_label'] ?? ''), (string) ($right['batch_label'] ?? ''));
                if ($batchCompare !== 0) {
                    return $batchCompare;
                }

                $leftItem = collect($left['line_items'] ?? [])->first();
                $rightItem = collect($right['line_items'] ?? [])->first();

                $iplCompare = StdProcess::compareIplValues(
                    (string) ($leftItem['ipl_num'] ?? ''),
                    (string) ($rightItem['ipl_num'] ?? '')
                );

                if ($iplCompare !== 0) {
                    return $iplCompare;
                }

                $leftGroup = ! empty($left['is_batch']) ? 0 : 1;
                $rightGroup = ! empty($right['is_batch']) ? 0 : 1;
                if ($leftGroup !== $rightGroup) {
                    return $leftGroup <=> $rightGroup;
                }

                return ((int) ($left['id'] ?? 0)) <=> ((int) ($right['id'] ?? 0));
            })->values();

            $starts = $batches->pluck('date_start')->filter();
            $finishes = $batches->pluck('date_finish')->filter();
            $sentQty = (int) $batches->filter(fn (array $b) => ! empty($b['date_start']))->sum('qty');
            $finishedQty = (int) $batches->filter(fn (array $b) => ! empty($b['date_finish']))->sum('qty');

            $totalQtyOnePerLine = $group->groupBy(function (WoBushingProcess $wp) {
                $lid = (int) ($wp->wo_bushing_line_id ?? 0);

                return $lid > 0 ? 'line_'.$lid : 'wp_'.$wp->id;
            })->map(function ($lineWps) {
                return (int) $lineWps->max('qty');
            })->sum();

            return [
                'process_id' => (int) $first->process_id,
                'process_label' => $label,
                'process_group_key' => $groupKey,
                'process_group_label' => $this->bushingProcessGroupLabel($groupKey),
                'total_qty' => $totalQtyOnePerLine,
                'sent_qty' => $sentQty,
                'finished_qty' => $finishedQty,
                'date_start' => $starts->isNotEmpty() ? $starts->min() : null,
                'date_finish' => $finishes->isNotEmpty() ? $finishes->max() : null,
                'batches' => $batches,
            ];
        })->sortBy('process_label')->values();

        $groupOrderSeven = ['machining', 'stress_relief', 'ndt', 'passivation', 'cad', 'anodizing', 'xylan'];
        $bushingProcessSections = collect($groupOrderSeven)->map(function (string $key) use ($bushingProcessGroupedRows) {
            $rows = $bushingProcessGroupedRows
                ->where('process_group_key', $key)
                ->sortBy('process_label')
                ->values();

            if ($rows->isEmpty()) {
                return null;
            }

            return [
                'group_key' => $key,
                'group_label' => $this->bushingProcessGroupLabel($key),
                'rows' => $rows,
                'sent_total' => (int) $rows->sum('sent_qty'),
                'finished_total' => (int) $rows->sum('finished_qty'),
                'qty_total' => (int) $rows->sum('total_qty'),
            ];
        })->filter()->values();

        $otherRows = $bushingProcessGroupedRows
            ->where('process_group_key', 'other')
            ->sortBy('process_label')
            ->values();
        if ($otherRows->isNotEmpty()) {
            $bushingProcessSections->push([
                'group_key' => 'other',
                'group_label' => $this->bushingProcessGroupLabel('other'),
                'rows' => $otherRows,
                'sent_total' => (int) $otherRows->sum('sent_qty'),
                'finished_total' => (int) $otherRows->sum('finished_qty'),
                'qty_total' => (int) $otherRows->sum('total_qty'),
            ]);
        }

        $mainEcEntries = EcRegisterEntry::query()->visible()->where('workorder_id', $current_workorder->id)
            ->withExists('orderNewEvent')
            ->with(['events' => fn ($query) => $query->whereIn('action', ['Created', 'Updated', 'Imported'])->latest('id')])
            ->inEntryOrder()->get();
        $routeEntries = $mainEcEntries->where('order_new_event_exists', false);
        $linkedEc = $routeEntries->whereNotNull('tdr_process_id')->keyBy('tdr_process_id');
        $unlinkedEc = $routeEntries->whereNull('tdr_process_id');
        $workorderEc = $unlinkedEc->first(fn (EcRegisterEntry $entry) => $entry->events->contains(
            fn ($event) => $event->action === 'Created' && ($event->details['source'] ?? null) === EcRegisterEntry::MACHINING_SOURCE
        ));
        $mainEcByProcess = [];
        foreach ($components as $component) {
            foreach ($component->tdrs->flatMap->tdrProcesses as $process) {
                if ($process->ignore_row || !ProcessName::isExactEcName($process->processName?->identityName())) {
                    continue;
                }
                $matching = $unlinkedEc->filter(fn ($entry) => filled($entry->affected_part_number)
                    && strcasecmp(trim($entry->affected_part_number), trim((string) $component->part_number)) === 0);
                $entry = $linkedEc->get($process->id) ?? ($matching->count() === 1 ? $matching->first() : null)
                    ?? $workorderEc;
                if (!$entry && $routeEntries->count() === 1 && blank($unlinkedEc->first()?->affected_part_number)) {
                    $entry = $unlinkedEc->first();
                }
                if ($entry) {
                    $mainEcByProcess[$process->id] = $entry;
                }
            }
        }
        $displayedEntries = collect($mainEcByProcess)->pluck('id');
        $mainEcEntries = $mainEcEntries->whereNotIn('id', $displayedEntries);

        $scrapNotes = \App\Services\TdrScrapDetails::workorderNotes($current_workorder);
        $scrapStates = $scrapNotes->mapWithKeys(fn ($note) => [
            $note->tdr_id => json_decode($note->process_states ?? '{}', true) ?: [],
        ]);
        $holdParts = $current_workorder->tdrs()->whereNull('result_status')->with('component')->get()->keyBy('id');
        $ecHolds = \App\Services\EcRepairHold::forParts($holdParts->keys()->all());
        return view('admin.mains.main', compact(
            'scrapNotes', 'scrapStates', 'ecHolds', 'holdParts',
            'userUiSettingsInitial', 'mainUiSettings', 'mainTabs', 'initialMainTab', 'initialGeneralTask', 'showTasks', 'canManageTasks',
            'users',
            'current_workorder',
            'general_tasks',
            'tasks',
            'tasksByGeneral',
            'imgThumb',
            'imgFull',
            'manual',
            'additionalManualLibValues',
            'components',
            'trainings',
            'user_wo',
            'manual_id',
            'bushingGuide',
            'manualDrawingCount',
            'user',
            'mainsByTask',
            'gtAllFinished',
            'photoTotalCount',
            'documentCount',
            'trainingAuthLatest',
            'trainingHistoryAuth',
            'trainingWoLatest',
            'trainingHistoryWo',
            'stdListTdrProcesses',
            'mainEcEntries',
            'mainEcByProcess',
            'bushingTotalPcs',
            'bushingProcessGroupedRows',
            'bushingProcessSections',
        ));
    }

    public function archivedTasks(Request $request, Workorder $workorder)
    {
        abort_unless($request->user()->roleIs('Admin'), 403);

        $groups = Main::query()->where('workorder_id', $workorder->id)
            ->where(fn ($dates) => $dates->whereNotNull('date_start')->orWhereNotNull('date_finish'))
            ->whereHas('task')
            ->where(fn ($archived) => $archived
                ->whereHas('task', fn ($task) => $task->where(fn ($state) => $state->whereNotNull('archived_at')
                    ->orWhereHas('generalTask', fn ($group) => $group->whereNotNull('catalog_removed_at'))))
                ->orWhereHas('generalTaskRelation', fn ($group) => $group->whereNotNull('catalog_removed_at')))
            ->with(['task:id,name,general_task_id,sort_order', 'task.generalTask:id,name,sort_order', 'generalTaskRelation:id,name,sort_order'])
            ->get(['id', 'task_id', 'general_task_id', 'date_start', 'date_finish'])
            ->sortBy(fn (Main $row) => [
                $row->generalTaskRelation?->sort_order ?? $row->task->generalTask?->sort_order ?? PHP_INT_MAX,
                $row->task->sort_order,
                $row->id,
            ])
            ->groupBy(fn (Main $row) => $row->generalTaskRelation?->id ?? $row->task->generalTask?->id ?? 0);

        return response()->view('admin.mains.partials.task-history', ['groups' => $groups])
            ->header('Cache-Control', 'no-store');
    }

    public function taskHistory(Request $request, Workorder $workorder, int $task)
    {
        abort_unless($request->user()->roleIs(['Admin', 'Manager']), 403);
        // Cached QA links must not open the separate administrator-only archive.
        abort(404);
    }

    /**
     * Несколько «открытых» партий без date_start на одну колонку шапки (NDT, Machining, …)
     * сливать в одну запись wo_bushing_batches.
     */
    protected function mergeDuplicateOpenBushingBatches(int $workorderId): void
    {
        DB::transaction(function () use ($workorderId) {
            $batches = WoBushingBatch::query()
                ->where('workorder_id', $workorderId)
                ->whereNull('date_start')
                ->whereNotNull('process_id')
                ->with('process.process_name')
                ->orderBy('id')
                ->get();

            $groups = $batches->groupBy(function (WoBushingBatch $b) {
                $stored = $b->process_column_key ?? null;
                if ($stored !== null && $stored !== '') {
                    return $stored;
                }

                $fromProcess = WoBushingProcessColumnKey::fromProcess($b->process);
                if ($fromProcess !== 'other') {
                    return $fromProcess;
                }

                return 'orphan_'.$b->id;
            });

            foreach ($groups as $groupBatches) {
                if ($groupBatches->count() <= 1) {
                    continue;
                }
                $sorted = $groupBatches->sortBy('id')->values();
                $keep = $sorted->first();
                foreach ($sorted->skip(1) as $drop) {
                    WoBushingProcess::query()
                        ->where('batch_id', $drop->id)
                        ->update(['batch_id' => $keep->id]);
                    $drop->delete();
                }

                $key = WoBushingProcessColumnKey::fromProcess($keep->process);
                if ($key !== 'other' && ($keep->process_column_key === null || $keep->process_column_key === '')) {
                    $keep->process_column_key = $key;
                    $keep->save();
                }
            }
        });
    }

    protected function resolveBushingProcessGroupKey(string $processName, string $processCode): string
    {
        return WoBushingProcessColumnKey::resolve($processName, $processCode);
    }

    protected function bushingLineProcessDetail(WoBushingProcess $wp): string
    {
        $p = $wp->process;
        $pn = $p?->process_name;
        $prName = trim((string) ($pn->name ?? ''));
        $prNum = trim((string) ($p->process ?? ''));

        return trim(($prName !== '' ? $prName : 'Process').($prNum !== '' ? ' '.$prNum : ''));
    }

    protected function bushingProcessGroupLabel(string $key): string
    {
        return match ($key) {
            'machining' => 'Machining',
            'stress_relief' => 'Stress Relief',
            'ndt' => 'NDT',
            'passivation' => 'Passivation',
            'cad' => 'CAD',
            'anodizing' => 'Anodizing',
            'xylan' => 'Xylan',
            default => 'Other',
        };
    }

    protected function syncWaitingApproveMain(Workorder $workorder): void
    {
        // === Если апрува нет — чистим старую запись ===
        if (!$workorder->approve_at) {

            $waitingTaskId = Task::where('name', 'Approved')->value('id');

            if (!$waitingTaskId) {
                return;
            }

            $main = Main::where('workorder_id', $workorder->id)
                ->where('task_id', $waitingTaskId)
                ->first();

            if ($main && $main->date_finish !== null) {
                $main->user_id = null;
                $main->date_finish = null;
                $main->save();
            }

            return;
        }

        // === Получаем задачу Approved ===
        $waitingTask = Task::where('name', 'Approved')->first();
        if (!$waitingTask) {
            return;
        }

        // === Находим или создаём Main ===
        $main = Main::firstOrNew([
            'workorder_id' => $workorder->id,
            'task_id' => $waitingTask->id,
        ]);

        if (
            $main->exists &&
            $main->date_finish?->toDateString() === $workorder->approve_at->toDateString()
        ) {
            return; // уже синхронизировано → выходим
        }

        // === Проставляем general_task_id ===
        $main->general_task_id = $waitingTask->general_task_id;

        // === Проставляем user_id ===
        $userId = null;
        if ($workorder->approve_name) {
            $userId = User::where('name', $workorder->approve_name)->value('id');
        }
        $main->user_id = $userId;

        // === Проставляем дату ===
        $main->date_finish = $workorder->approve_at->toDateString();

        $main->save();
    }

    public function update(Request $request, Main $main)
    {
        $user = $request->user();
        $finishOnly = $this->workorderVisibility->usesSubmissionDatesOnly($user);
        abort_unless($finishOnly || $user->roleIs(['Admin', 'Manager']), 403);
        abort_if($request->has('ignore_row'), 403, 'Only task dates can be edited here.');
        $hasStart = $request->has('date_start');
        $hasFinish = $request->has('date_finish');

        $main->loadMissing(['task.generalTask']);
        $task = $main->task;
        abort_unless($this->workorderVisibility->canEditDesktopTask($user, $task), 403);
        abort_if($task?->archived_at !== null, 409, 'This task is archived.');
        abort_if($main->ignore_row, 403, 'This task row was ignored.');
        if ($finishOnly) {
            abort_unless($hasFinish && !$hasStart && $main->workorder()->exists(), 403);
        }
        abort_unless($hasStart || $hasFinish, 422, 'A task date is required.');

        $data = $request->validate([
            'date_start'  => ['nullable', 'date'],
            'date_finish' => ['nullable', 'date'],
        ]);

        $taskName = $main->task?->name;

        app(\App\Services\Workorders\SubmissionTrainingGuard::class)->check(
            $user, $main->workorder, $task, $data
        );

        if ($taskName === 'Approved') {
            if ($request->ajax() || $request->expectsJson()) {
                return response()->json([
                    'message' => 'Edit the approval date in Sales → WO → Approval Date.',
                    'errors' => [
                        'date_finish' => ['Edit the approval date in Sales → WO → Approval Date.'],
                    ],
                ], 422);
            }

            return back()->withErrors([
                'date_finish' => 'Edit the approval date in Sales → WO → Approval Date.',
            ]);
        }

        $beforeStart = optional($main->date_start)->format('Y-m-d');
        $beforeFinish = optional($main->date_finish)->format('Y-m-d');

        $resolved = Main::validateAndResolveDates(
            $data,
            $task,
            $main,
            false,
            $hasStart,
            $hasFinish,
            $finishOnly
        );

        if ($hasStart) {
            $main->date_start = $resolved['date_start'];
        }

        if ($hasFinish) {
            $main->date_finish = $resolved['date_finish'];
        }

        $afterStart = optional($main->date_start)->format('Y-m-d');
        $afterFinish = optional($main->date_finish)->format('Y-m-d');
        $dateWasChanged = ($hasStart && $beforeStart !== $afterStart)
            || ($hasFinish && $beforeFinish !== $afterFinish);

        if ($dateWasChanged) {
            // Clearing a date counts as a date edit.
            $main->user_id = auth()->id();
        }

        $main = app(FinalInspectionCompletion::class)->saveTask($main, $task, $user, $hasFinish);

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Record updated.',
                'main_id' => $main->id,
                'date_start' => optional($main->date_start)?->format('Y-m-d'),
                'date_finish' => optional($main->date_finish)?->format('Y-m-d'),
                'user_name' => $main->user?->selection_name ?? '',
                'general_task_all_finished' => $this->isGeneralTaskAllFinished($main, $user),
            ]);
        }

        return back()->with('success', 'Record updated.');
    }

    private function isGeneralTaskAllFinished(Main $main, User $user): bool
    {
        if ($this->workorderVisibility->usesSubmissionDatesOnly($user)) {
            return $main->date_finish !== null;
        }

        $tasks = Task::active()
            ->where('general_task_id', $main->general_task_id)
            ->get(['id']);

        if ($tasks->isEmpty()) {
            return false;
        }

        $mainsByTask = Main::query()
            ->where('workorder_id', $main->workorder_id)
            ->whereIn('task_id', $tasks->modelKeys())
            ->get()
            ->keyBy('task_id');

        return GeneralTask::tasksFinished($tasks, $mainsByTask);
    }

    public function updateWoBushingProcessRepairOrder(Request $request, WoBushingProcess $woBushingProcess)
    {
        abort_unless(auth()->check() && auth()->user()->hasAnyRole('Admin|Manager'), 403);

        $woBushingProcess->loadMissing('line');
        abort_unless($woBushingProcess->line, 404);

        $request->validate([
            'repair_order' => 'nullable|string|max:255',
            'vendor_id' => 'nullable|integer|exists:vendors,id',
        ]);

        if ($request->has('repair_order')) {
            $woBushingProcess->repair_order = $request->repair_order;
        }
        if ($request->has('vendor_id')) {
            $woBushingProcess->vendor_id = $request->filled('vendor_id') ? (int) $request->input('vendor_id') : null;
        }
        $woBushingProcess->save();
        $woBushingProcess->load('vendor:id,name');

        return response()->json([
            'success' => true,
            'user' => auth()->user()?->selection_name ?? 'system',
            'vendor_id' => $woBushingProcess->vendor_id,
            'vendor_name' => $woBushingProcess->vendor?->name,
            'updated_at' => now()->format('d.m.Y H:i'),
        ]);
    }

    public function updateWoBushingProcessDate(Request $request, WoBushingProcess $woBushingProcess)
    {
        $woBushingProcess->loadMissing('line');
        abort_unless($woBushingProcess->line, 404);

        $isAjax = $request->ajax()
            || $request->expectsJson()
            || $request->header('X-Requested-With') === 'XMLHttpRequest';

        $v = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'date_start' => ['nullable', 'date'],
            'date_finish' => ['nullable', 'date'],
        ]);

        if ($v->fails()) {
            if ($isAjax) {
                return response()->json(['success' => false, 'errors' => $v->errors()], 422);
            }

            return back()->withErrors($v)->withInput();
        }

        $data = $v->validated();
        $currentStart = $woBushingProcess->date_start ? $woBushingProcess->date_start->format('Y-m-d') : null;
        $effectiveStart = array_key_exists('date_start', $data)
            ? ($data['date_start'] ?: null)
            : $currentStart;

        if (! empty($data['date_finish']) && ! $effectiveStart) {
            $errors = ['date_finish' => ['The start date must be filled in before setting the end date.']];
            if ($isAjax) {
                return response()->json(['success' => false, 'errors' => $errors], 422);
            }

            return back()->withErrors($errors)->withInput();
        }

        if (! empty($data['date_finish']) && $effectiveStart) {
            if (\Carbon\Carbon::parse($data['date_finish'])->lt(\Carbon\Carbon::parse($effectiveStart))) {
                $errors = ['date_finish' => ['The end date cannot be earlier than the start date.']];
                if ($isAjax) {
                    return response()->json(['success' => false, 'errors' => $errors], 422);
                }

                return back()->withErrors($errors)->withInput();
            }
        }

        if (array_key_exists('date_start', $data)) {
            $woBushingProcess->date_start = $data['date_start'] ?: null;
            if (empty($data['date_start'])) {
                $woBushingProcess->date_finish = null;
                if ((int) $request->input('from_machining_index', 0) === 1) {
                    $woBushingProcess->working_steps_count = null;
                    MachiningWorkStep::query()->where('wo_bushing_process_id', $woBushingProcess->id)->delete();
                }
            }
        }

        $fromMachiningIndex = (int) $request->input('from_machining_index', 0) === 1;
        if ($fromMachiningIndex && (int) ($woBushingProcess->working_steps_count ?? 0) >= 1 && array_key_exists('date_finish', $data)) {
            if ($isAjax) {
                return response()->json([
                    'success' => false,
                    'errors' => ['date_finish' => ['Use work step rows to set finish when steps are enabled.']],
                ], 422);
            }

            return back()->withErrors(['date_finish' => 'Use work step rows.'])->withInput();
        }

        if (array_key_exists('date_finish', $data)) {
            $woBushingProcess->date_finish = $data['date_finish'] ?: null;
        }

        if (array_key_exists('date_promise', $data)) {
            $woBushingProcess->date_promise = $data['date_promise'] ?: null;
        }

        if ((!empty($data['date_start']) || !empty($data['date_finish']))
            && trim((string) $woBushingProcess->repair_order) === ''
            && $woBushingProcess->process?->process_name?->allowsManualDateEditing()) {
            $woBushingProcess->repair_order = 'AT';
        }
        $woBushingProcess->save();

        if ($fromMachiningIndex) {
            $woBushingProcess->loadMissing('line.workorder');
            $machiningWo = $woBushingProcess->line?->workorder;
            if ($machiningWo !== null) {
                app(MachiningWorkorderQueueRelease::class)->releaseIfFullyClosed($machiningWo);
            }
        }

        if ($isAjax) {
            $woBushingProcess->refresh();

            return response()->json([
                'success' => true,
                'user' => auth()->user()?->selection_name ?? 'system',
                'date_start' => $woBushingProcess->date_start?->format('Y-m-d'),
                'repair_order' => $woBushingProcess->repair_order,
                'date_finish' => $woBushingProcess->date_finish?->format('Y-m-d'),
                'date_promise' => $woBushingProcess->date_promise?->format('Y-m-d'),
            ], 200);
        }

        return back()->with('success', 'Bushing process dates updated');
    }

    public function updateWoBushingBatchRepairOrder(Request $request, WoBushingBatch $woBushingBatch)
    {
        abort_unless(auth()->check() && auth()->user()->hasAnyRole('Admin|Manager'), 403);

        $request->validate([
            'repair_order' => 'nullable|string|max:255',
            'vendor_id' => 'nullable|integer|exists:vendors,id',
        ]);

        if ($request->has('repair_order')) {
            $woBushingBatch->repair_order = $request->repair_order;
        }
        if ($request->has('vendor_id')) {
            $woBushingBatch->vendor_id = $request->filled('vendor_id') ? (int) $request->input('vendor_id') : null;
        }
        if (array_key_exists('date_promise', $data)) {
            $woBushingBatch->date_promise = $data['date_promise'] ?: null;
        }
        $woBushingBatch->save();
        $woBushingBatch->load('vendor:id,name');

        return response()->json([
            'success' => true,
            'user' => auth()->user()?->selection_name ?? 'system',
            'vendor_id' => $woBushingBatch->vendor_id,
            'vendor_name' => $woBushingBatch->vendor?->name,
            'updated_at' => now()->format('d.m.Y H:i'),
        ]);
    }

    public function updateWoBushingBatchDate(Request $request, WoBushingBatch $woBushingBatch)
    {
        $isAjax = $request->ajax()
            || $request->expectsJson()
            || $request->header('X-Requested-With') === 'XMLHttpRequest';

        $v = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'date_start' => ['nullable', 'date'],
            'date_finish' => ['nullable', 'date'],
        ]);

        if ($v->fails()) {
            if ($isAjax) {
                return response()->json(['success' => false, 'errors' => $v->errors()], 422);
            }

            return back()->withErrors($v)->withInput();
        }

        $data = $v->validated();
        $currentStart = $woBushingBatch->date_start ? $woBushingBatch->date_start->format('Y-m-d') : null;
        $effectiveStart = array_key_exists('date_start', $data)
            ? ($data['date_start'] ?: null)
            : $currentStart;

        if (! empty($data['date_finish']) && ! $effectiveStart) {
            $errors = ['date_finish' => ['The start date must be filled in before setting the end date.']];
            if ($isAjax) {
                return response()->json(['success' => false, 'errors' => $errors], 422);
            }
            return back()->withErrors($errors)->withInput();
        }

        if (! empty($data['date_finish']) && $effectiveStart) {
            if (\Carbon\Carbon::parse($data['date_finish'])->lt(\Carbon\Carbon::parse($effectiveStart))) {
                $errors = ['date_finish' => ['The end date cannot be earlier than the start date.']];
                if ($isAjax) {
                    return response()->json(['success' => false, 'errors' => $errors], 422);
                }
                return back()->withErrors($errors)->withInput();
            }
        }

        if (array_key_exists('date_start', $data)) {
            $woBushingBatch->date_start = $data['date_start'] ?: null;
            if (empty($data['date_start'])) {
                $woBushingBatch->date_finish = null;
                if ((int) $request->input('from_machining_index', 0) === 1) {
                    $woBushingBatch->working_steps_count = null;
                    MachiningWorkStep::query()->where('wo_bushing_batch_id', $woBushingBatch->id)->delete();
                }
            }
        }

        $fromMachiningBatchIndex = (int) $request->input('from_machining_index', 0) === 1;
        if ($fromMachiningBatchIndex && (int) ($woBushingBatch->working_steps_count ?? 0) >= 1 && array_key_exists('date_finish', $data)) {
            if ($isAjax) {
                return response()->json([
                    'success' => false,
                    'errors' => ['date_finish' => ['Use work step rows to set finish when steps are enabled.']],
                ], 422);
            }

            return back()->withErrors(['date_finish' => 'Use work step rows.'])->withInput();
        }

        if (array_key_exists('date_finish', $data)) {
            $woBushingBatch->date_finish = $data['date_finish'] ?: null;
        }

        if ((!empty($data['date_start']) || !empty($data['date_finish']))
            && trim((string) $woBushingBatch->repair_order) === ''
            && $woBushingBatch->process?->process_name?->allowsManualDateEditing()) {
            $woBushingBatch->repair_order = 'AT';
        }
        $woBushingBatch->save();

        if ($fromMachiningBatchIndex) {
            $woBushingBatch->loadMissing('workorder');
            $machiningWoBatch = $woBushingBatch->workorder;
            if ($machiningWoBatch !== null) {
                app(MachiningWorkorderQueueRelease::class)->releaseIfFullyClosed($machiningWoBatch);
            }
        }

        if ($isAjax) {
            $woBushingBatch->refresh();

            return response()->json([
                'success' => true,
                'user' => auth()->user()?->selection_name ?? 'system',
                'date_start' => $woBushingBatch->date_start?->format('Y-m-d'),
                'repair_order' => $woBushingBatch->repair_order,
                'date_finish' => $woBushingBatch->date_finish?->format('Y-m-d'),
                'date_promise' => $woBushingBatch->date_promise?->format('Y-m-d'),
            ], 200);
        }

        return back()->with('success', 'Bushing batch dates updated');
    }

    /**
     * Все wo_bushing_process по WO и типу процесса (для группового редактирования на main).
     *
     * @return \Illuminate\Support\Collection<int, WoBushingProcess>
     */
    protected function woBushingProcessGroupForWorkorder(Workorder $workorder, Process $process)
    {
        return WoBushingProcess::query()
            ->where('process_id', $process->id)
            ->whereHas('line', fn ($q) => $q->where('workorder_id', $workorder->id))
            ->get();
    }

    public function updateWoBushingProcessGroupRepairOrder(Request $request, Workorder $workorder, Process $process)
    {
        abort_unless(auth()->check() && auth()->user()->hasAnyRole('Admin|Manager'), 403);

        $rows = $this->woBushingProcessGroupForWorkorder($workorder, $process);
        abort_if($rows->isEmpty(), 404);

        $request->validate([
            'repair_order' => 'nullable|string|max:255',
            'vendor_id' => 'nullable|integer|exists:vendors,id',
        ]);

        foreach ($rows as $wp) {
            if ($request->has('repair_order')) {
                $wp->repair_order = $request->repair_order;
            }
            if ($request->has('vendor_id')) {
                $wp->vendor_id = $request->filled('vendor_id') ? (int) $request->input('vendor_id') : null;
            }
            $wp->save();
        }

        return response()->json([
            'success' => true,
            'user' => auth()->user()?->selection_name ?? 'system',
            'vendor_id' => $request->filled('vendor_id') ? (int) $request->input('vendor_id') : null,
            'updated_at' => now()->format('d.m.Y H:i'),
        ]);
    }

    public function updateWoBushingProcessGroupDates(Request $request, Workorder $workorder, Process $process)
    {
        $rows = $this->woBushingProcessGroupForWorkorder($workorder, $process);
        abort_if($rows->isEmpty(), 404);

        $isAjax = $request->ajax()
            || $request->expectsJson()
            || $request->header('X-Requested-With') === 'XMLHttpRequest';

        $v = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'date_start' => ['nullable', 'date'],
            'date_finish' => ['nullable', 'date'],
            'date_promise' => ['nullable', 'date'],
        ]);

        if ($v->fails()) {
            if ($isAjax) {
                return response()->json(['success' => false, 'errors' => $v->errors()], 422);
            }

            return back()->withErrors($v)->withInput();
        }

        $data = $v->validated();

        $minExistingStart = $rows->map(fn (WoBushingProcess $r) => $r->date_start)->filter();
        $effectiveStart = array_key_exists('date_start', $data)
            ? ($data['date_start'] ?: null)
            : ($minExistingStart->isNotEmpty() ? $minExistingStart->min()->format('Y-m-d') : null);

        if (! empty($data['date_finish']) && ! $effectiveStart) {
            $errors = ['date_finish' => ['The start date must be filled in before setting the end date.']];
            if ($isAjax) {
                return response()->json(['success' => false, 'errors' => $errors], 422);
            }

            return back()->withErrors($errors)->withInput();
        }

        if (! empty($data['date_finish']) && $effectiveStart) {
            if (\Carbon\Carbon::parse($data['date_finish'])->lt(\Carbon\Carbon::parse($effectiveStart))) {
                $errors = ['date_finish' => ['The end date cannot be earlier than the start date.']];
                if ($isAjax) {
                    return response()->json(['success' => false, 'errors' => $errors], 422);
                }

                return back()->withErrors($errors)->withInput();
            }
        }

        foreach ($rows as $woBushingProcess) {
            if (array_key_exists('date_start', $data)) {
                $woBushingProcess->date_start = $data['date_start'] ?: null;
                if (empty($data['date_start'])) {
                    $woBushingProcess->date_finish = null;
                }
            }

            if (array_key_exists('date_finish', $data)) {
                $woBushingProcess->date_finish = $data['date_finish'] ?: null;
            }

            $woBushingProcess->save();
        }

        if ($isAjax) {
            $first = $rows->first();
            $first?->refresh();

            return response()->json([
                'success' => true,
                'user' => auth()->user()?->selection_name ?? 'system',
                'date_start' => $first?->date_start?->format('Y-m-d'),
                'date_finish' => $first?->date_finish?->format('Y-m-d'),
            ], 200);
        }

        return back()->with('success', 'Bushing process dates updated');
    }

    public function updateRepairOrder(Request $request, \App\Models\TdrProcess $tdrProcess)
    {
        abort_unless(auth()->check() && auth()->user()->hasAnyRole('Admin|Manager'), 403);

        $request->validate([
            'repair_order' => 'nullable|string|max:255',
            'vendor_id' => 'nullable|integer|exists:vendors,id',
        ]);

        $targetProcesses = $tdrProcess->in_traveler
            ? TdrProcess::query()
                ->where('tdrs_id', (int) $tdrProcess->tdrs_id)
                ->where('in_traveler', true)
                ->where(function ($query) use ($tdrProcess): void {
                    $group = (int) ($tdrProcess->traveler_group ?: 1);
                    $query->where('traveler_group', $group);
                    if ($group === 1) {
                        $query->orWhereNull('traveler_group');
                    }
                })
                ->get()
            : collect([$tdrProcess]);

        foreach ($targetProcesses as $targetProcess) {
            if ($request->has('repair_order')) {
                $targetProcess->repair_order = $request->repair_order;
            }
            $targetProcess->vendor_id = $request->filled('vendor_id') ? (int) $request->input('vendor_id') : null;
            $targetProcess->user_id = auth()->id();
            $targetProcess->save();
        }

        $tdrProcess->refresh();
        $tdrProcess->load('vendor:id,name');

        return response()->json([
            'success' => true,
            'user' => auth()->user()?->selection_name ?? 'system',
            'vendor_id' => $tdrProcess->vendor_id,
            'vendor_name' => $tdrProcess->vendor?->name,
            'updated_at' => now()->format('d.m.Y H:i'),
        ]);
    }

    /**
     * Repair order для всех процессов TDR с флагом in_traveler (строка Traveler на main).
     */
    public function updateTravelerGroupRepairOrder(Request $request, Tdr $tdr)
    {
        abort_unless(auth()->check() && auth()->user()->hasAnyRole('Admin|Manager'), 403);

        $request->validate([
            'repair_order' => 'nullable|string|max:255',
            'vendor_id' => 'nullable|integer|exists:vendors,id',
            'traveler_group' => 'nullable|integer|min:1',
        ]);

        $travelerGroup = (int) $request->input('traveler_group', 0);

        $processes = TdrProcess::query()
            ->where('tdrs_id', (int) $tdr->id)
            ->where('in_traveler', true)
            ->when($travelerGroup > 0, function ($query) use ($travelerGroup): void {
                $query->where(function ($inner) use ($travelerGroup): void {
                    $inner->where('traveler_group', $travelerGroup);
                    if ($travelerGroup === 1) {
                        $inner->orWhereNull('traveler_group');
                    }
                });
            })
            ->get();

        if ($processes->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'No traveler processes'], 422);
        }

        foreach ($processes as $tdrProcess) {
            if ($request->has('repair_order')) {
                $tdrProcess->repair_order = $request->repair_order;
            }
            if ($request->has('vendor_id')) {
                $tdrProcess->vendor_id = $request->filled('vendor_id') ? (int) $request->input('vendor_id') : null;
            }
            $tdrProcess->user_id = auth()->id();
            $tdrProcess->save();
        }

        return response()->json([
            'success' => true,
            'user' => auth()->user()?->selection_name ?? 'system',
            'vendor_id' => $request->filled('vendor_id') ? (int) $request->input('vendor_id') : null,
            'updated_at' => now()->format('d.m.Y H:i'),
        ]);
    }

    public function updateIgnoreRow(Request $request, \App\Models\TdrProcess $tdrProcess)
    {
        abort_unless(auth()->check(), 403);

        $data = $request->validate([
            'ignore_row' => ['required', 'boolean'],
        ]);

        $tdrProcess->ignore_row = (bool) $data['ignore_row'];
        $tdrProcess->user_id = auth()->id();
        $tdrProcess->save();

        $rowName = $tdrProcess->processName()->value('name') ?? 'Process';
        $updatedAt = now()->format('d ') . Str::lower(now()->format('M')) . now()->format(' Y');

        return response()->json([
            'success' => true,
            'message' => $tdrProcess->ignore_row
                ? "Row ignored ({$rowName}) {$updatedAt}"
                : "Row restored ({$rowName}) {$updatedAt}",
            'ignore_row' => (bool) $tdrProcess->ignore_row,
            'user' => auth()->user()?->selection_name ?? 'system',
            'updated_at' => $updatedAt,
        ]);
    }


}
