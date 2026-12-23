{{-- Partial: Part Processes body (table + modals) for modal --}}
{{-- Requires: $current_tdr, $current_wo, $tdrProcesses, $proces, $vendors, $ecEligibleProcessNameIds --}}
<link rel="stylesheet" href="{{ asset('css/tdr-process-sort.css') }}?v={{ filemtime(public_path('css/tdr-process-sort.css')) }}">
@php
    $ecProcessNameId = \App\Models\ProcessName::whereIdentityName('EC')->value('id');
    $comp = $current_tdr->component;
    $partReferenceManual = $comp?->manual ?? $current_tdr->workorder?->unit?->manuals;
    $tdrScopeProcesses = $tdrProcesses->where('tdrs_id', $current_tdr->id);
    $hasTravelerBlock = $tdrScopeProcesses->contains(fn ($p) => (bool) $p->in_traveler);
    $assignedRoStructureRestricted = auth()->check()
        && auth()->user()->roleIs(['Technician', 'Team Leader']);
    $roLockedTravelerGroups = $assignedRoStructureRestricted
        ? $tdrScopeProcesses
            ->filter(fn ($p) => (bool) $p->in_traveler && $p->hasAssignedExternalRo())
            ->map(fn ($p) => (int) ($p->traveler_group ?: 1))
            ->unique()
            ->values()
            ->all()
        : [];

    $travelerFormRendered = [];
    $travelerCheckboxRendered = [];
    $processVisualRowNumber = 0;
    $formRouteExtraParams = !empty($omitFormHeaderDate) ? ['omit_form_header_date' => 1] : [];

    // 2c.1 — document templates linked to each TdrProcess (via rule_process_ids).
    $allRpIds = [];
    foreach ($tdrProcesses as $_tp) {
        foreach ((array) ($_tp->rule_process_ids ?? []) as $_rid) {
            $allRpIds[] = $_rid;
        }
    }
    $docsByRp = [];
    if (!empty($allRpIds)) {
        $_docs = \App\Models\ProcessDocument::where('documentable_type', \App\Models\ManualParameterRuleProcess::class)
            ->whereIn('documentable_id', array_values(array_unique($allRpIds)))
            ->orderBy('sort_order')
            ->get(['id', 'documentable_id', 'title', 'doc_type']);
        foreach ($_docs as $_d) {
            $docsByRp[$_d->documentable_id][] = $_d;
        }
    }
    // Документы Start/Finish процессов привязаны к MasterRulePhaseRuleProcess —
    // отдельное пространство id, грузим в свою карту по phase_rule_process_ids.
    $allPhaseRpIds = [];
    foreach ($tdrProcesses as $_tp) {
        foreach ((array) ($_tp->phase_rule_process_ids ?? []) as $_rid) {
            $allPhaseRpIds[] = $_rid;
        }
    }
    $phaseDocsByRp = [];
    if (!empty($allPhaseRpIds)) {
        $_pdocs = \App\Models\ProcessDocument::where('documentable_type', \App\Models\MasterRulePhaseRuleProcess::class)
            ->whereIn('documentable_id', array_values(array_unique($allPhaseRpIds)))
            ->orderBy('sort_order')
            ->get(['id', 'documentable_id', 'title', 'doc_type']);
        foreach ($_pdocs as $_d) {
            $phaseDocsByRp[$_d->documentable_id][] = $_d;
        }
    }
    // Документы привязаны к процессу → кнопка doc рендерится в колонке Form
    // через $docsByRp / $phaseDocsByRp. Машининг, переименованный в Machining (EC),
    // сохраняет rule_process_ids, поэтому тот же чертёж виден и в ремонте, и в EC.
@endphp

<style>
    .tdr-process-inline-create-row > td {
        background: rgba(13, 202, 240, .07);
        border-top: 2px solid rgba(13, 202, 240, .45);
        vertical-align: middle;
    }
    .tdr-processes-table.table-hover > tbody > .tdr-process-inline-create-row:hover > * {
        --bs-table-accent-bg: rgba(13, 202, 240, .07);
        background-color: rgba(13, 202, 240, .07) !important;
        color: inherit;
    }
    .dir-table.table-hover > tbody > .tdr-process-inline-create-row:hover > td,
    .dir-table.table-hover > tbody > .tdr-process-inline-create-row:hover > th,
    .dir-table > tbody > .tdr-process-inline-create-row:focus-within > td,
    .dir-table > tbody > .tdr-process-inline-create-row:focus-within > th {
        background-color: rgba(13, 202, 240, .07) !important;
        color: var(--dir-text) !important;
    }
    .processes-modal-body .tdr-processes-table.dir-table.sortable-table.table-hover > tbody > tr.tdr-process-inline-create-row:hover > td,
    .processes-modal-body .tdr-processes-table.dir-table.sortable-table.table-hover > tbody > tr.tdr-process-inline-create-row:hover > th,
    .processes-modal-body .tdr-processes-table.dir-table.sortable-table > tbody > tr.tdr-process-inline-create-row:focus-within > td,
    .processes-modal-body .tdr-processes-table.dir-table.sortable-table > tbody > tr.tdr-process-inline-create-row:focus-within > th {
        --bs-table-hover-bg: rgba(13, 202, 240, .07);
        --bs-table-hover-color: var(--dir-text);
        --bs-table-active-bg: rgba(13, 202, 240, .07);
        --bs-table-active-color: var(--dir-text);
        background-color: rgba(13, 202, 240, .07) !important;
        color: var(--dir-text) !important;
        box-shadow: none !important;
    }
    .dir-table.table-hover > tbody > .tdr-process-inline-create-row:hover > td:first-child::before,
    .dir-table.table-hover > tbody > .tdr-process-inline-create-row:hover > th:first-child::before,
    .dir-table > tbody > .tdr-process-inline-create-row:focus-within > td:first-child::before,
    .dir-table > tbody > .tdr-process-inline-create-row:focus-within > th:first-child::before {
        background: transparent !important;
    }
    .processes-modal-body .tdr-processes-table.dir-table.sortable-table.table-hover > tbody > tr.tdr-process-inline-create-row:hover > td:first-child::before,
    .processes-modal-body .tdr-processes-table.dir-table.sortable-table.table-hover > tbody > tr.tdr-process-inline-create-row:hover > th:first-child::before,
    .processes-modal-body .tdr-processes-table.dir-table.sortable-table > tbody > tr.tdr-process-inline-create-row:focus-within > td:first-child::before,
    .processes-modal-body .tdr-processes-table.dir-table.sortable-table > tbody > tr.tdr-process-inline-create-row:focus-within > th:first-child::before {
        background: transparent !important;
    }
    .tdr-process-inline-create-row .form-select,
    .tdr-process-inline-create-row .form-control,
    .tdr-process-inline-process-text {
        border: 1px dotted var(--bs-info);
        min-height: 32px;
    }
    .tdr-process-inline-process-text {
        align-items: center;
        border-radius: .35rem;
        display: flex;
        justify-content: center;
        line-height: 1.15;
        padding: .35rem .45rem;
        white-space: normal;
    }
    .tdr-processes-table {
        table-layout: fixed;
        min-width: 1100px;
    }
    .tdr-processes-table .process-row-number-col {
        width: 3.25rem !important;
    }
    .tdr-processes-table col:nth-child(3) {
        width: 20% !important;
    }
    .tdr-processes-table col:nth-child(7) {
        width: 15rem !important;
    }
    .tdr-processes-table th,
    .tdr-processes-table td {
        overflow-wrap: anywhere;
    }
    .tdr-processes-table tbody td:nth-child(3) {
        white-space: normal !important;
    }
    /* Preserve user line breaks, not the indentation of the Blade template. */
    .tdr-processes-table .process-cell-text {
        display: block;
        white-space: pre-line;
    }
    .tdr-processes-table .process-description-cell {
        white-space: pre-line !important;
        font-size: 12px;
        line-height: 1.3;
        text-align: left !important;
    }
    .tdr-processes-table .machining-specification-pair > div {
        min-width: 0;
        padding: .125rem .5rem;
    }
    .tdr-processes-table .process-action-col,
    .tdr-processes-table .process-action-cell,
    .tdr-processes-table .process-form-col {
        white-space: nowrap;
    }
    .tdr-processes-table .process-row-number-cell {
        font-variant-numeric: tabular-nums;
        padding-left: .35rem !important;
        padding-right: .35rem !important;
        text-align: center;
        white-space: nowrap;
    }
    .tdr-processes-table .process-description-summary-trigger {
        cursor: help;
        text-decoration: underline dotted rgba(var(--bs-primary-rgb), .65);
        text-underline-offset: .2rem;
    }
    .part-process-fig-summary {
        background: var(--bs-body-bg);
        border: 1px solid var(--bs-info);
        border-radius: .4rem;
        box-shadow: 0 .75rem 2rem rgba(0, 0, 0, .35);
        color: var(--bs-body-color);
        max-width: calc(100vw - 1.5rem);
        position: fixed;
        width: 320px;
        z-index: 1095;
    }
    .part-process-fig-summary__header {
        align-items: center;
        border-bottom: 1px solid var(--bs-border-color);
        display: flex;
        gap: .5rem;
        justify-content: space-between;
        padding: .5rem .65rem;
    }
    .part-process-fig-summary__list {
        max-height: min(280px, 45vh);
        overflow-y: auto;
        padding: .35rem .65rem .55rem;
    }
    .part-process-fig-summary__row {
        align-items: center;
        border-bottom: 1px solid rgba(var(--bs-secondary-rgb), .22);
        display: flex;
        justify-content: space-between;
        padding: .3rem 0;
    }
    .part-process-fig-summary__row:last-child {
        border-bottom: 0;
    }
    .tdr-processes-table .process-form-controls {
        min-width: 220px;
    }
    .tdr-processes-table .combined-form-select {
        cursor: pointer;
        flex: 0 0 auto;
    }
    .tdr-processes-table .combined-form-select:disabled {
        cursor: not-allowed;
        opacity: .35;
    }
    .process-ro-delete-tooltip > .btn {
        pointer-events: none;
    }
    .tdr-processes-table .traveler-vendor-select {
        min-width: 112px;
        width: 100%;
    }
    .tdr-processes-table .traveler-form-controls {
        min-width: 124px;
    }
    .tdr-processes-table .traveler-form-controls .btn {
        padding-left: .35rem;
        padding-right: .35rem;
        white-space: nowrap;
        width: 100%;
    }
    .tdr-processes-table .process-picture-button { width: 30px; min-width: 30px; flex: 0 0 30px; }
    .tdr-process-inline-options {
        background: var(--dir-table-bg);
        border: 1px dotted var(--bs-info);
        border-radius: .35rem;
        box-shadow: 0 10px 26px rgba(0, 0, 0, .35);
        margin-top: .35rem;
        min-height: 32px;
        padding: .25rem .4rem;
        position: static;
        width: 100%;
    }
    .tdr-process-picker-toolbar { display: flex; gap: .5rem; margin-bottom: .5rem; }
    .tdr-process-picker-toolbar .form-control { min-width: 0; }
    .tdr-process-picker-grid { display: grid; grid-template-columns: minmax(0, 1fr); }
    .tdr-process-inline-options:not(.show-descriptions) .tdr-process-picker-descriptions { display: none; }
    .tdr-process-inline-options.show-descriptions .tdr-process-picker-list,
    .tdr-process-inline-options.show-descriptions input[type="search"] { display: none; }
    .tdr-process-picker-list, .tdr-process-picker-descriptions {
        min-width: 0;
        max-height: min(320px, 40vh);
        overflow-y: auto;
        overscroll-behavior: contain;
        text-align: left;
    }
    .tdr-process-picker-description {
        display: grid;
        grid-template-columns: var(--machining-spec-width, 35%) minmax(0, 1fr);
        gap: 8px;
        margin-bottom: .65rem;
        align-items: start;
    }
    .tdr-process-picker-description > span { display: block; margin-bottom: .25rem; white-space: pre-line; }
    .tdr-process-inline-process-cell {
        position: relative;
    }
    .tdr-process-inline-option {
        align-items: center;
        display: flex;
        gap: .4rem;
        line-height: 1.2;
        margin: 0;
        min-height: 28px;
        padding: .18rem 0;
    }
    .tdr-process-inline-option input {
        flex: 0 0 auto;
        margin-top: 0;
    }
    .tdr-process-inline-option span {
        min-width: 0;
        white-space: pre-line;
    }
    .tdr-process-inline-option-comment {
        color: #ffc107;
        display: block;
    }
</style>

<div class="processes-modal-body" data-tdr-id="{{ $current_tdr->id }}"
     data-standalone-ec-workflow="{{ $current_tdr->usesStandaloneEc() ? '1' : '0' }}"
     data-manual-id="{{ $manual_id ?? '' }}"
     data-manual-number="{{ $partReferenceManual?->number ?? '' }}"
     data-manual-lib="{{ $partReferenceManual?->lib ?? '' }}"
     data-wo-number="{{ $current_tdr->workorder->number ?? '' }}"
     data-component-name="{{ $comp->name ?? 'N/A' }}"
     data-component-ipl="{{ $comp->ipl_num ?? 'N/A' }}"
     data-component-pn="{{ $comp->part_number ?? 'N/A' }}"
     data-serial-number="{{ $current_tdr->serial_number ?? 'N/A' }}"
     data-traveler-block="{{ $hasTravelerBlock ? '1' : '0' }}"
     data-combined-form-url="{{ route('tdr-processes.combinedForm', ['tdrId' => $current_tdr->id]) }}"
     data-omit-form-header-date="{{ !empty($omitFormHeaderDate) ? '1' : '0' }}"
     data-traveler-group-url="{{ route('tdr-processes.traveler-group', ['tdrId' => $current_tdr->id]) }}"
     data-traveler-ungroup-url="{{ route('tdr-processes.traveler-ungroup', ['tdrId' => $current_tdr->id]) }}">
    @php
        $canScrapPart = $current_tdr->isComponentTdr() && !$current_tdr->workorder->done_at
            && !$current_tdr->workorder->is_draft && !$current_tdr->replaced_by_tdr_id
            && $current_tdr->necessaries?->name !== 'Order New'
            && \App\Services\TdrScrap::hasStarted($tdrScopeProcesses->loadMissing('machiningWorkSteps'));
    @endphp
    @if($canScrapPart)
        @include('admin.tdr-processes.partials.scrap-dialog')
    @endif
    <div class="processes-toolbar gap-2">
        @include('admin.tdr-processes.partials.traveler-template-picker')
        <button type="button" class="btn btn-sm btn-outline-danger text-nowrap" hidden disabled
                data-delete-selected-processes="{{ route('tdr-processes.destroy-selected', $current_tdr) }}"
                data-confirm-message="{{ __('Delete the :count selected process rows?') }}"
                data-ec-archive-message="{{ __('An empty automatic EC draft is archived along with its process.') }}"
                data-delete-label="{{ __('Delete') }}"
                data-blocked-message="{{ __('Clear the selected Traveler rows or use UnGroup before deleting them.') }}"
                data-error-message="{{ __('Could not delete the selected process rows.') }}">
            {{ __('Delete selected') }} (<span data-delete-selected-count>0</span>)
        </button>
        <button type="button"
                class="btn btn-sm btn-outline-info text-nowrap"
                data-combined-form-button
                disabled
                title="{{ __('Select at least two processes with the same name') }}">
            {{ __('Combined Form') }} (0)
        </button>
        <button type="button" class="btn btn-sm btn-outline-info"
                data-combined-form-info
                aria-label="{{ __('About Combined Form') }}"
                title="{{ __('Combines selected process rows for this TDR part into one printable form. Select at least two rows in the Form column with the same Process Name. Machining AT and Machining EC may also be combined. Selected vendors must match.') }}">
            <i class="bi bi-info-circle" aria-hidden="true"></i>
        </button>
    </div>
    <div class="table-wrapper me-3">
        <table class="display table table-sm table-hover align-middle bg-gradient dir-table sortable-table tdr-processes-table">
            <colgroup>
                <col class="process-row-number-col">{{-- Row number --}}
                <col style="width: 8rem">{{-- Process Name --}}
                <col style="width: 20%">{{-- Process --}}
                <col>{{-- Description receives remaining width --}}
                <col style="width: 6rem">{{-- Traveler --}}
                <col style="width: var(--process-action-width, 78px)">{{-- Action --}}
                <col style="width: 13rem">{{-- Form --}}
            </colgroup>
            <thead>
            <tr>
                <th class="text-primary process-row-number-cell" scope="col">#</th>
                <th class="text-primary text-center">Process Name</th>
                <th class="text-primary text-center">Process</th>
                <th class="text-primary text-center process-description-summary-trigger"
                    data-fig-summary-trigger
                    tabindex="0"
                    aria-haspopup="dialog"
                    aria-expanded="false"
                    aria-label="{{ __('Description: hover or focus to show FIG counts') }}">Description</th>
                <th class="text-primary text-center">
                    <button type="button" class="btn btn-sm btn-outline-info py-0 px-2" id="btnCreateTraveler">{{ __('Traveler') }}</button>
                </th>
                <th class="text-primary text-center process-action-col">{{ __('Action') }}</th>
                <th class="text-primary text-center process-form-col">{{ __('Form') }}</th>
            </tr>
            </thead>
            <tbody id="sortable-tbody">
            @foreach($tdrProcesses as $tdrProcessRow)
                @if($tdrProcessRow->tdrs_id == $current_tdr->id)
                    @php
                        $processData = \App\Models\TdrProcess::normalizeStoredProcessIds($tdrProcessRow->processes);
                        $processName = $tdrProcessRow->processName?->labelForPart($current_tdr) ?? 'N/A';
                        $isMachining = \App\Models\ProcessName::isMachiningPrintedForm($tdrProcessRow->processName);
                        $isEc = ($ecProcessNameId !== null && (int)$tdrProcessRow->process_names_id === (int)$ecProcessNameId);
                        $hasMachiningOrRil = $tdrProcesses->contains(fn($p) => in_array((int)$p->process_names_id, $ecEligibleProcessNameIds ?? []));
                        $isStandaloneEc = $isEc && (
                            $tdrProcessRow->standalone_ec_only === true
                            || $tdrProcessRow->standalone_ec_only === 1
                            || $tdrProcessRow->standalone_ec_only === '1'
                        );
                        $fromMachining = $isEc && $tdrProcessRow->ec_source_machining_id;
                        $isEcEditable = !$fromMachining && $isEc && (
                            $isStandaloneEc
                            || $tdrProcesses->count() === 1
                            || ! $hasMachiningOrRil
                        );
                        $canPrintForm = \App\Models\ProcessName::canPrintProcessForm($tdrProcessRow->processName);
                        $isNdtWithPlus = false;
                        $combinedProcessNames = [];
                        if (strpos($tdrProcessRow->processName?->identityName() ?? '', 'NDT-') === 0 && !empty($tdrProcessRow->plus_process)) {
                            $isNdtWithPlus = true;
                            $combinedProcessNames[] = $processName;
                            foreach (explode(',', $tdrProcessRow->plus_process) as $plusProcessId) {
                                $plusProcessName = \App\Models\ProcessName::find(trim($plusProcessId));
                                if ($plusProcessName && strpos($plusProcessName->identityName(), 'NDT-') === 0) {
                                    $combinedProcessNames[] = $plusProcessName->name;
                                }
                            }
                        }
                        $inTr = (bool) $tdrProcessRow->in_traveler;
                        $processStructureLocked = $assignedRoStructureRestricted
                            && $tdrProcessRow->hasAssignedExternalRo();
                        /* без table-secondary — иначе Bootstrap даёт свой бледный hover */
                        $trClass = $inTr ? ' traveler-block-row' : '';
                    @endphp

                    @if(!$tdrProcessRow->processName && !$inTr) @continue @endif

                    @if($isEc)
                        @php $processVisualRowNumber++; @endphp
                        <tr data-id="{{ $tdrProcessRow->id }}" @if($isStandaloneEc) data-standalone-ec-row @endif
                            data-fig-traveler-group="{{ $inTr ? (int) ($tdrProcessRow->traveler_group ?: 1) : 0 }}" class="{{ trim($trClass) }}">
                            <td class="process-row-number-cell">{{ $processVisualRowNumber }}</td>
                            <td class="text-center">{{ $processName }}</td>
                            <td class="ps-2">
                                @php
                                    $ecProcessLabels = [];
                                    if (is_array($processData) && !empty($processData)) {
                                        foreach($processData as $processId) {
                                            $proc = $proces->firstWhere('id', $processId);
                                            if ($proc) $ecProcessLabels[] = $proc->process;
                                        }
                                    }
                                @endphp
                                @php
                                    $ecLinks = $fromMachining ? $tdrProcessRow->ecRepairLinks : collect();
                                    $lettered = $ecLinks->count() > 1 || $ecLinks->first()?->position > 1;
                                @endphp
                                @if($ecLinks->isNotEmpty() && ($lettered || !$tdrProcessRow->ec_source_specification_id))
                                    @foreach($ecLinks as $link)
                                        <div class="process-cell-text">{{ $lettered ? $link->label().'. ' : '' }}{{ $link->repair_name }}</div>
                                    @endforeach
                                @else
                                    <span class="process-cell-text">{{ !empty($ecProcessLabels) ? implode(', ', $ecProcessLabels) : 'No processes' }}</span>
                                @endif
                            </td>
                            <td class="{{ $lettered ? '' : 'text-center ' }}process-description-cell">
                                @if($lettered && $tdrProcessRow->ec_source_specification_id)
                                    @foreach($ecLinks as $link)
                                        <div>{{ $link->label() }}. {{ $link->repair_description ?: '—' }}</div>
                                    @endforeach
                                @else
                                    {{ $tdrProcessRow->description ?? '' }}
                                @endif
                            </td>
                            @php $showTravelerCheckbox = empty($travelerCheckboxRendered[$tdrProcessRow->id]); $travelerCheckboxRendered[$tdrProcessRow->id] = true; @endphp
                            @include('admin.tdr-processes.partials.processes-body-traveler-checkbox', ['showTravelerCheckbox' => $showTravelerCheckbox])
                            <td data-process-no-drag class="text-center process-action-cell">
                                @if($processStructureLocked)
                                    <button type="button" class="btn btn-outline-primary btn-sm me-2 disabled" disabled aria-disabled="true" data-process-ro-locked="edit" title="{{ __('Assigned RO: only Admin or Manager can edit this process.') }}"><i class="bi bi-lock-fill"></i></button>
                                    @include('admin.tdr-processes.partials.processes-body-ro-delete-lock')
                                @elseif($fromMachining)
                                    <span class="small text-body-secondary">—</span>
                                @elseif($inTr)
                                    <button type="button" class="btn btn-outline-primary btn-sm me-2 load-edit-process" data-tdr-process-id="{{ $tdrProcessRow->id }}" title="{{ __('Process Edit') }}"><i class="bi bi-pencil-square"></i></button>
                                    <button type="button" class="btn btn-outline-danger btn-sm disabled" disabled title="{{ __('UnGroup Traveler to delete') }}"><i class="bi bi-trash"></i></button>
                                @elseif($isEcEditable)
                                    <button type="button" class="btn btn-outline-primary btn-sm me-2 load-edit-process" data-tdr-process-id="{{ $tdrProcessRow->id }}" title="{{ __('Process Edit') }}">
                                        <i class="bi bi-pencil-square"></i>
                                    </button>
                                    <button type="button" class="btn btn-outline-danger btn-sm ajax-delete-process" data-tdr-process-id="{{ $tdrProcessRow->id }}" data-tdr-id="{{ $current_tdr->id }}" title="{{ __('Process Delete') }}">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                @else
                                    <button type="button" class="btn btn-outline-primary btn-sm me-2 disabled"><i class="bi bi-pencil-square"></i></button>
                                    <button type="button" class="btn btn-outline-danger btn-sm disabled"><i class="bi bi-trash"></i></button>
                                @endif
                                @include('admin.tdr-processes.partials.scrap-button')
                            </td>
                            @if($inTr)
                                @php $travelerGroup = (int) ($tdrProcessRow->traveler_group ?: 1); @endphp
                                @if(empty($travelerFormRendered[$travelerGroup]))
                                    @php $travelerFormRendered[$travelerGroup] = true; @endphp
                                    <td data-process-no-drag class="text-center align-middle p-2 traveler-merged-form-cell">
                                        @include('admin.tdr-processes.partials.processes-body-traveler-form-controls')

                                    </td>
                                @else
                                    <td data-process-no-drag class="text-center align-middle text-muted small">— </td>
                                @endif
                            @else
                            <td data-process-no-drag class="text-center">
                                @include('admin.tdr-processes.partials.processes-body-standard-form-controls', ['combinedFormProcessId' => null])
                            </td>
                            @endif
                        </tr>
                    @elseif($isNdtWithPlus || $isMachining)
                        @php $processVisualRowNumber++; @endphp
                        <tr data-id="{{ $tdrProcessRow->id }}" data-fig-traveler-group="{{ $inTr ? (int) ($tdrProcessRow->traveler_group ?: 1) : 0 }}" class="{{ trim($trClass) }}">
                            <td class="process-row-number-cell">{{ $processVisualRowNumber }}</td>
                            <td class="text-center">{{ $isMachining ? $processName : implode(' / ', $combinedProcessNames) }}</td>
                            <td class="ps-2" @if($isMachining) colspan="2" @endif>
                                @php
                                    $allProcesses = [];
                                    if (is_array($processData) && !empty($processData)) {
                                        foreach($processData as $processId) {
                                            $proc = $proces->firstWhere('id', $processId);
                                            if ($proc) $allProcesses[] = $proc->process;
                                        }
                                    }
                                @endphp
                                @if($isMachining)
                                    @if($processData)
                                        @php
                                            $ecRepairs = $tdrProcesses->where('ec_source_machining_id', $tdrProcessRow->id)->flatMap(fn ($ec) => $ec->ecRepairIds());
                                        @endphp
                                        <ul class="list-unstyled mb-0" role="list">
                                            @foreach($processData as $specificationId)
                                                <li class="machining-specification-pair" style="display:grid;grid-template-columns:var(--machining-spec-width, 35%) minmax(0,1fr);align-items:stretch">
                                                    <div class="process-cell-text"><span class="me-1" aria-hidden="true">•</span> {{ $proces->firstWhere('id', $specificationId)?->process }}@if($ecRepairs->contains($specificationId)) (EC)@endif</div>
                                                    <div class="process-description-cell border-start">{{ $tdrProcessRow->descriptionForSpecification((int) $specificationId) }}</div>
                                                </li>
                                            @endforeach
                                        </ul>
                                    @else
                                        <span class="process-cell-text">No processes</span>
                                    @endif
                                    @if($tdrProcessRow->ec) ( EC ) @endif
                                @else
                                    <span class="process-cell-text">{{ !empty($allProcesses) ? implode(' / ', $allProcesses) : 'No processes' }}@if($tdrProcessRow->ec) ( EC ) @endif</span>
                                @endif
                            </td>
                            @unless($isMachining)<td class="text-center process-description-cell">{{ $tdrProcessRow->description ?? '' }}</td>@endunless
                            @php $showTravelerCheckbox = empty($travelerCheckboxRendered[$tdrProcessRow->id]); $travelerCheckboxRendered[$tdrProcessRow->id] = true; @endphp
                            @include('admin.tdr-processes.partials.processes-body-traveler-checkbox', ['showTravelerCheckbox' => $showTravelerCheckbox])
                            <td data-process-no-drag class="text-center process-action-cell">
                                @if($processStructureLocked)
                                    <button type="button" class="btn btn-outline-primary btn-sm me-2 disabled" disabled aria-disabled="true" data-process-ro-locked="edit" title="{{ __('Assigned RO: only Admin or Manager can edit this process.') }}"><i class="bi bi-lock-fill"></i></button>
                                    @include('admin.tdr-processes.partials.processes-body-ro-delete-lock')
                                @elseif($inTr)
                                    <button type="button" class="btn btn-outline-primary btn-sm me-2 load-edit-process" data-tdr-process-id="{{ $tdrProcessRow->id }}" title="{{ __('Process Edit') }}"><i class="bi bi-pencil-square"></i></button>
                                    <button type="button" class="btn btn-outline-danger btn-sm disabled" disabled><i class="bi bi-trash"></i></button>
                                @else
                                    <button type="button" class="btn btn-outline-primary btn-sm me-2 load-edit-process" data-tdr-process-id="{{ $tdrProcessRow->id }}"><i class="bi bi-pencil-square"></i></button>
                                    <button type="button" class="btn btn-outline-danger btn-sm ajax-delete-process" data-tdr-process-id="{{ $tdrProcessRow->id }}" data-tdr-id="{{ $current_tdr->id }}"><i class="bi bi-trash"></i></button>
                                @endif
                                @include('admin.tdr-processes.partials.scrap-button')
                            </td>
                            @if($inTr)
                                @php $travelerGroup = (int) ($tdrProcessRow->traveler_group ?: 1); @endphp
                                @if(empty($travelerFormRendered[$travelerGroup]))
                                    @php $travelerFormRendered[$travelerGroup] = true; @endphp
                                    <td data-process-no-drag class="text-center align-middle p-2 traveler-merged-form-cell">
                                        @include('admin.tdr-processes.partials.processes-body-traveler-form-controls')

                                    </td>
                                @else
                                    <td data-process-no-drag class="text-center align-middle text-muted small">— </td>
                                @endif
                            @else
                            <td data-process-no-drag class="text-center">
                                @include('admin.tdr-processes.partials.processes-body-standard-form-controls', ['combinedFormProcessId' => null])
                            </td>
                            @endif
                        </tr>
                    @else
                        @if(is_array($processData) && !empty($processData))
                            @foreach($processData as $process)
                                @php $processVisualRowNumber++; @endphp
                                <tr data-id="{{ $tdrProcessRow->id }}" data-part-process-specification-id="{{ $process }}"
                                    data-fig-traveler-group="{{ $inTr ? (int) ($tdrProcessRow->traveler_group ?: 1) : 0 }}" class="{{ trim($trClass) }}">
                                    <td class="process-row-number-cell">{{ $processVisualRowNumber }}</td>
                                    <td class="text-center">{{ $processName }}</td>
                                    <td class="ps-2">
                                        @php $proc = $proces->firstWhere('id', $process); @endphp
                                        <span class="process-cell-text">@if($proc){{ $proc->process }}@if($tdrProcessRow->ec) ( EC ) @endif @endif</span>
                                    </td>
                                    <td class="text-center process-description-cell">{{ $tdrProcessRow->description ?? '' }}</td>
                                    @php $showTravelerCheckbox = !$inTr || empty($travelerCheckboxRendered[$tdrProcessRow->id]); $travelerCheckboxRendered[$tdrProcessRow->id] = true; @endphp
                                    @include('admin.tdr-processes.partials.processes-body-traveler-checkbox', [
                                        'showTravelerCheckbox' => $showTravelerCheckbox,
                                        'travelerSpecificationId' => $process,
                                    ])
                                    <td data-process-no-drag class="text-center process-action-cell">
                                        @if($processStructureLocked)
                                            <button type="button" class="btn btn-outline-primary btn-sm me-2 disabled" disabled aria-disabled="true" data-process-ro-locked="edit" title="{{ __('Assigned RO: only Admin or Manager can edit this process.') }}"><i class="bi bi-lock-fill"></i></button>
                                            @include('admin.tdr-processes.partials.processes-body-ro-delete-lock')
                                        @elseif($inTr)
                                            <button type="button" class="btn btn-outline-primary btn-sm me-2 load-edit-process" data-tdr-process-id="{{ $tdrProcessRow->id }}" title="{{ __('Process Edit') }}"><i class="bi bi-pencil-square"></i></button>
                                            <button type="button" class="btn btn-outline-danger btn-sm disabled" disabled><i class="bi bi-trash"></i></button>
                                        @else
                                            <button type="button" class="btn btn-outline-primary btn-sm me-2 load-edit-process" data-tdr-process-id="{{ $tdrProcessRow->id }}"><i class="bi bi-pencil-square"></i></button>
                                            <button type="button" class="btn btn-outline-danger btn-sm ajax-delete-process" data-tdr-process-id="{{ $tdrProcessRow->id }}" data-tdr-id="{{ $current_tdr->id }}" data-process="{{ $process }}"><i class="bi bi-trash"></i></button>
                                        @endif
                                        @include('admin.tdr-processes.partials.scrap-button')
                                    </td>
                                    @if($inTr)
                                        @php $travelerGroup = (int) ($tdrProcessRow->traveler_group ?: 1); @endphp
                                        @if(empty($travelerFormRendered[$travelerGroup]))
                                            @php $travelerFormRendered[$travelerGroup] = true; @endphp
                                            <td data-process-no-drag class="text-center align-middle p-2 traveler-merged-form-cell">
                                                @include('admin.tdr-processes.partials.processes-body-traveler-form-controls')

                                            </td>
                                        @else
                                            <td data-process-no-drag class="text-center align-middle text-muted small">— </td>
                                        @endif
                                    @else
                                    <td data-process-no-drag class="text-center">
                                        @include('admin.tdr-processes.partials.processes-body-standard-form-controls', ['combinedFormProcessId' => $process])
                                    </td>
                                    @endif
                                </tr>
                            @endforeach
                        @else
                            @php $processVisualRowNumber++; @endphp
                            <tr data-id="{{ $tdrProcessRow->id }}" data-fig-traveler-group="{{ $inTr ? (int) ($tdrProcessRow->traveler_group ?: 1) : 0 }}" class="{{ trim($trClass) }}">
                                <td class="process-row-number-cell">{{ $processVisualRowNumber }}</td>
                                <td class="text-center">{{ $processName }}</td>
                                <td class="ps-2 text-muted">—</td>
                                <td class="text-center process-description-cell">{{ $tdrProcessRow->description ?? '' }}</td>
                                @php $showTravelerCheckbox = empty($travelerCheckboxRendered[$tdrProcessRow->id]); $travelerCheckboxRendered[$tdrProcessRow->id] = true; @endphp
                                @include('admin.tdr-processes.partials.processes-body-traveler-checkbox', ['showTravelerCheckbox' => $showTravelerCheckbox])
                                <td data-process-no-drag class="text-center process-action-cell">
                                    @if($processStructureLocked)
                                        <button type="button" class="btn btn-outline-primary btn-sm me-2 disabled" disabled aria-disabled="true" data-process-ro-locked="edit" title="{{ __('Assigned RO: only Admin or Manager can edit this process.') }}"><i class="bi bi-lock-fill"></i></button>
                                        @include('admin.tdr-processes.partials.processes-body-ro-delete-lock')
                                    @elseif($inTr)
                                        <button type="button" class="btn btn-outline-primary btn-sm me-2 load-edit-process" data-tdr-process-id="{{ $tdrProcessRow->id }}" title="{{ __('Process Edit') }}"><i class="bi bi-pencil-square"></i></button>
                                        <button type="button" class="btn btn-outline-danger btn-sm disabled" disabled><i class="bi bi-trash"></i></button>
                                    @else
                                        <button type="button" class="btn btn-outline-primary btn-sm me-2 load-edit-process" data-tdr-process-id="{{ $tdrProcessRow->id }}"><i class="bi bi-pencil-square"></i></button>
                                        <button type="button" class="btn btn-outline-danger btn-sm ajax-delete-process" data-tdr-process-id="{{ $tdrProcessRow->id }}" data-tdr-id="{{ $current_tdr->id }}"><i class="bi bi-trash"></i></button>
                                    @endif
                                    @include('admin.tdr-processes.partials.scrap-button')
                                </td>
                                @if($inTr)
                                    @php $travelerGroup = (int) ($tdrProcessRow->traveler_group ?: 1); @endphp
                                    @if(empty($travelerFormRendered[$travelerGroup]))
                                        @php $travelerFormRendered[$travelerGroup] = true; @endphp
                                        <td data-process-no-drag class="text-center align-middle p-2 traveler-merged-form-cell">
                                            @include('admin.tdr-processes.partials.processes-body-traveler-form-controls')

                                        </td>
                                    @else
                                        <td data-process-no-drag class="text-center align-middle text-muted small">— </td>
                                    @endif
                                @else
                                <td data-process-no-drag class="text-center">
                                    @include('admin.tdr-processes.partials.processes-body-standard-form-controls', ['combinedFormProcessId' => null])
                                </td>
                                @endif
                            </tr>
                        @endif
                    @endif
                @endif
            @endforeach
            <tr class="tdr-process-inline-create-row d-none" data-inline-process-row>
                <td class="process-row-number-cell"></td>
                <td>
                    <select class="form-select form-select-sm" data-inline-process-name>
                        <option value="">---</option>
                        @foreach(($processNames ?? collect()) as $processName)
                            <option value="{{ $processName->id }}" data-machining="{{ \App\Models\ProcessName::isMachiningPrintedForm($processName) ? '1' : '0' }}">{{ $processName->name }}</option>
                        @endforeach
                    </select>
                    @if(auth()->user()->roleIs(['Admin', 'Manager']) && $current_tdr->component?->manual_id)
                        <button type="button" class="btn btn-outline-info btn-sm mt-2" data-tdr-process-image
                                data-url-template="{{ route('process-print-attachments.index', ['processName' => '__PROCESS__', 'tdr_id' => $current_tdr->id]) }}"
                                title="Image for this part’s manual, selected process and P/N">Process image</button>
                    @endif
                </td>
                <td class="tdr-process-inline-process-cell">
                    <div class="tdr-process-inline-options d-none" data-inline-process-options></div>
                    <div class="tdr-process-inline-process-text text-center text-muted" data-inline-process-text>{{ __('Select process name') }}</div>
                    <button type="button"
                            class="btn btn-link btn-sm p-0 mt-1 d-none"
                            data-inline-process-create>
                        <i class="fas fa-plus"></i> {{ __('Add Process') }}
                    </button>
                </td>
                <td>
                    <input type="text" class="form-control form-control-sm" data-inline-process-description maxlength="500" placeholder="{{ __('Page & Fig') }}">
                </td>
                <td></td>
                <td class="text-center">
                    <div class="d-flex gap-1 justify-content-center">
                        <button type="button" class="btn btn-info btn-sm" data-inline-process-save>{{ __('Save') }}</button>
                    </div>
                </td>
                <td></td>
            </tr>
            <tr class="tdr-process-inline-add-row">
                <td class="process-row-number-cell"></td>
                <td class="text-start">
                    <button type="button"
                            class="btn btn-outline-info btn-sm"
                            data-inline-process-add
                            data-tdr-id="{{ $current_tdr->id }}">
                        {{ __('Add') }}
                    </button>
                </td>
                <td colspan="5"></td>
            </tr>
            </tbody>
        </table>
    </div>
</div>

