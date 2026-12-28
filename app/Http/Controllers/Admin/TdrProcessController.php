<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Component;
use App\Models\EcRegisterEntry;
use App\Models\Manual;
use App\Models\ManualProcess;
use App\Models\Process;
use App\Models\ProcessName;
use App\Models\Tdr;
use App\Models\MachiningWorkStep;
use App\Models\TdrProcess;
use App\Models\Vendor;
use App\Models\Workorder;
use App\Services\EcStandaloneRegister;
use App\Services\MachiningEcRequests;
use App\Services\MachiningWorkorderQueueRelease;
use App\Services\ManualDateRepairOrderSync;
use App\Services\PaintQueue;
use App\Services\ProcessSequenceGuard;
use App\Services\ProcessSequenceNotifier;
use Carbon\Carbon;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use JetBrains\PhpStorm\NoReturn;

class TdrProcessController extends Controller
{
    /**
     * Кэшированные ID для ProcessName
     */
    private $ecProcessNameId = null;
    private $machiningProcessNameId = null;

    /**
     * Получает ID для ProcessName 'EC' (кэширование)
     */
    private function getEcProcessNameId()
    {
        if ($this->ecProcessNameId === null) {
            $this->ecProcessNameId = ProcessName::whereIdentityName('EC')->value('id');
        }
        return $this->ecProcessNameId;
    }

    /**
     * Получает ID для ProcessName 'Machining (EC)' / 'Machining' / 'Machining (Blend)' (кэширование)
     */
    private function getMachiningProcessNameId()
    {
        if ($this->machiningProcessNameId === null) {
            $machiningEC = ProcessName::whereIdentityName('Machining (EC)')->first();
            $machining = ProcessName::whereIdentityName('Machining')->first();
            $machiningBlend = ProcessName::whereIdentityName('Machining (Blend)')->first();

            if ($machiningEC) {
                $this->machiningProcessNameId = $machiningEC->id;
            } elseif ($machining) {
                $this->machiningProcessNameId = $machining->id;
            } elseif ($machiningBlend) {
                $this->machiningProcessNameId = $machiningBlend->id;
            }
        }
        return $this->machiningProcessNameId;
    }

    /**
     * Получает массив ID процессов, для которых показывается чекбокс EC и создаётся запись EC.
     * Включает: Machining (EC) / Machining / Machining (Blend), RIL
     */
    private function getEcEligibleProcessNameIds(?Tdr $tdr = null): array
    {
        if ($tdr?->usesStandaloneEc()) {
            return [];
        }

        $ids = [];
        $machiningId = $this->getMachiningProcessNameId();
        if ($machiningId) {
            $ids[] = $machiningId;
        }
        $ril = ProcessName::whereIdentityName('RIL')->first();
        if ($ril) {
            $ids[] = $ril->id;
        }
        return $ids;
    }

    private function processNamesForPart(Tdr $tdr): Collection
    {
        $names = ProcessName::forPicker();
        if (!$tdr->usesStandaloneEc()) {
            return $names->orderBy('name')->get();
        }

        return $names->whereIdentityNames(ProcessName::LEGACY_INTERNAL_MACHINING_NAMES, true)->get()
            ->each(function (ProcessName $name) use ($tdr): void {
                $name->name = $name->labelForPart($tdr);
            })->sortBy('name')->values();
    }

    /**
     * Process name «Machining (EC)» подразумевает EC по определению; отдельный чекбокс EC не используется.
     */
    private function isProcessNameMachiningEc(?int $processNamesId): bool
    {
        if ($processNamesId === null) {
            return false;
        }

        return ProcessName::where('id', $processNamesId)->whereIdentityName('Machining (EC)')->exists();
    }

    private function allCatalogProcessesHaveProcessNames(array $processIds): bool
    {
        $processIds = array_values(array_unique(array_filter(array_map('intval', $processIds))));
        if ($processIds === []) {
            return true;
        }

        $validCount = Process::query()
            ->whereIn('id', $processIds)
            ->whereNotNull('process_names_id')
            ->whereHas('process_name')
            ->count();

        return $validCount === count($processIds);
    }

    private function descriptionRequirementsForTdrProcess(Tdr $tdr, array $catalogProcessIds): array
    {
        $manualId = (int) ($tdr->component?->manual_id ?? 0);
        if ($manualId < 1 || $catalogProcessIds === []) {
            return ['requires_fig' => false, 'requires_zone' => false];
        }

        $manualProcesses = ManualProcess::query()
            ->where('manual_id', $manualId)
            ->whereIn('processes_id', $catalogProcessIds)
            ->get(['requires_fig', 'requires_zone']);

        return [
            'requires_fig' => $manualProcesses->contains(fn (ManualProcess $process): bool => $process->requires_fig),
            'requires_zone' => $manualProcesses->contains(fn (ManualProcess $process): bool => $process->requires_zone),
        ];
    }

    /**
     * Получает manual_id для TDR записи
     * Сначала пытается получить из компонента, затем из workorder
     */
    private function getManualIdForTdr($tdrId)
    {
        $tdr = Tdr::with('component')->findOrFail($tdrId);

        // Если есть компонент, используем его manual_id
        if ($tdr->component && $tdr->component->manual_id) {
            return $tdr->component->manual_id;
        }

        // Иначе используем manual_id из workorder (fallback)
        return $tdr->workorder->unit->manual_id ?? null;
    }

    /**
     * Получает все manual_id для workorder (включая manual'ы компонентов)
     */
    private function getManualIdsForWorkorder($workorderId)
    {
        return Manual::manualIdsForWorkorder((int) $workorderId);
    }

    /**
     * @return list<string>
     */
    private function machiningHeaderManualLibsForWorkorder(?ProcessName $processName, int $workorderId): array
    {
        if (! ProcessName::isMachiningPrintedForm($processName)) {
            return [];
        }

        return Manual::orderedLibValuesForManualIds(Manual::manualIdsForWorkorder($workorderId));
    }
    /**
     * Display a listing of the resource.
     *
     * @return Application|Factory|View
     */
    public function index()
    {
        return 1;

    }

    /**
     * Show the form for creating a new resource.
     *
     * @return Application|Factory|View
     */
    public function create()
    {
        return 1;
    }



    public function createProcesses(Request $request, $tdrId)
    {
        // Находим запись Tdr по ID с загруженным компонентом
        $current_tdr = Tdr::with('component')->findOrFail($tdrId);

        // Получаем workorder_id из текущей записи Tdr
        $workorder_id = $current_tdr->workorder_id;

        // Находим связанный Workorder
        $current_wo = Workorder::find($workorder_id);

        // Если Workorder не найден, выбрасываем исключение
        if (!$current_wo) {
            abort(404, 'Workorder not found');
        }

        // Получаем manual_id для данного TDR
        $manual_id = $this->getManualIdForTdr($tdrId);

        // Если manual_id не найден, выбрасываем ошибку
        if (!$manual_id) {
            abort(404, 'Manual not found for component or workorder');
        }

        $processNames = $this->processNamesForPart($current_tdr);

        // Получаем процессы, связанные с manual_id
        $processes = Process::whereHas('manuals', function ($query) use ($manual_id) {
            $query->where('manual_id', $manual_id);
        })
            ->whereNotNull('process_names_id')
            ->whereHas('process_name')
            ->get();

        // Получаем процессы, уже связанные с текущим Tdr
        $tdrProcesses = TdrProcess::where('tdrs_id', $tdrId)->orderBy('sort_order')->get();

        // Передаем данные в представление
        // Получаем все NDT процессы для дополнительного выбора
        $ndtProcessNames = ProcessName::whereIdentityName('NDT-%', 'like')->get();

        $ecEligibleProcessNameIds = $this->getEcEligibleProcessNameIds($current_tdr);
        $ecProcessNameId = ProcessName::whereIdentityName('EC')->value('id');

        return view('admin.tdr-processes.createProcesses', compact(
            'current_tdr',
            'current_wo',
            'processNames',
            'processes',
            'tdrProcesses',
            'manual_id',
            'ndtProcessNames',
            'ecEligibleProcessNameIds',
            'ecProcessNameId'
        ));
    }

    public function getProcess($processNameId, Request $request)
    {
        try {
            // Получаем manual_id из запроса
            $manualId = $request->query('manual_id');

            // Валидация и преобразование processNameId в число
            $processNameId = (int)$processNameId;
            if (!$processNameId || $processNameId <= 0) {
                return response()->json(['error' => 'Invalid process name ID'], 400);
            }

            // Проверяем существование ProcessName
            $processName = ProcessName::find($processNameId);
            if (!$processName) {
                return response()->json(['error' => 'Process name not found'], 404);
            }

            // Фильтруем процессы по processNameId
            $query = Process::where('process_names_id', $processNameId);

            // Если manual_id передан, фильтруем по нему
            if ($manualId) {
                $manualId = (int)$manualId;
                if ($manualId > 0) {
                    $query->whereHas('manuals', function ($query) use ($manualId) {
                        $query->where('manual_id', $manualId);
                    });
                }
            }

            $processes = $query->get();

            return response()->json($processes);
        } catch (\Exception $e) {
            Log::error('Error in getProcess', [
                'processNameId' => $processNameId ?? null,
                'manualId' => $request->query('manual_id'),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'error' => 'Error retrieving processes',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function getProcesses(Request $request)
    {
        $processNameId = $request->query('processNameId');
        $manualId = $request->query('manualId');

        // Получаем процессы, которые уже связаны с данным manual_id
        $existingProcessIds = ManualProcess::where('manual_id', $manualId)
            ->pluck('processes_id')
            ->toArray();

        // Фильтруем процессы для выбора (исключаем существующие)
        $availableProcesses = Process::where('process_names_id', $processNameId)
            ->whereNotIn('id', $existingProcessIds)
            ->get();

        // Получаем существующие процессы
        $existingProcesses = Process::whereIn('id', $existingProcessIds)
            ->where('process_names_id', $processNameId)
            ->get();

        return response()->json([
            'existingProcesses' => $existingProcesses,
            'availableProcesses' => $availableProcesses,
        ]);
    }


    // Browser forms submit CRLF for a single line break in a textarea.
    private static function normalizeDescriptionLines(array $data, ?TdrProcess $saved = null): array
    {
        $normalize = static function ($value, $original) {
            if (!is_string($value)) {
                return $value;
            }
            $text = str_replace(["\r\n", "\r"], "\n", $value);
            if (is_string($original) && str_replace(["\r\n", "\r"], "\n", $original) === $text) {
                return $original;
            }

            return $text;
        };
        if (isset($data['description'])) {
            $data['description'] = $normalize($data['description'], $saved?->description);
        }
        if (is_array($data['specification_descriptions'] ?? null)) {
            foreach ($data['specification_descriptions'] as $id => $value) {
                $data['specification_descriptions'][$id] = $normalize($value, $saved?->specification_descriptions[$id] ?? null);
            }
        }

        return $data;
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        $request->validate([
            'tdrs_id' => 'required|integer|exists:tdrs,id',
            'processes' => 'required' // Может быть массивом или JSON строкой
        ]);

        $tdrId = $request->input('tdrs_id');
        $processesInput = $request->input('processes');

        // Обрабатываем processes: может быть массивом или JSON строкой (для обратной совместимости)
        if (is_string($processesInput)) {
            $processesData = json_decode($processesInput, true);
        } else {
            $processesData = $processesInput;
        }

        if (is_array($processesData)) {
            foreach ($processesData as $index => $row) {
                if (is_array($row)) {
                    $processesData[$index] = self::normalizeDescriptionLines($row);
                }
            }
        }
        validator(['rows' => $processesData], [
            'rows.*.description' => 'nullable|string|max:'.TdrProcess::DESCRIPTION_LIMIT,
            'rows.*.specification_descriptions' => 'nullable|array',
            'rows.*.specification_descriptions.*' => 'nullable|string|max:'.TdrProcess::DESCRIPTION_LIMIT,
        ])->validate();
        if (empty($processesData)) {
            Log::warning('No processes selected', ['tdrs_id' => $tdrId]);
            return response()->json(['error' => 'No processes selected.'], 400);
        }

        // Находим запись Tdr
        $tdr = Tdr::find($tdrId);
        if (!$tdr) {
            return response()->json(['error' => 'TDR not found.'], 404);
        }

        // Получаем максимальный sort_order для данного tdr_id
        $tdr->loadMissing('component');

        $missingDescriptionRequirements = [];
        foreach ($processesData as $index => $data) {
            $processName = ProcessName::find((int) ($data['process_names_id'] ?? 0));
            if (!$processName || ($tdr->usesStandaloneEc() && $processName->hasIdentity(ProcessName::LEGACY_INTERNAL_MACHINING_NAMES))) {
                return response()->json(['error' => 'Invalid process name selected.'], 422);
            }

            $selectedProcessIds = TdrProcess::normalizeStoredProcessIds($data['processes'] ?? []);
            if (! $this->allCatalogProcessesHaveProcessNames($selectedProcessIds)) {
                return response()->json(['error' => 'Selected process specification is missing a process name.'], 422);
            }

            $missing = [];
            foreach ($selectedProcessIds as $selectedId) {
                $requirements = $this->descriptionRequirementsForTdrProcess($tdr, [$selectedId]);
                $individualDescriptions = $data['specification_descriptions'] ?? [];
                $description = array_key_exists($selectedId, $individualDescriptions)
                    ? (string) $individualDescriptions[$selectedId]
                    : (string) ($data['description'] ?? '');
                if ($requirements['requires_fig'] && stripos($description, 'FIG') === false) $missing[] = 'FIG';
                if ($requirements['requires_zone'] && stripos($description, 'ZONE') === false) $missing[] = 'ZONE';
            }
            $missing = array_values(array_unique($missing));

            if ($missing !== []) {
                $missingDescriptionRequirements[] = [
                    'row' => $index + 1,
                    'missing' => $missing,
                ];
            }
        }

        if ($missingDescriptionRequirements !== []
            && ! filter_var($request->input('confirm_incomplete_requirements', false), FILTER_VALIDATE_BOOLEAN)) {
            return response()->json([
                'error' => 'Description is missing required FIG or ZONE.',
                'incomplete_requirements' => $missingDescriptionRequirements,
            ], 422);
        }

        $ecProcessNameIdForRow = $this->getEcProcessNameId();
        $createsStandaloneEc = $ecProcessNameIdForRow && collect($processesData)->contains(
            fn (array $data) => (int) $data['process_names_id'] === (int) $ecProcessNameIdForRow
        );

        $save = function () use ($processesData, $tdrId, $ecProcessNameIdForRow, $request) {
            $tdr = Tdr::whereKey($tdrId)->lockForUpdate()->firstOrFail();
            $processesData = \App\Services\TdrMachiningSelection::coalesce($processesData);
            $maxSortOrder = TdrProcess::where('tdrs_id', $tdrId)->max('sort_order') ?? 0;

            // Счетчик для правильного расчета sort_order (учитывает дополнительные записи EC)
            $sortOrderCounter = 0;

            // ID процессов, для которых показывается EC checkbox: Machining (EC)/Machining/Machining (Blend), RIL
            $ecEligibleIds = $this->getEcEligibleProcessNameIds($tdr);

            // Сохраняем каждый процесс
            foreach ($processesData as $index => $data) {
                $selectedProcessIds = TdrProcess::normalizeStoredProcessIds($data['processes'] ?? []);
                $descriptionRequirements = $this->descriptionRequirementsForTdrProcess($tdr, $selectedProcessIds);

                $isEcEligible = in_array((int)$data['process_names_id'], $ecEligibleIds);
                $rawStandalone = $data['standalone_ec_only'] ?? false;
                $standaloneEcOnly = $rawStandalone === true
                    || $rawStandalone === 1
                    || $rawStandalone === '1'
                    || (is_string($rawStandalone) && strcasecmp($rawStandalone, 'on') === 0)
                    || (is_string($rawStandalone) && strcasecmp($rawStandalone, 'true') === 0);

                $isEcProcessName = $ecProcessNameIdForRow && (int) $data['process_names_id'] === (int) $ecProcessNameIdForRow;
                if ($standaloneEcOnly && ! $isEcProcessName) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['processes' => __('“EC only” applies only to process name EC.')]);
                }

                // A Process Name chosen explicitly as EC is always a user-managed,
                // standalone EC row. Companion EC rows are created only by the
                // Machining/RIL synchronization block below and are explicitly saved
                // with standalone_ec_only = false.
                if ($isEcProcessName) {
                    $standaloneEcOnly = true;
                }

                if ($standaloneEcOnly) {
                    $procIds = is_array($data['processes'] ?? null) ? $data['processes'] : [];
                    if (count(array_filter($procIds)) === 0) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['processes' => __('“EC only” requires at least one specification process selected.')]);
                    }
                }

                // Проверяем значение ec (может быть true, 1, "1", или отсутствовать)
                $ecValue = isset($data['ec']) ? (
                    $data['ec'] === true ||
                    $data['ec'] === 1 ||
                    $data['ec'] === '1' ||
                    $data['ec'] === 'true'
                ) : false;

                if ($isEcProcessName && $standaloneEcOnly) {
                    $ecValue = true;
                } elseif (! $isEcProcessName) {
                    // no-op: ecValue from checkbox
                } else {
                    // Правило: если в запросе только один процесс и это EC (без «только EC») — ставим ec = 1
                    if (count($processesData) === 1) {
                        $ecValue = true;
                    }
                }

                if ($tdr->usesStandaloneEc()) {
                    $ecValue = $isEcProcessName;
                } elseif ($this->isProcessNameMachiningEc((int) $data['process_names_id'])) {
                    $ecValue = true;
                }

                $isStandaloneEcRow = $isEcProcessName && $standaloneEcOnly;

                // Создаем запись процесса
                $savedProcess = \App\Services\TdrMachiningSelection::append([
                    'tdrs_id' => $tdrId,
                    'process_names_id' => $data['process_names_id'],
                    'plus_process' => $data['plus_process'] ?? null, // Дополнительные NDT process_names_id через запятую
                    'processes' => $selectedProcessIds, // массив ID для cast JSON
                    'specification_descriptions' => TdrProcess::selectedSpecificationDescriptions($selectedProcessIds, $data['specification_descriptions'] ?? []),
                    'sort_order' => $maxSortOrder + $sortOrderCounter + 1, // Устанавливаем sort_order в конец списка
                    'date_start' => null,
                    'date_finish' => null,
                    'in_traveler' => filter_var($data['in_traveler'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'traveler_group' => filter_var($data['in_traveler'] ?? false, FILTER_VALIDATE_BOOLEAN)
                        ? ((int) ($data['traveler_group'] ?? 1) ?: 1) : null,
                    'ec' => $ecValue, // Добавляем поле EC
                    'standalone_ec_only' => $isStandaloneEcRow,
                    'description' => $data['description'] ?? null, // Добавляем поле description (необязательное)
                    'requires_fig' => $descriptionRequirements['requires_fig'],
                    'requires_zone' => $descriptionRequirements['requires_zone'],
                    'notes' => $data['notes'] ?? null, // Добавляем поле notes (необязательное)
                ]);

                if ($isStandaloneEcRow) {
                    app(EcStandaloneRegister::class)->createDraft($savedProcess, $tdr, $request->user());
                }

                $selectedProcessIds = $savedProcess->processes;
                $isEcEligible = in_array((int) $savedProcess->process_names_id, $ecEligibleIds);
                $ecValue = (bool) $savedProcess->ec;

                $sortOrderCounter++;

                // Если это EC-eligible процесс (Machining/RIL) с отмеченным чекбоксом 'EC'
                if ($isEcEligible && $ecValue) {
                    // 1. Проверяем наличие ProcessName с name = 'EC'
                    $ecProcessName = ProcessName::whereIdentityName('EC')->first();

                    // Если нет - создаем запись
                    if (!$ecProcessName) {
                        try {
                            $ecProcessName = ProcessName::create([
                                'name' => 'EC',
                                'process_sheet_name' => 'EC',
                                'form_number' => 'EC',
                                'sequence_exempt' => true,
                            ]);
                        } catch (\Exception $e) {
                            Log::error('Error creating ProcessName "EC"', [
                                'error' => $e->getMessage(),
                                'trace' => $e->getTraceAsString()
                            ]);
                            // Если не удалось создать ProcessName, пропускаем создание TdrProcess для EC
                            // но продолжаем обработку других процессов
                            continue;
                        }
                    }

                    // Проверяем, что $ecProcessName был успешно получен или создан
                    if ($ecProcessName && $ecProcessName->id) {
                        // 2. Проверяем, существует ли уже запись companion EC (не «только EC») для этого компонента
                        $existingEcProcess = TdrProcess::where('tdrs_id', $tdrId)
                            ->where('process_names_id', $ecProcessName->id)
                            ->where('standalone_ec_only', false)
                            ->first();

                        try {
                            if ($existingEcProcess) {
                                // Обновляем существующую запись EC: добавляем новые процессы в JSON-массив
                                $existingProcesses = TdrProcess::normalizeStoredProcessIds($existingEcProcess->processes);
                                $newProcesses = $selectedProcessIds;

                                // Объединяем массивы и убираем дубликаты
                                $mergedProcesses = array_unique(array_merge($existingProcesses, $newProcesses));
                                $mergedProcesses = array_values($mergedProcesses); // Переиндексируем массив

                                $existingEcProcess->update([
                                    'processes' => $mergedProcesses,
                                    // Обновляем description и notes, если они переданы (опционально)
                                    // Если нужно сохранять последние значения:
                                    'description' => $data['description'] ?? $existingEcProcess->description,
                                    'notes' => $data['notes'] ?? $existingEcProcess->notes,
                                ]);

                            } else {
                                // Создаем новую запись EC, если её еще нет
                            TdrProcess::create([
                                'tdrs_id' => $tdrId,
                                'process_names_id' => $ecProcessName->id,
                                'processes' => $selectedProcessIds, // те же ID что у Machining
                                'sort_order' => $maxSortOrder + $sortOrderCounter + 1, // Следующий порядок после Machining
                                'date_start' => null,
                                'date_finish' => null,
                                'ec' => 0, // Поле ec = 0
                                'standalone_ec_only' => false,
                                'description' => $data['description'] ?? null, // Добавляем поле description (необязательное)
                                'notes' => $data['notes'] ?? null, // Добавляем поле notes (необязательное)
                            ]);

                            $sortOrderCounter++; // Увеличиваем счетчик, так как создали дополнительную запись

                            }
                        } catch (\Exception $e) {
                            Log::error('Error processing TdrProcess for EC', [
                                'tdrs_id' => $tdrId,
                                'ec_process_name_id' => $ecProcessName->id,
                                'error' => $e->getMessage(),
                                'trace' => $e->getTraceAsString()
                            ]);
                        }
                    } else {
                        Log::error('EC ProcessName not available for creating TdrProcess', [
                            'tdrs_id' => $tdrId
                        ]);
                    }
                }
            }

            // Возвращаем JSON-ответ с URL для перенаправления
            return response()->json([
                'message' => 'Processes saved successfully!',
                'redirect' => route('tdr-processes.processes', ['tdrId' => $tdrId])
            ], 200);
        };

        return $createsStandaloneEc ? EcRegisterEntry::withFormLineLock($save) : DB::transaction($save);
    }

    public function attachments(Request $request, \App\Models\Tdr $tdr)
    {
        abort_unless($request->user()->can('workorders.view', $tdr->workorder), 403);
        $data = $request->validate([
            'row' => ['required_without:traveler_group', 'integer', 'min:1'],
            'traveler_group' => ['required_without:row', 'integer', 'min:1'],
        ]);
        abort_if(isset($data['row'], $data['traveler_group']), 422);
        $query = TdrProcess::where('tdrs_id', $tdr->id)->where('ignore_row', false);
        if (isset($data['traveler_group'])) {
            $query->where('in_traveler', true)->where('traveler_group', $data['traveler_group']);
        } else {
            $query->whereKey($data['row']);
        }
        $rows = $query->orderBy('sort_order')->orderBy('id')->get();
        abort_if($rows->isEmpty(), 404);
        return view('admin.tdr-processes.attachments', [
            'current_tdr' => $tdr,
            'partPrintAttachment' => isset($data['row'])
                ? app(\App\Services\ProcessPrintAttachment::class)->forForm($rows->first()->processName, $rows) : null,
            'attachmentProcessName' => isset($data['row']) ? $rows->first()->processName : null,
            'travelerImages' => isset($data['traveler_group']) ? \App\Services\TravelerTemplateImages::forProcesses($tdr, $rows) : collect(),
            'figPagesHtml' => $this->figPagesHtmlForRows($rows, $tdr->workorder),
        ]);
    }

    public function travelForm(Request $request, $id)
    {
        $current_tdr = Tdr::with(['component', 'workorder'])->findOrFail($id);

        $workorder_id = $current_tdr->workorder_id;
        $current_wo = Workorder::find($workorder_id);

        if (!$current_wo) {
            abort(404);
        }

        $manual = Manual::findOrFail($this->getManualIdForTdr($current_tdr->id));

        $selectedVendor = $request->filled('vendor_id') ? Vendor::find((int) $request->query('vendor_id')) : null;
        $vendorName = $selectedVendor?->name ?? '';
        $travelerGroup = (int) $request->query('traveler_group', 0);

        $tdrProcesses = TdrProcess::with('processName')
            ->with('vendor')
            ->where('tdrs_id', $current_tdr->id)
            ->where('ignore_row', false)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        // Print-only choices from the other process rows in TDR; never overwrite
        // saved vendors or Quantum RO data when opening a Traveler.
        $rowVendorIds = $request->validate([
            'row_vendor_ids' => ['sometimes', 'array'],
            'row_vendor_ids.*' => ['array'],
            'row_vendor_ids.*.*' => ['integer', 'min:1'],
        ])['row_vendor_ids'] ?? [];
        $rowVendorIds = array_intersect_key($rowVendorIds, $tdrProcesses->where('in_traveler', false)->keyBy('id')->all());
        $rowVendors = Vendor::whereIn('id', collect($rowVendorIds)->flatten()->unique())->pluck('name', 'id');
        $rowVendorNames = [];
        foreach ($rowVendorIds as $rowId => $specVendors) {
            foreach ($specVendors as $specId => $vendorId) {
                if ($rowVendors->has($vendorId)) $rowVendorNames[$rowId][$specId] = $rowVendors->get($vendorId);
            }
        }

        $proces = Process::all();

        $repairNum = 'N/A';

        $formConfig = config('process_forms.travel-form', config('process_forms.tdr-processes'));

        // Match the part's own manual (it can differ from the workorder unit manual).
        $travelerTemplateNotes = \App\Models\TravelerNoteTemplate::query()
            ->where('manual_id', $this->getManualIdForTdr($current_tdr->id))
            ->where('part_number', $current_tdr->component?->part_number ?? '')
            ->whereIn('process_names_id', $tdrProcesses->pluck('process_names_id'))
            ->pluck('notes', 'process_names_id');

        // The printed table shows the entire part route. Attachments still belong
        // to the requested Traveler, not to the other processes shown for context.
        $selectedTravelerProcesses = $travelerGroup > 0
            ? $tdrProcesses->filter(fn ($row) => $row->in_traveler && (int) ($row->traveler_group ?: 1) === $travelerGroup)
            : $tdrProcesses;
        $figPagesHtml = $this->figPagesHtmlForRows($selectedTravelerProcesses, $current_wo);

        $travelerImages = \App\Services\TravelerTemplateImages::forProcesses($current_tdr, $selectedTravelerProcesses);

        return view('admin.tdr-processes.travelForm', compact(
            'travelerImages',
            'current_tdr',
            'current_wo',
            'tdrProcesses',
            'proces',
            'manual',
            'repairNum',
            'vendorName',
            'rowVendorNames',
            'travelerGroup',
            'travelerTemplateNotes',
            'formConfig',
            'figPagesHtml'
        ));
    }

    public function travelerGroupStandardForm(Request $request, $tdrId)
    {
        $current_tdr = Tdr::with(['component', 'workorder.unit'])->findOrFail($tdrId);
        $current_wo = $current_tdr->workorder;

        if (!$current_wo) {
            abort(404);
        }

        $travelerGroup = (int) $request->query('traveler_group', 0);
        if ($travelerGroup < 1) {
            abort(400, 'Traveler group is required');
        }

        $manual_id = $this->getManualIdForTdr($current_tdr->id);
        if (!$manual_id) {
            abort(404, 'Manual not found for component or workorder');
        }

        $selectedVendor = $request->filled('vendor_id')
            ? Vendor::find((int) $request->query('vendor_id'))
            : null;

        $travelerProcesses = TdrProcess::with(['tdr.component', 'processName'])
            ->where('tdrs_id', $current_tdr->id)
            ->where('ignore_row', false)
            ->where('in_traveler', true)
            ->where('traveler_group', $travelerGroup)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $groups = [];
        foreach ($travelerProcesses as $tdrProcess) {
            $processName = $tdrProcess->processName;
            if (!ProcessName::canPrintProcessForm($processName)) {
                continue;
            }

            $catalogProcessIds = TdrProcess::normalizeStoredProcessIds($tdrProcess->processes);
            if (count($catalogProcessIds) === 0) {
                continue;
            }

            $groupKey = $this->travelerStandardFormGroupKey($processName);
            if (!isset($groups[$groupKey])) {
                $displayProcessName = $this->travelerStandardFormDisplayProcessName($processName);
                $groups[$groupKey] = [
                    'process_name' => $displayProcessName,
                    'source_process_name_id' => (int) $processName->id,
                    'is_machining_merge' => ProcessName::isMachiningMachiningEcMergeMember($processName),
                    'tdr_processes' => collect(),
                ];
            }

            $groups[$groupKey]['tdr_processes']->push($tdrProcess);
        }

        if (count($groups) === 0) {
            abort(400, 'No valid processes found for this Traveler group');
        }

        $components = Component::where('manual_id', $manual_id)->get();
        $manuals = Manual::where('id', $manual_id)->get();
        $manualProcesses = \App\Services\ManualProcessVersions::printableIds([$manual_id]);
        $formsData = [];

        foreach ($groups as $group) {
            $processName = $group['process_name'];
            $groupTdrProcesses = $group['tdr_processes']->values();
            $assignedCatalogProcessIds = $groupTdrProcesses
                ->flatMap(fn (TdrProcess $tp) => TdrProcess::normalizeStoredProcessIds($tp->processes))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->filter()
                ->values()
                ->all();

            if (count($assignedCatalogProcessIds) === 0) {
                continue;
            }

            $baseData = [
                'module' => 'tdr-processes',
                'current_wo' => $current_wo,
                'components' => $components,
                'tdrs' => [$current_tdr->id],
                'manuals' => $manuals,
                'manual_id' => $manual_id,
                'process_name' => $processName,
                'selectedVendor' => $selectedVendor,
                'current_tdr' => $current_tdr,
                'component' => $current_tdr->component ?? (object) [
                    'name' => 'N/A',
                    'part_number' => 'N/A',
                    'ipl_num' => 'N/A',
                ],
                'machining_header_manual_libs' => $this->machiningHeaderManualLibsForWorkorder($processName, (int) $current_wo->id),
            ];

            if ($processName->process_sheet_name === 'NDT') {
                $ndt_ids = $this->ndtFormNameIds($processName);
                $ndt_ids_filtered = array_filter($ndt_ids);

                $ndt_processes = Process::whereIn('id', $manualProcesses)
                    ->whereIn('id', $assignedCatalogProcessIds)
                    ->whereIn('process_names_id', $ndt_ids_filtered)
                    ->get();

                $formsData[] = array_merge($baseData, [
                    'ndt_processes' => $ndt_processes,
                    'ndt_components' => $groupTdrProcesses,
                    'current_ndt_id' => $processName->id,
                ], $ndt_ids);

                continue;
            }

            $processComponentsQuery = Process::whereIn('id', $manualProcesses)
                ->whereIn('id', $assignedCatalogProcessIds);

            if ($group['is_machining_merge']) {
                $machiningMergeNameIds = ProcessName::machiningMachiningEcMergeProcessNameIds();
                $processComponentsQuery->whereIn('process_names_id', $machiningMergeNameIds);
            } else {
                $processComponentsQuery->where('process_names_id', $group['source_process_name_id']);
            }

            $process_tdr_components = collect();
            foreach ($groupTdrProcesses as $tdrProcess) {
                $filteredJson = array_values(array_filter(
                    TdrProcess::normalizeStoredProcessIds($tdrProcess->processes),
                    static fn ($pid) => in_array((int) $pid, $assignedCatalogProcessIds, true)
                ));

                if (count($filteredJson) === 0) {
                    continue;
                }

                $clone = clone $tdrProcess;
                $clone->setAttribute('processes', $filteredJson);
                $process_tdr_components->push($clone);
            }

            $formsData[] = array_merge($baseData, [
                'process_components' => $processComponentsQuery->get(),
                'process_tdr_components' => $process_tdr_components,
            ]);
        }

        if (count($formsData) === 0) {
            abort(400, 'No valid processes found');
        }

        if (count($formsData) === 1) {
            return view('admin.tdr-processes.processesForm', $formsData[0]);
        }

        return view('admin.tdr-processes.packageForms', [
            'formsData' => $formsData,
            'current_tdr' => $current_tdr,
        ]);
    }

    private function travelerStandardFormGroupKey(ProcessName $processName): string
    {
        if ($processName->process_sheet_name === 'NDT') {
            return 'SHEET:NDT';
        }

        if (ProcessName::isMachiningMachiningEcMergeMember($processName)) {
            return ProcessName::GROUP_KEY_MERGE_MACHINING_MEC;
        }

        return 'PROCESS_NAME:' . (int) $processName->id;
    }

    private function travelerStandardFormDisplayProcessName(ProcessName $processName): ProcessName
    {
        if (ProcessName::isMachiningMachiningEcMergeMember($processName)) {
            return ProcessName::machiningMachiningEcRepresentative() ?? $processName;
        }

        return $processName;
    }

    /**
     * Map printable NDT process names to the numbered fields on the NDT form.
     * Process names can include a suffix, for example "NDT-7 Ultra Sound".
     *
     * @return array<string, int|null>
     */
    private function ndtFormNameIds(?ProcessName $currentProcessName = null): array
    {
        $ids = [
            'ndt1_name_id' => null,
            'ndt2_name_id' => null,
            'ndt3_name_id' => null,
            'ndt4_name_id' => null,
            'ndt5_name_id' => null,
            'ndt6_name_id' => null,
            'ndt7_name_id' => null,
            'ndt8_name_id' => null,
        ];

        $processNames = ProcessName::query()
            ->where('print_form', true)
            ->where(function ($query) {
                $query->where('process_sheet_name', 'NDT')
                    ->orWhere(fn ($aliases) => $aliases->whereIdentityNames(['Eddy Current Test', 'BNI']));
            })
            ->get(['id', 'name', 'identity_name']);

        foreach ($processNames as $name) {
            $field = $this->ndtFormFieldForName($name->identityName());

            if ($field !== null && $ids[$field] === null) {
                $ids[$field] = $name->id;
            }
        }

        // Prefer the exact process assigned to this form when aliases share
        // the same NDT number.
        if ($currentProcessName !== null) {
            $field = $this->ndtFormFieldForName($currentProcessName->identityName());

            if ($field !== null) {
                $ids[$field] = $currentProcessName->id;
            }
        }

        return $ids;
    }

    private function ndtFormFieldForName(?string $name): ?string
    {
        $normalized = ProcessName::normalizedNameKey($name);

        if ($normalized === 'bni') {
            return 'ndt5_name_id';
        }

        if ($normalized === 'eddycurrenttest') {
            return 'ndt6_name_id';
        }

        if (preg_match('/^NDT-\s*([1-8])(?:\D|$)/i', trim((string) $name), $matches)) {
            return 'ndt' . $matches[1] . '_name_id';
        }

        return null;
    }

    public function processesForm(Request $request, $id)
    {
        // Загрузка Workorder с необходимыми отношениями
        $current_wo = Workorder::findOrFail($id);

        // Получаем все manual_id для данного workorder
        $manualIds = $this->getManualIdsForWorkorder($id);

        // Для обратной совместимости оставляем первый manual_id
        $manual_id = $manualIds[0] ?? null;

        // Получаем ID процесса из запроса
        $processes_name_id = $request->input('process_name_id');
        $process_name = ProcessName::findOrFail($processes_name_id);

        if (!ProcessName::canPrintProcessForm($process_name)) {
            return redirect()->back()->with('error', __('There is no form for this process.'));
        }

        // Получаем выбранного Vendor (если передан)
        $vendorId = $request->input('vendor_id');
        $selectedVendor = $vendorId ? Vendor::find($vendorId) : null;

        // Получаем компоненты из всех manual'ов
        $components = Component::whereIn('manual_id', $manualIds)->get();
        $tdr_ids = Tdr::where('workorder_id', $current_wo->id)->pluck('id');

        // Получаем manual processes из всех manual'ов
        $manualProcesses = \App\Services\ManualProcessVersions::printableIds($manualIds);

        // Обработка NDT формы
        if ($process_name->process_sheet_name == 'NDT') {
            $ndt_ids = $this->ndtFormNameIds($process_name);
            $ndt_ids_filtered = array_filter($ndt_ids);

            // Получаем NDT processes - ВСЕГДА включаем процессы для ndt_1 и ndt_4
            $ndt_processes = Process::whereIn('id', $manualProcesses)
                ->where(function ($query) use ($ndt_ids, $ndt_ids_filtered) {
                    if (!empty($ndt_ids_filtered)) {
                        $query->whereIn('process_names_id', $ndt_ids_filtered);
                    }
                    if (!empty($ndt_ids['ndt1_name_id'])) {
                        $query->orWhere('process_names_id', $ndt_ids['ndt1_name_id']);
                    }
                    if (!empty($ndt_ids['ndt4_name_id'])) {
                        $query->orWhere('process_names_id', $ndt_ids['ndt4_name_id']);
                    }
                })
                ->get();

            // Получаем NDT components
            $ndt_components = TdrProcess::whereIn('tdrs_id', $tdr_ids)
                ->whereIn('process_names_id', $ndt_ids_filtered)
                ->with(['tdr', 'processName'])
                ->orderBy('sort_order')
                ->get();

            return view('admin.tdr-processes.processesForm', array_merge([
                'module' => 'tdr-processes',
                'current_wo' => $current_wo,
                'components' => $components,
                'tdrs' => $tdr_ids,
                'manuals' => Manual::where('id', $manual_id)->get(),
                'process_name' => $process_name,
                'ndt_processes' => $ndt_processes,
                'ndt_components' => $ndt_components,
                'selectedVendor' => $selectedVendor,
                'machining_header_manual_libs' => $this->machiningHeaderManualLibsForWorkorder($process_name, (int) $current_wo->id),
            ], $ndt_ids));
        }

        // Обработка обычных процессов
        $process_components = Process::whereIn('id', $manualProcesses)
            ->where('process_names_id', $processes_name_id)
            ->get();

        $process_tdr_components = TdrProcess::whereIn('tdrs_id', $tdr_ids)
            ->where('process_names_id', $processes_name_id)
            ->with(['tdr', 'processName'])
            ->orderBy('sort_order')
            ->get();

        return view('admin.tdr-processes.processesForm', [
            'module' => 'tdr-processes',
            'current_wo' => $current_wo,
            'components' => $components,
            'tdrs' => $tdr_ids,
            'manuals' => Manual::where('id', $manual_id)->get(),
            'process_name' => $process_name,
            'process_components' => $process_components,
            'process_tdr_components' => $process_tdr_components,
            'manual_id' => $manual_id,
            'selectedVendor' => $selectedVendor,
            'machining_header_manual_libs' => $this->machiningHeaderManualLibsForWorkorder($process_name, (int) $current_wo->id),
        ]);
    }
    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return Application|Factory|View
     */
    public function show($id, Request $request)
    {
        // Загружаем процесс TDR со связанными данными (жадная загрузка)
        $current_tdrs_process = TdrProcess::with([
            'processName',                   // Название процесса
            'tdr.workorder.unit.manuals',    // Рабочий заказ -> агрегат ->
            // руководство
            'tdr.workorder'                 // Рабочий заказ
        ])->findOrFail($id);

        // Получаем vendor_id и (опционально) конкретный process_id из запроса
        $vendorId = $request->input('vendor_id');
        $specificProcessId = $request->input('process_id');
        if ($specificProcessId !== null && ProcessName::normalizedNameKey($current_tdrs_process->processName->identityName()) === 'usmeasurement') {
            $current_tdrs_process->processes = array_values(array_filter(
                TdrProcess::normalizeStoredProcessIds($current_tdrs_process->processes),
                fn ($pid) => (int) $pid === (int) $specificProcessId
            ));
        }
        $selectedVendor = null;
        if ($vendorId) {
            $selectedVendor = Vendor::find($vendorId);
        }

        // Получаем связанные данные через отношения
        $process_name = $current_tdrs_process->processName;
        if (!ProcessName::canPrintProcessForm($process_name)) {
            abort(404, __('There is no process form for this process.'));
        }
        $current_tdr = $current_tdrs_process->tdr;
        $current_wo = $current_tdr->workorder;
        $manual_id = $this->getManualIdForTdr($current_tdr->id);

        // Получаем компоненты и процессы из руководства
        $components = Component::where('manual_id', $manual_id)->get();
        $manualProcesses = \App\Services\ManualProcessVersions::printableIds([$manual_id]);

        // Базовые данные для представления
        $omitFormHeaderDate = $request->boolean('omit_form_header_date');

        $viewData = [
            'module' => 'tdr-processes',
            'current_wo' => $current_wo,
            'components' => $components,
            'tdrs' => [$current_tdr->id],
            'manuals' => Manual::where('id', $manual_id)->get(),
            'process_name' => $process_name,
            'manual_id' => $manual_id,
            'selectedVendor' => $selectedVendor,
            'formHeaderComponentName' => $current_tdr->component?->name,
            'formHeaderRepairOrder' => $current_tdrs_process->repair_order,
            'formHeaderDate' => $omitFormHeaderDate ? null : ($current_tdrs_process->date_start ? strtolower($current_tdrs_process->date_start->format('d M Y')) : null),
            'machining_header_manual_libs' => $this->machiningHeaderManualLibsForWorkorder($process_name, (int) $current_wo->id),
        ];

        // Fig: чертежи процесса — предлагаются к печати вслед за формой
        // (чекбокс «Print with Fig.» в тулбаре).
        $viewData['figPagesHtml'] = $this->figPagesHtmlForRows([$current_tdrs_process], $current_wo);

        // Обработка случая для NDT-форм
        if ($process_name->process_sheet_name == 'NDT') {
            $ndt_ids = $this->ndtFormNameIds($process_name);
            $ndt_ids_filtered = array_filter($ndt_ids);

            $ndt_processes = Process::whereIn('id', $manualProcesses)
                ->where(function ($query) use ($ndt_ids, $ndt_ids_filtered) {
                    if (!empty($ndt_ids_filtered)) {
                        $query->whereIn('process_names_id', $ndt_ids_filtered);
                    }
                    if (!empty($ndt_ids['ndt1_name_id'])) {
                        $query->orWhere('process_names_id', $ndt_ids['ndt1_name_id']);
                    }
                    if (!empty($ndt_ids['ndt4_name_id'])) {
                        $query->orWhere('process_names_id', $ndt_ids['ndt4_name_id']);
                    }
                })
                ->get();

            $viewData += [
                'ndt_processes' => $ndt_processes,
                'ndt_components' => collect([$current_tdrs_process->load(['tdr', 'processName'])]),
                'current_ndt_id' => $process_name->id,
            ] + $ndt_ids;

        } else {
            // Базовый набор доступных процессов для данного имени
            $processComponents = Process::whereIn('id', $manualProcesses)
                ->where('process_names_id', $process_name->id)
                ->get();

            // Если передан конкретный process_id (элемент из JSON-массива), фильтруем JSON «processes» у текущей записи
            if ($specificProcessId !== null && !ProcessName::isMachiningPrintedForm($process_name)) {
                $currentProcesses = TdrProcess::normalizeStoredProcessIds($current_tdrs_process->processes);
                $currentProcesses = array_values(array_filter($currentProcesses, function ($pid) use ($specificProcessId) {
                    return (int) $pid === (int) $specificProcessId;
                }));
                $current_tdrs_process->processes = $currentProcesses;
            }

            $viewData += [
                'process_components' => $processComponents,
                // Строго одна выбранная запись (возможно с отфильтрованным одним process_id)
                'process_tdr_components' => collect([$current_tdrs_process->load(['tdr', 'processName'])]),
            ];
        }

        return view('admin.tdr-processes.processesForm', $viewData);
    }

    /**
     * Print any number of selected rows with one exact Process Name on a single form.
     */
    public function combinedForm(Request $request, $tdrId)
    {
        $rawSelections = $request->input('selections');
        $selections = is_string($rawSelections) ? json_decode($rawSelections, true) : $rawSelections;

        if (! is_array($selections) || count($selections) < 2) {
            abort(422, 'Select at least two processes.');
        }

        $normalizedSelections = [];
        $selectionKeys = [];
        foreach ($selections as $selection) {
            if (! is_array($selection)) {
                abort(422, 'Invalid process selection.');
            }

            $tdrProcessId = filter_var($selection['tdr_process_id'] ?? null, FILTER_VALIDATE_INT);
            $processId = $selection['process_id'] ?? null;
            $processId = ($processId === null || $processId === '')
                ? null
                : filter_var($processId, FILTER_VALIDATE_INT);

            if (! $tdrProcessId || $tdrProcessId < 1 || ($processId !== null && (! $processId || $processId < 1))) {
                abort(422, 'Invalid process selection.');
            }

            $key = $tdrProcessId . ':' . ($processId ?? 'all');
            if (isset($selectionKeys[$key])) {
                abort(422, 'Duplicate process selection.');
            }
            $selectionKeys[$key] = true;
            $normalizedSelections[] = [
                'tdr_process_id' => (int) $tdrProcessId,
                'process_id' => $processId === null ? null : (int) $processId,
            ];
        }

        $current_tdr = Tdr::with(['component', 'workorder.unit.manuals'])->findOrFail($tdrId);
        $current_wo = $current_tdr->workorder;
        $manual_id = $this->getManualIdForTdr($current_tdr->id);
        if (! $current_wo || ! $manual_id) {
            abort(404, 'Manual not found for this workorder.');
        }

        $records = TdrProcess::with(['processName', 'tdr.component', 'tdr.workorder'])
            ->whereIn('id', collect($normalizedSelections)->pluck('tdr_process_id')->unique())
            ->get()
            ->keyBy('id');

        $selectedRows = collect();
        $combinedGroupKey = null;
        foreach ($normalizedSelections as $selection) {
            $source = $records->get($selection['tdr_process_id']);
            if (! $source || (int) $source->tdrs_id !== (int) $current_tdr->id) {
                abort(422, 'Every selected process must belong to this TDR.');
            }
            if (! ProcessName::canPrintProcessForm($source->processName)) {
                abort(422, 'One of the selected processes has no printable form.');
            }

            $sourceGroupKey = ProcessName::groupFormsGroupKey($source->processName);
            $combinedGroupKey ??= $sourceGroupKey;
            if ($sourceGroupKey !== $combinedGroupKey) {
                abort(422, 'Select the same Process Name, or combine Machining AT with Machining EC.');
            }

            $selectedRow = clone $source;
            $specificProcessId = $selection['process_id'];
            if ($specificProcessId !== null) {
                $storedProcessIds = TdrProcess::normalizeStoredProcessIds($source->processes);
                if (! in_array($specificProcessId, $storedProcessIds, true)) {
                    abort(422, 'Selected process is not assigned to this TDR row.');
                }

                $validProcess = Process::query()
                    ->whereKey($specificProcessId)
                    ->where('process_names_id', $source->process_names_id)
                    ->exists();
                if (! $validProcess) {
                    abort(422, 'Selected process does not match the Process Name.');
                }
                $selectedRow->processes = [$specificProcessId];
            }

            $selectedRows->push($selectedRow);
        }

        $process_name = $selectedRows->first()->processName;
        $manualProcesses = \App\Services\ManualProcessVersions::printableIds([$manual_id]);
        $selectedVendor = $request->filled('vendor_id')
            ? Vendor::find($request->integer('vendor_id'))
            : null;
        $repairOrders = $selectedRows->pluck('repair_order')
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->values();
        $formDates = $selectedRows->pluck('date_start')
            ->filter()
            ->map(fn ($date) => strtolower($date->format('d M Y')))
            ->unique()
            ->values();

        $viewData = [
            'module' => 'tdr-processes',
            'current_wo' => $current_wo,
            'components' => Component::where('manual_id', $manual_id)->get(),
            'tdrs' => [$current_tdr->id],
            'manuals' => Manual::where('id', $manual_id)->get(),
            'process_name' => $process_name,
            'manual_id' => $manual_id,
            'selectedVendor' => $selectedVendor,
            'formHeaderComponentName' => $current_tdr->component?->name,
            'formHeaderRepairOrder' => $repairOrders->implode(', '),
            'formHeaderDate' => $request->boolean('omit_form_header_date') ? null : $formDates->implode(', '),
            'machining_header_manual_libs' => $this->machiningHeaderManualLibsForWorkorder($process_name, (int) $current_wo->id),
        ];

        if ($process_name->process_sheet_name === 'NDT') {
            $ndt_ids = $this->ndtFormNameIds($process_name);
            $ndt_ids_filtered = array_filter($ndt_ids);
            $ndt_processes = Process::whereIn('id', $manualProcesses)
                ->where(function ($query) use ($ndt_ids, $ndt_ids_filtered) {
                    if (! empty($ndt_ids_filtered)) {
                        $query->whereIn('process_names_id', $ndt_ids_filtered);
                    }
                    if (! empty($ndt_ids['ndt1_name_id'])) {
                        $query->orWhere('process_names_id', $ndt_ids['ndt1_name_id']);
                    }
                    if (! empty($ndt_ids['ndt4_name_id'])) {
                        $query->orWhere('process_names_id', $ndt_ids['ndt4_name_id']);
                    }
                })
                ->get();

            $viewData += [
                'ndt_processes' => $ndt_processes,
                'ndt_components' => $selectedRows,
                'current_ndt_id' => $process_name->id,
            ] + $ndt_ids;
        } else {
            $viewData += [
                'process_components' => Process::whereIn('id', $manualProcesses)
                    ->whereIn('process_names_id', $selectedRows->pluck('process_names_id')->unique())
                    ->get(),
                'process_tdr_components' => $selectedRows,
            ];
        }

        // Fig: чертежи всех выбранных строк (общий чертёж печатается один раз)
        $viewData['figPagesHtml'] = $this->figPagesHtmlForRows($selectedRows, $current_wo);

        return view('admin.tdr-processes.processesForm', $viewData);
    }

    /**
     * Fig-страницы для печати вслед за формой: документы rule-process (и
     * Start/Finish phase rule-process) переданных строк. Дедупликация по
     * документу — чертёж, привязанный к нескольким строкам, попадает один раз.
     */
    private function figPagesHtmlForRows(iterable $rows, \App\Models\Workorder $current_wo): array
    {
        $rpIds = [];
        $phaseRpIds = [];
        foreach ($rows as $row) {
            foreach ((array) ($row->rule_process_ids ?? []) as $rid) {
                $rpIds[] = (int) $rid;
            }
            foreach ((array) ($row->phase_rule_process_ids ?? []) as $rid) {
                $phaseRpIds[] = (int) $rid;
            }
        }

        $figDocs = [];
        if (!empty($rpIds)) {
            foreach (\App\Models\ProcessDocument::where('documentable_type', \App\Models\ManualParameterRuleProcess::class)
                ->whereIn('documentable_id', array_unique($rpIds))->orderBy('sort_order')->get() as $d) {
                $figDocs[$d->id] = $d;
            }
        }
        if (!empty($phaseRpIds)) {
            foreach (\App\Models\ProcessDocument::where('documentable_type', \App\Models\MasterRulePhaseRuleProcess::class)
                ->whereIn('documentable_id', array_unique($phaseRpIds))->orderBy('sort_order')->get() as $d) {
                $figDocs['p' . $d->id] = $d;
            }
        }

        $figPagesHtml = [];
        if (!empty($figDocs)) {
            $renderer = app(\App\Services\Measurements\ProcessDocumentRenderer::class);
            foreach ($figDocs as $d) {
                // колонтитул листа — имя процесса-владельца чертежа
                $caption = $d->ownerProcessName() ?: (string) $d->title;
                foreach ($renderer->renderHtmlPages($d, $current_wo) as $figHtml) {
                    $figPagesHtml[] = ['caption' => $caption, 'html' => $figHtml];
                }
            }
        }

        return $figPagesHtml;
    }

    public function processes(Request $request, $tdrId)
    {
        // Находим запись Tdr по ID
        $current_tdr = Tdr::findOrFail($tdrId);

        // Получаем workorder_id из текущей записи Tdr
        $workorder_id = $current_tdr->workorder_id;

        // Находим связанный Workorder
        $current_wo = $workorder_id ? Workorder::find($workorder_id) : null;

        // Загружаем только процессы для текущего TDR, отсортированные по sort_order
        // Загружаем связь processName для избежания ошибок в представлении
        $tdrProcesses = TdrProcess::where('tdrs_id', $current_tdr->id)
            ->with('processName')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $proces = Process::all();

        // Получаем всех поставщиков
        $vendors = Vendor::all();

        $built = $this->buildProcessGroupsForSingleTdr($current_tdr, $tdrProcesses, $proces);
        $processGroups = $built['processGroups'];
        $totalQty = $built['totalQty'];

        $ecEligibleProcessNameIds = $this->getEcEligibleProcessNameIds($current_tdr);

        return view('admin.tdr-processes.processes',compact('current_tdr',
            'current_wo','tdrProcesses','proces','vendors','processGroups','totalQty','ecEligibleProcessNameIds'
        ));
    }

    /**
     * Return processes body partial for modal (AJAX).
     */
    public function processesBodyPartial($tdrId)
    {
        $current_tdr = Tdr::with(['workorder', 'component'])->findOrFail($tdrId);
        if ($current_tdr->isScrapped()) {
            $scrap = \Illuminate\Support\Facades\DB::table('tdr_scraps')->where('tdr_id', $current_tdr->id)
                ->whereNull('undone_at')->latest('id')->first();
            $undo = app(\App\Services\TdrUndoScrap::class)->prompt($current_tdr, $scrap, auth()->user());
            $states = json_decode($scrap?->process_states ?? '{}', true);
            $tdrScopeProcesses = $current_tdr->tdrProcesses()->with('processName')->orderBy('sort_order')->orderBy('id')->get();
            $cards = \App\Models\EcRegisterEntry::where('workorder_id', $current_tdr->workorder_id)
                ->whereIn('tdr_process_id', $tdrScopeProcesses->modelKeys())->where('type', 'CONC')
                ->withCorrespondence()->withRevisionSummary()->get()->groupBy('tdr_process_id');
            $history = json_decode($scrap?->edit_history ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            $record = $scrap ? \App\Services\TdrScrapDetails::snapshot($scrap, $tdrScopeProcesses) : null;
            $creator = $scrap?->user_id ? \App\Models\User::withTrashed()->find($scrap->user_id)?->name : null;
            $canEdit = $scrap && !$current_tdr->workorder->done_at && !$current_tdr->workorder->is_draft
                && \App\Services\TdrScrapDetails::canEdit(auth()->user(), $scrap, $current_tdr->workorder);
            $specs = $tdrScopeProcesses->flatMap(fn ($step) => TdrProcess::normalizeStoredProcessIds($step->processes));
            $proces = Process::whereKey($specs->unique()->values()->all())->get();
            return view('admin.tdr-processes.partials.scrap-history', compact(
                'current_tdr', 'tdrScopeProcesses', 'proces', 'scrap', 'states', 'undo',
                'cards', 'history', 'record', 'creator', 'canEdit'
            ));
        }
        if ($hold = \App\Services\EcRepairHold::forPart($current_tdr->id)) {
            $steps = $current_tdr->tdrProcesses()->with('processName')->orderBy('sort_order')->orderBy('id')->get();
            return view('admin.tdr-processes.partials.ec-hold', compact('current_tdr', 'hold', 'steps'));
        }
        $current_wo = $current_tdr->workorder_id ? Workorder::find($current_tdr->workorder_id) : null;
        $manual_id = $current_wo?->unit?->manual_id;
        $processNames = $this->processNamesForPart($current_tdr);
        $tdrProcesses = TdrProcess::where('tdrs_id', $current_tdr->id)->with('processName')->orderBy('sort_order')->orderBy('id')->get();
        $proces = Process::all();
        $vendors = Vendor::all();
        $ecEligibleProcessNameIds = $this->getEcEligibleProcessNameIds($current_tdr);
        $built = $this->buildProcessGroupsForSingleTdr($current_tdr, $tdrProcesses, $proces);
        $processGroups = $built['processGroups'];
        $totalQty = $built['totalQty'];
        $omitFormHeaderDate = true;

        return view('admin.tdr-processes.partials.processes-body', compact(
            'current_tdr', 'current_wo', 'tdrProcesses', 'proces', 'vendors', 'ecEligibleProcessNameIds',
            'processGroups', 'totalQty', 'omitFormHeaderDate', 'manual_id', 'processNames'
        ));
    }

    /**
     * @return array{processGroups: array, totalQty: int}
     */
    private function buildProcessGroupsForSingleTdr(Tdr $current_tdr, $tdrProcesses, $proces): array
    {
        $processGroups = [];
        $totalQty = 0;

        if ($current_tdr->component) {
            $prevGroupKey = null;
            $runCounter = 0;
            $currentRunKey = null;

            foreach ($tdrProcesses as $tdrProcess) {
                if (!$tdrProcess->processName) {
                    continue;
                }

                $processName = $tdrProcess->processName;
                if (!ProcessName::canPrintProcessForm($processName)) {
                    continue;
                }

                $groupKey = ProcessName::groupFormsGroupKey($processName, false);

                // Новый прогон если тип процесса изменился относительно предыдущего
                if ($groupKey !== $prevGroupKey) {
                    $runCounter++;
                    $currentRunKey = $groupKey . '_run_' . $runCounter;
                    $prevGroupKey = $groupKey;
                }

                if (!isset($processGroups[$currentRunKey])) {
                    if ($groupKey === ProcessName::GROUP_KEY_MERGE_MACHINING_MEC) {
                        $rep = ProcessName::machiningMachiningEcRepresentative() ?? $processName;
                        $processGroups[$currentRunKey] = [
                            'process_name' => $rep,
                            'representative_process_name_id' => $rep->id,
                            'processes_qty' => [],
                            'processes' => [],
                            'logical_unit_keys' => [],
                        ];
                    } else {
                        $processGroups[$currentRunKey] = [
                            'process_name' => $processName,
                            'representative_process_name_id' => $processName->id,
                            'processes_qty' => [],
                            'processes' => [],
                            'logical_unit_keys' => [],
                        ];
                    }
                }

                $rawProcesses = $tdrProcess->processes;
                $processData = is_array($rawProcesses) ? $rawProcesses : json_decode((string) $rawProcesses, true);
                if (!is_array($processData)) {
                    continue;
                }

                $isCombinedNdtRow = $tdrProcess->isCombinedNdtPrimaryRow();

                foreach ($processData as $processId) {
                    $process = $proces->firstWhere('id', $processId);
                    if (!$process) {
                        continue;
                    }

                    if ($isCombinedNdtRow) {
                        $processGroups[$currentRunKey]['logical_unit_keys']['ndt_combined_'.$tdrProcess->id] = true;
                    } else {
                        $processGroups[$currentRunKey]['logical_unit_keys']['pid_'.(int) $processId] = true;
                    }

                    $qty = max(1, (int) $tdrProcess->tdr->qty);
                    $processGroups[$currentRunKey]['processes_qty'][$processId] =
                        ($processGroups[$currentRunKey]['processes_qty'][$processId] ?? 0) + $qty;

                    if (!isset($processGroups[$currentRunKey]['processes'][$processId])) {
                        $processGroups[$currentRunKey]['processes'][$processId] = [
                            'id' => $processId,
                            'name' => $process->process,
                            'tdr_process_id' => $tdrProcess->id,
                            'ec' => $tdrProcess->ec ?? false,
                            'qty' => $qty,
                        ];
                    } else {
                        $processGroups[$currentRunKey]['processes'][$processId]['qty'] += $qty;
                    }

                    $totalQty += $qty;
                }
            }
        }

        foreach ($processGroups as &$group) {
            $processesQty = $group['processes_qty'];
            $group['count'] = count($group['logical_unit_keys'] ?? []);
            unset($group['logical_unit_keys']);
            $group['qty'] = array_sum($processesQty);
            $group['processes'] = array_values($group['processes']);
            unset($group['processes_qty']);
        }
        unset($group);

        return ['processGroups' => $processGroups, 'totalQty' => $totalQty];
    }

    public function travelerGroup(Request $request, $tdrId)
    {
        $validated = $request->validate([
            'process_ids' => 'required|array|min:1',
            'process_ids.*' => 'integer|exists:tdr_processes,id',
            'clear_conflicting_values' => 'sometimes|boolean',
        ]);

        $current_tdr = Tdr::findOrFail($tdrId);
        $current_tdr->assertActiveRoute();
        $ids = array_values(array_unique(array_map('intval', $validated['process_ids'])));

        $processes = TdrProcess::whereIn('id', $ids)->where('tdrs_id', $current_tdr->id)->get();
        if ($processes->count() !== count($ids)) {
            return response()->json([
                'success' => false,
                'message' => __('Invalid process selection for this part.'),
            ], 422);
        }

        if ($processes->contains(fn ($p) => (bool) $p->in_traveler)) {
            return response()->json([
                'success' => false,
                'message' => __('Selected processes must not already be in a Traveler group.'),
            ], 422);
        }

        if (
            ($request->user()?->roleIs(['Technician', 'Team Leader']) ?? false)
            && $processes->contains(fn (TdrProcess $process): bool => $process->hasAssignedExternalRo())
        ) {
            return response()->json([
                'success' => false,
                'message' => __('A process with an assigned RO can only be grouped by an Admin or Manager.'),
            ], 403);
        }

        $filledVendorIds = $processes
            ->pluck('vendor_id')
            ->filter()
            ->unique()
            ->values();

        $hasVendorConflict = $filledVendorIds->count() > 1;

        $dateFields = ['date_start', 'date_finish', 'date_promise'];
        $hasAnyDate = false;
        $hasDateConflict = false;
        foreach ($dateFields as $field) {
            $values = $processes
                ->map(fn (TdrProcess $process) => $process->{$field} ? $process->{$field}->format('Y-m-d') : null)
                ->values();

            if ($values->filter()->isNotEmpty()) {
                $hasAnyDate = true;
            }

            if ($values->uniqueStrict()->count() > 1) {
                $hasDateConflict = true;
            }
        }

        $repairOrders = $processes
            ->map(fn (TdrProcess $process) => trim((string) ($process->repair_order ?? '')))
            ->map(fn (string $value) => $value === '' ? null : $value)
            ->values();
        $hasRepairOrderConflict = $repairOrders->uniqueStrict()->count() > 1;
        $needsCleanup = $hasVendorConflict || ($hasAnyDate && $hasDateConflict) || $hasRepairOrderConflict;

        if ($needsCleanup && ! $request->boolean('clear_conflicting_values')) {
            $parts = [];
            if ($hasAnyDate && $hasDateConflict) {
                $parts[] = __('Start/Finish/ECD dates');
            }
            if ($hasRepairOrderConflict) {
                $parts[] = __('RO');
            }
            if ($hasVendorConflict) {
                $parts[] = __('Vendor');
            }

            return response()->json([
                'success' => false,
                'requires_confirmation' => true,
                'message' => __('Selected processes have different :values. They will be cleared before creating Traveler. Continue?', [
                    'values' => implode(' / ', $parts),
                ]),
            ], 409);
        }

        $sharedVendorId = $hasVendorConflict ? null : $filledVendorIds->first();
        $sharedRepairOrder = $repairOrders->filter()->uniqueStrict()->count() === 1
            ? $repairOrders->filter()->first()
            : null;

        $usedTravelerGroups = TdrProcess::query()
            ->where('tdrs_id', $current_tdr->id)
            ->where('in_traveler', true)
            ->pluck('traveler_group')
            ->map(fn ($group) => (int) ($group ?: 1))
            ->filter(fn (int $group) => $group > 0)
            ->unique()
            ->values()
            ->all();
        $travelerGroup = 1;
        while (in_array($travelerGroup, $usedTravelerGroups, true)) {
            $travelerGroup++;
        }

        $current_tdr->loadMissing(['workorder:id,number', 'component:id,part_number']);
        $processes->loadMissing('processName:id,name,identity_name');
        $beforeRows = $processes->map(static fn (TdrProcess $process): array => [
            'id' => (int) $process->id,
            'process_name' => (string) ($process->processName?->name ?? ''),
            'repair_order' => $process->repair_order,
            'vendor_id' => $process->vendor_id ? (int) $process->vendor_id : null,
            'date_start' => $process->date_start?->format('Y-m-d'),
            'date_finish' => $process->date_finish?->format('Y-m-d'),
            'date_promise' => $process->date_promise?->format('Y-m-d'),
        ])->values()->all();
        $clearedFields = array_values(array_filter([
            $hasVendorConflict ? 'vendor_id' : null,
            $hasRepairOrderConflict ? 'repair_order' : null,
            ($needsCleanup && $hasAnyDate && $hasDateConflict) ? 'date_start' : null,
            ($needsCleanup && $hasAnyDate && $hasDateConflict) ? 'date_finish' : null,
            ($needsCleanup && $hasAnyDate && $hasDateConflict) ? 'date_promise' : null,
        ]));

        DB::transaction(function () use ($ids, $travelerGroup, $needsCleanup, $hasAnyDate, $hasDateConflict, $hasRepairOrderConflict, $sharedVendorId, $sharedRepairOrder, $current_tdr, $beforeRows, $clearedFields): void {
            app(\App\Services\QuantumRoBufferApplyService::class)->queueTravelerMappingReview($current_tdr, $travelerGroup);
            $updates = [
                'in_traveler' => true,
                'traveler_group' => $travelerGroup,
                'vendor_id' => $sharedVendorId ?: null,
                'repair_order' => $hasRepairOrderConflict ? null : $sharedRepairOrder,
            ];

            if ($needsCleanup && $hasAnyDate && $hasDateConflict) {
                $updates['date_start'] = null;
                $updates['date_finish'] = null;
                $updates['date_promise'] = null;
                $updates['date_start_user_id'] = null;
                $updates['date_finish_user_id'] = null;
            }

            TdrProcess::whereIn('id', $ids)->update($updates);

            activity('tdr_traveler')
                ->causedBy(auth()->user())
                ->performedOn($current_tdr)
                ->event('traveler_created')
                ->withProperties([
                    'workorder_id' => (int) $current_tdr->workorder_id,
                    'workorder_number' => $current_tdr->workorder?->number,
                    'tdr_id' => (int) $current_tdr->id,
                    'component_id' => $current_tdr->component_id ? (int) $current_tdr->component_id : null,
                    'part_number' => $current_tdr->component?->part_number,
                    'traveler_group' => $travelerGroup,
                    'process_ids' => $ids,
                    'cleared_fields' => $clearedFields,
                    'before' => $beforeRows,
                ])
                ->log("Traveler {$travelerGroup} created");
        });

        return response()->json([
            'success' => true,
            'quantum_rebind_url' => $request->user()?->roleIs('Admin') && $request->user()->can('feature.vendor_tracking')
                ? route('tdr-processes.traveler-rebind-suggestions', ['tdrId' => $current_tdr->id, 'group' => $travelerGroup])
                : null,
        ]);
    }

    public function travelerRebindSuggestions(Request $request, $tdrId, \App\Services\QuantumRoBufferApplyService $service)
    {
        abort_unless($request->user()?->roleIs('Admin') && $request->user()->can('feature.vendor_tracking'), 403);
        $data = $request->validate(['group' => ['required', 'integer', 'min:1']]);
        $tdr = Tdr::with('workorder')->findOrFail($tdrId);
        abort_unless($request->user()->can('workorders.view', $tdr->workorder), 403);
        return response()->json(['suggestions' => $service->travelerRebindSuggestions($tdr, (int) $data['group'])]);
    }

    public function travelerUngroup(Request $request, $tdrId)
    {
        $current_tdr = Tdr::findOrFail($tdrId);
        $current_tdr->assertActiveRoute();
        $validated = $request->validate([
            'process_ids' => 'sometimes|array|min:1',
            'process_ids.*' => 'integer|exists:tdr_processes,id',
            'traveler_group' => 'sometimes|integer|min:1',
        ]);

        $query = TdrProcess::where('tdrs_id', $current_tdr->id)->where('in_traveler', true);

        if (! empty($validated['process_ids'])) {
            $groups = TdrProcess::whereIn('id', array_map('intval', $validated['process_ids']))
                ->where('tdrs_id', $current_tdr->id)
                ->where('in_traveler', true)
                ->get(['traveler_group'])
                ->map(fn (TdrProcess $process) => (int) ($process->traveler_group ?: 1))
                ->unique()
                ->values();

            if ($groups->isEmpty()) {
                return response()->json(['success' => false, 'message' => __('Select a Traveler group to ungroup.')], 422);
            }

            $query->where(function ($inner) use ($groups): void {
                $inner->whereIn('traveler_group', $groups);
                if ($groups->contains(1)) {
                    $inner->orWhereNull('traveler_group');
                }
            });
        } elseif (! empty($validated['traveler_group'])) {
            $query->where('traveler_group', (int) $validated['traveler_group']);
        }

        $current_tdr->loadMissing(['workorder:id,number', 'component:id,part_number']);
        $processes = (clone $query)
            ->with('processName:id,name,identity_name')
            ->orderBy('id')
            ->get();

        if (
            ($request->user()?->roleIs(['Technician', 'Team Leader']) ?? false)
            && $processes->contains(fn (TdrProcess $process): bool => $process->hasAssignedExternalRo())
        ) {
            return response()->json([
                'success' => false,
                'message' => __('A Traveler with an assigned RO can only be ungrouped by an Admin or Manager.'),
            ], 403);
        }

        if ($processes->isNotEmpty()) {
            $processIds = $processes->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
            $travelerGroups = $processes
                ->map(fn (TdrProcess $process) => (int) ($process->traveler_group ?: 1))
                ->unique()
                ->sort()
                ->values()
                ->all();
            $beforeRows = $processes->map(static fn (TdrProcess $process): array => [
                'id' => (int) $process->id,
                'process_name' => (string) ($process->processName?->name ?? ''),
                'traveler_group' => (int) ($process->traveler_group ?: 1),
                'repair_order' => $process->repair_order,
                'vendor_id' => $process->vendor_id ? (int) $process->vendor_id : null,
                'date_start' => $process->date_start?->format('Y-m-d'),
                'date_finish' => $process->date_finish?->format('Y-m-d'),
                'date_promise' => $process->date_promise?->format('Y-m-d'),
            ])->values()->all();

            DB::transaction(function () use ($processIds, $travelerGroups, $beforeRows, $current_tdr): void {
                TdrProcess::whereIn('id', $processIds)->update([
                    'in_traveler' => false,
                    'traveler_group' => null,
                    'date_start' => null,
                    'date_start_user_id' => null,
                ]);

                activity('tdr_traveler')
                    ->causedBy(auth()->user())
                    ->performedOn($current_tdr)
                    ->event('traveler_ungrouped')
                    ->withProperties([
                        'workorder_id' => (int) $current_tdr->workorder_id,
                        'workorder_number' => $current_tdr->workorder?->number,
                        'tdr_id' => (int) $current_tdr->id,
                        'component_id' => $current_tdr->component_id ? (int) $current_tdr->component_id : null,
                        'part_number' => $current_tdr->component?->part_number,
                        'traveler_groups' => $travelerGroups,
                        'process_ids' => $processIds,
                        'cleared_fields' => ['date_start', 'date_start_user_id'],
                        'before' => $beforeRows,
                    ])
                    ->log('Traveler ' . implode(', ', $travelerGroups) . ' ungrouped');
            });
        }

        return response()->json(['success' => true]);
    }

    public function traveler(Request $request, $tdrId)
    {
        // Находим запись Tdr по ID
        $current_tdr = Tdr::findOrFail($tdrId);

        // Получаем workorder_id из текущей записи Tdr
        $workorder_id = $current_tdr->workorder_id;

        // Находим связанный Workorder
        $current_wo = Workorder::find($workorder_id);

        $tdrProcesses = TdrProcess::with('processName')
            ->where('tdrs_id', $current_tdr->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $proces = Process::all();

        $vendors = Vendor::all();

        return view('admin.tdr-processes.traveler', compact(
            'current_tdr',
            'current_wo',
            'tdrProcesses',
            'proces',
            'vendors'
        ));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return Application|Factory|View
     */
    public function edit(Request $request, $id)
    {
        // Находим запись TdrProcess по ID
        $current_tdr_processes = TdrProcess::findOrFail($id);

        abort_if(
            $this->assignedRoStructureIsRestricted($request, $current_tdr_processes),
            403,
            __('A process with an assigned RO can only be changed by an Admin or Manager.')
        );

        $tdr_id = $current_tdr_processes->tdrs_id;

        $current_tdr = Tdr::find($tdr_id);

        // Получаем workorder_id из текущей записи Tdr
        $workorder_id = $current_tdr->workorder_id;

        // Находим связанный Workorder
        $current_wo = Workorder::find($workorder_id);

        $processNames = $this->processNamesForPart($current_tdr);

        // Получаем процессы, связанные с manual_id
        $manual_id = $current_wo->unit->manual_id ?? null;
        $processes = Process::whereHas('manualProcesses', function ($query) use ($manual_id) {
            $query->where('manual_id', $manual_id);
        })->orWhereIn('id', TdrProcess::normalizeStoredProcessIds($current_tdr_processes->processes))->get();

        // Получаем все NDT process names для дополнительного селекта
        $ndtProcessNames = ProcessName::whereIdentityName('NDT-%', 'like')->get();

        $ecEligibleProcessNameIds = $this->getEcEligibleProcessNameIds($current_tdr);

        $machiningEcRequests = MachiningEcRequests::available($current_tdr_processes, $current_tdr)
            ? app(MachiningEcRequests::class)->editorState($current_tdr_processes) : null;
        return view('admin.tdr-processes.edit', compact(
            'current_tdr',
            'current_wo',
            'current_tdr_processes',
            'processNames',
            'processes',
            'ndtProcessNames',
            'ecEligibleProcessNameIds', 'machiningEcRequests'
        ));
    }

    /**
     * Return edit form partial for modal (AJAX) or full page for iframe (?modal=1).
     */
    public function editFormPartial(Request $request, $id)
    {
        $current_tdr_processes = TdrProcess::findOrFail($id);

        abort_if(
            $this->assignedRoStructureIsRestricted($request, $current_tdr_processes),
            403,
            __('A process with an assigned RO can only be changed by an Admin or Manager.')
        );

        $current_tdr = Tdr::with(['workorder.unit', 'component'])->find($current_tdr_processes->tdrs_id);
        $current_wo = $current_tdr->workorder;
        $processNames = $this->processNamesForPart($current_tdr);
        $manual_id = $current_wo->unit->manual_id ?? null;
        $processes = Process::whereHas('manuals', fn($q) => $q->where('manual_id', $manual_id))
            ->orWhereIn('id', TdrProcess::normalizeStoredProcessIds($current_tdr_processes->processes))
            ->whereNotNull('process_names_id')
            ->whereHas('process_name')
            ->get();
        $ndtProcessNames = ProcessName::whereIdentityName('NDT-%', 'like')->get();
        $ecEligibleProcessNameIds = $this->getEcEligibleProcessNameIds($current_tdr);

        $machiningEcRequests = MachiningEcRequests::available($current_tdr_processes, $current_tdr)
            ? app(MachiningEcRequests::class)->editorState($current_tdr_processes) : null;
        $vars = compact('current_tdr', 'current_wo', 'current_tdr_processes', 'processNames', 'processes', 'ndtProcessNames',
            'ecEligibleProcessNameIds', 'machiningEcRequests');

        if ($request->query('modal')) {
            return view('admin.tdr-processes.edit-form-modal', $vars);
        }

        return view('admin.tdr-processes.partials.edit-form', $vars);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function update(Request $request, $id)
    {
        $requests = $request->validate([
            'edit_ec_requests' => ['sometimes', 'boolean'],
            'ec_request_specs' => ['sometimes', 'array'],
            'ec_request_specs.*' => ['integer', 'distinct', 'min:1'],
            'ec_append_confirmation' => ['nullable', 'string', 'regex:/^\d+:\d+$/'],
        ]);
        $editsEcRequests = $request->boolean('edit_ec_requests');
        $save = function () use ($request, $id, $requests, $editsEcRequests) {
        $tdrId = TdrProcess::findOrFail($id)->tdrs_id;
        $tdr = Tdr::whereKey($tdrId)->lockForUpdate()->firstOrFail();
        $tdr->assertActiveRoute();
        $current_tdr_processes = TdrProcess::lockForUpdate()->findOrFail($id);
        abort_if($current_tdr_processes->ec_source_machining_id, 422, 'Manage this EC request from its Machining repair or Form #120.');
        $canEditEcRequests = MachiningEcRequests::available($current_tdr_processes, $tdr);
        abort_if($editsEcRequests && !$canEditEcRequests, 422, 'EC requests can only be edited on Machining.');

        if ($this->assignedRoStructureIsRestricted($request, $current_tdr_processes)) {
            $message = __('A process with an assigned RO can only be changed by an Admin or Manager.');

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $message], 403);
            }

            return back()->with('error', $message);
        }

        // Нормализация: radio отправляет process как скаляр, валидация ожидает массив
        $processes = $request->input('processes', []);
        foreach ($processes as $i => $p) {
            if (isset($p['process']) && !is_array($p['process'])) {
                $processes[$i]['process'] = [(int) $p['process']];
            }
        }
        $request->merge(['processes' => $processes]);

        $pd0 = $request->input('processes.0', []);
        $rawStandaloneIn = $pd0['standalone_ec_only'] ?? false;
        $requestWantsStandaloneEc = $rawStandaloneIn === true
            || $rawStandaloneIn === 1
            || $rawStandaloneIn === '1'
            || (is_string($rawStandaloneIn) && strcasecmp($rawStandaloneIn, 'on') === 0)
            || (is_string($rawStandaloneIn) && strcasecmp($rawStandaloneIn, 'true') === 0);

        if (!$tdr->usesStandaloneEc() && $current_tdr_processes->standalone_ec_only && ! $requestWantsStandaloneEc) {
            if ($current_tdr_processes->in_traveler) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'processes' => __('An EC step inside Traveler cannot be removed by editing. Keep EC only selected.'),
                ]);
            }
            $tdrIdForRedirect = $current_tdr_processes->tdrs_id;
            $this->deleteTdrOperation($request, $current_tdr_processes);
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => true, 'tdrId' => $tdrIdForRedirect]);
            }

            return redirect()->route('tdr-processes.processes', ['tdrId' => $tdrIdForRedirect])
                ->with('success', 'EC-only row removed.');
        }

        // Валидация данных
        $request->merge(self::normalizeDescriptionLines(
            $request->only(['description', 'specification_descriptions']), $current_tdr_processes
        ));
        $specificationLimits = $current_tdr_processes->specificationEditLimits();
        $validated = $request->validate([
            'tdrs_id' => ['required', 'integer', 'exists:tdrs,id', \Illuminate\Validation\Rule::in([$current_tdr_processes->tdrs_id])],
            'processes' => 'required|array',
            'processes.*.process_names_id' => 'required|integer|exists:process_names,id',
            'processes.*.process' => 'required|array',
            'processes.*.process.*' => 'integer|exists:processes,id',
            'processes.*.ec' => 'nullable|boolean',
            'processes.*.plus_process' => 'nullable|string', // Дополнительные NDT process_names_id через запятую
            'description' => 'nullable|string|max:'.$current_tdr_processes->descriptionEditLimit(),
            'specification_descriptions' => 'nullable|array',
            'specification_descriptions.*' => \Illuminate\Validation\Rule::forEach(
                static function ($value, string $attribute) use ($specificationLimits) {
                    $id = substr($attribute, strlen('specification_descriptions.'));
                    $limit = $specificationLimits[$id] ?? TdrProcess::DESCRIPTION_LIMIT;

                    return ['nullable', 'string', 'max:'.$limit];
                }
            ),
            'notes' => 'nullable|string|max:255',
        ]);

        // Извлекаем данные из запроса
        $processData = $validated['processes'][0]; // Берём первый элемент массива

        // process может быть массивом (checkbox) или скаляром (radio)
        $processInput = $processData['process'] ?? [];
        $processesArray = is_array($processInput)
            ? array_map('intval', $processInput)
            : [ (int) $processInput ];

        if (! $this->allCatalogProcessesHaveProcessNames($processesArray)) {
            $msg = 'Selected process specification is missing a process name.';
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['message' => $msg, 'errors' => ['processes' => [$msg]]], 422);
            }

            return redirect()->back()->withErrors(['processes' => $msg]);
        }

        // Сохраняем старые данные ДО обновления
        $oldProcessNamesId = $current_tdr_processes->process_names_id;
        $oldProcesses = TdrProcess::normalizeStoredProcessIds($current_tdr_processes->processes);
        $newProcessNamesId = $processData['process_names_id'];
        $ecEligibleIds = $this->getEcEligibleProcessNameIds($tdr);

        $ecProcessNameId = $this->getEcProcessNameId();
        $isEcName = $ecProcessNameId && (int) $newProcessNamesId === (int) $ecProcessNameId;
        $standaloneEcRow = $isEcName && $requestWantsStandaloneEc;
        $processName = ProcessName::findOrFail($newProcessNamesId);
        if ($tdr->usesStandaloneEc()) {
            if ($processName->hasIdentity(ProcessName::LEGACY_INTERNAL_MACHINING_NAMES)
                || $isEcName !== ($current_tdr_processes->processName?->hasIdentity('EC') ?? false)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'processes' => __('Use Machining for internal work and add EC as a separate process.'),
                ]);
            }
            $standaloneEcRow = $isEcName;
        }

        if ($current_tdr_processes->in_traveler && $current_tdr_processes->standalone_ec_only && !$standaloneEcRow) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'processes' => __('An EC step inside Traveler cannot be removed by editing.'),
            ]);
        }

        if ($standaloneEcRow && count(array_filter($processesArray)) === 0) {
            $msg = __('“EC only” requires at least one specification process selected.');
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['message' => $msg, 'errors' => ['processes' => [$msg]]], 422);
            }

            return redirect()->back()->withErrors(['processes' => $msg]);
        }

        // Определяем значение EC: только для EC-eligible процессов (Machining, RIL)
        $isNewEcEligible = in_array((int)$newProcessNamesId, $ecEligibleIds);
        $ecValue = false;
        if ($isNewEcEligible) {
            $ecValue = $processData['ec'] ?? false;
        }

        if ($isEcName) {
            if ($standaloneEcRow) {
                $ecValue = true;
            } else {
                $processCount = TdrProcess::where('tdrs_id', $validated['tdrs_id'])->count();
                if ($processCount === 1) {
                    $ecValue = true;
                }
            }
        }

        if ($this->isProcessNameMachiningEc((int) $newProcessNamesId)) {
            $ecValue = true;
        }

        // Обрабатываем plus_process: если это NDT процесс, сохраняем дополнительные NDT process_names_id
        $plusProcess = null;
        if ($processName && strpos($processName->identityName(), 'NDT-') === 0) {
            $plusProcess = $processData['plus_process'] ?? null;
        }

        // Формируем данные для обновления
        $dataToUpdate = [
            'tdrs_id' => $validated['tdrs_id'],
            'process_names_id' => $processData['process_names_id'],
            'plus_process' => $plusProcess, // Дополнительные NDT process_names_id через запятую
            'processes' => array_values(TdrProcess::normalizeStoredProcessIds($processesArray)), // cast модели сам кодирует JSON
            'ec' => $ecValue, // Используем вычисленное значение EC
            'standalone_ec_only' => $standaloneEcRow,
            'description' => $request->has('description') ? $validated['description'] : $current_tdr_processes->description,
        ];

        // Notes используется только в Traveler. Скрытое/отключённое поле не должно
        // стирать ранее сохранённую заметку при редактировании печатного процесса.
        if ($request->has('notes')) {
            $dataToUpdate['notes'] = $validated['notes'] ?? null;
        }

        // Обновляем запись
        $dataToUpdate['specification_descriptions'] = TdrProcess::selectedSpecificationDescriptions(
            $processesArray,
            array_replace($current_tdr_processes->specification_descriptions ?? [], $validated['specification_descriptions'] ?? [])
        );
        $oldKind = \App\Services\TdrMachiningSelection::kind(ProcessName::find($oldProcessNamesId));
        $newKind = \App\Services\TdrMachiningSelection::kind($processName);
        if ($oldKind && $newKind) $dataToUpdate['ec'] = $ecValue = $newKind === 'EC';
        if ($canEditEcRequests && (!$editsEcRequests || !$processName->hasIdentity('Machining'))) {
            MachiningEcRequests::guardRepairs($current_tdr_processes, $processName->hasIdentity('Machining') ? $processesArray : []);
        }
        abort_if($editsEcRequests && !$processName->hasIdentity('Machining'), 422, 'EC requests can only be edited on Machining.');
        $current_tdr_processes->update($dataToUpdate);
        if ($editsEcRequests) {
            $current_tdr_processes->setRelation('processName', $processName);
            app(MachiningEcRequests::class)->sync($current_tdr_processes, $tdr,
                array_map('intval', $requests['ec_request_specs'] ?? []), $request->user(), $requests['ec_append_confirmation'] ?? null);
        }

        // Обработка EC записи при обновлении EC-eligible процесса (Machining, RIL)
        $isOldEcEligible = in_array((int)$oldProcessNamesId, $ecEligibleIds);

        // Ordinary Traveler edits preserve its explicit steps. An intentional
        // AT/EC variant change also synchronizes the undated linked EC operation.
        if (!$tdr->usesStandaloneEc() && $oldKind && $newKind && ($oldKind !== $newKind || !$current_tdr_processes->in_traveler)) {
            \App\Services\TdrMachiningEc::sync($current_tdr_processes, $oldProcesses);
        } elseif (!$current_tdr_processes->in_traveler && ($isOldEcEligible || $isNewEcEligible)) {
            $this->handleEcProcessOnEcEligibleUpdate(
                $validated['tdrs_id'],
                $oldProcessNamesId,
                $newProcessNamesId,
                $oldProcesses,
                $processesArray,
                $ecEligibleIds,
                $ecValue
            );
        }

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json(['success' => true, 'tdrId' => $validated['tdrs_id']]);
        }
        return redirect()->route('tdr-processes.processes', ['tdrId' => $validated['tdrs_id']])
            ->with('success', 'TDR for Component updated successfully');
        };

        return $editsEcRequests ? EcRegisterEntry::withFormLineLock($save) : DB::transaction($save);
    }


    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function destroy(Request $request, $tdr_process)
    {
        // Получаем tdrId из запроса
        $tdrId = request('tdrId');
        $processToRemove = request('process'); // Значение, которое нужно удалить

        // Находим запись Tdr
        $tdr = Tdr::find($tdrId);
        if (!$tdr) {
            return redirect()->back()->with('error', 'TDR not found.');
        }

        // Находим запись по ID
        $tdrProcess = TdrProcess::findOrFail($tdr_process);
        $standalone = EcStandaloneRegister::isStandaloneProcess($tdrProcess);
        abort_if($standalone && $tdrProcess->tdrs_id !== $tdr->id, 422, 'This EC belongs to another TDR part.');

        $block = $this->processDeletionBlock($request, $tdrProcess);
        if ($block !== null) {
            [$status, $message] = $block;
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $message], $status);
            }

            return redirect()->back()->with('error', $message);
        }

        $ecEligibleIds = $this->getEcEligibleProcessNameIds($tdr);

        // Проверяем, является ли удаляемая запись EC-eligible процессом (Machining, RIL)
        $isEcEligible = in_array((int)$tdrProcess->process_names_id, $ecEligibleIds);

        // Сохраняем процессы удаляемой записи для последующего удаления из EC
        $processesToRemoveFromEC = null;
        if ($isEcEligible) {
            $processesToRemoveFromEC = TdrProcess::normalizeStoredProcessIds($tdrProcess->processes);
        }

        $processData = TdrProcess::normalizeStoredProcessIds($tdrProcess->processes);

        $jsonResponse = fn() => $request->wantsJson() || $request->ajax()
            ? response()->json(['success' => true])
            : redirect()->route('tdrs.processes', ['workorder_id' => $tdr->workorder->id])->with('success', 'Process deleted successfully.');

        // Если processes пустой, удаляем всю запись
        if (count($processData) === 0) {
            $this->deleteTdrOperation($request, $tdrProcess);
            $isMachining = in_array((int)$tdrProcess->process_names_id, $this->getEcEligibleProcessNameIds());
            if ($isMachining && $processesToRemoveFromEC) {
                $this->handleEcProcessOnMachiningDelete($tdrId, $processesToRemoveFromEC);
            }
            return $jsonResponse();
        }

        // Machining is one visual row containing several specifications.
        // Its row-level Delete has no individual specification to remove.
        $deleteWholeRow = ! $request->filled('process')
            && ($standalone || ProcessName::isMachiningPrintedForm($tdrProcess->processName));
        if (count($processData) === 1 || $deleteWholeRow) {
            $this->deleteTdrOperation($request, $tdrProcess);
            if ($isEcEligible && $processesToRemoveFromEC) {
                $this->handleEcProcessOnEcEligibleDelete($tdrId, $processesToRemoveFromEC);
            }
            return $jsonResponse();
        }

        // Удаляем значение из массива (приводим типы к int для сравнения)
        $processData = array_filter($processData, function ($process) use ($processToRemove) {
            return (int)$process !== (int)$processToRemove;
        });

        if (MachiningEcRequests::available($tdrProcess, $tdr)) {
            MachiningEcRequests::guardRepairs($tdrProcess, array_values($processData));
        }
        $tdrProcess->processes = array_values($processData);
        $tdrProcess->save();

        if ($isEcEligible && $processesToRemoveFromEC) {
            $this->handleEcProcessOnEcEligibleDelete($tdrId, $processesToRemoveFromEC);
        }

        return $jsonResponse();
    }

    public function destroySelected(Request $request, Tdr $tdr)
    {
        $data = $request->validate([
            'rows' => ['required', 'array'],
            'rows.*' => ['required', 'array:tdr_process_id,specification_id'],
            'rows.*.tdr_process_id' => ['required', 'integer', 'min:1'],
            'rows.*.specification_id' => ['nullable', 'integer', 'min:1'],
        ]);

        DB::transaction(function () use ($request, $tdr, $data): void {
            Tdr::whereKey($tdr->id)->lockForUpdate()->firstOrFail();
            $processes = $tdr->tdrProcesses()->with('processName')->reorder('id')->lockForUpdate()->get()->keyBy('id');
            $selections = collect($data['rows'])->groupBy('tdr_process_id');
            $ecNameId = (int) $this->getEcProcessNameId();
            $remaining = [];

            foreach ($selections as $id => $rows) {
                $process = $processes->get($id);
                abort_if(!$process?->processName, 422, __('A selected process row is no longer available for this part. Refresh the table.'));

                $block = $this->processDeletionBlock($request, $process);
                if ($block !== null) {
                    abort($block[0], $block[1]);
                }

                $specifications = TdrProcess::normalizeStoredProcessIds($process->processes);
                $selected = $rows->map(fn (array $row) => isset($row['specification_id']) ? (int) $row['specification_id'] : null)
                    ->uniqueStrict()->values()->all();
                $wholeRow = $specifications === []
                    || (int) $process->process_names_id === $ecNameId
                    || ProcessName::isMachiningPrintedForm($process->processName)
                    || (str_starts_with((string) $process->processName->identityName(), 'NDT-') && !empty($process->plus_process));

                $validSelection = $wholeRow ? $selected === [null]
                    : !in_array(null, $selected, true) && array_diff($selected, $specifications) === [];
                abort_unless($validSelection, 422, __('A selected specification has changed. Refresh the table.'));
                $remaining[$id] = $wholeRow ? [] : array_values(array_diff($specifications, $selected));
            }

            if (!$tdr->usesStandaloneEc()) {
                $remaining = $this->includeSelectedDeletionEcUpdates($request, $processes, $remaining, $ecNameId);
            }
            foreach ($remaining as $id => $specifications) {
                $process = $processes->get($id);
                if ($specifications === []) {
                    $this->deleteTdrOperation($request, $process);
                } else {
                    $process->update([
                        'processes' => $specifications,
                        'specification_descriptions' => $process->specification_descriptions === null ? null
                            : TdrProcess::selectedSpecificationDescriptions($specifications, $process->specification_descriptions),
                    ]);
                }
            }
        });

        return response()->noContent();
    }

    private function deleteTdrOperation(Request $request, TdrProcess $process): void
    {
        $machining = $process->processName?->hasIdentity('Machining') ?? false;
        if (!$machining && !EcStandaloneRegister::isStandaloneProcess($process)) {
            $process->delete();
            return;
        }

        DB::transaction(function () use ($request, $process, $machining): void {
            $tdr = Tdr::whereKey($process->tdrs_id)->lockForUpdate()->firstOrFail();
            $locked = $tdr->tdrProcesses()->whereKey($process->id)->lockForUpdate()->firstOrFail();
            abort_unless($machining ? $locked->processName?->hasIdentity('Machining') : EcStandaloneRegister::isStandaloneProcess($locked),
                422, 'This process changed. Reload the process list.');
            if ($block = $this->processDeletionBlock($request, $locked)) {
                abort($block[0], $block[1]);
            }
            if ($machining) {
                MachiningEcRequests::guardRepairs($locked, []);
            } else {
                app(EcStandaloneRegister::class)->archiveDraftFromTdr($locked, $request->user());
            }
            abort_unless($locked->delete(), 422, 'The process could not be removed.');
        });
    }

    private function processDeletionBlock(Request $request, TdrProcess $process): ?array
    {
        if ($this->assignedRoStructureIsRestricted($request, $process)) {
            return [403, __('A process with an assigned RO can only be deleted by an Admin or Manager.')];
        }

        return $process->in_traveler
            ? [422, __('Cannot delete a process that is part of a Traveler group. UnGroup first.')]
            : null;
    }

    private function includeSelectedDeletionEcUpdates(Request $request, Collection $processes, array $remaining, int $ecNameId): array
    {
        $companions = $processes->filter(fn (TdrProcess $process) => (int) $process->process_names_id === $ecNameId && !$process->standalone_ec_only);
        if ($companions->isEmpty()) {
            return $remaining;
        }

        $eligibleIds = $this->getEcEligibleProcessNameIds();
        $sources = $processes->filter(fn (TdrProcess $process) => in_array((int) $process->process_names_id, $eligibleIds));
        $remainingSources = $sources->filter(fn (TdrProcess $process) => ($remaining[$process->id] ?? null) !== []);
        $sourceSpecifications = $remainingSources->map(fn (TdrProcess $process) =>
            $remaining[$process->id] ?? TdrProcess::normalizeStoredProcessIds($process->processes)
        );
        $remainingSpecifications = $sourceSpecifications->flatten()->all();
        $removedSpecifications = $sources->only(array_keys($remaining))->flatMap(fn (TdrProcess $process) =>
            array_values(array_diff(TdrProcess::normalizeStoredProcessIds($process->processes), $remaining[$process->id]))
        )->all();
        $obsolete = array_diff($removedSpecifications, $remainingSpecifications);

        foreach ($companions as $process) {
            $specifications = TdrProcess::normalizeStoredProcessIds($process->processes);
            $keep = array_values(array_diff($specifications, $obsolete));
            $removeCompanion = $removedSpecifications !== [] && ($remainingSources->isEmpty() || ($specifications !== [] && $keep === []));

            if (array_key_exists($process->id, $remaining)) {
                if ($remainingSources->isNotEmpty() && !$removeCompanion) {
                    $matchingSourceIds = $sourceSpecifications->filter(fn (array $ids) => array_intersect($ids, $keep) !== [])->keys();
                    $linked = $matchingSourceIds->isEmpty() ? $remainingSources : $remainingSources->only($matchingSourceIds->all());
                    $names = $linked->map(fn (TdrProcess $source) => $source->processName?->name ?? __('Process #:id', ['id' => $source->id]))
                        ->unique()->implode(', ');
                    abort(response()->json([
                        'message' => __('EC is still linked to :processes. Uncheck the EC box in the Traveler column to delete the other selected rows.', ['processes' => $names]),
                        'ec_row_id' => $process->id,
                        'linked_rows' => $linked->map(fn (TdrProcess $source) => [
                            'process_id' => $source->id,
                            'specification_ids' => array_values(array_intersect($sourceSpecifications->get($source->id), $keep)),
                        ])->values()->all(),
                    ], 422));
                }
            } elseif ($removeCompanion) {
                abort(response()->json([
                    'message' => __('This selection also requires removing the linked EC row. Check the EC box in the Traveler column and try again.'),
                    'ec_row_id' => $process->id,
                ], 422));
            } elseif ($keep !== $specifications) {
                $block = $this->processDeletionBlock($request, $process);
                if ($block !== null) {
                    abort($block[0], $block[1]);
                }
                $remaining[$process->id] = $keep;
            }
        }

        return $remaining;
    }

    /**
     * Обрабатывает запись EC при обновлении EC-eligible процесса (Machining, RIL)
     *
     * @param int $tdrId ID компонента
     * @param int $oldProcessNamesId Старый process_names_id
     * @param int $newProcessNamesId Новый process_names_id
     * @param array $oldProcesses Старые процессы
     * @param array $newProcesses Новые процессы
     * @param array $ecEligibleIds ID процессов с EC checkbox (Machining, RIL)
     * @param bool $ecChecked Отмечен ли чекбокс EC
     */


    private function handleEcProcessOnEcEligibleUpdate(
        $tdrId,
        $oldProcessNamesId,
        $newProcessNamesId,
        $oldProcesses,
        $newProcesses,
        array $ecEligibleIds,
        $ecChecked = false
    ) {
        $ecProcessNameId = $this->getEcProcessNameId();
        if (!$ecProcessNameId) {
            Log::warning('EC ProcessName not found when updating EC-eligible process', ['tdrs_id' => $tdrId]);
            return;
        }

        $isOldEcEligible = in_array((int)$oldProcessNamesId, $ecEligibleIds);
        $isNewEcEligible = in_array((int)$newProcessNamesId, $ecEligibleIds);

        // Вариант C: Тип процесса изменился (с другого на EC-eligible) и чекбокс EC отмечен
        // Обрабатываем ПЕРЕД поиском существующей EC записи, так как её может не быть
        if (!$isOldEcEligible && $isNewEcEligible && $ecChecked) {
            // Проверяем, существует ли уже запись companion EC для этого компонента
            $ecProcess = TdrProcess::where('tdrs_id', $tdrId)
                ->where('process_names_id', $ecProcessNameId)
                ->where('standalone_ec_only', false)
                ->first();

            if ($ecProcess) {
                // Обновляем существующую запись EC: добавляем новые процессы
                $ecProcesses = TdrProcess::normalizeStoredProcessIds($ecProcess->processes);
                $mergedProcesses = array_unique(array_merge($ecProcesses, TdrProcess::normalizeStoredProcessIds($newProcesses)));
                $mergedProcesses = array_values($mergedProcesses);

                $ecProcess->update(['processes' => $mergedProcesses]);

            } else {
                // Создаем новую запись EC
                $maxSortOrder = TdrProcess::where('tdrs_id', $tdrId)->max('sort_order') ?? 0;

                TdrProcess::create([
                    'tdrs_id' => $tdrId,
                    'process_names_id' => $ecProcessNameId,
                    'processes' => array_values(TdrProcess::normalizeStoredProcessIds($newProcesses)),
                    'sort_order' => $maxSortOrder + 1,
                    'date_start' => null,
                    'date_finish' => null,
                    'ec' => 0,
                    'standalone_ec_only' => false,
                    'description' => null,
                    'notes' => null,
                ]);

            }
            return; // Выходим, так как уже обработали случай создания/обновления EC
        }

        // Находим запись companion EC для этого компонента (для вариантов A и B)
        $ecProcess = TdrProcess::where('tdrs_id', $tdrId)
            ->where('process_names_id', $ecProcessNameId)
            ->where('standalone_ec_only', false)
            ->first();

        if (!$ecProcess) {
            return; // Нет EC записи - ничего не делаем (для вариантов A и B)
        }

        $ecProcesses = TdrProcess::normalizeStoredProcessIds($ecProcess->processes);

        // Вариант A: Тип процесса не изменился (остался EC-eligible)
        if ($isOldEcEligible && $isNewEcEligible) {
            // Заменяем старые процессы на новые в EC
            foreach ($oldProcesses as $oldProcessId) {
                $index = array_search((int)$oldProcessId, array_map('intval', $ecProcesses));
                if ($index !== false) {
                    // Если старый процесс есть в EC, заменяем на новый (если есть)
                    if (!empty($newProcesses)) {
                        $ecProcesses[$index] = $newProcesses[0]; // Заменяем первый старый на первый новый
                    } else {
                        // Если новых процессов нет, удаляем старый
                        unset($ecProcesses[$index]);
                    }
                }
            }

            // Добавляем новые процессы, которых еще нет в EC
            foreach ($newProcesses as $newProcessId) {
                if (!in_array((int)$newProcessId, array_map('intval', $ecProcesses))) {
                    $ecProcesses[] = $newProcessId;
                }
            }

            $ecProcesses = array_values(array_unique($ecProcesses));

            if (empty($ecProcesses)) {
                // Если EC пуст, удаляем запись
                $ecProcess->delete();
            } else {
                $ecProcess->update(['processes' => $ecProcesses]);
            }
        }
        // Вариант B: Тип процесса изменился (с EC-eligible на другой)
        elseif ($isOldEcEligible && !$isNewEcEligible) {
            // Удаляем старые процессы из EC
            foreach ($oldProcesses as $oldProcessId) {
                $ecProcesses = array_filter($ecProcesses, function($id) use ($oldProcessId) {
                    return (int)$id !== (int)$oldProcessId;
                });
            }
            $ecProcesses = array_values($ecProcesses);

            // Проверяем, остались ли ещё EC-eligible процессы (Machining / RIL и т.д.) на этом TDR
            $remainingEcEligible = TdrProcess::where('tdrs_id', $tdrId)
                ->whereIn('process_names_id', $ecEligibleIds)
                ->get();

            if ($remainingEcEligible->isEmpty() || empty($ecProcesses)) {
                // Если нет больше Machining (EC) ИЛИ EC пуст - удаляем запись EC
                $ecProcess->delete();
            } else {
                // Обновляем запись EC
                $ecProcess->update(['processes' => $ecProcesses]);
            }
        }
    }

    /**
     * Обрабатывает запись EC при удалении EC-eligible процесса (Machining, RIL)
     *
     * @param int $tdrId ID компонента
     * @param array $processesToRemove Процессы, которые нужно удалить из EC записи
     */
    private function handleEcProcessOnEcEligibleDelete($tdrId, $processesToRemove)
    {
        $ecProcessNameId = $this->getEcProcessNameId();
        if (!$ecProcessNameId) {
            Log::warning('EC ProcessName not found when deleting EC-eligible process', ['tdrs_id' => $tdrId]);
            return;
        }

        // Только companion EC (строка «только EC» с standalone не трогаем)
        $ecProcesses = TdrProcess::where('tdrs_id', $tdrId)
            ->where('process_names_id', $ecProcessNameId)
            ->where('standalone_ec_only', false)
            ->get();

        if ($ecProcesses->isEmpty()) {
            return;
        }

        // Если найдено несколько записей companion EC, объединяем их в первую
        if ($ecProcesses->count() > 1) {
            Log::warning('Multiple companion EC process records found during delete, merging them', [
                'tdrs_id' => $tdrId,
                'count' => $ecProcesses->count(),
            ]);

            $allEcProcesses = [];
            foreach ($ecProcesses as $ecProc) {
                $proc = TdrProcess::normalizeStoredProcessIds($ecProc->processes);
                $allEcProcesses = array_merge($allEcProcesses, $proc);
            }
            $allEcProcesses = array_values(array_unique($allEcProcesses));

            $ecProcess = $ecProcesses->first();
            $ecProcess->update(['processes' => $allEcProcesses]);

            foreach ($ecProcesses->skip(1) as $duplicateEc) {
                $duplicateEc->delete();
            }
        } else {
            $ecProcess = $ecProcesses->first();
        }

        // Получаем текущие процессы из EC записи
        $ecProcessesArray = TdrProcess::normalizeStoredProcessIds($ecProcess->processes);

        // Удаляем процессы, которые были в удаленном EC-eligible процессе
        $remainingProcesses = array_filter($ecProcessesArray, function ($processId) use ($processesToRemove) {
            return !in_array((int)$processId, array_map('intval', $processesToRemove));
        });
        $remainingProcesses = array_values($remainingProcesses);

        $ecEligibleIds = $this->getEcEligibleProcessNameIds();
        $remainingEcEligibleProcesses = TdrProcess::where('tdrs_id', $tdrId)
            ->whereIn('process_names_id', $ecEligibleIds)
            ->get();

        // Если это был последний EC-eligible процесс, удаляем EC запись полностью
        if ($remainingEcEligibleProcesses->isEmpty()) {
            $ecProcess->delete();
        } else {
            // Обновляем EC запись: удаляем процессы из удаленного Machining
            if (empty($remainingProcesses)) {
                // Если не осталось процессов, удаляем EC запись
                $ecProcess->delete();
            } else {
                // Обновляем процессы в EC записи
                $ecProcess->update([
                    'processes' => array_values($remainingProcesses),
                ]);
            }
        }
    }

    /**
     * Update the order of processes
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateOrder(Request $request)
    {
        $validated = $request->validate([
            'process_ids' => ['required', 'array', 'min:1'],
            'process_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'merge_token' => ['nullable', 'string', 'size:64'],
        ]);
        try {
            $processIds = array_map('intval', $validated['process_ids']);

            if (!is_array($processIds) || empty($processIds)) {
                return response()->json(['success' => false, 'message' => 'Invalid process IDs'], 400);
            }

            // Проверяем, что все процессы принадлежат одному TDR
            $tdrProcesses = TdrProcess::whereIn('id', $processIds)->get();
            if ($tdrProcesses->isEmpty()) {
                return response()->json(['success' => false, 'message' => 'No processes found'], 404);
            }
            if ($tdrProcesses->count() !== count($processIds)) {
                return response()->json(['success' => false, 'message' => 'The process list changed. Reload it before reordering.'], 409);
            }

            // Получаем уникальные TDR ID из процессов
            $tdrIds = $tdrProcesses->pluck('tdrs_id')->unique();
            if ($tdrIds->count() > 1) {
                return response()->json(['success' => false, 'message' => 'Processes must belong to the same TDR'], 400);
            }

            $tdrId = $tdrIds->first();

            // Обновляем порядок процессов в транзакции
            return DB::transaction(function() use ($processIds, $tdrId, $request) {
                $tdr = Tdr::whereKey($tdrId)->lockForUpdate()->firstOrFail();
                $tdr->assertActiveRoute();
                $current = TdrProcess::with('processName')->where('tdrs_id', $tdrId)->orderBy('id')->lockForUpdate()->get();
                $visibleIds = $current->filter(fn ($row) => !$row->ignore_row && $row->processName)->pluck('id')->all();
                if (array_diff($visibleIds, $processIds)) {
                    return response()->json(['success' => false, 'message' => 'The process list changed. Reload it before reordering.'], 409);
                }
                if (count(array_intersect($processIds, $current->pluck('id')->all())) !== count($processIds)) {
                    return response()->json(['success' => false, 'message' => 'The process list changed. Reload it before reordering.'], 409);
                }
                $groups = $current->sortBy([['sort_order', 'asc'], ['id', 'asc']])
                    ->filter(fn ($row) => (bool) $row->in_traveler)
                    ->groupBy(fn ($row) => (int) ($row->traveler_group ?: 1));
                foreach ($groups as $members) {
                    $memberIds = $members->pluck('id')->all();
                    $start = array_search($memberIds[0], $processIds, true);
                    // Reorder the assembled Traveler only as a whole, with its step order intact.
                    if ($start === false || array_slice($processIds, $start, count($memberIds)) !== $memberIds) {
                        return response()->json(['success' => false, 'message' => 'Move the whole Traveler without changing its internal process order. Reload the process list and try again.'], 409);
                    }
                }
                $mergeService = \App\Services\TdrMachiningSelection::class;
                $plan = $mergeService::reorderPlan($current, $processIds);
                $removed = [];
                if ($plan) {
                    $byId = $current->keyBy('id');
                    $prepared = array_map(function ($ids) use ($byId, $mergeService) {
                        $rows = collect($ids)->map(fn ($id) => $byId[$id]);
                        return [$rows, $mergeService::reorderAttributes($rows)];
                    }, $plan);
                    $token = hash_hmac('sha256', json_encode([$processIds, $current->map->getRawOriginal()->all(), $plan]), (string) config('app.key'));
                    if (!hash_equals($token, (string) $request->input('merge_token', ''))) {
                        return response()->json(['success' => false, 'confirmation_required' => true,
                            'merge_token' => $token, 'merge_groups' => $plan,
                            'message' => 'Moving these rows together will merge adjacent Machining into one TDR record, keeping all specifications and descriptions. EC takes priority over AT. Continue?'], 409);
                    }
                    foreach ($prepared as [$rows, $attributes]) {
                        array_push($removed, ...$mergeService::mergeReordered($rows, $attributes));
                    }
                }
                $processIds = array_values(array_diff($processIds, $removed));
                foreach ($processIds as $index => $processId) {
                    TdrProcess::where('id', $processId)
                             ->where('tdrs_id', $tdrId) // Дополнительная проверка безопасности
                             ->update(['sort_order' => $index + 1]);
                }
                foreach ($plan as $ids) {
                    $source = TdrProcess::findOrFail($ids[0]);
                    if (!$tdr->usesStandaloneEc() && $mergeService::kind($source->processName) === 'EC') {
                        \App\Services\TdrMachiningEc::sync($source, $source->processes);
                    }
                }
                return response()->json(['success' => true, 'message' => 'Order updated successfully', 'merged' => $removed !== [], 'removed_ids' => $removed]);
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Error updating order: ' . $e->getMessage()], 500);
        }
    }

    private function assignedRoStructureIsRestricted(Request $request, TdrProcess $process): bool
    {
        return ($request->user()?->roleIs(['Technician', 'Team Leader']) ?? false)
            && $process->hasAssignedExternalRo();
    }


    public function updateDate(\Illuminate\Http\Request $request, \App\Models\TdrProcess $tdrProcess)
    {
        if (!$tdrProcess->hasAssignedExternalRo() || $request->has('date_start')) {
            $tdrProcess->tdr?->assertActiveRoute();
        }
        $isAjax = $request->ajax()
            || $request->expectsJson()
            || $request->header('X-Requested-With') === 'XMLHttpRequest';

        $v = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'date_start'  => ['nullable', 'date'],
            'date_finish' => ['nullable', 'date'],
            'date_promise' => ['nullable', 'date'],
        ]);

        // 1) Обычная валидация (формат дат)
        if ($v->fails()) {
            if ($isAjax) {
                return response()->json([
                    'success' => false,
                    'errors'  => $v->errors(),
                ], 422);
            }
            return back()->withErrors($v)->withInput();
        }

        $data = $v->validated();

        $fromPaintIndex = $request->boolean('from_paint_index');
        if ($fromPaintIndex) {
            $tdrProcess->loadMissing(['tdr', 'processName']);
            abort_unless($tdrProcess->tdr !== null
                && (int) $tdrProcess->tdr->workorder_id === $request->integer('paint_workorder_id')
                && strtolower(trim((string) $tdrProcess->processName?->identityName())) === 'paint',
                422, 'This Paint row no longer matches the selected workorder. Reload Paint and try again.');
        }

        $isExactEc = $this->isExactEcProcess($tdrProcess);
        if ($isExactEc && (array_key_exists('date_start', $data) || array_key_exists('date_finish', $data))) {
            $message = 'Edit EC dates in the EC register.';
            if ($isAjax) {
                return response()->json(['success' => false, 'message' => $message], 422);
            }

            return back()->withErrors(['date' => $message]);
        }

        if ($tdrProcess->in_traveler) {
            return $this->updateTravelerProcessDateFields($request, $tdrProcess, $data, $isAjax);
        }

        app(\App\Services\PaintFinishAccess::class)->authorizeUpdate(auth()->user(), [$tdrProcess], $data);

        if ($isExactEc && ! ($request->user()?->isSystemAdmin() || $request->user()?->hasAnyRole('Admin|Manager'))) {
            if ($isAjax) {
                return response()->json(['success' => false, 'message' => 'Only Manager/Admin can edit the EC promise date.'], 403);
            }
            abort(403);
        }

        $allowsManualDateEditing = $this->allowsManualDateEditing($tdrProcess) || $isExactEc;

        if (! $allowsManualDateEditing
            && ! $this->userCanBypassProcessSequence()
            && ($errors = app(ProcessSequenceGuard::class)->validateTdrProcessDateUpdate($tdrProcess, $data))) {
            if ($isAjax) {
                return response()->json(['success' => false, 'errors' => $errors], 422);
            }

            return back()->withErrors($errors)->withInput();
        }

        if (! $allowsManualDateEditing) {
            $currentStart = $tdrProcess->date_start ? $tdrProcess->date_start->format('Y-m-d') : null;
            $effectiveStart = array_key_exists('date_start', $data)
                ? ($data['date_start'] ?: null)
                : $currentStart;

            if (! empty($data['date_finish']) && ! $effectiveStart) {
                $errors = [
                    'date_finish' => ['The start date must be filled in before setting the end date.'],
                ];

                if ($isAjax) {
                    return response()->json(['success' => false, 'errors' => $errors], 422);
                }

                return back()->withErrors($errors)->withInput();
            }

            if (! empty($data['date_finish']) && $effectiveStart
                && Carbon::parse($data['date_finish'])->lt(Carbon::parse($effectiveStart))) {
                $errors = ['date_finish' => ['The end date cannot be earlier than the start date.']];

                if ($isAjax) {
                    return response()->json(['success' => false, 'errors' => $errors], 422);
                }

                return back()->withErrors($errors)->withInput();
            }
        }

        $fromMachiningIndex = (int) $request->input('from_machining_index', 0) === 1;
        $oldStart = $tdrProcess->date_start ? $tdrProcess->date_start->format('Y-m-d') : null;
        $oldFinish = $tdrProcess->date_finish ? $tdrProcess->date_finish->format('Y-m-d') : null;
        $oldPromise = $tdrProcess->date_promise ? $tdrProcess->date_promise->format('Y-m-d') : null;
        $authId = auth()->id();
        $editorName = $this->dateEditorName();
        $nextProcessForNotification = app(ProcessSequenceGuard::class)->nextAfterTdrProcess($tdrProcess);

        // 4) Обновляем только те поля, которые реально пришли в запросе
        if (array_key_exists('date_start', $data)) {
            $nextStart = $data['date_start'] ?: null;
            $tdrProcess->date_start = $nextStart;
            if ($oldStart !== $nextStart) {
                $tdrProcess->date_start_user_id = $authId;
                $tdrProcess->date_start_user = $editorName;
            }

            // если старт очистили — логично очистить и finish,
            // чтобы не осталось "конец без начала"
            if (empty($data['date_start'])) {
                if (! $allowsManualDateEditing) {
                    $tdrProcess->date_finish = null;
                    if ($oldFinish !== null) {
                        $tdrProcess->date_finish_user_id = $authId;
                        $tdrProcess->date_finish_user = $editorName;
                    }
                }
                if ($fromMachiningIndex) {
                    $tdrProcess->working_steps_count = null;
                    MachiningWorkStep::query()->where('tdr_process_id', $tdrProcess->id)->delete();
                }
            }
        }

        if ($fromMachiningIndex && (int) ($tdrProcess->working_steps_count ?? 0) >= 1 && array_key_exists('date_finish', $data)) {
            if ($isAjax) {
                return response()->json([
                    'success' => false,
                    'errors' => ['date_finish' => ['Use work step rows to set finish when steps are enabled.']],
                ], 422);
            }

            return back()->withErrors(['date_finish' => 'Use work step rows.'])->withInput();
        }

        if (array_key_exists('date_finish', $data)) {
            $nextFinish = $data['date_finish'] ?: null;
            $tdrProcess->date_finish = $nextFinish;
            if ($oldFinish !== $nextFinish) {
                $tdrProcess->date_finish_user_id = $authId;
                $tdrProcess->date_finish_user = $editorName;
            }
        }

        if (array_key_exists('date_promise', $data)) {
            $tdrProcess->date_promise = $data['date_promise'] ?: null;
        }

        // фиксируем пользователя
        app(ManualDateRepairOrderSync::class)->sync($tdrProcess, $allowsManualDateEditing);

        $tdrProcess->user_id = $authId;

        $tdrProcess->save();

        $this->logTdrProcessDateChange(
            $request,
            $tdrProcess,
            [
                'date_start' => $oldStart,
                'date_finish' => $oldFinish,
                'date_promise' => $oldPromise,
            ],
            [
                'date_start' => $tdrProcess->date_start ? $tdrProcess->date_start->format('Y-m-d') : null,
                'date_finish' => $tdrProcess->date_finish ? $tdrProcess->date_finish->format('Y-m-d') : null,
                'date_promise' => $tdrProcess->date_promise ? $tdrProcess->date_promise->format('Y-m-d') : null,
            ],
            $data,
            $fromPaintIndex ? 'paint_index' : ($fromMachiningIndex ? 'machining_index' : 'tdr_process_update_date'),
            [
                'auto_cleared_finish' => array_key_exists('date_start', $data)
                    && empty($data['date_start'])
                    && $oldFinish !== null
                    && ($tdrProcess->date_finish ? $tdrProcess->date_finish->format('Y-m-d') : null) === null,
            ]
        );

        $newFinishForNotification = $tdrProcess->date_finish ? $tdrProcess->date_finish->format('Y-m-d') : null;
        if ($oldFinish === null && $newFinishForNotification !== null) {
            app(ProcessSequenceNotifier::class)->notifyReady($nextProcessForNotification, $tdrProcess);
        }

        // §4 gates: the finished row is a gate anchor (is_gate on its rule
        // process) → the technician must record the verdict and rebuild.
        $gateReached = false;
        if ($oldFinish === null && $newFinishForNotification !== null) {
            $gateRpIds = array_map('intval', (array) ($tdrProcess->rule_process_ids ?? []));
            if (!empty($gateRpIds)) {
                $gateReached = \App\Models\ManualParameterRuleProcess::whereIn('id', $gateRpIds)
                    ->where('is_gate', true)
                    ->exists();
            }
        }

        if ($fromPaintIndex) {
            $newStart = $tdrProcess->date_start ? $tdrProcess->date_start->format('Y-m-d') : null;
            $newFinish = $tdrProcess->date_finish ? $tdrProcess->date_finish->format('Y-m-d') : null;

            $startChanged = $oldStart !== $newStart;
            $finishChanged = $oldFinish !== $newFinish;

            if ($startChanged || $finishChanged) {
                $tdrProcess->loadMissing(['tdr.workorder', 'tdr.component', 'processName']);

                activity('paint_date_change')
                    ->causedBy(auth()->user())
                    ->performedOn($tdrProcess)
                    ->event('updated')
                    ->withProperties([
                        'workorder_id' => (int) ($tdrProcess->tdr?->workorder_id ?? 0),
                        'workorder_number' => (int) ($tdrProcess->tdr?->workorder?->number ?? 0),
                        'tdr_id' => (int) ($tdrProcess->tdrs_id ?? 0),
                        'tdr_process_id' => (int) $tdrProcess->id,
                        'process_name' => (string) ($tdrProcess->processName?->name ?? ''),
                        'detail_part_number' => (string) ($tdrProcess->tdr?->component?->part_number ?? ''),
                        'old' => [
                            'date_start' => $oldStart,
                            'date_finish' => $oldFinish,
                        ],
                        'new' => [
                            'date_start' => $newStart,
                            'date_finish' => $newFinish,
                        ],
                    ])
                    ->log('Paint date updated');
            }
        }

        if ($fromMachiningIndex) {
            $newStart = $tdrProcess->date_start ? $tdrProcess->date_start->format('Y-m-d') : null;
            $newFinish = $tdrProcess->date_finish ? $tdrProcess->date_finish->format('Y-m-d') : null;

            $startChanged = $oldStart !== $newStart;
            $finishChanged = $oldFinish !== $newFinish;

            if ($startChanged || $finishChanged) {
                $tdrProcess->loadMissing(['tdr.workorder', 'tdr.component', 'processName']);

                activity('machining_date_change')
                    ->causedBy(auth()->user())
                    ->performedOn($tdrProcess)
                    ->event('updated')
                    ->withProperties([
                        'workorder_id' => (int) ($tdrProcess->tdr?->workorder_id ?? 0),
                        'workorder_number' => (int) ($tdrProcess->tdr?->workorder?->number ?? 0),
                        'tdr_id' => (int) ($tdrProcess->tdrs_id ?? 0),
                        'tdr_process_id' => (int) $tdrProcess->id,
                        'process_name' => (string) ($tdrProcess->processName?->name ?? ''),
                        'detail_part_number' => (string) ($tdrProcess->tdr?->component?->part_number ?? ''),
                        'old' => [
                            'date_start' => $oldStart,
                            'date_finish' => $oldFinish,
                        ],
                        'new' => [
                            'date_start' => $newStart,
                            'date_finish' => $newFinish,
                        ],
                    ])
                    ->log('Machining date updated');
            }
        }

        $paintQueueDequeued = $fromPaintIndex
            && app(PaintQueue::class)->removeIfCompleted((int) $tdrProcess->tdr->workorder_id);

        if ($fromMachiningIndex) {
            $tdrProcess->loadMissing('tdr');
            $workorderId = (int) ($tdrProcess->tdr?->workorder_id ?? 0);

            if ($workorderId > 0) {
                $freshWo = Workorder::query()->find($workorderId);
                if ($freshWo !== null) {
                    app(MachiningWorkorderQueueRelease::class)->releaseIfFullyClosed($freshWo);
                }
            }
        }

        if ($isAjax) {
            $tdrProcess->loadMissing(['dateStartUpdatedBy:id,name,selection_name_order', 'dateFinishUpdatedBy:id,name,selection_name_order']);

            return response()->json([
                'success'               => true,
                'user'                  => auth()->user()->selection_name ?? 'system',
                'date_start'            => $tdrProcess->date_start ? $tdrProcess->date_start->format('Y-m-d') : null,
                'date_finish'           => $tdrProcess->date_finish ? $tdrProcess->date_finish->format('Y-m-d') : null,
                'date_promise'          => $tdrProcess->date_promise ? $tdrProcess->date_promise->format('Y-m-d') : null,
                'repair_order'          => $tdrProcess->repair_order,
                'date_start_user'       => $tdrProcess->dateStartUpdatedBy?->selection_name ?: $tdrProcess->date_start_user,
                'date_finish_user'      => $tdrProcess->dateFinishUpdatedBy?->selection_name ?: $tdrProcess->date_finish_user,
                'paint_queue_changed'   => $paintQueueDequeued,
                'gate_reached'          => $gateReached,
            ], 200);
        }

        return back()->with('success', 'Process dates updated');
    }


    private function updateTravelerProcessDateFields(Request $request, TdrProcess $tdrProcess, array $data, bool $isAjax)
    {
        if (! array_key_exists('date_start', $data) && ! array_key_exists('date_finish', $data) && ! array_key_exists('date_promise', $data)) {
            if ($isAjax) {
                return response()->json(['success' => false, 'message' => 'No date fields'], 422);
            }

            return back()->withErrors(['date' => 'No date fields'])->withInput();
        }

        $travelerGroup = (int) ($tdrProcess->traveler_group ?: 1);

        $tdr = Tdr::query()->find((int) $tdrProcess->tdrs_id);
        if (! $this->userCanBypassProcessSequence()
            && $tdr
            && ($errors = app(ProcessSequenceGuard::class)->validateTravelerGroupDateUpdate($tdr, $travelerGroup, $data))) {
            if ($isAjax) {
                return response()->json(['success' => false, 'errors' => $errors], 422);
            }

            return back()->withErrors($errors)->withInput();
        }

        $processes = TdrProcess::query()
            ->where('tdrs_id', (int) $tdrProcess->tdrs_id)
            ->where('in_traveler', true)
            ->where(function ($query) use ($travelerGroup): void {
                $query->where('traveler_group', $travelerGroup);
                if ($travelerGroup === 1) {
                    $query->orWhereNull('traveler_group');
                }
            })
            ->orderBy('id')
            ->get();

        if ($processes->isEmpty()) {
            if ($isAjax) {
                return response()->json(['success' => false, 'message' => 'No traveler processes'], 422);
            }

            abort(404);
        }

        app(\App\Services\PaintFinishAccess::class)->authorizeUpdate(auth()->user(), $processes, $data, true);

        $currentStart = $processes
            ->map(fn (TdrProcess $process) => $process->date_start ? $process->date_start->format('Y-m-d') : null)
            ->filter()
            ->sort()
            ->first();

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

        if (! empty($data['date_finish']) && $effectiveStart && Carbon::parse($data['date_finish'])->lt(Carbon::parse($effectiveStart))) {
            $errors = ['date_finish' => ['The end date cannot be earlier than the start date.']];
            if ($isAjax) {
                return response()->json(['success' => false, 'errors' => $errors], 422);
            }

            return back()->withErrors($errors)->withInput();
        }

        $uid = auth()->id();
        $editorName = $this->dateEditorName();
        $wasClosed = $processes->every(fn (TdrProcess $process): bool => ! empty($process->date_finish));
        $nextProcessForNotification = $tdr
            ? app(ProcessSequenceGuard::class)->nextAfterTravelerGroup($tdr, $travelerGroup)
            : null;

        DB::transaction(function () use ($processes, $data, $uid, $editorName, $request): void {
            foreach ($processes as $process) {
                $oldStart = $process->date_start ? $process->date_start->format('Y-m-d') : null;
                $oldFinish = $process->date_finish ? $process->date_finish->format('Y-m-d') : null;
                $oldPromise = $process->date_promise ? $process->date_promise->format('Y-m-d') : null;

                if (array_key_exists('date_start', $data)) {
                    $nextStart = $data['date_start'] ?: null;
                    $process->date_start = $nextStart;
                    if ($oldStart !== $nextStart) {
                        $process->date_start_user_id = $uid;
                        $process->date_start_user = $editorName;
                    }

                    if ($nextStart === null) {
                        $process->date_finish = null;
                        if ($oldFinish !== null) {
                            $process->date_finish_user_id = $uid;
                            $process->date_finish_user = $editorName;
                        }
                    }
                }

                if (array_key_exists('date_finish', $data)) {
                    $nextFinish = $data['date_finish'] ?: null;
                    $process->date_finish = $nextFinish;
                    if ($oldFinish !== $nextFinish) {
                        $process->date_finish_user_id = $uid;
                        $process->date_finish_user = $editorName;
                    }
                }

                if (array_key_exists('date_promise', $data)) {
                    $process->date_promise = $data['date_promise'] ?: null;
                }

                $process->user_id = $uid;
                $process->save();

                $this->logTdrProcessDateChange(
                    $request,
                    $process,
                    [
                        'date_start' => $oldStart,
                        'date_finish' => $oldFinish,
                        'date_promise' => $oldPromise,
                    ],
                    [
                        'date_start' => $process->date_start ? $process->date_start->format('Y-m-d') : null,
                        'date_finish' => $process->date_finish ? $process->date_finish->format('Y-m-d') : null,
                        'date_promise' => $process->date_promise ? $process->date_promise->format('Y-m-d') : null,
                    ],
                    $data,
                    'traveler_process_update_date',
                    [
                        'traveler_group' => (int) ($process->traveler_group ?: 1),
                        'auto_cleared_finish' => array_key_exists('date_start', $data)
                            && empty($data['date_start'])
                            && $oldFinish !== null
                            && ($process->date_finish ? $process->date_finish->format('Y-m-d') : null) === null,
                    ]
                );
            }
        });

        $leader = TdrProcess::query()
            ->where('tdrs_id', (int) $tdrProcess->tdrs_id)
            ->where('in_traveler', true)
            ->where(function ($query) use ($travelerGroup): void {
                $query->where('traveler_group', $travelerGroup);
                if ($travelerGroup === 1) {
                    $query->orWhereNull('traveler_group');
                }
            })
            ->with(['dateStartUpdatedBy:id,name,selection_name_order', 'dateFinishUpdatedBy:id,name,selection_name_order'])
            ->orderBy('id')
            ->first();

        if (! $wasClosed && $processes->fresh()->every(fn (TdrProcess $process): bool => ! empty($process->date_finish))) {
            app(ProcessSequenceNotifier::class)->notifyReady($nextProcessForNotification, $leader ?? $tdrProcess);
        }

        if ($isAjax) {
            return response()->json([
                'success'          => true,
                'user'             => auth()->user()->selection_name ?? 'system',
                'date_start'       => $leader?->date_start ? $leader->date_start->format('Y-m-d') : null,
                'date_finish'      => $leader?->date_finish ? $leader->date_finish->format('Y-m-d') : null,
                'date_promise'     => $leader?->date_promise ? $leader->date_promise->format('Y-m-d') : null,
                'date_start_user'  => $leader?->dateStartUpdatedBy?->selection_name ?: $leader?->date_start_user,
                'date_finish_user' => $leader?->dateFinishUpdatedBy?->selection_name ?: $leader?->date_finish_user,
            ], 200);
        }

        return back()->with('success', 'Traveler dates updated');
    }

    /**
     * Даты для группы Traveler (все tdr_processes с in_traveler у одного TDR) — main, правая панель.
     */
    public function updateTravelerGroupDates(Request $request, Tdr $tdr)
    {
        $isAjax = $request->ajax()
            || $request->expectsJson()
            || $request->header('X-Requested-With') === 'XMLHttpRequest';
        $travelerGroup = (int) $request->input('traveler_group', $request->query('traveler_group', 0));

        $processes = TdrProcess::query()
            ->where('tdrs_id', (int) $tdr->id)
            ->where('in_traveler', true)
            ->when($travelerGroup > 0, fn ($query) => $query->where('traveler_group', $travelerGroup))
            ->orderBy('id')
            ->get();

        if ($processes->isEmpty()) {
            if ($isAjax) {
                return response()->json(['success' => false, 'message' => 'No traveler processes'], 422);
            }

            abort(404);
        }

        $v = Validator::make($request->all(), [
            'date_start'  => ['nullable', 'date'],
            'date_finish' => ['nullable', 'date'],
            'date_promise' => ['nullable', 'date'],
        ]);

        if ($v->fails()) {
            if ($isAjax) {
                return response()->json([
                    'success' => false,
                    'errors'  => $v->errors(),
                ], 422);
            }

            return back()->withErrors($v)->withInput();
        }

        $data = $v->validated();

        if (! array_key_exists('date_start', $data) && ! array_key_exists('date_finish', $data) && ! array_key_exists('date_promise', $data)) {
            if ($isAjax) {
                return response()->json(['success' => false, 'message' => 'No date fields'], 422);
            }

            return back()->withErrors(['date' => 'No date fields'])->withInput();
        }

        app(\App\Services\PaintFinishAccess::class)->authorizeUpdate(auth()->user(), $processes, $data, true);

        if (! $this->userCanBypassProcessSequence()
            && ($errors = app(ProcessSequenceGuard::class)->validateTravelerGroupDateUpdate($tdr, $travelerGroup, $data))) {
            if ($isAjax) {
                return response()->json(['success' => false, 'errors' => $errors], 422);
            }

            return back()->withErrors($errors)->withInput();
        }

        return DB::transaction(function () use ($data, $tdr, $isAjax, $processes, $travelerGroup) {
            $uid = auth()->id();
            $editorName = $this->dateEditorName();
            $wasClosed = $processes->every(fn (TdrProcess $process): bool => ! empty($process->date_finish));
            $nextProcessForNotification = app(ProcessSequenceGuard::class)->nextAfterTravelerGroup($tdr, $travelerGroup);

            if (array_key_exists('date_start', $data)) {
                $newStart = $data['date_start'] !== null && $data['date_start'] !== ''
                    ? $data['date_start']
                    : null;

                $fresh = TdrProcess::query()
                    ->where('tdrs_id', (int) $tdr->id)
                    ->where('in_traveler', true)
                    ->when($travelerGroup > 0, fn ($query) => $query->where('traveler_group', $travelerGroup))
                    ->orderBy('id')
                    ->get();

                foreach ($fresh as $p) {
                    $oldStart = $p->date_start ? $p->date_start->format('Y-m-d') : null;
                    $oldFinish = $p->date_finish ? $p->date_finish->format('Y-m-d') : null;
                    $p->date_start = $newStart;
                    if ($oldStart !== $newStart) {
                        $p->date_start_user_id = $uid;
                        $p->date_start_user = $editorName;
                    }
                    if ($newStart === null) {
                        $p->date_finish = null;
                        if ($oldFinish !== null) {
                            $p->date_finish_user_id = $uid;
                            $p->date_finish_user = $editorName;
                        }
                    }
                    $p->user_id = $uid;
                    $p->save();

                    $this->logTdrProcessDateChange(
                        $request,
                        $p,
                        [
                            'date_start' => $oldStart,
                            'date_finish' => $oldFinish,
                            'date_promise' => $p->date_promise ? $p->date_promise->format('Y-m-d') : null,
                        ],
                        [
                            'date_start' => $p->date_start ? $p->date_start->format('Y-m-d') : null,
                            'date_finish' => $p->date_finish ? $p->date_finish->format('Y-m-d') : null,
                            'date_promise' => $p->date_promise ? $p->date_promise->format('Y-m-d') : null,
                        ],
                        $data,
                        'traveler_group_update_date',
                        [
                            'traveler_group' => $travelerGroup,
                            'auto_cleared_finish' => $newStart === null && $oldFinish !== null,
                        ]
                    );
                }
            }

            if (array_key_exists('date_finish', $data)) {
                $fresh = TdrProcess::query()
                    ->where('tdrs_id', (int) $tdr->id)
                    ->where('in_traveler', true)
                    ->when($travelerGroup > 0, fn ($query) => $query->where('traveler_group', $travelerGroup))
                    ->orderBy('id')
                    ->get();

                $finishVal = $data['date_finish'] !== null && $data['date_finish'] !== ''
                    ? $data['date_finish']
                    : null;

                $starts = $fresh->map(static function (TdrProcess $p) {
                    return $p->date_start ? $p->date_start->format('Y-m-d') : null;
                })->filter()->values();

                $effectiveStart = $starts->isNotEmpty() ? $starts->sort()->first() : null;

                if ($finishVal !== null && $finishVal !== '' && ($effectiveStart === null || $effectiveStart === '')) {
                    $errors = [
                        'date_finish' => ['The start date must be filled in before setting the end date.'],
                    ];
                    if ($isAjax) {
                        return response()->json(['success' => false, 'errors' => $errors], 422);
                    }

                    return back()->withErrors($errors)->withInput();
                }

                if ($finishVal !== null && $finishVal !== '' && $effectiveStart) {
                    if (Carbon::parse($finishVal)->lt(Carbon::parse($effectiveStart))) {
                        $errors = [
                            'date_finish' => ['The end date cannot be earlier than the start date.'],
                        ];
                        if ($isAjax) {
                            return response()->json(['success' => false, 'errors' => $errors], 422);
                        }

                        return back()->withErrors($errors)->withInput();
                    }
                }

                foreach ($fresh as $p) {
                    $oldStart = $p->date_start ? $p->date_start->format('Y-m-d') : null;
                    $oldFinish = $p->date_finish ? $p->date_finish->format('Y-m-d') : null;
                    $oldPromise = $p->date_promise ? $p->date_promise->format('Y-m-d') : null;
                    $nextFinish = ($finishVal === null || $finishVal === '') ? null : $finishVal;
                    $p->date_finish = $nextFinish;
                    if ($oldFinish !== $nextFinish) {
                        $p->date_finish_user_id = $uid;
                        $p->date_finish_user = $editorName;
                    }
                    $p->user_id = $uid;
                    $p->save();

                    $this->logTdrProcessDateChange(
                        $request,
                        $p,
                        [
                            'date_start' => $oldStart,
                            'date_finish' => $oldFinish,
                            'date_promise' => $oldPromise,
                        ],
                        [
                            'date_start' => $p->date_start ? $p->date_start->format('Y-m-d') : null,
                            'date_finish' => $p->date_finish ? $p->date_finish->format('Y-m-d') : null,
                            'date_promise' => $p->date_promise ? $p->date_promise->format('Y-m-d') : null,
                        ],
                        $data,
                        'traveler_group_update_date',
                        ['traveler_group' => $travelerGroup]
                    );
                }
            }

            if (array_key_exists('date_promise', $data)) {
                $promiseVal = $data['date_promise'] !== null && $data['date_promise'] !== ''
                    ? $data['date_promise']
                    : null;

                $fresh = TdrProcess::query()
                    ->where('tdrs_id', (int) $tdr->id)
                    ->where('in_traveler', true)
                    ->when($travelerGroup > 0, fn ($query) => $query->where('traveler_group', $travelerGroup))
                    ->orderBy('id')
                    ->get();

                foreach ($fresh as $p) {
                    $oldStart = $p->date_start ? $p->date_start->format('Y-m-d') : null;
                    $oldFinish = $p->date_finish ? $p->date_finish->format('Y-m-d') : null;
                    $oldPromise = $p->date_promise ? $p->date_promise->format('Y-m-d') : null;
                    $p->date_promise = $promiseVal;
                    $p->user_id = $uid;
                    $p->save();

                    $this->logTdrProcessDateChange(
                        $request,
                        $p,
                        [
                            'date_start' => $oldStart,
                            'date_finish' => $oldFinish,
                            'date_promise' => $oldPromise,
                        ],
                        [
                            'date_start' => $p->date_start ? $p->date_start->format('Y-m-d') : null,
                            'date_finish' => $p->date_finish ? $p->date_finish->format('Y-m-d') : null,
                            'date_promise' => $p->date_promise ? $p->date_promise->format('Y-m-d') : null,
                        ],
                        $data,
                        'traveler_group_update_date',
                        ['traveler_group' => $travelerGroup]
                    );
                }
            }

            if ($isAjax) {
                $leader = TdrProcess::query()
                    ->where('tdrs_id', (int) $tdr->id)
                    ->where('in_traveler', true)
                    ->when($travelerGroup > 0, fn ($query) => $query->where('traveler_group', $travelerGroup))
                    ->with(['dateStartUpdatedBy:id,name,selection_name_order', 'dateFinishUpdatedBy:id,name,selection_name_order'])
                    ->orderBy('id')
                    ->first();

                if (! $wasClosed) {
                    $freshClosed = TdrProcess::query()
                        ->where('tdrs_id', (int) $tdr->id)
                        ->where('in_traveler', true)
                        ->when($travelerGroup > 0, fn ($query) => $query->where('traveler_group', $travelerGroup))
                        ->get()
                        ->every(fn (TdrProcess $process): bool => ! empty($process->date_finish));

                    if ($freshClosed) {
                        app(ProcessSequenceNotifier::class)->notifyReady($nextProcessForNotification, $leader);
                    }
                }

                return response()->json([
                    'success'          => true,
                    'user'             => auth()->user()->selection_name ?? 'system',
                    'date_start'       => $leader?->date_start ? $leader->date_start->format('Y-m-d') : null,
                    'date_finish'      => $leader?->date_finish ? $leader->date_finish->format('Y-m-d') : null,
                    'date_promise'     => $leader?->date_promise ? $leader->date_promise->format('Y-m-d') : null,
                    'date_start_user'  => $leader?->dateStartUpdatedBy?->selection_name ?: $leader?->date_start_user,
                    'date_finish_user' => $leader?->dateFinishUpdatedBy?->selection_name ?: $leader?->date_finish_user,
                ], 200);
            }

            return back()->with('success', 'Traveler dates updated');
        });
    }

    /**
     * Генерирует многостраничную страницу из выбранных форм процессов
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $tdrId
     * @return Application|Factory|View
     */
    public function packageForms(Request $request, $tdrId)
    {
        // Находим запись Tdr по ID
        $current_tdr = Tdr::with('component')->findOrFail($tdrId);
        $current_wo = $current_tdr->workorder;

        // Получаем выбранные процессы из запроса
        $processesInput = $request->input('processes');
        $selectedProcesses = is_string($processesInput)
            ? json_decode($processesInput, true)
            : $processesInput;

        if (empty($selectedProcesses) || !is_array($selectedProcesses)) {
            abort(400, 'No processes selected');
        }

        $manual_id = $this->getManualIdForTdr($tdrId);
        if (!$manual_id) {
            abort(404, 'Manual not found for component or workorder');
        }

        $components = Component::where('manual_id', $manual_id)->get();
        $manualProcesses = \App\Services\ManualProcessVersions::printableIds([$manual_id]);

        // Массив для хранения данных всех форм
        $formsData = [];

        foreach ($selectedProcesses as $selectedProcess) {
            $tdrProcessId = $selectedProcess['tdr_process_id'] ?? null;
            $processId = $selectedProcess['process_id'] ?? null;
            $vendorId = $selectedProcess['vendor_id'] ?? null;

            if (!$tdrProcessId || !$processId) {
                continue;
            }

            // Загружаем TdrProcess
            $tdrProcess = TdrProcess::with([
                'processName',
                'tdr.workorder.unit.manuals',
                'tdr.workorder'
            ])->find($tdrProcessId);

            if (!$tdrProcess || $tdrProcess->tdrs_id != $tdrId) {
                continue;
            }

            $process_name = $tdrProcess->processName;
            if (!ProcessName::canPrintProcessForm($process_name)) {
                continue;
            }
            $selectedVendor = $vendorId ? Vendor::find($vendorId) : null;

            // Базовые данные для формы
            $formData = [
                'module' => 'tdr-processes',
                'current_wo' => $current_wo,
                'components' => $components,
                'tdrs' => [$current_tdr->id],
                'manuals' => Manual::where('id', $manual_id)->get(),
                'process_name' => $process_name,
                'manual_id' => $manual_id,
                'selectedVendor' => $selectedVendor,
                'current_tdr' => $current_tdr,
                'machining_header_manual_libs' => $this->machiningHeaderManualLibsForWorkorder($process_name, (int) $current_wo->id),
            ];

            // Обработка NDT форм
            if ($process_name && $process_name->process_sheet_name == 'NDT') {
                $ndt_ids = $this->ndtFormNameIds($process_name);
                $ndt_ids_filtered = array_filter($ndt_ids);

                $ndt_processes = Process::whereIn('id', $manualProcesses)
                    ->where(function ($query) use ($ndt_ids, $ndt_ids_filtered) {
                        if (!empty($ndt_ids_filtered)) {
                            $query->whereIn('process_names_id', $ndt_ids_filtered);
                        }
                        if (!empty($ndt_ids['ndt1_name_id'])) {
                            $query->orWhere('process_names_id', $ndt_ids['ndt1_name_id']);
                        }
                        if (!empty($ndt_ids['ndt4_name_id'])) {
                            $query->orWhere('process_names_id', $ndt_ids['ndt4_name_id']);
                        }
                    })
                    ->get();

                // Фильтруем processes по конкретному process_id
                $currentProcesses = TdrProcess::normalizeStoredProcessIds($tdrProcess->processes);
                $currentProcesses = array_values(array_filter($currentProcesses, function($pid) use ($processId) {
                    return (int)$pid === (int)$processId;
                }));
                $tdrProcess->processes = $currentProcesses;

                $formData += [
                    'ndt_processes' => $ndt_processes,
                    'ndt_components' => collect([$tdrProcess->load(['tdr', 'processName'])]),
                    'current_ndt_id' => $process_name->id,
                ] + $ndt_ids;
            } else {
                // Обработка обычных процессов
                $processComponents = Process::whereIn('id', $manualProcesses)
                    ->where('process_names_id', $process_name->id)
                    ->get();

                // Фильтруем processes по конкретному process_id
                $currentProcesses = TdrProcess::normalizeStoredProcessIds($tdrProcess->processes);
                $currentProcesses = array_values(array_filter($currentProcesses, function ($pid) use ($processId) {
                    return (int) $pid === (int) $processId;
                }));
                $tdrProcess->processes = $currentProcesses;

                $formData += [
                    'process_components' => $processComponents,
                    'process_tdr_components' => collect([$tdrProcess->load(['tdr', 'processName'])]),
                ];
            }

        // Добавляем current_tdr для использования в view
        $formData['current_tdr'] = $current_tdr;
        $formsData[] = $formData;
    }

        if (empty($formsData)) {
            abort(400, 'No valid processes found');
        }

        return view('admin.tdr-processes.packageForms', [
            'formsData' => $formsData,
            'current_tdr' => $current_tdr
        ]);
    }


    protected function validationError(Request $request, string $field, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => [
                    $field => [$message],
                ],
            ], 422);
        }

        return back()->withErrors([$field => $message]);
    }

    private function userCanBypassProcessSequence(): bool
    {
        return auth()->check() && auth()->user()?->isAdmin();
    }

    private function allowsManualDateEditing(TdrProcess $tdrProcess): bool
    {
        $tdrProcess->loadMissing('processName');

        return (bool) ($tdrProcess->processName?->allowsManualDateEditing() ?? false);
    }

    private function isExactEcProcess(TdrProcess $tdrProcess): bool
    {
        $tdrProcess->loadMissing('processName');

        return ProcessName::isExactEcName($tdrProcess->processName?->identityName());
    }

    private function dateEditorName(): string
    {
        return auth()->user()?->selection_name ?? 'system';
    }

    private function logTdrProcessDateChange(
        Request $request,
        TdrProcess $tdrProcess,
        array $oldDates,
        array $newDates,
        array $validatedData,
        string $source,
        array $extra = []
    ): void {
        $dateKeys = ['date_start', 'date_finish', 'date_promise'];
        $old = array_intersect_key($oldDates, array_flip($dateKeys));
        $new = array_intersect_key($newDates, array_flip($dateKeys));

        if ($old === $new) {
            return;
        }

        $receivedFields = array_values(array_intersect($dateKeys, array_keys($validatedData)));
        $emptyFields = array_values(array_filter(
            $receivedFields,
            fn (string $field): bool => ($validatedData[$field] ?? null) === null || $validatedData[$field] === ''
        ));

        $tdrProcess->loadMissing(['tdr.workorder', 'tdr.component', 'processName']);

        activity('tdr_process_date_change')
            ->causedBy(auth()->user())
            ->performedOn($tdrProcess)
            ->event('updated')
            ->withProperties(array_merge([
                'source' => $source,
                'route' => optional($request->route())->getName(),
                'method' => $request->method(),
                'url' => $request->fullUrl(),
                'referer' => (string) $request->headers->get('referer', ''),
                'ip' => $request->ip(),
                'user_agent' => \Illuminate\Support\Str::limit((string) $request->userAgent(), 240, ''),
                'received_fields' => $receivedFields,
                'empty_fields' => $emptyFields,
                'workorder_id' => (int) ($tdrProcess->tdr?->workorder_id ?? 0),
                'workorder_number' => (int) ($tdrProcess->tdr?->workorder?->number ?? 0),
                'tdr_id' => (int) ($tdrProcess->tdrs_id ?? 0),
                'tdr_process_id' => (int) $tdrProcess->id,
                'process_name' => (string) ($tdrProcess->processName?->name ?? ''),
                'detail_part_number' => (string) ($tdrProcess->tdr?->component?->part_number ?? ''),
                'old' => $old,
                'new' => $new,
            ], $extra))
            ->log('TDR process date updated');
    }
}
