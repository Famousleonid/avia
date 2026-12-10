@php
    $processAssignments = $processAssignments ?? [];
    // Bushing table column widths: edit values here when you need to rebalance the table.
    // Mixed units are OK: %, px, rem, etc. This is used by both saved view and create form.
    $bushingTableColumnWidths = $bushingTableColumnWidths ?? [
        'bushing' => '20%',
        'select' => '120px',
        'qty' => 'calc(4ch + .75rem)',
        'machining' => '15%',
        'stress_relief' => '15%',
        'ndt' => '130px',
        'passivation' => '15%',
        'cad' => '13%',
        'anodizing' => '15%',
        'xylan' => '12%',
    ];
@endphp
@if($woBushing && ($linesExist ?? !empty($bushData)))
    @php
        // The saved view follows assignments, not the current CMM's picker.
        $savedComponents = \App\Models\Component::withTrashed()->with('manual')
            ->whereIn('id', collect($bushData)->pluck('bushing'))->get()->keyBy('id');
        $savedProcessIds = collect($bushData)->flatMap(fn ($item) => collect($item['processes'] ?? [])->flatten())
            ->filter()->unique();
        $savedProcesses = \App\Models\Process::with('process_name')->whereIn('id', $savedProcessIds)->get()->keyBy('id');
        $machiningProcessName = \App\Models\ProcessName::whereIdentityNames(\App\Models\ProcessName::BUSHING_MACHINING_NAMES)->orderBy('id')->first();
        $stressReliefProcessName = null;
        $assignedNdtProcessIds = collect($bushData ?? [])
            ->flatMap(fn ($item) => (array) ($item['processes']['ndt'] ?? []))
            ->filter()->unique()->values();
        $ndtProcessName = \App\Models\Process::with('process_name')
            ->whereIn('id', $assignedNdtProcessIds)->orderBy('id')->get()
            ->pluck('process_name')
            ->first(fn ($name) => $name && $name->process_sheet_name === 'NDT'
                && \App\Models\ProcessName::canPrintProcessForm($name));
        $passivationProcessName = \App\Models\ProcessName::whereIdentityName('Passivation')->first();
        $cadProcessName = \App\Models\ProcessName::whereIdentityName('Cad plate')->first();
        $anodizingProcessName = \App\Models\ProcessName::whereIdentityName('Anodizing')->first();
        $xylanProcessName = \App\Models\ProcessName::whereIdentityName('Xylan coating')->first();
        $hasMachiningData = $hasStressReliefData = $hasNdtData = $hasPassivationData = $hasCadData = $hasAnodizingData = $hasXylanData = false;
        foreach ($bushData ?? [] as $bushItem) {
            if (!empty($bushItem['processes']['machining'])) {
                $hasMachiningData = true;
            }
            if (!empty($bushItem['processes']['stress_relief']) && !$stressReliefProcessName) {
                $srProc = \App\Models\Process::find($bushItem['processes']['stress_relief']);
                if ($srProc) {
                    $stressReliefProcessName = \App\Models\ProcessName::find($srProc->process_names_id);
                }
            }
            if (isset($bushItem['processes']['stress_relief']) && !empty($bushItem['processes']['stress_relief'])) {
                $hasStressReliefData = true;
            }
            if (isset($bushItem['processes']['ndt']) && !empty($bushItem['processes']['ndt'])) {
                $hasNdtData = true;
            }
            if (isset($bushItem['processes']['passivation']) && !empty($bushItem['processes']['passivation'])) {
                $hasPassivationData = true;
            }
            if (isset($bushItem['processes']['cad']) && !empty($bushItem['processes']['cad'])) {
                $hasCadData = true;
            }
            if (isset($bushItem['processes']['anodizing']) && !empty($bushItem['processes']['anodizing'])) {
                $hasAnodizingData = true;
            }
            if (isset($bushItem['processes']['xylan']) && !empty($bushItem['processes']['xylan'])) {
                $hasXylanData = true;
            }
        }
        if (!$stressReliefProcessName) {
            $stressReliefProcessName = \App\Models\ProcessName::whereIdentityName('Bake (Stress relief)')->first()
                ?? \App\Models\ProcessName::whereIdentityName('Stress Relief')->first();
        }

        $lineComponentIds = [];
        foreach (($woBushing?->lines ?? collect()) as $line) {
            $lineComponentIds[(int) $line->id] = (int) $line->component_id;
        }

        $batchLabelsByProcess = app(\App\Services\BushingRouteBatches::class)->labels((int) $woBushing->workorder_id);
        $sentLabelsByProcess = [];
        $retLabelsByProcess = [];
        foreach ($batchLabelsByProcess as $pKey => $labels) {
            $ids = array_keys($labels);
            sort($ids, SORT_NUMERIC);
            foreach ($ids as $idx => $idVal) {
                $n = (int) substr($labels[$idVal], 1);
                $sentLabelsByProcess[$pKey][(int) $idVal] = 'sent'.$n;
                $retLabelsByProcess[$pKey][(int) $idVal] = 'Ret('.$n.')';
            }
        }
    @endphp
    <link rel="stylesheet" href="{{ asset('css/bushing-attachments.css') }}?v={{ filemtime(public_path('css/bushing-attachments.css')) }}">
    <style>
        .bushing-view-table {
            table-layout: fixed;
            width: 100%;
            min-width: 100%;
            font-size: 12px;
            line-height: 1.15;
        }
        table.bushing-view-table th,
        table.bushing-view-table td {
            box-sizing: border-box;
            font-weight: 400 !important;
            padding: .12rem .16rem !important;
            vertical-align: middle;
        }
        table.bushing-view-table thead.wo-bush-thead th {
            color: #fff !important;
            font-size: 14px !important;
            font-weight: 400 !important;
            height: 28px;
            line-height: 1.05;
            padding: .3rem .14rem !important;
            white-space: normal;
        }
        table.bushing-view-table thead.wo-bush-thead .bushing-process-subhead th {
            height: 48px;
            min-height: 48px;
            padding-top: .5rem !important;
            padding-bottom: .5rem !important;
        }
        table.bushing-view-table thead th,
        table.bushing-view-table thead th.text-primary,
        table.bushing-view-table thead tr.header-row th {
            font-weight: 400 !important;
        }
        .bushing-view-table tbody td {
            height: 34px;
        }
        table.bushing-view-table col.bushing-col-qty,
        table.bushing-view-table th.bushing-col-qty,
        table.bushing-view-table td.bushing-col-qty {
            width: {{ $bushingTableColumnWidths['qty'] }} !important;
            min-width: {{ $bushingTableColumnWidths['qty'] }} !important;
            max-width: {{ $bushingTableColumnWidths['qty'] }} !important;
        }
        table.bushing-view-table col.bushing-col-ndt,
        table.bushing-view-table th.bushing-col-ndt,
        table.bushing-view-table .bushing-process-ndt {
            width: {{ $bushingTableColumnWidths['ndt'] }} !important;
            min-width: {{ $bushingTableColumnWidths['ndt'] }} !important;
            max-width: {{ $bushingTableColumnWidths['ndt'] }} !important;
        }
        table.bushing-view-table th.bushing-col-qty,
        table.bushing-view-table td.bushing-col-qty,
        table.bushing-view-table th.bushing-col-ndt,
        table.bushing-view-table .bushing-process-ndt {
            box-sizing: border-box;
            overflow: hidden;
            text-overflow: clip;
            white-space: nowrap;
        }
        table.bushing-view-table tbody td.bushing-col {
            font-size: 13px !important;
            line-height: 1.15 !important;
        }
        table.bushing-view-table th.bushing-col-ndt .vendor-select-sm {
            max-width: none !important;
            min-width: 0 !important;
            width: auto !important;
        }
        .bushing-view-table .bushing-col {
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        table.bushing-view-table .bushing-ipl {
            display: inline-block;
            font-size: 12px !important;
            font-weight: 400 !important;
            line-height: 1.05 !important;
        }
        table.bushing-view-table .bushing-part-number {
            font-size: 14px !important;
        }
        .bushing-view-table .vendor-select-sm {
            flex: 1 1 auto;
            min-width: 0;
            max-width: none;
            width: auto !important;
            height: 28px;
            min-height: 28px;
            display: block;
            appearance: none !important;
            -webkit-appearance: none !important;
            -moz-appearance: none !important;
            border: 1px solid #6c757d;
            border-radius: .2rem;
            background-color: #000 !important;
            background-image: none !important;
            color: #fff;
            font-size: 11px !important;
            line-height: 1.15;
            padding: .18rem .25rem !important;
        }
        .bushing-view-table .vendor-select-sm option {
            font-size: 14px !important;
        }
        .bushing-view-table .bushing-form-row {
            flex-wrap: nowrap !important;
            justify-content: stretch !important;
            margin-bottom: 0;
            min-height: 28px;
            width: 100%;
        }
        .bushing-view-table .form-btn {
            flex: 0 0 auto;
            width: auto !important;
            min-width: 32px !important;
            max-width: none !important;
        }
        .bushing-view-table .bushing-form-placeholder {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 auto;
            width: auto !important;
            min-width: 32px !important;
            max-width: none !important;
            font-size: 12px !important;
            line-height: 1.05;
        }
        .bushing-view-table .form-btn,
        .bushing-view-table .js-bushing-batch-label {
            font-size: 12px !important;
            line-height: 1.15;
            min-height: 24px;
            padding: .22rem .28rem !important;
        }
        .bushing-view-table tbody .js-bushing-batch-label {
            line-height: 1.05;
            min-height: 18px;
            padding: .12rem .18rem !important;
        }
        .bushing-subcol-batch, .bushing-subcol-form { vertical-align: middle; }
        .bushing-view-table thead.wo-bush-thead tr:first-child th {
            position: sticky; top: 0; z-index: 12; background: #031e3a;
        }
        .bushing-view-table thead.wo-bush-thead tr:nth-child(2) th {
            position: sticky; top: 28px; z-index: 11; background: #031e3a;
            box-shadow: inset 0 1px 0 rgba(255,255,255,.06);
        }
        .bushing-view-table .bushing-batch-group-checkbox,
        .bushing-view-table .bushing-batch-ungroup-checkbox {
            cursor: pointer;
            flex-shrink: 0;
            height: 13px;
            width: 13px;
        }
        .bushing-view-table th.bushing-subcol-form > .d-flex { overflow: hidden; max-width: 100%; }
        .bushing-view-table .bushing-batch-inner,
        .bushing-view-table thead .d-flex {
            gap: .25rem !important;
        }
        .bushing-table-outer {
            margin-left: -5px;
            margin-right: -5px;
            margin-top: 0;
            max-width: none;
            width: calc(100% + 10px);
        }
        .bushing-table-wrapper {
            display: contents;
            max-height: none !important;
            overflow: visible !important;
            padding-right: 0 !important;
            width: 100%;
        }
    </style>
    <div class="w-100 bushing-table-outer">
        <div class="d-flex justify-content-end mb-1">
            <button type="button" class="btn btn-sm btn-outline-info js-bushing-split"
                    data-url="{{ route('wo_bushings.batches.split', $woBushing) }}"
                    title="Select bushings from one batch, then split them into a separate shipment">Split batch</button>
        </div>
        <script src="{{ asset('js/wo-bushings/split-batch.js') }}?v={{ filemtime(public_path('js/wo-bushings/split-batch.js')) }}"></script>
        <div class="table-wrapper table-scroll-container w-100 bushing-table-wrapper">
            <table class="table-sm table-hover align-middle table-bordered bg-gradient dir-table bushing-view-table w-100">
                <colgroup>
                    <col class="bushing-col-bushing" style="width: {{ $bushingTableColumnWidths['bushing'] }};">
                    <col class="bushing-col-qty" style="width: {{ $bushingTableColumnWidths['qty'] }};">
                    <col style="width: {{ $bushingTableColumnWidths['machining'] }};">
                    <col style="width: {{ $bushingTableColumnWidths['stress_relief'] }};">
                    <col class="bushing-col-ndt" style="width: {{ $bushingTableColumnWidths['ndt'] }};">
                    <col style="width: {{ $bushingTableColumnWidths['passivation'] }};">
                    <col style="width: {{ $bushingTableColumnWidths['cad'] }};">
                    <col style="width: {{ $bushingTableColumnWidths['anodizing'] }};">
                    <col style="width: {{ $bushingTableColumnWidths['xylan'] }};">
                    <col style="width: 128px;">
                </colgroup>
                <thead class="wo-bush-thead" style="background: #031e3a;">
                    <tr class="header-row">
                        <th rowspan="2" class="text-primary text-center align-middle bushing-col">{{ __('Bushings') }}</th>
                        <th rowspan="2" class="text-primary text-center align-middle bushing-col-qty">{{ __('QTY') }}</th>
                        <th class="text-primary text-center">{{ __('Machining') }}</th>
                        <th class="text-primary text-center">{{ __('Stress Relief') }}</th>
                        <th class="text-primary text-center bushing-col-ndt">{{ __('NDT') }}</th>
                        <th class="text-primary text-center">{{ __('Passivation') }}</th>
                        <th class="text-primary text-center">{{ __('CAD') }}</th>
                        <th class="text-primary text-center">{{ __('Anodizing') }}</th>
                        <th class="text-primary text-center">{{ __('Xylan') }}</th>
                        <th rowspan="2" class="text-primary text-center align-middle">Files</th>
                    </tr>
                    <tr class="bushing-process-subhead">
                        @php
                            $headerCells = [
                                ['key' => 'machining', 'vendor' => 'vendor_machining', 'pn' => $machiningProcessName, 'has' => $hasMachiningData],
                                ['key' => 'stress_relief', 'vendor' => 'vendor_stress_relief', 'pn' => $stressReliefProcessName, 'has' => $hasStressReliefData],
                                ['key' => 'ndt', 'vendor' => 'vendor_ndt', 'pn' => $ndtProcessName, 'has' => $hasNdtData],
                                ['key' => 'passivation', 'vendor' => 'vendor_passivation', 'pn' => $passivationProcessName, 'has' => $hasPassivationData],
                                ['key' => 'cad', 'vendor' => 'vendor_cad', 'pn' => $cadProcessName, 'has' => $hasCadData],
                                ['key' => 'anodizing', 'vendor' => 'vendor_anodizing', 'pn' => $anodizingProcessName, 'has' => $hasAnodizingData],
                                ['key' => 'xylan', 'vendor' => 'vendor_xylan', 'pn' => $xylanProcessName, 'has' => $hasXylanData],
                            ];
                        @endphp
                        @foreach($headerCells as $hc)
                            @php
                                $batchLabels = $batchLabelsByProcess[$hc['key']] ?? [];
                                $formHref = null;
                                if ($hc['pn'] && \App\Models\ProcessName::canPrintProcessForm($hc['pn']) && $hc['has'] && !empty($batchLabels)) {
                                    $formHref = route('wo_bushings.processesForm', ['id' => $woBushing->id, 'processNameId' => $hc['pn']->id]);
                                }
                            @endphp
                            <th class="bushing-subcol-batch bushing-col-{{ $hc['key'] }} text-center p-1">
                                @if($woBushing)
                                    <div class="d-flex flex-column gap-1 align-items-stretch">
                                        <div class="d-flex align-items-center justify-content-center gap-1 mt-1 bushing-form-row">
                                            <select class="vendor-select-sm" name="vendor_id" id="{{ $hc['vendor'] }}">
                                                <option style="font-size: 14px;" value="">---</option>
                                                @foreach($vendors as $vendor)
                                                    <option style="font-size: 14px;" value="{{ $vendor->id }}">{{ $vendor->name }}</option>
                                                @endforeach
                                            </select>
                                            @if($formHref)
                                                <a href="{{ $formHref }}"
                                                   target="_blank" class="btn btn-sm btn-outline-warning form-btn"
                                                   data-vendor-select="{{ $hc['vendor'] }}" data-process-key="{{ $hc['key'] }}">{{ __('Form') }}</a>
                                            @else
                                                <span class="text-muted small bushing-form-placeholder">{{ __('Form') }}</span>
                                            @endif
                                        </div>
                                    </div>
                                @else
                                    <span class="text-muted small bushing-form-placeholder">{{ __('Form') }}</span>
                                @endif
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @php
                        $savedBushingsGrouped = collect();
                        foreach($bushData as $bushItem) {
                            if(isset($bushItem['bushing'])) {
                                $hasAnyProcess = !empty(data_get($bushItem, 'processes.machining'))
                                    || !empty(data_get($bushItem, 'processes.stress_relief'))
                                    || !empty(data_get($bushItem, 'processes.ndt'))
                                    || !empty(data_get($bushItem, 'processes.passivation'))
                                    || !empty(data_get($bushItem, 'processes.cad'))
                                    || !empty(data_get($bushItem, 'processes.anodizing'))
                                    || !empty(data_get($bushItem, 'processes.xylan'));

                                if (!$hasAnyProcess) {
                                    continue;
                                }

                                $component = $savedComponents->get($bushItem['bushing']);
                                if($component) {
                                    $groupKey = $bushItem['group_key'] ?? null;
                                    if ($groupKey === null || $groupKey === '') {
                                        $groupKey = $component->bush_ipl_num ?: 'no_ipl';
                                    } elseif ($groupKey === 'No Bush IPL Number') {
                                        $groupKey = 'no_ipl';
                                    }
                                    $groupKey = $component->manual_id.'|'.$groupKey;
                                    if(!$savedBushingsGrouped->has($groupKey)) { $savedBushingsGrouped[$groupKey] = collect(); }
                                    $ndtValue = data_get($bushItem, 'processes.ndt', []);
                                    if (is_null($ndtValue)) { $ndtValue = []; } elseif (!is_array($ndtValue)) { $ndtValue = [$ndtValue]; }
                                    $savedBushingsGrouped[$groupKey]->push([
                                        'component' => $component,
                                        'line_id' => (int) ($bushItem['line_id'] ?? 0),
                                        'sort_order' => (int) ($bushItem['sort_order'] ?? 0),
                                        'data' => [
                                            'qty' => $bushItem['qty'] ?? 1,
                                            'machining' => data_get($bushItem, 'processes.machining'),
                                            'stress_relief' => data_get($bushItem, 'processes.stress_relief'),
                                            'ndt' => $ndtValue,
                                            'passivation' => data_get($bushItem, 'processes.passivation'),
                                            'cad' => data_get($bushItem, 'processes.cad'),
                                            'anodizing' => data_get($bushItem, 'processes.anodizing'),
                                            'xylan' => data_get($bushItem, 'processes.xylan'),
                                        ]
                                    ]);
                                }
                            }
                        }
                        $savedBushingsGrouped = $savedBushingsGrouped->map(function ($groupRows) {
                            return $groupRows->sort(function ($left, $right) {
                                $iplCompare = \App\Models\StdProcess::compareIplValues(
                                    (string) ($left['component']->ipl_num ?? ''),
                                    (string) ($right['component']->ipl_num ?? '')
                                );

                                if ($iplCompare !== 0) {
                                    return $iplCompare;
                                }

                                $partCompare = strnatcasecmp(
                                    (string) ($left['component']->part_number ?? ''),
                                    (string) ($right['component']->part_number ?? '')
                                );

                                return $partCompare !== 0
                                    ? $partCompare
                                    : ((int) ($left['line_id'] ?? 0)) <=> ((int) ($right['line_id'] ?? 0));
                            })->values();
                        })->sort(function ($leftGroup, $rightGroup) {
                            $left = $leftGroup->first();
                            $right = $rightGroup->first();

                            return \App\Models\StdProcess::compareIplValues(
                                (string) ($left['component']->ipl_num ?? ''),
                                (string) ($right['component']->ipl_num ?? '')
                            );
                        });
                    @endphp
                    @foreach($savedBushingsGrouped->groupBy(fn ($family) => $family->first()['component']->manual_id, true) as $manualFamilies)
                        @include('admin.wo_bushings.partials.manual-heading', [
                            'headingManual' => $manualFamilies->first()->first()['component']->manual,
                            'headingColumns' => 10,
                        ])
                    @foreach($manualFamilies as $groupKey => $savedBushings)
                        @foreach($savedBushings as $savedBushing)
                            @php
                                $component = $savedBushing['component'];
                                $lineId = (int) ($savedBushing['line_id'] ?? 0);
                                $data = $savedBushing['data'];
                                $assignments = $lineId > 0 ? ($processAssignments[$lineId] ?? []) : [];
                                $machiningProcess = $savedProcesses->get($data['machining'] ?? null);
                                $stressReliefProcess = $savedProcesses->get($data['stress_relief'] ?? null);
                                $ndtIds = isset($data['ndt']) ? (array)$data['ndt'] : [];
                                $ndtNames = [];
                                $ndtDetails = [];
                                foreach ($ndtIds as $ndtId) {
                                    $ndtProc = $savedProcesses->get($ndtId);
                                    if ($ndtProc) {
                                        $ndtNames[] = $ndtProc->process_name->name;
                                        $ndtDetails[] = $ndtProc->process_name->name.': '.$ndtProc->process;
                                    }
                                }
                                $passivationProcess = $savedProcesses->get($data['passivation'] ?? null);
                                $cadProcess = $savedProcesses->get($data['cad'] ?? null);
                                $anodizingProcess = $savedProcesses->get($data['anodizing'] ?? null);
                                $xylanProcess = $savedProcesses->get($data['xylan'] ?? null);
                            @endphp
                            <tr>
                                <td class="bushing-col"><span class="bushing-ipl">{{ $component->ipl_num }}</span> —
                                    <span class="text-muted bushing-part-number">{{ $component->part_number }}</span>
                                    @if((int) $component->manual_id !== (int) $current_wo->unit->manual_id)
                                        <div class="small text-warning">{{ __('Saved under') }} {{ $component->manual?->number }}</div>
                                    @endif
                                </td>
                                <td class="text-center bushing-col-qty">{{ $data['qty'] ?? '-' }}</td>
                                @include('admin.wo_bushings.partials.bushing-process-cells', [
                                    'component' => $component,
                                    'processKey' => 'machining',
                                    'process' => $machiningProcess,
                                    'assignment' => $assignments['machining'] ?? null,
                                    'detailTitle' => $machiningProcess ? trim((string) $machiningProcess->process) : '',
                                    'batchLabel' => $batchLabelsByProcess['machining'][(int) (($assignments['machining']['batch_id'] ?? 0))] ?? 'B',
                                    'sentLabelsByProcess' => $sentLabelsByProcess,
                                    'retLabelsByProcess' => $retLabelsByProcess,
                                ])
                                @include('admin.wo_bushings.partials.bushing-process-cells', [
                                    'component' => $component,
                                    'processKey' => 'stress_relief',
                                    'process' => $stressReliefProcess,
                                    'assignment' => $assignments['stress_relief'] ?? null,
                                    'detailTitle' => $stressReliefProcess ? trim((string) $stressReliefProcess->process) : '',
                                    'batchLabel' => $batchLabelsByProcess['stress_relief'][(int) (($assignments['stress_relief']['batch_id'] ?? 0))] ?? 'B',
                                    'sentLabelsByProcess' => $sentLabelsByProcess,
                                    'retLabelsByProcess' => $retLabelsByProcess,
                                ])
                                @include('admin.wo_bushings.partials.bushing-process-cells', [
                                    'component' => $component,
                                    'processKey' => 'ndt',
                                    'process' => null,
                                    'ndtNames' => $ndtNames,
                                    'assignment' => $assignments['ndt'] ?? null,
                                    'detailTitle' => implode(' / ', $ndtDetails),
                                    'batchLabel' => $batchLabelsByProcess['ndt'][(int) (($assignments['ndt']['batch_id'] ?? 0))] ?? 'B',
                                    'sentLabelsByProcess' => $sentLabelsByProcess,
                                    'retLabelsByProcess' => $retLabelsByProcess,
                                ])
                                @include('admin.wo_bushings.partials.bushing-process-cells', [
                                    'component' => $component,
                                    'processKey' => 'passivation',
                                    'process' => $passivationProcess,
                                    'assignment' => $assignments['passivation'] ?? null,
                                    'detailTitle' => $passivationProcess ? trim((string) $passivationProcess->process) : '',
                                    'batchLabel' => $batchLabelsByProcess['passivation'][(int) (($assignments['passivation']['batch_id'] ?? 0))] ?? 'B',
                                    'sentLabelsByProcess' => $sentLabelsByProcess,
                                    'retLabelsByProcess' => $retLabelsByProcess,
                                ])
                                @include('admin.wo_bushings.partials.bushing-process-cells', [
                                    'component' => $component,
                                    'processKey' => 'cad',
                                    'process' => $cadProcess,
                                    'assignment' => $assignments['cad'] ?? null,
                                    'detailTitle' => $cadProcess ? trim((string) $cadProcess->process) : '',
                                    'batchLabel' => $batchLabelsByProcess['cad'][(int) (($assignments['cad']['batch_id'] ?? 0))] ?? 'B',
                                    'sentLabelsByProcess' => $sentLabelsByProcess,
                                    'retLabelsByProcess' => $retLabelsByProcess,
                                ])
                                @include('admin.wo_bushings.partials.bushing-process-cells', [
                                    'component' => $component,
                                    'processKey' => 'anodizing',
                                    'process' => $anodizingProcess,
                                    'assignment' => $assignments['anodizing'] ?? null,
                                    'detailTitle' => $anodizingProcess ? trim((string) $anodizingProcess->process) : '',
                                    'batchLabel' => $batchLabelsByProcess['anodizing'][(int) (($assignments['anodizing']['batch_id'] ?? 0))] ?? 'B',
                                    'sentLabelsByProcess' => $sentLabelsByProcess,
                                    'retLabelsByProcess' => $retLabelsByProcess,
                                ])
                                @include('admin.wo_bushings.partials.bushing-process-cells', [
                                    'component' => $component,
                                    'processKey' => 'xylan',
                                    'process' => $xylanProcess,
                                    'assignment' => $assignments['xylan'] ?? null,
                                    'detailTitle' => $xylanProcess ? trim((string) $xylanProcess->process) : '',
                                    'batchLabel' => $batchLabelsByProcess['xylan'][(int) (($assignments['xylan']['batch_id'] ?? 0))] ?? 'B',
                                    'sentLabelsByProcess' => $sentLabelsByProcess,
                                    'retLabelsByProcess' => $retLabelsByProcess,
                                ])
                                @include('admin.wo_bushings.partials.attachments', ['component' => $component])
                            </tr>
                        @endforeach
                    @endforeach
                    @endforeach
                    @if($savedBushingsGrouped->isEmpty())
                        <tr>
                            <td colspan="10" class="text-center text-muted py-3">
                                {{ __('No bushing processes selected.') }}
                            </td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>
    </div>
@elseif($bushings->flatten()->count() > 0)
    @include('admin.wo_bushings.partials.create-form', [
        'embed' => true,
        'bushingTableColumnWidths' => $bushingTableColumnWidths,
    ])

@else
    <div class="text-center mt-5">
        <h3 class="text-muted">{{__('No Bushings Available')}}</h3>
        <p class="text-muted">{{__('No components with "Is Bush" marked are found for this manual.')}}</p>
    </div>
@endif
