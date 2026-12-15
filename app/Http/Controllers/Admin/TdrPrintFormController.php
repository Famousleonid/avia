<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Builder;
use App\Models\Code;
use App\Models\Component;
use App\Models\Condition;
use App\Models\Customer;
use App\Models\ExtraProcess;
use App\Models\LogCard;
use App\Models\Manual;
use App\Models\ManualProcess;
use App\Models\Necessary;
use App\Models\Process;
use App\Models\ProcessName;
use App\Models\StdProcess;
use App\Models\Tdr;
use App\Models\TdrProcess;
use App\Models\Unit;
use App\Models\User;
use App\Models\WoBushingLine;
use App\Models\Workorder;
use App\Models\WorkorderKitPrlCrossout;
use App\Models\WorkorderUnitInspection;
use App\Models\WorkorderPartGroupSelection;
use App\Services\PartGroupCoverageResolver;
use App\Services\ManualIplBranchRuleResolver;
use App\Services\TdrInspectionLinesBuilder;
use App\Services\WorkorderStdProcessItemsService;
use App\Services\WorkorderStdListProcessesService;
use App\Services\WorkorderPartScopeResolver;
use App\Support\BushingPrlGrouping;
use App\Support\KitPrlGrouping;
use App\Support\LogCardDestructionCertificate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TdrPrintFormController extends Controller
{
    // TODO(tdr-refactor): This is the first extraction from TdrController; split by printed form family before changing form behavior again.
    private const DEFAULT_QTY = 1;
    private const DEFAULT_PROCESS = 1;
    private const PROCESS_TYPE_LOG = 'log';
    private ?PartGroupCoverageResolver $partsCoverageResolver = null;
    private ?\App\Services\PartVariantGrouping $partsGrouping = null;

    /** Share catalogue reads only for this one KIT + PRL calculation. */
    public function receiptRows(Workorder $workorder): array
    {
        $generator = $this->forSnapshot($workorder);
        return [$generator->kitRows($workorder), $generator->prlRows($workorder)];
    }

    public function forSnapshot(Workorder $workorder, ?PartGroupCoverageResolver $coverage = null, ?\App\Services\PartVariantGrouping $grouping = null): self
    {
        $generator = clone $this;
        $generator->partsCoverageResolver = $coverage ?? app(PartGroupCoverageResolver::class)->forSnapshot($workorder);
        $generator->partsGrouping = $grouping ?? app(\App\Services\PartVariantGrouping::class)->forSnapshot();
        return $generator;
    }

    private function coverageResolver(): PartGroupCoverageResolver
    {
        return $this->partsCoverageResolver ?? app(PartGroupCoverageResolver::class);
    }

    public function prlForm(Request $request, $id){
        $current_wo = Workorder::findOrFail($id);
        return $this->renderPrlForm($current_wo, $this->prlPrintRows($current_wo));
    }

    public function prlPrintRows(Workorder $workorder)
    {
        $rows = $this->prlRows($workorder);
        if ($workorder->usesStdReview()) {
            $positions = $this->prlReviewCandidates($workorder)->keyBy('id');

            return $rows->reject(fn ($row): bool => $this->orderBelongsToPrlReview($row, $positions))
                ->values();
        }
        if (! $workorder->isOverhaul() || $workorder->scope_type === Unit::SCOPE_COMPONENT) {
            return $rows;
        }

        // Overhaul bushings are printed once, in KIT / Extra parts. Keep the
        // underlying order rows for receipts, transfers and purchased quantities.
        $componentIds = $rows->map(fn ($row) => data_get($row, 'orderComponent.id')
            ?? data_get($row, 'component.id'))->filter()->unique();
        $bushingIds = Component::query()->whereIn('id', $componentIds)
            ->bushingCandidates()->pluck('id')->mapWithKeys(fn ($id) => [(int) $id => true]);

        return $rows->reject(function ($row) use ($bushingIds): bool {
            // Manufacture is an explicit fabrication order, even for a bushing.
            if ($row instanceof Tdr && $row->isManufactureOrder()) {
                return false;
            }
            // A legacy ASSY ordered via a component is still an assembly order.
            if (data_get($row, 'order_component_assembly_id')) {
                return false;
            }
            $id = (int) (data_get($row, 'orderComponent.id') ?? data_get($row, 'component.id'));
            return data_get($row, 'prl_bushing_group') !== null || $bushingIds->has($id);
        })->values();
    }

    /** Order/receipt rows; printed PRL additionally routes overhaul bushings to KIT. */
    public function prlRows(Workorder $current_wo)
    {
        $necessary = Necessary::where('name', 'Order New')->first();
        $code = Code::missing();

        // PRL includes regular Order New rows and every Missing row. Missing rows
        // created by the part-number workflow may only have component_id populated.
        $ordersParts = $necessary
            ? Tdr::query()
                ->prlParts($current_wo->id, $necessary->id, $code?->id)
                ->withActivePrlComponent()
                ->orderBy('id')
                ->with([
                    'codes',
                    'component' => function($query) {
                        $query->select('id', 'name', 'part_number', 'ipl_num', 'assy_part_number', 'assy_ipl_num', 'manual_id')
                            ->with('manual:id,number');
                    },
                    'orderComponent' => function($query) {
                        $query->select('id', 'name', 'part_number', 'ipl_num', 'assy_part_number', 'assy_ipl_num', 'manual_id')
                            ->with('manual:id,number');
                    },
                    'orderComponentAssembly',
                ])
                ->get()
            : collect();

        // Добавляем поле manual (номер manual) к каждой TDR записи
        $ordersParts = $ordersParts->map(function($tdr) {
            // Определяем, какой компонент использовать: orderComponent или component
            $component = $tdr->orderComponent ?? $tdr->component;

            // Получаем номер manual из связанного компонента
            if ($component && $component->manual) {
                $tdr->manual = $component->manual->number; // Номер manual (например, "32-11-12")
            } else {
                $tdr->manual = null; // Если manual нет, устанавливаем null
            }

            return $tdr;
        });

        $resolver = $this->partsCoverageResolver ?? $this->coverageResolver()->forSnapshot($current_wo);
        $assemblyOptions = $resolver->prlAssemblyOptions($current_wo, $ordersParts);
        $groupCoverage = $resolver->coverageForPrlOrders($current_wo, $ordersParts, $assemblyOptions);
        $remainingCoverage = $groupCoverage;
        $isOverhaul = $current_wo->isOverhaul();
        $ordersParts->each(function (Tdr $tdr) use (&$remainingCoverage, $assemblyOptions, $isOverhaul): void {
            $assemblyId = $tdr->order_component_assembly_id;
            $componentId = $assemblyId
                ? ($assemblyOptions[$assemblyId]->component_id ?? null)
                : ($tdr->order_component_id ?? $tdr->component_id);
            $covered = $remainingCoverage[$componentId] ?? null;
            if (! $covered || $covered['covered_qty'] <= 0 || (! $isOverhaul && $covered['covered_qty'] === PHP_INT_MAX)) {
                return;
            }

            $requiredQty = max(1, (int) ($tdr->qty ?? 1));
            $coveredQty = min($requiredQty, (int) $covered['covered_qty']);
            if ($covered['covered_qty'] !== PHP_INT_MAX) {
                $remainingCoverage[$componentId]['covered_qty'] -= $coveredQty;
            }
            $tdr->group_crossout_reason = (string) $covered['reason'];
            $tdr->group_covered_qty = $coveredQty;
            $tdr->prl_crossed_out = $coveredQty >= $requiredQty;
            if (! $tdr->prl_crossed_out) {
                $tdr->qty = max(1, $requiredQty - $coveredQty);
            }
        });

        // Сортируем TDR записи: сначала по manual (если есть), потом по IPL номерам компонентов
        $ordersParts = $ordersParts->sort(function($a, $b) {
            // Сначала сравниваем по manual
            $manualA = $a->manual ?? '';
            $manualB = $b->manual ?? '';
            $manualCompare = strnatcasecmp($manualA, $manualB);
            if ($manualCompare !== 0) {
                return $manualCompare;
            }

            // Если manual одинаковые или оба null, сравниваем по IPL номерам
            $componentA = $a->orderComponent ?? $a->component;
            $componentB = $b->orderComponent ?? $b->component;
            $assemblyA = $a->orderComponentAssembly ?? null;
            $assemblyB = $b->orderComponentAssembly ?? null;

            // Используем assy_ipl_num если есть, иначе ipl_num
            $iplA = ($assemblyA && $assemblyA->assy_ipl_num)
                ? $assemblyA->assy_ipl_num
                : ($componentA->ipl_num ?? '');
            $iplB = ($assemblyB && $assemblyB->assy_ipl_num)
                ? $assemblyB->assy_ipl_num
                : ($componentB->ipl_num ?? '');

            // Разбиваем IPL номер на части (например, "1-65" -> ["1", "65"])
            $aParts = explode('-', $iplA);
            $bParts = explode('-', $iplB);

            // Сравниваем первую часть (до -)
            $aFirst = (int)($aParts[0] ?? 0);
            $bFirst = (int)($bParts[0] ?? 0);

            if ($aFirst !== $bFirst) {
                return $aFirst - $bFirst;
            }

            // Если первая часть одинаковая, сравниваем вторую часть (после -)
            $aSecond = (int)($aParts[1] ?? 0);
            $bSecond = (int)($bParts[1] ?? 0);

            return $aSecond - $bSecond;
        })->values(); // values() переиндексирует коллекцию после сортировки

        $selectedGroupRows = collect($this->selectedPartGroupPrlRows($current_wo, $ordersParts))->map(
            function (array $row) use (&$remainingCoverage): array {
                $componentId = $row['component']['id'];
                $covered = $remainingCoverage[$componentId]['covered_qty'] ?? 0;
                if ($row['codes']['code'] === 'ASSY' && $covered > 0 && $covered < PHP_INT_MAX) {
                    $usedQty = min($row['qty'], $covered);
                    $remainingCoverage[$componentId]['covered_qty'] -= $usedQty;
                    $row['qty'] -= $usedQty;
                    $row['prl_crossed_out'] = $row['qty'] === 0;
                }

                return $row;
            }
        );
        $ordersParts = $ordersParts
            ->concat($selectedGroupRows)
            ->values();

        // KIT parts have already been purchased. Consume that supply before the
        // order PRL is printed, then append the bushing order to the same form.
        $ordersParts = $this->removeKitSupplyFromPrlRows($current_wo, $ordersParts);
        $ordersParts = $ordersParts
            ->concat($this->removeTdrDuplicatesFromBushingRows($this->buildBushingPrlRows($current_wo, $groupCoverage), $ordersParts))
            ->reject(fn ($row): bool => (bool) data_get($row, 'prl_crossed_out', false))
            ->values();

        // Pass all rows to the shared client-side paginator. It measures the
        // final print-width DOM and fills each Letter page by actual height.

        return $ordersParts;
    }

    public function bushingPrlForm(Request $request, $id)
    {
        return $this->prlForm($request, $id);
    }

    private function removeTdrDuplicatesFromBushingRows($bushingRows, $orderRows)
    {
        // TDR (including Manufacture) is already an explicit order. Match the
        // installation/component, not just P/N: the same P/N can occur elsewhere.
        $ordered = collect($orderRows)
            ->filter(fn ($row): bool => $row instanceof Tdr && ! $row->order_component_assembly_id)
            ->groupBy(fn (Tdr $row): int => (int) ($row->order_component_id ?: $row->component_id))
            ->map(fn ($rows): int => $rows->sum(fn (Tdr $row): int => max(1, (int) $row->qty)));

        return $bushingRows->map(function (array $row) use ($ordered): ?array {
            $changed = false;
            $options = collect($row['prl_part_numbers'])->map(function (array $option) use ($ordered, &$changed): ?array {
                $orderedQty = $ordered->get((int) $option['component_id'], 0);
                if ($orderedQty === 0) {
                    return $option;
                }
                $changed = true;
                // An unselected catalogue alternative is not another demand.
                if ($option['qty'] === null || $option['crossed_out'] || $option['qty'] <= $orderedQty) {
                    return null;
                }
                $option['qty'] -= $orderedQty;

                return $option;
            })->filter()->values();
            if (! $changed) {
                return $row;
            }
            if ($options->isEmpty()) {
                return null;
            }
            $row['prl_part_numbers'] = $options->all();
            $row['prl_crossed_out'] = $options->every(fn (array $option): bool => $option['crossed_out']);
            $remaining = $options->reject(fn (array $option): bool => $option['crossed_out']);
            if ($remaining->isNotEmpty()) {
                $row['qty'] = $remaining->sum('qty');
            }
            $representative = $remaining->first() ?? $options->first();
            $row['component']['id'] = $representative['component_id'];
            $row['component']['part_number'] = $representative['part_number'];

            return $row;
        })->filter()->values();
    }

    public function bushPrlForm(Request $request, $id)
    {
        return $this->prlForm($request, $id);
    }

    public function kitForm(Request $request, $id)
    {
        $current_wo = Workorder::findOrFail($id);
        if (! $current_wo->isOverhaul()) {
            return redirect()->route('tdrs.prlForm', ['id' => $current_wo->id]);
        }
        $rows = $this->kitPrintSections($current_wo, $this->kitRows($current_wo, includeExtraBushings: true));
        return $this->renderPrlForm($current_wo, $rows, 'PARTS REPLACEMENT LIST', false, 'kit', true);
    }

    private function kitPrintSections(Workorder $workorder, $rows)
    {
        $manualNumber = trim((string) $workorder->unit?->manual?->number);
        if (! in_array($manualNumber, config('kit_print.separate_bushings_manuals', []), true)) {
            return $rows;
        }

        // Presentation only: supply, receipts, variant selection and quantities stay intact.
        $sections = collect($rows)->groupBy(function (array $row): string {
            if (! empty($row['kit_extra_bushing']) || ! empty($row['kit_extra_part'])) {
                return 'extra';
            }
            return isset($row['prl_bushing_group']) ? 'bushings' : 'kit';
        });

        return collect(['kit', 'bushings', 'extra'])->flatMap(function (string $section) use ($sections) {
            return $this->sortKitPrlRows($sections->get($section, collect()))
                ->map(function (array $row) use ($section): array {
                    $row['kit_print_section'] = $section;
                    return $row;
                });
        })->values();
    }

    public function kitRows(Workorder $workorder, bool $includeExtraBushings = false, bool $forStdExclusions = false)
    {
        $crossouts = WorkorderKitPrlCrossout::where('workorder_id', $workorder->id)->where('form_type', 'kit')
            ->pluck('component_id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
        return $this->buildKitPrlRows($workorder, $crossouts, $includeExtraBushings, $forStdExclusions);
    }

    public function prlReview(Request $request, Workorder $workorder)
    {
        abort_unless($workorder->usesStdReview() && $request->user()?->can('workorders.view', $workorder), 403);

        return $this->renderPrlForm(
            $workorder,
            $this->prlReviewRows($workorder),
            showPrintMarkQr: false,
            printSettingsProfile: 'kit',
            kitInteractive: $workorder->canEditStdReview($request->user()),
            prlReview: true,
        );
    }

    public function updateReviewBulletin(Request $request, Workorder $workorder, Tdr $tdr)
    {
        abort_unless($workorder->canEditStdReview($request->user()) && (int) $tdr->workorder_id === (int) $workorder->id, 403);
        abort_unless($this->prlRows($workorder)->contains(fn ($row): bool => $row instanceof Tdr && $row->id === $tdr->id), 422);
        $validated = $request->validate(['manual_service_bulletin_id' => ['nullable', 'integer',
            \Illuminate\Validation\Rule::exists('manual_service_bulletins', 'id')
                ->whereIn('manual_id', $workorder->usedManualIds())->whereNull('deleted_at'),
        ]]);
        $tdr->update(['manual_service_bulletin_id' => $validated['manual_service_bulletin_id'] ?? null]);

        return back();
    }

    public function prlReviewCandidates(Workorder $workorder): \Illuminate\Support\Collection
    {
        $components = $this->filterKitComponentsForUnit(Component::whereIn('manual_id', $workorder->usedManualIds())
            ->where(fn ($query) => $query->where('kit', true)->orWhere(fn ($query) => $query->bushingCandidates()))
            ->with('manual:id,number')->get(), $workorder);
        $families = BushingPrlGrouping::groups(BushingPrlGrouping::candidates($components), $this->partsGrouping);
        $bushings = $families->filter(fn ($family): bool => $family->contains('kit', true))->flatten(1);

        return $components->where('kit', true)->concat($bushings)->unique('id')->values();
    }

    private function orderBelongsToPrlReview($row, \Illuminate\Support\Collection $positions): bool
    {
        if ($row instanceof Tdr) {
            return $positions->has((int) $row->component_id) || $positions->has((int) $row->order_component_id);
        }
        $active = collect($row['prl_part_numbers'] ?? [])->reject(fn (array $option): bool => ! empty($option['crossed_out']));
        if ($active->isNotEmpty()) {
            return $active->every(fn (array $option): bool => $positions->has((int) $option['component_id']));
        }

        return $positions->has((int) data_get($row, 'component.id'));
    }

    public function prlReviewRows(Workorder $workorder): \Illuminate\Support\Collection
    {
        $positions = $this->prlReviewCandidates($workorder)->keyBy('id');
        $orders = $this->prlRows($workorder)->filter(fn ($row): bool => $this->orderBelongsToPrlReview($row, $positions));
        $orderedIds = $orders->flatMap(fn ($row) => $row instanceof Tdr
            ? [$row->component_id, $row->order_component_id]
            : array_merge([data_get($row, 'component.id')], collect($row['prl_part_numbers'] ?? [])->reject('crossed_out')->pluck('component_id')->all()))
            ->filter()->map(fn ($id): int => (int) $id)->flip();
        $manualCrossouts = WorkorderKitPrlCrossout::where('workorder_id', $workorder->id)->where('form_type', 'rpr')
            ->pluck('component_id')->mapWithKeys(fn ($id): array => [(int) $id => true])->all();
        $candidates = $this->buildKitPrlRowsForComponents($positions->reject(fn ($part) => $orderedIds->has($part->id)), '',
            $this->partGroupCrossedOutIdentities($workorder, forKit: true), $manualCrossouts);

        $actual = $orders->map(function ($order) use ($positions, $manualCrossouts): array {
            if ($order instanceof Tdr) {
                $part = $order->orderComponent ?? $order->component;
                $row = $this->makePrlArrayRow($part, max(1, (int) $order->qty));
                $assembly = $order->orderComponentAssembly;
                $row['component']['ipl_num'] = $assembly?->assy_ipl_num ?: $part->ipl_num;
                $row['component']['part_number'] = $assembly?->assy_part_number ?: $part->part_number;
                $row['codes']['code'] = (string) ($order->codes?->code ?? '');
                $row['po_num'] = $order->po_num;
                $row['receipt_key'] = 'review:tdr:'.$order->id;
                $row['review_tdr_id'] = $order->id;
                $row['notes'] = collect([$order->group_crossout_reason, $order->notes])
                    ->filter()->unique()->implode('; ');
                $reviewPositionId = $positions->has((int) $order->component_id) ? (int) $order->component_id : $part->id;
                $row['kit_component_options'] = [[
                    'component_id' => $reviewPositionId, 'ipl_num' => $row['component']['ipl_num'],
                    'part_number' => $row['component']['part_number'],
                    'qty' => (int) $order->qty,
                ]];
            } else {
                $row = $order;
                $row['kit_component_options'] ??= $row['prl_part_numbers'] ?? [[
                    'component_id' => $row['component']['id'], 'ipl_num' => $row['component']['ipl_num'],
                    'part_number' => $row['component']['part_number'],
                ]];
                unset($row['prl_part_numbers']);
            }
            $row['kit_component_options'] = array_map(function (array $option) use ($manualCrossouts): array {
                if (isset($manualCrossouts[$option['component_id']])) {
                    $option['manual_crossed_out'] = true;
                    $option['crossed_out'] = true;
                }

                return $option;
            }, $row['kit_component_options']);
            $row['prl_crossed_out'] = collect($row['kit_component_options'])->every(fn ($option) => ! empty($option['crossed_out']));

            return $row;
        });

        return $this->sortKitPrlRows($candidates->concat($actual));
    }

    private function renderPrlForm(
        Workorder $current_wo,
        $ordersParts,
        string $formTitle = 'PARTS REPLACEMENT LIST',
        bool $showPrintMarkQr = true,
        string $printSettingsProfile = 'prl',
        bool $kitInteractive = false,
        bool $prlReview = false,
    )
    {
        $manual_id = $current_wo->unit->manual_id;
        $components = $this->filterComponentsForUnit(
            Component::where('manual_id', $manual_id)->get(),
            $current_wo
        );
        $builders = Builder::all();
        $codes = Code::all();
        $necessaries = Necessary::all();
        $manuals = Manual::where('id', $manual_id)
            ->with('builder')
            ->get();
        $ordersParts = app(\App\Services\WorkorderPartsList::class)->forPrint($current_wo, collect($ordersParts)->values());
        $uniqueManuals = $ordersParts->map(function ($tdr) {
            return is_array($tdr) ? ($tdr['manual'] ?? null) : ($tdr->manual ?? null);
        })->filter(function ($manual) {
            return $manual !== null && $manual !== '';
        })->unique()->values()->toArray();
        $hasMultipleManuals = count($uniqueManuals) > 1;
        return view('admin.tdrs.prlForm', compact(
            'current_wo',
            'components',
            'manuals',
            'builders',
            'codes',
            'necessaries',
            'ordersParts',
            'uniqueManuals',
            'hasMultipleManuals',
            'formTitle',
            'showPrintMarkQr',
            'printSettingsProfile',
            'kitInteractive', 'prlReview'
        ));
    }

    public function countBushingPrlRows(Workorder $workorder): int
    {
        if ($workorder->isOverhaul() && $workorder->scope_type !== Unit::SCOPE_COMPONENT) {
            return 0;
        }

        $necessary = Necessary::where('name', 'Order New')->first();
        $orders = $necessary
            ? Tdr::query()->prlParts($workorder->id, $necessary->id, Code::missing()?->id)
                ->withActivePrlComponent()
                ->with(['component', 'orderComponent', 'orderComponentAssembly'])->get()
            : collect();

        return $this->removeTdrDuplicatesFromBushingRows(
            $this->buildBushingPrlRows($workorder),
            $this->removeKitSupplyFromPrlRows($workorder, $orders)
        )->count();
    }

    private function buildBushingPrlRows(Workorder $workorder, ?array $groupCoverage = null)
    {
        $manualId = (int) ($workorder->unit->manual_id ?? 0);
        $selectedByComponent = $this->selectedBushingComponents($workorder);

        // Explicit bushing orders use the same reachable ASSY members as the
        // picker. Do not expand the automatic KIT or the effective Work Scope.
        $iplRules = app(ManualIplBranchRuleResolver::class);
        $bushingComponents = app(WorkorderPartScopeResolver::class)->filterTdrComponents(
            Component::query()
                ->where('manual_id', $manualId)
                ->bushingCandidates()
                ->with('manual:id,number')
                ->get(),
            $workorder
        )->filter(fn (Component $component): bool =>
            $iplRules->allowsComponentForUnit(
                $workorder->unit, (string) $component->ipl_num, (int) $component->manual_id
            )
        )->values();
        if (! $workorder->isOverhaul()) {
            // A repair PRL lists only ordered bushings, without struck-out alternatives.
            $bushingComponents = $bushingComponents->filter(
                fn (Component $component): bool => $selectedByComponent->has($component->id)
            )->values();
        }
        $partGroupCrossouts = $this->partGroupCrossedOutIdentities($workorder, coverage: $groupCoverage);
        $kitBushingCrossouts = $this->kitBushingCrossedOutIdentities($workorder, $manualId);
        $componentCoverage = $partGroupCrossouts['component_ids'] ?? [];
        foreach ($kitBushingCrossouts['component_ids'] ?? [] as $componentId => $qty) {
            $groupQty = $componentCoverage[$componentId] ?? 0;
            $componentCoverage[$componentId] = $groupQty === true ? true : max((int) $groupQty, $qty);
        }

        return $this->buildBushingPrlRowsForComponents(
            $bushingComponents,
            $selectedByComponent,
            '',
            [
                // Deduct KIT supply before printing any extra bushing quantity.
                'component_ids' => $componentCoverage,
                'part_numbers' => ($kitBushingCrossouts['part_numbers'] ?? [])
                    + ($partGroupCrossouts['part_numbers'] ?? []),
                'reasons' => ($kitBushingCrossouts['reasons'] ?? [])
                    + ($partGroupCrossouts['reasons'] ?? []),
            ],
            [],
            $kitBushingCrossouts
        );
    }

    /**
     * Bushing rows are generated from the primary manual only. Mirror that
     * scope when deciding how much of a selected bushing is supplied by KIT.
     */
    private function kitBushingCrossedOutIdentities(Workorder $workorder, int $manualId): array
    {
        if (! $workorder->isOverhaul() || $manualId <= 0 || $workorder->scope_type === Unit::SCOPE_COMPONENT) {
            return [
                'component_ids' => [],
                'part_numbers' => [],
                'reasons' => [],
            ];
        }

        $kitBushings = $this->filterKitComponentsForUnit(
            Component::query()
                ->where('manual_id', $manualId)
                ->bushingCandidates()
                ->get(),
            $workorder
        );
        $selected = $this->selectedBushingComponents($workorder);
        $componentIds = [];
        $capacityOptions = BushingPrlGrouping::capacityOptions($kitBushings);
        foreach (BushingPrlGrouping::groups($kitBushings, $this->partsGrouping) as $family) {
            if (! $family->contains(fn (Component $part): bool => (bool) $part->kit)) {
                continue;
            }
            $capacity = BushingPrlGrouping::capacity($family, $capacityOptions);
            $allocation = BushingPrlGrouping::kitAllocation($family, $selected, $capacity);
            foreach ($family as $part) {
                // Unselected alternatives also disappear from the extra PRL.
                $componentIds[(int) $part->id] = $allocation[(int) $part->id]
                    ?? $capacity;
            }
        }

        return [
            'component_ids' => $componentIds,
            // Identical P/Ns at different installation positions do not share KIT supply.
            'part_numbers' => [],
            'reasons' => collect($componentIds)->filter(fn (int $qty): bool => $qty > 0)
                ->mapWithKeys(fn (int $qty, int $componentId): array => [$componentId => 'Included in KIT'])
                ->all(),
        ];
    }

    private function selectedBushingComponents(Workorder $workorder, bool $includeDoNotOrder = false)
    {
        return WoBushingLine::query()
            ->where(function ($query) use ($workorder): void {
                $query->where('workorder_id', $workorder->id)
                    ->orWhereHas('woBushing', fn ($woBushing) => $woBushing->where('workorder_id', $workorder->id));
            })
            ->with('codes')
            ->whereHas('component')
            ->when(!$includeDoNotOrder, fn ($query) => $query->where('do_not_order', false))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->groupBy('component_id')
            ->map(function ($lines): array {
                return [
                    'codes_id' => $lines->first()->codes_id,
                    'code' => $lines->first()->codes?->code ?? '',
                    'qty' => $lines->sum(fn (WoBushingLine $line): int => max(1, (int) ($line->qty ?? 1))),
                ];
            });
    }

    private function buildBushingPrlRowsForComponents(
        $bushingComponents,
        $selectedByComponent,
        string $code,
        array $additionalCrossedOutIdentities = [],
        array $manualCrossedOutComponentIds = [],
        array $omittedKitSupply = [],
        ?string $kitUnitEff = null
    ) {
        $additionalCrossedOutComponentIds = $additionalCrossedOutIdentities['component_ids'] ?? [];
        $additionalCrossedOutReasons = $additionalCrossedOutIdentities['reasons'] ?? [];

        $bushingGroupKeys = ($this->partsGrouping ?? app(\App\Services\PartVariantGrouping::class))->explicitKeys($bushingComponents->pluck('manual_id')->all(), 'bushing');
        $capacityOptions = BushingPrlGrouping::capacityOptions($bushingComponents);
        return $bushingComponents
            ->sort(function (Component $left, Component $right): int {
                $manualCompare = strnatcasecmp(
                    (string) ($left->manual->number ?? ''),
                    (string) ($right->manual->number ?? '')
                );
                if ($manualCompare !== 0) {
                    return $manualCompare;
                }

                $iplCompare = StdProcess::compareIplValues(
                    (string) ($left->ipl_num ?? ''),
                    (string) ($right->ipl_num ?? '')
                );
                if ($iplCompare !== 0) {
                    return $iplCompare;
                }

                return strnatcasecmp(
                    (string) ($left->part_number ?? ''),
                    (string) ($right->part_number ?? '')
                );
            })
            ->groupBy(fn (Component $component): string => BushingPrlGrouping::groupKeyForComponent($component, $bushingGroupKeys))
            ->flatMap(function ($group) use ($selectedByComponent, $code) {
                if ($code === 'KIT') return [$group];
                $selected = $group->filter(fn ($part) => $selectedByComponent->has($part->id));
                $byCode = $selected->groupBy(fn ($part) => $selectedByComponent->get($part->id)['codes_id'] ?? 'none');
                if ($byCode->count() <= 1) return [$group];
                $alternatives = $group->reject(fn ($part) => $selectedByComponent->has($part->id));
                return $byCode->values()->map(fn ($parts, $index) => $index === 0 ? $parts->concat($alternatives) : $parts)->all();
            })
            ->map(function ($group) use ($selectedByComponent, $code, $additionalCrossedOutComponentIds, $additionalCrossedOutReasons, $manualCrossedOutComponentIds, $omittedKitSupply, $bushingGroupKeys, $kitUnitEff, $capacityOptions): ?array {
                $components = $group->values();
                $applicable = $kitUnitEff === null ? $components : $components
                    ->filter(fn ($c) => StdProcess::stdRowEffMatchesUnit($c->eff_code, $kitUnitEff))->values();
                $initial = $components->first(function (Component $component): bool {
                    return trim((string) ($component->ipl_num ?? '')) === trim((string) ($component->bush_ipl_num ?? ''));
                }) ?? $components->first();
                $selectedComponents = $applicable
                    ->filter(fn (Component $component): bool => $selectedByComponent->has($component->id))
                    ->values();
                $displayComponent = $selectedComponents->first() ?? $initial;
                $qty = $code === 'KIT' ? BushingPrlGrouping::capacity($applicable->isNotEmpty() ? $applicable : $components, $capacityOptions) : ($selectedComponents->isNotEmpty()
                    ? $selectedComponents->sum(function (Component $component) use ($selectedByComponent): int {
                        return max(1, (int) ($selectedByComponent->get($component->id)['qty'] ?? 1));
                    })
                    : BushingPrlGrouping::capacity($components, $capacityOptions));
                $kitChoicesPending = $code === 'KIT' && $selectedComponents->isEmpty();
                $kitAllocation = $code === 'KIT' ? BushingPrlGrouping::kitAllocation($applicable, $selectedByComponent, BushingPrlGrouping::capacity($applicable, $capacityOptions)) : [];
                $bushIpl = trim((string) ($initial->bush_ipl_num ?? ''));
                $row = $this->makePrlArrayRow($displayComponent, $qty);
                $row['receipt_key'] = strtolower($code === 'KIT' ? 'kit-bush:' : 'prl-bush:').hash('sha256', BushingPrlGrouping::groupKeyForComponent($initial, $bushingGroupKeys).'|'.($code === 'KIT' ? 'KIT' : ($selectedByComponent->get($displayComponent->id)['codes_id'] ?? 'none')));
                $row['component']['ipl_num'] = $bushIpl !== ''
                    ? $bushIpl
                    : (string) ($initial->ipl_num ?? '');
                $row['sort_ipl_num'] = $row['component']['ipl_num'];
                $row['codes'] = ['code' => $code !== '' ? $code
                    : ($selectedByComponent->get($displayComponent->id)['code'] ?? '')];
                if ($code === 'KIT') {
                    $row['bushing_kit_capacity'] = $qty;
                }
                $row['prl_bushing_group'] = $bushIpl !== ''
                    ? $bushIpl
                    : 'component-' . (int) $initial->id;
                $row['prl_part_numbers'] = $components
                    ->groupBy(function (Component $component) use ($kitUnitEff): string {
                        $partNumber = strtoupper(trim((string) ($component->part_number ?? '')));
                        $key = $partNumber !== ''
                            ? 'part-number|' . $partNumber
                            : 'component|' . (int) $component->id;
                        // Keep an inapplicable side visible even when its P/N matches an active option.
                        return $kitUnitEff !== null && ! StdProcess::stdRowEffMatchesUnit($component->eff_code, $kitUnitEff)
                            ? $key.'|excluded-eff|'.strtoupper((string) $component->eff_code) : $key;
                    })
                    ->map(function ($partNumberComponents) use ($selectedByComponent, $code, $qty, $kitChoicesPending, $kitAllocation, $additionalCrossedOutComponentIds, $additionalCrossedOutReasons, $manualCrossedOutComponentIds, $omittedKitSupply): ?array {
                        $component = $partNumberComponents->first();
                        $selectedPartNumberComponents = $partNumberComponents
                            ->filter(fn (Component $candidate): bool => $selectedByComponent->has($candidate->id))
                            ->values();
                        $selectedComponent = $selectedPartNumberComponents->first();
                        $displayComponent = $selectedComponent ?? $component;
                        $optionQty = $selectedPartNumberComponents->isNotEmpty()
                            ? $selectedPartNumberComponents->sum(function (Component $candidate) use ($selectedByComponent): int {
                                return max(1, (int) ($selectedByComponent->get($candidate->id)['qty'] ?? 1));
                            })
                            : null;
                        if ($code === 'KIT' && $optionQty !== null) {
                            $optionQty = $selectedPartNumberComponents->sum(fn (Component $candidate): int => $kitAllocation[(int) $candidate->id] ?? 0);
                        }
                        $kitQty = $partNumberComponents->filter(fn (Component $candidate): bool => $optionQty === null || $selectedByComponent->has($candidate->id))->sum(fn (Component $candidate): int => max(
                            (int) ($omittedKitSupply['component_ids'][(int) $candidate->id] ?? 0),
                            (int) ($omittedKitSupply['part_numbers'][$this->normalizePrlPartNumber($candidate->part_number)] ?? 0)
                        ));
                        if ($kitQty > 0 && ($optionQty === null || $kitQty >= $optionQty)) {
                            return null;
                        }

                        $coveredQty = $partNumberComponents->filter(fn (Component $candidate): bool => $optionQty === null || $selectedByComponent->has($candidate->id))->max(function (Component $candidate) use ($additionalCrossedOutComponentIds): int {
                            // Bushing selections and assembly coverage belong to an IPL
                            // position. The same P/N at another position is independent.
                            $componentCoverage = $additionalCrossedOutComponentIds[(int) $candidate->id] ?? null;

                            return $componentCoverage === true ? PHP_INT_MAX : (int) ($componentCoverage ?? 0);
                        });
                        $coveredQty = max($coveredQty, $kitQty);
                        $remainingQty = $optionQty === null
                            ? null
                            : max(0, (int) $optionQty - (int) $coveredQty);
                        $additionallyCrossedOut = ($optionQty !== null && $remainingQty === 0 && $coveredQty > 0)
                            || ($kitChoicesPending && $coveredQty >= $qty);
                        $controllerCrossedOut = (! $kitChoicesPending && $selectedComponent === null) || $additionallyCrossedOut
                            || ($code === 'KIT' && $optionQty === 0);
                        $manualCrossedOut = isset($manualCrossedOutComponentIds[(int) $displayComponent->id]);
                        $includedInKit = $partNumberComponents->contains(
                            fn (Component $candidate): bool => ($additionalCrossedOutReasons[(int) $candidate->id] ?? null) === 'Included in KIT'
                        );

                        return [
                            'component_id' => (int) $displayComponent->id,
                            'part_number' => (string) ($component->part_number ?? ''),
                            'controller_crossed_out' => $controllerCrossedOut,
                            'manual_crossed_out' => $manualCrossedOut,
                            'crossed_out' => $controllerCrossedOut || $manualCrossedOut,
                            // Only the quantity still needed is ordered in PRL.
                            'qty' => $remainingQty !== null && $remainingQty > 0 ? $remainingQty : $optionQty,
                            'included_in_kit' => $includedInKit,
                            'crossout_reason' => $partNumberComponents
                                ->map(fn (Component $candidate) => $additionalCrossedOutReasons[(int) $candidate->id] ?? null)
                                ->filter()
                                ->first(),
                        ];
                    })
                    ->filter()
                    ->values()
                    ->all();
                $row['prl_crossed_out'] = collect($row['prl_part_numbers'])
                    ->every(fn (array $option): bool => ! empty($option['crossed_out']));
                // PRL contains only rows with something left to order. Keep
                // crossed alternatives inside active rows, and preserve KIT.
                if ($code !== 'KIT' && $row['prl_crossed_out']) {
                    return null;
                }
                $row['bushing_kit_note'] = collect($row['prl_part_numbers'])
                    ->contains(fn (array $option): bool => ! empty($option['crossed_out']) && ! empty($option['included_in_kit']));

                return $row;
            })
            ->filter()
            ->values();
    }

    private function buildKitPrlRows(
        Workorder $workorder,
        array $manualCrossedOutComponentIds = [],
        bool $includeExtraBushings = false,
        bool $forStdExclusions = false
    )
    {
        // A detached received part does not inherit the complete unit's overhaul KIT.
        if (! $workorder->isOverhaul() || $workorder->scope_type === Unit::SCOPE_COMPONENT) {
            return collect();
        }

        $manualIds = $workorder->usedManualIds();
        $kitComponents = $this->filterKitComponentsForUnit(
            Component::query()
                ->whereIn('manual_id', $manualIds)
                ->where('kit', true)
                ->with('manual:id,number')
                ->get(),
            $workorder, $includeExtraBushings
        );
        $allBushings = $this->filterKitComponentsForUnit(
            Component::whereIn('manual_id', $manualIds)->bushingCandidates()->with('manual:id,number')->get(),
            $workorder, $includeExtraBushings
        );
        $bushingFamilies = BushingPrlGrouping::groups($allBushings, $this->partsGrouping);
        $kitBushingComponents = $bushingFamilies
            ->filter(fn ($family): bool => $family->contains(fn (Component $part): bool => (bool) $part->kit))
            ->flatten(1)->values();
        $regularKitComponents = $kitComponents
            ->whereNotIn('id', $allBushings->pluck('id'))
            ->values();
        $coverage = $this->coverageResolver()->coverageForKit($workorder, forStdExclusions: $forStdExclusions);
        $partGroupCrossouts = $this->partGroupCrossedOutIdentities($workorder, forKit: true, coverage: $coverage);

        $regularRows = $this->buildKitPrlRowsForComponents(
            $regularKitComponents,
            'KIT',
            $partGroupCrossouts,
            $manualCrossedOutComponentIds
        );
        $bushingRows = $this->buildBushingPrlRowsForComponents(
            $kitBushingComponents,
            $this->selectedBushingComponents($workorder),
            'KIT',
            $partGroupCrossouts,
            $manualCrossedOutComponentIds,
            kitUnitEff: (string) ($workorder->unit->eff_code ?? '')
        );

        $rows = $this->sortKitPrlRows($regularRows->concat($bushingRows));
        if (! $includeExtraBushings) {
            return $this->applySharedBushingSelection($workorder, $rows, $forStdExclusions);
        }

        // Extra bushings are printed for review, but are not KIT supply in the
        // parts/receipts list. Reuse KIT crossouts, including pending choices.
        $extraBushings = $bushingFamilies
            ->reject(fn ($family): bool => $family->contains(fn (Component $part): bool => (bool) $part->kit))
            ->flatten(1)->values();
        $extraBushingCodes = $this->selectedBushingComponents($workorder, includeDoNotOrder: true);
        $extraRows = $this->buildBushingPrlRowsForComponents(
            $extraBushings,
            $this->selectedBushingComponents($workorder),
            'KIT',
            $partGroupCrossouts,
            $manualCrossedOutComponentIds,
            kitUnitEff: (string) ($workorder->unit->eff_code ?? '')
        )->map(function (array $row) use ($extraBushingCodes): array {
            $row['kit_extra_bushing'] = true;
            $selectedCodes = collect($row['prl_part_numbers'])
                ->map(fn ($option) => $extraBushingCodes->get($option['component_id'])['code'] ?? '')
                ->filter()->unique()->values();
            $row['codes'] = ['code' => $selectedCodes->first() ?: 'K'];
            // Keep one family/quantity row; align different codes with their P/Ns.
            if ($selectedCodes->count() > 1) {
                $row['bushing_option_codes'] = array_map(fn ($option) => [
                    'component_id' => $option['component_id'],
                    'code' => $extraBushingCodes->get($option['component_id'])['code'] ?? '',
                ], $row['prl_part_numbers']);
            }
            $row['receipt_key'] = 'extra-'.$row['receipt_key'];
            return $row;
        });

        $extraComponents = $this->filterKitComponentsForUnit(
            Component::whereIn('manual_id', $manualIds)->where('kit_e', true)
                ->whereNotIn('id', $allBushings->pluck('id'))
                ->with('manual:id,number')->get(),
            $workorder, $includeExtraBushings
        );
        $extraPartRows = $this->buildKitPrlRowsForComponents(
            $extraComponents, 'K', $partGroupCrossouts, $manualCrossedOutComponentIds
        )->map(function (array $row): array {
            $row['kit_extra_part'] = true;
            $row['receipt_key'] = 'extra-'.$row['receipt_key'];
            return $row;
        });
        // Preserve the section order: KIT, non-KIT bushings, then Kit_E parts.
        // Explicit Kit_E parts take priority over IPL; unmarked extra bushings
        // remain review candidates rather than automatic KIT supply.
        $rows = $rows->concat($this->sortKitPrlRows($extraRows))->concat($extraPartRows)->values();
        $rows = $this->applySharedBushingSelection($workorder, $rows);
        $extraIds = $extraComponents->pluck('id')->merge($allBushings->where('kit_e', true)->pluck('id'))->flip();
        $extraTdrs = Tdr::where('workorder_id', $workorder->id)->with('codes')->orderBy('id')
            ->get(['component_id', 'order_component_id', 'codes_id']);
        $tdrCodes = [];
        foreach ($extraTdrs as $tdr) {
            foreach (array_filter([$tdr->component_id, $tdr->order_component_id]) as $id) {
                $tdrCodes[(int) $id] = (string) ($tdr->codes?->code ?? '');
            }
        }
        $tdrIds = $extraTdrs
            ->flatMap(fn ($tdr) => [$tdr->component_id, $tdr->order_component_id])
            ->filter()->flip();
        $rows = $rows->map(function (array $row) use ($extraIds, $tdrIds, $tdrCodes): array {
            if (empty($row['kit_extra_part']) && empty($row['kit_extra_bushing'])) return $row;
            $key = isset($row['kit_component_options']) ? 'kit_component_options' : 'prl_part_numbers';
            foreach ($row[$key] as &$option) {
                $id = (int) $option['component_id'];
                if ($extraIds->has($id) && !$tdrIds->has($id)) {
                    $option['controller_crossed_out'] = true;
                    $option['crossed_out'] = true;
                    $option['crossout_reason'] = collect([
                        $option['crossout_reason'] ?? null,
                        'Kit_E part is not listed in TDR',
                    ])->filter()->unique()->implode('; ');
                }
            }
            unset($option);
            $row['prl_crossed_out'] = collect($row[$key])->every(fn ($option) => $option['crossed_out']);
            if (!empty($row['kit_extra_part'])) {
                $row['bushing_option_codes'] = collect($row[$key])->map(fn ($option) => [
                    'component_id' => $option['component_id'],
                    'code' => $tdrCodes[(int) $option['component_id']] ?? '',
                ])->all();
                $row['codes'] = ['code' => collect($row['bushing_option_codes'])->pluck('code')->filter()->unique()->implode('/')];
            }
            return $row;
        });
        return $this->applyKitEffectivityCrossouts(
            $workorder, $rows, $kitComponents->concat($allBushings)->concat($extraComponents)
        );
    }

    private function applyKitEffectivityCrossouts(Workorder $workorder, $rows, $components)
    {
        $components = $components->keyBy('id');
        $unitEff = (string) ($workorder->unit->eff_code ?? '');
        $capacityOptions = BushingPrlGrouping::capacityOptions($components);
        return $rows->map(function (array $row) use ($components, $unitEff, $capacityOptions): array {
            $key = isset($row['kit_component_options']) ? 'kit_component_options' : 'prl_part_numbers';
            $excluded = false;
            foreach ($row[$key] as &$option) {
                $component = $components->get($option['component_id']);
                if (! $component || StdProcess::stdRowEffMatchesUnit($component->eff_code, $unitEff)) continue;
                $excluded = true;
                $label = match (strtoupper(trim((string) $component->eff_code))) {
                    'L', 'LH' => 'Left',
                    'R', 'RH' => 'Right',
                    default => 'EFF '.$component->eff_code,
                };
                $option['effectivity_label'] = $label;
                $option['controller_crossed_out'] = true;
                $option['crossed_out'] = true;
                $option['bushing_selection'] = false;
                $option['crossout_reason'] = $label.' part — not applicable to '.$unitEff.' unit';
            }
            unset($option);
            if ($excluded) {
                $applicable = collect($row[$key])->map(fn ($o) => $components->get($o['component_id']))
                    ->filter(fn ($c) => $c && StdProcess::stdRowEffMatchesUnit($c->eff_code, $unitEff))->values();
                if ($applicable->isNotEmpty()) {
                    $row['qty'] = $key === 'prl_part_numbers'
                        ? BushingPrlGrouping::capacity($applicable, $capacityOptions)
                        : $applicable->max(fn ($c) => max(1, (int) $c->units_assy));
                    if (isset($row['bushing_kit_capacity'])) $row['bushing_kit_capacity'] = $row['qty'];
                }
                $row['prl_crossed_out'] = collect($row[$key])->every(fn ($o) => $o['crossed_out']);
            }
            return $row;
        });
    }

    private function applySharedBushingSelection(Workorder $workorder, $rows, bool $forStdExclusions = false)
    {
        $selection = app(\App\Services\WorkorderBushingSelection::class)->snapshot(
            $workorder, $this->partsCoverageResolver, $this->partsGrouping, $forStdExclusions
        );
        $selectionOptions = collect($selection['groups'])->flatMap(fn ($group) => $group['options'])->keyBy('id');
        return $rows->map(function ($row) use ($selectionOptions) {
            if (!isset($row['prl_bushing_group'])) return $row;
            foreach ($row['prl_part_numbers'] as &$option) {
                $state = $selectionOptions->get($option['component_id']);
                if (!$state) continue;
                $option['bushing_selection'] = true;
                $option['crossed_out'] = $state['crossed_out'];
                $option['controller_crossed_out'] = $state['locked'];
                $option['manual_crossed_out'] = !$state['locked'] && $state['crossed_out'];
                $option['crossout_reason'] = $state['reason'];
            }
            unset($option);
            $row['prl_crossed_out'] = collect($row['prl_part_numbers'])->every(fn ($option) => $option['crossed_out']);
            return $row;
        });
    }

    private function buildKitPrlRowsForComponents(
        $components,
        string $code,
        array $crossedOutIdentities = [],
        array $manualCrossedOutComponentIds = []
    )
    {
        $crossedOutComponentIds = $crossedOutIdentities['component_ids'] ?? [];
        $crossedOutReasons = $crossedOutIdentities['reasons'] ?? [];

        $groupKeys = ($this->partsGrouping ?? app(\App\Services\PartVariantGrouping::class))->componentKeys($components);
        $rows = $components
            ->groupBy(fn (Component $component): string => KitPrlGrouping::groupKeyForComponent($component, $groupKeys))
            ->map(function ($group, $groupKey) use ($code, $crossedOutComponentIds, $crossedOutReasons, $manualCrossedOutComponentIds) {
                /** @var \Illuminate\Support\Collection<int, Component> $group */
                $sorted = $group->sort(function (Component $left, Component $right): int {
                    $iplCompare = StdProcess::compareIplValues(
                        (string) ($left->ipl_num ?? ''),
                        (string) ($right->ipl_num ?? '')
                    );
                    if ($iplCompare !== 0) {
                        return $iplCompare;
                    }

                    return strnatcasecmp((string) ($left->part_number ?? ''), (string) ($right->part_number ?? ''));
                })->values();
                $representative = $sorted->first();
                // KIT grouped rows are alternatives for the technician, so do not add variant quantities together.
                $qty = $sorted->max(fn (Component $component): int => max(1, (int) ($component->units_assy ?? 1)));

                $row = $this->makePrlArrayRow($representative, max(1, (int) $qty));
                $row['receipt_key'] = 'kit:'.hash('sha256', (string) $groupKey);
                $row['sort_ipl_num'] = (string) ($representative->ipl_num ?? '');
                $row['component']['ipl_num'] = $sorted
                    ->pluck('ipl_num')
                    ->filter()
                    ->unique()
                    ->implode("\n");
                $row['component']['part_number'] = $sorted
                    ->pluck('part_number')
                    ->filter()
                    ->unique()
                    ->implode("\n");
                $row['component']['name'] = $sorted
                    ->pluck('name')
                    ->filter()
                    ->unique()
                    ->implode("\n");
                $row['codes'] = ['code' => $code];
                $row['kit_component_options'] = $sorted
                    ->map(function (Component $component) use ($crossedOutComponentIds, $crossedOutReasons, $manualCrossedOutComponentIds): array {
                        $requiredQty = max(1, (int) ($component->units_assy ?? 1));
                        $controllerCrossedOut = $this->coverageIdentityFullyCovers(
                            $crossedOutComponentIds[(int) $component->id] ?? null,
                            $requiredQty
                        );
                        $manualCrossedOut = isset($manualCrossedOutComponentIds[(int) $component->id]);

                        return [
                            'component_id' => (int) $component->id,
                            'ipl_num' => (string) ($component->ipl_num ?? ''),
                            'part_number' => (string) ($component->part_number ?? ''),
                            'controller_crossed_out' => $controllerCrossedOut,
                            'manual_crossed_out' => $manualCrossedOut,
                            'crossed_out' => $controllerCrossedOut || $manualCrossedOut,
                            'crossout_reason' => $crossedOutReasons[(int) $component->id] ?? null,
                        ];
                    })
                    ->values()
                    ->all();
                $row['prl_crossed_out'] = collect($row['kit_component_options'])
                    ->every(fn (array $option): bool => ! empty($option['crossed_out']));

                return $row;
            })
            ->values();

        return $this->sortKitPrlRows($rows);
    }

    private function sortKitPrlRows($rows)
    {
        return collect($rows)
            ->sort(function (array $left, array $right): int {
                $leftComponent = $left['component'] ?? [];
                $rightComponent = $right['component'] ?? [];

                return StdProcess::compareIplValues(
                    (string) ($left['sort_ipl_num'] ?? $leftComponent['ipl_num'] ?? ''),
                    (string) ($right['sort_ipl_num'] ?? $rightComponent['ipl_num'] ?? '')
                );
            })
            ->values();
    }

    private function removeKitSupplyFromPrlRows(Workorder $workorder, $rows)
    {
        if (! $workorder->isOverhaul() || $workorder->scope_type === Unit::SCOPE_COMPONENT) {
            return collect($rows)->values();
        }

        $kitSupply = $this->filterKitComponentsForUnit(
            Component::query()
                ->whereIn('manual_id', $workorder->usedManualIds())
                ->where(fn ($query) => $query->where('kit', true)->orWhere('kit_e', true))
                ->get(),
            $workorder
        )
            ->groupBy(function (Component $component): string {
                $partNumber = $this->normalizePrlPartNumber($component->part_number);

                return $partNumber !== ''
                    ? 'part-number|' . $partNumber
                    : 'component|' . (int) $component->id;
            })
            ->map(fn ($components): int => $components->sum(
                fn (Component $component): int => max(1, (int) ($component->units_assy ?? 1))
            ))
            ->all();

        return collect($rows)
            ->map(function ($row) use (&$kitSupply) {
                if ($row instanceof Tdr && ! empty($row->prl_crossed_out)) {
                    return $row;
                }
                if (is_array($row) && ! empty($row['prl_crossed_out'])) {
                    return $row;
                }

                $isArray = is_array($row);
                $component = $isArray
                    ? ($row['orderComponent'] ?? $row['component'] ?? null)
                    : ($row->orderComponent ?? $row->component ?? null);
                $assembly = $isArray
                    ? ($row['orderComponentAssembly'] ?? null)
                    : ($row->orderComponentAssembly ?? null);
                $partNumber = $assembly
                    ? (is_array($assembly) ? ($assembly['assy_part_number'] ?? '') : ($assembly->assy_part_number ?? ''))
                    : (is_array($component) ? ($component['part_number'] ?? '') : ($component->part_number ?? ''));
                $normalizedPartNumber = $this->normalizePrlPartNumber($partNumber);
                $componentId = (int) (is_array($component) ? ($component['id'] ?? 0) : ($component->id ?? 0));
                $identity = $normalizedPartNumber !== ''
                    ? 'part-number|' . $normalizedPartNumber
                    : 'component|' . $componentId;
                $availableQty = (int) ($kitSupply[$identity] ?? 0);

                if ($availableQty <= 0) {
                    return $row;
                }

                $requiredQty = max(1, (int) ($isArray ? ($row['qty'] ?? 1) : ($row->qty ?? 1)));
                $coveredQty = min($requiredQty, $availableQty);
                $kitSupply[$identity] = $availableQty - $coveredQty;

                if ($coveredQty >= $requiredQty) {
                    return null;
                }

                if ($isArray) {
                    $row['qty'] = $requiredQty - $coveredQty;
                } else {
                    $row->qty = $requiredQty - $coveredQty;
                }

                return $row;
            })
            ->filter(fn ($row): bool => $row !== null)
            ->values();
    }

    private function normalizePrlPartNumber(?string $partNumber): string
    {
        return (string) preg_replace('/\s+/', '', mb_strtoupper(trim((string) $partNumber)));
    }

    private function partGroupCrossedOutIdentities(Workorder $workorder, bool $forKit = false, ?array $coverage = null): array
    {
        if (! $workorder->isOverhaul() && ! ($forKit && $workorder->usesStdReview())) {
            return ['component_ids' => [], 'part_numbers' => [], 'reasons' => []];
        }
        $coverage ??= $this->coverageResolver()
            ->coverageForWorkorder($workorder, \App\Models\ManualPartGroup::SCOPE_PRL, excludeSelectedHead: $forKit);
        $componentIds = collect($coverage)->mapWithKeys(fn (array $item, $componentId): array => [
            (int) $componentId => (int) $item['covered_qty'],
        ])->all();
        // Group coverage is positional. A matching P/N elsewhere is not covered.
        $partNumbers = $forKit ? [] : Component::query()
            ->whereKey(array_keys($componentIds))
            ->get(['id', 'part_number'])
            ->groupBy(fn (Component $component): string => $this->normalizePrlPartNumber($component->part_number))
            ->reject(fn ($components, string $partNumber): bool => $partNumber === '')
            ->mapWithKeys(function ($components, string $partNumber) use ($componentIds): array {
                $coveredQty = $components->max(fn (Component $component): int => $componentIds[(int) $component->id] ?? 0);

                return [$partNumber => (int) $coveredQty];
            })
            ->all();

        return [
            'component_ids' => $componentIds,
            'part_numbers' => $partNumbers,
            'reasons' => collect($coverage)->mapWithKeys(fn (array $item, $componentId): array => [(int) $componentId => $item['reason']])->all(),
        ];
    }

    private function coverageIdentityFullyCovers(mixed $coverage, int $requiredQty): bool
    {
        if ($coverage === true) {
            return true;
        }

        return is_numeric($coverage) && (int) $coverage >= max(1, $requiredQty);
    }

    private function makePrlArrayRow(Component $component, int $qty): array
    {
        return [
            'manual' => $component->manual->number ?? null,
            'component' => [
                'id' => $component->id,
                'name' => $component->name,
                'part_number' => $component->part_number,
                'ipl_num' => $component->ipl_num,
                'assy_part_number' => $component->assy_part_number,
                'assy_ipl_num' => $component->assy_ipl_num,
            ],
            'qty' => $qty,
            'codes' => ['code' => ''],
            'po_num' => '',
            'notes' => '',
        ];
    }

    public function ndtStd(Request $request, $workorder_id)
    {
        $current_wo = $this->workorderForStdPrint($workorder_id);
        $this->rebuildStdSnapshotForForm($current_wo);
        $manual = $current_wo->unit->manuals;
        $usedManuals = $this->usedManualsForWorkorder($current_wo);

        // Получаем ID process names для NDT
        $processNames = ProcessName::whereIdentityNames([
            'NDT-1',
            'NDT-4',
            'Eddy Current Test',
            'BNI'
        ])->pluck('id', 'identity_name');

        // Извлекаем ID по именам
        $ndt_ids = [
            'ndt1_name_id' => $processNames['NDT-1'] ?? null,
            'ndt4_name_id' => $processNames['NDT-4'] ?? null,
            'ndt6_name_id' => $processNames['Eddy Current Test'] ?? null,
            'ndt5_name_id' => $processNames['BNI'] ?? null
        ];

        // Получаем manual processes
        $manualProcesses = ManualProcess::whereIn('manual_id', $current_wo->usedManualIds())
            ->pluck('processes_id');

        // Получаем NDT processes
        $ndt_processes = Process::whereIn('id', $manualProcesses)
            ->whereIn('process_names_id', $ndt_ids)
            ->get();

        $ndtShowExcluded = $request->boolean('show_excluded');
        $ndt_components = $this->reviewableStdFormComponents($current_wo, StdProcess::STD_NDT, $ndtShowExcluded);
        $ndtSums = $this->calcNdtSumsFromFormComponents($ndt_components);

        // Сортируем NDT компоненты: сначала по manual (если есть), потом по ipl_num
        usort($ndt_components, function($a, $b) {
            // Сначала сравниваем по manual
            $manualA = $a->manual ?? '';
            $manualB = $b->manual ?? '';
            $manualCompare = strnatcasecmp($manualA, $manualB);
            if ($manualCompare !== 0) {
                return $manualCompare;
            }

            // Если manual одинаковые, сравниваем по ipl_num
            $aParts = explode('-', $a->ipl_num ?? '');
            $bParts = explode('-', $b->ipl_num ?? '');

            // Сравниваем первую часть (до -)
            $aFirst = (int)($aParts[0] ?? 0);
            $bFirst = (int)($bParts[0] ?? 0);

            if ($aFirst !== $bFirst) {
                return $aFirst - $bFirst;
            }

            // Если первая часть одинаковая, сравниваем вторую часть (после -)
            $aSecond = (int)($aParts[1] ?? 0);
            $bSecond = (int)($bParts[1] ?? 0);

            return $aSecond - $bSecond;
        });

        $ndt_components = $this->sortStdFormComponents($ndt_components);

        $form_number = 'NDT-STD';

        $ndtFormCfg = config('tdr_forms.ndtFormStd', []);
        $ndtDefaultRows = (int) ($ndtFormCfg['table_rows_default'] ?? 18);
        $ndtRowsPerPage = (int) $request->query('ndt_table_rows', $ndtDefaultRows);
        $ndtRowsPerPage = max(1, min(99, $ndtRowsPerPage));
        $ndt_table_pages = $this->buildStdProcessSheetTablePages($ndt_components, $ndtRowsPerPage, true, true);

        return view('admin.tdrs.ndtFormStd', [
                'current_wo' => $current_wo,
                'manual' => $manual,
                'ndt_components' => $ndt_components,
                'ndt_show_excluded' => $ndtShowExcluded,
                'ndt_table_pages' => $ndt_table_pages,
                'ndt_rows_per_page' => $ndtRowsPerPage,
                'ndtSums' => $ndtSums,
                'ndt_processes' => $ndt_processes,
                'form_number' => $form_number,
                'manuals' => $usedManuals,
            ] + $ndt_ids); // Добавляем ID процессов NDT
    }

    public function cadStd(Request $request, $workorder_id)
    {
        $current_wo = $this->workorderForStdPrint($workorder_id);
        try {
            $this->rebuildStdSnapshotForForm($current_wo);
            $manual = $current_wo->unit->manuals;
            $usedManuals = $this->usedManualsForWorkorder($current_wo);

            if (!$manual) {
                throw new \RuntimeException('Manual not found for this workorder');
            }


            // Получаем ID process names для CAD
            $processNames = ProcessName::whereIdentityNames(['Cad plate'])->pluck('id', 'identity_name');

            if (!isset($processNames['Cad plate'])) {
                throw new \RuntimeException('CAD process name not found');
            }

            // Извлекаем ID по именам
            $cad_ids = [
                'cad_name_id' => $processNames['Cad plate']
            ];

            // Получаем manual processes
            $manualProcesses = ManualProcess::whereIn('manual_id', $current_wo->usedManualIds())
                ->pluck('processes_id');

            // Получаем CAD processes
            $cad_processes = Process::whereIn('id', $manualProcesses)
                ->whereIn('process_names_id', $cad_ids)
                ->get();


            $cadShowExcluded = $request->boolean('show_excluded');
            $cad_components = $this->reviewableStdFormComponents($current_wo, StdProcess::STD_CAD, $cadShowExcluded);

            // Сортируем CAD компоненты: сначала по manual (если есть), потом по ipl_num
            usort($cad_components, function($a, $b) {
                // Сначала сравниваем по manual
                $manualA = $a->manual ?? '';
                $manualB = $b->manual ?? '';
                $manualCompare = strnatcasecmp($manualA, $manualB);
                if ($manualCompare !== 0) {
                    return $manualCompare;
                }

                // Если manual одинаковые, сравниваем по ipl_num
                $aParts = explode('-', $a->ipl_num ?? '');
                $bParts = explode('-', $b->ipl_num ?? '');

                // Сравниваем первую часть (до -)
                $aFirst = (int)($aParts[0] ?? 0);
                $bFirst = (int)($bParts[0] ?? 0);

                if ($aFirst !== $bFirst) {
                    return $aFirst - $bFirst;
                }

                // Если первая часть одинаковая, сравниваем вторую часть (после -)
                $aSecond = (int)($aParts[1] ?? 0);
                $bSecond = (int)($bParts[1] ?? 0);

                return $aSecond - $bSecond;
            });

            $cad_components = $this->sortStdFormComponents($cad_components);

            $form_number = 'CAD-STD';

            // Обновляем список процессов после возможного добавления новых
            $cad_processes = Process::whereIn('id', $manualProcesses)
                ->whereIn('process_names_id', $cad_ids)
                ->get();

            // Рассчитываем общее количество деталей на основе отфильтрованных компонентов
            $cadSum = $this->calcCadSumsFromComponents(collect($cad_components)->reject(fn ($row) => $row->group_crossed_out ?? false)->all());

            $cadFormCfg = config('tdr_forms.cadFormStd', []);
            $cadDefaultRows = (int) ($cadFormCfg['table_rows_default'] ?? 19);
            $cadRowsPerPage = (int) $request->query('cad_table_rows', $cadDefaultRows);
            $cadRowsPerPage = max(1, min(99, $cadRowsPerPage));
            $cad_table_pages = $this->buildStdProcessSheetTablePages($cad_components, $cadRowsPerPage);

            return view('admin.tdrs.cadFormStd', [
                    'current_wo' => $current_wo,
                    'manual' => $manual,
                    'cad_components' => $cad_components,
                    'cad_show_excluded' => $cadShowExcluded,
                    'cad_table_pages' => $cad_table_pages,
                    'cad_rows_per_page' => $cadRowsPerPage,
                    'cad_processes' => $cad_processes,
                    'form_number' => $form_number,
                    'manuals' => $usedManuals,
                    'process_name' => ProcessName::whereIdentityName('Cad plate')->first(),
                    'cadSum' => $cadSum,
                ] + $cad_ids);

        } catch (\Exception $e) {
            // \Log::error('Error in CAD processing:', [
            //     'error' => $e->getMessage(),
            //     'trace' => $e->getTraceAsString()
            // ]);
            throw $e;
        }
    }

    public function paintStd(Request $request, $workorder_id)
    {
        $current_wo = $this->workorderForStdPrint($workorder_id);
        try {
            $this->rebuildStdSnapshotForForm($current_wo);
            $manual = $current_wo->unit->manuals;
            $usedManuals = $this->usedManualsForWorkorder($current_wo);

            if (!$manual) {
                throw new \RuntimeException('Manual not found for this workorder');
            }

            // Получаем ID process names для Paint (ID = 25)
            $paintProcessName = ProcessName::find(25);

            if (!$paintProcessName) {
                throw new \RuntimeException('Paint process name not found (ID 25)');
            }

            // Извлекаем ID по именам
            $paint_ids = [
                'paint_name_id' => 25
            ];

            // Получаем manual processes через связь с processes
            $paint_processes = ManualProcess::whereIn('manual_id', $current_wo->usedManualIds())
                ->whereHas('process', function($query) use ($paint_ids) {
                    $query->where('process_names_id', $paint_ids['paint_name_id']);
                })
                ->with('process')
                ->get();

            $paintShowExcluded = $request->boolean('show_excluded');
            $paint_components = collect(app(\App\Services\WorkorderStdProcessItemsService::class)
                ->snapshotRowsForWorkorder($current_wo, StdProcess::STD_PAINT, $paintShowExcluded))
                ->map(function ($component) use ($manual) {
                    [$itemDisp, $partDisp, $descDisp] = $this->resolvePaintStdAssyDisplayFields($component, $manual);

                    $obj = new \stdClass();
                    $obj->ipl_num = (string) ($component['ipl_num'] ?? '');
                    $obj->manual_id = (int) ($component['manual_id'] ?? 0);
                    $obj->item_display = $itemDisp;
                    $obj->part_number = $partDisp;
                    $obj->name = $descDisp;
                    // STD snapshots store the selected process text, not a processes.id.
                    $obj->process_name = trim((string) ($component['process'] ?? ''));
                    if ($obj->process_name === '') {
                        $obj->process_name = 'No Paint process configured';
                    }
                    $obj->group_crossed_out = ! empty($component['group_crossed_out']);
                    $obj->qty = $obj->group_crossed_out ? 0 : max(1, (int) ($component['qty'] ?? 1));
                    $obj->display_qty = $obj->group_crossed_out
                        ? max(1, (int) ($component['group_required_qty'] ?? $component['group_covered_qty'] ?? 1))
                        : $obj->qty;
                    $obj->group_covered_qty = (int) ($component['group_covered_qty'] ?? 0);
                    $obj->group_remaining_qty = (int) ($component['group_remaining_qty'] ?? $obj->qty);
                    $obj->group_crossout_reason = trim((string) ($component['group_crossout_reason'] ?? ''));
                    $obj->manual = $component['manual'] ?? (string) ($manual->number ?? '');
                    $obj->eff_code = trim((string) ($component['eff_code'] ?? ''));
                    $obj->component_id = (int) ($component['component_id'] ?? 0);
                    $obj->variant_group_key = $component['variant_group_key'] ?? null;
                    $obj->separate_receipt_paint = ! empty($component['separate_receipt_paint']);

                    return $obj;
                })->toArray();

            $paint_components = $this->collapseStdVariantRows($paint_components);

            // Сортируем Paint компоненты: сначала по manual (если есть), потом по ipl_num
            usort($paint_components, function($a, $b) {
                // Сначала сравниваем по manual
                $manualA = $a->manual ?? '';
                $manualB = $b->manual ?? '';
                $manualCompare = strnatcasecmp($manualA, $manualB);
                if ($manualCompare !== 0) {
                    return $manualCompare;
                }

                // Если manual одинаковые, сравниваем по ipl_num
                $aParts = explode('-', $a->ipl_num ?? '');
                $bParts = explode('-', $b->ipl_num ?? '');

                // Сравниваем первую часть (до -)
                $aFirst = (int)($aParts[0] ?? 0);
                $bFirst = (int)($bParts[0] ?? 0);

                if ($aFirst !== $bFirst) {
                    return $aFirst - $bFirst;
                }

                // Если первая часть одинаковая, сравниваем вторую часть (после -)
                $aSecond = (int)($aParts[1] ?? 0);
                $bSecond = (int)($bParts[1] ?? 0);

                return $aSecond - $bSecond;
            });

            // Генерируем номер формы
            $paint_components = $this->sortStdFormComponents($paint_components);

            $form_number = '014';

            // Рассчитываем общее количество деталей
            $paintSum = $this->calcPaintSumsFromComponents($paint_components);

            $paintFormCfg = config('tdr_forms.paintFormStd', []);
            $paintDefaultRows = (int) ($paintFormCfg['table_rows_default'] ?? 18);
            $paintRowsPerPage = (int) $request->query('paint_table_rows', $paintDefaultRows);
            $paintRowsPerPage = max(1, min(99, $paintRowsPerPage));
            $paint_table_pages = $this->buildStdProcessSheetTablePages($paint_components, $paintRowsPerPage);

            return view('admin.tdrs.paintFormStd', [
                    'current_wo' => $current_wo,
                    'manual' => $manual,
                    'paint_components' => $paint_components,
                    'paint_show_excluded' => $paintShowExcluded,
                    'paint_table_pages' => $paint_table_pages,
                    'paint_rows_per_page' => $paintRowsPerPage,
                    'paint_processes' => $paint_processes,
                    'form_number' => $form_number,
                    'manuals' => $usedManuals,
                    'process_name' => $paintProcessName,
                    'paintSum' => $paintSum,
                ] + $paint_ids);

        } catch (\Exception $e) {
            // \Log::error('Error in Paint processing:', [
            //     'error' => $e->getMessage(),
            //     'trace' => $e->getTraceAsString()
            // ]);
            throw $e;
        }
    }

    private function reviewableStdFormComponents(Workorder $workorder, string $type, bool $showExcluded): array
    {
        // Stress Relief has no automatic-exclusion preview. Its toggle reveals manual exclusions only.
        $includeAutomaticExclusions = $showExcluded && $type !== StdProcess::STD_STRESS;
        $rows = app(\App\Services\WorkorderStdProcessItemsService::class)
            ->snapshotRowsForWorkorder($workorder, $type, $includeAutomaticExclusions);
        if (! $showExcluded) {
            $rows = array_filter($rows, fn (array $row): bool => empty($row['manual_crossed_out']));
        }

        return $this->stdSnapshotRowsToFormComponents($rows);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, \stdClass>
     */
    private function stdSnapshotRowsToFormComponents(array $rows): array
    {
        $components = array_values(array_map(function (array $row): \stdClass {
            $component = new \stdClass();
            $component->ipl_num = (string) ($row['ipl_num'] ?? '');
            $component->manual_id = (int) ($row['manual_id'] ?? 0);
            $component->part_number = (string) ($row['part_number'] ?? '');
            $component->name = (string) ($row['description'] ?? '');
            $component->group_crossed_out = ! empty($row['group_crossed_out']);
            $component->manual_crossed_out = ! empty($row['manual_crossed_out']);
            $component->qty = $component->group_crossed_out
                ? 0
                : max(1, (int) ($row['qty'] ?? 1));
            $component->display_qty = $component->group_crossed_out
                ? max(1, (int) ($row['group_required_qty'] ?? $row['group_covered_qty'] ?? 1))
                : $component->qty;
            $component->process_name = (string) ($row['process'] ?? '');
            $component->manual = trim((string) ($row['manual'] ?? '')) ?: null;
            $component->eff_code = trim((string) ($row['eff_code'] ?? ''));
            $component->component_id = (int) ($row['component_id'] ?? 0);
            $component->variant_group_key = $row['variant_group_key'] ?? null;
            $component->separate_receipt_paint = ! empty($row['separate_receipt_paint']);
            $component->group_covered_qty = (int) ($row['group_covered_qty'] ?? 0);
            $component->group_remaining_qty = (int) ($row['group_remaining_qty'] ?? $component->qty);
            $component->group_crossout_reason = trim((string) ($row['group_crossout_reason'] ?? ''));
            $component->review_positions = [[
                'id' => $component->component_id, 'ipl' => $component->ipl_num,
                'part_number' => $component->part_number,
                'description' => $component->name,
                'crossed_out' => $component->manual_crossed_out,
                'editable' => ! $component->group_crossed_out || $component->manual_crossed_out,
            ]];

            return $component;
        }, $rows));

        return $this->collapseStdVariantRows($components);
    }

    /**
     * @param  array<int, \stdClass>  $components
     * @return array<int, \stdClass>
     */
    private function sortStdFormComponents(array $components): array
    {
        usort($components, function (\stdClass $a, \stdClass $b): int {
            $manualCompare = strnatcasecmp((string) ($a->manual ?? ''), (string) ($b->manual ?? ''));
            if ($manualCompare !== 0) {
                return $manualCompare;
            }

            $iplCompare = StdProcess::compareIplValues($a->sort_ipl_num ?? $a->ipl_num ?? '', $b->sort_ipl_num ?? $b->ipl_num ?? '');
            if ($iplCompare !== 0) {
                return $iplCompare;
            }

            return strnatcasecmp((string) ($a->part_number ?? ''), (string) ($b->part_number ?? ''));
        });

        return $components;
    }

    /**
     * Collapse rows like 8-240A / 8-240B or 1-272 / 1-272A into one display row
     * when the base IPL and manual match, even with different process numbers.
     *
     * @param  array<int, \stdClass>  $components
     * @return array<int, \stdClass>
     */
    private function collapseStdVariantRows(array $components): array
    {
        $collapsed = [];
        $indexByKey = [];

        foreach ($components as $component) {
            $this->initializeCollapsedStdRowValues($component);
            $groupKey = $this->stdSuffixVariantGroupKey($component);

            if ($groupKey === null) {
                $collapsed[] = $component;
                continue;
            }

            if (! array_key_exists($groupKey, $indexByKey)) {
                $indexByKey[$groupKey] = count($collapsed);
                $collapsed[] = $component;

                continue;
            }

            $index = $indexByKey[$groupKey];
            $target = $collapsed[$index];

            $target->_ipl_values = $this->appendUniqueStdCollapsedValue($target->_ipl_values, (string) $component->ipl_num);
            if (property_exists($target, '_item_display_values') && property_exists($component, 'item_display')) {
                $target->_item_display_values = $this->appendUniqueStdCollapsedValue($target->_item_display_values, (string) ($component->item_display ?? ''));
            }
            $target->_part_number_values = $this->appendUniqueStdCollapsedValue($target->_part_number_values, (string) ($component->part_number ?? ''));
            $target->_description_values = $this->appendUniqueStdCollapsedValue($target->_description_values, (string) ($component->name ?? ''));
            $target->_process_values = $this->appendUniqueStdCollapsedValue($target->_process_values, (string) ($component->process_name ?? ''));
            if (isset($component->review_positions)) {
                $target->review_positions = array_merge($target->review_positions ?? [], $component->review_positions);
            }
            $target->qty = max((int) ($target->qty ?? 1), (int) ($component->qty ?? 1));

            $this->applyCollapsedStdRowDisplay($target);

            $collapsed[$index] = $target;
        }

        return array_values($collapsed);
    }

    private function stdSuffixVariantGroupKey(\stdClass $component): ?string
    {
        return \App\Services\PartVariantGrouping::stdKey([
            'component_id' => $component->component_id ?? 0,
            'manual_id' => $component->manual_id ?? 0,
            'manual' => $component->manual ?? '',
            'ipl_num' => $component->ipl_num ?? '',
            'process' => $component->process_name ?? '',
            'variant_group_key' => $component->variant_group_key ?? null,
            'separate_receipt_paint' => $component->separate_receipt_paint ?? false,
            'group_crossed_out' => $component->group_crossed_out ?? false,
            'group_crossout_reason' => $component->group_crossout_reason ?? '',
        ]);
    }

    private function initializeCollapsedStdRowValues(\stdClass $component): void
    {
        $component->sort_ipl_num = (string) ($component->sort_ipl_num ?? $component->ipl_num ?? '');
        $component->_ipl_values = $this->appendUniqueStdCollapsedValue([], (string) ($component->ipl_num ?? ''));
        $component->_part_number_values = $this->appendUniqueStdCollapsedValue([], (string) ($component->part_number ?? ''));
        $component->_description_values = $this->appendUniqueStdCollapsedValue([], (string) ($component->name ?? ''));
        $component->_process_values = $this->appendUniqueStdCollapsedValue([], (string) ($component->process_name ?? ''));
        if (property_exists($component, 'item_display')) {
            $component->_item_display_values = $this->appendUniqueStdCollapsedValue([], (string) ($component->item_display ?? ''));
        }
        $this->applyCollapsedStdRowDisplay($component);
    }

    /**
     * @param  array<int, string>  $values
     * @return array<int, string>
     */
    private function appendUniqueStdCollapsedValue(array $values, string $value): array
    {
        $trimmed = trim($value);
        if ($trimmed === '' || in_array($trimmed, $values, true)) {
            return $values;
        }

        $values[] = $trimmed;

        return $values;
    }

    private function applyCollapsedStdRowDisplay(\stdClass $component): void
    {
        $iplValues = $component->_ipl_values ?? [];
        $lineCount = max(
            1,
            count($iplValues),
            count($component->_part_number_values ?? []),
            count($component->_description_values ?? []),
            count($component->_process_values ?? []),
            count($component->_item_display_values ?? [])
        );

        $component->ipl_num = implode("\n", $iplValues);
        $component->part_number = implode("\n", $component->_part_number_values ?? []);
        $component->name = implode("\n", $component->_description_values ?? []);
        $component->process_name = implode("\n", $component->_process_values ?? []);
        $component->row_line_count = $lineCount;
        $component->row_height = 32 + (($lineCount - 1) * 16) + (! empty($component->group_crossout_reason) ? 14 : 0);

        if (property_exists($component, '_item_display_values')) {
            $component->item_display = implode("\n", $component->_item_display_values ?? []);
        }
    }

    private function buildStdProcessSheetTablePages(
        array $components,
        int $rowsPerPage,
        bool $includeManualRows = true,
        bool $paginateByRowSlots = false
    ): array
    {
        $rowsPerPage = max(1, min(99, $rowsPerPage));
        $flat = [];
        $previousManual = null;
        foreach ($components as $component) {
            $currentManual = $component->manual ?? null;
            $shouldInsertManualRow = $includeManualRows
                && ($currentManual !== null && $currentManual !== '' && $currentManual !== $previousManual);
            if ($shouldInsertManualRow) {
                $flat[] = ['kind' => 'manual', 'text' => $currentManual];
            }
            $flat[] = ['kind' => 'data', 'component' => $component];
            $previousManual = $currentManual;
        }
        if ($flat === []) {
            $pages = [[]];
        } elseif ($paginateByRowSlots) {
            $pages = $this->paginateStdProcessSheetRowsBySlots($flat, $rowsPerPage);
        } else {
            $pages = array_chunk($flat, $rowsPerPage);
        }
        $pageCount = count($pages);
        if ($pageCount >= 1) {
            $lastIdx = $pageCount - 1;
            $n = count($pages[$lastIdx]);
            $need = $rowsPerPage - $n;
            if ($need > 0 && $n > 0 && $need < $rowsPerPage) {
                for ($j = 0; $j < $need; $j++) {
                    $pages[$lastIdx][] = ['kind' => 'empty'];
                }
            }
        }

        return $pages;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function paginateStdProcessSheetRowsBySlots(array $rows, int $rowsPerPage): array
    {
        $pages = [];
        $page = [];
        $usedSlots = 0;

        foreach ($rows as $row) {
            $slots = $this->stdProcessSheetRowSlots($row, $rowsPerPage);

            if ($page !== [] && ($usedSlots + $slots) > $rowsPerPage) {
                $this->fillStdProcessSheetPage($page, $usedSlots, $rowsPerPage);
                $pages[] = $page;
                $page = [];
                $usedSlots = 0;
            }

            $page[] = $row;
            $usedSlots += $slots;
        }

        if ($page !== []) {
            $this->fillStdProcessSheetPage($page, $usedSlots, $rowsPerPage);
            $pages[] = $page;
        }

        return $pages ?: [[]];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function stdProcessSheetRowSlots(array $row, int $rowsPerPage): int
    {
        if (($row['kind'] ?? '') !== 'data') {
            return 1;
        }

        $component = $row['component'] ?? null;
        $lineCount = is_object($component) ? (int) ($component->row_line_count ?? 1) : 1;

        return max(1, min($rowsPerPage, $lineCount));
    }

    /**
     * @param  array<int, array<string, mixed>>  $page
     */
    private function fillStdProcessSheetPage(array &$page, int $usedSlots, int $rowsPerPage): void
    {
        for ($slot = $usedSlots; $slot < $rowsPerPage; $slot++) {
            $page[] = ['kind' => 'empty'];
        }
    }

    public function stressStd(Request $request, $workorder_id)
    {
        $current_wo = $this->workorderForStdPrint($workorder_id);
        try {
            $this->rebuildStdSnapshotForForm($current_wo);
            $manual = $current_wo->unit->manuals;
            $usedManuals = $this->usedManualsForWorkorder($current_wo);

            if (!$manual) {
                throw new \RuntimeException('Manual not found for this workorder');
            }

            // Получаем ID process names для Stress (Bake Stress Realive)
            $processNames = ProcessName::where('id', 3)->pluck('id', 'identity_name');

            if (!$processNames->count()) {
                throw new \RuntimeException('Stress process name not found');
            }

            // Извлекаем ID по именам
            $stress_ids = [
                'stress_name_id' => 3 // Bake (Stress Realive)
            ];

            // Получаем manual processes
            $manualProcesses = ManualProcess::whereIn('manual_id', $current_wo->usedManualIds())
                ->pluck('processes_id');

            // Получаем Stress processes
            $stress_processes = Process::whereIn('id', $manualProcesses)
                ->whereIn('process_names_id', $stress_ids)
                ->get();


            $stressShowExcluded = $current_wo->usesStdReview() ? $request->boolean('show_excluded') : null;
            $stress_components = $this->reviewableStdFormComponents($current_wo, StdProcess::STD_STRESS, $stressShowExcluded ?? false);

            // Сортируем Stress компоненты: сначала по manual (если есть), потом по ipl_num
            usort($stress_components, function($a, $b) {
                // Сначала сравниваем по manual
                $manualA = $a->manual ?? '';
                $manualB = $b->manual ?? '';
                $manualCompare = strnatcasecmp($manualA, $manualB);
                if ($manualCompare !== 0) {
                    return $manualCompare;
                }

                // Если manual одинаковые, сравниваем по ipl_num
                $aParts = explode('-', $a->ipl_num ?? '');
                $bParts = explode('-', $b->ipl_num ?? '');

                // Сравниваем первую часть (до -)
                $aFirst = (int)($aParts[0] ?? 0);
                $bFirst = (int)($bParts[0] ?? 0);

                if ($aFirst !== $bFirst) {
                    return $aFirst - $bFirst;
                }

                // Если первая часть одинаковая, сравниваем вторую часть (после -)
                $aSecond = (int)($aParts[1] ?? 0);
                $bSecond = (int)($bParts[1] ?? 0);

                return $aSecond - $bSecond;
            });

            $stress_components = $this->sortStdFormComponents($stress_components);

            $form_number = 'STRESS-STD';

            // Обновляем список процессов после возможного добавления новых
            $stress_processes = Process::whereIn('id', $manualProcesses)
                ->whereIn('process_names_id', $stress_ids)
                ->get();

            // Рассчитываем общее количество деталей
            $stressSum = $this->calcStdSumsFromComponents($stress_components);

            $stressFormCfg = config('tdr_forms.stressFormStd', []);
            $defaultRows = (int) ($stressFormCfg['table_rows_default'] ?? 21);
            $stressRowsPerPage = (int) $request->query('stress_table_rows', $defaultRows);
            $stressRowsPerPage = max(1, min(99, $stressRowsPerPage));
            $stress_table_pages = $this->buildStdProcessSheetTablePages($stress_components, $stressRowsPerPage);

            return view('admin.tdrs.stressFormStd', [
                    'current_wo' => $current_wo,
                    'manual' => $manual,
                    'stress_components' => $stress_components,
                    'stress_show_excluded' => $stressShowExcluded,
                    'stress_table_pages' => $stress_table_pages,
                    'stress_rows_per_page' => $stressRowsPerPage,
                    'stress_processes' => $stress_processes,
                    'form_number' => $form_number,
                    'manuals' => $usedManuals,
                    'process_name' => ProcessName::where('id', 3)->first(),
                    'stressSum' => $stressSum,
                ] + $stress_ids);

        } catch (\Exception $e) {
            // \Log::error('Error in Stress processing:', [
            //     'error' => $e->getMessage(),
            //     'trace' => $e->getTraceAsString()
            // ]);
            throw $e;
        }
    }

    public function specProcessFormPreview()
    {
        abort_unless(auth()->user()?->roleIs(['Admin', 'Manager']), 403);

        $processNames = $this->prepareSpecialProcessRows(
            ProcessName::forPicker()->includedInSpForm()->inSpFormOrder()->get(), collect()
        );
        $processNamePages = $processNames->chunk(15)->values();
        $workorder = new Workorder();
        $workorder->setRelation('user', null);

        return view('admin.tdrs.specProcessForm', [
            'isSpPreview' => true,
            'current_wo' => $workorder,
            'processNames' => $processNames,
            'processNamePages' => $processNamePages,
            'processes' => collect(),
            'componentChunks' => $processNamePages->map(fn () => collect()),
            'combinedSpecPageTotal' => $processNamePages->count(),
            'cadSum_ex' => 0,
        ]);
    }

    public function specProcessForm(Request $request, $id)
    {
        // Загрузка Workorder по ID
        $current_wo = Workorder::findOrFail($id);
        $this->rebuildStdSnapshotForForm($current_wo);

        // Получаем данные о manual_id, связанном с этим Workorder
        $manual_id = $current_wo->unit->manual_id;

        // Получаем NDT суммы
        $ndtSums = $this->calcNdtSums($id);
        $cadSum = $this->calcCadSums($id);

        $proNameId = ProcessName::whereIdentityName('Cad plate')->value('id');

        $cadSum_ex = \App\Models\ExtraProcess::where('workorder_id', $current_wo->id)
            ->whereRaw("JSON_SEARCH(processes, 'one', CAST(? AS CHAR), NULL, '$[*].process_name_id') IS NOT NULL",[(string)$proNameId]
            )->sum('qty');

        $tdr_ws = Tdr::where('workorder_id', $current_wo->id)
            ->visibleInActiveTable()
            ->with('component')
            ->inDisplayOrder()
            ->get();

        // Извлекаем компоненты, связанные с manual_id
        $components = $this->filterComponentsForUnit(
            Component::where('manual_id', $manual_id)->get(),
            $current_wo
        );

        $unitPartCatOneTotals = $this->resolveUnitPartCatOneTotals($current_wo, $tdr_ws, $components);
        if ($unitPartCatOneTotals !== null) {
            $ndtSums = $unitPartCatOneTotals['ndt'];
            $cadSum = $unitPartCatOneTotals['cad'];
            $cadSum_ex = 0;
        }

        // EC в шапке: есть «только EC» (standalone_ec_only) ИЛИ старое правило (один EC на TDR без Machining/RIL)
        // Companion EC (Machining+RIL+EC) — в шапке EC не дублируем
        $ecProcessNameId = ProcessName::whereIdentityName('EC')->value('id');
        $ecEligibleIds = ProcessName::whereIdentityNames(['Machining (EC)', 'Machining', 'Machining (Blend)', 'RIL'])->pluck('id');
        $showEcInForm = false;
        $tdrsForEcCheck = Tdr::where('workorder_id', $current_wo->id)
            ->visibleInActiveTable()
            ->with('tdrProcesses')
            ->get();
        foreach ($tdrsForEcCheck as $tdr) {
            $procs = $tdr->tdrProcesses;
            $hasStandaloneEc = $ecProcessNameId && $procs->contains(
                fn ($p) => (int) $p->process_names_id === (int) $ecProcessNameId && $p->standalone_ec_only
            );
            if ($hasStandaloneEc) {
                $showEcInForm = true;
                break;
            }
            $hasEc = $procs->contains(fn($p) => (int)$p->process_names_id === (int)$ecProcessNameId);
            $hasMachiningOrRil = $procs->contains(fn($p) => $ecEligibleIds->contains((int)$p->process_names_id));
            if ($hasEc && ($procs->count() === 1 || !$hasMachiningOrRil)) {
                $showEcInForm = true;
                break;
            }
        }

        // Получаем все уникальные process_names_id из TdrProcess для данного workorder
        $processNameIds = TdrProcess::whereHas('tdr', function ($query) use ($current_wo) {
            $query->where('workorder_id', $current_wo->id)
                  ->visibleInActiveTable();
        })->distinct()->pluck('process_names_id');

        // Получаем ProcessName по этим ID с фильтрами. EC включаем только если showEcInForm
        $processNamesQuery = ProcessName::forPicker()
            ->whereIn('id', $processNameIds);
        if (!$showEcInForm) {
            $processNamesQuery->whereIdentityName('EC', '!=');
        }
        $processNames = $processNamesQuery->includedInSpForm()->inSpFormOrder()->get();

        // Получаем Tdr, где use_process_form = true, с предварительной загрузкой TdrProcess
        $tdrs = Tdr::where('workorder_id', $current_wo->id)
            ->visibleInActiveTable()
            ->with(['tdrProcesses' => function($query) {
                $query->whereHas('processName', function ($q) {
                        $q->where('show_in_process_picker', true);
                    })
                    ->orderBy('sort_order')
                    ->with('processName');
            }]) // Предварительная загрузка TdrProcess с сортировкой и processName
            ->with('component')
            ->inDisplayOrder()
            ->get();

        $processNames = $this->prepareSpecialProcessRows($processNames, $tdrs);

        // Получаем ID процессов с именем 'EC' для исключения из подсчёта number_line
        $ecProcessIds = ProcessName::whereIdentityName('EC', 'LIKE')->pluck('id');

        // Создаем коллекцию для результата
        $result = collect();

        // Обрабатываем каждый Tdr
        foreach ($tdrs as $tdr) {
            // Получаем связанные процессы (processName уже загружен)
            $groupedProcesses = $tdr->tdrProcesses;

            // Для данного TDR: companion EC — без отдельного номера; «только EC» — отдельный номер
            $procs = $groupedProcesses;
            $hasEc = $procs->contains(fn($p) => (int)$p->process_names_id === (int)$ecProcessNameId);
            $hasMachiningOrRil = $procs->contains(fn($p) => $ecEligibleIds->contains((int)$p->process_names_id));
            $showEcForThisTdr = $hasEc && ($procs->count() === 1 || !$hasMachiningOrRil);

            // Счётчик для number_line
            $lineNumber = 0;
            $prevNameId = null;
            $prevNumberLine = null;

            // Обрабатываем каждый процесс
            $groupedProcesses->each(function ($process) use (&$result, &$lineNumber, &$prevNameId, &$prevNumberLine, $tdr, $ecProcessIds, $showEcForThisTdr) {
                $isEcProcess = $ecProcessIds->contains($process->process_names_id);
                $nameId = $process->process_names_id;

                if ($isEcProcess) {
                    if ($process->standalone_ec_only) {
                        $lineNumber++;
                        $numberLine = $lineNumber;
                    } elseif ($showEcForThisTdr) {
                        $lineNumber++;
                        $numberLine = $lineNumber;
                    } else {
                        $numberLine = null;
                    }
                } else {
                    $separateOccurrence = $this->isSeparatelyListedSpecialProcess($process->processName);
                    if (! $separateOccurrence && $nameId === $prevNameId) {
                        $numberLine = $prevNumberLine;
                    } else {
                        $lineNumber++;
                        $numberLine = $lineNumber;
                    }
                }
                $prevNameId = $nameId;
                $prevNumberLine = $numberLine;

                $result->push([
                    'tdrs_id' => $tdr->id,
                    'process_name_id' => $process->process_names_id,
                    'number_line' => $numberLine,
                    'ec' => $process->ec,
                    'repair_order' => trim((string) ($process->repair_order ?? '')),
                ]);
            });
        }
        // Quarantine is the boundary between two SP Form columns for the same
        // detail: the first column contains steps through Quarantine, and the
        // second contains the steps after it.
        $quarantineProcessNameId = ProcessName::whereIdentityName('Quarantine')->value('id');
        $quarantineByTdr = [];
        if ($quarantineProcessNameId) {
            foreach ($result->where('process_name_id', $quarantineProcessNameId) as $item) {
                $quarantineByTdr[$item['tdrs_id']] = $item['number_line'];
            }
        }

        $maxColumnsPerPage = 6;
        $componentChunks = collect();
        $currentChunk = collect();
        $currentColumns = 0;

        foreach ($tdr_ws as $component) {
            $hasQuarantine = isset($quarantineByTdr[$component->id]);
            $cols = $hasQuarantine ? 2 : 1;
            $quarantineNumberLine = $quarantineByTdr[$component->id] ?? null;

            if ($currentColumns + $cols > $maxColumnsPerPage && $currentChunk->isNotEmpty()) {
                $componentChunks->push($currentChunk);
                $currentChunk = collect();
                $currentColumns = 0;
            }

            $currentChunk->push((object)[
                'component' => $component,
                'columns' => $cols,
                'hasQuarantine' => $hasQuarantine,
                'quarantineNumberLine' => $quarantineNumberLine,
            ]);
            $currentColumns += $cols;
        }
        if ($currentChunk->isNotEmpty()) {
            $componentChunks->push($currentChunk);
        }

        // Передаем данные в представление
        $spPageCount = max(1, $componentChunks->count());
        $bushingPageCount = app(\App\Services\BushingSpecProcessGroups::class)->pageCount($current_wo);
        $combinedSpecPageTotal = $spPageCount + $bushingPageCount;
        $specPageOffset = 0;

        return view('admin.tdrs.specProcessForm', [
            'current_wo' => $current_wo,
            'processes' => $result, // Исходная коллекция
            'ndtSums' => $ndtSums, // Добавляем NDT суммы в представление
            'cadSum' => $cadSum,
            'componentChunks' => $componentChunks,
            'combinedSpecPageTotal' => $combinedSpecPageTotal,
            'specPageOffset' => $specPageOffset,
        ], compact('tdrs', 'tdr_ws','processNames','cadSum_ex'));
    }

    public function specProcessFormEmp(Request $request, $id)
    {
        // Загрузка Workorder по ID
        $current_wo = Workorder::findOrFail($id);
        $this->rebuildStdSnapshotForForm($current_wo);

        // Получаем данные о manual_id, связанном с этим Workorder
        $manual_id = $current_wo->unit->manual_id;

        // Получаем NDT суммы
        $ndtSums = $this->calcNdtSums($id);
        $cadSum = $this->calcCadSums($id);

        $proNameId = ProcessName::whereIdentityName('Cad plate')->value('id');

        $cadSum_ex = \App\Models\ExtraProcess::where('workorder_id', $current_wo->id)
            ->whereRaw("JSON_SEARCH(processes, 'one', CAST(? AS CHAR), NULL, '$[*].process_name_id') IS NOT NULL",[(string)$proNameId]
            )->sum('qty');

        $tdr_ws = Tdr::where('workorder_id', $current_wo->id)
            ->visibleInActiveTable()
            ->with('component')
            ->inDisplayOrder()
            ->get();
        // Извлекаем компоненты, связанные с manual_id
        $components = $this->filterComponentsForUnit(
            Component::where('manual_id', $manual_id)->get(),
            $current_wo
        );

        $ecProcessNameIdEmp = ProcessName::whereIdentityName('EC')->value('id');
        $ecEligibleIdsEmp = ProcessName::whereIdentityNames(['Machining (EC)', 'Machining', 'Machining (Blend)', 'RIL'])->pluck('id');
        $showEcInFormEmp = false;
        $tdrsForEcCheckEmp = Tdr::where('workorder_id', $current_wo->id)
            ->visibleInActiveTable()
            ->with('tdrProcesses')
            ->get();
        foreach ($tdrsForEcCheckEmp as $tdrEc) {
            $procsEc = $tdrEc->tdrProcesses;
            if ($ecProcessNameIdEmp && $procsEc->contains(
                fn ($p) => (int) $p->process_names_id === (int) $ecProcessNameIdEmp && $p->standalone_ec_only
            )) {
                $showEcInFormEmp = true;
                break;
            }
            $hasEcE = $procsEc->contains(fn($p) => (int)$p->process_names_id === (int)$ecProcessNameIdEmp);
            $hasM = $procsEc->contains(fn($p) => $ecEligibleIdsEmp->contains((int)$p->process_names_id));
            if ($hasEcE && ($procsEc->count() === 1 || ! $hasM)) {
                $showEcInFormEmp = true;
                break;
            }
        }

        // Получаем все уникальные process_names_id из TdrProcess для данного workorder
        $processNameIds = TdrProcess::whereHas('tdr', function ($query) use ($current_wo) {
            $query->where('workorder_id', $current_wo->id)
                  ->visibleInActiveTable();
        })->distinct()->pluck('process_names_id');

        // Получаем ProcessName по этим ID с фильтрами, ограничиваем до 20 элементов
        $processNamesQueryEmp = ProcessName::forPicker()
            ->whereIn('id', $processNameIds)
            ->whereIdentityName('%NDT%', 'NOT LIKE');
        if (! $showEcInFormEmp) {
            $processNamesQueryEmp->whereIdentityName('EC', '!=');
        }
        $processNames = $processNamesQueryEmp
            ->limit(20)
            ->get();

        // Если пустая форма (use_process_forms=0) — подставляем названия процессов по умолчанию
        // Порядок: Machining → Stress Relief → Cad Plate → Chrome Plate → Paint (NDT — отдельный блок из 3 строк)
        if ($processNames->isEmpty()) {
            $defaultNames = ['Machining', 'Bake (Stress relief)', 'Cad plate', 'Chrome plate'];
            $processNames = ProcessName::forPicker()
                ->whereIdentityNames($defaultNames)
                ->orderByRaw("FIELD(identity_name, 'Machining', 'Bake (Stress relief)', 'Cad plate', 'Chrome plate')")
                ->get();
            $paint = ProcessName::forPicker()->whereIdentityName('Paint%', 'LIKE')->first();
            if ($paint) {
                $processNames->push($paint);
            }
            // Если в БД нет — используем заглушки для отображения
            if ($processNames->isEmpty()) {
                $fallbackNames = ['Machining', 'Stress Relief', 'Cad Plate', 'Chrome Plate', 'Paint'];
                $processNames = collect();
                foreach ($fallbackNames as $n) {
                    $obj = new ProcessName(['name' => $n]);
                    $obj->id = null;
                    $obj->process_sheet_name = null;
                    $obj->form_number = null;
                    $processNames->push($obj);
                }
            }
        }

        // Получаем Tdr, где use_process_form = true, с предварительной загрузкой TdrProcess
        $tdrs = Tdr::where('workorder_id', $current_wo->id)
            ->visibleInActiveTable()
            ->with(['tdrProcesses' => function($query) {
                $query->whereHas('processName', function ($q) {
                        $q->where('show_in_process_picker', true);
                    })
                    ->orderBy('sort_order')
                    ->with('processName');
            }])
            ->with('component')
            ->inDisplayOrder()
            ->get();

        $processNames = $this->prepareSpecialProcessRows($processNames, $tdrs);

        // Получаем ID процессов с именем 'EC' для исключения из подсчёта number_line
        $ecProcessIds = ProcessName::whereIdentityName('EC', 'LIKE')->pluck('id');

        // Создаем коллекцию для результата (как в specProcessForm)
        $result = collect();
        $ecNameId = ProcessName::whereIdentityName('EC')->value('id');
        $ecElig = ProcessName::whereIdentityNames(['Machining (EC)', 'Machining', 'Machining (Blend)', 'RIL'])->pluck('id');
        foreach ($tdrs as $tdr) {
            $groupedProcesses = $tdr->tdrProcesses;
            $procs = $groupedProcesses;
            $hasEc = $procs->contains(fn($p) => (int) $p->process_names_id === (int) $ecNameId);
            $hasMachiningOrRil = $procs->contains(fn($p) => $ecElig->contains((int) $p->process_names_id));
            $showEcForThisTdr = $hasEc && ($procs->count() === 1 || ! $hasMachiningOrRil);
            $lineNumber = 0;
            $prevNameId = null;
            $prevNumberLine = null;
            $groupedProcesses->each(function ($process) use (&$result, &$lineNumber, &$prevNameId, &$prevNumberLine, $tdr, $ecProcessIds, $showEcForThisTdr) {
                $isEcProcess = $ecProcessIds->contains($process->process_names_id);
                $nameId = $process->process_names_id;
                if ($isEcProcess) {
                    if ($process->standalone_ec_only) {
                        $lineNumber++;
                        $num = $lineNumber;
                    } elseif ($showEcForThisTdr) {
                        $lineNumber++;
                        $num = $lineNumber;
                    } else {
                        $num = null;
                    }
                } else {
                    $separateOccurrence = $this->isSeparatelyListedSpecialProcess($process->processName);
                    if (! $separateOccurrence && $nameId === $prevNameId) {
                        $num = $prevNumberLine;
                    } else {
                        $lineNumber++;
                        $num = $lineNumber;
                    }
                }
                $prevNameId = $nameId;
                $prevNumberLine = $num;
                $result->push([
                    'tdrs_id' => $tdr->id,
                    'process_name_id' => $process->process_names_id,
                    'number_line' => $num,
                    'ec' => $process->ec,
                    'repair_order' => trim((string) ($process->repair_order ?? '')),
                ]);
            });
        }

        $ndtIds = ProcessName::whereIdentityName('%NDT%', 'LIKE')
            ->where('show_in_process_picker', true)
            ->pluck('id');
        $ndt_processes = $result->filter(function ($item) use ($ndtIds) {
            return $ndtIds->contains($item['process_name_id']);
        })->map(function ($item) {
            return [
                'tdrs_id' => $item['tdrs_id'],
                'number_line' => $item['number_line'],
                'repair_order' => $item['repair_order'] ?? '',
            ];
        });

        // Quarantine is the boundary between two SP Form columns for the same
        // detail: the first column contains steps through Quarantine, and the
        // second contains the steps after it.
        $quarantineProcessNameId = ProcessName::whereIdentityName('Quarantine')->value('id');
        $quarantineByTdr = [];
        if ($quarantineProcessNameId) {
            foreach ($result->where('process_name_id', $quarantineProcessNameId) as $item) {
                $quarantineByTdr[$item['tdrs_id']] = $item['number_line'];
            }
        }

        $maxColumnsPerPage = 6;
        $componentChunks = collect();
        $currentChunk = collect();
        $currentColumns = 0;

        foreach ($tdr_ws as $component) {
            $hasQuarantine = isset($quarantineByTdr[$component->id]);
            $cols = $hasQuarantine ? 2 : 1;
            $quarantineNumberLine = $quarantineByTdr[$component->id] ?? null;

            if ($currentColumns + $cols > $maxColumnsPerPage && $currentChunk->isNotEmpty()) {
                $componentChunks->push($currentChunk);
                $currentChunk = collect();
                $currentColumns = 0;
            }

            $currentChunk->push((object)[
                'component' => $component,
                'columns' => $cols,
                'hasQuarantine' => $hasQuarantine,
                'quarantineNumberLine' => $quarantineNumberLine,
            ]);
            $currentColumns += $cols;
        }
        if ($currentChunk->isNotEmpty()) {
            $componentChunks->push($currentChunk);
        }

        // Если use_process_forms = 0 (нет TDR с формами) — показываем пустую форму-шаблон
        if ($componentChunks->isEmpty()) {
            $componentChunks->push(collect());
        }

        // Передаем данные в представление
        $spPageCount = max(1, $componentChunks->count());
        $bushingPageCount = app(\App\Services\BushingSpecProcessGroups::class)->pageCount($current_wo);
        $combinedSpecPageTotal = $spPageCount + $bushingPageCount;
        $specPageOffset = 0;

        return view('admin.tdrs.specProcessFormEmp', [
            'current_wo' => $current_wo,
            'processes' => $result,
            'ndt_processes' => $ndt_processes,
            'ndtSums' => $ndtSums,
            'cadSum' => $cadSum,
            'componentChunks' => $componentChunks,
            'combinedSpecPageTotal' => $combinedSpecPageTotal,
            'specPageOffset' => $specPageOffset,
        ], compact('tdrs', 'tdr_ws','processNames','cadSum_ex'));
    }

    /**
     * Build separate SP Form rows only for repeated Chrome plating operations.
     *
     * Other repeated process names keep one row containing all of their
     * sequence numbers.
     */
    private function prepareSpecialProcessRows($processNames, $tdrs)
    {
        $rows = $processNames->flatMap(function ($processName) use ($tdrs) {
            $processNameId = (int) ($processName->id ?? 0);
            $separateOccurrences = $processNameId > 0
                && $this->isSeparatelyListedSpecialProcess($processName);
            $occurrenceCount = $separateOccurrences
                ? (int) $tdrs
                    ->map(fn ($tdr) => $tdr->tdrProcesses
                        ->where('process_names_id', $processNameId)
                        ->count())
                    ->max()
                : 1;

            return collect(range(0, max(1, $occurrenceCount) - 1))
                ->map(function (int $occurrenceIndex) use ($processName, $separateOccurrences) {
                    $row = clone $processName;
                    $row->sp_occurrence_index = $occurrenceIndex;
                    $row->sp_separate_occurrence = $separateOccurrences;

                    return $row;
                });
        })->values();

        while ($rows->count() < 10) {
            $emptyProcess = new \stdClass();
            $emptyProcess->id = null;
            $emptyProcess->name = '';
            $emptyProcess->process_sheet_name = null;
            $emptyProcess->form_number = null;
            $emptyProcess->sp_occurrence_index = 0;
            $emptyProcess->sp_separate_occurrence = false;
            $rows->push($emptyProcess);
        }

        return $rows;
    }

    private function isSeparatelyListedSpecialProcess($processName): bool
    {
        return ProcessName::normalizedNameKey($processName->identityName() ?? null) === 'chromeplating';
    }

    public function logCardForm(Request $request, $id)
    {
//    dd($request, $id);
        // Загрузка Workorder по ID
        $current_wo = Workorder::findOrFail($id);
        // Получаем данные о manual, связанном с этим Workorder
        $manual = $current_wo->unit->manual_id;
        $manual_wo = $current_wo->unit->manuals;
        $builders = Builder::all();
// dd($manual);
        $manuals = Manual::where('id', $manual)
            ->with('builder')
            ->get();

//dd($manuals, $manual);

        return view('admin.tdrs.logCardForm', compact('current_wo','manuals', 'builders'));

    }

    public function tdrForm(Request $request, $id)
    {
        // Загрузка Workorder по ID
        $current_wo = Workorder::findOrFail($id);

        // Получаем данные о manual_id, связанном с этим Workorder
        $manual_id = $current_wo->unit->manual_id;

        // Извлекаем компоненты, связанные с manual_id
        $components = $this->filterComponentsForUnit(
            Component::where('manual_id', $manual_id)->get(),
            $current_wo
        );

        // Коллекции сохраняем для контракта представления (template-level lookups).
        $necessaries = Necessary::all();
        $conditions = Condition::all();
        $codes = Code::all();

        // Строки формы строит общий билдер — тот же источник, что и счётчик строк
        // (TdrController::countTdrFormRows), чтобы рендер и резерв строк не расходились.
        $tdrInspections = app(TdrInspectionLinesBuilder::class)->build($current_wo);

        // Возвращаем данные в представление
        return view('admin.tdrs.tdrForm', compact('current_wo', 'components',
            'necessaries', 'conditions', 'codes', 'tdrInspections'));
    }

    public function wo_Process_Form($id)
    {
        $current_wo = Workorder::findOrFail($id);

        return view('admin.tdrs.wo_ProcessForm', compact('current_wo'));
    }

    public function wo_BoxTitle($id)
    {
        $current_wo = Workorder::findOrFail($id);


//        $unit_wo = Unit::where('id', $current_wo->unit_id)->get();
//        $unit_pn = $unit_wo->part_number;
        $units = Unit::all();
        $customers = Customer::all();
        $users = User::all()
            ->sortBy(fn (User $user) => mb_strtolower($user->selection_name))
            ->values();


        return view('admin.tdrs.wo_BoxTitle', compact('current_wo', 'units', 'customers', 'users'));
    }

    private function normalizeIplNum($iplNum): string
    {
        if (empty($iplNum)) {
            return '';
        }

        return preg_replace('/[A-Z]+$/', '', trim((string) $iplNum));
    }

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

            foreach ($excludedTdrQuery->get() as $tdr) {
                if (! $tdr->component || empty($tdr->component->ipl_num)) {
                    continue;
                }

                $normalizedIpl = $this->normalizeIplNum($tdr->component->ipl_num);
                if ($normalizedIpl === '') {
                    continue;
                }

                $excludedQtyByIpl[$normalizedIpl] = ($excludedQtyByIpl[$normalizedIpl] ?? 0) + (int) ($tdr->qty ?? 0);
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

            $qty = (int) ($tdr->qty ?? 0);
            if ($qty <= 0) {
                continue;
            }

            $normalizedIpl = $this->normalizeIplNum($tdr->component->ipl_num);
            if ($normalizedIpl === '') {
                continue;
            }

            $tdrItemsMap[$normalizedIpl] = ($tdrItemsMap[$normalizedIpl] ?? 0) + $qty;
        }

        return [
            'excluded' => $excludedQtyByIpl,
            'tdr' => $tdrItemsMap,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function buildUnitsAssyByNormalizedIplMap(Manual $manual): array
    {
        $unitsAssyByIpl = [];
        $allComponents = Component::select('ipl_num', 'units_assy', 'manual_id')
            ->orderByRaw('CASE WHEN manual_id = ? THEN 0 ELSE 1 END', [$manual->id])
            ->get();

        foreach ($allComponents as $component) {
            if (! $component->ipl_num) {
                continue;
            }

            $normalizedIpl = $this->normalizeIplNum($component->ipl_num);
            if ($normalizedIpl === '' || isset($unitsAssyByIpl[$normalizedIpl])) {
                continue;
            }

            $num = (int) ($component->units_assy ?? 1);
            $unitsAssyByIpl[$normalizedIpl] = $num > 0 ? $num : 1;
        }

        return $unitsAssyByIpl;
    }

    private function resolveNdtStdUnitsAssyForRow(array $component, string $iplNum, string $normalizedIpl, array $unitsAssyByIpl): int
    {
        if (! empty($component['manual'])) {
            $componentManual = Manual::where('number', $component['manual'])->first();
            if ($componentManual) {
                $componentRecord = Component::where('manual_id', $componentManual->id)
                    ->where('ipl_num', $iplNum)
                    ->first();

                if ($componentRecord && $componentRecord->units_assy) {
                    $num = (int) $componentRecord->units_assy;

                    return $num > 0 ? $num : 1;
                }
            }
        }

        return max(1, $unitsAssyByIpl[$normalizedIpl] ?? 1);
    }

    /**
     * @param  array<string, mixed>  $paintRow
     * @return array{0: string, 1: string, 2: string}
     */
    private function resolvePaintStdAssyDisplayFields(array $paintRow, Manual $defaultManual): array
    {
        $iplNum = (string) ($paintRow['ipl_num'] ?? '');
        $item = $iplNum;
        $part = (string) ($paintRow['part_number'] ?? '');
        $desc = (string) ($paintRow['description'] ?? '');
        if (! empty($paintRow['received_for_paint'])) {
            return [$item, $part, $desc];
        }

        $componentRecord = null;
        if (! empty($paintRow['manual_id'])) {
            $componentRecord = Component::query()
                ->where('manual_id', (int) $paintRow['manual_id'])
                ->where('ipl_num', $iplNum)
                ->first(['assy_ipl_num', 'assy_part_number', 'name']);
        } elseif (! empty($paintRow['manual'])) {
            $componentManual = Manual::where('number', $paintRow['manual'])->first();
            if ($componentManual) {
                $componentRecord = Component::query()
                    ->where('manual_id', $componentManual->id)
                    ->where('ipl_num', $iplNum)
                    ->first(['assy_ipl_num', 'assy_part_number', 'name']);
            }
        }

        if (! $componentRecord && $iplNum !== '') {
            $componentRecord = Component::query()
                ->where('manual_id', $defaultManual->id)
                ->where('ipl_num', $iplNum)
                ->first(['assy_ipl_num', 'assy_part_number', 'name']);
        }

        if (! $componentRecord) {
            return [$item, $part, $desc];
        }

        $assyIplNum = trim((string) ($componentRecord->assy_ipl_num ?? ''));
        $assyPartNumber = trim((string) ($componentRecord->assy_part_number ?? ''));

        if ($assyIplNum !== '') {
            $item = (string) $componentRecord->assy_ipl_num;
        }
        if ($assyPartNumber !== '') {
            $part = (string) $componentRecord->assy_part_number;
        }
        if (($assyIplNum !== '' || $assyPartNumber !== '') && trim((string) ($componentRecord->name ?? '')) !== '') {
            $desc = (string) $componentRecord->name;
        }

        return [$item, $part, $desc];
    }

    private function calcNdtSums(int $workorder_id): array
    {
        $currentWo = Workorder::findOrFail($workorder_id);
        $rows = StdProcess::snapshotComponentsForWorkorder($currentWo, StdProcess::STD_NDT);

        return $this->calcNdtSumsFromFormComponents(
            $this->stdSnapshotRowsToFormComponents($rows)
        );
    }

    private function calcNdtSumsFromFormComponents(array $components): array
    {
        $total = 0;
        $mpi = 0;
        $fpi = 0;

        foreach ($components as $component) {
            $qty = max(0, (int) ($component->qty ?? 0));
            $bucket = $this->resolvePrimaryNdtBucket((string) ($component->process_name ?? ''));

            $total += $qty;

            if ($bucket === 1) {
                $mpi += $qty;
            } elseif ($bucket === 4) {
                $fpi += $qty;
            }
        }

        return ['total' => $total, 'mpi' => $mpi, 'fpi' => $fpi];
    }

    /**
     * A workorder unit may itself be one of the manual's component parts.
     * It belongs to Cat #1 only while that same part is not already listed in a Cat #2 TDR column.
     *
     * @return array{ndt: array{total:int, mpi:int|null, fpi:int|null}, cad: array{total_qty:int, total_components:int}}|null
     */
    private function resolveUnitPartCatOneTotals(Workorder $workorder, $tdrs, $manualComponents): ?array
    {
        // Explicit full-unit/assembly scopes already have authoritative STD totals.
        // A matching head P/N in the IPL does not turn that WO into a single part.
        if ($workorder->modified_scope_part_group_option_id
            || ($workorder->scope_type !== null && $workorder->scope_type !== Unit::SCOPE_COMPONENT)) {
            return null;
        }

        $unitPartNumber = $this->normalizePartNumberForComparison($workorder->unit?->part_number);
        if ($unitPartNumber === '') {
            return null;
        }

        /** @var Component|null $component */
        $component = $manualComponents->first(function (Component $component) use ($unitPartNumber, $workorder): bool {
            return $this->normalizePartNumberForComparison($component->part_number) === $unitPartNumber
                && StdProcess::stdRowEffMatchesUnit(
                    $component->eff_code,
                    (string) ($workorder->unit?->eff_code ?? '')
                );
        });

        if (! $component) {
            return null;
        }

        $isAlreadyInCatTwo = $tdrs->contains(function (Tdr $tdr) use ($unitPartNumber): bool {
            return $tdr->component
                && $this->normalizePartNumberForComparison($tdr->component->part_number) === $unitPartNumber;
        });

        if ($isAlreadyInCatTwo) {
            return [
                'ndt' => ['total' => 0, 'mpi' => null, 'fpi' => null],
                'cad' => ['total_qty' => 0, 'total_components' => 0],
            ];
        }

        $ndt = ['total' => 0, 'mpi' => null, 'fpi' => null];

        if ((bool) $component->ndt_list) {
            $ndtProcess = StdProcess::query()
                ->where('component_id', $component->id)
                ->where('std', StdProcess::STD_NDT)
                ->value('process');
            $bucket = $this->resolvePrimaryNdtBucket((string) ($ndtProcess ?: '1'));

            $ndt['total'] = 1;
            if ($bucket === 4) {
                $ndt['fpi'] = 1;
            } else {
                $ndt['mpi'] = 1;
            }
        }

        $hasCad = (bool) $component->cad_list;

        return [
            'ndt' => $ndt,
            'cad' => [
                'total_qty' => $hasCad ? 1 : 0,
                'total_components' => $hasCad ? 1 : 0,
            ],
        ];
    }

    private function selectedPartGroupPrlRows(Workorder $workorder, $existingRows): array
    {
        $existingComponentIds = collect($existingRows)
            ->map(fn ($row): int => $row instanceof Tdr
                ? (int) ($row->order_component_id ?: $row->component_id)
                : 0)
            ->filter()
            ->all();

        return WorkorderPartGroupSelection::query()
            ->where('workorder_id', $workorder->id)
            ->with(['group.manual:id,number', 'option.component'])
            ->get()
            ->filter(function (WorkorderPartGroupSelection $selection) use ($existingComponentIds): bool {
                if (! $selection->group || ! $selection->option || ! $selection->group->appliesTo(\App\Models\ManualPartGroup::SCOPE_PRL)) {
                    return false;
                }

                if ($selection->option->component_id !== null && ! $selection->option->component) {
                    return false;
                }

                if ($selection->group->behavior === \App\Models\ManualPartGroup::BEHAVIOR_BUNDLE) {
                    return true;
                }

                $componentId = (int) ($selection->option->component_id ?? 0);

                return $componentId <= 0 || ! in_array($componentId, $existingComponentIds, true);
            })
            ->map(function (WorkorderPartGroupSelection $selection): array {
                $option = $selection->option;
                $group = $selection->group;

                return [
                    'receipt_key' => 'selection:'.$selection->id,
                    'manual' => $group->manual?->number,
                    'component' => [
                        'id' => $option->component_id,
                        'name' => $option->component?->name ?: $group->name,
                        'part_number' => $option->part_number,
                        'ipl_num' => $option->ipl_num,
                        'assy_part_number' => null,
                        'assy_ipl_num' => null,
                    ],
                    'qty' => max(1, (int) $selection->qty),
                    'codes' => ['code' => $group->type === \App\Models\ManualPartGroup::TYPE_KIT
                        ? 'KIT'
                        : ($group->type === \App\Models\ManualPartGroup::TYPE_ASSY ? 'ASSY' : 'G')],
                    'po_num' => '',
                    'notes' => $group->code,
                ];
            })
            ->values()
            ->all();
    }

    private function normalizePartNumberForComparison(?string $partNumber): string
    {
        return preg_replace('/[^\pL\pN]+/u', '', mb_strtoupper(trim((string) $partNumber))) ?? '';
    }

    private function resolvePrimaryNdtBucket(string $process): ?int
    {
        if (! preg_match('/\d+/', $process, $matches)) {
            return null;
        }

        $firstNumber = (int) $matches[0];

        return in_array($firstNumber, [1, 4], true) ? $firstNumber : null;
    }

    private function calcCadSumsFromComponents($cad_components)
    {
        return $this->calcStdTotalsFromComponents($cad_components);
    }

    private function calcStdSumsFromComponents($components): array
    {
        return $this->calcStdTotalsFromComponents($components);
    }

    private function calcPaintSumsFromComponents($paint_components): array
    {
        return $this->calcStdTotalsFromComponents($paint_components);
    }

    private function calcCadSums($workorder_id)
    {
        $currentWo = Workorder::findOrFail($workorder_id);
        $rows = StdProcess::snapshotComponentsForWorkorder($currentWo, StdProcess::STD_CAD);

        return $this->calcCadSumsFromComponents(
            $this->stdSnapshotRowsToFormComponents($rows)
        );
    }

    private function calcStdTotalsFromComponents($components): array
    {
        if (empty($components)) {
            return [
                'total_qty' => 0,
                'total_components' => 0,
            ];
        }

        $totalQty = 0;
        $totalComponents = 0;

        foreach ($components as $component) {
            $totalQty += max(0, (int) ($component->qty ?? 0));
            $totalComponents++;
        }

        return [
            'total_qty' => $totalQty,
            'total_components' => $totalComponents,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{total_qty: int, total_components: int}
     */
    private function calcStdTotalsFromRows(array $rows): array
    {
        return [
            'total_qty' => array_sum(array_map(static fn (array $row): int => max(0, (int) ($row['qty'] ?? 0)), $rows)),
            'total_components' => count($rows),
        ];
    }

    private function filterKitComponentsForUnit($components, Workorder $workorder, bool $includeExcluded = false)
    {
        // Supply excludes mismatched EFF; the full KIT form keeps these options
        // for automatic crossouts after shared selection and Kit_E rules.
        return $this->filterComponentsForUnit($components, $workorder)
            ->filter(fn (Component $component): bool => $includeExcluded || StdProcess::stdRowEffMatchesUnit(
                $component->eff_code,
                (string) ($workorder->unit->eff_code ?? '')
            ))
            ->values();
    }

    private function filterComponentsForUnit($components, Workorder $workorder)
    {
        $resolver = app(ManualIplBranchRuleResolver::class);
        $components = app(WorkorderPartScopeResolver::class)
            ->filterComponents(collect($components), $workorder);

        return $components
            ->filter(function (Component $component) use ($resolver, $workorder): bool {
                $manualId = (int) ($component->manual_id ?: ($workorder->unit->manual_id ?? 0));

                return $resolver->allowsComponentForUnit(
                    $workorder->unit,
                    (string) ($component->ipl_num ?? ''),
                    $manualId
                );
            })
            ->values();
    }

    private function workorderForStdPrint($workorderId): Workorder
    {
        $workorder = Workorder::with('instruction')->findOrFail($workorderId);
        abort_unless($workorder->usesStdProcesses(), 403, 'STD Processes are disabled for this work order.');

        return $workorder;
    }

    private function rebuildStdSnapshotForForm(Workorder $workorder): void
    {
        $workorder->loadMissing('unit.manuals');
        app(WorkorderStdProcessItemsService::class)->rebuild($workorder);
    }

    private function usedManualsForWorkorder(Workorder $workorder)
    {
        $manualIds = $workorder->usedManualIds();
        $manualOrder = array_flip($manualIds);

        return Manual::query()
            ->whereIn('id', $manualIds)
            ->get()
            ->sortBy(fn (Manual $manual): int => $manualOrder[(int) $manual->id] ?? PHP_INT_MAX)
            ->values();
    }
}

