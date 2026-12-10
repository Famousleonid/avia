@extends(request()->query('fragment') ? 'admin.fragment' : (request()->query('modal') ? 'admin.master-embed' : 'admin.master'))

@section('content')
    <link rel="stylesheet" href="{{ asset('css/bushing-attachments.css') }}?v={{ filemtime(public_path('css/bushing-attachments.css')) }}">
    <script src="{{ asset('js/bushing-attachments.js') }}?v={{ filemtime(public_path('js/bushing-attachments.js')) }}"></script>
    <style>
        .bushing-edit-shell { max-width: 100%; }
        .bushing-edit-card { background: var(--bs-body-bg); border: 1px solid rgba(125, 140, 155, .35); }
        .bushing-edit-table-wrap { width: 100%; max-height: calc(88vh - 170px); overflow-y: auto; overflow-x: auto; }
        .bushing-itemized-table {
            --bushing-col-bushing-width: 280px;
            --bushing-fixed-cols-width: calc(var(--bushing-col-bushing-width) + 446px);
            --bushing-process-col-width: calc((100% - var(--bushing-fixed-cols-width)) / 6.7);
            --bushing-ndt-col-width: var(--bushing-process-col-width);
            --bushing-line-height: 28px;
            width: 100%;
            min-width: 1200px;
            max-width: none;
            table-layout: fixed;
        }
        .bushing-itemized-table col.bushing-col-bushing { width: var(--bushing-col-bushing-width); }
        .bushing-itemized-table col.bushing-col-part-qty { width: 44px; }
        .bushing-itemized-table col.bushing-col-select { width: 128px; }
        .bushing-itemized-table col.bushing-col-no-order { width: 40px; }
        .bushing-itemized-table col.bushing-col-qty { width: 70px; }
        .bushing-itemized-table col.bushing-col-toggle { width: 88px; }
        .bushing-itemized-table col.bushing-col-ndt { width: var(--bushing-ndt-col-width); }
        .bushing-itemized-table col.bushing-col-process {
            width: var(--bushing-process-col-width);
        }
        .bushing-edit-table th { position: sticky; top: 0; z-index: 2; background: #303841; font-size: .78rem; }
        .bushing-edit-table td { vertical-align: middle; font-size: .8rem; }
        .bushing-itemized-table th,
        .bushing-itemized-table td {
            padding-left: .25rem !important;
            padding-right: .25rem !important;
        }
        .bushing-itemized-table col.bushing-col-process:nth-last-child(2) { width: calc(var(--bushing-process-col-width) * .7); }
        .bushing-itemized-table col.bushing-col-files { width: 76px; }
        .bushing-line-list > .bushing-documents { justify-content: center; width: 100%; }
        .bushing-line-list { display: flex; flex-direction: column; gap: .45rem; }
        .bushing-line-list > div { height: var(--bushing-line-height); min-height: var(--bushing-line-height); flex: 0 0 var(--bushing-line-height); display: flex; align-items: center; }
        .bushing-part-cell { min-width: 0; white-space: normal; line-height: 1.25; }
        .bushing-part-cell .bushing-line-list > div { min-width: 0; width: 100%; }
        .bushing-part-label {
            display: block;
            flex: 1 1 auto;
            min-width: 0;
            max-width: 100%;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .bushing-select-cell { display: inline-flex; align-items: center; gap: .25rem; white-space: nowrap; }
        .bushing-select-cell > .form-check-input { flex: 0 0 auto; }
        .bushing-itemized-table th:nth-child(2),
        .bushing-itemized-table th:nth-child(4) { white-space: normal; overflow-wrap: normal; line-height: 1.15; }
        .bushing-select-ipl { color: var(--bs-body-color); font-size: .8rem; }
        .bushing-qty-input {
            width: 54px;
            height: var(--bushing-line-height) !important;
            min-height: var(--bushing-line-height) !important;
            padding-top: 0 !important;
            padding-bottom: 0 !important;
            text-align: center;
            line-height: var(--bushing-line-height);
        }
        .bushing-process-toggle { display: flex; justify-content: center; }
        .bushing-process-cell .form-select { width: 100%; min-width: 0; font-size: .75rem; padding: .2rem .35rem; }
        .bushing-ndt-select { min-width: 0 !important; }
        .bushing-edit-table .form-check-input {
            width: 1.05rem;
            height: 1.05rem;
            margin-top: 0;
        }
        .bushing-process-line.is-hidden .bushing-process-control { display: none; }
        .bushing-readonly-qty { color: var(--bs-secondary-color); }
        .bushing-edit-actions { gap: .5rem; }
        .bushing-process-toolbar { min-height: 34px; }
        .bushing-batch-process { width: min(100%, 52rem, calc(100vw - 2rem)); }
        .bushing-batch-process-spec { flex: 1 1 14rem; min-width: 0; }
        @media (max-width: 575px) {
            .bushing-batch-process { position: sticky; left: .25rem; }
        }
        .bushing-edit-shell[data-embedded="1"] .bushing-edit-card {
            background: transparent;
            border: 0;
        }
        .bushing-edit-shell[data-embedded="1"],
        .bushing-edit-shell[data-embedded="1"] .bushing-edit-card,
        .bushing-edit-shell[data-embedded="1"] #bushings-form,
        .bushing-edit-shell[data-embedded="1"] .card-body {
            height: 100%;
            min-height: 0;
        }
        .bushing-edit-shell[data-embedded="1"] #bushings-form,
        .bushing-edit-shell[data-embedded="1"] .card-body {
            display: flex;
            flex-direction: column;
        }
        .bushing-edit-shell[data-embedded="1"] .bushing-process-toolbar {
            flex: 0 0 auto;
        }
        .bushing-edit-shell[data-embedded="1"] .bushing-edit-table-wrap {
            flex: 1 1 auto;
            min-height: 0;
            max-height: none;
        }
    </style>

    @php
        $embedded = request()->query('fragment') || request()->query('modal');
        $bushDataByComponent = collect($bushData ?? [])->keyBy(fn ($item) => (int) ($item['bushing'] ?? 0));
        $processColumnsBeforeNdt = [
            'machining' => ['label' => 'Machining', 'options' => $machiningProcesses],
            'stress_relief' => ['label' => 'Stress Relief', 'options' => $stressReliefProcesses],
        ];
        $processColumnsAfterNdt = [
            'passivation' => ['label' => 'Passivation', 'options' => $passivationProcesses],
            'cad' => ['label' => 'CAD', 'options' => $cadProcesses],
            'anodizing' => ['label' => 'Anodizing', 'options' => $anodizingProcesses],
            'xylan' => ['label' => 'Xylan', 'options' => $xylanProcesses],
        ];
        $appendColumnLabels = array_merge(
            array_map(fn ($column) => $column['label'], $processColumnsBeforeNdt),
            ['ndt' => 'NDT'],
            array_map(fn ($column) => $column['label'], $processColumnsAfterNdt),
        );
        $appendColumnLabels = array_map('__', $appendColumnLabels);
    @endphp

    <div class="bushing-edit-shell" id="editBushingFormRoot" data-embedded="{{ $embedded ? '1' : '0' }}"
         @if($appendSourcesByLine->isNotEmpty())
         data-append-process-url="{{ route('wo_bushings.batches.append-process', $woBushing) }}"
         @endif>
        <div class="card bushing-edit-card">
            @if($bushings->flatten()->count() > 0)
                <form id="bushings-form" method="POST" action="{{ route('wo_bushings.update', $woBushing->id) }}">
                    @csrf
                    @include('admin.wo_bushings.partials.process-option-pools')
                    @method('PUT')
                    <input type="hidden" name="draft_token" value="{{ $draftToken }}">
            @endif

            @unless($embedded)
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="text-info mb-0">{{ __('Update Bushings List') }} WO {{ $current_wo->number }}</h5>
                    <div class="d-flex bushing-edit-actions">
                        @if($bushings->flatten()->count() > 0)
                            <button type="submit" class="btn btn-success btn-sm" id="editBushingSubmitBtn">
                                <i class="fas fa-save"></i> {{ __('Update Bushings Data') }}
                            </button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="editBushingClearBtn">
                                <i class="fas fa-eraser"></i> {{ __('Clear All') }}
                            </button>
                        @endif
                        <a href="{{ route('wo_bushings.show', $current_wo->id) }}" class="btn btn-secondary btn-sm">
                            <i class="fas fa-arrow-left"></i> {{ __('Back') }}
                        </a>
                    </div>
                </div>
            @endunless

            @include('admin.wo_bushings.partials.retained-manual-lines')

            @if($bushings->flatten()->count() > 0)
                <div class="card-body {{ $embedded ? 'p-0' : 'p-2' }}">
                    <div class="bushing-process-toolbar d-flex justify-content-end align-items-center px-1 py-1">
                        <button type="button"
                                class="btn btn-outline-info btn-sm"
                                data-bushing-add-process
                                data-add-processes-url="{{ route('processes.create', ['manual_id' => $current_wo->unit->manual_id, 'context' => 'bushing', 'workorder_id' => $current_wo->id]) }}">
                            <i class="fas fa-plus"></i> {{ __('Add Process') }}
                        </button>
                    </div>
                    <div class="table-responsive bushing-edit-table-wrap">
                        <table class="table table-sm table-hover align-middle table-bordered bg-gradient dir-table bushing-edit-table bushing-itemized-table mb-0">
                            <colgroup>
                                <col class="bushing-col-bushing">
                                <col class="bushing-col-part-qty">
                                <col class="bushing-col-select">
                                <col class="bushing-col-no-order">
                                <col class="bushing-col-qty">
                                <col class="bushing-col-toggle">
                                <col class="bushing-col-process">
                                <col class="bushing-col-process">
                                <col class="bushing-col-ndt">
                                <col class="bushing-col-process">
                                <col class="bushing-col-process">
                                <col class="bushing-col-process">
                                <col class="bushing-col-process">
                                <col class="bushing-col-files">
                            </colgroup>
                            <thead>
                                <tr>
                                    <th class="text-info text-center">{{ __('Bushing') }}</th>
                                    <th class="text-info text-center">{{ __('Part Qty') }}</th>
                                    <th class="text-info text-center">{{ __('Select') }}</th>
                                    <th class="text-info text-center">{{ __('Do Not Order') }}</th>
                                    <th class="text-info text-center">{{ __('Qty') }}</th>
                                    <th class="text-info text-center">{{ __('Processes') }}</th>
                                    <th class="text-info text-center">{{ __('Machining') }}</th>
                                    <th class="text-info text-center">{{ __('Stress Relief') }}</th>
                                    <th class="text-info text-center">{{ __('NDT') }}</th>
                                    <th class="text-info text-center">{{ __('Passivation') }}</th>
                                    <th class="text-info text-center">{{ __('CAD') }}</th>
                                    <th class="text-info text-center">{{ __('Anodizing') }}</th>
                                    <th class="text-info text-center">{{ __('Xylan') }}</th>
                                    <th class="text-info text-center">Files</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($bushings->groupBy(fn ($family) => $family->first()->manual_id, true) as $manualFamilies)
                                @include('admin.wo_bushings.partials.manual-heading', [
                                    'headingManual' => $manualFamilies->first()->first()->manual,
                                    'headingColumns' => 14,
                                ])
                                @foreach($manualFamilies as $bushIplNum => $bushingGroup)
                                    @php
                                        $groupKey = (string) ($bushIplNum ?: 'no_ipl');
                                        $capacityOptions = \App\Support\BushingPrlGrouping::capacityOptions($bushingGroup);
                                        $initialBushing = \App\Support\BushingPrlGrouping::originalComponent($bushingGroup, $capacityOptions)
                                            ?? $bushingGroup->sortByDesc('units_assy')->first();
                                        $groupMaxOrderQty = \App\Support\BushingPrlGrouping::capacity($bushingGroup, $capacityOptions);
                                        $groupHistory = $historyLines->whereIn('component_id', $bushingGroup->pluck('id'));
                                        $historyQty = (int) $groupHistory->sum('qty');
                                        $remainingQty = max(0, $groupMaxOrderQty - $historyQty);
                                    @endphp
                                    @foreach($groupHistory as $historyLine)
                                        <tr class="bushing-history-row text-secondary" data-component-id="{{ $historyLine->component_id }}">
                                            <td>{{ $historyLine->component?->ipl_num }} — {{ $historyLine->component?->part_number }}</td>
                                            <td colspan="3">{{ __('History — locked') }}</td>
                                            <td class="text-center">{{ $historyLine->qty }}</td>
                                            <td colspan="9">
                                                <span data-history-processes>
                                                    @foreach($historyLine->processes as $historyProcess)
                                                        <span class="d-inline-block me-3">{{ $historyProcess->process?->process_name?->name }}
                                                            {{ $historyProcess->batch?->repair_order ?: $historyProcess->repair_order }}</span>
                                                    @endforeach
                                                </span>
                                                @if($appendSourcesByLine->get($historyLine->id)?->isNotEmpty())
                                                    @include('admin.wo_bushings.partials.append-batch-process', [
                                                        'sources' => $appendSourcesByLine[$historyLine->id],
                                                    ])
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                    <tr class="bushing-row"
                                        data-group-key="{{ $groupKey }}"
                                        data-history-qty="{{ $historyQty }}"
                                        data-max-order-qty="{{ $groupMaxOrderQty }}">
                                        <td class="bushing-part-cell">
                                            <div class="bushing-line-list">
                                                @foreach($bushingGroup as $bushing)
                                                    <div>
                                                        <span class="bushing-part-label" data-bushing-part-label>
                                                            <strong>{{ $bushing->ipl_num }}</strong> - {{ $bushing->part_number }}
                                                        </span>
                                                    </div>
                                                @endforeach
                                            </div>
                                        </td>
                                        <td class="text-center bushing-readonly-qty">
                                            <div class="bushing-line-list align-items-center">
                                                @foreach($bushingGroup as $bushing)
                                                    <div data-part-qty-component="{{ $bushing->id }}">{{ (int) $bushing->id === (int) $initialBushing?->id ? ($bushing->units_assy ?? 1) : '' }}</div>
                                                @endforeach
                                            </div>
                                        </td>
                                        <td class="text-center">
                                            <div class="bushing-line-list align-items-start">
                                                @foreach($bushingGroup as $bushing)
                                                    @php
                                                        $existing = $bushDataByComponent->get((int) $bushing->id);
                                                        $selected = $existing !== null;
                                                    @endphp
                                                    <div>
                                                        <span class="bushing-select-cell">
                                                            <input type="hidden" name="group_bushings[{{ $groupKey }}][items][{{ $bushing->id }}][selected]" value="0">
                                                            <input type="checkbox"
                                                                   name="group_bushings[{{ $groupKey }}][items][{{ $bushing->id }}][selected]"
                                                                   value="1"
                                                                   class="form-check-input component-checkbox"
                                                                   data-code-id="{{ $existing['codes_id'] ?? '' }}"
                                                                   data-ipl="{{ $bushing->ipl_num }}"
                                                                   {{ !$selected && $remainingQty === 0 ? 'disabled' : '' }}
                                                                   {{ $selected ? 'checked' : '' }}>
                                                            <span class="bushing-select-ipl">{{ $bushing->ipl_num }}</span>
                                                        </span>
                                                    </div>
                                                @endforeach
                                            </div>
                                        </td>
                                        <td class="text-center">
                                            <div class="bushing-line-list align-items-center">
                                                @foreach($bushingGroup as $bushing)
                                                    @php
                                                        $existing = $bushDataByComponent->get((int) $bushing->id);
                                                        $rowDoNotOrder = $existing !== null && (bool) ($existing['do_not_order'] ?? false);
                                                    @endphp
                                                    <div>
                                                        <input type="hidden" name="group_bushings[{{ $groupKey }}][items][{{ $bushing->id }}][do_not_order]" value="0">
                                                        <input type="checkbox"
                                                               name="group_bushings[{{ $groupKey }}][items][{{ $bushing->id }}][do_not_order]"
                                                               value="1"
                                                               class="form-check-input bushing-do-not-order"
                                                               aria-label="{{ __('Do not order') }} {{ $bushing->ipl_num }}"
                                                               {{ $rowDoNotOrder ? 'checked' : '' }}>
                                                    </div>
                                                @endforeach
                                            </div>
                                        </td>
                                        <td class="text-center">
                                            <div class="bushing-line-list align-items-center">
                                                @foreach($bushingGroup as $bushing)
                                                    @php
                                                        $existing = $bushDataByComponent->get((int) $bushing->id);
                                                        $rowQty = $existing !== null ? ($existing['qty'] ?? max(1, $remainingQty)) : '';
                                                    @endphp
                                                    <div>
                                                        <input type="number"
                                                               name="group_bushings[{{ $groupKey }}][items][{{ $bushing->id }}][qty]"
                                                               class="form-control form-control-sm bushing-qty-input"
                                                               min="1"
                                                               max="{{ max(1, $remainingQty) }}"
                                                               value="{{ $rowQty }}"
                                                               @disabled($existing === null)
                                                               title="{{ __('Shared Original/Oversize quantity; split between selected P/Ns if needed.') }}"
                                                               data-part-qty="{{ max(1, $remainingQty) }}">
                                                    </div>
                                                @endforeach
                                            </div>
                                        </td>
                                        <td class="text-center">
                                            <div class="bushing-line-list align-items-center">
                                                @foreach($bushingGroup as $bushing)
                                                    @php
                                                        $existing = $bushDataByComponent->get((int) $bushing->id);
                                                        $selected = $existing !== null;
                                                        $rowNeedProcesses = $selected ? (bool) ($existing['need_processes'] ?? true) : false;
                                                    @endphp
                                                    <div class="bushing-process-toggle">
                                                        <input type="hidden" name="group_bushings[{{ $groupKey }}][items][{{ $bushing->id }}][need_processes]" value="0">
                                                        <input type="checkbox"
                                                               name="group_bushings[{{ $groupKey }}][items][{{ $bushing->id }}][need_processes]"
                                                               value="1"
                                                               class="form-check-input bushing-need-processes"
                                                               {{ $rowNeedProcesses ? 'checked' : '' }}>
                                                    </div>
                                                @endforeach
                                            </div>
                                        </td>

                                        @foreach($processColumnsBeforeNdt as $field => $column)
                                            <td class="bushing-process-cell">
                                                <div class="bushing-line-list">
                                                    @foreach($bushingGroup as $bushing)
                                                        @php
                                                            $existing = $bushDataByComponent->get((int) $bushing->id);
                                                            $rowProcesses = $existing['processes'] ?? [];
                                                        @endphp
                                                        <div class="bushing-process-line" data-component-id="{{ $bushing->id }}">
                                                            <select name="group_bushings[{{ $groupKey }}][items][{{ $bushing->id }}][{{ $field }}]"
                                                                    class="form-select form-select-sm bushing-process-control"
                                                                    data-process-field="{{ $field }}"
                                                                    data-process-name-ids="{{ implode(',', $bushingProcessNameIdsByField[$field] ?? []) }}">
                                                                <option value="">...</option>
                                                                @foreach($column['options']->where('id', $rowProcesses[$field] ?? 0) as $process)
                                                                    <option data-process-comment="{{ trim((string) ($bushingProcessComments[$process->id] ?? '')) }}" value="{{ $process->id }}" {{ ($rowProcesses[$field] ?? null) == $process->id ? 'selected' : '' }}>
                                                                        {{ $process->process }}
                                                                    </option>
                                                                @endforeach
                                                            </select>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </td>
                                        @endforeach

                                        <td class="bushing-process-cell">
                                            <div class="bushing-line-list">
                                                @foreach($bushingGroup as $bushing)
                                                    @php
                                                        $existing = $bushDataByComponent->get((int) $bushing->id);
                                                        $rowProcesses = $existing['processes'] ?? [];
                                                        $selectedNdt = collect($rowProcesses['ndt'] ?? [])->first();
                                                    @endphp
                                                    <div class="bushing-process-line" data-component-id="{{ $bushing->id }}">
                                                        <select name="group_bushings[{{ $groupKey }}][items][{{ $bushing->id }}][ndt]"
                                                                class="form-select form-select-sm bushing-process-control bushing-ndt-select"
                                                                data-process-field="ndt"
                                                                data-process-name-ids="{{ implode(',', $bushingProcessNameIdsByField['ndt'] ?? []) }}">
                                                            <option value="">...</option>
                                                            @if($selectedNdt)
                                                            @include('admin.wo_bushings.partials.ndt-options', ['selectedNdt' => $selectedNdt])
                                                            @endif
                                                        </select>
                                                    </div>
                                                @endforeach
                                            </div>
                                        </td>

                                        @foreach($processColumnsAfterNdt as $field => $column)
                                            <td class="bushing-process-cell">
                                                <div class="bushing-line-list">
                                                    @foreach($bushingGroup as $bushing)
                                                        @php
                                                            $existing = $bushDataByComponent->get((int) $bushing->id);
                                                            $rowProcesses = $existing['processes'] ?? [];
                                                        @endphp
                                                        <div class="bushing-process-line" data-component-id="{{ $bushing->id }}">
                                                            <select name="group_bushings[{{ $groupKey }}][items][{{ $bushing->id }}][{{ $field }}]"
                                                                    class="form-select form-select-sm bushing-process-control"
                                                                    data-process-field="{{ $field }}"
                                                                    data-process-name-ids="{{ implode(',', $bushingProcessNameIdsByField[$field] ?? []) }}">
                                                                <option value="">...</option>
                                                                @foreach($column['options']->where('id', $rowProcesses[$field] ?? 0) as $process)
                                                                    <option data-process-comment="{{ trim((string) ($bushingProcessComments[$process->id] ?? '')) }}" value="{{ $process->id }}" {{ ($rowProcesses[$field] ?? null) == $process->id ? 'selected' : '' }}>
                                                                        {{ $process->process }}
                                                                    </option>
                                                                @endforeach
                                                            </select>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </td>
                                        @endforeach
                                        <td>
                                            @include('admin.wo_bushings.partials.attachments', ['component' => $bushingGroup->first(), 'embeddedAttachment' => true])
                                        </td>
                                    </tr>
                                @endforeach
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                </form>
            @else
                <div class="card-body text-center py-5">
                    <h3 class="text-muted">{{ __('No Bushings available for this Work Order') }}</h3>
                    <p class="text-muted">{{ __('No components with "Is Bush" marked are found for this manual.') }}</p>
                </div>
            @endif
        </div>
    </div>

    @unless($embedded)
        @include('admin.wo_bushings.partials.process-editor-modal')
    @endunless

    @include('admin.wo_bushings.partials.process-selects')
    @include('admin.wo_bushings.partials.replacement-code-assets')
    @include('admin.wo_bushings.partials.selection-assets')
<script>
        window.initEditBushingForm = function(root) {
            root = root || document;
            var formRoot = root.querySelector ? root.querySelector('#editBushingFormRoot') : document.getElementById('editBushingFormRoot');
            var form = formRoot?.querySelector('#bushings-form');
            if (!form || form.dataset.initialized === '1') return;
            form.dataset.initialized = '1';

            function fitBushingColumnToContent() {
                var table = form.querySelector('.bushing-itemized-table');
                var labels = Array.prototype.slice.call(form.querySelectorAll('[data-bushing-part-label]'));
                if (!table || !labels.length) return;

                var canvas = document.createElement('canvas');
                var context = canvas.getContext('2d');
                var widestText = 0;
                labels.forEach(function(label) {
                    var style = window.getComputedStyle(label);
                    context.font = [style.fontStyle, '600', style.fontSize, style.fontFamily].join(' ');
                    widestText = Math.max(widestText, context.measureText(label.textContent.trim()).width);
                });

                var columnWidth = Math.max(96, Math.min(280, Math.ceil(widestText + 14)));
                table.style.setProperty('--bushing-col-bushing-width', columnWidth + 'px');

                window.requestAnimationFrame(function() {
                    labels.forEach(function(label) {
                        var previousTooltip = bootstrap.Tooltip.getInstance(label);
                        if (previousTooltip) previousTooltip.dispose();
                        label.removeAttribute('title');
                        label.removeAttribute('data-bs-original-title');

                        if (label.scrollWidth <= label.clientWidth + 1) return;

                        label.setAttribute('title', label.textContent.trim());
                        new bootstrap.Tooltip(label, {
                            container: 'body',
                            delay: { show: 500, hide: 0 },
                            trigger: 'hover'
                        });
                    });
                });
            }

            fitBushingColumnToContent();
            window.initBushingProcessSelects(form);

            var addProcessButton = formRoot?.querySelector('[data-bushing-add-process]');
            var processNamesByColumn = @json($bushingProcessNameIdsByField);
            var appendSpecification = null;
            var processModal = document.getElementById('addProcessesModal');
            var processFrame = document.getElementById('addProcessesIframe');
            var standalone = formRoot.dataset.embedded !== '1';

            if (standalone && processModal && processFrame) {
                window.addEventListener('message', function(event) {
                    if (event.origin !== window.location.origin || event.source !== processFrame.contentWindow) return;
                    if (event.data?.type === 'addProcessesSuccess') {
                        window.addBushingProcessOption(event.data.process, event.data.processName || '');
                        notify(event.data.message, 'success');
                    } else if (event.data?.type !== 'addProcessesCancel') {
                        return;
                    }
                    bootstrap.Modal.getInstance(processModal)?.hide();
                });
                processModal.addEventListener('hidden.bs.modal', function() { processFrame.src = 'about:blank'; });
            }

            function openProcessEditor(processNameIds = [], focusControl = addProcessButton) {
                var url = new URL(addProcessButton.dataset.addProcessesUrl, document.baseURI);
                if (processNameIds.length === 1) url.searchParams.set('process_name_id', processNameIds[0]);
                processModal?.addEventListener('hidden.bs.modal', function() {
                    appendSpecification = null;
                    var editorModal = formRoot.closest('.modal.show');
                    if (editorModal) {
                        document.body.classList.add('modal-open');
                        bootstrap.Modal.getInstance(editorModal)?._focustrap?.activate();
                    }
                    focusControl?.focus();
                }, {once: true});

                if (standalone && processModal && processFrame) {
                    url.searchParams.set('modal', '1');
                    processModal.addEventListener('shown.bs.modal', function() {
                        processFrame.src = url.href;
                    }, {once: true});
                    bootstrap.Modal.getOrCreateInstance(processModal).show();
                } else if (processModal || window.parent !== window) {
                    (processModal ? window : window.parent).postMessage(
                        {type: 'openAddProcessesModal', url: url.href}, window.location.origin
                    );
                } else {
                    window.open(url.href, '_blank', 'noopener');
                }
            }

            addProcessButton?.addEventListener('click', function() {
                appendSpecification = null;
                openProcessEditor();
            });

            window.addBushingProcessOption = function(process, processName) {
                if (!form.isConnected || !process || !process.id || !process.process_names_id) return;

                var processId = String(process.id);
                var processNameId = String(process.process_names_id);
                form.querySelectorAll('.bushing-process-control[data-process-name-ids]').forEach(function(select) {
                    var allowedIds = (select.dataset.processNameIds || '').split(',').filter(Boolean);
                    window.populateBushingProcessOptions?.(select);
                    if (allowedIds.indexOf(processNameId) === -1 || select.querySelector('option[value="' + processId + '"]')) return;

                    var label = select.dataset.processField === 'ndt'
                        ? (processName || process.process || ('#' + processId))
                        : (process.process || processName || ('#' + processId));
                    var option = new Option(label, processId);
                    option.title = process.process || label;
                    option.dataset.processComment = process.process_comment || '';
                    select.add(option);
                });
                Object.entries(processNamesByColumn).forEach(function([column, ids]) {
                    if (!ids.includes(Number(processNameId))) return;
                    var pool = form.querySelector('template[data-bushing-options="' + column + '"]')?.content;
                    if (pool && !pool.querySelector('option[value="' + processId + '"]')) {
                        var label = column === 'ndt' ? (processName || process.process) : (process.process || processName);
                        var option = new Option(label, processId);
                        option.title = process.process || label;
                        option.dataset.processComment = process.process_comment || '';
                        pool.append(option);
                    }
                });
                form.dispatchEvent(new Event('bushing:catalog-updated'));
                if (appendSpecification?.processNameIds.includes(Number(processNameId))) {
                    var select = appendSpecification.select;
                    if (Array.from(select.options).some(option => option.value === processId)) {
                        select.value = processId;
                        select.dispatchEvent(new Event('change'));
                    }
                }
                appendSpecification = null;
            };

            function notify(message, type) {
                if (window.tdrShowNotify) window.tdrShowNotify(message, type || 'warning');
                else if (window.showNotification) window.showNotification(message, type || 'warning');
            }

            form.querySelectorAll('[data-append-batch-process]').forEach(function(picker) {
                var spec = picker.querySelector('[data-append-spec]');
                var source = picker.querySelector('[data-append-source]');
                var add = picker.querySelector('[data-append-submit]');
                var columns = new Set(picker.dataset.availableColumns.split(','));
                var labels = @json($appendColumnLabels);
                var addToBatchLabel = add.textContent;

                function updateAction() {
                    add.disabled = !spec.value;
                    add.textContent = spec.selectedOptions[0]?.dataset.createColumn
                        ? @json(__('Add specification')) : addToBatchLabel;
                }

                function refreshOptions() {
                    if (!picker.open) return;
                    var selected = spec.value;
                    spec.replaceChildren(new Option(@json(__('Select specification')), ''));
                    columns.forEach(function(column) {
                        var group = document.createElement('optgroup');
                        group.label = labels[column];
                        form.querySelector('template[data-bushing-options="' + column + '"]')?.content
                            .querySelectorAll('option[value]:not([value=""])').forEach(function(option) {
                                group.append(option.cloneNode(true));
                            });
                        var createLabel = @json(__('Add :process specification…'));
                        var create = new Option(createLabel.replace(':process', () => labels[column]), 'new:' + column);
                        create.dataset.createColumn = column;
                        create.disabled = !processNamesByColumn[column]?.length;
                        group.append(create);
                        spec.append(group);
                    });
                    spec.value = Array.from(spec.options).some(option => option.value === selected) ? selected : '';
                    updateAction();
                }
                picker.addEventListener('toggle', refreshOptions);
                form.addEventListener('bushing:catalog-updated', refreshOptions);
                spec.addEventListener('change', updateAction);

                add.addEventListener('click', async function() {
                    if (!spec.value || window.BushingEditorDraft?.isSaving(form)) return;
                    var column = spec.selectedOptions[0]?.dataset.createColumn;
                    if (column) {
                        var ids = processNamesByColumn[column];
                        if (!ids?.length) return;
                        appendSpecification = {select: spec, processNameIds: ids};
                        openProcessEditor(ids, spec);
                        return;
                    }
                    add.disabled = true;
                    window.BushingEditorDraft?.setSaving(form, true);
                    try {
                        var response = await fetch(formRoot.dataset.appendProcessUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': form.elements._token.value },
                            body: JSON.stringify({ draft_token: form.elements.draft_token.value,
                                line_id: picker.dataset.lineId, source_process_id: source.value, process_id: spec.value })
                        });
                        var data = await response.json();
                        if (!response.ok) throw new Error(data.message);
                        form.elements.draft_token.value = data.draft_token;
                        var item = document.createElement('span');
                        item.className = 'd-inline-block me-3';
                        item.textContent = data.process_name;
                        picker.parentElement.querySelector('[data-history-processes]').append(item);
                        columns.delete(data.column);
                        spec.value = '';
                        picker.open = false;
                        picker.hidden = !columns.size;
                        notify(data.message, 'success');
                        document.dispatchEvent(new Event('bushing:batch-process-added'));
                    } catch (error) {
                        notify(error.message || @json(__('Failed to add the process.')), 'error');
                    } finally {
                        window.BushingEditorDraft?.setSaving(form, false);
                        updateAction();
                    }
                });
            });

            function hideGlobalSpinner() {
                if (typeof window.safeHideSpinner === 'function') {
                    window.safeHideSpinner();
                    return;
                }
                if (typeof window.hideLoadingSpinner === 'function') window.hideLoadingSpinner();
            }

            form.addEventListener('invalid', function() {
                hideGlobalSpinner();
            }, true);

            function rowState(row) {
                var selectedChecks = Array.prototype.slice.call(row.querySelectorAll('.component-checkbox'));
                var selected = selectedChecks.some(function(checkbox) { return checkbox.checked; });
                var need = Array.prototype.slice.call(row.querySelectorAll('.bushing-need-processes')).some(function(checkbox) {
                    return !checkbox.disabled && checkbox.checked;
                });
                return { selected: selected, need: need };
            }

            function componentIdFromName(name) {
                var match = String(name || '').match(/\[items]\[(\d+)]/);
                return match ? match[1] : '';
            }

            function syncRow(row) {
                row.querySelectorAll('.component-checkbox').forEach(function(checkbox) {
                    if (window.BushingReplacementCodes) window.BushingReplacementCodes.sync(checkbox);
                var componentPrefix = checkbox.name.replace('[selected]', '');
                    var componentId = componentIdFromName(checkbox.name);
                    var qty = row.querySelector('input[name="' + componentPrefix + '[qty]"]');
                    var doNotOrder = row.querySelector('input[name="' + componentPrefix + '[do_not_order]"][type="checkbox"]');
                    var need = row.querySelector('input[name="' + componentPrefix + '[need_processes]"][type="checkbox"]');
                    var showProcesses = window.syncBushingProcessFlag(checkbox, need);

                    if (qty) {
                        qty.disabled = !checkbox.checked;
                        if (!checkbox.checked) {
                            if (qty.value) qty.dataset.deselectedQty = qty.value;
                            qty.value = '';
                        } else if (!qty.value || parseInt(qty.value, 10) < 1) {
                            qty.value = qty.dataset.deselectedQty || qty.getAttribute('data-part-qty') || '1';
                        }
                    }
                    if (doNotOrder) doNotOrder.disabled = !checkbox.checked;

                    row.querySelectorAll('.bushing-process-line[data-component-id="' + componentId + '"]').forEach(function(line) {
                        line.classList.toggle('is-hidden', !showProcesses);
                        line.querySelectorAll('.bushing-process-control').forEach(function(control) {
                            control.disabled = !showProcesses;
                            if (showProcesses) window.enhanceBushingProcessControl?.(control);
                            // Do not erase processes when their controls are hidden.
                            if (window.jQuery) window.jQuery(control).trigger('change.select2');
                        });
                        });
                    });

                    updateGroupQty(row);
                }

                function updateGroupQty(row) {
                    var orderedQty = parseInt(row.dataset.historyQty || '0', 10) || 0;
                    row.querySelectorAll('.component-checkbox').forEach(function(checkbox) {
                        if (!checkbox.checked) return;
                        var componentPrefix = checkbox.name.replace('[selected]', '');
                        var doNotOrder = row.querySelector('input[name="' + componentPrefix + '[do_not_order]"][type="checkbox"]');
                        var qty = row.querySelector('input[name="' + componentPrefix + '[qty]"]');
                        {
                            orderedQty += Math.max(0, parseInt(qty && qty.value ? qty.value : '0', 10) || 0);
                        }
                    });

                    var maximumQty = Math.max(1, parseInt(row.dataset.maxOrderQty || '1', 10) || 1);
                    var summary = row.querySelector('.bushing-group-qty-summary');
                    var value = row.querySelector('.bushing-group-ordered-qty');
                    var valid = orderedQty <= maximumQty;
                    var parts = row.querySelector('.bushing-part-cell')?.textContent.trim().replace(/\s+/g, ' ') || row.dataset.groupKey || '';
                    var errorText = document.createElement('span');
                    errorText.textContent = 'Bushing group ' + parts + ': total QTY ' + orderedQty + ', maximum ' + maximumQty + '. Check Original / Oversize quantities.';
                    row.dataset.qtyError = errorText.innerHTML;
                    row.style.outline = valid ? '' : '2px solid #dc3545';
                    row.querySelectorAll('.bushing-qty-input').forEach(function(input) { input.setAttribute('aria-invalid', String(!valid)); });
                    if (value) value.textContent = String(orderedQty);
                    if (summary) {
                        summary.classList.toggle('text-info', valid);
                        summary.classList.toggle('text-danger', !valid);
                        summary.classList.toggle('fw-bold', !valid);
                    }

                    return valid;
                }

            function syncAllRows() {
                form.querySelectorAll('.bushing-row').forEach(syncRow);
            }

            syncAllRows();
            window.BushingEditorDraft?.init(form);
                form.addEventListener('change', function(e) {
                    var row = e.target.closest('.bushing-row');
                    if (row && (e.target.classList.contains('component-checkbox')
                        || e.target.classList.contains('bushing-need-processes')
                        || e.target.classList.contains('bushing-do-not-order'))) {
                        syncRow(row);
                    }
                });
                form.addEventListener('input', function(e) {
                    var row = e.target.closest('.bushing-row');
                    if (row && e.target.classList.contains('bushing-qty-input')) updateGroupQty(row);
                });

            async function clearBushingForm() {
                if (window.BushingEditorDraft?.isSaving(form)) return;
                if (typeof window.confirmDialog !== 'function') {
                    notify('{{ __("Confirmation dialog is unavailable. Data was not cleared.") }}', 'error');
                    return;
                }
                var confirmed = await window.confirmDialog({
                    title: '{{ __("Clear Bushing Data") }}',
                    message: '{{ __("Are you sure you want to clear all data?") }}',
                    okText: '{{ __("Clear") }}',
                    danger: true
                });
                if (!confirmed) return;
                if (window.BushingSelection) { await window.BushingSelection.clear(form); return; }
                form.querySelectorAll('.bushing-row').forEach(function(row) {
                    row.querySelectorAll('.component-checkbox').forEach(function(selected) { selected.checked = false; });
                    row.querySelectorAll('.bushing-do-not-order').forEach(function(noOrder) { noOrder.checked = false; });
                    row.querySelectorAll('.bushing-need-processes').forEach(function(need) { need.checked = false; delete need.dataset.deselectedProcesses; });
                    row.querySelectorAll('.bushing-qty-input').forEach(function(qty) { qty.value = ''; delete qty.dataset.deselectedQty; });
                    row.querySelectorAll('.bushing-process-control, .bushing-code-select').forEach(function(control) { control.value = ''; });
                    syncRow(row);
                });
            }

            window.clearEditBushingForm = clearBushingForm;
            root.querySelector('#editBushingClearBtn')?.addEventListener('click', clearBushingForm);

            root.querySelector('#editBushingCancelBtn')?.addEventListener('click', function() {
                if (typeof window.handleEditBushingCancel === 'function') {
                    window.handleEditBushingCancel();
                }
            });

                form.addEventListener('submit', function(e) {
                    if (window.BushingEditorDraft?.isSaving(form)) {
                        e.preventDefault();
                        return;
                    }
                    var invalidQtyGroup = Array.prototype.slice.call(form.querySelectorAll('.bushing-row'))
                        .find(function(row) { return !updateGroupQty(row); });
                    if (invalidQtyGroup) {
                        e.preventDefault();
                        e.stopImmediatePropagation();
                        notify(invalidQtyGroup.dataset.qtyError, 'error');
                        invalidQtyGroup.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        invalidQtyGroup.querySelector('.bushing-qty-input:not(:disabled)')?.focus({ preventScroll: true });
                        hideGlobalSpinner();
                        return;
                    }

                    var selectedRows = Array.prototype.slice.call(form.querySelectorAll('.bushing-row'))
                    .filter(function(row) {
                        return Array.prototype.slice.call(row.querySelectorAll('.component-checkbox')).some(function(checkbox) {
                            return checkbox.checked;
                        });
                    });

                if (selectedRows.length === 0 && !form.querySelector('.bushing-history-row') && !window.BushingSelection) {
                    e.preventDefault();
                    notify('{{ __("Please select at least one component before submitting.") }}');
                    hideGlobalSpinner();
                    return;
                }

                var hasErrors = false;
                selectedRows.forEach(function(row) {
                    row.querySelectorAll('.component-checkbox').forEach(function(checkbox) {
                        if (!checkbox.checked) return;
                        var componentPrefix = checkbox.name.replace('[selected]', '');
                        var qty = row.querySelector('input[name="' + componentPrefix + '[qty]"]');

                        if (!qty || !qty.value || parseInt(qty.value, 10) < 1) {
                            if (qty) qty.style.borderColor = 'red';
                            hasErrors = true;
                        } else {
                            qty.style.borderColor = '';
                        }
                    });
                });

                if (hasErrors) {
                    e.preventDefault();
                    notify('{{ __("Please enter Qty for selected bushings.") }}');
                    hideGlobalSpinner();
                    return;
                }

                if (!formRoot || formRoot.dataset.embedded !== '1') return;

                e.preventDefault();
                var submitBtn = root.querySelector('#editBushingSubmitBtn') || document.getElementById('editBushingModalSubmitBtn');
                var originalHtml = submitBtn ? submitBtn.innerHTML : '';
                if (submitBtn) {
                    submitBtn.disabled = true;
                    submitBtn.textContent = '{{ __("Saving...") }}';
                }

                window.BushingEditorDraft?.setSaving(form, true);
                var fd = new FormData(form);
                fd.append('_method', 'PUT');
                fetch(form.action, {
                    method: 'POST',
                    body: fd,
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                    credentials: 'same-origin'
                })
                    .then(function(response) {
                        return response.json().catch(function() { return {}; });
                    })
                    .then(function(data) {
                        if (data.success) {
                            window.BushingEditorDraft?.markSaved(form);
                            if (typeof window.handleEditBushingSaved === 'function') window.handleEditBushingSaved(data.message || '{{ __("Bushing data saved.") }}');
                            return;
                        }
                        notify(data.message || (data.errors ? Object.values(data.errors).flat().join(', ') : '{{ __("Error") }}'), 'error');
                    })
                    .catch(function() {
                        notify('{{ __("Failed to submit.") }}', 'error');
                    })
                    .finally(function() {
                        window.BushingEditorDraft?.setSaving(form, false);
                        hideGlobalSpinner();
                        if (submitBtn) {
                            submitBtn.disabled = false;
                            submitBtn.innerHTML = originalHtml;
                        }
                    });
            });
        };

        window.initEditBushingForm(document);
    </script>
@endsection
