<?php

namespace App\Services;

use App\Models\Process;
use App\Models\WoBushing;
use App\Models\WoBushingBatch;
use App\Models\WoBushingLine;
use App\Models\WoBushingProcess;
use App\Support\WoBushingProcessColumnKey;
use Illuminate\Support\Facades\DB;

class WoBushingRelationalSync
{
    public function editState(WoBushing $bushing): array
    {
        $lines = $bushing->lines()->with(['component' => fn ($q) => $q->withTrashed()->with('manual'), 'processes.process.process_name',
            'processes' => fn ($q) => $q->withCount('machiningWorkSteps'),
            'processes.batch' => fn ($q) => $q->withCount('machiningWorkSteps')])->orderBy('id')->get();
        $workorder = $bushing->workorder()->with('unit')->firstOrFail();
        $manualId = (int) $workorder->unit?->manual_id;
        $manualIds = $workorder->usedManualIds();
        // Catalogue changes do not revoke assignments made under the old CMM.
        // Keep them read-only until an explicit, reviewed migration is made.
        $retained = $lines->filter(fn ($line) => !$line->component
            || !in_array((int) $line->component->manual_id, $manualIds, true))->pluck('id')->all();
        $protected = array_values(array_unique(array_merge(
            app(BushingRouteBatches::class)->protectedLineIds($lines), $retained
        )));
        $snapshot = $lines->map(fn ($line) => [$line->getAttributes(),
            $line->processes->sortBy('id')->map(fn ($p) => [$p->getAttributes(), $p->batch?->getAttributes()])->values()->all()])->all();
        return ['lines' => $lines, 'protected' => $protected, 'retained' => $retained,
            'token' => hash('sha256', serialize([$workorder->unit_id, $manualId, $manualIds, $snapshot]))];
    }

    /** @return list<string> */
    private static function stressReliefProcessNames(): array
    {
        return ['Bake (Stress relief)', 'Stress Relief'];
    }

    /**
     * @param  array<string, mixed>  $groupData
     * @return list<array{component_id: int, qty: int, do_not_order: bool, need_processes: bool, processes: array<string, mixed>}>
     */
    private function normalizeGroupRows(array $groupData): array
    {
        $rows = [];

        if (isset($groupData['items']) && is_array($groupData['items'])) {
            foreach ($groupData['items'] as $componentId => $item) {
                if (! is_array($item) || empty($item['selected'])) {
                    continue;
                }

                $needProcesses = ! empty($item['need_processes']);
                $ndtInput = $item['ndt'] ?? [];
                if (is_null($ndtInput) || $ndtInput === '') {
                    $ndtValues = [];
                } elseif (is_array($ndtInput)) {
                    $ndtValues = array_map('intval', $ndtInput);
                } else {
                    $ndtValues = [(int) $ndtInput];
                }

                $rows[] = [
                    'component_id' => (int) $componentId,
                    'codes_id' => empty($item['codes_id']) ? null : (int) $item['codes_id'],
                    'code_supplied' => array_key_exists('codes_id', $item),
                    'qty' => max(1, (int) ($item['qty'] ?? 1)),
                    'do_not_order' => ! empty($item['do_not_order']),
                    'need_processes' => $needProcesses,
                    'processes' => [
                        'machining' => $needProcesses && ! empty($item['machining'] ?? null) ? (int) $item['machining'] : null,
                        'stress_relief' => $needProcesses && ! empty($item['stress_relief'] ?? null) ? (int) $item['stress_relief'] : null,
                        'ndt' => $needProcesses ? $ndtValues : [],
                        'passivation' => $needProcesses && ! empty($item['passivation'] ?? null) ? (int) $item['passivation'] : null,
                        'cad' => $needProcesses && ! empty($item['cad'] ?? null) ? (int) $item['cad'] : null,
                        'anodizing' => $needProcesses && ! empty($item['anodizing'] ?? null) ? (int) $item['anodizing'] : null,
                        'xylan' => $needProcesses && ! empty($item['xylan'] ?? null) ? (int) $item['xylan'] : null,
                    ],
                ];
            }

            return $rows;
        }

        // TODO(legacy bushing create): remove this old grouped payload branch after itemized create/edit has settled.
        if (! isset($groupData['components']) || ! is_array($groupData['components'])) {
            return [];
        }

        $ndtInput = $groupData['ndt'] ?? [];
        if (is_null($ndtInput) || $ndtInput === '') {
            $ndtValues = [];
        } elseif (is_array($ndtInput)) {
            $ndtValues = array_map('intval', $ndtInput);
        } else {
            $ndtValues = [(int) $ndtInput];
        }

        foreach ($groupData['components'] as $componentId) {
            $rows[] = [
                'component_id' => (int) $componentId,
                'codes_id' => empty($groupData['codes'][$componentId]) ? null : (int) $groupData['codes'][$componentId],
                'code_supplied' => array_key_exists($componentId, $groupData['codes'] ?? []),
                'qty' => max(1, (int) ($groupData['qty'] ?? 1)),
                'do_not_order' => ! empty($groupData['do_not_order']),
                'need_processes' => true,
                'processes' => [
                    'machining' => ! empty($groupData['machining'] ?? null) ? (int) $groupData['machining'] : null,
                    'stress_relief' => ! empty($groupData['stress_relief'] ?? null) ? (int) $groupData['stress_relief'] : null,
                    'ndt' => $ndtValues,
                    'passivation' => ! empty($groupData['passivation'] ?? null) ? (int) $groupData['passivation'] : null,
                    'cad' => ! empty($groupData['cad'] ?? null) ? (int) $groupData['cad'] : null,
                    'anodizing' => ! empty($groupData['anodizing'] ?? null) ? (int) $groupData['anodizing'] : null,
                    'xylan' => ! empty($groupData['xylan'] ?? null) ? (int) $groupData['xylan'] : null,
                ],
            ];
        }

        return $rows;
    }

    /**
     * Сохраняет группы из запроса в wo_bushing_lines + wo_bushing_processes.
     *
     * @param  array<string, array<string, mixed>>  $groupBushingsData
     * @return list<array{bushing: int, qty: int, processes: array<string, mixed>}>
     */
    public function syncFromGroupBushings(WoBushing $woBushing, array $groupBushingsData, ?string $draftToken = null, ?callable $validateQuantities = null): array
    {
        $workorderId = (int) $woBushing->workorder_id;

        $bushDataArray = $this->buildBushDataArrayFromGroups($groupBushingsData);

        DB::transaction(function () use ($woBushing, $groupBushingsData, $workorderId, $bushDataArray, $draftToken, $validateQuantities) {
            WoBushing::whereKey($woBushing->id)->lockForUpdate()->firstOrFail();
            $lineIds = $woBushing->lines()->orderBy('id')->lockForUpdate()->pluck('id');
            WoBushingProcess::whereIn('wo_bushing_line_id', $lineIds)->orderBy('id')->lockForUpdate()->get();
            WoBushingBatch::where('workorder_id', $workorderId)->orderBy('id')->lockForUpdate()->get();
            $state = $this->editState($woBushing);
            if ($draftToken !== null && !hash_equals($state['token'], $draftToken)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'group_bushings' => __('Bushing data changed. Reopen the list before saving.'),
                ]);
            }
            // До удаления строк: запомнить party/даты по (component_id × колонка шапки), иначе после Update из модалки теряются batch_id и «Grp».
            $preserveByComponent = [];
            $existingLines = $state['lines'];
            $selectedIds = collect($bushDataArray)->pluck('bushing')->all();
            $existingLines = $existingLines->concat($woBushing->lines()->withoutGlobalScope('selected')
                ->where('selection_active', false)->whereIn('component_id', $selectedIds)
                ->whereNotIn('component_id', $existingLines->pluck('component_id'))
                ->with(['processes.process.process_name', 'processes.batch'])->get());
            $routeBatches = app(BushingRouteBatches::class);
            $protectedIds = array_values(array_unique(array_merge(
                $routeBatches->protectedLineIds($existingLines), $state['retained']
            )));
            $retainedComponents = $existingLines->whereIn('id', $state['retained'])->pluck('component_id')->all();
            $protectedComponents = $existingLines->whereIn('id', $protectedIds)->pluck('component_id')->all();
            if ($validateQuantities) {
                $validateQuantities($existingLines->whereIn('id', $protectedIds)->whereNotIn('id', $state['retained']));
            }
            foreach ($existingLines as $oldLine) {
                if (in_array($oldLine->id, $protectedIds)) continue;
                $cid = (int) $oldLine->component_id;
                foreach ($oldLine->processes as $wp) {
                    $col = WoBushingProcessColumnKey::fromProcess($wp->process);
                    if ($col === 'other') {
                        continue;
                    }
                    if (! isset($preserveByComponent[$cid])) {
                        $preserveByComponent[$cid] = [];
                    }
                    $preserveByComponent[$cid][$col] = [
                        'batch_id' => $wp->batch_id,
                        'repair_order' => $wp->repair_order,
                        'vendor_id' => $wp->vendor_id,
                        'date_start' => $wp->date_start,
                        'date_finish' => $wp->date_finish,
                    ];
                }
            }

            // Keep deselected drafts and their processes for the shared KIT restore.
            $woBushing->lines()->whereNotIn('id', $protectedIds)->whereNotIn('component_id', $selectedIds)
                ->update(['selection_active' => false]);
            $woBushing->lines()->withoutGlobalScope('selected')->whereNotIn('id', $protectedIds)->whereIn('component_id', $selectedIds)->delete();

            $sortOrder = 0;
            foreach ($groupBushingsData as $groupKey => $groupData) {
                if (! is_array($groupData)) {
                    continue;
                }
                foreach ($this->normalizeGroupRows($groupData) as $rowData) {
                    $componentId = (int) $rowData['component_id'];
                    if (in_array($componentId, $retainedComponents, true)) {
                        continue;
                    }
                    if ($draftToken === null && in_array($componentId, $protectedComponents)) {
                        $sortOrder++;
                        continue;
                    }
                    $qty = (int) $rowData['qty'];
                    $processes = $rowData['processes'];

                    $line = WoBushingLine::create([
                        'wo_bushing_id' => $woBushing->id,
                        'workorder_id' => $workorderId,
                        'component_id' => $componentId,
                        'codes_id' => $rowData['code_supplied'] ? $rowData['codes_id']
                            : $existingLines->whereNotIn('id', $protectedIds)->firstWhere('component_id', $componentId)?->codes_id,
                        'qty' => $qty,
                        'qty_remaining' => $qty,
                        'manual_route_number' => $existingLines->firstWhere('component_id', $componentId)?->manual_route_number,
                        'do_not_order' => (bool) $rowData['do_not_order'],
                        'group_key' => is_string($groupKey) ? $groupKey : (string) $groupKey,
                        'sort_order' => $sortOrder++,
                    ]);

                    $attach = function (?int $processId, int $q) {
                        if ($processId) {
                            return [['process_id' => $processId, 'qty' => $q]];
                        }

                        return [];
                    };

                    $rows = array_merge(
                        $attach($processes['machining'] ?? null, $qty),
                        $attach($processes['stress_relief'] ?? null, $qty),
                        $attach($processes['passivation'] ?? null, $qty),
                        $attach($processes['cad'] ?? null, $qty),
                        $attach($processes['anodizing'] ?? null, $qty),
                        $attach($processes['xylan'] ?? null, $qty),
                    );

                    foreach (($processes['ndt'] ?? []) as $ndtPid) {
                        if ($ndtPid > 0) {
                            $rows[] = ['process_id' => $ndtPid, 'qty' => $qty];
                        }
                    }

                    $cid = (int) $componentId;
                    $processCache = [];
                    foreach ($rows as $row) {
                        $pid = (int) $row['process_id'];
                        if (! isset($processCache[$pid])) {
                            $processCache[$pid] = Process::query()->with('process_name')->find($pid);
                        }
                        $process = $processCache[$pid];
                        $col = WoBushingProcessColumnKey::fromProcess($process);

                        $batchId = null;
                        $repairOrder = null;
                        $vendorId = null;
                        $dateStart = null;
                        $dateFinish = null;
                        if ($col !== 'other' && isset($preserveByComponent[$cid][$col])) {
                            $snap = $preserveByComponent[$cid][$col];
                            if (! empty($snap['batch_id'])) {
                                $batchOk = WoBushingBatch::query()
                                    ->where('id', (int) $snap['batch_id'])
                                    ->where('workorder_id', $workorderId)
                                    ->exists();
                                if ($batchOk) {
                                    $batchId = (int) $snap['batch_id'];
                                }
                            }
                            $repairOrder = $snap['repair_order'];
                            $vendorId = $snap['vendor_id'];
                            $dateStart = $snap['date_start'];
                            $dateFinish = $snap['date_finish'];
                        }

                        WoBushingProcess::create([
                            'wo_bushing_line_id' => $line->id,
                            'process_id' => $row['process_id'],
                            'qty' => $row['qty'],
                            'batch_id' => $batchId,
                            'repair_order' => $repairOrder,
                            'vendor_id' => $vendorId,
                            'date_start' => $dateStart,
                            'date_finish' => $dateFinish,
                        ]);
                    }
                }
            }
            $routeBatches->rebuild($woBushing, $state['retained']);
            $selection = app(WorkorderBushingSelection::class);
            $workorder = $woBushing->workorder;
            foreach ($selection->families($workorder) as $key => $family) {
                $ids = $family->pluck('id');
                if ($existingLines->whereIn('component_id', $ids)->isNotEmpty() || $ids->intersect($selectedIds)->isNotEmpty()) {
                    $selection->decide($workorder, $key);
                    \App\Models\WorkorderKitPrlCrossout::where('workorder_id', $workorderId)->where('form_type', 'kit')->whereIn('component_id', $ids)->delete();
                }
            }
        });

        return $bushDataArray;
    }

    /**
     * @param  array<string, array<string, mixed>>  $groupBushingsData
     * @return list<array{bushing: int, qty: int, processes: array<string, mixed>}>
     */
    public function buildBushDataArrayFromGroups(array $groupBushingsData): array
    {
        $bushDataArray = [];
        foreach ($groupBushingsData as $groupData) {
            if (! is_array($groupData)) {
                continue;
            }
            foreach ($this->normalizeGroupRows($groupData) as $rowData) {
                $bushDataArray[] = [
                    'bushing' => (int) $rowData['component_id'],
                    'qty' => (int) $rowData['qty'],
                    'do_not_order' => (bool) $rowData['do_not_order'],
                    'need_processes' => (bool) $rowData['need_processes'],
                    'processes' => $rowData['processes'],
                ];
            }
        }

        return $bushDataArray;
    }

    /**
     * Массив для blade в прежней форме (bushing / qty / processes), только из wo_bushing_lines + wo_bushing_processes.
     *
     * @return array<int, array<string, mixed>>
     */
    public function resolveBushDataForViews(WoBushing $woBushing): array
    {
        if ($woBushing->relationLoaded('lines') ? $woBushing->lines->isNotEmpty() : $woBushing->lines()->exists()) {
            return $this->bushDataFromLines($woBushing);
        }

        return [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function bushDataFromLines(WoBushing $woBushing, bool $includeInactive = false): array
    {
        $query = $woBushing->lines();
        if ($includeInactive) $query->withoutGlobalScope('selected');
        $lines = $query->with(['processes.process.process_name', 'component'])->orderBy('sort_order')->get();

        $out = [];
        foreach ($lines as $line) {
            $processes = [
                'machining' => null,
                'stress_relief' => null,
                'ndt' => [],
                'passivation' => null,
                'cad' => null,
                'anodizing' => null,
                'xylan' => null,
            ];

            foreach ($line->processes as $wp) {
                $p = $wp->process;
                if (! $p || ! $p->process_name) {
                    continue;
                }
                $name = $p->process_name->identityName();
                if (in_array($name, \App\Models\ProcessName::BUSHING_MACHINING_NAMES, true)) {
                    $processes['machining'] = $p->id;
                } elseif (in_array($name, self::stressReliefProcessNames(), true)) {
                    $processes['stress_relief'] = $p->id;
                } elseif (str_starts_with($name, 'NDT') || $name === 'Eddy Current Test' || $name === 'BNI') {
                    $processes['ndt'][] = $p->id;
                } elseif ($name === 'Passivation') {
                    $processes['passivation'] = $p->id;
                } elseif ($name === 'Cad plate') {
                    $processes['cad'] = $p->id;
                } elseif ($name === 'Anodizing') {
                    $processes['anodizing'] = $p->id;
                } elseif ($name === 'Xylan coating') {
                    $processes['xylan'] = $p->id;
                }
            }

            $processes['ndt'] = array_values(array_unique($processes['ndt']));

            $fallbackGroup = $line->component?->bush_ipl_num;
            $groupKey = $line->group_key;
            if ($groupKey === null || $groupKey === '') {
                $groupKey = $fallbackGroup !== null && $fallbackGroup !== ''
                    ? (string) $fallbackGroup
                    : 'no_ipl';
            }

            $out[] = [
                'line_id' => (int) $line->id,
                'bushing' => (int) $line->component_id,
                'codes_id' => $line->codes_id,
                'group_key' => $groupKey,
                'sort_order' => (int) $line->sort_order,
                'qty' => (int) $line->qty,
                'do_not_order' => (bool) $line->do_not_order,
                'need_processes' => $line->processes->isNotEmpty(),
                'processes' => $processes,
            ];
        }

        return $out;
    }

    /**
     * Агрегаты по WO: всего по линиям, остаток, сумма по процессам (сколько «назначено» на каждый process_id).
     *
     * @return array{total_qty: int, qty_remaining: int, by_process_id: array<int, int>}
     */
    public function workorderQuantityStats(int $workorderId): array
    {
        $lineTotals = WoBushingLine::query()
            ->where('workorder_id', $workorderId)
            ->selectRaw('COALESCE(SUM(qty), 0) as total_qty, COALESCE(SUM(qty_remaining), 0) as qty_remaining')
            ->first();

        $byProcess = WoBushingProcess::query()
            ->whereHas('line', fn ($q) => $q->where('workorder_id', $workorderId))
            ->selectRaw('process_id, SUM(qty) as qty')
            ->groupBy('process_id')
            ->pluck('qty', 'process_id')
            ->map(fn ($v) => (int) $v)
            ->all();

        return [
            'total_qty' => (int) ($lineTotals->total_qty ?? 0),
            'qty_remaining' => (int) ($lineTotals->qty_remaining ?? 0),
            'by_process_id' => $byProcess,
        ];
    }

    public function migrateLegacyJsonToRelations(WoBushing $woBushing, bool $overwrite = false): bool
    {
        return false;
    }
}
