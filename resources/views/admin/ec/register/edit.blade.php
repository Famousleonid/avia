@extends(($embedded ?? false) ? 'admin.master-embed' : 'admin.master')

@section('style')
    <link rel="stylesheet" href="{{ asset('css/ec-register.css') }}?v={{ hash_file('sha256', public_path('css/ec-register.css')) }}">
    @if($embedded ?? false)
        <link rel="stylesheet" href="{{ asset('assets/vendor/flatpickr/4.6.13/flatpickr.min.css') }}">
        <script>document.documentElement.dataset.bsTheme = @json($pageTheme);</script>
    @endif
@endsection

@section('content')
    @php
        $revision = $revision ?? null;
        $selection = $selection ?? null;
        $original = $selection === null;
        $linkedPart = $entry->exists ? $entry->tdrProcess?->tdr : null;
        $showProcesses = $entry->exists && $entry->type === 'CONC';
        $hold = $linkedPart && !$linkedPart->isScrapped() ? \App\Services\EcRepairHold::forPart($linkedPart->id) : null;
        $decisionLocked = $linkedPart?->isScrapped() || ($hold['source'] ?? null) === 'oem';
        $canCorrectOem = ($hold['source'] ?? null) === 'oem' && ($original || $revision)
            && \App\Services\EcOemCorrection::permitted(auth()->user())
            && \App\Services\EcOemCorrection::available($entry, $revision);
        $scrapPrompt = $entry->exists && ($original || $revision) ? \App\Services\EcScrap::prompt($entry, $revision) : null;
        $currentFee = $original ? $entry->ec_fee : $revision?->ec_fee;
        $workorderNumber = old('workorder_number', $entry->workorder_number);
        $correspondence = $revision ? 'Rev. '.$revision->number : ($original ? 'Original' : 'New revision');
        $formatActivityValue = static fn (mixed $value) => is_array($value)
            ? json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
            : ($value ?? '—');
        $activity = $revision ? $history->filter(fn ($event) => (int) ($event->details['revision_id'] ?? 0) === $revision->id) : ($history ?? collect());
        $cardRoute = fn ($item = null) => route('ec.register.edit', [
            'entry' => $entry, 'revision' => $item, 'worksheet_query' => request()->query('worksheet_query'),
            'card_window' => ($embedded ?? false) ? 1 : null,
        ]);
    @endphp
    <section class="ec-register ec-case-card" aria-labelledby="ec-title" data-ec-editor
             @if($embedded ?? false) data-ec-card-window @endif
             data-workorders-url="{{ route('ec.register.workorders') }}">
        @unless($embedded ?? false)
            <a class="ec-back" href="{{ $worksheetUrl ?? route('ec.register.index') }}"><i class="bi bi-arrow-left me-2" aria-hidden="true"></i>EC register</a>
        @endunless
        <header class="ec-header">
            <div>
                @if(!($embedded ?? false) && ($workorderNumber || $entry->form_line))
                    <div class="ec-case-identity">{{ $workorderNumber ? 'WO '.preg_replace('/^WO?\s*/i', '', $workorderNumber) : '' }}{{ $workorderNumber && $entry->form_line ? ' · ' : '' }}{{ $entry->form_line ? 'Sec '.$entry->form_line : '' }}</div>
                @endif
                <h1 id="ec-title">{{ $entry->exists ? $entry->description : 'New EC' }}</h1>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
                @if($linkedPart?->isScrapped())
                    <span class="badge text-bg-danger">SCRAPPED</span>
                @else
                    @if($hold)
                        <span class="badge text-bg-danger">{{ $hold['label'] }}</span>
                    @endif
                    @if($canCorrectOem)
                        <button type="button" class="btn btn-outline-secondary" data-correct-oem>Correct OEM Decision</button>
                    @endif
                    @if($scrapPrompt)
                        <button type="button" class="btn btn-outline-danger" data-ec-scrap-open="{{ json_encode($scrapPrompt) }}">Scrap Part</button>
                    @endif
                @endif
                @if($showProcesses)
                    <button type="button" class="btn btn-outline-primary" aria-haspopup="dialog"
                            data-part-processes="{{ route('ec.register.part-processes', $entry) }}"
                            data-correspondence="{{ $correspondence }}">Part Processes</button>
                @endif
                <button type="submit" form="ec-editor-form" class="btn btn-primary">{{ $original ? 'Save record' : 'Save revision' }}</button>
            </div>
        </header>
        @if($hold)
            <div class="small border-start border-danger border-3 px-2">
                {{ $hold['reason'] }} · Stop work ·
                <a href="{{ $entry->id === $hold['entry'] ? $cardRoute($hold['revision']) : route('ec.register.edit', ['entry' => $hold['entry'], 'revision' => $hold['revision'], 'card_window' => ($embedded ?? false) ? 1 : null]) }}">{{ $hold['reference'] }}</a>
                @unless($scrapPrompt) · Open the saved decision to record scrap. @endunless
            </div>
        @endif
        @if($entry->exists && $entry->tdrProcess?->tdr?->isScrapped())
            @php
                $partScrap = \Illuminate\Support\Facades\DB::table('tdr_scraps')
                    ->where('tdr_id', $entry->tdrProcess->tdrs_id)->whereNull('undone_at')->latest('id')->first();
            @endphp
            @if($partScrap)
                @php
                    $source = $partScrap->ec_register_entry_id ? \App\Models\EcRegisterEntry::find($partScrap->ec_register_entry_id) : null;
                    $sourceRev = $source && $partScrap->ec_register_revision_id ? $source->revisions()->find($partScrap->ec_register_revision_id) : null;
                    $basisLabel = $source ? 'Sec '.$source->form_line.' · '.($sourceRev ? 'Rev. '.$sourceRev->number : 'Original').' · '.(\App\Services\EcScrap::denial($source, $sourceRev) ?? 'Form 120') : ($partScrap->basis_label ?? '—');
                @endphp
                <div class="border-start border-danger border-3 px-2 small text-break">
                    <strong>Scrap based on {{ $basisLabel }}</strong> · {{ format_project_date($partScrap->scrapped_on) }}
                    @if(!$source && $entry->isUnsentDraft()) · Cancelled — Part Scrapped @endif
                    <div>{{ $partScrap->reason }} @if($partScrap->description) · {{ $partScrap->description }} @endif</div>
                </div>
            @endif
        @endif
        @if(session('ec_notice'))
            <div role="status" class="alert alert-success" data-ec-card-saved>{{ session('ec_notice') }}</div>
        @endif
        <div class="alert alert-danger" role="alert" data-ec-navigation-error hidden>
            Unable to confirm navigation. Save your changes before leaving.
        </div>
        @if($errors->any())
            <div class="alert alert-danger" role="alert" data-ec-card-invalid>
                @foreach($errors->all() as $message)
                    <div>{{ $message }}</div>
                @endforeach
            </div>
        @endif

        <section class="ec-panel ec-editor-card ec-card-case-details" aria-labelledby="ec-case-details">
            <h2 id="ec-case-details">Case details</h2>
            @include('admin.ec.register.card-case-details')
        </section>

        <div class="ec-editor-grid">
            @if($entry->exists && $entry->type === 'CONC')
                <nav class="ec-card-revisions" aria-label="Concession correspondence">
                    <a href="{{ $cardRoute() }}" @if($original) aria-current="page" @endif>
                        <strong>Original</strong><span>{{ \App\Models\EcRegisterEntry::STATUSES[$entry->status] ?? $entry->status }}</span>
                    </a>
                    @foreach($entry->revisions as $item)
                        <a href="{{ $cardRoute($item->id) }}" @if($revision?->id === $item->id) aria-current="page" @endif>
                            <strong>Rev. {{ $item->number }}</strong><span>{{ $item->correspondenceLabel() }}</span>
                        </a>
                    @endforeach
                    @if($entry->canAddRevision())
                        <a href="{{ $cardRoute('new') }}" @if($selection === 'new') aria-current="page" @endif>
                            <strong>+ Add revision</strong>
                        </a>
                    @endif
                </nav>
            @endif
            <form method="POST" id="ec-editor-form" class="ec-panel ec-editor-card ec-card-submission"
                  action="{{ $original ? ($entry->exists ? route('ec.register.update', $entry) : route('ec.register.store'))
                      : ($revision ? route('ec.register.revisions.update', [$entry, $revision]) : route('ec.register.revisions.store', $entry)) }}">
                @csrf
                @if($original ? $entry->exists : $revision)
                    @method('PATCH')
                    <input type="hidden" name="version" value="{{ old('version', $original ? $entry->version : $revision->version) }}">
                @elseif($original && isset($source))
                    <input type="hidden" name="source" value="{{ $source->id }}">
                @elseif(!$original)
                    <input type="hidden" name="creation_token" value="{{ old('creation_token', Str::uuid()) }}">
                @endif
                @if(!$original)<input type="hidden" name="card" value="1">@endif
                @if($embedded ?? false)<input type="hidden" name="card_window" value="1">@endif
                @if(request()->filled('worksheet_query'))
                    <input type="hidden" name="worksheet_query" value="{{ request()->query('worksheet_query') }}">
                @endif
                <div class="ec-card-section-heading">
                    <h2>Submission and result</h2><span>{{ $correspondence }}</span>
                </div>
                <div class="ec-field-grid">
                    @if($original)
                        <label>Status
                            @if($decisionLocked)
                                <input type="hidden" name="status" value="{{ $entry->status }}">
                                <div class="form-control-plaintext">{{ \App\Models\EcRegisterEntry::STATUSES[$entry->status] ?? $entry->status }}</div>
                            @else
                            <select class="form-select" name="status">
                                @foreach(\App\Models\EcRegisterEntry::STATUSES as $value => $text)
                                    <option value="{{ $value }}" @selected(old('status', $entry->status) === $value)>{{ $text }}</option>
                                @endforeach
                            </select>
                            @endif
                        </label>
                    @else
                        <label>Status
                            <input class="form-control" readonly value="{{ $revision?->correspondenceLabel() ?? 'Draft' }}">
                        </label>
                    @endif
                    @include('admin.ec.register.card-approval')
                    @foreach(['sent_on' => 'Sent on', 'issue_date' => 'Issue Date (OEM)', 'received_on' => 'Received on'] as $field => $label)
                        <label>{{ $label }}
                            @if($original)
                                <input name="{{ $field }}" class="form-control" placeholder="dd/Mmm/yyyy"
                                       data-ec-date-picker value="{{ old($field, format_project_date($entry->$field)) }}">
                            @else
                                <input type="date" name="{{ $field }}" class="form-control"
                                       value="{{ old($field, $revision?->$field?->toDateString()) }}">
                            @endif
                        </label>
                    @endforeach
                    <label class="ec-card-fee">EC Fee (USD)
                        <input name="ec_fee" type="number" min="0" max="9999999999.99" step="0.01" inputmode="decimal"
                               class="form-control" placeholder="—" value="{{ old('ec_fee', $currentFee) }}">
                    </label>
                    <label class="ec-field-wide ec-card-notes">Notes
                        <textarea name="notes" class="form-control" maxlength="4000" rows="3">{{ old('notes', $original ? $entry->notes : $revision?->notes) }}</textarea>
                    </label>
                </div>
            </form>
            <aside class="ec-editor-sidebar">
                @include('admin.ec.register.card-documents')
            </aside>
        </div>
        @if($activity->isNotEmpty())
            <details class="ec-panel ec-card-activity" aria-label="EC activity">
                <summary>Activity <span class="text-body-secondary">{{ $activity->count() }}</span></summary>
                <div class="ec-card-activity-content">
                    @include('admin.ec.register.activity-list', ['events' => $activity->take(2)])
                    @if($activity->count() > 2)
                        <details class="ec-history-more">
                            <summary>
                                <span class="ec-history-show">Show all activity</span>
                                <span class="ec-history-hide">Show less</span>
                            </summary>
                            @include('admin.ec.register.activity-list', ['events' => $activity->skip(2)])
                        </details>
                    @endif
                </div>
            </details>
        @endif
        @include('admin.ec.register.scrap-dialog')
        @if($showProcesses)
            @include('admin.ec.register.part-processes-dialog')
        @endif
        @if($canCorrectOem)
            @include('admin.ec.register.oem-correction')
        @endif
    </section>
@endsection

@section('scripts')
    <script src="{{ asset('js/scrap-assembly.js') }}?v={{ filemtime(public_path('js/scrap-assembly.js')) }}" defer></script>
    <script src="{{ asset('js/scrap-reasons.js') }}?v={{ filemtime(public_path('js/scrap-reasons.js')) }}" defer></script>
    <script src="{{ asset('js/ec-scrap.js') }}?v={{ hash_file('sha256', public_path('js/ec-scrap.js')) }}" defer></script>
    @if($embedded ?? false)
        <script src="{{ asset('assets/vendor/flatpickr/4.6.13/flatpickr.min.js') }}" defer></script>
    @endif
    <script src="{{ asset('js/ec-register.js') }}?v={{ hash_file('sha256', public_path('js/ec-register.js')) }}" defer></script>
@endsection
