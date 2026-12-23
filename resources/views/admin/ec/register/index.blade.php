@extends('admin.master')

@section('style')
    <link rel="stylesheet" href="{{ asset('css/ec-register.css') }}?v={{ hash_file('sha256', public_path('css/ec-register.css')) }}">
@endsection

@section('content')
    <section class="ec-register ec-workbook" aria-labelledby="ec-title"
             data-ec-register-url="{{ route('ec.register.index') }}"
             data-ec-column-state="{{ json_encode($filters['columns'] ?? []) }}"
             data-ec-filter-query="{{ http_build_query($filters) }}"
             data-ec-position="{{ json_encode($position) }}"
             data-ec-correspondence-scope="{{ \App\Models\UserUiSetting::EC_FILTERS_SCOPE }}"
             data-ec-store="{{ route('ec.register.store') }}"
             data-ec-workorders="{{ route('ec.register.workorders') }}"
             data-ec-row-edit="{{ route('ec.register.edit', '__entry__') }}"
             data-ec-row-refresh="{{ route('ec.register.row', '__entry__') }}"
             data-ec-row-update="{{ route('ec.register.update', '__entry__') }}"
             data-ec-row-revisions="{{ route('ec.register.revisions.index', '__entry__') }}"
             data-ec-document-category="{{ route('ec.register.documents.category', ['entry' => '__entry__', 'document' => '__document__']) }}"
             data-ec-document-delete="{{ route('ec.register.documents.destroy', ['entry' => '__entry__', 'document' => '__document__']) }}"
             data-ec-export-url="{{ route('ec.register.export') }}"
             data-ec-row-upload="{{ route('ec.register.upload', '__entry__') }}">
        <h1 id="ec-title" class="visually-hidden">Engineering Concessions</h1>
        <div class="ec-workbook-tools">
            <div class="ec-workbook-summary">
                <span class="ec-register-count text-body-secondary" data-ec-count>
                    <span class="ec-register-count-value" data-ec-count-value>{{ number_format($total) }}</span>
                    <span data-ec-count-label>{{ Str::plural('record', $total) }}</span>
                </span>
                <span class="ec-grid-status text-body-secondary" role="status" data-ec-sheet-status>{{ session('ec_notice') }}</span>
            </div>
            <div class="ec-color-toolbar" role="group" aria-label="Cell formatting">
                @foreach([
                    'background' => ['Fill', ['#ffff00' => 'Yellow', '#92d050' => 'Light green', '#00b0f0' => 'Light blue']],
                    'text' => ['Text', ['#000000' => 'Black', '#ff0000' => 'Red', '#0070c0' => 'Blue']],
                ] as $property => [$label, $swatches])
                    <div class="ec-color-group" role="group" aria-label="{{ $label }} color" data-ec-color-group="{{ $property }}">
                        @if($property === 'background')
                            <svg class="ec-color-icon ec-fill-icon" width="24" height="24" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"
                                 aria-hidden="true" focusable="false">
                                <path d="m2.8 12.1 9.1-9.1 2.2 2.2-9.1 9.1Z" fill="#55b7e2" stroke="none"/>
                                <path d="m2.8 12.1 9.1-9.1 6.9 6.9-9.1 9.1Z"/>
                                <path d="m7.1 2.9 3.6 3.6"/>
                                <path d="M19.6 14.8c.8 1.1 2.2 2.9 2.2 4.3a2.2 2.2 0 0 1-4.4 0c0-1.4 1.4-3.2 2.2-4.3Z" fill="#f08a5d"/>
                            </svg>
                        @else
                            <i class="bi bi-type ec-color-icon" aria-hidden="true"></i>
                        @endif
                        @foreach($swatches as $color => $name)
                            <button type="button" class="ec-color-swatch" style="--ec-swatch: {{ $color }}"
                                    data-ec-color-value="{{ $color }}" aria-label="{{ $label }} color {{ $name }}"
                                    title="{{ $name }}" aria-pressed="false" disabled></button>
                        @endforeach
                        <input type="color" class="ec-custom-color" value="{{ array_key_first($swatches) }}"
                               data-ec-custom-color aria-label="Custom {{ strtolower($label) }} color"
                               title="Custom {{ strtolower($label) }} color" disabled>
                        <button type="button" class="btn btn-outline-secondary btn-sm ec-format-button" data-ec-reset-color
                                aria-label="Reset {{ strtolower($label) }} color" title="Reset {{ strtolower($label) }} color" disabled>
                            <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
                        </button>
                        @if($property === 'text')
                            <button type="button" class="btn btn-outline-secondary btn-sm ec-format-button" data-ec-bold
                                    aria-label="Bold" title="Bold" aria-pressed="false" disabled>
                                <i class="bi bi-type-bold" aria-hidden="true"></i>
                            </button>
                        @endif
                    </div>
                @endforeach
                <input class="form-control form-control-sm ec-quick-search" type="search" maxlength="150"
                       data-ec-quick-search value="{{ $filters['q'] ?? '' }}" placeholder="Search EC…"
                       aria-label="Search EC by Work Order, part number, approval number or description">
            </div>
            <div class="ec-workbook-actions">
                <button type="button" class="btn btn-outline-success btn-sm" data-ec-export title="Export XLS"><i class="bi bi-file-earmark-spreadsheet me-2" aria-hidden="true"></i>XLS</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-ec-print><i class="bi bi-printer me-2" aria-hidden="true"></i>Print</button>
            </div>
        </div>
        @if($errors->any())
            <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
        @endif
        <div class="ec-table-scroll" tabindex="0" aria-label="Form #120 worksheet">
            @include('admin.ec.register.sheet')
        </div>
        <script type="application/json" data-ec-worksheet-rows>@json($worksheetRows)</script>
        <div id="ec-row-pdf-list" class="ec-panel ec-row-pdf-list" data-ec-row-pdf-list aria-label="EC attachments" hidden></div>
        @include('admin.ec.register.pdf-preview')
        <div class="ec-panel ec-row-menu" data-ec-pdf-menu role="menu" aria-label="EC PDF actions" hidden>
            <button class="dropdown-item text-danger" type="button" role="menuitem">
                <i class="bi bi-trash" aria-hidden="true"></i> Delete PDF
            </button>
        </div>
        <div class="ec-panel ec-row-menu" data-ec-row-menu role="menu" aria-label="EC row actions" hidden>
            <button class="dropdown-item" type="button" role="menuitem" data-ec-row-action="open">
                <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Open Form
            </button>
            <button class="dropdown-item" type="button" role="menuitem" data-ec-row-action="file" data-ec-original-action>
                <i class="bi bi-paperclip" aria-hidden="true"></i> Add file
            </button>
            <hr class="dropdown-divider my-1" role="separator" data-ec-original-action>
            <button class="dropdown-item text-danger" type="button" role="menuitem" data-ec-row-action="delete" data-ec-original-action>
                <i class="bi bi-trash" aria-hidden="true"></i> Delete row
            </button>
        </div>
        <dialog class="ec-panel ec-pdf-dialog" data-ec-pdf-dialog aria-labelledby="ec-pdf-title">
            <div class="ec-pdf-dialog-body">
                <div class="ec-pdf-dialog-heading">
                    <div class="ec-pdf-heading-line">
                        <h2 id="ec-pdf-title">Add PDFs</h2>
                        <p class="ec-pdf-destination"><strong data-ec-pdf-workorder></strong><span>Documents → EC</span></p>
                    </div>
                    <button class="btn-close" type="button" data-ec-pdf-close aria-label="Close"></button>
                </div>
                <div class="ec-pdf-drop" data-ec-pdf-drop>
                    <span class="ec-pdf-drop-icon" aria-hidden="true"><i class="bi bi-file-earmark-pdf"></i></span>
                    <span class="ec-pdf-drop-label">Drop PDF files here</span>
                    <p class="ec-pdf-selection" role="status" data-ec-pdf-selection hidden></p>
                    <button class="btn btn-outline-primary" type="button" data-ec-pdf-browse autofocus>Choose PDFs</button>
                    <input type="file" accept=".pdf,application/pdf" data-ec-pdf-input multiple hidden>
                </div>
                <div class="ec-pdf-approval" data-ec-pdf-approval-section>
                    <label for="ec-pdf-approval">Concession number (Approval No.)</label>
                    <input id="ec-pdf-approval" class="form-control" type="text" maxlength="100" autocomplete="off"
                           data-ec-pdf-approval aria-describedby="ec-pdf-approval-help">
                    <p id="ec-pdf-approval-help">Required for Received. The number is saved to Approval No. and used in the PDF name.</p>
                    <p class="ec-pdf-file-name" data-ec-pdf-file-name hidden></p>
                </div>
                <p class="text-danger small m-0" role="alert" data-ec-pdf-error hidden></p>
                <div class="ec-pdf-categories" role="group" aria-labelledby="ec-pdf-category" aria-describedby="ec-pdf-category-help">
                    <div class="ec-pdf-category-heading">
                        <strong id="ec-pdf-category">Category <span>required</span></strong>
                        <p id="ec-pdf-category-help">Add a PDF, then choose a category to upload it.</p>
                    </div>
                    <div class="ec-pdf-category-actions">
                        <button class="btn" type="button" data-ec-pdf-direction="preparation" disabled>
                            <i class="bi bi-folder2-open" aria-hidden="true"></i> Preparation
                        </button>
                        <button class="btn" type="button" data-ec-pdf-direction="send" disabled>
                            <i class="bi bi-send" aria-hidden="true"></i> Send
                        </button>
                        <button class="btn" type="button" data-ec-pdf-direction="received" disabled>
                            <i class="bi bi-inbox" aria-hidden="true"></i> Received
                        </button>
                    </div>
                </div>
            </div>
        </dialog>
        <script type="application/json" data-ec-approval-presets>@json($approvalPresets)</script>
        <script type="application/json" data-ec-approval-actions>@json(\App\Models\EcRegisterEntry::APPROVAL_ACTIONS)</script>
        <div id="ec-approval-menu" class="ec-panel ec-approval-menu" role="group" aria-label="Approval choices" hidden>
            <div class="ec-approval-options" data-ec-approval-options></div>
            <div class="ec-approval-menu-footer">
                <button type="button" class="ec-approval-option ec-approval-manage" data-ec-approval-manage>
                    <i class="bi bi-pencil" aria-hidden="true"></i> Edit approval choices…
                </button>
            </div>
        </div>
        <dialog class="ec-panel ec-approval-presets-dialog" data-ec-approval-dialog aria-labelledby="ec-approval-presets-title">
            <form action="{{ route('ec.register.approval-presets.update') }}" data-ec-approval-form>
                <header class="ec-approval-dialog-header">
                    <h2 class="h6 mb-0" id="ec-approval-presets-title">Edit approval choices</h2>
                    <button type="button" class="btn-close" aria-label="Close" data-ec-approval-cancel></button>
                </header>
                <div class="ec-approval-dialog-body">
                    <p class="small text-body-secondary mb-0">Adding a Sent Date to the main concession applies the first Sent choice. Choose a status for each label, or use Display only.</p>
                    <div class="ec-approval-choice-list" data-ec-approval-rows></div>
                    <button type="button" class="btn btn-sm btn-outline-primary" data-ec-approval-add>
                        <i class="bi bi-plus" aria-hidden="true"></i> Add choice
                    </button>
                    <p class="small text-danger mb-0" role="alert" data-ec-approval-error hidden></p>
                </div>
                <footer class="ec-approval-dialog-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-ec-approval-reload hidden>Load saved choices</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-ec-approval-cancel>Cancel</button>
                    <button type="submit" class="btn btn-sm btn-primary">Save choices</button>
                </footer>
            </form>
        </dialog>
        <div id="ec-workorder-options" class="ec-panel ec-wo-options" role="listbox" aria-label="Matching Work Orders" hidden></div>
        <section id="ec-column-picker" class="ec-panel ec-column-picker" role="dialog" aria-labelledby="ec-column-picker-title" tabindex="-1" hidden>
            <div class="ec-column-picker-heading">
                <strong id="ec-column-picker-title"></strong>
                <button type="button" class="btn-close" aria-label="Close filter" data-ec-filter-close></button>
            </div>
            <div class="ec-column-value-fields" data-ec-value-fields>
                <input class="form-control form-control-sm" type="search" placeholder="Search values" aria-label="Search column values" maxlength="150">
                <div class="ec-column-options"></div>
            </div>
            <div class="ec-column-date-fields" data-ec-date-fields hidden>
                @foreach(['from' => 'From', 'to' => 'To'] as $endpoint => $label)
                    <label>{{ $label }}
                        <span class="ec-column-date-input">
                            <input class="form-control form-control-sm" type="text" placeholder="dd/Mmm/yyyy"
                                   data-project-date data-ec-range-input="{{ $endpoint }}">
                            <i class="bi bi-calendar3" aria-hidden="true"></i>
                        </span>
                    </label>
                @endforeach
            </div>
            <p class="ec-column-message text-body-secondary mb-0" role="status"></p>
            <div class="ec-column-actions">
                <button class="btn btn-sm text-start" type="button" data-ec-column-clear>Clear filter</button>
            </div>
        </section>
    </section>
    <div class="modal ec-card-window" tabindex="-1" aria-labelledby="ec-card-window-title" data-ec-card-modal>
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title" id="ec-card-window-title">EC record</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close EC record"></button>
                </div>
                <iframe title="EC record" data-ec-card-window-frame></iframe>
            </div>
        </div>
    </div>
    @include('admin.ec.register.scrap-dialog')
@endsection

@section('scripts')
    <script src="{{ asset('js/scrap-assembly.js') }}?v={{ filemtime(public_path('js/scrap-assembly.js')) }}" defer></script>
    <script src="{{ asset('js/scrap-reasons.js') }}?v={{ filemtime(public_path('js/scrap-reasons.js')) }}" defer></script>
    <script src="{{ asset('js/ec-scrap.js') }}?v={{ hash_file('sha256', public_path('js/ec-scrap.js')) }}" defer></script>
    <script src="{{ asset('js/ec-worksheet.js') }}?v={{ hash_file('sha256', public_path('js/ec-worksheet.js')) }}" defer></script>
    <script src="{{ asset('js/ec-column-filters.js') }}?v={{ hash_file('sha256', public_path('js/ec-column-filters.js')) }}" defer></script>
    <script src="{{ asset('js/ec-inline-edit.js') }}?v={{ hash_file('sha256', public_path('js/ec-inline-edit.js')) }}" defer></script>
    <script src="{{ asset('js/ec-register.js') }}?v={{ hash_file('sha256', public_path('js/ec-register.js')) }}" defer></script>
@endsection
