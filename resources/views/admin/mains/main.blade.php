@extends('admin.master')

@section('style')
    <link rel="stylesheet" href="{{ asset('css/manual-drawings.css') }}?v={{ filemtime(public_path('css/manual-drawings.css')) }}">

    <script>
        (() => {
            const tabs = @json($mainTabs);
            const settings = @json($mainUiSettings);
            const woId = @json((string) $current_workorder->id);
            const match = location.hash.match(/^#qa-main:(.+)$/);
            const target = match ? new URLSearchParams(match[1]) : null;
            const requested = target?.get('tab') || @json($initialMainTab);
            const tab = tabs.includes(requested) ? requested : 'overview';
            document.documentElement.dataset.mainTab = tab;
            const width = Number.parseInt(settings['panelWidth:' + woId + ':' + tab], 10);
            if (tab !== 'overview' && Number.isFinite(width) && width > 0) {
                document.documentElement.style.setProperty('--initial-main-tab-panel-width', Math.max(520, width) + 'px');
            }
            @if($showTasks)
                const groups = @json($general_tasks->pluck('id')->map(fn ($id) => (string) $id)->values());
                const taskGroups = @json($tasks->pluck('general_task_id', 'id'));
                const group = String(target?.get('general_task') || taskGroups[target?.get('task')] || @json($initialGeneralTask));
                document.documentElement.dataset.mainGt = groups.includes(group) ? group : @json($initialGeneralTask);
            @endif
            document.documentElement.dataset.mainShowAll = settings.avia_show_all_right === true || settings.avia_show_all_right === '1' ? '1' : '0';
        })();
    </script>
    <style>
        @if($showTasks)
            .js-gt-pane { display: none !important; }
            @foreach($general_tasks as $gt)
            html[data-main-gt="{{ $gt->id }}"] .js-gt-pane[data-gt-id="{{ $gt->id }}"] { display: flex !important; }
            html[data-main-gt="{{ $gt->id }}"] .js-gt-btn[data-gt-id="{{ $gt->id }}"] { box-shadow: 0 0 0 1px currentColor; }
            @endforeach
        @endif
        html[data-main-show-all="0"] [data-main-tabs] tr[data-closed="1"]:not([data-std-row="1"]) { display: none; }
        [data-scrap-history][hidden] { display: none !important; }
        tr:has([data-scrap-toggle][aria-expanded="false"]) + tr { display: none; }
        [data-scrap-toggle] .scrap-chevron { font-size: .7em; }
        [data-scrap-toggle][aria-expanded="true"] .scrap-chevron { transform: rotate(90deg); }
        .wo-scrap-details [data-part-processes] { font: inherit; text-decoration: underline; text-underline-offset: .15em; }
    </style>

    @include('admin.mains.partials.styles')
    <style>
        .fp-locked {
            background-image: none !important;
            padding-right: 0.5rem !important;
            cursor: not-allowed;
        }


        .tippy-box[data-theme~='avia-dark'] {
            border: 1px solid #ADB1B5;
        }

        .tippy-box[data-theme~='avia-dark'] .tippy-content {
            padding: 8px 10px;
        }

        .tippy-box[data-theme~='avia-dark'] .tippy-arrow:before {
            color: #ADB1B5; /* фон стрелки под тёмный */
        }

        .finish-input.fp-locked {
            background-image: none !important;
            padding-right: 2rem !important;
        }

        .std-ignored-row td {
            opacity: .55;
        }

        .std-ignored-row td.std-ignore-cell {
            opacity: 1;
        }

        .std-ignore-cell .form-check-input {
            cursor: pointer !important;
            opacity: 1 !important;
        }

        .main-workorder-jump {
            position: relative;
            flex: 0 0 112px;
            width: 112px;
            min-width: 0;
            height: 32px;
            display: inline-flex;
            align-items: center;
        }

        .main-workorder-jump-trigger {
            width: 100%;
            height: 32px;
            padding: 0;
            border: 0;
            border-radius: .25rem;
            color: #fff;
            background: transparent;
            font-size: 1.25rem;
            font-weight: 500;
            line-height: 1.2;
            text-align: left;
        }

        .main-workorder-jump-trigger:hover,
        .main-workorder-jump-trigger:focus-visible {
            color: #6edff6;
            background: rgba(13, 202, 240, .1);
            outline: 1px solid rgba(13, 202, 240, .45);
        }

        .main-workorder-jump-form {
            width: 100%;
            min-width: 0;
            margin: 0;
        }

        .main-workorder-jump-input-wrap {
            display: flex;
            align-items: center;
            width: 100%;
            height: 30px;
            overflow: hidden;
            border: 1px solid #0dcaf0;
            border-radius: .25rem;
            background: #101e2c;
            box-shadow: 0 0 0 .12rem rgba(13, 202, 240, .16);
        }

        .main-workorder-jump-prefix {
            flex: 0 0 auto;
            padding-left: .4rem;
            color: #6edff6;
            font-size: .8rem;
            font-weight: 700;
        }

        .main-workorder-jump-input {
            width: 100%;
            min-width: 0;
            height: 28px;
            padding: .1rem .35rem .1rem .2rem;
            border: 0;
            outline: 0;
            color: #fff;
            background: transparent;
            font-size: .9rem;
            font-weight: 700;
        }

        .main-workorder-jump-input::placeholder {
            color: #7891a8;
            opacity: 1;
        }

        .main-workorder-jump-input.is-invalid {
            color: #ff9da6;
        }

        @media (max-width: 767.98px) {
            .dir-top-info-grid {
                grid-template-columns: minmax(0, 1fr);
            }
        }

        .std-ignored-row .js-std-editable,
        .std-ignored-row .js-std-editable:disabled,
        .std-ignored-row .flatpickr-input,
        .std-ignored-row .fp-alt {
            cursor: not-allowed !important;
        }

        .fp-alt-wrap {
            position: relative;
        }

        .fp-alt-wrap .fp-cal-btn {
            position: absolute;
            top: 50%;
            right: 8px;
            transform: translateY(-50%);
            border: 0;
            background: transparent;
            color: #adb5bd;
            padding: 0;
            line-height: 1;
            cursor: pointer;
        }

        .fp-alt-wrap .fp-cal-btn:hover {
            color: #0dcaf0;
        }

        /* WO bushing: без table-secondary — иначе hover светлый поверх table-dark */
        .wo-bushings-table.table-hover > tbody > tr:hover > td {
            background-color: var(--dir-row-hover) !important;
            color: var(--dir-text);
        }
        .wo-bushings-table tr.wo-bush-batch-row > td {
            background-color: var(--dir-row-active) !important;
            color: var(--dir-text);
        }
        .wo-bushings-table.table-hover > tbody > tr.wo-bush-batch-row:hover > td {
            background-color: var(--dir-row-active) !important;
            color: var(--dir-text);
        }

        .main-traveler-toggle,
        .main-part-name {
            align-items: center;
            background: transparent;
            border: 0;
            color: var(--bs-info);
            display: inline-flex;
            gap: .35rem;
            max-width: 100%;
            padding: 0;
            text-align: left;
        }

        .main-part-name:hover,
        .main-part-name:focus-visible,
        .main-traveler-toggle:hover,
        .main-traveler-toggle:focus-visible {
            color: #6edff6;
        }

        .main-traveler-toggle .bi-chevron-right {
            font-size: .7rem;
            transition: transform .16s ease;
        }

        .main-traveler-toggle[aria-expanded="true"] .bi-chevron-right {
            transform: rotate(90deg);
        }

        .main-traveler-detail-row > td {
            background: rgba(13, 202, 240, .045) !important;
            padding: .25rem .45rem .4rem 2.1rem;
        }

        .main-traveler-composition {
            border-left: 2px solid rgba(13, 202, 240, .42);
            display: grid;
            gap: .2rem;
            min-width: 0;
            padding-left: .65rem;
        }

        .main-traveler-process {
            align-items: baseline;
            display: grid;
            gap: .5rem;
            grid-template-columns: 2ch minmax(0, 1fr);
            line-height: 1.25;
            min-width: 0;
        }

        .main-traveler-process-name {
            overflow-wrap: anywhere;
        }

    </style>
@endsection

@section('content')
    @php
        $mainReadonlyDate = static fn ($date): string => format_project_date($date) ?? '';
        $mainReadonlyText = static fn ($value): string => trim((string) ($value ?? ''));
        $isDraftMain = (bool) ($current_workorder->is_draft ?? false);
    @endphp

    <div class="card dir-page" data-draft-main="{{ $isDraftMain ? '1' : '0' }}">
        <div class="card-body p-0 shadow-lg">
            <div class="vh-layout">

                @if(session('success'))
                    <div class="alert alert-success alert-dismissible py-2 px-3 mb-0 rounded-0 border-0 border-bottom border-success">
                        {{ session('success') }}
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                @endif
                @if(session('error'))
                    <div class="alert alert-danger alert-dismissible py-2 px-3 mb-0 rounded-0 border-0 border-bottom border-danger">
                        {{ session('error') }}
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                @endif

                {{-- Top --}}
                <div class="top-pane border-info gradient-pane dir-topbar">
                    <div class="row g-2 align-items-stretch">

                        {{-- Manual image --}}
                        <div class="col-12 col-md-2 col-lg-1 d-flex">
                            <div
                                class="card h-100 w-100 bg-dark text-light border-secondary d-flex align-items-center justify-content-center p-1">
                                @php
                                    $manualPreview = $imgThumb ?: asset('img/noimage.png');
                                    $previewHref = $imgFull ?: $manualPreview; // если нет full — открываем то, что показано
                                @endphp
                                <a href="{{ $previewHref }}" data-fancybox="wo-manual" title="Manual">
                                    <img class="rounded-2" src="{{ $manualPreview }}" width="80" height="80"
                                         onerror="this.onerror=null;this.src='{{ asset('img/noimage.png') }}';if(this.closest('a')){this.closest('a').setAttribute('href','{{ asset('img/noimage.png') }}');}"
                                         alt="Manual preview">
                                </a>
                            </div>
                        </div>

                        {{-- Main info --}}
                        <div class="col-12 col-md-10 col-lg-11">
                            <div class="card bg-dark text-light border-secondary h-100">

                                <div class="card-body dir-top-compact d-flex flex-column mb-1">
                                    @php
                                        $unitPn = trim((string)($current_workorder->unit->part_number ?? '—'));
                                        $modTag = trim((string)($current_workorder->modified ?? ''));
                                        $pnValue = $unitPn . ($modTag !== '' ? (' | mod: ' . $modTag) : '');
                                        $serialValue = (string)($current_workorder->serial_number ?? ($current_workorder->unit->serial_number ?? '—'));
                                        $instructionValue = (string)($current_workorder->instruction->name ?? '—');
                                        $customerValue = (string)($current_workorder->customer->name ?? '—');
                                        $technikValue = (string)($current_workorder->user->selection_name ?? '—');
                                        $technicianChain = app(\App\Services\Workorders\TechnicianHistory::class)->chain($current_workorder);
                                        $additionalLibs = collect($additionalManualLibValues ?? [])
                                            ->map(fn ($lib) => trim((string) $lib))
                                            ->filter()
                                            ->implode(',');
                                        $manualValue = (string)(($manual->number ?? '—')
                                            . ' | Lib:' . ($manual->lib ?? '—')
                                            . ($additionalLibs !== '' ? ' (' . $additionalLibs . ')' : ''));
                                        $descriptionValue = (string)($current_workorder->displayDescription() ?? '—');
                                        $openedValue = (string)($current_workorder->open_at?->format('d-M-y') ?? '—');
                                    @endphp

                                    {{-- Compact actions line --}}
                                    <div class="dir-top-actions d-flex align-items-center justify-content-between gap-2">
                                        <div class="d-flex flex-wrap align-items-center gap-2">
                                            <div class="main-workorder-jump"
                                                 data-main-workorder-jump
                                                 data-resolve-url="{{ route('mains.resolve-workorder-number') }}"
                                                 data-invalid-message="{{ __('Enter a valid workorder number.') }}"
                                                 data-search-error-message="{{ __('Unable to find this workorder.') }}">
                                                <button type="button"
                                                        class="main-workorder-jump-trigger"
                                                        data-main-workorder-jump-trigger
                                                        title="{{ __('Open another workorder') }}"
                                                        aria-label="{{ __('Open another workorder') }}"
                                                        aria-controls="mainWorkorderJumpForm"
                                                        aria-expanded="false">w {{ $current_workorder->number }}</button>
                                                <form id="mainWorkorderJumpForm"
                                                      class="main-workorder-jump-form d-none"
                                                      data-main-workorder-jump-form
                                                      data-no-spinner
                                                      novalidate>
                                                    <label class="visually-hidden" for="mainWorkorderJumpInput">{{ __('Workorder number') }}</label>
                                                    <span class="main-workorder-jump-input-wrap">
                                                        <span class="main-workorder-jump-prefix" aria-hidden="true">W</span>
                                                        <input type="text"
                                                               id="mainWorkorderJumpInput"
                                                               class="main-workorder-jump-input"
                                                               data-main-workorder-jump-input
                                                               inputmode="numeric"
                                                               autocomplete="off"
                                                               maxlength="20"
                                                               placeholder="{{ $current_workorder->number }}"
                                                               aria-label="{{ __('Workorder number') }}">
                                                    </span>
                                                </form>
                                            </div>

                                            @if($isDraftMain)
                                                <span class="badge bg-warning text-dark me-5" data-main-draft-badge>Draft</span>
                                            @elseif($current_workorder->approve_at)
                                                <span class="badge bg-success me-5">Approved {{ $current_workorder->approve_at?->format('d-M-y') ?? '—' }}</span>
                                            @else
                                                <span class="badge bg-warning text-dark me-5">Not approved</span>
                                            @endif

                                            <div class="d-flex flex-wrap align-items-center gap-2 ms-3">
                                                @unless($isDraftMain)
                                                <a href="{{ route('tdrs.show', ['id' => $current_workorder->id]) }}"
                                                   class="btn btn-outline-success dir-top-square-btn"
                                                   data-main-action="tdr"
                                                   data-tippy-content="{{ __('TDR Report') }}"
                                                   onclick="showLoadingSpinner()">
                                                    <i class="bi bi-hammer"></i>
                                                </a>
                                                @endunless

                                                <a href="{{ route('mains.photos', $current_workorder->id) }}"
                                                   class="btn btn-outline-info dir-top-square-btn position-relative {{ $isDraftMain ? '' : 'ms-2' }}"
                                                   data-main-action="photos"
                                                   data-tippy-content="{{ __('Pictures') }}"
                                                   onclick="showLoadingSpinner()">
                                                    <i class="bi bi-images text-decoration-none"></i>
                                                    @if($photoTotalCount)
                                                        <span class="dir-top-count-badge bg-info">
                                                            {{ (int)($photoTotalCount ?? 0) }}
                                                        </span>
                                                    @endif
                                                </a>

                                                @unless($isDraftMain)
                                                <span class="position-relative d-inline-flex ms-2">
                                                    <button type="button"
                                                            class="btn btn-outline-warning dir-top-square-btn open-pdf-modal"
                                                            data-main-action="pdf"
                                                            title="{{ __('Documents') }}"
                                                            aria-label="{{ __('Documents') }}"
                                                            data-tippy-content="{{ __('Documents') }}"
                                                            data-id="{{ $current_workorder->id }}"
                                                            data-number="{{ $current_workorder->number }}">
                                                        <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>
                                                    </button>
                                                    <span id="pdfCountBadge"
                                                          data-count-loaded="1"
                                                          class="dir-top-count-badge bg-warning {{ $documentCount ? '' : 'd-none' }}">{{ $documentCount ?: '' }}</span>
                                                </span>

                                                @admin
                                                    <a href="{{ route('tools.index', ['workorder_id' => $current_workorder->id, 'workorder' => $current_workorder->number, 'user' => auth()->user()?->selection_name]) }}"
                                                       class="btn btn-outline-primary dir-top-square-btn ms-2"
                                                       data-main-action="tools"
                                                       data-tippy-content="{{ __('Tools') }}"
                                                       onclick="showLoadingSpinner()">
                                                        <i class="bi bi-tools"></i>
                                                    </a>
                                                @endadmin

                                                @endunless
                                                @if($bushingGuide ?? null)
                                                <a href="{{ route('bushing-guide.show', $current_workorder) }}"
                                                   class="btn btn-outline-success dir-top-square-btn ms-2"
                                                   data-main-action="bushing-guide" title="ERJ 190/195 Buching"
                                                   aria-label="ERJ 190/195 Buching" data-tippy-content="ERJ 190/195 Buching">
                                                    <i class="bi bi-file-earmark-excel" aria-hidden="true"></i>
                                                </a>
                                                @endif
                                                @if($manual_id)
                                                <button type="button" class="btn btn-outline-info dir-top-square-btn position-relative ms-2"
                                                        data-main-action="manual-drawings" data-bs-toggle="modal" data-bs-target="#manualDrawingsModal"
                                                        title="{{ __('Manual drawings') }}" aria-label="{{ __('Manual drawings') }}">
                                                    <i class="bi bi-files" aria-hidden="true"></i>
                                                    <span id="manualDrawingsCountBadge" class="dir-top-count-badge bg-info {{ $manualDrawingCount ? '' : 'd-none' }}" aria-live="polite">{{ $manualDrawingCount ?: '' }}</span>
                                                </button>
                                                @endif
                                            </div>

                                            <span class="dir-top-desc ms-5 text-white font-bold " style="font-size: 1.3rem"
                                                  data-tippy-content="{{ $descriptionValue }}">
                                                {{ $descriptionValue }}
                                            </span>
                                        </div>

                                        <div class="d-flex align-items-center gap-2 flex-shrink-0">
                                            @if(! $isDraftMain && $manual_id && $current_workorder->user)
                                                <x-training-status
                                                    :manual-id="$manual_id"
                                                    :unit="$current_workorder->unit"
                                                    :owner-user="$current_workorder->user"
                                                    :owner-training="$trainingWoLatest"
                                                    :owner-history="$trainingHistoryWo"
                                                    :my-training="$trainingAuthLatest"
                                                    :my-history="$trainingHistoryAuth"
                                                />
                                            @endif
                                        </div>
                                    </div>

                                    {{-- Single info block: 4 equal columns, 2 lines each --}}
                                    <div class="dir-top-info-block border rounded mt-2 p-2">
                                        <div class="dir-top-info-grid">
                                            <div class="dir-top-cell">
                                                <div class="dir-top-line">
                                                    <span class="dir-top-k">Component PN:</span>
                                                    <span class="dir-top-v">{{ $pnValue }}</span>
                                                </div>
                                                <div class="dir-top-line main-technician-line">
                                                    <span class="dir-top-k">Technik:</span>
                                                    <span class="dir-top-v">{{ $technikValue }}</span>
                                                    @if($technicianChain->isNotEmpty())
                                                        <button type="button" class="btn btn-outline-info main-technician-history"
                                                                title="Technician history" aria-label="Technician history"
                                                                data-bs-toggle="modal" data-bs-target="#technicianHistoryModal">
                                                            T({{ $technicianChain->pluck('from_user_id')->merge($technicianChain->pluck('to_user_id'))->unique()->count() }})
                                                        </button>
                                                    @endif
                                                </div>
                                            </div>
                                            <div class="dir-top-cell">
                                                <div class="dir-top-line">
                                                    <span class="dir-top-k">Serial:</span>
                                                    <span class="dir-top-v">{{ $serialValue }}</span>
                                                </div>
                                                <div class="dir-top-line">
                                                    <span class="dir-top-k">Customer:</span>
                                                    <span class="dir-top-v">{{ $customerValue }}</span>
                                                </div>
                                            </div>
                                            <div class="dir-top-cell">
                                                <div class="dir-top-line">
                                                    <span class="dir-top-k">Instruction:</span>
                                                    <span class="dir-top-v">{{ $instructionValue }}</span>
                                                </div>
                                                <div class="dir-top-line">
                                                    <span class="dir-top-k">Manual:</span>
                                                    <span class="dir-top-v">{{ $manualValue }}</span>
                                                </div>
                                            </div>
                                            <div class="dir-top-cell main-parts-summary">
                                                <div class="dir-top-line align-items-center main-parts-summary-button">
                                                    @unless($isDraftMain)
                                                    <button type="button"
                                                            class="btn btn-success btn-sm ms-0 dir-top-parts-btn"
                                                            data-main-action="parts"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#partsModal{{ $current_workorder->number }}">
                                                        Parts
                                                    </button>
                                                    <span class="main-parts-reserve" id="mainPartsReserve{{ $current_workorder->number }}" aria-live="polite" title="Quantum Qty Res coverage">
                                                        <span data-main-parts-coverage-status>Loading coverage…</span>
                                                        <span data-main-parts-reserve="kit" hidden><span>KIT</span> <strong></strong></span>
                                                        <span data-main-parts-reserve="prl" hidden><span>PRL</span> <strong></strong></span>
                                                    </span>
                                                    @endunless
                                                </div>
                                                <div class="dir-top-line main-parts-summary-opened">
                                                    <span class="dir-top-k">Opened:</span>
                                                    <span class="dir-top-v">{{ $openedValue }}</span>
                                                </div>
                                                <div class="dir-top-line main-parts-summary-paint">
                                                    <span class="dir-top-v text-white"> <span class="text-info">Paint queue: &nbsp;</span> {{ ($current_workorder->paint_queue_order+1) ?? '—' }}</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                </div>{{-- card-body --}}
                            </div>
                        </div>

                    </div>
                </div>

                @unless($isDraftMain)


                {{-- Bottom --}}
                <div class="main-tabs-shell gradient-pane border-info" data-main-tabs data-wo-id="{{ (int)($current_workorder->id ?? 0) }}">
                    <div class="main-tabs-nav" role="tablist" aria-label="Main workorder sections">
                        <button type="button" class="main-tab-btn" data-main-tab="overview" role="tab">All</button>
                        <button type="button" class="main-tab-btn" data-main-tab="tasks" role="tab">{{ $showTasks ? 'Tasks / Notes' : 'Notes' }}</button>
                        @if(in_array('std', $mainTabs, true))
                            <button type="button" class="main-tab-btn" data-main-tab="std" role="tab">STD Processes</button>
                        @endif
                        <button type="button" class="main-tab-btn" data-main-tab="parts" role="tab">Parts / Processes</button>
                        <button type="button" class="main-tab-btn" data-main-tab="bushings" role="tab">Bushing / Processes</button>
                        @if(auth()->user()?->roleIs(['Admin', 'Manager', 'Technician', 'Team Leader']))
                            <button type="button" class="main-tab-btn" id="main-ro-tab" data-main-tab="ro" role="tab" aria-controls="main-ro-panel">RO Envelope</button>
                        @endif
                    </div>

                    <div class="main-tabs-toolbar">
                        <div class="form-check form-switch mb-0" data-no-spinner>
                            <input class="form-check-input"
                                   type="checkbox"
                                   id="showAll"
                                   autocomplete="off"
                                   data-no-spinner>

                            <label class="form-check-label small"
                                   for="showAll"
                                   data-no-spinner>
                                Show all
                            </label>
                        </div>
                    </div>

                    <div class="bottom-row d-flex align-items-stretch">

                    {{-- Left panel --}}
                    <div class="bottom-col left gradient-pane border-info p-1" >
                        <div class="left-pane d-flex flex-column gap-2 h-100">

                            {{-- Tables --}}
                            <div class="d-flex flex-column flex-grow-1 min-h-0 main-left-content">

<div class="main-gt-scroll-area border border-secondary rounded flex-grow-1 min-h-0">
<div class="d-flex flex-column gap-3 main-gt-scroll-inner min-h-0">
<div class="main-tasks-notes-window border border-info rounded {{ $showTasks ? 'flex-shrink-0' : 'main-notes-only' }}">
                                            @if($showTasks)
                                                {{-- GeneralTask buttons --}}
                                                <div class="d-flex gap-2 main-gt-buttons">
                                                    @foreach($general_tasks as $menuGt)
                                                        <button type="button"
                                                                class="btn btn-sm flex-fill js-gt-btn {{ ($gtAllFinished[$menuGt->id] ?? false) ? 'btn-outline-success' : 'btn-outline-danger' }}"
                                                                data-gt-id="{{ $menuGt->id }}">
                                                            {{ $menuGt->name }}
                                                        </button>
                                                    @endforeach
                                                </div>

@foreach($general_tasks as $gt)
@php
$gtTasks = ($tasksByGeneral[$gt->id] ?? collect());
$showStartCol = $canManageTasks && $gtTasks->contains(fn($t) => (bool) $t->task_has_start_date);
@endphp
<div class="js-gt-pane flex-column" data-gt-id="{{ $gt->id }}">
                                            <div class="table-responsive main-tasks-block">
                                            <table
                                                class="table table-dark table-hover table-bordered mb-0 align-middle tasks-table dir-table mt-1 {{ $canManageTasks ? '' : 'main-submission-tasks' }}">
                                                <colgroup>
                                                    @if($canManageTasks)
                                                        <col class="col-tech">
                                                    @endif
                                                    <col class="col-task">
                                                    @if($showStartCol)
                                                        <col class="col-start">
                                                    @endif
                                                    <col class="col-finish">
                                                </colgroup>
                                                @unless($canManageTasks)
                                                    <thead><tr><th scope="col">Task</th><th scope="col">Date submitted</th></tr></thead>
                                                @endunless
                                                <tbody>
                                                @forelse($gtTasks as $task)
                                                    @php
                                                        $isApprovedTask = $task->name === 'Approved';
                                                        $lockDates = $isApprovedTask;

                                                        $main   = $mainsByTask[$task->id] ?? null;
                                                        $action = $main ? route('mains.update', $main->id) : route('mains.store');
                                                        $isIgnored = (bool) ($main?->ignore_row ?? false);

                                                    @endphp

                                                    <tr class="align-middle" data-main-task-id="{{ (int) $task->id }}">
                                                        @if($canManageTasks)
                                                        {{-- user who last changed a date (including clearing it) --}}
                                                        <td class="task-tech-cell {{ $isIgnored ? 'is-ignored' : '' }} js-last-user"
                                                            data-tippy-content="
                                                                <span style='color:#adb5bd'>Date updated by:</span>
                                                                <span style='color:#0dcaf0;font-weight:500'>
                                                                    {{ $main?->user?->selection_name ?? '—' }}
                                                                </span>">
                                                            {{ $main?->user?->selection_name ?? '' }}

                                                        </td>

                                                        @endif
                                                        {{-- task --}}
                                                        <td @class(['is-ignored' => $isIgnored])
                                                            title="{{ $task->name }}">
                                                             <span class="{{ $canManageTasks ? 'text-truncate' : 'text-wrap' }} d-block w-100">
                                                             {{ $task->name }}</span>
                                                        </td>

                                                        {{-- START (если он вообще есть у таска) --}}
                                                        @if($showStartCol)
                                                            <td @class(['is-ignored' => $isIgnored])>
                                                                @if($task->task_has_start_date)
                                                                    <form method="POST"
                                                                          action="{{ $action }}"
                                                                          data-no-spinner
                                                                          class="js-main-inline-ajax js-ajax"
                                                                          data-gt-id="{{ $gt->id }}"
                                                                          data-success="Start date saved">
                                                                        @csrf
                                                                        @if($main)
                                                                            @method('PATCH')
                                                                        @endif

                                                                        @unless($main)
                                                                            <input type="hidden" name="workorder_id"
                                                                                   value="{{ $current_workorder->id }}">
                                                                            <input type="hidden" name="task_id"
                                                                                   value="{{ $task->id }}">
                                                                        @endunless
                                                                        <div class="position-relative">
                                                                            <input type="text"
                                                                                   name="date_start"
                                                                                   class="form-control form-control-sm finish-input
                                                                                          {{ $isIgnored ? 'is-ignored' : '' }}
                                                                                          {{ ($isIgnored || $lockDates) ? 'fp-locked' : '' }}"
                                                                                   value="{{ optional($main?->date_start)->format('Y-m-d') }}"
                                                                                   placeholder="..."
                                                                                   data-fp
                                                                                   @if($isIgnored || $lockDates) disabled @endif
                                                                                   @if($lockDates) data-fp-locked @endif>
                                                                            @if($isIgnored || $lockDates)
                                                                                <span class="lock-icon text-warning"
                                                                                      data-tippy-content="{{ $isApprovedTask ? 'Edit in Sales → WO → Approval Date' : 'This row is ignored' }}">
                                                                                  <i class="bi bi-lock-fill"></i>
                                                                            </span>
                                                                            @endif
                                                                        </div>
                                                                    </form>
                                                                @else
                                                                    {{-- пусто, но ячейка есть, чтобы сетка была --}}
                                                                    <span class="text-muted small">—</span>
                                                                @endif
                                                            </td>
                                                        @endif


                                                        {{-- FINISH --}}
                                                        <td @class(['is-ignored' => $isIgnored])>
                                                            <div class="position-relative d-inline-block w-100">
                                                                <form method="POST"
                                                                      action="{{ $action }}"
                                                                      data-no-spinner
                                                                      class="js-main-inline-ajax js-ajax"
                                                                      data-gt-id="{{ $gt->id }}"
                                                                      data-success="Finish date saved"
                                                                      @if($isApprovedTask) data-tippy-content="Edit in Sales → WO → Approval Date"@endif
                                                                >
                                                                    @csrf
                                                                    @if($main)
                                                                        @method('PATCH')
                                                                    @endif

                                                                    @unless($main)
                                                                        <input type="hidden" name="workorder_id"
                                                                               value="{{ $current_workorder->id }}">
                                                                        <input type="hidden" name="task_id"
                                                                               value="{{ $task->id }}">
                                                                    @endunless

                                                                    <input type="text"
                                                                           name="date_finish"
                                                                           @unless($canManageTasks) aria-label="Date submitted" @endunless
                                                                           class="form-control form-control-sm finish-input
                                                                               {{ $isIgnored ? 'is-ignored' : '' }}
                                                                               {{ ($isIgnored || $lockDates) ? 'fp-locked' : '' }}"
                                                                           value="{{ optional($main?->date_finish)->format('Y-m-d') }}"
                                                                           placeholder="..."
                                                                           data-fp

                                                                           @if($isIgnored || $lockDates) disabled @endif
                                                                           @if($lockDates) data-fp-locked @endif>

                                                                    @if($isIgnored || $lockDates)
                                                                        <span class="lock-icon text-warning"
                                                                              data-tippy-content="{{ $isApprovedTask ? 'Edit in Sales → WO → Approval Date' : 'This row is ignored' }}">
                                                                              <i class="bi bi-lock-fill"></i>
                                                                        </span>
                                                                    @endif

                                                                </form>
                                                            </div>
                                                        </td>
                                                    </tr>

                                                @empty
                                                    <tr>
                                                        <td colspan="{{ $canManageTasks ? ($showStartCol ? 4 : 3) : 2 }}"
                                                            class="text-center text-muted small py-3">
                                                            No tasks
                                                        </td>
                                                    </tr>
                                                @endforelse
                                                </tbody>
                                            </table>
                                            </div>
</div>
@endforeach
                                            @endif
                                            {{-- Workorder Notes --}}

                                            @php
                                                $notesAppearanceAvailable = \Illuminate\Support\Facades\Route::has('workorders.notes.appearance')
                                                    && is_file(public_path('js/mains/notes-appearance.js'));
                                            @endphp
                                            <div class="wo-notes-box main-notes-block flex-shrink-0"
                                                 data-appearance-url="{{ $notesAppearanceAvailable ? route('workorders.notes.appearance', $current_workorder) : '' }}"
                                                 @if($user->roleIs('Admin')) data-main-archived-tasks="{{ route('mains.archived-tasks', $current_workorder) }}" @endif
                                                 data-appearance="{{ json_encode($current_workorder->notes_appearance ?? []) }}">
                                                {{-- Header --}}
                                                <div class="wo-notes-head">
                                                    <div class="wo-notes-format">
                                                        <div class="wo-notes-title">Workorder Notes</div>
                                                        @if($notesAppearanceAvailable)
                                                        <button type="button" class="btn btn-outline-info btn-sm wo-notes-tools-toggle" aria-label="Text formatting" title="Text formatting" aria-expanded="false" aria-controls="wo-notes-tools"><i class="bi bi-brush" aria-hidden="true"></i></button>
                                                        @endif
                                                        @if($user->roleIs('Admin'))
                                                            <button type="button" class="btn btn-sm btn-outline-info text-nowrap flex-shrink-0" id="main-archived-tasks-toggle"
                                                                    aria-expanded="false" aria-controls="main-archived-tasks-panel" data-no-spinner>
                                                                Archived Tasks <i class="bi bi-chevron-down" aria-hidden="true"></i>
                                                                <span class="spinner-border spinner-border-sm ms-1" data-archive-loading aria-hidden="true" hidden></span>
                                                            </button>
                                                        @endif
                                                        @if($notesAppearanceAvailable)
                                                        <div id="wo-notes-tools" class="wo-notes-tools" inert><div class="wo-notes-tools-clip"><div class="wo-notes-tools-inner">
                                                        <button type="button" class="btn btn-outline-secondary btn-sm wo-notes-bold" aria-label="Bold" title="Bold" aria-pressed="false"><strong>B</strong></button>
                                                        @foreach(['#ff3333' => 'Bright red', '#00e676' => 'Bright green', '#ffff00' => 'Bright yellow'] as $noteColor => $noteColorName)
                                                            <button type="button" class="wo-notes-swatch" data-color="{{ $noteColor }}" style="background-color: {{ $noteColor }}" aria-label="{{ $noteColorName }}" title="{{ $noteColorName }}"></button>
                                                        @endforeach
                                                        <select class="form-select form-select-sm wo-notes-size" aria-label="Notes font size" title="Font size">
                                                            <option value="">Auto</option>
                                                            @foreach([12, 14, 16, 18, 20, 24] as $notesSize)
                                                                <option value="{{ $notesSize }}">{{ $notesSize }} px</option>
                                                            @endforeach
                                                        </select>
                                                        <button type="button" class="btn btn-outline-secondary btn-sm wo-notes-style-reset" title="Reset text appearance" aria-label="Reset text appearance">↺</button>
                                                        </div></div></div>
                                                        @endif
                                                    </div>

                                                    <div class="wo-notes-right">
                                                        <div class="wo-notes-hint">autosave on blur / Ctrl+Enter</div>
                                                        <i class="bi bi-save text-warning d-none js-notes-save-indicator"
                                                           title="Unsaved"></i>
                                                        <span
                                                            class="text-muted small d-none js-notes-saving">Saving...</span>
                                                        @if($canManageTasks)
                                                        <button type="button"
                                                                class="btn btn-outline-info btn-sm js-open-wo-notes-log"
                                                                data-url="{{ route('workorders.notes.logs', $current_workorder) }}"
                                                                title="Notes log">
                                                            <i class="bi bi-clock-history"></i>
                                                        </button>
                                                        @endif
                                                    </div>
                                                </div>

                                                @if($user->roleIs('Admin'))
                                                    <div id="main-archived-tasks-panel" class="main-archived-tasks-panel" role="region"
                                                         aria-labelledby="main-archived-tasks-toggle" inert>
                                                        <div class="main-archived-tasks-body" data-archive-content></div>
                                                    </div>
                                                @endif

                                                {{-- Body --}}
                                                <div class="wo-notes-body p-2 pt-1">
                                                    @foreach($ecHolds as $partId => $hold)
                                                        <div class="border-start border-danger border-3 ps-2 mb-1">
                                                            <strong class="badge text-bg-danger">{{ $hold['label'] }}</strong>
                                                            {{ $holdParts[$partId]->component?->part_number }} · S/N {{ $holdParts[$partId]->serial_number ?: '—' }}
                                                            @include('admin.tdr-processes.partials.ec-hold-message')
                                                        </div>
                                                    @endforeach
                                                    @if($scrapNotes->isNotEmpty())
                                                        @include('admin.mains.partials.scrap-notes')
                                                    @endif
                                                    <form method="POST"
                                                          action="{{ route('workorders.notes.update', $current_workorder) }}"
                                                          class="js-ajax"
                                                          data-no-spinner
                                                          data-no-success-toast>
                                                        @csrf
                                                        @method('PATCH')

                                                        <textarea name="notes"
                                                                  class="form-control form-control-sm bg-dark text-light border-secondary wo-notes-textarea"
                                                                  rows="5"
                                                                  placeholder="Type notes..."
                                                                  data-original="{{ $current_workorder->notes ?? '' }}">{{ $current_workorder->notes ?? '' }}</textarea>
                                                    </form>
                                                </div>
                                            </div>

</div>
                                            <div class="border border-info rounded wo-bushings-box main-section-window d-flex flex-column">
                                                <div class="wo-notes-head">
                                                    <div class="wo-notes-title small">
                                                        WO bushing → WO bushing process:
                                                        <span class="text-info">{{ $bushingTotalPcs }}</span> pcs.
                                                    </div>
                                                    <div class="wo-notes-right">
                                                        <span class="text-muted small">{{ $bushingProcessGroupedRows->count() }} {{ __('processes') }}</span>
                                                    </div>
                                                </div>

                                                <div class="p-2 pt-1 wo-bushings-list">
                                                    @forelse($bushingProcessSections as $section)
                                                        @if($loop->first)
                                                            <div class="accordion wo-bush-strip-accordion" id="woBushingStripAccordionshared">
                                                        @endif
                                                                @php
                                                                    $stripCollapseId = 'woBushStrip_gt'.'shared'.'_'.$section['group_key'];
                                                                    $stripHeadingId = 'woBushStrip_gt'.'shared'.'_'.$section['group_key'].'_hdr';
                                                                @endphp
                                                                <div class="accordion-item wo-bush-strip-item border-secondary border-start-0 border-end-0 border-top-0">
                                                                    <h2 class="accordion-header" id="{{ $stripHeadingId }}">
                                                                        @php
                                                                            $stripDone = $section['qty_total'] > 0
                                                                                && (int) $section['finished_total'] === (int) $section['qty_total'];
                                                                        @endphp
                                                                        <button class="accordion-button collapsed wo-bush-strip-btn py-2 px-3 rounded-0"
                                                                                type="button"
                                                                                data-bs-toggle="collapse"
                                                                                data-bs-target="#{{ $stripCollapseId }}"
                                                                                aria-expanded="false"
                                                                                aria-controls="{{ $stripCollapseId }}">
                                                                            <span class="wo-bush-strip-btn-inner d-flex align-items-center min-w-0 flex-grow-1 me-2">
                                                                                <span class="wo-bush-strip-title text-truncate">{{ $section['group_label'] }}</span>
                                                                                <span class="wo-bush-strip-count {{ $stripDone ? 'wo-bush-strip-count--done' : '' }}">
                                                                                    <span class="wo-bush-strip-count-a">{{ $section['finished_total'] }}</span><span class="wo-bush-strip-count-sep">/</span><span class="wo-bush-strip-count-b">{{ $section['qty_total'] }}</span>
                                                                                </span>
                                                                            </span>
                                                                        </button>
                                                                    </h2>
                                                                    <div id="{{ $stripCollapseId }}"
                                                                         class="accordion-collapse collapse"
                                                                         aria-labelledby="{{ $stripHeadingId }}"
                                                                         data-bs-parent="#woBushingStripAccordionshared">
                                                                        <div class="accordion-body p-2 pt-1">
                                                                            @foreach($section['rows'] as $row)
                                                                                <div class="mb-3 wo-bush-process-block">
                                                                                    @php
                                                                                        $rowDone = $row['total_qty'] > 0
                                                                                            && (int) ($row['finished_qty'] ?? 0) === (int) $row['total_qty'];
                                                                                    @endphp
{{--                                                                                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-1">--}}
{{--                                                                                        <div class="small text-info text-truncate">{{ $row['process_label'] }}</div>--}}
{{--                                                                                        <div class="d-flex align-items-center gap-2">--}}
{{--                                                                                            <span class="wo-bush-strip-count wo-bush-strip-count--sm {{ $rowDone ? 'wo-bush-strip-count--done' : '' }}">--}}
{{--                                                                                                <span class="wo-bush-strip-count-a">{{ $row['finished_qty'] ?? 0 }}</span><span class="wo-bush-strip-count-sep">/</span><span class="wo-bush-strip-count-b">{{ $row['total_qty'] }}</span>--}}
{{--                                                                                            </span>--}}
{{--                                                                                        </div>--}}
{{--                                                                                    </div>--}}
                                                                                    <div class="table-responsive">
                                                                                        <table class="table table-sm table-dark table-bordered table-hover mb-0 align-middle wo-bushings-table dir-table">
                                                                                            <colgroup>
                                                                                                <col class="wo-bush-col-part">
                                                                                                <col class="wo-bush-col-ipl">
                                                                                                <col class="wo-bush-col-process">
                                                                                                <col class="wo-bush-col-qty">
                                                                                                <col class="wo-bush-col-ro">
                                                                                                <col class="wo-bush-col-dt">
                                                                                                <col class="wo-bush-col-dt">
                                                                                            </colgroup>
                                                                                            <thead>
                                                                                            <tr>
                                                                                                <th colspan="3">{{ __('Bushings / Process') }}</th>
                                                                                                <th class="text-center wo-bush-col-qty">Qty</th>
                                                                                                <th class="wo-bush-col-ro">RO</th>
                                                                                                <th class="text-center wo-bush-col-dt">Sent</th>
                                                                                                <th class="text-center wo-bush-col-dt">Return</th>
                                                                                            </tr>
                                                                                            </thead>
                                                                                            <tbody>
                                                                                            @foreach($row['batches'] as $batch)
                                                                                                @if(!empty($batch['is_batch']))
                                                                                                    @php
                                                                                                        $batchCollapseId = 'woBushBatchCollapse_gt'.'shared'.'_'.$row['process_group_key'].'_b'.$batch['id'];
                                                                                                        $batchLineCount = count($batch['line_items'] ?? []);
                                                                                                        $batchGroupLabel = $batch['batch_label'] ?? 'B';
                                                                                                        $batchQtySum = collect($batch['line_items'] ?? [])->sum(fn ($i) => (int) ($i['qty'] ?? 0));
                                                                                                        if ($batchQtySum === 0 && isset($batch['qty'])) {
                                                                                                            $batchQtySum = (int) $batch['qty'];
                                                                                                        }
                                                                                                    @endphp
                                                                                                    <tr class="wo-bush-batch-row" data-bush-line-qty="{{ $batchQtySum }}" data-bush-finished="{{ !empty($batch['date_finish']) ? 1 : 0 }}">
                                                                                                        <td colspan="3"
                                                                                                            class="small align-middle wo-bush-batch-toggle user-select-none"
                                                                                                            style="cursor: pointer;"
                                                                                                            data-bs-toggle="collapse"
                                                                                                            data-bs-target="#{{ $batchCollapseId }}"
                                                                                                            role="button"
                                                                                                            tabindex="0"
                                                                                                            title="{{ __('Click to show bushings in this batch') }}">
                                                                                                            <span class="fw-bold text-uppercase">{{ __('Batch') }} {{ $batchGroupLabel }}</span>
                                                                                                            <span class="text-muted small ms-1">({{ $batchLineCount }} {{ __('lines') }})</span>
                                                                                                            <i class="bi bi-chevron-down small ms-1" aria-hidden="true"></i>
                                                                                                        </td>
                                                                                                        <td class="text-center small wo-bush-col-qty align-middle fw-semibold text-info"
                                                                                                            title="{{ __('Sum of quantities in this batch') }}">{{ $batchQtySum }}</td>
                                                                                                        @php
                                                                                                            $batchRoDisplay = $mainReadonlyText($batch['repair_order'] ?? '');
                                                                                                            $batchStartDisplay = $mainReadonlyDate($batch['date_start'] ?? null);
                                                                                                            $batchFinishDisplay = $mainReadonlyDate($batch['date_finish'] ?? null);
                                                                                                        @endphp
                                                                                                        <td class="align-middle wo-bush-col-ro px-1" onclick="event.stopPropagation();">
                                                                                                            <span class="main-readonly-ro {{ $batchRoDisplay !== '' ? 'has-value' : 'is-empty' }}">{{ $batchRoDisplay }}</span>
                                                                                                        </td>
                                                                                                        <td class="align-middle text-center wo-bush-col-dt px-1" onclick="event.stopPropagation();">
                                                                                                            @if($row['process_group_key'] === 'machining')
    <form method="POST" action="{{ route('wo_bushing_batches.updateDate', $batch['id']) }}" class="js-main-inline-ajax js-ajax" data-bushing-batch-dates data-no-spinner>
        @csrf
        @method('PATCH')
        <input type="text" name="date_start" class="form-control form-control-sm js-start finish-input {{ !empty($batch['date_start']) ? 'has-finish' : '' }}"
               data-original="{{ optional($batch['date_start'])->format('Y-m-d') }}" value="{{ optional($batch['date_start'])->format('Y-m-d') }}" placeholder="..." data-fp>
    </form>
@else
    <span class="main-readonly-date {{ $batchStartDisplay !== '' ? 'has-value' : 'is-empty' }}">{{ $batchStartDisplay }}</span>
@endif
                                                                                                        </td>
                                                                                                        <td class="align-middle text-center wo-bush-col-dt px-1" onclick="event.stopPropagation();">
                                                                                                            @if($row['process_group_key'] === 'machining')
    <form method="POST" action="{{ route('wo_bushing_batches.updateDate', $batch['id']) }}" class="js-main-inline-ajax js-ajax" data-bushing-batch-dates data-no-spinner>
        @csrf
        @method('PATCH')
        <input type="text" name="date_finish" class="form-control form-control-sm js-finish finish-input {{ !empty($batch['date_finish']) ? 'has-finish' : '' }}"
               data-original="{{ optional($batch['date_finish'])->format('Y-m-d') }}" value="{{ optional($batch['date_finish'])->format('Y-m-d') }}" placeholder="..." data-fp>
    </form>
@else
    <span class="main-readonly-date {{ $batchFinishDisplay !== '' ? 'has-value' : 'is-empty' }}">{{ $batchFinishDisplay }}</span>
@endif
                                                                                                        </td>
                                                                                                    </tr>
                                                                                                    <tr class="collapse" id="{{ $batchCollapseId }}">
                                                                                                  <td colspan="7" class="p-0 border-secondary bg-opacity-10" style="background: rgba(0,0,0,.15);">
                                                                                                            <div class="wo-bush-batch-nested-wrap">
                                                                                                                <table class="table table-sm table-dark table-bordered mb-0 wo-bush-batch-nested">
                                                                                                                    <tbody>
                                                                                                                    @foreach($batch['line_items'] as $item)
                                                                                                                        @php
                                                                                                                            $__bpn = (string) ($item['part_number'] ?? '');
                                                                                                                            $__bipl = (string) ($item['ipl_num'] ?? '');
                                                                                                                            $__bpd = (string) ($item['process_detail'] ?? '');
                                                                                                                        @endphp
                                                                                                                        <tr>
                                                                                                                            <td class="small wo-bush-col-part px-1" @if($__bpn !== '') title="{{ e($__bpn) }}" @endif>{{ $__bpn !== '' ? $__bpn : '—' }}</td>
                                                                                                                            <td class="small wo-bush-col-ipl" @if($__bipl !== '') title="{{ e($__bipl) }}" @endif>{{ $__bipl !== '' ? $__bipl : '—' }}</td>
                                                                                                                            <td class="small text-info wo-bush-col-process" @if($__bpd !== '') title="{{ e($__bpd) }}" @endif>{{ $__bpd !== '' ? $__bpd : '—' }}</td>
                                                                                                                            <td class="text-center small wo-bush-col-qty">{{ $item['qty'] ?? 0 }}</td>
                                                                                                                        </tr>
                                                                                                                    @endforeach
                                                                                                                    </tbody>
                                                                                                                </table>
                                                                                                            </div>
                                                                                                        </td>
                                                                                                    </tr>
                                                                                                @else
                                                                                                    @php
                                                                                                        $item = $batch['line_items'][0] ?? null;
                                                                                                        $__pn = $item ? (string) ($item['part_number'] ?? '') : '';
                                                                                                        $__ipl = $item ? (string) ($item['ipl_num'] ?? '') : '';
                                                                                                        $__pd = $item ? (string) ($item['process_detail'] ?? '') : '';
                                                                                                        $woBushProcRows = $batch['process_rows'] ?? [[
                                                                                                             'id' => (int) ($batch['id'] ?? 0),
                                                                                                             'repair_order' => (string) ($batch['repair_order'] ?? ''),
                                                                                                             'vendor_id' => $batch['vendor_id'] ?? null,
                                                                                                             'date_start' => $batch['date_start'] ?? null,
                                                                                                            'date_finish' => $batch['date_finish'] ?? null,
                                                                                                        ]];
                                                                                                        $wbr = $woBushProcRows[0] ?? [];
                                                                                                        $woBushRoDisplay = $mainReadonlyText($wbr['repair_order'] ?? '');
                                                                                                        $woBushStartDisplay = $mainReadonlyDate($wbr['date_start'] ?? null);
                                                                                                        $woBushFinishDisplay = $mainReadonlyDate($wbr['date_finish'] ?? null);
                                                                                                    @endphp
                                                                                                    <tr data-bush-line-qty="{{ (int) ($item['qty'] ?? 0) }}">
                                                                                                        <td class="small wo-bush-col-part" @if($__pn !== '') title="{{ e($__pn) }}" @endif>{{ $__pn !== '' ? $__pn : '—' }}</td>
                                                                                                        <td class="small wo-bush-col-ipl" @if($__ipl !== '') title="{{ e($__ipl) }}" @endif>{{ $__ipl !== '' ? $__ipl : '—' }}</td>
                                                                                                        <td class="small text-info wo-bush-col-process" @if($__pd !== '') title="{{ e($__pd) }}" @endif>{{ $__pd !== '' ? $__pd : '—' }}</td>
                                                                                                        <td class="text-center wo-bush-col-qty">{{ $item['qty'] ?? 0 }}</td>
                                                                                                        <td class="wo-bush-col-ro">
                                                                                                            <span class="main-readonly-ro {{ $woBushRoDisplay !== '' ? 'has-value' : 'is-empty' }}">{{ $woBushRoDisplay }}</span>
                                                                                                        </td>
                                                                                                        <td class="text-center wo-bush-col-dt">
                                                                                                            <span class="main-readonly-date {{ $woBushStartDisplay !== '' ? 'has-value' : 'is-empty' }}">{{ $woBushStartDisplay }}</span>
                                                                                                        </td>
                                                                                                        <td class="text-center wo-bush-col-dt">
                                                                                                            <span class="main-readonly-date {{ $woBushFinishDisplay !== '' ? 'has-value' : 'is-empty' }}">{{ $woBushFinishDisplay }}</span>
                                                                                                        </td>
                                                                                                    </tr>
                                                                                                @endif
                                                                                            @endforeach
                                                                                            </tbody>
                                                                                        </table>
                                                                                    </div>
                                                                                </div>
                                                                            @endforeach
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                        @if($loop->last)
                                                            </div>
                                                        @endif
                                                    @empty
                                                        <div class="text-muted small">No bushings for this workorder.</div>
                                                    @endforelse
                                                </div>
                                            </div>
</div>
</div>

                            </div>

                        </div>
                    </div>

                    {{-- Right panel: Components / Processes --}}
                    <div class="bottom-col right border-info gradient-pane p-1">

                        @if($stdListTdrProcesses && $stdListTdrProcesses->isNotEmpty())
                            <div class="req_standart main-std-processes-block main-section-window border border-info rounded mb-2 w-100">
                                <div class="main-section-head">
                                    <h6 class="mb-0 text-primary">STD Processes</h6>
                                </div>
                                <table class="table table-sm table-dark table-bordered table-hover mb-0 align-middle dir-table">
                                    <colgroup>
                                        <col class="main-col-ignore">
                                        <col class="main-col-tech">
                                        <col class="main-col-name">
                                        <col class="main-col-ro">
                                        <col class="main-col-date">
                                        <col class="main-col-date">
                                    </colgroup>
                                    <thead>
                                    <tr>
                                        <th class="fw-normal text-muted small text-center">I</th>
                                        <th class="fw-normal text-muted small text-center">Technik</th>
                                        <th class="fw-normal text-muted small">List</th>
                                        <th class="fw-normal text-muted small text-center">RO
                                        </th>
                                        <th class="fw-normal text-muted small text-center main-date-cell">Sent
                                        </th>
                                        <th class="fw-normal text-muted small text-center main-date-cell">Returned
                                        </th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    @php
                                        $stdRows = [
                                            'stress' => 'Stress relief list',
                                            'ndt' => 'NDT list',
                                            'cad' => 'CAD list',
                                            'paint' => 'Paint list',
                                        ];
                                    @endphp
                                    @foreach($stdRows as $key => $label)
                                        @php $pr = $stdListTdrProcesses->get($key); @endphp
                                        @if($pr)
                                            @php
                                                $isClosed = !empty($pr->date_finish);
                                                $isIgnoredStd = (bool) ($pr->ignore_row ?? false);
                                                $startEditedBy = $pr->dateStartUpdatedBy?->selection_name ?: $pr->date_start_user;
                                                $finishEditedBy = $pr->dateFinishUpdatedBy?->selection_name ?: $pr->date_finish_user;
                                                $dateUserName = ! empty($pr->date_finish)
                                                    ? ($finishEditedBy ?: '—')
                                                    : (! empty($pr->date_start) ? ($startEditedBy ?: '—') : '—');
                                                $startDateTitle = $startEditedBy ? ('Start date last edited by ' . $startEditedBy) : 'Start date editor: not recorded';
                                                $finishDateTitle = $finishEditedBy ? ('Finish date last edited by ' . $finishEditedBy) : 'Finish date editor: not recorded';
                                                $stdRoDisplay = $mainReadonlyText($pr->repair_order ?? '');
                                                $stdStartDisplay = $mainReadonlyDate($pr->date_start);
                                                $stdFinishDisplay = $mainReadonlyDate($pr->date_finish);
                                                $stdCanEditDates = (bool) ($pr->processName?->allowsManualDateEditing() ?? false);
                                            @endphp
                                            <tr data-closed="{{ $isClosed ? 1 : 0 }}" data-std-row="1"
                                                class="{{ $isIgnoredStd ? 'text-muted std-ignored-row' : '' }}">
                                                <td class="text-center align-middle std-ignore-cell">
                                                    @if(in_array($key, ['ndt', 'cad', 'stress', 'paint'], true))
                                                        <form method="POST"
                                                              action="{{ route('workorder_std_processes.updateIgnoreRow', $pr) }}"
                                                              class="js-ajax d-inline"
                                                              data-success="Row ignored"
                                                              data-no-spinner>
                                                            @csrf
                                                            @method('PATCH')
                                                            <input type="hidden" name="ignore_row" value="0">
                                                            <input type="checkbox"
                                                                   name="ignore_row"
                                                                   value="1"
                                                                   class="form-check-input m-0 js-std-ignore-row"
                                                                   {{ $pr->ignore_row ? 'checked' : '' }}
                                                                   onchange="window.applyStdIgnoreState?.(this);">
                                                        </form>
                                                    @endif
                                                </td>
                                                <td class="text-center small text-info js-last-user"
                                                    data-tippy-content="
                                                        <span style='color:#adb5bd'>Sent date editor:</span>
                                                        <span style='color:#0dcaf0;font-weight:500'>
                                                            {{ $startEditedBy ?? '—' }}
                                                        </span>
                                                        <br>
                                                        <span style='color:#adb5bd'>Returned date editor:</span>
                                                        <span style='color:#20c997;font-weight:500'>
                                                            {{ $finishEditedBy ?? '—' }}
                                                        </span>">
                                                    {{ $dateUserName }}
                                                </td>
                                                <td>
                                                    <span class="text-info">{{ $label }}</span>
                                                </td>
                                                <td>
                                                    <span class="main-readonly-ro {{ $stdRoDisplay !== '' ? 'has-value' : 'is-empty' }}">{{ $stdRoDisplay }}</span>
                                                </td>
                                                <td class="main-date-cell">
                                                    @if($stdCanEditDates)
                                                        <form method="POST"
                                                              action="{{ route('workorder_std_processes.updateDate', $pr) }}"
                                                              class="js-main-inline-ajax js-ajax"
                                                              data-no-spinner>
                                                            @csrf
                                                            @method('PATCH')
                                                            <input type="text"
                                                                   name="date_start"
                                                                   class="form-control form-control-sm js-start finish-input js-std-editable {{ $pr->date_start ? 'has-finish' : '' }}"
                                                                   value="{{ optional($pr->date_start)->format('Y-m-d') }}"
                                                                   placeholder="..."
                                                                   title="{{ $startDateTitle }}"
                                                                   data-fp
                                                                   @if($isIgnoredStd) disabled @endif>
                                                        </form>
                                                    @else
                                                        <span class="main-readonly-date {{ $stdStartDisplay !== '' ? 'has-value' : 'is-empty' }}" title="{{ $startDateTitle }}">{{ $stdStartDisplay }}</span>
                                                    @endif
                                                </td>
                                                <td class="main-date-cell">
                                                    @if($stdCanEditDates)
                                                        <form method="POST"
                                                              action="{{ route('workorder_std_processes.updateDate', $pr) }}"
                                                              class="js-main-inline-ajax js-ajax"
                                                              data-no-spinner>
                                                            @csrf
                                                            @method('PATCH')
                                                            <input type="text"
                                                                   name="date_finish"
                                                                   class="form-control form-control-sm js-finish finish-input js-std-editable {{ $pr->date_finish ? 'has-finish' : '' }}"
                                                                   value="{{ optional($pr->date_finish)->format('Y-m-d') }}"
                                                                   placeholder="..."
                                                                   title="{{ $finishDateTitle }}"
                                                                   data-fp
                                                                   @if($isIgnoredStd) disabled @endif>
                                                        </form>
                                                    @else
                                                        <span class="main-readonly-date {{ $stdFinishDisplay !== '' ? 'has-value' : 'is-empty' }}" title="{{ $finishDateTitle }}">{{ $stdFinishDisplay }}</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endif
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        <div class="main-parts-processes-block main-section-window border border-info rounded">
                            <div class="main-section-head">
                                <div class="d-flex align-items-center gap-2">
                                    <h6 class="mb-0 text-primary">Parts & Repair Processes</h6>
                                    <span class="text-info">({{ $components->count() }})</span>
                                </div>
                            </div>
                            <div class="list-group list-group-flush main-parts-scroll">
                                @if($mainEcEntries->isNotEmpty())
                                    <div class="list-group-item bg-transparent p-2">
                                        <table class="table table-sm dir-table mb-0">
                                            <caption class="caption-top py-1">
                                                @can('ec.access')
                                                    <a href="{{ route('ec.register.index', ['q' => $current_workorder->number]) }}">EC</a>
                                                @else
                                                    EC
                                                @endcan
                                            </caption>
                                            <thead><tr><th>Part No.</th><th>Approval No.</th><th class="main-date-cell">Sent</th><th class="main-date-cell">Received</th></tr></thead>
                                            <tbody>
                                            @foreach($mainEcEntries as $entry)
                                                <tr data-main-ec-entry="{{ $entry->id }}">
                                                    <td title="{{ $entry->description }}">{{ $entry->affected_part_number ?: $entry->assembly_part_number ?: '—' }}</td>
                                                    <td>{{ $entry->approval_number ?: '—' }}</td>
                                                    @include('admin.mains.partials.ec-date-cells', ['entry' => $entry])
                                                </tr>
                                            @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif
                            @if($components->isEmpty())
                                <div class="text-muted small">
                                    No components with processes.
                                </div>
                            @else
                                    @foreach($components as $cmp)
                                    <div class="list-group-item bg-transparent text-light border-secondary p-0">
                                        @forelse($cmp->tdrs as $tdr)
                                            @php
                                                $prs = $tdr->tdrProcesses->filter(function ($p) {
                                                    return $p->processName
                                                        && \App\Models\ProcessName::normalizedNameKey($p->processName->identityName()) !== 'inspect'
                                                        && ($p->processName->show_in_process_picker !== false
                                                            || \App\Models\ProcessName::isExactEcName($p->processName->identityName()))
                                                        && !((bool) ($p->ignore_row ?? false));
                                                });
                                                $travelerProcesses = $prs->filter(function ($p) {
                                                    return (bool) ($p->in_traveler ?? false);
                                                })->sortBy('id')->values();
                                                $travelerGroups = $travelerProcesses->groupBy(function ($p) {
                                                    return (int) (($p->traveler_group ?? null) ?: 1);
                                                })->sortKeys();
                                                $nonTravelerProcesses = $prs->filter(function ($p) {
                                                    return !$p->in_traveler || \App\Models\ProcessName::isExactEcName($p->processName?->identityName());
                                                })->values();
                                                $mainProcessRows = collect();
                                                foreach ($travelerGroups as $travelerGroup => $travelerGroupProcesses) {
                                                    $mainProcessRows->push([
                                                        'type' => 'traveler',
                                                        'traveler_group' => (int) $travelerGroup,
                                                        'processes' => $travelerGroupProcesses,
                                                        'sort_order' => (int) ($travelerGroupProcesses->min('sort_order') ?? 999999),
                                                        'id' => (int) ($travelerGroupProcesses->min('id') ?? 0),
                                                    ]);
                                                }
                                                foreach ($nonTravelerProcesses as $pr) {
                                                    $mainProcessRows->push([
                                                        'type' => 'process',
                                                        'process' => $pr,
                                                        'sort_order' => (int) ($pr->sort_order ?? 999999),
                                                        'id' => (int) ($pr->id ?? 0),
                                                    ]);
                                                }
                                                $mainProcessRows = $mainProcessRows->sortBy([
                                                    ['sort_order', 'asc'],
                                                    ['id', 'asc'],
                                                ])->values();
                                            @endphp
                                            @if($mainProcessRows->isNotEmpty())
                                                @php
                                                    $partUrl = $isDraftMain ? null : route('tdrs.show', [
                                                        'id' => $current_workorder->id, 'part_processes' => $tdr->id,
                                                    ]);
                                                    $states = $scrapStates->get($tdr->id, []);
                                                @endphp
                                                <div class="mt-2 ps-2">
                                                    <table
                                                        class="table table-sm table-dark table-bordered table-hover mb-2 align-middle dir-table">
                                                        <colgroup>
                                                            <col class="main-col-tech">
                                                            <col class="main-col-name">
                                                            <col class="main-col-ro">
                                                            <col class="main-col-date">
                                                            <col class="main-col-date">
                                                        </colgroup>
                                                        <thead>
                                                        @if($tdr->isScrapped())
                                                            <tr>
                                                                <th colspan="5" class="text-start">
                                                                    <button type="button" class="main-traveler-toggle flex-wrap w-100" data-scrap-toggle
                                                                            @if($partUrl) data-part-url="{{ $partUrl }}" title="{{ __('Click to expand or collapse. Double-click to open Part Processes.') }}" @endif
                                                                            data-no-spinner
                                                                            aria-expanded="false" aria-controls="scrap-history-{{ $tdr->id }}">
                                                                        <span class="scrap-chevron" aria-hidden="true">▶</span>
                                                                        <strong>{{ $cmp->name ?? ('#'.$cmp->id) }}</strong>
                                                                        <span class="badge text-bg-danger" title="{{ $tdr->scrap_reason }}">{{ $tdr->replaced_by_tdr_id ? 'Scrap & Order New' : 'Scrap only' }}</span>
                                                                        @if(filled($tdr->serial_number))<span>S/N {{ $tdr->serial_number }}</span>@endif
                                                                        <span class="text-muted small">({{ $cmp->ipl_num ?? '—' }}) · P/N {{ $cmp->part_number ?? '—' }}</span>
                                                                        @if($prs->contains(fn ($p) => $p->date_start && !$p->date_finish && $p->isExternalDispatch()))
                                                                            <span class="badge text-bg-warning">Awaiting return</span>
                                                                        @endif
                                                                    </button>
                                                                </th>
                                                            </tr>
                                                        @endif
                                                        <tr>
                                                            <th class="fw-normal text-muted text-center">Technik</th>
                                                            <th>
                                                                @if($tdr->isScrapped())
                                                                    Process
                                                                @else
                                                                    <div class="text-info">
                                                                        @if($partUrl)
                                                                            <button type="button" class="main-part-name" data-part-url="{{ $partUrl }}"
                                                                                    title="{{ __('Double-click to open Part Processes') }}" data-no-spinner>
                                                                                {{ $cmp->name ?? ('#'.$cmp->id) }}
                                                                            </button>
                                                                        @else
                                                                            {{ $cmp->name ?? ('#'.$cmp->id) }}
                                                                        @endif
                                                                        &nbsp;&nbsp;
                                                                        @if(isset($ecHolds[$tdr->id]))
                                                                            <span class="badge text-bg-danger" title="{{ $ecHolds[$tdr->id]['reference'] }} · {{ $ecHolds[$tdr->id]['reason'] }}">{{ $ecHolds[$tdr->id]['label'] }}</span>
                                                                            {{ $tdr->serial_number }}
                                                                        @endif
                                                                        <span class="text-muted" style="font-size: 12px;">
                                                                            ({{ $cmp->ipl_num ?? '—' }}) &nbsp;&nbsp; p/n: {{ $cmp->part_number ?? '—' }}
                                                                        </span>
                                                                    </div>
                                                                @endif
                                                            </th>
                                                            <th class="fw-normal text-muted text-center">RO</th>
                                                            <th class="fw-normal text-muted text-center main-date-cell">Sent</th>
                                                            <th class="fw-normal text-muted text-center main-date-cell">Returned</th>
                                                        </tr>
                                                        </thead>
                                                        {{-- Show all filters active work only. A reopened scrap history always includes completed rows. --}}
                                                        <tbody @if($tdr->isScrapped()) id="scrap-history-{{ $tdr->id }}" data-scrap-history hidden @endif>
                                                        @foreach($mainProcessRows as $mainProcessRow)
                                                            @if($mainProcessRow['type'] === 'traveler')
                                                                @php
                                                                    $travelerGroup = $mainProcessRow['traveler_group'];
                                                                    $travelerGroupProcesses = $mainProcessRow['processes'];
                                                                    $travelerLeader = $travelerGroupProcesses->sortBy([
                                                                        ['sort_order', 'asc'],
                                                                        ['id', 'asc'],
                                                                    ])->first();
                                                                    $datedTravelerProcesses = $travelerGroupProcesses->reject(
                                                                        fn ($p) => \App\Models\ProcessName::isExactEcName($p->processName?->identityName())
                                                                    );
                                                                    $dateLeader = $datedTravelerProcesses->sortBy([['sort_order', 'asc'], ['id', 'asc']])->first();
                                                                    $trClosed = $datedTravelerProcesses->isNotEmpty() && $datedTravelerProcesses->every(function ($p) {
                                                                        return ! empty($p->date_finish);
                                                                    });
                                                                    $trStartEditedBy = $dateLeader?->dateStartUpdatedBy?->selection_name ?: $dateLeader?->date_start_user;
                                                                    $trFinishEditedBy = $dateLeader?->dateFinishUpdatedBy?->selection_name ?: $dateLeader?->date_finish_user;
                                                                    $trDateUserName = ! empty($dateLeader?->date_finish)
                                                                        ? ($trFinishEditedBy ?: '—')
                                                                        : (! empty($dateLeader?->date_start) ? ($trStartEditedBy ?: '—') : '—');
                                                                    $trStartDateTitle = $trStartEditedBy ? ('Start date last edited by ' . $trStartEditedBy) : 'Start date editor: not recorded';
                                                                    $trFinishDateTitle = $trFinishEditedBy ? ('Finish date last edited by ' . $trFinishEditedBy) : 'Finish date editor: not recorded';
                                                                    $trRoDisplay = $mainReadonlyText($travelerLeader->repair_order ?? '');
                                                                    $trStartDisplay = $mainReadonlyDate($dateLeader?->date_start);
                                                                    $trFinishDisplay = $mainReadonlyDate($dateLeader?->date_finish);
                                                                @endphp
                                                            <tr @unless($tdr->isScrapped()) data-closed="{{ $trClosed ? 1 : 0 }}" @endunless
                                                                data-traveler-row="1"
                                                                data-main-traveler-id="main-traveler-{{ (int) $tdr->id }}-{{ (int) $travelerGroup }}"
                                                                data-qa-process-id="{{ (int) ($travelerLeader->id ?? 0) }}">
                                                                <td class="text-center small text-info js-last-user"
                                                                    data-tippy-content="
                                                                    <span style='color:#adb5bd'>Sent date editor:</span>
                                                                    <span style='color:#0dcaf0;font-weight:500'>
                                                                        {{ $trStartEditedBy ?? '—' }}
                                                                        </span>
                                                                        <br>
                                                                        <span style='color:#adb5bd'>Returned date editor:</span>
                                                                        <span style='color:#20c997;font-weight:500'>
                                                                        {{ $trFinishEditedBy ?? '—' }}
                                                                        </span>">
                                                                    {{ $trDateUserName }}
                                                                </td>
                                                                <td>
                                                                    <button type="button"
                                                                            class="main-traveler-toggle"
                                                                            data-main-traveler-toggle="main-traveler-{{ (int) $tdr->id }}-{{ (int) $travelerGroup }}"
                                                                            aria-expanded="false"
                                                                            aria-controls="main-traveler-{{ (int) $tdr->id }}-{{ (int) $travelerGroup }}">
                                                                        <i class="bi bi-chevron-right" aria-hidden="true"></i>
                                                                        <span>Traveler {{ (int) $travelerGroup }}</span>
                                                                        <span class="text-muted small">({{ $travelerGroupProcesses->count() }})</span>
                                                                    </button>
                                                                </td>

                                                                <td>
                                                                    <span class="main-readonly-ro {{ $trRoDisplay !== '' ? 'has-value' : 'is-empty' }}">{{ $trRoDisplay }}</span>
                                                                </td>

                                                                <td class="main-date-cell">
                                                                    <span class="main-readonly-date {{ $trStartDisplay !== '' ? 'has-value' : 'is-empty' }}" title="{{ $trStartDateTitle }}">{{ $trStartDisplay }}</span>
                                                                </td>
                                                                <td class="main-date-cell">
                                                                    <span class="main-readonly-date {{ $trFinishDisplay !== '' ? 'has-value' : 'is-empty' }}" title="{{ $trFinishDateTitle }}">{{ $trFinishDisplay }}</span>
                                                                </td>
                                                            </tr>
                                                            <tr id="main-traveler-{{ (int) $tdr->id }}-{{ (int) $travelerGroup }}"
                                                                class="main-traveler-detail-row"
                                                                data-main-traveler-details="main-traveler-{{ (int) $tdr->id }}-{{ (int) $travelerGroup }}"
                                                                hidden>
                                                                <td colspan="5">
                                                                    <div class="main-traveler-composition" aria-label="{{ __('Traveler composition') }}">
                                                                        @foreach($travelerGroupProcesses->sortBy([['sort_order', 'asc'], ['id', 'asc']])->values() as $travelerProcessIndex => $travelerProcess)
                                                                            <div class="main-traveler-process">
                                                                                <span class="text-muted">{{ $travelerProcessIndex + 1 }}.</span>
                                                                                <span class="main-traveler-process-name">{{ $travelerProcess->processName?->name ?? '—' }}</span>
                                                                                @if(isset($states['traveler_performed'][$travelerGroup][$travelerProcess->id]))
                                                                                    <span class="text-muted small">{{ $states['traveler_performed'][$travelerGroup][$travelerProcess->id] ? 'Performed' : 'Not performed' }}</span>
                                                                                @elseif(isset($states[$travelerProcess->id]))
                                                                                    <span class="text-muted small">{{ $states[$travelerProcess->id] }}</span>
                                                                                @endif
                                                                            </div>
                                                                        @endforeach
                                                                    </div>
                                                                </td>
                                                            </tr>
                                                            @elseif(\App\Models\ProcessName::isExactEcName($mainProcessRow['process']->processName?->identityName()))
                                                                @php
                                                                    $pr = $mainProcessRow['process'];
                                                                    $ecEntry = $mainEcByProcess[$pr->id] ?? null;
                                                                @endphp
                                                                <tr data-main-ec-process="{{ $pr->id }}" data-qa-process-id="{{ $pr->id }}">
                                                                    <td class="text-center">—</td>
                                                                    <td>
                                                                        @can('ec.access')
                                                                            <a href="{{ route('ec.register.index', ['q' => $current_workorder->number]) }}">EC</a>
                                                                        @else
                                                                            EC
                                                                        @endcan
                                                                        @if(filled($ecEntry?->approval_number))
                                                                            <span class="text-muted small ms-1">{{ $ecEntry->approval_number }}</span>
                                                                        @endif
                                                                        @if(isset($states[$pr->id]))
                                                                            <span class="text-muted small ms-1">{{ $states[$pr->id] }}</span>
                                                                        @endif
                                                                    </td>
                                                                    <td><span class="main-readonly-ro">{{ $mainReadonlyText($pr->repair_order ?? '') }}</span></td>
                                                                    @include('admin.mains.partials.ec-date-cells', ['entry' => $ecEntry])
                                                                </tr>
                                                            @else
                                                                @php
                                                                    $pr = $mainProcessRow['process'];
                                                                    $isClosed = !empty($pr->date_finish);
                                                                    $startEditedBy = $pr->dateStartUpdatedBy?->selection_name ?: $pr->date_start_user;
                                                                    $finishEditedBy = $pr->dateFinishUpdatedBy?->selection_name ?: $pr->date_finish_user;
                                                                    $dateUserName = ! empty($pr->date_finish)
                                                                        ? ($finishEditedBy ?: '—')
                                                                        : (! empty($pr->date_start) ? ($startEditedBy ?: '—') : '—');
                                                                    $startDateTitle = $startEditedBy ? ('Start date last edited by ' . $startEditedBy) : 'Start date editor: not recorded';
                                                                    $finishDateTitle = $finishEditedBy ? ('Finish date last edited by ' . $finishEditedBy) : 'Finish date editor: not recorded';
                                                                    $processRoDisplay = $mainReadonlyText($pr->repair_order ?? '');
                                                                    $processStartDisplay = $mainReadonlyDate($pr->date_start);
                                                                    $processFinishDisplay = $mainReadonlyDate($pr->date_finish);
                                                                    $processCanEditDates = !$tdr->isScrapped() && !isset($ecHolds[$tdr->id]) && (bool) ($pr->processName?->allowsManualDateEditing() ?? false);
                                                                    $processCanEditFinishDate = $processCanEditDates
                                                                        && (
                                                                            \App\Models\ProcessName::normalizedNameKey($pr->processName?->identityName()) !== 'paint'
                                                                            || (auth()->user()?->canEditPaintFinishDate() ?? false)
                                                                        );
                                                                @endphp

                                                            <tr @unless($tdr->isScrapped()) data-closed="{{ $isClosed ? 1 : 0 }}" @endunless
                                                                data-qa-process-id="{{ (int) $pr->id }}">
                                                                <td class="text-center small text-info js-last-user"
                                                                    data-tippy-content="
                                                                    <span style='color:#adb5bd'>Sent date editor:</span>
                                                                    <span style='color:#0dcaf0;font-weight:500'>
                                                                        {{ $startEditedBy ?? '—' }}
                                                                        </span>
                                                                        <br>
                                                                        <span style='color:#adb5bd'>Returned date editor:</span>
                                                                        <span style='color:#20c997;font-weight:500'>
                                                                        {{ $finishEditedBy ?? '—' }}
                                                                        </span>">
                                                                    {{ $dateUserName }}
                                                                </td>
                                                                <td>
                                                                    {{ $pr->processName->name ?? '—' }}
                                                                    @if(isset($states[$pr->id]))
                                                                        <span class="text-muted small ms-1">{{ $states[$pr->id] }}</span>
                                                                    @endif
                                                                </td>

                                                                <td>
                                                                    <span class="main-readonly-ro {{ $processRoDisplay !== '' ? 'has-value' : 'is-empty' }}">{{ $processRoDisplay }}</span>
                                                                        {{-- только просмотр --}}
                                                                </td>

                                                                <td class="main-date-cell">
                                                                    @if($processCanEditDates)
                                                                        <form method="POST"
                                                                              action="{{ route('tdrprocesses.updateDate', $pr) }}"
                                                                              class="js-main-inline-ajax js-ajax"
                                                                              data-no-spinner>
                                                                            @csrf
                                                                            @method('PATCH')
                                                                            <input type="text"
                                                                                   name="date_start"
                                                                                   class="form-control form-control-sm js-start finish-input {{ $pr->date_start ? 'has-finish' : '' }}"
                                                                                   value="{{ optional($pr->date_start)->format('Y-m-d') }}"
                                                                                   placeholder="..."
                                                                                   title="{{ $startDateTitle }}"
                                                                                   data-fp>
                                                                        </form>
                                                                    @else
                                                                        <span class="main-readonly-date {{ $processStartDisplay !== '' ? 'has-value' : 'is-empty' }}" title="{{ $startDateTitle }}">{{ $processStartDisplay }}</span>
                                                                    @endif
                                                                </td>
                                                                <td class="main-date-cell">
                                                                    @if($processCanEditFinishDate)
                                                                        <form method="POST"
                                                                              action="{{ route('tdrprocesses.updateDate', $pr) }}"
                                                                              class="js-main-inline-ajax js-ajax"
                                                                              data-no-spinner>
                                                                            @csrf
                                                                            @method('PATCH')
                                                                            <input type="text"
                                                                                   name="date_finish"
                                                                                   class="form-control form-control-sm js-finish finish-input {{ $pr->date_finish ? 'has-finish' : '' }}"
                                                                                   value="{{ optional($pr->date_finish)->format('Y-m-d') }}"
                                                                                   placeholder="..."
                                                                                   title="{{ $finishDateTitle }}"
                                                                                   data-fp>
                                                                        </form>
                                                                    @else
                                                                        <span class="main-readonly-date {{ $processFinishDisplay !== '' ? 'has-value' : 'is-empty' }}" title="{{ $finishDateTitle }}">{{ $processFinishDisplay }}</span>
                                                                    @endif
                                                                </td>
                                                            </tr>
                                                            @endif
                                                        @endforeach
                                                        </tbody>
                                                    </table>
                                                </div>
                                            @endif
                                        @empty
                                            <div class="text-muted small">
                                                No TDRs for this component on this workorder.
                                            </div>
                                        @endforelse
                                    </div>
                                    @endforeach
                            @endif
                            </div>
                        </div>
                    </div>

                    </div>
                    @if(auth()->user()?->roleIs(['Admin', 'Manager', 'Technician', 'Team Leader']))
                    <section id="main-ro-panel" class="main-ro-panel border border-info" role="tabpanel" aria-labelledby="main-ro-tab"
                             data-ro-url="{{ route('mains.quantum-ro-lines', $current_workorder) }}">
                        <div class="main-ro-content" data-ro-content aria-live="polite"></div>
                    </section>
                    @endif
                    <div class="main-tab-resize-handle" data-main-tab-resize title="Drag to resize"></div>
                </div>
                @endunless

            </div>
        </div>
    </div>

    @unless($isDraftMain)
    @if($canManageTasks)
    <div class="modal fade" id="woNotesLogModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content bg-dark text-light border-secondary">
                <div class="modal-header border-secondary">
                    <h6 class="modal-title">Workorder Notes Log</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>

                <div class="modal-body">
                    <div class="table-responsive">
                        <table class="table table-dark table-bordered align-middle dir-table mb-0">
                            <thead>
                            <tr class="text-muted small">
                                <th style="width: 270px;">Date</th>
                                <th style="width: 280px;">User</th>
                                <th style="width: 35%;">Old</th>
                                <th style="width: 35%;">New</th>
                            </tr>
                            </thead>
                            <tbody id="woNotesLogTbody">
                            <tr>
                                <td colspan="4" class="text-muted small">Loading...</td>
                            </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="modal-footer border-secondary">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
    @endif

    {{-- Форма для delete через модалку (mains / tdrprocesses) --}}
    <form id="deleteForm" method="POST" class="d-none">
        @csrf
        @method('DELETE')
    </form>

    @include('components.delete')

    @include('admin.mains.partials.modals')
    @include('admin.mains.partials.technician-history', ['workorder' => $current_workorder])
    @if($manual_id)
        @include('admin.mains.partials.manual-drawings')
    @endif
    @include('admin.tdrs.partials.show-modals', ['pdfLibraryOnly' => true])
    @endunless

    @if($scrapNotes->isNotEmpty())
        @include('admin.ec.register.part-processes-dialog')
    @endif
@endsection

@section('scripts')
    <script src="{{ asset('js/manual-drawings.js') }}?v={{ filemtime(public_path('js/manual-drawings.js')) }}"></script>

    <script>
        window.aiCurrentWorkorder = {
            id: {{ (int)($current_workorder->id ?? 0) }},
            number: {{ (int)($current_workorder->number ?? 0) }},
            manual_id: {{ (int)($manual_id ?? 0) }}
        };
        window.currentWorkorderId = {{ (int)($current_workorder->id ?? 0) }};
    </script>

    <script>
        (function initMainWorkorderJumpWhenReady() {
            function initMainWorkorderJump() {
                const root = document.querySelector('[data-main-workorder-jump]');
                if (!root || root.dataset.jumpReady === 'true') return;

                const trigger = root.querySelector('[data-main-workorder-jump-trigger]');
                const form = root.querySelector('[data-main-workorder-jump-form]');
                const input = root.querySelector('[data-main-workorder-jump-input]');
                const resolveUrl = root.dataset.resolveUrl || '';
                let requestController = null;

                if (!trigger || !form || !input || !resolveUrl) return;
                root.dataset.jumpReady = 'true';

                function setOpen(isOpen) {
                    trigger.classList.toggle('d-none', isOpen);
                    form.classList.toggle('d-none', !isOpen);
                    trigger.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
                    input.classList.remove('is-invalid');

                    if (isOpen) {
                        input.value = '';
                        window.requestAnimationFrame(() => input.focus());
                    }
                }

                function normalizeNumber(value) {
                    const compact = String(value || '').trim().replace(/[\s#-]+/g, '');
                    const prefixed = compact.match(/^w(?:o)?(\d+)$/i);
                    const number = prefixed ? prefixed[1] : compact;

                    return /^\d{1,10}$/.test(number) && Number(number) > 0 ? number : '';
                }

                function showError(message) {
                    input.disabled = false;
                    input.classList.add('is-invalid');
                    input.focus();
                    input.select();

                    const text = message || root.dataset.searchErrorMessage || 'Unable to find this workorder.';
                    if (typeof window.showNotification === 'function') {
                        window.showNotification(text, 'error');
                    }
                }

                trigger.addEventListener('click', () => setOpen(true));

                form.addEventListener('submit', async (event) => {
                    event.preventDefault();

                    const number = normalizeNumber(input.value);
                    if (!number) {
                        showError(root.dataset.invalidMessage);
                        return;
                    }

                    requestController?.abort();
                    requestController = new AbortController();
                    input.disabled = true;
                    input.classList.remove('is-invalid');

                    try {
                        const url = new URL(resolveUrl, window.location.origin);
                        url.searchParams.set('number', number);

                        const response = await fetch(url.toString(), {
                            credentials: 'same-origin',
                            signal: requestController.signal,
                            headers: {
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest'
                            },
                            spinner: false
                        });
                        const data = await response.json().catch(() => ({}));

                        if (!response.ok || data.ok !== true || !data.url) {
                            throw new Error(data.message || root.dataset.searchErrorMessage);
                        }

                        if (typeof window.showLoadingSpinner === 'function') window.showLoadingSpinner();
                        window.location.assign(data.url);
                    } catch (error) {
                        if (error.name !== 'AbortError') showError(error.message);
                    } finally {
                        requestController = null;
                        input.disabled = false;
                    }
                });

                input.addEventListener('input', () => input.classList.remove('is-invalid'));
                input.addEventListener('keydown', (event) => {
                    if (event.key !== 'Escape') return;
                    event.preventDefault();
                    setOpen(false);
                    trigger.focus();
                });

                document.addEventListener('pointerdown', (event) => {
                    if (!form.classList.contains('d-none') && !root.contains(event.target)) {
                        setOpen(false);
                    }
                });
            }

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', initMainWorkorderJump, { once: true });
            } else {
                initMainWorkorderJump();
            }
        })();
    </script>

    @unless($isDraftMain)
    <script src="{{ asset('js/tdrs/show/pdf-badge-handler.js') }}?v={{ hash_file('sha256', public_path('js/tdrs/show/pdf-badge-handler.js')) }}"></script>
    <script src="{{ asset('js/tdrs/show/pdf-library-handler.js') }}?v={{ hash_file('sha256', public_path('js/tdrs/show/pdf-library-handler.js')) }}"></script>
    <script src="{{ asset('js/tdrs/show/pdf-viewer-handler.js') }}?v={{ filemtime(public_path('js/tdrs/show/pdf-viewer-handler.js')) }}"></script>
    <script src="{{ asset('js/tdrs/show/pdf-upload-handler.js') }}?v={{ hash_file('sha256', public_path('js/tdrs/show/pdf-upload-handler.js')) }}"></script>
    <script src="{{ asset('js/tdrs/show/pdf-delete-handler.js') }}?v={{ hash_file('sha256', public_path('js/tdrs/show/pdf-delete-handler.js')) }}"></script>
    <script src="{{ asset('js/tdrs/show/show-main.js') }}?v={{ hash_file('sha256', public_path('js/tdrs/show/show-main.js')) }}"></script>
    @if(\Illuminate\Support\Facades\Route::has('workorders.notes.appearance') && is_file(public_path('js/mains/notes-appearance.js')))
        <script src="{{ asset('js/mains/notes-appearance.js') }}?v={{ filemtime(public_path('js/mains/notes-appearance.js')) }}"></script>
    @endif

    {{--  Общие --}}
    @include('admin.mains.partials.js.mains-common')

    <script src="{{ asset('js/mains/process-dates.js') }}?v={{ filemtime(public_path('js/mains/process-dates.js')) }}"></script>
    @if($showTasks)
        <script src="{{ asset('js/mains/general-tasks.js') }}?v={{ filemtime(public_path('js/mains/general-tasks.js')) }}"></script>
    @endif
    @if($user->roleIs('Admin'))
        <script src="{{ asset('js/mains/archived-tasks.js') }}?v={{ filemtime(public_path('js/mains/archived-tasks.js')) }}" defer></script>
    @endif

    <script src="{{ asset('js/mains/ro-matrix.js') }}?v={{ filemtime(public_path('js/mains/ro-matrix.js')) }}"></script>

    {{-- Parts / PO / TDRS / Training --}}
    @include('admin.mains.partials.js.mains-parts-training')

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            (function initMainTabs() {
                const allowedTabs = @json($mainTabs);
                const shell = document.querySelector('[data-main-tabs]');
                if (!shell) return;

                const woId = shell.dataset.woId || '';
                const settingsScope = 'mains.show';
                const tabKey = woId ? `activeTab:${woId}` : 'activeTab:default';
                const sizeKeyPrefix = woId ? `panelWidth:${woId}:` : 'panelWidth:default:';
                const resizeHandle = shell.querySelector('[data-main-tab-resize]');
                const roPanel = shell.querySelector('[data-ro-url]');
                let roLoading = false;
                let roLoadedAt = 0;
                let activeTab = 'overview';
                let tabSelectedByUser = false;
                let roMatrix = null;

                function hideRoPopovers() {
                    roMatrix?.hide();
                }

                document.addEventListener('keydown', event => {
                    if (event.key === 'Escape') hideRoPopovers();
                });

                async function loadRoLines() {
                    if (!roPanel || roLoading || Date.now() - roLoadedAt < 30000) return;
                    roLoading = true;
                    const content = roPanel.querySelector('[data-ro-content]');
                    roMatrix?.destroy();
                    roMatrix = null;
                    content.setAttribute('aria-busy', 'true');
                    content.innerHTML = '<p class="p-3 text-muted">Loading synchronized RO lines…</p>';
                    try {
                        const response = await fetch(roPanel.dataset.roUrl, {
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            cache: 'no-store',
                        });
                        if (!response.ok || response.redirected) throw new Error('RO request failed');
                        const data = await response.json();
                        if (typeof data.html !== 'string') throw new Error('Invalid RO response');
                        content.innerHTML = data.html;
                        roMatrix = window.initWorkorderRoMatrix(content);
                        roLoadedAt = Date.now();
                    } catch (error) {
                        content.innerHTML = '<p class="p-3 text-danger" role="alert">Could not load RO lines. Reopen the RO tab to retry.</p>';
                    } finally {
                        roLoading = false;
                        content.setAttribute('aria-busy', 'false');
                    }
                }


                function readQaMainTarget() {
                    const match = window.location.hash.match(/^#qa-main:(.+)$/);
                    return match ? new URLSearchParams(match[1]) : null;
                }

                async function readTab() {
                    const hashTab = readQaMainTarget()?.get('tab');
                    if (hashTab && allowedTabs.includes(hashTab)) {
                        return hashTab;
                    }

                    let tab = document.documentElement.getAttribute('data-main-tab') || 'overview';
                    tab = await window.UserUiSettings.get(settingsScope, tabKey, tab);
                    return allowedTabs.includes(tab) ? tab : 'overview';
                }

                async function activateMainTab(tab, { save = true } = {}) {
                    if (!allowedTabs.includes(tab)) tab = 'overview';
                    activeTab = tab;
                    hideRoPopovers();
                    document.documentElement.setAttribute('data-main-tab', tab);
                    shell.dataset.activeMainTab = tab;
                    if (tab === 'ro') loadRoLines();
                    await applySavedWidth(tab);
                    if (activeTab !== tab) return;

                    shell.querySelectorAll('.main-tab-btn').forEach((btn) => {
                        const active = btn.dataset.mainTab === tab;
                        btn.classList.toggle('active', active);
                        btn.setAttribute('aria-selected', active ? 'true' : 'false');
                    });

                    if (typeof initDatePickers === 'function') initDatePickers();
                    if (typeof window.__mainsInitDatePickers === 'function') window.__mainsInitDatePickers();

                    if (save) {
                        window.UserUiSettings.set(settingsScope, tabKey, tab);
                    }
                }

                function clampWidth(width, shellWidth) {
                    const min = Math.min(520, shellWidth);
                    const max = shellWidth;
                    return Math.max(min, Math.min(max, width));
                }

                function widthKey(tab) {
                    return `${sizeKeyPrefix}${tab}`;
                }

                async function applySavedWidth(tab) {
                    if (tab === 'overview') {
                        shell.style.removeProperty('--main-tab-panel-width');
                        return;
                    }

                    const width = await window.UserUiSettings.get(settingsScope, widthKey(tab), '');
                    if (activeTab !== tab) return;

                    const parsedWidth = Number.parseInt(width, 10);
                    if (Number.isFinite(parsedWidth) && parsedWidth > 0) {
                        shell.style.setProperty('--main-tab-panel-width', `${Math.max(520, parsedWidth)}px`);
                    } else {
                        shell.style.setProperty('--main-tab-panel-width', '100%');
                    }
                }

                shell.addEventListener('click', (e) => {
                    const btn = e.target.closest('.main-tab-btn');
                    if (!btn) return;
                    tabSelectedByUser = true;
                    activateMainTab(btn.dataset.mainTab);
                });

                resizeHandle?.addEventListener('pointerdown', (e) => {
                    if (activeTab === 'overview') return;
                    e.preventDefault();

                    const rect = shell.getBoundingClientRect();
                    resizeHandle.setPointerCapture?.(e.pointerId);
                    shell.classList.add('is-resizing-main-tab');

                    const onMove = (moveEvent) => {
                        const width = clampWidth(moveEvent.clientX - rect.left, rect.width);
                        shell.style.setProperty('--main-tab-panel-width', `${Math.round(width)}px`);
                    };

                    const onUp = (upEvent) => {
                        const width = clampWidth(upEvent.clientX - rect.left, rect.width);
                        shell.style.setProperty('--main-tab-panel-width', `${Math.round(width)}px`);
                        window.UserUiSettings.set(settingsScope, widthKey(activeTab), String(Math.round(width)));
                        shell.classList.remove('is-resizing-main-tab');
                        resizeHandle.releasePointerCapture?.(upEvent.pointerId);
                        document.removeEventListener('pointermove', onMove);
                        document.removeEventListener('pointerup', onUp);
                        document.removeEventListener('pointercancel', onUp);
                    };

                    document.addEventListener('pointermove', onMove);
                    document.addEventListener('pointerup', onUp);
                    document.addEventListener('pointercancel', onUp);
                });

                function focusQaMainTarget() {
                    const params = readQaMainTarget();
                    if (!params) return;

                    const tab = params.get('tab') || 'overview';
                    activateMainTab(tab, { save: false });
                    const requestedHash = window.location.hash;

                    window.setTimeout(async () => {
                        if (window.location.hash !== requestedHash) return;
                        const field = params.get('field') || '';
                        const esc = (value) => window.CSS?.escape ? CSS.escape(value) : String(value).replace(/"/g, '\\"');
                        let target = null;
                        const taskId = params.get('task');
                        const processId = params.get('process');

                        if (taskId) {
                            target = document.querySelector(`[data-main-task-id="${esc(taskId)}"] [name="${esc(field)}"]`);
                        } else if (processId) {
                            target = document.querySelector(`[data-qa-process-id="${esc(processId)}"] [name="${esc(field)}"]`);
                        }

                        if (!target) return;

                        const gtId = params.get('general_task') || target.closest('form')?.dataset.gtId;
                        if (gtId) {
                            document.querySelector(`.js-gt-btn[data-gt-id="${esc(gtId)}"]`)?.click();
                        }

                        window.setTimeout(() => {
                            const visibleTarget = target._flatpickr?.altInput || target;
                            visibleTarget.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'center' });
                            visibleTarget.classList.add('qa-main-target-highlight');
                            visibleTarget.focus?.({ preventScroll: true });
                            window.setTimeout(() => visibleTarget.classList.remove('qa-main-target-highlight'), 4600);
                        }, 120);
                    }, 450);
                }

                (async () => {
                    const savedTab = await readTab();
                    if (tabSelectedByUser) return;
                    await activateMainTab(savedTab, { save: false });
                    focusQaMainTarget();
                })();
                window.addEventListener('hashchange', focusQaMainTarget);
            })();

            window.applyStdIgnoreState = function (checkbox, data = null) {
                const tr = checkbox?.closest?.('tr');
                if (!tr) return;

                const isIgnored = !!checkbox.checked;
                tr.classList.toggle('std-ignored-row', isIgnored);
                tr.classList.toggle('text-muted', isIgnored);

                tr.querySelectorAll('.js-std-editable').forEach((el) => {
                    el.disabled = isIgnored;
                    if (el._flatpickr?.altInput) {
                        el._flatpickr.altInput.readOnly = isIgnored;
                        el._flatpickr.altInput.classList.toggle('fp-locked', isIgnored);
                        el._flatpickr.altInput.style.cursor = isIgnored ? 'not-allowed' : '';
                        el._flatpickr.altInput.disabled = isIgnored;
                    }
                });

                if (!isIgnored && typeof window.__mainsInitDatePickers === 'function') {
                    window.__mainsInitDatePickers();
                }

                tr.querySelectorAll('.js-std-editable').forEach((el) => {
                    if (!isIgnored && el._flatpickr) {
                        const hasServerValue = data && Object.prototype.hasOwnProperty.call(data, el.name);
                        const value = String(hasServerValue ? (data[el.name] || '') : (el.value || '')).trim();
                        if (hasServerValue) {
                            el.value = value;
                            el.dataset.original = value;
                        }
                        if (value) {
                            el._flatpickr.setDate(value, false, 'Y-m-d');
                        } else {
                            el._flatpickr.clear(false);
                        }
                    }
                });
            };

            document.querySelectorAll('.js-std-ignore-row').forEach((cb) => {
                window.applyStdIgnoreState(cb);
            });

            // 1) submit
            document.addEventListener('submit', (e) => {
                const form = e.target;
                if (!form?.classList?.contains('js-ajax')) return;

                e.preventDefault();
                if (typeof window.ajaxSubmit === 'function') window.ajaxSubmit(form);
            }, true);

            // 2) change — для дат и прочего
            document.addEventListener('change', (e) => {
                const input = e.target;
                if (!input?.closest) return;

                const form = input.closest('form.js-ajax');
                if (!form) return;

                if (input.name === 'repair_order') return;
                if (input.name === 'notes') return;

                // js-main-inline-ajax: даты сохраняются через flatpickr onChange → requestSubmit → submit
                // (иначе дубль ajaxSubmit вместе с этим change).
                if (form.classList.contains('js-main-inline-ajax') &&
                    (input.name === 'date_start' || input.name === 'date_finish')) {
                    return;
                }

                if (typeof window.ajaxSubmit === 'function') window.ajaxSubmit(form);
            }, true);

            // 3) input — индикатор 💾 для repair_order
            document.addEventListener('input', (e) => {
                const input = e.target;
                if (!input || !input.closest) return;

                if (input?.name !== 'repair_order') return;

                const form = input.closest?.('form.js-ajax');
                if (!form) return;

                const original = input.getAttribute('data-original') ?? '';
                const icon = form.querySelector('.save-indicator');
                if (!icon) return;

                icon.classList.toggle('d-none', (input.value ?? '') === original);
            }, true);

            // 4) focusout — сохранить repair_order (blur не всплывает; focusout — да, надёжнее для делегирования)
            document.addEventListener('focusout', (e) => {
                const input = e.target;
                if (!input || !input.closest) return;
                if (input?.name !== 'repair_order') return;

                const form = input.closest?.('form.js-ajax');
                if (!form) return;

                const original = input.getAttribute('data-original') ?? '';
                if ((input.value ?? '') === original) return;

                if (typeof window.ajaxSubmit === 'function') window.ajaxSubmit(form);
            }, true);

            // 5) Enter в repair_order — сохранить
            document.addEventListener('keydown', (e) => {
                const input = e.target;
                if (input?.name !== 'repair_order') return;

                if (e.key === 'Enter') {
                    e.preventDefault();

                    const form = input.closest?.('form.js-ajax');
                    if (!form) return;

                    const original = input.getAttribute('data-original') ?? '';
                    if ((input.value ?? '') === original) return;

                    if (typeof window.ajaxSubmit === 'function') window.ajaxSubmit(form);
                }
            }, true);

            @if($canManageTasks)
            document.querySelector('.js-open-wo-notes-log')?.addEventListener('click', async (e) => {
                const url = e.currentTarget.dataset.url;
                const tbody = document.getElementById('woNotesLogTbody');
                if (!url || !tbody) return;

                tbody.innerHTML = `<tr><td colspan="4" class="text-muted small">Loading...</td></tr>`;

                try {
                    const res = await fetch(url, {headers: {'X-Requested-With': 'XMLHttpRequest'}});
                    const json = await res.json();

                    const rows = (json?.data || []);
                    if (!rows.length) {
                        tbody.innerHTML = `<tr><td colspan="4" class="text-muted small">No logs</td></tr>`;
                    } else {
                        tbody.innerHTML = rows.map(r => `
                <tr>
                    <td class="text-muted small">${escapeHtml(r.date ?? '')}</td>
                    <td class="text-info small">${escapeHtml(r.user ?? '')}</td>
                    <td><div class="small" style="white-space:pre-wrap">${escapeHtml(r.old ?? '')}</div></td>
                    <td><div class="small" style="white-space:pre-wrap">${escapeHtml(r.new ?? '')}</div></td>
                </tr>
            `).join('');
                    }

                    const modalEl = document.getElementById('woNotesLogModal');
                    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
                    modal.show();

                } catch (err) {
                    tbody.innerHTML = `<tr><td colspan="4" class="text-danger small">Error loading logs</td></tr>`;
                }
            });
            function escapeHtml(value) {
                return String(value ?? '')
                    .replaceAll('&', '&amp;')
                    .replaceAll('<', '&lt;')
                    .replaceAll('>', '&gt;')
                    .replaceAll('"', '&quot;')
                    .replaceAll("'", '&#039;');
            }
            @endif

            // WO bushing accordion: после раскрытия полосы прокручиваем ВНЕШНИЙ скролл-контейнер к низу
            // раскрытого блока (там, где даты), чтобы не крутить колесо вручную.
            document.addEventListener('shown.bs.collapse', (e) => {
                const collapseEl = e.target;
                if (!collapseEl?.classList?.contains('accordion-collapse')) return;
                if (!collapseEl.closest('.wo-bush-strip-accordion')) return;

                const scroller = collapseEl.closest('.main-gt-scroll-area');
                if (!scroller) return;

                const scrollToBottom = () => {
                    const lastRow =
                        collapseEl.querySelector('.wo-bush-process-block:last-child tr:last-child') ||
                        collapseEl.querySelector('.wo-bush-process-block:last-child') ||
                        collapseEl;

                    if (lastRow?.scrollIntoView) {
                        lastRow.scrollIntoView({ behavior: 'smooth', block: 'end', inline: 'nearest' });
                    }
                    if (typeof scroller.scrollTo === 'function') {
                        scroller.scrollTo({ top: scroller.scrollHeight, behavior: 'smooth' });
                    } else {
                        scroller.scrollTop = scroller.scrollHeight;
                    }
                };

                // На некоторых браузерах высота дочерних таблиц догружается чуть позже.
                requestAnimationFrame(scrollToBottom);
                setTimeout(scrollToBottom, 120);
                setTimeout(scrollToBottom, 260);
            }, true);

        });
    </script>
    <script>
        document.addEventListener('click', (e) => {
            const isShowAll = e.target?.closest?.('#showAll') || e.target?.closest?.('label[for="showAll"]');
            if (!isShowAll) return;

            // ✅ убиваем глобальные click-спиннеры (data-spinner/.press-spinner)
            e.stopImmediatePropagation();
        }, true); // capture
    </script>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            document.querySelectorAll('[data-part-url], [data-scrap-toggle]').forEach(button => {
                const history = document.getElementById(button.getAttribute('aria-controls'));
                let pendingToggle;
                const openPart = () => {
                    clearTimeout(pendingToggle);
                    window.location.assign(button.dataset.partUrl);
                };
                const toggleHistory = () => {
                    history.hidden = !history.hidden;
                    button.setAttribute('aria-expanded', String(!history.hidden));
                };
                if (button.dataset.partUrl) {
                    button.addEventListener('dblclick', openPart);
                    button.addEventListener('keydown', event => {
                        if (event.key !== 'Enter') return;
                        event.preventDefault();
                        openPart();
                    });
                }
                button.addEventListener('click', event => {
                    if (!history) {
                        if (event.detail === 0) openPart();
                        return;
                    }
                    clearTimeout(pendingToggle);
                    if (!button.dataset.partUrl || event.detail === 0) {
                        toggleHistory();
                    } else if (event.detail === 1) {
                        pendingToggle = setTimeout(toggleHistory, 350);
                    }
                });
            });
            document.querySelectorAll('[data-main-traveler-details]').forEach((detailsRow) => {
                detailsRow.hidden = true;
            });

            document.addEventListener('click', (event) => {
                const toggle = event.target?.closest?.('[data-main-traveler-toggle]');
                if (!toggle) return;

                const tableBody = toggle.closest('tbody');
                const travelerId = toggle.dataset.mainTravelerToggle;
                const detailsRow = tableBody?.querySelector('[data-main-traveler-details="' + travelerId + '"]');
                if (!detailsRow) return;

                const willOpen = toggle.getAttribute('aria-expanded') !== 'true';

                tableBody.querySelectorAll('[data-main-traveler-toggle][aria-expanded="true"]').forEach((otherToggle) => {
                    if (otherToggle === toggle) return;
                    otherToggle.setAttribute('aria-expanded', 'false');
                    const otherId = otherToggle.dataset.mainTravelerToggle;
                    const otherDetails = tableBody.querySelector('[data-main-traveler-details="' + otherId + '"]');
                    if (otherDetails) otherDetails.hidden = true;
                });

                toggle.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
                detailsRow.hidden = !willOpen;
            });
        });
    </script>
    <script>
        document.addEventListener('DOMContentLoaded', () => {

            const STORAGE_KEY = 'avia_show_all_right';
            const checkbox = document.getElementById('showAll');
            if (!checkbox) return;

            function applyFilter(showAll) {
                document.documentElement.dataset.mainShowAll = showAll ? '1' : '0';
                const rightPanel = document.querySelector('.bottom-col.right');
                if (!rightPanel) return;

                rightPanel.querySelectorAll('tr[data-closed]').forEach(tr => {
                    if (tr.dataset.stdRow === '1') {
                        tr.style.display = '';
                        return;
                    }
                    const isClosed = tr.dataset.closed === '1';
                    tr.style.display = (!showAll && isClosed) ? 'none' : '';

                    if (tr.dataset.travelerRow === '1') {
                        const travelerId = tr.dataset.mainTravelerId;
                        const detailsRow = travelerId
                            ? tr.parentElement?.querySelector('[data-main-traveler-details="' + travelerId + '"]')
                            : null;
                        const toggle = tr.querySelector('[data-main-traveler-toggle]');
                        if (detailsRow) {
                            detailsRow.hidden = tr.style.display === 'none'
                                || toggle?.getAttribute('aria-expanded') !== 'true';
                        }
                    }
                });
                window.__mainsInitDatePickers?.();
            }

            window.UserUiSettings.get('mains.show', STORAGE_KEY, false).then((saved) => {
                const showAll = saved === true || saved === '1';
                checkbox.checked = showAll;
                applyFilter(showAll);
            });

            // ✅ реагируем на реальное изменение чекбокса
            checkbox.addEventListener('input', () => {
                const state = checkbox.checked;
                window.UserUiSettings.set('mains.show', STORAGE_KEY, state);
                applyFilter(state);
            });
        });
    </script>
    @endunless

@endsection
