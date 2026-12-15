<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Builder;
use App\Models\Code;
use App\Models\Component;
use App\Models\Condition;
use App\Models\Customer;
use App\Models\ExtraProcess;
use App\Models\Instruction;
use App\Models\LogCard;
use App\Models\Manual;
use App\Models\ManualProcess;
use App\Models\Necessary;
use App\Models\Plane;
use App\Models\Process;
use App\Models\ProcessName;
use App\Models\StdProcess;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\Training;
use App\Models\Transfer;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WoBushing;
use App\Models\WoBushingLine;
use App\Models\WorkorderUnitInspection;
use Illuminate\Support\Facades\Cache;
use App\Models\Unit;
//use App\Models\Wo_Code;
//use App\Models\WoCode;
use App\Models\Workorder;
use App\Services\LogCardTdrAccessService;
use App\Services\ManualIplBranchRuleResolver;
use App\Services\TdrInspectionLinesBuilder;
use App\Services\WorkorderPartScopeResolver;
use App\Services\WorkorderStdListProcessesService;
use App\Support\BushingPrlGrouping;
use App\Support\KitPrlGrouping;
use App\Support\LogCardDestructionCertificate;
use App\Support\WoBushingProcessColumnKey;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Csv\Reader;

class TdrController extends Controller
{
    private ?\App\Services\WorkorderFormCalculation $showCalculation = null;
    const DEFAULT_QTY = 1;
    const DEFAULT_PROCESS = 1;
    const PROCESS_TYPE_NDT = 'ndt';
    const PROCESS_TYPE_CAD = 'cad';
    const PROCESS_TYPE_LOG = 'log';

    /**
     * Only the primary manual and used additional manuals snapshotted for this
     * workorder are browseable in TDR. Edit permissions still control the
     * Add/Edit Part actions independently.
     *
     * @return array{manuals: \Illuminate\Database\Eloquent\Collection, can_manage_all: bool, allowed_manual_ids: list<int>}
     */
    private function tdrManualSelectionAccess(?User $user, Workorder $workorder): array
    {
        $manuals = Manual::query()
            ->whereIn('id', $workorder->usedManualIds())
            ->orderBy('number')
            ->orderBy('title')
            ->get();
        $canManageAll = (bool) ($user?->roleIs('Admin') ?? false);

        if ($canManageAll) {
            return [
                'manuals' => $manuals,
                'can_manage_all' => true,
                'allowed_manual_ids' => $manuals->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            ];
        }

        $explicitManualIds = collect($user?->permittedManuals()->pluck('manuals.id')->all() ?? [])
            ->map(fn ($id) => (int) $id);
        $assignedManualIds = DB::table('manual_user_permissions')
            ->distinct()
            ->pluck('manual_id')
            ->map(fn ($id) => (int) $id);

        $allowedManualIds = $manuals->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => ! $assignedManualIds->contains($id) || $explicitManualIds->contains($id))
            ->values()
            ->all();

        return [
            'manuals' => $manuals,
            'can_manage_all' => false,
            'allowed_manual_ids' => $allowedManualIds,
        ];
    }

    /**
     * Prevent a crafted TDR request from selecting a component outside the
     * workorder's primary/used additional manual package.
     *
     * @param array<string, mixed> $componentIdsByField
     */
    private function validateTdrComponentManuals(Workorder $workorder, array $componentIdsByField): void
    {
        $componentIds = collect($componentIdsByField)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        if ($componentIds->isEmpty()) {
            return;
        }

        $components = Component::query()
            ->whereIn('id', $componentIds)
            ->get(['id', 'manual_id'])
            ->keyBy('id');
        $usedManualIds = $workorder->usedManualIds();
        $errors = [];

        foreach ($componentIdsByField as $field => $componentId) {
            $componentId = (int) $componentId;
            if ($componentId <= 0) {
                continue;
            }

            $component = $components->get($componentId);
            if (! $component || ! in_array((int) $component->manual_id, $usedManualIds, true)) {
                $errors[$field] = __('Selected part does not belong to a manual assigned to this workorder.');
                continue;
            }

            if ($field === 'component_id'
                && ! app(WorkorderPartScopeResolver::class)->allowsTdrComponent($workorder, $componentId)) {
                $errors[$field] = __('Selected part is outside this workorder Work Scope.');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * First saved Log Card serial for each component in this workorder.
     *
     * @return array<int, string>
     */
    private function logCardSerialsByComponent(?LogCard $logCard): array
    {
        return $logCard?->serialsByComponent() ?? [];
    }

    private function inferTdrTypeFromPayload(array $payload, ?Code $manufactureCode = null, ?Necessary $orderNew = null, ?Necessary $repair = null): string
    {
        return Tdr::query()->make($payload)->inferType(
            $manufactureCode !== null ? (string) $manufactureCode->id : null,
            $orderNew !== null ? (string) $orderNew->id : null,
            $repair !== null ? (string) $repair->id : null
        );
    }

    /**
     * Нормализует IPL номер, убирая буквенные суффиксы для сравнения
     * Например: 5-90A -> 5-90, 1-1190B -> 1-1190
     *
     * @param string $iplNum
     * @return string
     */
    private function normalizeIplNum($iplNum)
    {
        if (empty($iplNum)) {
            return '';
        }

        // Убираем буквенные суффиксы в конце (A, B, C, и т.д.)
        // Паттерн: удаляем буквы в конце после последнего дефиса или в конце строки
        return preg_replace('/[A-Z]+$/', '', trim($iplNum));
    }

    /**
     * TDR со статусами Missing / Repair / Order New не участвуют в сумме «уже в TDR» для NDT STD.
     */
    private function tdrRowExcludedForNdtStd(Tdr $tdr, ?Code $missingCode, ?Code $repairCode, ?Necessary $orderNewNecessary): bool
    {
        if ($missingCode !== null && (int) $tdr->codes_id === (int) $missingCode->id) {
            return true;
        }
        if ($repairCode !== null && (int) $tdr->codes_id === (int) $repairCode->id) {
            return true;
        }
        if ($orderNewNecessary !== null && (int) $tdr->necessaries_id === (int) $orderNewNecessary->id) {
            return true;
        }

        return false;
    }

    /**
     * Мапы для NDT STD: excluded (Missing/Repair/Order New) и сумма TDR по нормализованному IPL
     * (без «исключённых» TDR) — едины для печатной формы и calcNdtSums.
     *
     * @return array{excluded: array<string, int>, tdr: array<string, int>}
     */
    private function ndtStdExcludedAndTdrQtyByNormalizedIpl(int $workorderId): array
    {
        $excludedQtyByIpl = [];
        $missingCode = Code::missing();
        $repairCode = Code::where('name', 'Repair')->first();
        $orderNewNecessary = Necessary::where('name', 'Order New')->first();

        $excludedTdrQuery = Tdr::where('workorder_id', $workorderId)
            ->whereNotNull('component_id')
            ->with('component:id,ipl_num');

        $excludedConditions = [];
        if ($missingCode) {
            $excludedConditions[] = ['codes_id', $missingCode->id];
        }
        if ($repairCode) {
            $excludedConditions[] = ['codes_id', $repairCode->id];
        }
        if ($orderNewNecessary) {
            $excludedConditions[] = ['necessaries_id', $orderNewNecessary->id];
        }

        if (! empty($excludedConditions)) {
            $excludedTdrQuery->where(function ($query) use ($excludedConditions) {
                foreach ($excludedConditions as $condition) {
                    $query->orWhere($condition[0], $condition[1]);
                }
            });

            $excludedTdrs = $excludedTdrQuery->get();
            foreach ($excludedTdrs as $tdr) {
                if ($tdr->component && $tdr->component->ipl_num) {
                    $normalizedIpl = $this->normalizeIplNum($tdr->component->ipl_num);
                    if (! empty($normalizedIpl)) {
                        if (! isset($excludedQtyByIpl[$normalizedIpl])) {
                            $excludedQtyByIpl[$normalizedIpl] = 0;
                        }
                        $excludedQtyByIpl[$normalizedIpl] += (int) ($tdr->qty ?? 0);
                    }
                }
            }
        }

        $tdrItemsMap = [];
        $allTdrForNdtMap = Tdr::where('workorder_id', $workorderId)
            ->whereNotNull('component_id')
            ->with('component:id,ipl_num')
            ->get();
        foreach ($allTdrForNdtMap as $tdr) {
            if ($this->tdrRowExcludedForNdtStd($tdr, $missingCode, $repairCode, $orderNewNecessary)) {
                continue;
            }
            if (! $tdr->component || empty($tdr->component->ipl_num)) {
                continue;
            }
            $q = (int) ($tdr->qty ?? 0);
            if ($q <= 0) {
                continue;
            }
            $normalizedIplKey = $this->normalizeIplNum($tdr->component->ipl_num);
            if (empty($normalizedIplKey)) {
                continue;
            }
            if (! isset($tdrItemsMap[$normalizedIplKey])) {
                $tdrItemsMap[$normalizedIplKey] = 0;
            }
            $tdrItemsMap[$normalizedIplKey] += $q;
        }

        return [
            'excluded' => $excludedQtyByIpl,
            'tdr' => $tdrItemsMap,
        ];
    }

    /**
     * units_assy по нормализованному IPL (приоритет — компоненты из manual текущего заказа).
     *
     * @return array<string, int>
     */
    private function buildUnitsAssyByNormalizedIplMap(Manual $manual): array
    {
        $unitsAssyByIpl = [];
        $allComponents = Component::select('ipl_num', 'units_assy', 'manual_id')
            ->orderByRaw('CASE WHEN manual_id = ? THEN 0 ELSE 1 END', [$manual->id])
            ->get();

        foreach ($allComponents as $component) {
            if ($component->ipl_num) {
                $normalizedIpl = $this->normalizeIplNum($component->ipl_num);
                if (! empty($normalizedIpl)) {
                    if (! isset($unitsAssyByIpl[$normalizedIpl])) {
                        $num = (int) ($component->units_assy ?? 1);
                        $unitsAssyByIpl[$normalizedIpl] = $num > 0 ? $num : 1;
                    }
                }
            }
        }

        return $unitsAssyByIpl;
    }

    /**
     * units_assy из Component для строки NDT STD: manual из снимка или общая мапа по IPL.
     */
    private function resolveNdtStdUnitsAssyForRow(array $component, string $iplNum, string $normalizedIpl, array $unitsAssyByIpl): int
    {
        $unitsAssy = 1;
        if (! empty($component['manual'])) {
            $componentManual = Manual::where('number', $component['manual'])->first();
            if ($componentManual) {
                $componentRecord = Component::where('manual_id', $componentManual->id)
                    ->where('ipl_num', $iplNum)
                    ->first();
                if ($componentRecord && $componentRecord->units_assy) {
                    $num = (int) $componentRecord->units_assy;
                    $unitsAssy = $num > 0 ? $num : 1;
                } else {
                    $unitsAssy = $unitsAssyByIpl[$normalizedIpl] ?? 1;
                }
            } else {
                $unitsAssy = $unitsAssyByIpl[$normalizedIpl] ?? 1;
            }
        } else {
            $unitsAssy = $unitsAssyByIpl[$normalizedIpl] ?? 1;
        }

        return max(1, $unitsAssy);
    }

    /**
     * ITEM / PART / DESCRIPTION для paintFormStd: из Component — assy_ipl_num, assy_part_number (если заданы);
     * иначе значения из снимка paint. Если задан хотя бы один assy — description берётся из name компонента.
     *
     * @param  array<string, mixed>  $paintRow
     * @return array{0: string, 1: string, 2: string}
     */
    private function resolvePaintStdAssyDisplayFields(array $paintRow, Manual $defaultManual): array
    {
        $iplNum = $paintRow['ipl_num'] ?? '';
        $item = (string) ($paintRow['ipl_num'] ?? '');
        $part = (string) ($paintRow['part_number'] ?? '');
        $desc = (string) ($paintRow['description'] ?? '');

        $compRec = null;
        if (! empty($paintRow['manual'])) {
            $m = Manual::where('number', $paintRow['manual'])->first();
            if ($m) {
                $compRec = Component::query()
                    ->where('manual_id', $m->id)
                    ->where('ipl_num', $iplNum)
                    ->first(['assy_ipl_num', 'assy_part_number', 'name']);
            }
        }
        if (! $compRec && $iplNum !== '') {
            $compRec = Component::query()
                ->where('manual_id', $defaultManual->id)
                ->where('ipl_num', $iplNum)
                ->first(['assy_ipl_num', 'assy_part_number', 'name']);
        }

        if ($compRec) {
            if (trim((string) ($compRec->assy_ipl_num ?? '')) !== '') {
                $item = (string) $compRec->assy_ipl_num;
            }
            if (trim((string) ($compRec->assy_part_number ?? '')) !== '') {
                $part = (string) $compRec->assy_part_number;
            }
            $hasAssy = trim((string) ($compRec->assy_ipl_num ?? '')) !== ''
                || trim((string) ($compRec->assy_part_number ?? '')) !== '';
            if ($hasAssy && trim((string) ($compRec->name ?? '')) !== '') {
                $desc = (string) $compRec->name;
            }
        }

        return [$item, $part, $desc];
    }

    /**
     * Рассчитывает пагинацию компонентов с учетом manual-строк и пустых строк
     *
     * @param array $components Массив компонентов
     * @param int $targetRows Целевое количество строк на странице (включая
     *     manual и пустые)
     * @return array Массив chunks, каждый chunk содержит:
     *   - 'components': массив компонентов
     *   - 'manual_rows': количество manual-строк
     *   - 'data_rows': количество строк с данными
     *   - 'empty_rows': количество пустых строк для добавления
     *   - 'total_rows': общее количество строк
     *   - 'previous_manual': последний manual в chunk (для следующего chunk)
     */
    private function paginateComponentsWithEmptyRows($components, $targetRows = 18)
    {
        $chunks = [];
        $currentChunk = [];
        $previousManual = null;
        $previousChunkLastManual = null;

        foreach ($components as $component) {
            $currentManual = $component->manual ?? null;
            $hasManual = ($currentManual !== null && $currentManual !== '' && $currentManual !== $previousManual);

            // Подсчитываем количество строк в текущем chunk БЕЗ нового компонента
            $rowsInChunk = count($currentChunk);
            $manualRowsInChunk = 0;
            $tempPreviousManual = $previousChunkLastManual ?? $previousManual;

            // Считаем manual-строки в текущем chunk (уже добавленных компонентов)
            foreach ($currentChunk as $chunkComponent) {
                $chunkManual = $chunkComponent->manual ?? null;
                if ($chunkManual !== null && $chunkManual !== '' && $chunkManual !== $tempPreviousManual) {
                    $manualRowsInChunk++;
                    $tempPreviousManual = $chunkManual;
                } else if ($chunkManual !== null && $chunkManual !== '') {
                    $tempPreviousManual = $chunkManual;
                }
            }

            // Если добавляем этот компонент, будет ли новая manual-строка?
            if ($hasManual) {
                $manualRowsInChunk++;
            }

            // Общее количество строк в chunk С новым компонентом
            $totalRowsInChunk = $rowsInChunk + $manualRowsInChunk + 1;

            // Если добавление этого компонента превысит лимит, сохраняем текущий chunk
            if ($totalRowsInChunk > $targetRows && !empty($currentChunk)) {
                // Рассчитываем пустые строки для текущего chunk
                $chunkInfo = $this->calculateChunkInfo($currentChunk, $targetRows, $previousChunkLastManual ?? $previousManual, false);
                $chunks[] = $chunkInfo;
                $previousChunkLastManual = $chunkInfo['previous_manual'];

                // Начинаем новый chunk
                $currentChunk = [];
                $previousManual = $previousChunkLastManual;
            }

            // Добавляем компонент в текущий chunk
            $currentChunk[] = $component;

            // Обновляем previousManual для следующей итерации
            if ($currentManual !== null && $currentManual !== '') {
                $previousManual = $currentManual;
            }
        }

        // Добавляем последний chunk, если он не пустой
        if (!empty($currentChunk)) {
            $chunkInfo = $this->calculateChunkInfo($currentChunk, $targetRows, $previousChunkLastManual ?? $previousManual, true);
            $chunks[] = $chunkInfo;
        }

        return $chunks;
    }

    /**
     * Рассчитывает информацию о chunk: количество manual-строк, data-строк и
     * пустых строк
     *
     * @param array $chunk Массив компонентов в chunk
     * @param int $targetRows Целевое количество строк
     * @param string|null $previousManual Manual из предыдущего chunk
     * @param bool $isLastPage Является ли это последней страницей
     * @return array
     */
    private function calculateChunkInfo($chunk, $targetRows, $previousManual = null, $isLastPage = false)
    {
        $manualRows = 0;
        $dataRows = count($chunk);
        $tempPreviousManual = $previousManual;
        $lastManual = null;

        // Считаем manual-строки
        foreach ($chunk as $component) {
            $currentManual = $component->manual ?? null;
            if ($currentManual !== null && $currentManual !== '' && $currentManual !== $tempPreviousManual) {
                $manualRows++;
                $tempPreviousManual = $currentManual;
                $lastManual = $currentManual;
            } else if ($currentManual !== null && $currentManual !== '') {
                $tempPreviousManual = $currentManual;
                $lastManual = $currentManual;
            }
        }

        $totalDataRows = $dataRows + $manualRows;

        // Добавляем пустые строки до targetRows на всех страницах (включая последнюю)
        $emptyRows = max(0, $targetRows - $totalDataRows);

        return [
            'components' => $chunk,
            'manual_rows' => $manualRows,
            'data_rows' => $dataRows,
            'empty_rows' => $emptyRows,
            'total_rows' => $totalDataRows + $emptyRows,
            'previous_manual' => $lastManual ?? $previousManual,
        ];
    }

    /**
     * Display a listing of the resource.
     *
     * @return
     */
    public function index()
    {
        $orders = Workorder::all();
        $manuals = Manual::all();
        $units = Unit::with('manuals')->get();
        $tdrs = Tdr::all();
        return view('admin.tdrs.index', compact('orders', 'units', 'manuals', 'tdrs'));
    }

    public function create()
    {
        //
    }


    public function inspectionComponent(Request $request, $workorder_id)
    {
        $current_wo = Workorder::findOrFail($workorder_id);
        $manual_id = $current_wo->unit->manual_id;
        $user = Auth::user();

        $manualAccess = $this->tdrManualSelectionAccess($user, $current_wo);
        $manuals = $manualAccess['manuals'];
        $canManageAllManualParts = $manualAccess['can_manage_all'];
        $allowedManualIds = $manualAccess['allowed_manual_ids'];
        $canManageManualParts = $canManageAllManualParts
            || in_array((int) $manual_id, $allowedManualIds, true);

        // Компоненты для данного manual
        $componentsQuery = Component::where('manual_id', $manual_id)
            ->where(fn ($query) => $query->where('is_bush', false)->orWhereNull('is_bush'))
            ->with('assemblies:id,component_id,assy_part_number,assy_ipl_num,units_assy,sort_order')
            ->select('id', 'manual_id', 'part_number', 'assy_part_number', 'name', 'ipl_num', 'assy_ipl_num', 'units_assy', 'kit', 'np', 'kit_e', 'eff_code');

        if ($current_wo->isOverhaul() && $request->boolean('exclude_kits')) {
            $componentsQuery
                ->where(function ($query) {
                    $query->where('kit', false)->orWhereNull('kit');
                });
        }

        $components = $this->sortComponentsForIplSelection($this->filterComponentsForUnit(
            $componentsQuery->get(),
            $current_wo,
            true
        ));

        // Условия для Component - без фильтрации
        $component_conditions = Condition::active()->where('unit', false)->get();

        // Получаем коды и necessaries
        $codes = Code::all();
        $necessaries = Necessary::all();
        return view('admin.tdrs.component-inspection', compact('current_wo', 'component_conditions',
            'components', 'codes', 'necessaries', 'manual_id', 'manuals',
            'canManageManualParts', 'canManageAllManualParts', 'allowedManualIds'));
    }

    public function getComponentsByManual(Request $request)
    {
        $manual_id = $request->get('manual_id');

        if (!$manual_id) {
            return response()->json(['components' => []]);
        }

        $workorder = null;
        if ($request->filled('workorder_id')) {
            $workorder = Workorder::with('unit')->findOrFail($request->integer('workorder_id'));

            if (! in_array((int) $manual_id, $workorder->usedManualIds(), true)) {
                throw ValidationException::withMessages([
                    'manual_id' => __('Selected manual is not assigned to this workorder.'),
                ]);
            }
        }

        $componentsQuery = Component::where('manual_id', $manual_id)
            ->with('assemblies:id,component_id,assy_part_number,assy_ipl_num,units_assy,sort_order')
            ->where(fn ($query) => $query->where('is_bush', false)->orWhereNull('is_bush'))
            ->select('id', 'manual_id', 'part_number', 'assy_part_number', 'name', 'ipl_num', 'assy_ipl_num', 'units_assy', 'kit', 'np', 'kit_e', 'eff_code');

        if ($request->boolean('exclude_kits') && (! $workorder || $workorder->isOverhaul())) {
            $componentsQuery
                ->where(function ($query) {
                    $query->where('kit', false)->orWhereNull('kit');
                });
        }

        $components = $componentsQuery->get();

        if ($workorder && $workorder->unit) {
            $components = $this->filterComponentsForUnit($components, $workorder, true);
        }

        $components = $this->sortComponentsForIplSelection($components);

        return response()->json([
            'manual_id' => (int) $manual_id,
            'components' => $components,
        ]);
    }


    /**
     * Store a newly created resource in storage.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\RedirectResponse
     */
    public function store(Request $request)
    {
        foreach (['component_id', 'order_component_id', 'conditions_id', 'necessaries_id', 'codes_id'] as $nullableId) {
            if ($request->has($nullableId) && trim((string) $request->input($nullableId)) === '') {
                $request->merge([$nullableId => null]);
            }
        }

        $validated = $request->validate([
            'workorder_id' => 'required|exists:workorders,id',
            'component_id' => 'nullable|exists:components,id',
            'serial_number' => 'nullable|string|max:255',
            'assy_serial_number' => 'nullable|string|max:255',
            'conditions_id' => ['nullable', \Illuminate\Validation\Rule::exists('conditions', 'id')->whereNull('archived_at')],
            'necessaries_id' => 'nullable|exists:necessaries,id',
            'codes_id' => 'nullable|exists:codes,id',
            'qty' => 'nullable|integer|min:1',
            'description' => 'nullable|string|max:1000',
            'order_component_id' => 'nullable|exists:components,id',
            'order_component_assembly_id' => 'nullable|exists:component_assemblies,id',
        ]);

        // Установка значений по умолчанию для флагов
        $use_tdr = $request->boolean('use_tdr', false);
        $use_process_forms = $request->boolean('use_process_forms', false);
        $qty = (int)($validated['qty'] ?? 1);

        // Загружаем необходимые сущности один раз
        $workorder = Workorder::findOrFail($validated['workorder_id']);
        $this->validateTdrComponentManuals($workorder, [
            'component_id' => $validated['component_id'] ?? null,
            'order_component_id' => $validated['order_component_id'] ?? null,
        ]);
        $code = Code::missing();
        $manufactureCode = Code::where('name', 'Manufacture')->first();
        $necessary = Necessary::where('name', 'Order New')->first();
        $repairNecessary = Necessary::where('name', 'Repair')->first();
        $this->validateRepairQuantity($validated);

        // TODO(tdr-refactor): Remove this legacy tdrs.store compatibility branch after the UI posts unit inspections only to TdrUnitInspectionController.
        $isDetachedUnitInspection = empty($validated['component_id'])
            && empty($validated['order_component_id'])
            && empty($validated['codes_id'])
            && empty($validated['necessaries_id'])
            && ! empty($validated['conditions_id']);

        if ($isDetachedUnitInspection) {
            try {
                WorkorderUnitInspection::query()->updateOrCreate(
                    [
                        'workorder_id' => $workorder->id,
                        'condition_id' => (int) $validated['conditions_id'],
                    ],
                    [
                        'notes' => $validated['description'] ?? null,
                        'qty' => $qty,
                        'serial_number' => $validated['serial_number'] ?? 'NSN',
                        'assy_serial_number' => $validated['assy_serial_number'] ?? ' ',
                        'use_tdr' => $use_tdr,
                        'use_process_forms' => $use_process_forms,
                    ]
                );

                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => true,
                        'message' => __('Unit inspection saved successfully.'),
                        'workorder_id' => $workorder->id,
                    ]);
                }

                return redirect()
                    ->route('tdrs.show', ['id' => $workorder->id])
                    ->with('success', __('Unit inspection saved successfully.'));
            } catch (\Exception $e) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors(['error' => __('Failed to save unit inspection')]);
            }
        }

        if (empty($validated['component_id'])) {
            throw ValidationException::withMessages([
                'component_id' => __('Select a part before saving.'),
            ]);
        }

        if (empty($validated['codes_id'])) {
            throw ValidationException::withMessages([
                'codes_id' => __('Select a code before saving.'),
            ]);
        }

        // Manufacture: создаём 2 записи (Order New + Repair)
        if ($manufactureCode && $validated['codes_id'] == $manufactureCode->id) {
            if (empty($validated['component_id'])) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors(['component_id' => __('Component ID is required when code is Manufacture')]);
            }

            $manufactureCondition = Condition::active()->where('name', 'Manufacture')->where('unit', false)->first();
            if (!$manufactureCondition) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors(['codes_id' => __('Condition "Manufacture" not found in database. Please add it to the conditions table.')]);
            }

            try {
                $description = $validated['description'] ?? null;
                $qty = (int)($validated['qty'] ?? 1);
                $manufacturePairId = (string) Str::uuid();

                // Record 1: Order New — conditions_id=null, order_component_id=component_id, use_tdr=1, use_process_forms=0
                Tdr::create([
                    'tdr_type' => Tdr::TYPE_MANUFACTURE_ORDER,
                    'manufacture_pair_id' => $manufacturePairId,
                    'workorder_id' => $validated['workorder_id'],
                    'component_id' => $validated['component_id'],
                    'serial_number' => $validated['serial_number'] ?? 'NSN',
                    'assy_serial_number' => $validated['assy_serial_number'] ?? ' ',
                    'codes_id' => $manufactureCode->id,
                    'conditions_id' => null,
                    'necessaries_id' => $necessary->id,
                    'description' => $description,
                    'qty' => $qty,
                    'use_tdr' => true,
                    'use_process_forms' => false,
                    'order_component_id' => $validated['component_id'],
                ]);

                // Record 2: Repair — conditions_id=Manufacture, use_tdr=1, use_process_forms=1
                Tdr::create([
                    'tdr_type' => Tdr::TYPE_MANUFACTURE_REPAIR,
                    'manufacture_pair_id' => $manufacturePairId,
                    'workorder_id' => $validated['workorder_id'],
                    'component_id' => $validated['component_id'],
                    'serial_number' => 'NSN',
                    'assy_serial_number' => ' ',
                    'codes_id' => $manufactureCode->id,
                    'conditions_id' => $manufactureCondition->id,
                    'necessaries_id' => $repairNecessary->id,
                    'description' => $description,
                    'qty' => $qty,
                    'use_tdr' => true,
                    'use_process_forms' => true,
                    'order_component_id' => null,
                ]);

                $orderNewCount = Tdr::where('workorder_id', $workorder->id)
                    ->where('necessaries_id', $necessary->id)
                    ->count();
                if ($orderNewCount == 1 || $workorder->new_parts === false || $workorder->new_parts == 0) {
                    $workorder->new_parts = true;
                    $workorder->save();
                }

                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => true,
                        'message' => __('TDR records created successfully'),
                        'workorder_id' => $workorder->id,
                    ]);
                }

                return redirect()
                    ->route('tdrs.show', ['id' => $workorder->id])
                    ->with('success', __('TDR records created successfully'));
            } catch (\Exception $e) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors(['error' => __('Failed to create TDR records')]);
            }
        }

        // Валидация: Missing требует обязательный component_id
        if ($code && $validated['codes_id'] == $code->id) {
            if (empty($validated['component_id'])) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors(['component_id' => 'Component ID is required when code is Missing']);
            }

            // Валидация: Missing требует обязательный necessaries_id = Order New (ID = 2)
            if (empty($validated['necessaries_id'])) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors(['necessaries_id' => 'Necessary is required for Missing code']);
            }

            if (empty($validated['order_component_id'])) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors(['order_component_id' => __('Order component is required for Missing code')]);
            }

            if (!$necessary || $validated['necessaries_id'] != $necessary->id) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors(['necessaries_id' => 'Missing code can only have Order New necessary']);
            }
        }

        // Валидация: для других codes (не Missing, не Manufacture) necessaries_id обязателен и должен быть Repair или Order New
        $isManufacture = $manufactureCode && $validated['codes_id'] == $manufactureCode->id;
        if ($code && $validated['codes_id'] && $validated['codes_id'] != $code->id && !$isManufacture) {
            if (empty($validated['necessaries_id'])) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors(['necessaries_id' => 'Necessary is required for non-Missing codes']);
            }

            $isValidNecessary = false;
            if ($necessary && $validated['necessaries_id'] == $necessary->id) {
                $isValidNecessary = true;
            }
            if ($repairNecessary && $validated['necessaries_id'] == $repairNecessary->id) {
                $isValidNecessary = true;
            }
            if (!$isValidNecessary) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors(['necessaries_id' => 'For non-Missing codes, necessary must be Repair or Order New']);
            }
        }

        $validatedCodesId = $validated['codes_id'] ? (int) $validated['codes_id'] : null;
        $validatedNecessaryId = $validated['necessaries_id'] ? (int) $validated['necessaries_id'] : null;
        $codeIdInt = $code ? (int) $code->id : null;
        $necessaryIdInt = $necessary ? (int) $necessary->id : null;

        if (! empty($validated['order_component_assembly_id'])) {
            $assemblyBelongsToOrderComponent = \App\Models\ComponentAssembly::query()
                ->whereKey((int) $validated['order_component_assembly_id'])
                ->where('component_id', (int) ($validated['order_component_id'] ?? 0))
                ->exists();

            if (! $assemblyBelongsToOrderComponent) {
                return redirect()->back()
                    ->withInput()
                    ->withErrors(['order_component_assembly_id' => __('Selected assembly does not belong to the selected order component')]);
            }
        }

        if (
            $necessaryIdInt !== null
            && $validatedNecessaryId === $necessaryIdInt
            && $codeIdInt !== null
            && $validatedCodesId !== $codeIdInt
            && empty($validated['order_component_id'])
        ) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['order_component_id' => __('Order component is required for Order New')]);
        }

        $isMissingPayload = $codeIdInt !== null && $validatedCodesId === $codeIdInt;
        $isOrderNewPayload = $necessaryIdInt !== null && $validatedNecessaryId === $necessaryIdInt;
        $repairNecessaryId = $repairNecessary ? (int) $repairNecessary->id : null;
        $isRepairPayload = $repairNecessaryId !== null && $validatedNecessaryId === $repairNecessaryId;

        if ($isRepairPayload && trim((string) ($validated['serial_number'] ?? '')) === '') {
            $logCard = LogCard::query()->where('workorder_id', $workorder->id)->first();
            $logCardSerial = $this->logCardSerialsByComponent($logCard)[(int) $validated['component_id']] ?? null;
            if ($logCardSerial !== null) {
                $validated['serial_number'] = $logCardSerial;
            }
        }

        if (($isMissingPayload || $isOrderNewPayload) && ! empty($validated['order_component_id'])) {
            $orderComponent = Component::query()->find((int) $validated['order_component_id']);

            if ($orderComponent?->np) {
                throw ValidationException::withMessages([
                    'order_component_id' => __('NP parts cannot be ordered'),
                ]);
            }

            // KIT supplies the replacement, but the defect must remain in TDR
            // for inspection history and STD exclusions. PRL deducts KIT itself.
        }

        // Проверяем наличие записей с Missing до создания (для оптимизации)
        $hasExistingMissing = false;
        if ($codeIdInt !== null && $validatedCodesId === $codeIdInt) {
            $hasExistingMissing = Tdr::where('workorder_id', $workorder->id)
                ->where('codes_id', $code->id)
                ->exists();
        }

        // Missing всегда → PARTS MISSING UPON ARRIVAL: резолв по имени на сервере, не по
        // присланному id (иначе чужой id на проде даст не тот condition).
        $missingCondition = Condition::partsMissing();
        if ($codeIdInt !== null && $validatedCodesId === $codeIdInt && $missingCondition) {
            $validated['conditions_id'] = $missingCondition->id;
        }

        // 2-A: для прочих кодов (не Missing/Manufacture) condition подбираем НА СЕРВЕРЕ по имени
        // кода, не доверяя JS (он слал магические ID и дефолтил в 39 = SERVICE BULLETIN CHANGE —
        // хрупко при иных id на проде и неверно для не-браковочных кодов вроде Customer Request).
        // Нет одноимённого condition → null (нейтрально, без чужого состояния).
        if (! $isMissingPayload && ! $isManufacture && $validatedCodesId !== null) {
            $selectedCode = Code::find($validatedCodesId);
            $matchedCondition = $selectedCode
                ? Condition::active()->whereRaw('LOWER(TRIM(name)) = ?', [strtolower(trim((string) $selectedCode->name))])->first()
                : null;
            $validated['conditions_id'] = $matchedCondition?->id;
        }

        try {
            // Сохранение в таблице tdrs
            $tdrPayload = [
                'workorder_id' => $validated['workorder_id'],
                'component_id' => $validated['component_id'],
                'serial_number' => $validated['serial_number'] ?? 'NSN',
                'assy_serial_number' => $validated['assy_serial_number'],
                'codes_id' => $validated['codes_id'],
                'conditions_id' => $validated['conditions_id'],
                'necessaries_id' => $validated['necessaries_id'],
                'description' => $validated['description'],
                'qty' => $qty,
                'use_tdr' => $use_tdr,
                'use_process_forms' => $use_process_forms,
                'order_component_id' => $validated['order_component_id'],
                'order_component_assembly_id' => $validated['order_component_assembly_id'] ?? null,
            ];
            $tdr = Tdr::create(['tdr_type' => $this->inferTdrTypeFromPayload($tdrPayload, $manufactureCode, $necessary, $repairNecessary)] + $tdrPayload);

            // \Log::info('TDR created', [
            //     'tdr_id' => $tdr->id,
            //     'workorder_id' => $tdr->workorder_id,
            //     'codes_id' => $tdr->codes_id,
            //     'conditions_id' => $tdr->conditions_id,
            //     'component_id' => $tdr->component_id
            // ]);
        } catch (\Exception $e) {
            // \Log::error('Error creating TDR', [
            //     'error' => $e->getMessage(),
            //     'request_data' => $request->all()
            // ]);
            return redirect()->back()
                ->withInput()
                ->withErrors(['error' => 'Failed to create TDR record']);
        }

        // Если codes_id равно Missing, обновляем поле part_missing в workorders
        // Используем приведение типов для сравнения, т.к. codes_id может быть строкой из формы
        $codesIdInt = $validatedCodesId;

        // \Log::info('Checking if codes_id is Missing', [
        //     'workorder_id' => $workorder->id,
        //     'codes_id' => $validated['codes_id'],
        //     'codes_id_int' => $codesIdInt,
        //     'code_id' => $code ? $code->id : null,
        //     'code_id_int' => $codeIdInt,
        //     'code_found' => $code ? true : false,
        //     'match' => ($code && $codesIdInt === $codeIdInt)
        // ]);

        if ($code && $codesIdInt === $codeIdInt) {
            // Проверяем количество записей с Missing после создания (включая только что созданную)
            $missingCount = Tdr::where('workorder_id', $workorder->id)
                ->where('codes_id', $code->id)
                ->count();

            // \Log::info('Checking part_missing flag', [
            //     'workorder_id' => $workorder->id,
            //     'missing_count' => $missingCount,
            //     'current_part_missing' => $workorder->part_missing,
            //     'codes_id' => $validated['codes_id'],
            //     'part_missing_type' => gettype($workorder->part_missing)
            // ]);

            // Если это первая запись с Missing (count == 1) или флаг еще не установлен (0 или false)
            if ($missingCount == 1 || $workorder->part_missing == 0 || $workorder->part_missing === false || !$workorder->part_missing) {
                $workorder->part_missing = true;
                $workorder->save();
                // \Log::info('Set part_missing to true', [
                //     'workorder_id' => $workorder->id,
                //     'missing_count' => $missingCount
                // ]);
            } else {
                // \Log::info('part_missing not changed', [
                //     'workorder_id' => $workorder->id,
                //     'missing_count' => $missingCount,
                //     'part_missing' => $workorder->part_missing
                // ]);
            }
        }

        // Второе условие: если codes_id не равно Missing и necessaries_id равно Order New
        // new_parts=true устанавливается только когда у workorder есть компоненты (tdr записи) с necessary = Order New
        if ($code && $necessary &&
            $codesIdInt !== $codeIdInt &&
            $validatedNecessaryId === $necessaryIdInt) {

            // Проверяем количество записей с Order New после создания (включая только что созданную)
            $orderNewCount = Tdr::where('workorder_id', $workorder->id)
                ->where('necessaries_id', $necessary->id)
                ->count();

            // Если это первая запись с Order New (count == 1) или флаг еще не установлен
            if ($orderNewCount == 1 || $workorder->new_parts === false || $workorder->new_parts == 0) {
                $workorder->new_parts = true;
                $workorder->save();
                // \Log::info('Set new_parts to true', [
                //     'workorder_id' => $workorder->id,
                //     'order_new_count' => $orderNewCount
                // ]);
            }
        }

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'TDR record created successfully',
                'workorder_id' => $workorder->id,
            ]);
        }

        return redirect()
            ->route('tdrs.show', ['id' => $workorder->id])
            ->with('success', 'TDR record created successfully');
    }
    public function store_old(Request $request)
    {
        $validated = $request->validate([
            'workorder_id' => 'required|exists:workorders,id',
            'component_id' => 'nullable|exists:components,id',
            'serial_number' => 'nullable|string|max:255',
            'assy_serial_number' => 'nullable|string|max:255',
            'conditions_id' => 'nullable|exists:conditions,id',
            'necessaries_id' => 'nullable|exists:necessaries,id',
            'codes_id' => 'nullable|exists:codes,id',
            'qty' => 'nullable|integer|min:1',
            'description' => 'nullable|string|max:1000',
            'order_component_id' => 'nullable|exists:components,id',
        ]);

        // Установка значений по умолчанию для флагов
        $use_tdr = $request->boolean('use_tdr', false);
        $use_process_forms = $request->boolean('use_process_forms', false);
        $qty = (int)($validated['qty'] ?? 1);

        // Загружаем необходимые сущности один раз
        $workorder = Workorder::findOrFail($validated['workorder_id']);
        $code = Code::missing();
        $necessary = Necessary::where('name', 'Order New')->first();

        // Проверяем наличие записей с Missing до создания (для оптимизации)
        $hasExistingMissing = false;
        if ($code && $validated['codes_id'] === $code->id) {
            $hasExistingMissing = Tdr::where('workorder_id', $workorder->id)
                ->where('codes_id', $code->id)
                ->exists();
        }

        // Если codes_id равно Missing, автоматически устанавливаем conditions_id=1 (PARTS MISSING UPON ARRIVAL)
        $missingCondition = Condition::partsMissing();
        if ($code && $validated['codes_id'] === $code->id && $missingCondition) {
            // Если conditions_id не установлен, устанавливаем его в missingCondition->id
            if (empty($validated['conditions_id'])) {
                $validated['conditions_id'] = $missingCondition->id;
            }
        }

        try {
            // Сохранение в таблице tdrs
            $tdrPayload = [
                'workorder_id' => $validated['workorder_id'],
                'component_id' => $validated['component_id'],
                'serial_number' => $validated['serial_number'] ?? 'NSN',
                'assy_serial_number' => $validated['assy_serial_number'],
                'codes_id' => $validated['codes_id'],
                'conditions_id' => $validated['conditions_id'],
                'necessaries_id' => $validated['necessaries_id'],
                'description' => $validated['description'],
                'qty' => $qty,
                'use_tdr' => $use_tdr,
                'use_process_forms' => $use_process_forms,
                'order_component_id' => $validated['order_component_id'],
            ];
            $tdr = Tdr::create(['tdr_type' => $this->inferTdrTypeFromPayload($tdrPayload, null, $necessary)] + $tdrPayload);
        } catch (\Exception $e) {
            // \Log::error('Error creating TDR', [
            //     'error' => $e->getMessage(),
            //     'request_data' => $request->all()
            // ]);
            return redirect()->back()
                ->withInput()
                ->withErrors(['error' => 'Failed to create TDR record']);
        }

        // Если codes_id равно Missing, обновляем поле part_missing в workorders
        if ($code && $validated['codes_id'] === $code->id) {
            // Проверяем количество записей с Missing после создания (включая только что созданную)
            $missingCount = Tdr::where('workorder_id', $workorder->id)
                ->where('codes_id', $code->id)
                ->count();

            // Если это первая запись с Missing (count == 1) или флаг еще не установлен
            if ($missingCount == 1 || $workorder->part_missing === false) {
                $workorder->part_missing = true;
                $workorder->save();
            }
        }

        // Второе условие: если codes_id не равно Missing и necessaries_id равно Order New
        if ($code && $necessary &&
            $validated['codes_id'] !== $code->id &&
            $validated['necessaries_id'] === $necessary->id) {

            if ($workorder->new_parts === false) {
                $workorder->new_parts = true;
                $workorder->save();
            }
        }

        return redirect()
            ->route('tdrs.show', ['id' => $workorder->id])
            ->with('success', 'TDR record created successfully');
    }
    /**
     * Display the specified resource.
     *
     * @param int $id
     * @return Application|Factory|View
     */



    /**
     * Build grouped process form rows for the standalone TDR process list.
     *
     * @param  \Illuminate\Support\Collection  $tdrProcesses
     * @return array{processGroups: list<array<string, mixed>>, totalQty: int}
     */
    private function buildProcessGroupModalRows($tdrs, $tdrProcesses): array
    {
        $rows = [];
        $totalQty = 0;

        $standardBuckets = [];

        foreach ($tdrs as $tdr) {
            if (!$tdr->component) {
                continue;
            }
            $tdrProcessesForTdr = $tdrProcesses->where('tdrs_id', $tdr->id);

            foreach ($tdrProcessesForTdr as $tdrProcess) {
                if (!$tdrProcess->processName) {
                    continue;
                }
                if (!ProcessName::canPrintProcessForm($tdrProcess->processName)) {
                    continue;
                }
                $modalGroupKey = ProcessName::groupFormsGroupKey($tdrProcess->processName, true);
                if ($modalGroupKey === 'NDT_GROUP') {
                    continue;
                }
                $bucketId = is_string($modalGroupKey) ? $modalGroupKey : (string) (int) $modalGroupKey;
                if (!isset($standardBuckets[$bucketId])) {
                    $standardBuckets[$bucketId] = [
                        'modal_group_key' => $modalGroupKey,
                        'tdr_ids' => [],
                    ];
                }
                if (!in_array($tdr->id, $standardBuckets[$bucketId]['tdr_ids'], true)) {
                    $standardBuckets[$bucketId]['tdr_ids'][] = $tdr->id;
                }
            }
        }

        foreach ($standardBuckets as $bucketId => $bucket) {
            if (count($bucket['tdr_ids']) < 2) {
                continue;
            }
            $modalKey = $bucket['modal_group_key'];
            if ($modalKey === ProcessName::GROUP_KEY_MERGE_MACHINING_MEC) {
                $repPn = ProcessName::machiningMachiningEcRepresentative();
            } else {
                $repPn = ProcessName::find((int) $modalKey);
            }
            if (!$repPn) {
                continue;
            }
            $repId = $repPn->id;
            $displayName = $repPn->name;

            $components = [];
            $partsQty = 0;
            foreach ($bucket['tdr_ids'] as $tid) {
                $tdr = $tdrs->firstWhere('id', $tid);
                if (!$tdr || !$tdr->component) {
                    continue;
                }
                $ck = sprintf(
                    '%s_%s_%s_%s',
                    $tdr->id,
                    $tdr->component->ipl_num ?? '',
                    $tdr->component->part_number ?? '',
                    $tdr->serial_number ?? ''
                );
                $orderQty = (int) ($tdr->qty ?? 1);
                $components[$ck] = [
                    'id' => $tdr->component->id,
                    'name' => $tdr->component->name,
                    'ipl_num' => $tdr->component->ipl_num,
                    'part_number' => $tdr->component->part_number,
                    'serial_number' => $tdr->serial_number,
                    'tdr_id' => $tdr->id,
                    'qty' => $orderQty,
                ];
                $partsQty += 1;
            }
            $components = array_values($components);
            if (count($components) < 2) {
                continue;
            }

            $rowUid = 'std_'.$repId.'_'.substr(sha1($bucketId), 0, 10);
            $rows[] = [
                'row_uid' => $rowUid,
                'row_kind' => 'standard',
                'display_name' => $displayName,
                'representative_process_name_id' => $repId,
                'process_name' => $repPn,
                'count' => count($components),
                'position_count' => count($components),
                'qty' => $partsQty,
                'components' => $components,
            ];
            $totalQty += $partsQty;
        }

        $ndtTdrIds = [];
        foreach ($tdrs as $tdr) {
            if (!$tdr->component) {
                continue;
            }
            $hasNdt = $tdrProcesses->where('tdrs_id', $tdr->id)->contains(function ($tp) {
                return ProcessName::canPrintProcessForm($tp->processName)
                    && ($tp->processName->process_sheet_name ?? '') === 'NDT';
            });
            if ($hasNdt) {
                $ndtTdrIds[] = $tdr->id;
            }
        }

        if (count($ndtTdrIds) >= 2) {
            $ndtProcessName = ProcessName::where('process_sheet_name', 'NDT')->where('print_form', true)->first()
                ?? ProcessName::whereIdentityName('NDT-%', 'like')->orderBy('id')->first();
            if ($ndtProcessName) {
                $ndtComponents = [];
                $partsQty = 0;
                foreach ($ndtTdrIds as $tid) {
                    $tdr = $tdrs->firstWhere('id', $tid);
                    if (!$tdr || !$tdr->component) {
                        continue;
                    }
                    $hasNdtLine = false;
                    $sorted = $tdrProcesses->where('tdrs_id', $tdr->id)->sortBy('sort_order');
                    foreach ($sorted as $tp) {
                        if (!ProcessName::canPrintProcessForm($tp->processName)) {
                            continue;
                        }
                        if (($tp->processName->process_sheet_name ?? '') !== 'NDT') {
                            continue;
                        }
                        $raw = $tp->processes;
                        $processData = is_array($raw) ? $raw : json_decode((string) $raw, true);
                        if (!is_array($processData)) {
                            $processData = [];
                        }
                        if ($processData === []) {
                            continue;
                        }
                        $hasNdtLine = true;
                        break;
                    }
                    if (!$hasNdtLine) {
                        continue;
                    }
                    $ck = sprintf(
                        '%s_%s_%s_%s',
                        $tdr->id,
                        $tdr->component->ipl_num ?? '',
                        $tdr->component->part_number ?? '',
                        $tdr->serial_number ?? ''
                    );
                    $orderQty = (int) ($tdr->qty ?? 1);
                    $ndtComponents[$ck] = [
                        'id' => $tdr->component->id,
                        'name' => $tdr->component->name,
                        'ipl_num' => $tdr->component->ipl_num,
                        'part_number' => $tdr->component->part_number,
                        'serial_number' => $tdr->serial_number,
                        'tdr_id' => $tdr->id,
                        'qty' => $orderQty,
                    ];
                    $partsQty += 1;
                }
                $ndtComponents = array_values($ndtComponents);
                if (count($ndtComponents) >= 2) {
                    $rowUid = 'ndt_all_'.substr(sha1(implode(',', $ndtTdrIds)), 0, 10);
                    $rows[] = [
                        'row_uid' => $rowUid,
                        'row_kind' => 'ndt',
                        'display_name' => 'NDT',
                        'representative_process_name_id' => $ndtProcessName->id,
                        'process_name' => $ndtProcessName,
                        'count' => count($ndtComponents),
                        'position_count' => count($ndtComponents),
                        'qty' => $partsQty,
                        'components' => $ndtComponents,
                    ];
                    $totalQty += $partsQty;
                }
            }
        }

        usort($rows, function (array $a, array $b): int {
            $aNdt = ($a['row_kind'] ?? '') === 'ndt';
            $bNdt = ($b['row_kind'] ?? '') === 'ndt';
            if ($aNdt !== $bNdt) {
                return $aNdt ? -1 : 1;
            }

            return strcasecmp((string) ($a['display_name'] ?? ''), (string) ($b['display_name'] ?? ''));
        });

        return ['processGroups' => $rows, 'totalQty' => $totalQty];
    }

    public function processes(Request $request, $id)
    {

        $current_wo = Workorder::findOrFail($id);
        $manual_id = $current_wo->unit->manual_id;
        $necessary = Necessary::where('name', 'Order New')->first();

        $manuals = Manual::all();  // или можно отфильтровать только тот, который связан с unit

        // Извлекаем компоненты, которые связаны с этим manual_id
        $components = $this->sortComponentsForIplSelection($this->filterComponentsForUnit(
            Component::where('manual_id', $manual_id)
                ->with('assemblies:id,component_id,assy_part_number,assy_ipl_num,units_assy,sort_order')
                ->select('id', 'manual_id', 'part_number', 'assy_part_number', 'name', 'ipl_num', 'assy_ipl_num', 'units_assy', 'eff_code', 'kit', 'np', 'kit_e')
                ->get(),
            $current_wo
        ));

        // Ограничиваем процессы только текущим Workorder: берём id связанных TDR
        $tdrIds = Tdr::where('workorder_id', $current_wo->id)
            ->pluck('id');

        // Загружаем только процессы для этих TDR, с сортировкой и названием процесса
        $tdrProcessesQuery = TdrProcess::query()
            ->whereIn('tdrs_id', $tdrIds);
        $this->applyStdListProcessesVisibilityForWorkorder($current_wo, $tdrProcessesQuery);
        $tdrProcesses = $tdrProcessesQuery->with('processName')
            ->orderBy('sort_order')
            ->get();

        $proces = Process::all()->keyBy('id');
        $vendors = Vendor::all();

        $tdrs = Tdr::where('workorder_id', $current_wo->id)
            ->where('component_id', '!=',null)
            ->when($necessary, function ($query) use ($necessary) {
                return $query->where('necessaries_id', '!=', $necessary->id);
            })
            ->where('use_process_forms', true)
            ->with('component')
            ->get();

        $built = $this->buildProcessGroupModalRows($tdrs, $tdrProcesses);
        $processGroups = $built['processGroups'];
        $totalQty = $built['totalQty'];

        return view('admin.tdrs.processes', compact('current_wo',
            'tdrs','components',
            'manuals','tdrProcesses','proces','vendors','processGroups','totalQty'
        ));
    }

    /**
     * Display grouped forms for all TDR processes by process name.
     *
     * @param  int  $id
     * @param  int  $processNameId
     * @param  Request  $request
     * @return Application|Factory|View
     */
    public function showGroupForms($id, $processNameId, Request $request)
    {
        $current_wo = Workorder::findOrFail($id);
        $processName = ProcessName::findOrFail($processNameId);
        if (!ProcessName::canPrintProcessForm($processName)) {
            abort(404, __('There is no process form for this process.'));
        }
        $manual_id = $current_wo->unit->manual_id;
        $necessary = Necessary::where('name', 'Order New')->first();

        // Проверяем, передан ли tdrId для фильтрации по конкретному компоненту
        $tdrId = $request->input('tdrId');

        $tdrIdsInput = $request->input('tdr_ids');

        if ($tdrId) {
            // Если передан tdrId, фильтруем только процессы для этого компонента
            $tdr = Tdr::findOrFail($tdrId);
            // Проверяем, что TDR принадлежит этому workorder
            if ($tdr->workorder_id != $current_wo->id) {
                abort(403, 'TDR does not belong to this workorder');
            }
            $tdrIds = collect([$tdrId]);
        } elseif ($tdrIdsInput !== null) {
            $requestedTdrIds = is_array($tdrIdsInput)
                ? array_map('intval', $tdrIdsInput)
                : array_map('intval', array_filter(explode(',', (string) $tdrIdsInput), static fn ($value) => $value !== ''));

            if (empty($requestedTdrIds)) {
                abort(400, 'No TDRs selected');
            }

            $tdrIds = Tdr::where('workorder_id', $current_wo->id)
                ->whereIn('id', array_values(array_unique($requestedTdrIds)))
                ->where('component_id', '!=', null)
                ->when($necessary, function ($query) use ($necessary) {
                    return $query->where('necessaries_id', '!=', $necessary->id);
                })
                ->where('use_process_forms', true)
                ->pluck('id');

            if ($tdrIds->isEmpty()) {
                abort(404, 'Selected TDRs not found for this workorder');
            }
        } else {
            // Получаем все TDR для этого work order
            $tdrIds = Tdr::where('workorder_id', $current_wo->id)
                ->where('component_id', '!=', null)
                ->when($necessary, function ($query) use ($necessary) {
                    return $query->where('necessaries_id', '!=', $necessary->id);
                })
                ->where('use_process_forms', true)
                ->pluck('id');
        }

        // Получаем все TdrProcess для этих TDR
        $tdrProcessesQuery = TdrProcess::query()
            ->whereIn('tdrs_id', $tdrIds);
        $this->applyStdListProcessesVisibilityForWorkorder($current_wo, $tdrProcessesQuery);
        $tdrProcesses = $tdrProcessesQuery->with(['tdr.component', 'processName'])
            ->orderBy('sort_order')
            ->get();

        // Фильтруем TdrProcess: NDT — все имена с листом NDT; Machining + Machining (EC) — одна группа; иначе — строго выбранный process_name_id.
        $filteredTdrProcesses = collect();
        $isNdtGroup = $processName->process_sheet_name == 'NDT';
        $ndtProcessNameIds = $isNdtGroup ? ProcessName::where('process_sheet_name', 'NDT')->pluck('id')->toArray() : [];
        $isMachiningMergeGroup = ProcessName::isMachiningMachiningEcMergeMember($processName);
        $machiningMergeNameIds = $isMachiningMergeGroup ? ProcessName::machiningMachiningEcMergeProcessNameIds() : [];

        foreach ($tdrProcesses as $tdrProcess) {
            if (!$tdrProcess->tdr || !$tdrProcess->tdr->component || !$tdrProcess->processName) {
                continue;
            }

            $currentProcessName = $tdrProcess->processName;

            if ($isNdtGroup) {
                if (ProcessName::canPrintProcessForm($currentProcessName) && in_array($currentProcessName->id, $ndtProcessNameIds)) {
                    $filteredTdrProcesses->push($tdrProcess);
                }
            } elseif ($isMachiningMergeGroup && in_array((int) $currentProcessName->id, $machiningMergeNameIds, true)) {
                $filteredTdrProcesses->push($tdrProcess);
            } elseif ((int) $currentProcessName->id === (int) $processNameId) {
                $filteredTdrProcesses->push($tdrProcess);
            }
        }

        // Получаем связанные данные
        $components = $this->sortComponentsForIplSelection($this->filterComponentsForUnit(
            Component::where('manual_id', $manual_id)
                ->with('assemblies:id,component_id,assy_part_number,assy_ipl_num,units_assy,sort_order')
                ->get(),
            $current_wo
        ));
        $manualProcesses = ManualProcess::where('manual_id', $manual_id)
            ->pluck('processes_id');

        // Получаем выбранного vendor (если передан)
        $selectedVendor = null;
        $vendorId = $request->input('vendor_id');
        if ($vendorId) {
            $selectedVendor = Vendor::find($vendorId);
        }

        // Фильтруем компоненты по выбранным component_ids и serial_numbers (если переданы)
        // Теперь учитываем не только component_id, но и serial_number для точной идентификации
        // Если передан tdrId, то фильтрация по component_ids не нужна, так как уже фильтруем по одному компоненту
        $componentIds = $request->input('component_ids');
        $serialNumbers = $request->input('serial_numbers');
        $iplNums = $request->input('ipl_nums');
        $partNumbers = $request->input('part_numbers');

        // Если передан tdrId/tdr_ids, пропускаем фильтрацию по component_ids: точный набор TDR уже выбран выше.
        if ($componentIds && !$tdrId && $tdrIdsInput === null) {
            // Разбиваем строки на массивы
            $filteredComponentIds = is_array($componentIds)
                ? array_map('intval', $componentIds)
                : array_map('intval', explode(',', $componentIds));

            $filteredSerialNumbers = [];
            if ($serialNumbers) {
                $filteredSerialNumbers = is_array($serialNumbers)
                    ? $serialNumbers
                    : explode(',', $serialNumbers);
            }

            $filteredIplNums = [];
            if ($iplNums) {
                $filteredIplNums = is_array($iplNums)
                    ? $iplNums
                    : explode(',', $iplNums);
            }

            $filteredPartNumbers = [];
            if ($partNumbers) {
                $filteredPartNumbers = is_array($partNumbers)
                    ? $partNumbers
                    : explode(',', $partNumbers);
            }

            // Фильтруем TdrProcess по выбранным component_id, ipl_num, part_number и serial_number
            $filteredTdrProcesses = $filteredTdrProcesses->filter(function($tdrProcess) use (
                $filteredComponentIds,
                $filteredSerialNumbers,
                $filteredIplNums,
                $filteredPartNumbers
            ) {
                if (!$tdrProcess->tdr || !$tdrProcess->tdr->component) {
                    return false;
                }

                // Проверяем, соответствует ли component_id
                if (!in_array($tdrProcess->tdr->component->id, $filteredComponentIds)) {
                    return false;
                }

                // Если переданы serial_numbers, проверяем их
                if (!empty($filteredSerialNumbers)) {
                    $tdrSerialNumber = $tdrProcess->tdr->serial_number ?? '';
                    if (!in_array($tdrSerialNumber, $filteredSerialNumbers)) {
                        return false;
                    }
                }

                // Если переданы ipl_nums, проверяем их
                if (!empty($filteredIplNums)) {
                    $tdrIplNum = $tdrProcess->tdr->component->ipl_num ?? '';
                    if (!in_array($tdrIplNum, $filteredIplNums)) {
                        return false;
                    }
                }

                // Если переданы part_numbers, проверяем их
                if (!empty($filteredPartNumbers)) {
                    $tdrPartNumber = $tdrProcess->tdr->component->part_number ?? '';
                    if (!in_array($tdrPartNumber, $filteredPartNumbers)) {
                        return false;
                    }
                }

                return true;
            });
        }

        // ID операций из справочника processes, реально назначенных в JSON маршрута (отфильтрованных TdrProcess)
        $assignedCatalogProcessIds = $filteredTdrProcesses->flatMap(function ($tp) {
            return TdrProcess::normalizeStoredProcessIds($tp->processes);
        })->map(fn ($id) => (int) $id)->unique()->filter()->values()->all();

        // Модалка передаёт process_ids (id из справочника processes) — только выбранные строки на форме
        $allowedCatalogProcessIds = $assignedCatalogProcessIds;
        if ($request->has('process_ids')) {
            $rawIds = $request->input('process_ids');
            if ($rawIds === null || $rawIds === '') {
                $allowedCatalogProcessIds = [];
            } else {
                $requested = is_array($rawIds)
                    ? array_map('intval', $rawIds)
                    : array_map('intval', array_filter(explode(',', (string) $rawIds), static fn ($s) => $s !== ''));
                $allowedCatalogProcessIds = array_values(array_intersect($assignedCatalogProcessIds, $requested));
            }
        }

        $ndtComponentsForForm = $filteredTdrProcesses;
        $processTdrComponentsForForm = $filteredTdrProcesses;
        if ($request->has('process_ids')) {
            $ndtComponentsForForm = $filteredTdrProcesses->filter(function ($tp) use ($allowedCatalogProcessIds) {
                if (count($allowedCatalogProcessIds) === 0) {
                    return false;
                }
                $raw = TdrProcess::normalizeStoredProcessIds($tp->processes);
                foreach ($raw as $id) {
                    if (in_array((int) $id, $allowedCatalogProcessIds, true)) {
                        return true;
                    }
                }

                return false;
            })->values();

            $processTdrComponentsForForm = collect();
            foreach ($filteredTdrProcesses as $tp) {
                $raw = TdrProcess::normalizeStoredProcessIds($tp->processes);
                $filteredJson = array_values(array_filter(
                    $raw,
                    static fn ($pid) => in_array((int) $pid, $allowedCatalogProcessIds, true)
                ));
                if (count($filteredJson) === 0) {
                    continue;
                }
                $clone = clone $tp;
                $clone->setAttribute('processes', $filteredJson);
                $processTdrComponentsForForm->push($clone);
            }
        }

        // Базовые данные для представления (для объединённой группы Machining / Machining (EC) заголовок — «Machining»)
        $displayProcessName = $isMachiningMergeGroup
            ? (ProcessName::machiningMachiningEcRepresentative() ?? $processName)
            : $processName;
        $viewData = [
            'module' => 'tdr-processes',
            'current_wo' => $current_wo,
            'components' => $components,
            'manuals' => Manual::where('id', $manual_id)->get(),
            'manual_id' => $manual_id,
            'process_name' => $displayProcessName,
            'selectedVendor' => $selectedVendor,
            'tdrs' => $tdrIds->toArray(),
            'machining_header_manual_libs' => ProcessName::isMachiningPrintedForm($displayProcessName)
                ? Manual::orderedLibValuesForManualIds(Manual::manualIdsForWorkorder((int) $current_wo->id))
                : [],
        ];

        // Добавляем первый компонент для заголовка формы (если есть компоненты)
        $firstTdrProcess = $processTdrComponentsForForm->first() ?? $filteredTdrProcesses->first();
        if ($firstTdrProcess && $firstTdrProcess->tdr && $firstTdrProcess->tdr->component) {
            $viewData['component'] = $firstTdrProcess->tdr->component;
        } else {
            // Если нет компонентов, создаем пустой объект
            $viewData['component'] = (object)[
                'name' => 'Multiple Components',
                'part_number' => 'Various',
                'ipl_num' => 'Various'
            ];
        }

        // Обработка NDT формы (если нужно)
        if ($processName->process_sheet_name == 'NDT') {
            $processNames = ProcessName::whereIdentityNames([
                'NDT-1', 'NDT-2', 'NDT-3', 'NDT-4', 'NDT-5', 'NDT-6', 'NDT-7', 'NDT-8',
                'Eddy Current Test', 'BNI'
            ])->where('print_form', true)->pluck('id', 'identity_name');

            $ndt_ids = [
                'ndt1_name_id' => $processNames['NDT-1'] ?? null,
                'ndt2_name_id' => $processNames['NDT-2'] ?? null,
                'ndt3_name_id' => $processNames['NDT-3'] ?? null,
                'ndt4_name_id' => $processNames['NDT-4'] ?? null,
                'ndt5_name_id' => $processNames['BNI'] ?? $processNames['NDT-5'] ?? null,
                'ndt6_name_id' => $processNames['Eddy Current Test'] ?? $processNames['NDT-6'] ?? null,
                'ndt7_name_id' => $processNames['NDT-7'] ?? null,
                'ndt8_name_id' => $processNames['NDT-8'] ?? null,
            ];
            $ndt_ids_filtered = array_filter($ndt_ids);

            $ndt_processes_query = Process::whereIn('id', $manualProcesses)
                ->whereIn('process_names_id', $ndt_ids_filtered);
            if (count($allowedCatalogProcessIds) > 0) {
                $ndt_processes_query->whereIn('id', $allowedCatalogProcessIds);
            } else {
                $ndt_processes_query->whereRaw('1 = 0');
            }
            $ndt_processes = $ndt_processes_query->get();

            return view('admin.tdr-processes.processesForm', array_merge($viewData, [
                'ndt_processes' => $ndt_processes,
                'selectedVendor' => $selectedVendor,
                'ndt_components' => $ndtComponentsForForm,
                'current_ndt_id' => $processName->id
            ], $ndt_ids));
        }

        // Обычные процессы: справочник для выбранного process_names_id (или Machining + Machining (EC) вместе) и операции из маршрута (JSON)
        $process_components_query = Process::whereIn('id', $manualProcesses);
        if ($isMachiningMergeGroup && count($machiningMergeNameIds) > 0) {
            $process_components_query->whereIn('process_names_id', $machiningMergeNameIds);
        } else {
            $process_components_query->where('process_names_id', $processNameId);
        }
        if (count($allowedCatalogProcessIds) > 0) {
            $process_components_query->whereIn('id', $allowedCatalogProcessIds);
        } else {
            $process_components_query->whereRaw('1 = 0');
        }
        $process_components = $process_components_query->get();

        return view('admin.tdr-processes.processesForm', array_merge($viewData, [
            'process_components' => $process_components,
            'selectedVendor' => $selectedVendor,
            'process_tdr_components' => $processTdrComponentsForForm
        ]));
    }

    /**
     * Display TDR Report (tabbed layout).
     *
     * @param int $id Workorder ID
     * @return Application|Factory|View
     */
    public function show($id)
    {
        $viewData = $this->getShowData($id);
        return view('admin.tdrs.show', $viewData);
    }

    public function showFragments(Request $request, $id)
    {
        if ($request->boolean('std_workflow_papers')) {
            $current_wo = Workorder::with(['unit.manuals', 'instruction'])->findOrFail($id);
            abort_unless($request->user()?->can('workorders.view', $current_wo) && $current_wo->usesStdReview(), 403);
            $this->showCalculation = new \App\Services\WorkorderFormCalculation($current_wo);

            return response()->json([
                'std' => view('admin.tdrs.partials.std-paper-group', [
                    'current_wo' => $current_wo,
                    'stdFormCounts' => $this->stdFormCounts($current_wo),
                ])->render(),
                'prl' => view('admin.tdrs.partials.prl-paper-group', [
                    'current_wo' => $current_wo,
                    'prlPartsCount' => (int) $this->showCalculation->printedPrlRows()->sum('qty'),
                ])->render(),
            ])->header('Cache-Control', 'no-store, private');
        }

        return response()->view('admin.tdrs.partials.show-fragments', $this->getShowData($id, true))
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Prepare data for TDR show view.
     *
     * @param int $id Workorder ID
     * @return array
     */
    private function getShowData($id, bool $tdrFragment = false)
    {
        $current_wo = Workorder::with(['unit.manuals.builder', 'instruction'])->findOrFail($id);
        $this->showCalculation = new \App\Services\WorkorderFormCalculation($current_wo);
        $units = Unit::all();
        $user = Auth::user();
        $user_wo = $current_wo->user_id;
        $customers = Customer::all();
        $manual_id = $current_wo->unit->manual_id;
        $form_type = 112;
        $trainings = Training::where('manuals_id', $manual_id)
            ->where('user_id', $user_wo)
            ->where('form_type', $form_type)
            ->orderBy('date_training', 'desc')
            ->first();

        $manualAccess = $this->tdrManualSelectionAccess($user, $current_wo);
        $manuals = $manualAccess['manuals'];
        $canManageAllManualParts = $manualAccess['can_manage_all'];
        $allowedManualIds = $manualAccess['allowed_manual_ids'];
        $canManageManualParts = $canManageAllManualParts
            || in_array((int) $manual_id, $allowedManualIds, true);
        $log_card = LogCard::where('workorder_id', $current_wo->id)->first();
        $logCardSerialsByComponent = $this->logCardSerialsByComponent($log_card);
        $logCardTdrAccess = app(LogCardTdrAccessService::class)->forWorkorder($current_wo, $user);
        $showDestructionCert = LogCardDestructionCertificate::availableFor($current_wo);
        $woBushing = WoBushing::where('workorder_id', $current_wo->id)->first();
        $components = $tdrFragment ? collect() : $this->sortComponentsForIplSelection($this->filterComponentsForUnit(
            Component::where('manual_id', $manual_id)
                ->with('assemblies:id,component_id,assy_part_number,assy_ipl_num,units_assy,sort_order')
                ->get(),
            $current_wo
        ));
        $bushingComponents = BushingPrlGrouping::candidates($components);
        $hasBushings = $bushingComponents->isNotEmpty();
        $bushingPrlCount = $tdrFragment ? 0 : app(TdrPrintFormController::class)->countBushingPrlRows($current_wo);
        $kitComponents = $this->filterComponentsForUnit(
            Component::query()
                ->whereIn('manual_id', $current_wo->usedManualIds())
                ->where('kit', true)
                ->get(),
            $current_wo
        );
        if (! $current_wo->isOverhaul() || $current_wo->scope_type === Unit::SCOPE_COMPONENT) {
            $kitComponents = collect();
        }
        $kitBushingIds = BushingPrlGrouping::candidates($kitComponents)->pluck('id');
        $bushingGroupKeys = $this->showCalculation->grouping->explicitKeys($kitComponents->pluck('manual_id')->all(), 'bushing');
        $kitPrlCount = $this->countKitPrlGroups(
            $kitComponents->whereNotIn('id', $kitBushingIds)
        ) + $kitComponents
            ->whereIn('id', $kitBushingIds)
            ->groupBy(fn (Component $component): string => BushingPrlGrouping::groupKeyForComponent($component, $bushingGroupKeys))
            ->count();
        $stdFormCounts = ! $tdrFragment && $current_wo->usesStdProcesses() ? $this->stdFormCounts($current_wo) : [];
        $spFormColumnsCount = $tdrFragment ? 0 : $this->countSpecProcessFormColumns($current_wo);
        $bushingSpFormColumnsCount = $tdrFragment ? 0 : $this->countBushingSpecProcessColumns($woBushing);
        $rmFormRowsCount = $tdrFragment ? 0 : $this->countRmFormRows($current_wo);
        $tdrFormRowsCount = $tdrFragment ? 0 : $this->countTdrFormRows($current_wo);
        $code = Code::missing();
        $missingCondition = Condition::partsMissing();
        $conditions = Condition::all();
        $necessary = Necessary::where('name', 'Order New')->first();

        $processParts = Tdr::where('workorder_id', $current_wo->id)
            ->where('component_id', '!=', null)
            ->when($necessary, function ($query) use ($necessary) {
                return $query->where('necessaries_id', '!=', $necessary->id);
            })
            ->with(['component' => function($query) {
                $query->select('id', 'name', 'part_number', 'ipl_num');
            }])
            ->get();

        $hasProcessFormTdrs = Tdr::where('workorder_id', $current_wo->id)
            ->visibleInActiveTable()
            ->exists();

        $inspectsUnit = WorkorderUnitInspection::where('workorder_id', $current_wo->id)
            ->with(['condition' => function($query) { $query->select('id', 'name'); }])
            ->orderBy('id')
            ->get();

        $missingParts = Tdr::where('workorder_id', $current_wo->id)
            ->where(function($query) use ($code) {
                if ($code) {
                    $query->where('codes_id', $code->id);
                } else {
                    $query->where('codes_id', 7);
                }
            })
            ->with([
                'component' => function($query) { $query->withTrashed()->select('id', 'name', 'part_number', 'ipl_num', 'assy_part_number', 'deleted_at'); },
                'orderComponent' => function($query) { $query->withTrashed()->select('id', 'name', 'part_number', 'ipl_num', 'assy_part_number', 'deleted_at'); },
                'orderComponentAssembly' => function($query) { $query->select('id', 'component_id', 'assy_part_number', 'assy_ipl_num'); }
            ])
            ->get();
        $missingParts = $this->sortTdrsByDisplayedIpl($missingParts);
        $missingPartsCount = $missingParts->sum('qty');
        $hasMissingParts = $missingPartsCount > 0;

        $missingCodeId = $code ? $code->id : 7;
        $orderNewNecessaryId = $necessary ? $necessary->id : 2;

        $orderedPartsQuery = Tdr::query()
            ->orderedParts($current_wo->id, $orderNewNecessaryId, $missingCodeId);

        $ordersParts = (clone $orderedPartsQuery)
            ->with(['codes', 'component' => function($query) {
                $query->withTrashed()->select('id', 'name', 'part_number', 'ipl_num', 'deleted_at');
            }])
            ->get();
        $ordersParts = $this->sortTdrsByDisplayedIpl($ordersParts);

        $orderedPartsCount = (clone $orderedPartsQuery)->sum('qty');
        $hasOrderedParts = $orderedPartsCount > 0;

        $ordersPartsNew = (clone $orderedPartsQuery)
            ->with(['codes', 'orderComponent' => function($query) {
                $query->withTrashed()->select('id', 'name', 'part_number', 'ipl_num', 'deleted_at')->with('media');
            }, 'orderComponentAssembly' => function($query) {
                $query->select('id', 'component_id', 'assy_part_number', 'assy_ipl_num');
            }])
            ->get();
        $ordersPartsNew = $this->sortTdrsByDisplayedIpl($ordersPartsNew);

        $prl_parts = Tdr::query()
            ->prlParts($current_wo->id, $orderNewNecessaryId, $missingCodeId)
            ->with([
                'component' => function($query) { $query->select('id', 'name', 'part_number', 'ipl_num'); },
                'orderComponent' => function($query) { $query->select('id', 'name', 'part_number', 'ipl_num'); },
                'orderComponentAssembly' => function($query) { $query->select('id', 'component_id', 'assy_part_number', 'assy_ipl_num'); }
            ])
            ->get();
        // Count the final printed quantities, including KIT/Kit_E supply,
        // assembly coverage and the routing of overhaul bushings to KIT.
        $prlPartsCount = (int) $this->showCalculation->printedPrlRows()->sum('qty');

        $planes = Plane::all();
        $builders = Builder::all();
        $instruction = Instruction::all();
        $dimensionFigures = \App\Models\ManualDimensionFigure::where('manual_id', $manual_id)
            ->orderBy('sort_order')->get(['id', 'title', 'figure_type']);
        $necessaries = Necessary::all();
        $unit_conditions = Condition::availableForInspection($current_wo->id)->get();
        $component_conditions = Condition::active()->where('unit', false)->get();
        $codes = Code::all();

        $tdrs = Tdr::where('workorder_id', $current_wo->id)
            ->with([
                'component' => function($query) { $query->select('id', 'name', 'part_number', 'ipl_num', 'deleted_at')->with('media'); },
                'conditions'
            ])
            ->inDisplayOrder()
            ->get();

        $ecRelatedProcessNameIds = ProcessName::query()
            ->whereIdentityNames(['EC', 'Machining (EC)', 'Machining(EC)'])
            ->pluck('id');
        $tdrEcIds = TdrProcess::query()
            ->whereIn('tdrs_id', $tdrs->pluck('id'))
            ->where(function ($query) use ($ecRelatedProcessNameIds) {
                $query->where('ec', true)
                    ->orWhereIn('process_names_id', $ecRelatedProcessNameIds);
            })
            ->pluck('tdrs_id')
            ->map(fn ($tdrId) => (int) $tdrId)
            ->unique()
            ->values();
        $roLockedTdrIds = TdrProcess::query()
            ->whereIn('tdrs_id', $tdrs->pluck('id'))
            ->whereNotNull('repair_order')
            ->get(['tdrs_id', 'repair_order'])
            ->filter(fn (TdrProcess $process): bool => filled(trim((string) $process->repair_order)))
            ->pluck('tdrs_id')
            ->map(fn ($tdrId): int => (int) $tdrId)
            ->unique()
            ->values();
        $vendors = Vendor::all();

        $groupFormTdrs = Tdr::where('workorder_id', $current_wo->id)
            ->where('component_id', '!=', null)
            ->when($necessary, function ($query) use ($necessary) {
                return $query->where('necessaries_id', '!=', $necessary->id);
            })
            ->where('use_process_forms', true)
            ->with('component')
            ->get();

        $groupFormTdrProcessQuery = TdrProcess::query()
            ->whereIn('tdrs_id', $groupFormTdrs->pluck('id'));
        $this->applyStdListProcessesVisibilityForWorkorder($current_wo, $groupFormTdrProcessQuery);
        $groupFormTdrProcesses = $groupFormTdrProcessQuery
            ->with('processName')
            ->orderBy('sort_order')
            ->get();

        $builtProcessGroups = $this->buildProcessGroupModalRows($groupFormTdrs, $groupFormTdrProcesses);
        $processGroups = $builtProcessGroups['processGroups'];
        $totalQty = $builtProcessGroups['totalQty'];

        $hasTransfers = Transfer::where('workorder_id', $current_wo->id)
            ->orWhere('workorder_source', $current_wo->id)
            ->exists();

        $transfersIncomingGroupsWithMultiple = collect();
        $transfersHasOutgoingGroup = false;
        if ($hasTransfers) {
            $incomingTransfersHeader = Transfer::with('workorderSource')->where('workorder_id', $current_wo->id)->get();
            $outgoingTransfersHeader = Transfer::where('workorder_source', $current_wo->id)->get();
            $transfersIncomingGroupsWithMultiple = $incomingTransfersHeader->groupBy('workorder_source')->filter(function ($group) {
                return $group->count() > 1;
            });
            $transfersHasOutgoingGroup = $outgoingTransfersHeader->count() > 1;
        }

        $hasExtraProcessRecords = ExtraProcess::where('workorder_id', $current_wo->id)->exists();
        $hasExtraProcessRecordsMoreThanOne = ExtraProcess::where('workorder_id', $current_wo->id)->count() > 1;

        $showLogCardTab = true;

        $tdrUiSettings = \App\Models\UserUiSetting::query()
            ->where('user_id', $user->id)->where('scope', 'tdrs.show')
            ->whereIn('key', ["activeTab:{$id}", "pendingNotification:{$id}"])
            ->pluck('value', 'key')->all();
        $userUiSettingsInitial = ['tdrs.show' => (object) $tdrUiSettings];
        $allowedTabs = ['tab-tdr', 'tab-log-card', 'tab-bushing', 'tab-rm-reports'];
        if ($hasTransfers) $allowedTabs[] = 'tab-transfers';
        if (! $user->roleIs(['Shipping', 'Paint', 'Machining'])) $allowedTabs[] = 'tab-measurements';
        $initialTdrTab = $tdrUiSettings["activeTab:{$id}"] ?? 'tab-tdr';
        if (! in_array($initialTdrTab, $allowedTabs, true)) $initialTdrTab = 'tab-tdr';
        $documentCount = $current_wo->media()->where('collection_name', 'pdfs')->count();

        // Broader inspection choices must not inflate the KIT/PRL counters above.
        $components = $tdrFragment ? collect() : $this->sortComponentsForIplSelection($this->filterComponentsForUnit(
            Component::where('manual_id', $manual_id)
                ->with('assemblies:id,component_id,assy_part_number,assy_ipl_num,units_assy,sort_order')
                ->get(),
            $current_wo,
            true
        ));

        return compact(
            'current_wo', 'tdrs', 'units', 'components', 'user', 'customers',
            'manuals', 'builders', 'planes', 'instruction', 'necessary',
            'necessaries', 'unit_conditions', 'component_conditions',
            'codes', 'conditions', 'missingParts', 'ordersParts', 'inspectsUnit',
            'processParts', 'ordersPartsNew', 'trainings', 'user_wo', 'manual_id', 'log_card', 'woBushing', 'hasBushings', 'bushingPrlCount', 'kitPrlCount', 'prl_parts', 'prlPartsCount', 'tdrEcIds', 'roLockedTdrIds', 'vendors', 'processGroups', 'totalQty', 'hasTransfers',
            'transfersIncomingGroupsWithMultiple', 'transfersHasOutgoingGroup',
            'hasMissingParts', 'missingCondition', 'missingPartsCount', 'orderedPartsCount', 'hasOrderedParts', 'hasProcessFormTdrs',
            'stdFormCounts', 'spFormColumnsCount', 'bushingSpFormColumnsCount', 'rmFormRowsCount', 'tdrFormRowsCount',
            'hasExtraProcessRecords', 'hasExtraProcessRecordsMoreThanOne', 'showLogCardTab',
            'showDestructionCert', 'logCardTdrAccess',
            'logCardSerialsByComponent',
            'allowedManualIds', 'canManageManualParts', 'canManageAllManualParts',
            'dimensionFigures', 'userUiSettingsInitial', 'initialTdrTab', 'documentCount', 'tdrFragment'
        );
    }

    public function reorder(Request $request, Workorder $workorder)
    {
        $validated = $request->validate([
            'tdr_ids' => ['required', 'array', 'min:1'],
            'tdr_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $submittedIds = collect($validated['tdr_ids'])
            ->map(fn ($id): int => (int) $id)
            ->values();

        $visibleIds = Tdr::query()
            ->where('workorder_id', $workorder->id)
            ->visibleInActiveTable()
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values();

        if ($submittedIds->count() !== $visibleIds->count()
            || $submittedIds->diff($visibleIds)->isNotEmpty()
            || $visibleIds->diff($submittedIds)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'tdr_ids' => __('The TDR list changed. Refresh the page and try again.'),
            ]);
        }

        $remainingIds = Tdr::query()
            ->where('workorder_id', $workorder->id)
            ->where('use_process_forms', true)
            ->whereNotIn('id', $submittedIds)
            ->inDisplayOrder()
            ->pluck('id');

        $orderedIds = $submittedIds->concat($remainingIds)->values();

        DB::transaction(function () use ($orderedIds, $workorder): void {
            foreach ($orderedIds as $index => $tdrId) {
                Tdr::query()
                    ->where('workorder_id', $workorder->id)
                    ->whereKey($tdrId)
                    ->update(['sort_order' => $index + 1]);
            }
        });

        return response()->json([
            'success' => true,
            'tdr_ids' => $submittedIds->all(),
        ]);
    }


    /**
     * Show the form for editing the specified resource.
     *
     * @param int $id
     * @return Application|Factory|View
     */
    public function edit($id)
    {

        $current_tdr = Tdr::findOrFail($id);

        $manuals = Manual::all();
        $units = Unit::all();

        $workorder = Workorder::where('id', $current_tdr) ->get();


        $necessaries = Necessary::all();
        $conditions = Condition::all();
        $codes = Code::all();
        $components =Tdr::where('id', 'component_id')
            ->with('codes')
            ->with('component')
            ->with('necessaries')
            ->with('conditions')
            ->get();

//            $current_wo = $current_tdr->workorder->id;


        return view('admin.tdrs.edit', compact('current_tdr', 'workorder', 'units', 'necessaries', 'conditions', 'codes','components','manuals'));

    }

    /**
     * Return edit form partial for modal (AJAX).
     *
     * @param int $id TDR id
     * @return \Illuminate\View\View
     */
    public function editForm($id)
    {
        $current_tdr = Tdr::with(['workorder.unit', 'component'])->findOrFail($id);
        $codes = Code::all();
        $necessaries = Necessary::all();
        $manuals = Manual::all();
        $canReplaceTdrComponent = (bool) (Auth::user()?->can('feature.tdrs.replace_component') ?? false);
        $components = collect();

        if ($canReplaceTdrComponent && $current_tdr->workorder?->unit?->manual_id) {
            $components = $this->filterComponentsForUnit(
                Component::query()
                    ->whereIn('manual_id', $current_tdr->workorder->usedManualIds())
                    ->select('id', 'part_number', 'name', 'ipl_num', 'units_assy', 'kit', 'np', 'kit_e', 'eff_code', 'is_bush')
                    ->get(),
                $current_tdr->workorder,
                true
            );

            if ($current_tdr->component && ! $components->contains('id', $current_tdr->component->id)) {
                $components->push($current_tdr->component);
            }

            $components = $this->sortComponentsForIplSelection($components);
        }

        return view('admin.tdrs.partials.component-inspection-edit-form', compact(
            'current_tdr',
            'codes',
            'necessaries',
            'manuals',
            'canReplaceTdrComponent',
            'components'
        ));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param \Illuminate\Http\Request $request
     * @param int $id
     * @return \Illuminate\Http\RedirectResponse
     */
    private function validateRepairQuantity(array $values, ?Tdr $tdr = null): void
    {
        $necessaryId = $values['necessaries_id'] ?? $tdr?->necessaries_id;
        if (!Necessary::whereKey($necessaryId)->where('name', 'Repair')->exists()) {
            return;
        }
        $component = Component::find($values['component_id'] ?? $tdr?->component_id);
        if (!$component) {
            return;
        }
        $maximum = max(1, (int) $component->units_assy);
        $qty = (int) ($values['qty'] ?? $tdr?->qty ?? 1);
        if ($qty < 1 || $qty > $maximum) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'qty' => __('Repair quantity must be between 1 and :max (manual quantity).', ['max' => $maximum]),
            ]);
        }
    }

    private function updateManufacturePair(Request $request, Tdr $tdr)
    {
        $rules = [
            'serial_number' => 'sometimes|nullable|string',
            'assy_serial_number' => 'sometimes|nullable|string',
            'description' => 'sometimes|nullable|string',
            'qty' => 'sometimes|required|integer|min:1|max:999999',
            'codes_id' => ['sometimes', 'required', \Illuminate\Validation\Rule::in([$tdr->codes_id])],
            'necessaries_id' => ['sometimes', 'required', \Illuminate\Validation\Rule::in([$tdr->necessaries_id])],
        ];
        if ($request->user()?->can('feature.tdrs.replace_component')) {
            $rules['component_id'] = 'sometimes|required|exists:components,id';
        }
        $validated = $request->validate($rules);
        unset($validated['codes_id'], $validated['necessaries_id']);
        if (isset($validated['component_id'])) {
            $this->validateTdrComponentManuals($tdr->workorder, ['component_id' => $validated['component_id']]);
        }

        DB::transaction(function () use ($tdr, $validated): void {
            // Serialize edits from either side; never identify a pair by P/N alone.
            $query = Tdr::query()->where('workorder_id', $tdr->workorder_id)
                ->whereIn('tdr_type', [Tdr::TYPE_MANUFACTURE_ORDER, Tdr::TYPE_MANUFACTURE_REPAIR]);
            if (filled($tdr->manufacture_pair_id)) {
                $query->where('manufacture_pair_id', $tdr->manufacture_pair_id);
            } else {
                $query->whereNull('manufacture_pair_id')->where('component_id', $tdr->component_id)
                    ->where('created_at', $tdr->created_at);
            }
            $members = $query->orderBy('id')->lockForUpdate()->get();
            $order = $members->first(fn (Tdr $row) => $row->isManufactureOrder());
            $repair = $members->first(fn (Tdr $row) => $row->isManufactureRepair());
            if ($members->count() !== 2 || !$order || !$repair || !$members->contains('id', $tdr->id)
                || $order->component_id !== $repair->component_id || $order->codes_id !== $repair->codes_id) {
                throw ValidationException::withMessages(['tdr' => __('Manufacture pair is incomplete or inconsistent. Refresh the page and check both entries.')]);
            }
            $this->validateRepairQuantity($validated, $repair);
            foreach ($members as $member) {
                $values = $validated;
                if (isset($values['component_id']) && $member->isManufactureOrder()) {
                    $values['order_component_id'] = $values['component_id'];
                }
                // Leave roles, conditions, process flags and existing routes intact.
                $member->update($values);
            }
        });

        $redirect = route('tdrs.show', ['id' => $tdr->workorder_id]);
        if ($request->wantsJson() || $request->ajax()) {
            return response()->json(['success' => true, 'redirect' => $redirect]);
        }
        return redirect($redirect)->with('success', __('Both Manufacture entries updated successfully.'));
    }

    public function update(Request $request, $id)
    {
        // Находим запись Tdr по ID
        $tdr = Tdr::findOrFail($id);

        if ($tdr->isManufacturePairMember()) {
            return $this->updateManufacturePair($request, $tdr);
        }

        $canReplaceTdrComponent = (bool) ($request->user()?->can('feature.tdrs.replace_component') ?? false);

        // Валидация входных данных
        $rules = [
            'serial_number' => 'nullable|string',
            'assy_serial_number' => 'nullable|string',
            'codes_id' => 'nullable|exists:codes,id',
            'necessaries_id' => 'nullable|exists:necessaries,id',
            'description' => 'nullable|string',
            'qty' => 'sometimes|nullable|integer|min:1|max:999999',
        ];

        if ($canReplaceTdrComponent) {
            $rules['component_id'] = 'nullable|exists:components,id';
        }

        $validated = $request->validate($rules);
        if (array_key_exists('qty', $validated)) {
            $validated['qty'] = (int) ($validated['qty'] ?? 1);
        }

        if (! $canReplaceTdrComponent) {
            unset($validated['component_id']);
        }

        if (array_key_exists('component_id', $validated)) {
            $tdr->loadMissing('workorder.unit');
            $this->validateTdrComponentManuals($tdr->workorder, [
                'component_id' => $validated['component_id'],
            ]);
        }

        $this->validateRepairQuantity($validated, $tdr);
        $orderNewNecessary = Necessary::where('name', 'Order New')->first();
        $isOrderNew = $orderNewNecessary
            && isset($validated['necessaries_id'])
            && (int) $validated['necessaries_id'] === (int) $orderNewNecessary->id;

        DB::transaction(function () use ($tdr, $validated, $isOrderNew): void {
            $lockedTdr = Tdr::query()->lockForUpdate()->findOrFail($tdr->id);

            if ($isOrderNew) {
                $validated['use_process_forms'] = false;
                $validated['tdr_type'] = Tdr::TYPE_ORDER_NEW;
                $validated['order_component_id'] = $lockedTdr->order_component_id
                    ?: ($validated['component_id'] ?? $lockedTdr->component_id);

                // Validate the actual replacement before deleting the repair route.
                if (Component::withTrashed()->whereKey($validated['order_component_id'])->where('np', true)->exists()) {
                    throw ValidationException::withMessages([
                        'order_component_id' => __('NP parts cannot be ordered'),
                    ]);
                }

                // Order New has no repair/process route. Delete model instances so
                // activity logging runs; machining work steps are removed by FK cascade.
                $lockedTdr->tdrProcesses()->get()->each->delete();

                Workorder::query()
                    ->whereKey($lockedTdr->workorder_id)
                    ->update(['new_parts' => true]);
            }

            $lockedTdr->update($validated);
        });

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json(['success' => true, 'redirect' => route('tdrs.show', ['id' => $request->workorder_id])]);
        }

        // Перенаправляем на страницу просмотра с сообщением об успехе
        return redirect()
            ->route('tdrs.show', ['id' => $request->workorder_id])
            ->with('success', 'TDR for Component updated successfully');
    }





    // Не забудьте добавить use League\Csv\Reader; вверху файла!






    /**
     * Разбиение строк Stress/CAD std-форм по страницам на сервере.
     * Элементы: kind = manual | data | empty.
     *
     * @param  array<int, object>  $components  объекты с полем manual (как в stress/cad)
     * @return array<int, array<int, array<string, mixed>>>
     */




    /**
     * Находит индекс колонки по возможным названиям
     */















    /**
     * Remove the specified resource from storage.
     *
     * @param int $id
     * @return \Illuminate\Http\RedirectResponse
     */
    private function manufactureRowsForDeletion(Tdr $tdr)
    {
        if (! $tdr->isManufacturePairMember()) {
            return collect([$tdr]);
        }

        $membersQuery = Tdr::query()
            ->where('workorder_id', $tdr->workorder_id)
            ->whereIn('tdr_type', [Tdr::TYPE_MANUFACTURE_ORDER, Tdr::TYPE_MANUFACTURE_REPAIR]);

        if (filled($tdr->manufacture_pair_id)) {
            $members = $membersQuery
                ->where('manufacture_pair_id', $tdr->manufacture_pair_id)
                ->get();
        } else {
            $members = $membersQuery
                ->where('component_id', $tdr->component_id)
                ->where('created_at', $tdr->created_at)
                ->get();
        }

        $hasOrder = $members->contains(fn (Tdr $member): bool => $member->isManufactureOrder());
        $hasRepair = $members->contains(fn (Tdr $member): bool => $member->isManufactureRepair());

        return $members->count() === 2 && $hasOrder && $hasRepair
            ? $members
            : collect([$tdr]);
    }

    public function destroy(Request $request, $id)
    {
        // Логируем начало метода
        // Log::info('Начало удаления записи TDR с ID: ' . $id);

        // Найти запись Tdr по ID
        $tdr = Tdr::findOrFail($id);

        // Запомнить workorder_id и codes_id для дальнейшего использования
        $workorderId = $tdr->workorder_id;
        $tdrCodesId = $tdr->codes_id;
        $tdrIdsToDelete = $this->manufactureRowsForDeletion($tdr)->pluck('id')->all();

        $restrictedByAssignedProcessRo = ($request->user()?->roleIs(['Technician', 'Team Leader']) ?? false)
            && TdrProcess::query()
                ->whereIn('tdrs_id', $tdrIdsToDelete)
                ->whereNotNull('repair_order')
                ->get(['repair_order'])
                ->contains(fn (TdrProcess $process): bool => filled(trim((string) $process->repair_order)));

        if ($restrictedByAssignedProcessRo) {
            $message = __('A TDR containing a process with an assigned RO can only be deleted by an Admin or Manager.');

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $message], 403);
            }

            return back()->with('error', $message);
        }

        // Логируем workorder_id
        // Log::info('Workorder ID: ' . $workorderId);

        // Удалить связанные записи из tdr_processes
        DB::transaction(function () use ($tdr, $tdrIdsToDelete, $workorderId): void {
        TdrProcess::whereIn('tdrs_id', $tdrIdsToDelete)
            ->get()
            ->each
            ->delete();
        // Log::info('Удалены связанные процессы для TDR с ID: ' . $id);

        // Определяем component_id для поиска transfers
        $componentId = $tdr->order_component_id ?? $tdr->component_id;

        // Удалить связанные записи из transfers и клонированные TDR в WO-источниках (если есть)
        if ($componentId) {
            // Находим все transfers, связанные с этим TDR
            $transfers = Transfer::where('workorder_id', $workorderId)
                ->where('component_id', $componentId)
                ->get();

            $deletedTransfers = 0;
            $deletedClonedTdrs = 0;

            // Код Missing (для управления флагом part_missing в workorders источников)
            $missingCode = Code::missing();

            foreach ($transfers as $transfer) {
                // Для каждого transfer пытаемся удалить "клонированный" TDR в workorder_source
                if ($transfer->workorder_source) {
                    $cloned = Tdr::where('workorder_id', $transfer->workorder_source)
                        ->where(function ($q) use ($tdr) {
                            // Пытаемся найти запись, максимально похожую на исходный TDR
                            $q->where('component_id', $tdr->component_id)
                                ->where('order_component_id', $tdr->order_component_id)
                                ->where('codes_id', $tdr->codes_id)
                                ->where('conditions_id', $tdr->conditions_id)
                                ->where('necessaries_id', $tdr->necessaries_id)
                                ->where('qty', $tdr->qty)
                                ->where('serial_number', $tdr->serial_number);
                        })
                        ->where('id', '!=', $tdr->id)
                        ->orderByDesc('id') // берём самую "свежую" как вероятный клон
                        ->first();

                    if ($cloned) {
                        $cloned->delete();
                        $deletedClonedTdrs++;
                        // Log::info('Удалён клонированный TDR с ID: ' . $cloned->id . ' в WO-источнике: ' . $transfer->workorder_source);

                        // Если это была запись с кодом Missing, возможно нужно обновить part_missing для WO-источника
                        if ($missingCode && $tdr->codes_id === $missingCode->id) {
                            $remainingMissingForSource = Tdr::where('workorder_id', $transfer->workorder_source)
                                ->where('codes_id', $missingCode->id)
                                ->count();

                            if ($remainingMissingForSource === 0) {
                                $sourceWo = Workorder::find($transfer->workorder_source);
                                if ($sourceWo && $sourceWo->part_missing) {
                                    $sourceWo->part_missing = false;
                                    $sourceWo->save();
                                    // Log::info('Флаг part_missing для WO-источника ' . $transfer->workorder_source . ' обновлён на false (после удаления клонированного Missing TDR).');
                                }

                            }
                        }
                    }
                }

                $transfer->delete();
                $deletedTransfers++;
            }

            if ($deletedTransfers > 0) {
                // Log::info('Удалены связанные transfers для TDR с ID: ' . $id . ' (удалено transfers: ' . $deletedTransfers . ', удалено клонированных TDR: ' . $deletedClonedTdrs . ')');
            }
        }

        // Удалить запись Tdr
        Tdr::query()->whereIn('id', $tdrIdsToDelete)->get()->each->delete();
        });
        // Log::info('Запись Tdr с ID: ' . $id . ' была удалена.');



        // Найти necessary с именем 'Missing'
        $necessary = Necessary::where('name', 'Order New')->first();
        // Log::info('Найден necessary с именем "Order New": ' . ($necessary ? 'Да' : 'Нет'));

        if ($necessary) {
            // Проверить, если это последняя запись с necessaries_id = $necessary->id
            $remainingPartsWithNecessary = Tdr::where('workorder_id', $workorderId)
                ->where('necessaries_id', $necessary->id)
                ->count();
            // Log::info('Оставшиеся записи с кодом Order New для workorder_id ' . $workorderId . ': ' .
            //     $remainingPartsWithNecessary);
            if ($remainingPartsWithNecessary == 0) {
                // Обновляем поле part_missing в workorder
                $workorder = Workorder::find($workorderId);
                if ($workorder && $workorder->new_parts == true) {
                    // Меняем на false, если part_missing равно true
                    $workorder->new_parts = false;
                    $workorder->save();
                    // Log::info('Поле new_parts для workorder_id ' . $workorderId . ' обновлено на false');
                } else {
                    // Log::info('Поле new_parts для workorder_id ' . $workorderId . ' уже false или workorder не найден.');
                }

            }
        }

        // Найти код с именем 'Missing'
        $code = Code::missing();
        // Log::info('Найден код с именем "Missing": ' . ($code ? 'Да' : 'Нет'));

        // Проверяем, была ли удаляемая запись с кодом Missing
        $wasMissingRecord = $code && (int) $tdrCodesId === (int) $code->id;
        // Log::info('Удаляемая запись была с кодом Missing: ' . ($wasMissingRecord ? 'Да' : 'Нет') . ' (codes_id: ' . $tdrCodesId . ')');

        if ($wasMissingRecord) {
            // Проверить, если это последняя запись с codes_id = $code->id
            // Запись уже удалена выше, поэтому проверяем оставшиеся
            $remainingPartsWithCodes7 = Tdr::where('workorder_id', $workorderId)
                ->where('codes_id', $code->id)
                ->count();

            // Log::info('Оставшиеся записи с кодом Missing для workorder_id ' . $workorderId . ': ' . $remainingPartsWithCodes7);

            // Если это была последняя запись с таким кодом, обновляем поле part_missing в workorder
            if ($remainingPartsWithCodes7 == 0) {
                // Обновляем поле part_missing в workorder
                $workorder = Workorder::find($workorderId);

                if ($workorder && $workorder->part_missing === true) {
                    // Меняем на false, если part_missing равно true
                    $workorder->part_missing = false;
                    $workorder->save();
                    // Log::info('Поле part_missing для workorder_id ' . $workorderId . ' обновлено на false');
                } else {
                    // Log::info('Поле part_missing для workorder_id ' . $workorderId . ' уже false или workorder не найден.');
                }

                // Удаляем старые пустые записи с missingCondition (созданные до изменений)
                $missingCondition = Condition::partsMissing();
                if ($missingCondition) {
                    $emptyMissingRecords = Tdr::where('workorder_id', $workorderId)
                        ->unitInspections()
                        ->where('conditions_id', $missingCondition->id)
                        ->whereNull('codes_id')
                        ->get();

                    foreach ($emptyMissingRecords as $emptyRecord) {
                        $emptyRecord->delete();
                        // Log::info('Удалена старая пустая запись с condition_id ' . $missingCondition->id . ' для workorder_id ' . $workorderId);
                    }
                }
            }
        }

        return redirect()->route('tdrs.show', ['id' => $workorderId])
            ->with('success', 'Record deleted successfully.');
    }

    /**
     * Расчет сумм NDT из данных CSV для рабочего заказа
     * Та же логика, что и ndtStd: min(QTY из строки STD, units_assy), excludedQty, tdrQty
     *
     * @param int $workorder_id ID рабочего заказа
     * @return array{total: int, mpi: int, fpi: int} Массив с общими суммами,
     *     MPI и FPI
     */



    /**
     * Приводит строку к сопоставимому виду: заменяет кириллицу на латиницу,
     * переводит в верхний регистр и удаляет все не буквенно-цифровые символы
     */

    /**
     * Проверяет, нужно ли пропустить элемент на основе существующих IPL номеров
     */

    /**
     * Обновление po_num или received для записи Tdr
     */
    public function updatePartField(Request $request, $id)
    {
        \App\Services\PartReceiptAudit::authorize();
        $tdr = Tdr::findOrFail($id);
        $request->merge(['row_key' => 'tdr:'.$tdr->id]);
        return app(WorkorderPartReceiptController::class)->update(
            $request, Workorder::findOrFail($tdr->workorder_id), app(\App\Services\WorkorderPartsList::class)
        );
    }
    /**
     * Четыре процесса STD List (имена из WorkorderStdListProcessesService) в выборке —
     * если STD включены для Instruction воркордера (как Main / Paint).
     */
    private function applyStdListProcessesVisibilityForWorkorder(Workorder $currentWo, EloquentBuilder $query): void
    {
        if ($currentWo->usesStdProcesses()) {
            return;
        }

        $stdNames = array_values(WorkorderStdListProcessesService::NAME_BY_KEY);
        $query->where(function ($q) use ($stdNames) {
            $q->whereDoesntHave('processName')
                ->orWhereHas('processName', function ($pn) use ($stdNames) {
                    $pn->whereNotIdentityNames($stdNames);
                });
        });
    }

    private function sortTdrsByDisplayedIpl($tdrs)
    {
        return $tdrs
            ->sort(function (Tdr $left, Tdr $right): int {
                $iplCompare = StdProcess::compareIplValues(
                    $this->displayIplForTdrModalRow($left),
                    $this->displayIplForTdrModalRow($right)
                );

                if ($iplCompare !== 0) {
                    return $iplCompare;
                }

                $partCompare = strnatcasecmp(
                    $this->displayPartNumberForTdrModalRow($left),
                    $this->displayPartNumberForTdrModalRow($right)
                );

                if ($partCompare !== 0) {
                    return $partCompare;
                }

                return ((int) $left->id) <=> ((int) $right->id);
            })
            ->values();
    }

    private function sortComponentsForIplSelection($components)
    {
        return $components
            ->sort(function (Component $left, Component $right): int {
                $iplCompare = StdProcess::compareIplValues((string) $left->ipl_num, (string) $right->ipl_num);

                if ($iplCompare !== 0) {
                    return $iplCompare;
                }

                $partCompare = strnatcasecmp((string) $left->part_number, (string) $right->part_number);

                if ($partCompare !== 0) {
                    return $partCompare;
                }

                return ((int) $left->id) <=> ((int) $right->id);
            })
            ->values();
    }

    private function displayIplForTdrModalRow(Tdr $tdr): string
    {
        return trim((string) (
            $tdr->orderComponentAssembly?->assy_ipl_num
            ?? $tdr->orderComponent?->ipl_num
            ?? $tdr->component?->ipl_num
            ?? ''
        ));
    }

    private function displayPartNumberForTdrModalRow(Tdr $tdr): string
    {
        return trim((string) (
            $tdr->orderComponentAssembly?->assy_part_number
            ?? $tdr->orderComponent?->part_number
            ?? $tdr->component?->part_number
            ?? ''
        ));
    }

    private function stdFormCounts(Workorder $workorder): array
    {
        return [
            'ndt' => $this->countStdFormQty($workorder, StdProcess::STD_NDT),
            'cad' => $this->countStdFormQty($workorder, StdProcess::STD_CAD),
            'stress' => $this->countStdFormQty($workorder, StdProcess::STD_STRESS),
            'paint' => $this->countPaintStdFormQty($workorder),
        ];
    }

    private function countStdFormQty(Workorder $workorder, string $std): int
    {
        return $this->sumStdRowsQty(
            $this->showCalculation ? $this->showCalculation->stdRows($std) : StdProcess::snapshotComponentsForWorkorder($workorder, $std)
        );
    }

    private function countPaintStdFormQty(Workorder $workorder): int
    {
        if ($workorder->usesStdReview()) {
            return $this->countStdFormQty($workorder, StdProcess::STD_PAINT);
        }

        $excludedIplNums = [];
        $missingCode = Code::missing();
        $repairCode = Code::where('name', 'Repair')->first();
        $orderNewNecessary = Necessary::where('name', 'Order New')->first();

        $excludedTdrQuery = Tdr::where('workorder_id', $workorder->id)
            ->whereNotNull('component_id')
            ->with('component:id,manual_id,ipl_num');

        if ($missingCode || $repairCode || $orderNewNecessary) {
            $excludedTdrQuery->where(function ($query) use ($missingCode, $repairCode, $orderNewNecessary): void {
                if ($missingCode) {
                    $query->orWhere('codes_id', $missingCode->id);
                }
                if ($repairCode) {
                    $query->orWhere('codes_id', $repairCode->id);
                }
                if ($orderNewNecessary) {
                    $query->orWhere('necessaries_id', $orderNewNecessary->id);
                }
            });

            foreach ($excludedTdrQuery->get() as $tdr) {
                $ipl = (string) ($tdr->component->ipl_num ?? '');
                $normalizedIpl = $this->normalizeIplNum($ipl);
                if ($normalizedIpl !== '') {
                    $excludedIplNums[(int) $tdr->component->manual_id . '|' . $normalizedIpl] = true;
                }
            }
        }

        $rows = collect($this->showCalculation ? $this->showCalculation->stdRows(StdProcess::STD_PAINT) : StdProcess::snapshotComponentsForWorkorder($workorder, StdProcess::STD_PAINT))
            ->filter(function (array $row) use ($excludedIplNums): bool {
                $normalizedIpl = $this->normalizeIplNum((string) ($row['ipl_num'] ?? ''));
                $manualIplKey = (int) ($row['manual_id'] ?? 0) . '|' . $normalizedIpl;

                return ! isset($excludedIplNums[$manualIplKey]);
            })
            ->all();

        return $this->sumStdRowsQty($rows);
    }

    private function sumStdRowsQty(array $rows): int
    {
        $singleRowsQty = 0;
        $groupedQtyByKey = [];

        foreach ($rows as $row) {
            $qty = ! empty($row['group_crossed_out']) ? 0 : max(1, (int) ($row['qty'] ?? 1));
            $groupKey = $this->stdSuffixVariantCountGroupKey($row);

            if ($groupKey === null) {
                $singleRowsQty += $qty;
                continue;
            }

            if (! array_key_exists($groupKey, $groupedQtyByKey)) {
                $groupedQtyByKey[$groupKey] = $qty;
            } else {
                $groupedQtyByKey[$groupKey] = max($groupedQtyByKey[$groupKey], $qty);
            }
        }

        return $singleRowsQty + array_sum($groupedQtyByKey);
    }

    private function stdSuffixVariantCountGroupKey(array $row): ?string
    {
        return \App\Services\PartVariantGrouping::stdKey($row);
    }

    private function countKitPrlGroups($components): int
    {
        $keys = ($this->showCalculation?->grouping ?? app(\App\Services\PartVariantGrouping::class))->componentKeys($components);
        return collect($components)
            ->groupBy(fn ($component): string => KitPrlGrouping::groupKeyForComponent($component, $keys))
            ->count();
    }

    private function countSpecProcessFormColumns(Workorder $workorder): int
    {
        $quarantineProcessNameId = ProcessName::whereIdentityName('Quarantine')->value('id');

        return Tdr::where('workorder_id', $workorder->id)
            ->visibleInActiveTable()
            ->with('tdrProcesses:id,tdrs_id,process_names_id')
            ->get()
            ->sum(function (Tdr $tdr) use ($quarantineProcessNameId): int {
                if ($quarantineProcessNameId && $tdr->tdrProcesses->contains('process_names_id', (int) $quarantineProcessNameId)) {
                    return 2;
                }

                return 1;
            });
    }

    private function countBushingSpecProcessColumns(?WoBushing $woBushing): int
    {
        return $woBushing
            ? count(app(\App\Services\BushingSpecProcessGroups::class)->build($woBushing->workorder))
            : 0;
    }

    private function countRmFormRows(Workorder $workorder): int
    {
        $savedData = $workorder->rm_report ? json_decode($workorder->rm_report, true) : null;
        $recordIds = collect($savedData['rm_records'] ?? [])
            ->pluck('id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($recordIds === []) {
            return 0;
        }

        return \App\Models\RmReport::whereIn('id', $recordIds)->count();
    }

    private function countTdrFormRows(Workorder $workorder): int
    {
        // Делегируем общему билдеру: число строк формы = count построенных строк,
        // тот же источник, что и рендер (TdrPrintFormController::tdrForm). Так рендер
        // и резерв строк не могут разойтись.
        return count(app(TdrInspectionLinesBuilder::class)->build($workorder));
    }

    private function filterComponentsForUnit($components, Workorder $workorder, bool $forTdrSelection = false)
    {
        if ($forTdrSelection) {
            $components = collect($components)->reject(fn (Component $component) => (bool) $component->is_bush);
        }
        $resolver = app(ManualIplBranchRuleResolver::class);
        $scopeResolver = app(WorkorderPartScopeResolver::class);
        $components = $forTdrSelection
            ? $scopeResolver->filterTdrComponents(collect($components), $workorder)
            : $scopeResolver->filterComponents(collect($components), $workorder);
        $manualId = (int) ($workorder->unit->manual_id ?? 0);
        $unitEff = (string) ($workorder->unit->eff_code ?? '');

        return $components
            ->filter(function (Component $component) use ($resolver, $workorder, $manualId, $unitEff): bool {
                $componentManualId = (int) ($component->manual_id ?: $manualId);
                if (! $resolver->allowsComponentForUnit(
                    $workorder->unit,
                    (string) ($component->ipl_num ?? ''),
                    $componentManualId
                )) {
                    return false;
                }

                $componentEff = (string) ($component->eff_code ?? '');
                if (! StdProcess::stdRowEffMatchesUnit($componentEff, $unitEff)) {
                    return false;
                }

                return true;
            })
            ->values();
    }

    // -------------------------------------------------------------------------
    // B2 Scrap & Order New
    // -------------------------------------------------------------------------

    /**
     * Mark a component TDR as scrapped.
     *
     * Infrastructure only — no UI button wired up yet.
     * The button will be added later in the TDR tab with role-based visibility.
     *
     * PATCH /tdrs/{tdr}/scrap
     */
    public function scrap(Request $request, Tdr $tdr)
    {
        abort_unless($tdr->isComponentTdr(), 422, 'Only component TDRs can be scrapped.');
        abort_if($tdr->isScrapped(), 422, 'This TDR is already marked as scrapped.');

        $data = $request->validate([
            'scrap_reason' => 'required|string|max:1000',
        ]);

        $tdr->update([
            'result_status' => Tdr::RESULT_SCRAPPED,
            'scrap_reason'  => $data['scrap_reason'],
        ]);

        activity()
            ->performedOn($tdr)
            ->withProperties(['scrap_reason' => $data['scrap_reason']])
            ->log('scrapped');

        return response()->json([
            'success'       => true,
            'result_status' => $tdr->result_status,
            'scrap_reason'  => $tdr->scrap_reason,
        ]);
    }
}
