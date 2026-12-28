@php
    $printMarkFormKey = 'traveler';
    $workOrderNumber = filled($current_wo->number) ? 'W'.$current_wo->number : '';
    $printableProcessRows = $tdrProcesses->reject(fn ($row) => $row->processName?->hasIdentity('EC'));
    $figureWarnings = \App\Services\TravelerProcessTemplates::figureWarningsForProcesses($printableProcessRows);
@endphp
@php
    $formConfig = $formConfig ?? config('process_forms.travel-form', config('process_forms.tdr-processes'));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    @include('partials.user-scoped-storage')
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Traveler</title>
    <link rel="stylesheet" href="{{asset('assets/Bootstrap 5/bootstrap.min.css')}}">

    <style>
        :root {
            /* Same Letter-landscape content width in the preview and on paper. */
            --traveler-sheet-width: 263.4mm;
            --screen-container-max-width: {{ (int) ($formConfig['container_max_width'] ?? 960) }}px;
            --screen-container-padding: 5px;
            --screen-container-margin-left: 10px;
            --screen-container-margin-right: 10px;
            --print-page-margin: 8mm;
            --print-container-max-width: 100%;
            --print-container-padding: 0;
            --print-container-margin-left: 0;
            --print-container-margin-right: 0;
            --print-footer-font-size: 12px;
            --component-name-font-size: 16px;
            --other-table-data-font-size: 13px;
            --traveler-table-header-font-size: 12px;
        }

        body {
            margin: 0;
            padding: 0;
            font-family: "Times New Roman", serif;
            font-size: 16px;
            line-height: 1.2;
        }

        .container-fluid {
            width: var(--traveler-sheet-width);
            max-width: none;
            height: auto;
            padding: 0;
            margin-left: var(--screen-container-margin-left, 10px);
            margin-right: var(--screen-container-margin-right, 10px);
        }

        footer {
            width: 100%;
            margin-top: 0;
            font-size: var(--print-footer-font-size, 12px);
        }
        footer > .row { margin: 0; padding: 2px 0 !important; }

        .parent {
            font-size: var(--component-name-font-size, 16px);
        }

        .table {
            font-size: var(--other-table-data-font-size, 13px);
        }

        @media print {
            /* Фиксированный размер страницы Letter в альбомной ориентации (11 x 8.5 дюймов = 279.4 x 215.9 мм) */
            @page {
                size: letter landscape;
                margin: var(--print-page-margin, 8mm);
                padding: 0;
            }

            /* Сброс всех отступов и полей для консистентности */
            * {
                -webkit-print-color-adjust: exact !important;
                color-adjust: exact !important;
                print-color-adjust: exact !important;
            }

            /* Let the printed document follow its content instead of reserving a full extra page height. */
            html, body {
                width: var(--print-body-width, 100%) !important;
                height: auto !important;
                margin: 0 !important;
                padding: 0 !important;
                font-size: 16px !important; /* Фиксированный размер шрифта */
                line-height: 1.2 !important;
            }

            /* Контейнер с фиксированной шириной */
            .container-fluid {
                width: var(--traveler-sheet-width) !important;
                max-width: none !important;
                margin-left: var(--print-container-margin-left, 0) !important;
                margin-right: var(--print-container-margin-right, 0) !important;
                padding: var(--print-container-padding, 0) !important;
                height: auto !important;
            }

            /* Отключаем разрывы страниц внутри элементов */
            h1, h2, h3, h4, h5, h6, p {
                page-break-inside: avoid !important;
            }

            /* Скрываем ненужные элементы при печати */
            .no-print {
                display: none !important;
            }

            /* Keep the form revision in document flow; never cover a process row. */
            footer {
                position: static !important;
                break-inside: avoid;
                margin-top: 0 !important;
                width: var(--print-footer-width, 100%) !important;
                max-width: 27cm !important;
                text-align: center !important;
                font-size: var(--print-footer-font-size, 12px) !important;
                background-color: #fff !important;
                padding: var(--print-footer-padding, 2pt) !important;
            }

            /* Обрезка контента и размещение на одной странице */
            .container {
                max-height: none !important;
                overflow: visible !important;
            }

            /* Фиксированные размеры для таблиц */
            table {
                width: 100% !important;
                border-collapse: collapse !important;
                font-size: var(--other-table-data-font-size, 13px) !important;
            }

            /* Убираем градиенты и тени при печати */
            .bg-gradient {
                background: #fff !important;
            }

        }

        .border-all {
            border: 1px solid black;
        }
        .border-all-b {
            border: 2px solid black;
        }

        .border-l-t-r {
            border-left: 1px solid black;
            border-top: 1px solid black;
            border-right: 1px solid black;
        }
        .border-l-b-r {
            border-left: 1px solid black;
            border-bottom: 1px solid black;
            border-right: 1px solid black;
        }
        .border-lll-b-r {
            border-left: 8px  solid lightgrey;
            border-bottom: 1px solid black;
            border-right: 1px solid black;
        }
        .border-b-r {
            border-bottom: 1px solid black;
            border-right: 1px solid black;
        }
        .border-l-b-rrr {
            border-left: 1px solid black;
            border-bottom: 1px solid black;
            border-right: 5px solid black;
        }
        .border-l-b {
            border-left: 1px solid black;
            border-bottom: 1px solid black;

        }
        .border-t-r {
            border-top: 1px solid black;
            border-right: 1px solid black;
        }
        .border-t-b {
            border-top: 1px solid black;
            border-bottom: 1px solid black;
        }
        .border-l-t-b {
            border-left: 1px solid black;
            border-top: 1px solid black;
            border-bottom: 1px solid black;
        }
        .border-ll-bb {
            border-left: 2px solid black;
            border-bottom: 2px solid black;

        }
        .border-ll-bb-rr {
            border-left: 2px solid black;
            border-bottom: 2px solid black;
            border-right: 2px solid black;
        }
        .border-bb {
            border-bottom: 2px solid black;
        }
        .border-b {
            border-bottom: 1px solid black;
        }
        .border-t-r-b {
            border-top: 1px solid black;
            border-right: 1px solid black;
            border-bottom: 1px solid black;
        }
        .border-r-b {

            border-right: 1px solid black;
            border-bottom: 1px solid black;
        }
        .text-center {
            text-align: center;

        }

        .text-black {
            color: #000;
        }

        /*.p-1, .p-2, .p-3, .p-4 {*/
        /*    padding: 0.25rem;*/
        /*    padding: 0.5rem;*/
        /*    padding: 0.75rem;*/
        /*    padding: 1rem;*/
        /*}*/

        .topic-header {
            width: 100px;
        }

        .topic-content {
            width: 600px;
        }

        .topic-content-2 {
            width: 701px;
        }

        .hrs-topic, .trainer-init {
            width: 100px;
        }
        .hrs-topic-1,.trainer-init-1 {
            width: 98px;
        }
        .trainer-init-1 {
            width: 99px;
        }
        .fs-7 {
            font-size: 12px; /* или любое другое подходящее значение */
        }
        .fs-75 {
            font-size: 0.75rem; /* или любое другое подходящее значение */
        }
        .fs-8 {
            font-size: 0.8rem; /* или любое другое подходящее значение */
        }
        .fs-9 {
            font-size: 0.9rem; /* или любое другое подходящее значение */
        }
        .fs-4 {
            font-size: 12px; /* или любое другое подходящее значение */
        }

        .details-row {
            display: flex;
            align-items: center; /* Выравнивание элементов по вертикали */
            height: 36px; /* Фиксированная высота строки */
        }
        .details-cell {
            flex-grow: 1; /* Позволяет колонкам растягиваться и занимать доступное пространство */
            display: flex;
            justify-content: center; /* Центрирование содержимого по горизонтали */
            align-items: center; /* Центрирование содержимого по вертикали */
            border: 1px solid black; /* Границы для наглядности */
        }
        .check-icon {
            width: 24px; /* Меньший размер изображения */
            height: auto;
            margin: 0 5px; /* Отступы вокруг изображения */
        }





        .parent {
            display: grid;
            grid-template-columns:
            6% 12% 12% 42% 6% 22%;
        }
        .table {
            text-align: center;
        }

        .traveler-subtitle,
        .parent > div {
            font-size: var(--component-name-font-size, 16px);
        }

        .traveler-process-table td {
            font-size: var(--other-table-data-font-size, 13px) !important;
        }

        .traveler-process-table .traveler-table-header {
            font-size: var(--traveler-table-header-font-size, 12px) !important;
        }


        /* A real table paginates as whole rows and repeats its headings. */
        .traveler-form-content { display: block; }
        .traveler-process-table { display: table; table-layout: fixed; width: 100%; margin-bottom: 0; }
        .traveler-process-table td { height: 36px; vertical-align: middle; padding: 3px; overflow-wrap: anywhere; }
        .traveler-process-table td.div2 { font-size: 14px !important; }
        .traveler-document-header .parent > .div1 { white-space: nowrap; }
        /* Preserve intentional newlines, not imported runs of alignment spaces. */
        .traveler-process-table .process-specification { white-space: pre-line; overflow-wrap: anywhere; }
        .traveler-process-table .operation-list { margin: 0; padding-inline-start: 1.4em; text-align: left; }
        .traveler-process-table .operation-list li + li { margin-top: 0.2em; }
        .traveler-process-table td.div3,
        .traveler-process-table .process-description { font-size: 14px !important; line-height: 1.15; text-align: left; }
        .traveler-process-table tr { break-inside: avoid; page-break-inside: avoid; }
        /* Outline only the selected Traveler; keep the internal grid thin. */
        .traveler-process-table tr.traveler-selected > td { border-top: 3px solid #000; }
        .traveler-process-table tr.traveler-selected + tr.traveler-selected > td { border-top-width: 1px; }
        .traveler-process-table tr.traveler-selected > td:first-child { border-left: 3px solid #000; }
        .traveler-process-table tr.traveler-selected > td:last-child { border-right: 3px solid #000; }
        .traveler-process-table tr.traveler-selected:not(:has(+ tr.traveler-selected)) > td { border-bottom: 3px solid #000; }
        .traveler-process-table thead { display: table-header-group; break-inside: avoid; }
        .traveler-process-table tfoot { display: table-footer-group; break-inside: avoid; }
        .traveler-process-table td.traveler-document-footer {
            height: auto;
            padding: 6px 0 0;
            border: 0;
            box-shadow: none;
            background: #fff;
        }
        .traveler-process-table td.traveler-document-header {
            padding: 0 0 8px;
            border: 0;
            background: transparent;
            box-shadow: none;
        }
        .traveler-document-header > .row { margin: 0; }
        .traveler-heading { position: relative; width: 100%; padding: 8px 0; display: grid; grid-template-columns: 180px 1fr 180px; }
        .traveler-heading-logo { grid-area: 1 / 1 / 3 / 2; align-self: start; width: 180px; height: auto; }
        .traveler-heading .traveler-title { grid-area: 1 / 1 / 2 / 4; }
        .traveler-heading .traveler-subtitle { grid-area: 2 / 1 / 3 / 4; }
        .traveler-heading .traveler-title { margin: 0 0 3px !important; padding: 0 !important; font-size: 24px !important; line-height: 1.15; text-align: center; }
        .traveler-heading .traveler-subtitle { margin: 0; font-size: 16px; line-height: 1.2; text-align: center; }
        .traveler-process-table .traveler-table-header { font-size: 12px !important; }
        @media print {
            .container-fluid > .row { display: block; margin: 0; }
            .container-fluid > .row > .col-4 { float: left; }
            .container-fluid > .row > .col-8 { margin-left: 33.333%; }
            .traveler-document-header > .row { display: block; }
            .traveler-document-header > .row > .col-4 { float: left; }
            .traveler-document-header > .row > .col-8 { margin-left: 33.333%; }
            .traveler-process-table { break-inside: auto !important; page-break-inside: auto !important; margin-bottom: 0 !important; }
            .container-fluid { padding-bottom: 0 !important; }
            footer > .row { margin: 0; padding: 2px 0 !important; }
        }
    </style>
</head>
<body>
@include('shared.print-mark.qr', [
    'printMarkWorkorder' => $current_wo ?? null,
    'printMarkLabel' => ($travelerGroup ?? 0) > 0 ? 'T' . (int) $travelerGroup : null,
    'printMarkQrTop' => '1mm',
    'printMarkQrRight' => '2mm',
    'printMarkQrPrintTop' => '0',
    'printMarkQrPrintRight' => '2mm',
    'printMarkQrScreenPlacement' => 'page',
    'printMarkQrHostSelector' => '.container-fluid',
    'printMarkQrPageRight' => '4mm',
])
<div class="text-start m-3 no-print">
    <button class="btn btn-outline-primary" type="button" data-traveler-print-button>Print Form</button>
    <button class="btn btn-secondary ms-2" type="button" data-bs-toggle="modal" data-bs-target="#printSettingsModal">⚙️ Print Settings</button>
    @if(!empty($figPagesHtml))
        <label class="ms-3" style="cursor:pointer">
            <input type="checkbox" class="form-check-input" id="includeFigChk" checked>
            {{ __('Print with Fig.') }} ({{ count($figPagesHtml) }})
        </label>
    @endif
</div>

@if($figureWarnings !== [])
    <div class="alert alert-warning m-3 no-print" role="status">
        <strong>Traveler can be printed. Please check the missing FIG references:</strong>
        <ul class="mb-0">
            @foreach($figureWarnings as $warning)
                <li>{{ $warning }}</li>
            @endforeach
        </ul>
    </div>
@endif
<div class="container-fluid">
    <div class="traveler-form-content">
<table class="table mt-2 traveler-process-table"><colgroup><col style="width:4%"><col style="width:14%"><col style="width:35%"><col style="width:10%"><col style="width:14%"><col style="width:10%"><col style="width:5.5%"><col style="width:7.5%"></colgroup><thead>
    <tr><td colspan="8" class="traveler-document-header"><div class="row">
        <div class="traveler-heading">
            <img class="traveler-heading-logo" src="{{ asset('img/icons/AT_logo-rb.svg') }}" alt="Logo">
            <h4 class="text-black traveler-title"><strong>PART TRAVELER</strong></h4>
            <p class="traveler-subtitle">(This document must accompany the part and must be returned to the originator)</p>
        </div>

        <div class="parent">
            <div class="div1" style="text-align: end"> <strong>WO No.</strong></div>
            <div class="div2 border-b" style="text-align: center">{{ $workOrderNumber }}</div>
            <div class="div3" style="text-align: end"> <strong>Description</strong></div>
            <div class="div4 border-b ps-2"> {{ $current_tdr->component->name }} ( {{ $current_tdr->component->ipl_num }})</div>
            <div class="div5" style="text-align: end"> <strong>P/N</strong></div>
            <div class="div6 border-b ps-2">{{ $current_tdr->component->part_number }}</div>
            <div class="div7" style="text-align: end"> <strong>CMM</strong></div>
            <div class="div8 border-b" style="text-align: center">{{ format_cmm_number($manual->number) }}</div>
            <div class="div9" style="text-align: end"> <strong>Repair No.</strong></div>
            <div class="div10 border-b ps-2">{{ $repairNum ?? 'N/A' }}</div>
            <div class="div11" style="text-align: end"> <strong>S/N</strong></div>
            <div class="div12 border-b ps-2" >{{ $current_tdr->serial_number }}</div>
        </div>

    </div></td></tr>
            <tr><td class="div1 border-all traveler-table-header" style="min-height: 36px;  align-content: center"></td>
            <td class="div2 border-t-r-b traveler-table-header" style="min-height: 36px;  align-content: center"> <strong>Task require</strong>d</td>
            <td class="div3 border-t-r-b traveler-table-header" style="min-height: 36px;  align-content: center"> <strong>Process</strong></td>
            <td class="div4 border-t-r-b traveler-table-header" style="min-height: 36px;  align-content: center"> <strong>RO No.</strong></td>
            <td class="div5 border-t-r-b traveler-table-header" style="min-height: 36px;  align-content: center"> <strong>Vendor Name</strong></td>
            <td class="div6 border-t-r-b traveler-table-header" style="min-height: 36px;  align-content: center"> <strong>Date
                    completed</strong></td>
            <td class="div7 border-t-r-b traveler-table-header" style="min-height: 36px; padding-left: 0; padding-right: 0; align-content: center"> <strong style="white-space: nowrap">Vendor<br>stamp</strong></td>
            <td class="div8 border-t-r-b traveler-table-header" style="min-height: 36px;  align-content: center"> <strong>Note</strong></td></tr></thead><tbody>

            @php
                $dateRows = 0;
                $processLines = [];
                $specificationsById = $proces->keyBy('id');
                foreach ($printableProcessRows as $tp) {
                    // Legacy inspection rows have no catalogue process and are hidden
                    // in TDR. The Traveler already prints its boundary inspections.
                    if (!$tp->processName && preg_match('/\binspection\s+stage\s*:\s*(outgoing|receiving)\b/i', (string) $tp->description)) {
                        continue;
                    }
                    $processNameLine = $tp->processName?->name ?? 'N/A';
                    $processData = \App\Models\TdrProcess::normalizeStoredProcessIds($tp->processes);
                    $inTravelerLine = (bool) $tp->in_traveler;
                    $isMachining = \App\Models\ProcessName::isMachiningPrintedForm($tp->processName);
                    $specificationGroups = $isMachining ? [$processData ?: [null]] : array_chunk($processData ?: [null], 1);
                    foreach ($specificationGroups as $specificationIds) {
                        $processLines[] = [
                            'tp' => $tp,
                            'processName' => $processNameLine,
                            'specificationIds' => $specificationIds,
                            'inTraveler' => $inTravelerLine,
                        ];
                    }
                }
                // Match SortableHandler::assembleTravelerBlocks in TDR: a Traveler
                // is one block anchored at its first visible row, even when old
                // sort_order values interleave its members with standalone work.
                $travelerBlocks = collect($processLines)->filter(fn ($line) => $line['inTraveler'])
                    ->groupBy(fn ($line) => (int) ($line['tp']->traveler_group ?: 1));
                $groupVendors = $travelerBlocks->map(fn ($block) => $block->first()['tp']->vendor?->name ?? '');
                $printedGroups = [];
                $processLines = collect($processLines)->flatMap(function ($line) use ($travelerBlocks, &$printedGroups) {
                    if (!$line['inTraveler']) return [$line];
                    $group = (int) ($line['tp']->traveler_group ?: 1);
                    if (isset($printedGroups[$group])) return [];
                    $printedGroups[$group] = true;
                    return $travelerBlocks[$group]->all();
                })->values()->all();
                $prevTraveler = null;
                $previousTravelerGroup = null;
                $previousSelectedTraveler = false;
                $previousIsOutgoingInspection = false;
                $inspectionStage = static function ($process): ?string {
                    $names = array_map(static fn ($name) => strtolower(trim($name)), [
                        $process->processName?->name ?? '', $process->processName?->identityName() ?? '',
                    ]);
                    $isInspection = count(array_intersect($names, ['inspect', 'outcoming inspection', 'outgoing inspection', 'receiving inspection'])) > 0;
                    if ($isInspection && preg_match('/\binspection\s+stage\s*:\s*(receiving|outgoing)\b/i', (string) $process->description, $stage)) {
                        return strtolower($stage[1]);
                    }
                    if (in_array('receiving inspection', $names, true)) {
                        return 'receiving';
                    }
                    return array_intersect($names, ['outcoming inspection', 'outgoing inspection']) ? 'outgoing' : null;
                };
                $receivingInspectionRenderedForBlock = false;
            @endphp

            @foreach($processLines as $line)
                @php
                    $tp = $line['tp'];
                    $processName = $line['processName'];
                    $inTraveler = $line['inTraveler'];
                    $selectedTravelerLine = $inTraveler && (($travelerGroup ?? 0) <= 0 || (int) ($tp->traveler_group ?: 1) === (int) $travelerGroup);
                    $currentTravelerGroup = $inTraveler ? (int) ($tp->traveler_group ?: 1) : null;
                    $startsTravelerBlock = $inTraveler && $currentTravelerGroup !== $previousTravelerGroup;
                    $specificationIds = $line['specificationIds'];
                    $hasOperationList = count($specificationIds) > 1;
                    // A merged Machining (EC) row can retain AT specifications. For older
                    // rows without an EC catalogue specification, use the saved row flag.
                    $hasEcSpecifications = $tp->processName?->hasIdentity('Machining (EC)')
                        && collect($specificationIds)->contains(fn ($id) => $id !== null
                            && (int) $specificationsById->get($id)?->process_names_id === (int) $tp->process_names_id);
                    $rowVendorNamesForOperations = array_map(
                        fn ($id) => $rowVendorNames[$tp->id][$id] ?? $rowVendorNames[$tp->id][0] ?? $tp->vendor?->name ?? '',
                        $specificationIds
                    );
                    if ($inTraveler) {
                        $printVendor = $selectedTravelerLine && filled($vendorName)
                            ? $vendorName
                            : $groupVendors->get($currentTravelerGroup);
                    } else {
                        $printVendor = $rowVendorNamesForOperations[0];
                        if (blank($printVendor) && $tp->processName?->hasIdentity(['Machining (AT)', 'Stress Relief'])) {
                            $printVendor = 'AT';
                        }
                    }
                    $multipleVendors = !$inTraveler && count(array_unique($rowVendorNamesForOperations)) > 1;
                    $isAt = !$multipleVendors && in_array(strtolower(trim($printVendor)), ['at', 'aviatechnik corporation'], true);
                    $normalizedProcessName = strtoupper($tp->processName?->identityName() ?? '');
                    $currentInspectionStage = $inspectionStage($tp);
                    $currentIsOutgoingInspection = $currentInspectionStage === 'outgoing';
                    $isNdt6TravelerLine = $inTraveler && (
                        str_starts_with($normalizedProcessName, 'NDT-6')
                        || $normalizedProcessName === 'EDDY CURRENT TEST'
                    );
                @endphp

                @if($prevTraveler === true && $currentTravelerGroup !== $previousTravelerGroup && !$receivingInspectionRenderedForBlock)
                    @php
                        $dateRows++;
                        $receivingInspectionRenderedForBlock = true;
                    @endphp
                    @include('admin.tdr-processes.partials.traveler-receiving-inspection-row', ['dateRows' => $dateRows, 'selectedTravelerInspection' => $previousSelectedTraveler])
                @endif
                @if($startsTravelerBlock)
                    @php
                        $receivingInspectionRenderedForBlock = false;
                    @endphp
                @endif
                @if($startsTravelerBlock && !$previousIsOutgoingInspection && !$currentIsOutgoingInspection)
                    @php
                        $dateRows++;
                    @endphp
                    <tr class="{{ $selectedTravelerLine ? 'traveler-selected' : '' }}"><td class="div1 border-l-b-r " style="min-height: 36px; align-content: center">{{ $dateRows }}</td>
                    <td class="div2 border-r-b fs-9" style="min-height: 36px; align-content: center"><strong>{{ __('Outcoming inspection') }}</strong></td>
                    <td class="div3 border-r-b fs-9" style="min-height: 36px; align-content: center">{{ __('Visual') }}</td>
                    <td class="div4 border-r-b " style="min-height: 36px; align-content: center">AT</td>
                    <td class="div5 border-r-b " style="min-height: 36px; align-content: center"></td>
                    <td class="div6 border-r-b " style="min-height: 36px; align-content: center"></td>
                    <td class="div7 border-r-b" style="min-height: 36px; align-content: center"></td>
                    <td class="div8 border-r-b " style="min-height: 36px; align-content: center"></td></tr>
                @endif

                @if($isNdt6TravelerLine && !$receivingInspectionRenderedForBlock)
                    @php
                        $dateRows++;
                        $receivingInspectionRenderedForBlock = true;
                    @endphp
                    @include('admin.tdr-processes.partials.traveler-receiving-inspection-row', ['dateRows' => $dateRows, 'selectedTravelerInspection' => $selectedTravelerLine])
                @endif

                @php $dateRows++; @endphp
                <tr class="{{ $selectedTravelerLine ? 'traveler-selected' : '' }}" data-process-id="{{ $tp->id }}"><td class="div1 border-l-b-r " style="min-height: 36px; align-content: center">{{ $dateRows }}</td>
                <td class="div2 border-r-b fs-9" style="min-height: 36px; align-content: center">
                    <strong>
                        @if($tp->processName?->hasIdentity(['NDT-1', 'NDT-4']))
                            {{ __('NDT') }}
                        @else
                            {{ $processName }}
                        @endif
                    </strong>
                </td>
                <td class="div3 border-r-b fs-75" style="min-height: 36px; align-content: center">
                    @if($hasOperationList)<ol class="operation-list">@endif
                    @foreach($specificationIds as $specificationId)
                        @php
                            $specification = $specificationsById->get($specificationId);
                            $subLabel = $specification?->process ?? '';
                            $showEc = $tp->ec && (!$hasEcSpecifications
                                || !$specification?->process_names_id
                                || (int) $specification->process_names_id === (int) $tp->process_names_id);
                            $additionalDescription = \App\Services\TravelerPrintDescription::additional(
                                $tp->descriptionForSpecification((int) $specificationId), $subLabel,
                                [$processName, $tp->processName?->name ?? '', $tp->processName?->identityName() ?? '',
                                    $tp->processName?->hasIdentity(['NDT-1', 'NDT-4']) ? 'NDT' : '']
                            );
                        @endphp
                        @if($hasOperationList)<li>@endif
                        @if($subLabel !== '')
                            <span class="process-specification">{{ $subLabel }}</span>@if($showEc) (EC)@endif
                        @endif
                        @if($additionalDescription !== '')
                            <div class="fs-8 process-description" style="white-space: pre-line; overflow-wrap: anywhere;">{{ $additionalDescription }}</div>
                        @endif
                        @if($hasOperationList)</li>@endif
                    @endforeach
                    @if($hasOperationList)</ol>@endif
                </td>
                <td class="div4 border-r-b " style="min-height: 36px; align-content: center">
                    {{ $currentInspectionStage ? 'AT' : ($isAt ? $workOrderNumber : $tp->repair_order) }}
                </td>
                <td class="div5 border-r-b " style="min-height: 36px; align-content: center">
                    @if($multipleVendors)
                        <ol class="operation-list">
                            @foreach($rowVendorNamesForOperations as $operationVendorName)
                                <li>{{ $operationVendorName }}</li>
                            @endforeach
                        </ol>
                    @else
                        {{ $isAt ? 'AT' : $printVendor }}
                    @endif
                </td>
                <td class="div6 border-r-b " style="min-height: 36px; align-content: center"></td>
                <td class="div7 border-r-b" style="min-height: 36px; align-content: center"></td>
                <td class="div8 border-r-b fs-8" style="min-height: 36px; align-content: center">
                    @foreach(collect([$tp->notes, $travelerTemplateNotes->get($tp->process_names_id)])->filter(fn ($note) => filled($note))->unique() as $note)
                        <div style="white-space: pre-wrap; overflow-wrap: anywhere">{{ $note }}</div>
                    @endforeach
                </td></tr>

                @php
                    $prevTraveler = $inTraveler;
                    $previousTravelerGroup = $currentTravelerGroup;
                    $previousSelectedTraveler = $selectedTravelerLine;
                    $previousIsOutgoingInspection = $currentIsOutgoingInspection;
                @endphp
            @endforeach

            @if($prevTraveler === true && !$receivingInspectionRenderedForBlock)
                @php
                    $dateRows++;
                    $receivingInspectionRenderedForBlock = true;
                @endphp
                @include('admin.tdr-processes.partials.traveler-receiving-inspection-row', ['dateRows' => $dateRows, 'selectedTravelerInspection' => $previousSelectedTraveler])
            @endif
            @php
                $travelerMinTotal = (int) ($formConfig['traveler_table_total_rows'] ?? $formConfig['other_table_rows'] ?? 14);
                $totalRow = max($dateRows, $travelerMinTotal);
                $emptyRow = $totalRow - $dateRows;
            @endphp
            @for($i=0; $i < $emptyRow; $i++)
                <tr><td class="div1 border-l-b-r " style="min-height: 36px; align-content: center"></td>
                <td class="div2 border-r-b fs-9" style="min-height: 36px; align-content: center"><strong></strong></td>
                <td class="div3 border-r-b fs-9" style="min-height: 36px; align-content: center"></td>
                <td class="div4 border-r-b " style="min-height: 36px; align-content: center"></td>
                <td class="div5 border-r-b " style="min-height: 36px; align-content: center"></td>
                <td class="div6 border-r-b " style="min-height: 36px; align-content: center"></td>
                <td class="div7 border-r-b" style="min-height: 36px; align-content: center"></td>
                <td class="div8 border-r-b " style="min-height: 36px; align-content: center"></td></tr>
            @endfor</tbody>
            <tfoot>
                <tr><td colspan="8" class="traveler-document-footer">
                    <footer>
                        <div class="row" style="width: 100%; padding: 5px 0;">
                            <div class="col-6 text-start">{{ __('Form #032') }}</div>
                            <div class="col-6 text-end">{{ __('Rev#0, 29 June 2020') }}</div>
                        </div>
                    </footer>
                </td></tr>
            </tfoot>
        </table>
        <div id="traveler-table-meta" class="d-none" data-date-rows="{{ $dateRows }}" data-total-rows="{{ $totalRow }}" aria-hidden="true"></div>

        <template id="traveler-empty-rows-fragment">
            <tr><td class="div1 border-l-b-r traveler-empty-line" style="min-height: 36px; align-content: center"></td>
            <td class="div2 border-r-b fs-9 traveler-empty-line" style="min-height: 36px; align-content: center"><strong></strong></td>
            <td class="div3 border-r-b fs-9 traveler-empty-line" style="min-height: 36px; align-content: center"></td>
            <td class="div4 border-r-b traveler-empty-line" style="min-height: 36px; align-content: center"></td>
            <td class="div5 border-r-b traveler-empty-line" style="min-height: 36px; align-content: center"></td>
            <td class="div6 border-r-b traveler-empty-line" style="min-height: 36px; align-content: center"></td>
            <td class="div7 border-r-b traveler-empty-line" style="min-height: 36px; align-content: center"></td>
            <td class="div8 border-r-b traveler-empty-line" style="min-height: 36px; align-content: center"></td></tr>
        </template>





    </div>

</div>

@include('admin.tdr-processes.partials.traveler-template-images')

{{-- страница traveler — letter landscape: чертёж разворачиваем на листе на 90° --}}
@include('shared.process-forms._fig-attachment', ['figRotatePrint' => true])

@include('shared.process-forms._print-settings-modal', ['module' => 'travel-form', 'formConfig' => $formConfig, 'showFormTypes' => ['other']])
@include('shared.process-forms._scripts', ['module' => 'travel-form', 'formConfig' => $formConfig])
<script>
    document.querySelector('[data-traveler-print-button]').addEventListener('click', async function () {
        this.disabled = true;
        const error = document.querySelector('[data-traveler-image-error]');
        let timeout;
        try {
            await Promise.race([
                Promise.resolve(window.travelerAttachmentsReady).then(() =>
                    Promise.all([...document.querySelectorAll('[data-traveler-print-image]')].map(image => image.decode()))),
                new Promise((_, reject) => { timeout = setTimeout(() => reject(new Error('Image loading timed out')), 30000); })
            ]);
            if (error) error.hidden = true;
            window.print();
        } catch (_) {
            if (error) {
                error.hidden = false;
                error.textContent = 'Traveler attachments have not loaded. Check the images and PDFs, then reload before printing.';
                error.scrollIntoView({block: 'center'});
            }
        } finally { clearTimeout(timeout); this.disabled = false; }
    });
    if (typeof window.bootstrapLoaded === 'undefined') {
        window.bootstrapLoaded = true;
        const script = document.createElement('script');
        script.src = "{{ asset('assets/Bootstrap 5/bootstrap.bundle.min.js') }}";
        script.async = true;
        document.head.appendChild(script);
    }
</script>
</body>
</html>
