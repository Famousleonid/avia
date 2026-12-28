@extends('admin.master')

@section('style')
    <style>
        .ec-check {
            display: flex;
            flex: 1 1 auto;
            flex-direction: column;
            min-width: 0;
            min-height: 0;
            overflow: auto;
        }

        .ec-check > :not(.ec-check-results) {
            flex-shrink: 0;
        }

        .ec-check-results {
            flex: 0 1 auto;
            min-height: min(9rem, 25dvh);
            overflow: auto;
        }

        .ec-check-results thead th {
            position: sticky;
            top: 0;
            z-index: 1;
            background-color: var(--avia-surface-raised, var(--bs-body-bg));
        }

        .ec-check-tdr {
            min-width: 54rem;
            table-layout: fixed;
        }

        .ec-check-results:has(.ec-check-tdr) {
            container-type: inline-size;
        }

        .ec-check-tdr-part { width: 27%; }
        .ec-check-tdr-status { width: 15%; }
        .ec-check-tdr-explanation { width: 39%; }
        .ec-check-tdr-decision { width: 19%; }

        .ec-check-tdr > :is(thead, tbody) > tr > * {
            padding: .55rem .75rem;
            overflow-wrap: anywhere;
        }

        .ec-check-tdr .ec-check-guidance {
            background-color: var(--bs-tertiary-bg);
            line-height: 1.4;
        }

        .ec-check-guidance summary { cursor: pointer; }
        .ec-check-decision {
            /* Keep the visually hidden legend inside the table's scroll container. */
            position: relative;
        }

        .ec-check-decision .form-check { min-height: 1.45em; margin-bottom: .2rem; }
        .ec-check-decision .form-select {
            width: calc(100% - 1.5em);
            max-width: 13rem;
            margin: .25rem 0 .35rem 1.5em;
        }

        @container (max-width: 54rem) {
            .ec-check-tdr { min-width: 43rem; }
            .ec-check-tdr-part { width: 23%; }
            .ec-check-tdr-status { width: 19%; }
            .ec-check-tdr-explanation { width: 34%; }
            .ec-check-tdr-decision { width: 24%; }
            .ec-check-tdr > :is(thead, tbody) > tr > * { padding: .45rem .55rem; }
        }

        body:has([data-ec-apply]) #globalConfirmBody {
            max-height: 55dvh;
            overflow: auto;
            overflow-wrap: anywhere;
            white-space: pre-line;
        }
    </style>
@endsection

@section('content')
    <section class="ec-check container-fluid py-3" data-ec-check>
        <div class="small text-body-secondary mb-1"><a href="{{ route('ec.register.index') }}">EC</a> / Check EC</div>
        <div class="d-flex align-items-center flex-wrap gap-2 mb-2">
            <h1 class="h5 mb-0">Check EC</h1>
            @if($source === 'excel')
                <span class="badge text-bg-secondary">Excel preview</span>
            @endif
        </div>
        <p class="small text-body-secondary mb-3">
            @if($source === 'excel')
                Compare workbook values with Form #120.
            @elseif($source === 'legacy')
                Verify the original decision against the supporting document. Record scrap and replacement separately in Form 120.
            @else
                Choose a decision, then use <strong>Review selected</strong> to preview changes and <strong>Apply selected</strong> to save them to Form #120.
            @endif
        </p>
        <nav class="nav nav-pills gap-1 border-bottom pb-2 mb-3" aria-label="Comparison source">
            <a href="{{ route('ec.check.index') }}" class="nav-link py-1 {{ $source === 'tdr' ? 'active' : '' }}"
               @if($source === 'tdr') aria-current="page" @endif>Compare with TDR</a>
            <a href="{{ route('ec.check.index', ['source' => 'excel']) }}" class="nav-link py-1 {{ $source === 'excel' ? 'active' : '' }}"
               @if($source === 'excel') aria-current="page" @endif>Compare with Excel</a>
            <a href="{{ route('ec.check.index', ['source' => 'legacy']) }}" class="nav-link py-1 {{ $source === 'legacy' ? 'active' : '' }}"
               @if($source === 'legacy') aria-current="page" @endif>Review Legacy Decisions</a>
        </nav>
        @if($source === 'legacy')
            @include('admin.ec.check.legacy')
        @endif

        @if($source === 'excel')
            <form method="post" enctype="multipart/form-data" action="{{ route('ec.check.excel') }}"
                  class="border rounded p-3 mb-3">
                @csrf
                <label for="ec-comparison-workbook" class="form-label small mb-1">Form #120 workbook (.xls or .xlsx)</label>
                <div class="d-flex align-items-start flex-wrap gap-2">
                    <input class="form-control form-control-sm w-auto" type="file" id="ec-comparison-workbook"
                           name="workbook" accept=".xls,.xlsx" aria-describedby="ec-workbook-help" required>
                    <button class="btn btn-sm btn-info" type="submit">Preview differences</button>
                </div>
                <div class="form-text" id="ec-workbook-help">Rows are matched by Sec, type, WO and affected part number.</div>
                @error('workbook')<div class="small text-danger mt-2" role="alert">{{ $message }}</div>@enderror
            </form>
        @endif

        @if($source === 'tdr')
            @if($errors->any())
                <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
            @endif
            @if(session('ec_check_applied'))
                <details class="alert alert-success py-2" @if(count(session('ec_check_applied')) <= 5) open @endif>
                    <summary>{{ count(session('ec_check_applied')) }} changes applied</summary>
                    <ul class="mb-0">
                        @foreach(session('ec_check_applied') as $change)
                            <li>
                                {{ match($change['action']) {
                                    'restore' => 'Restored',
                                    'link' => 'Linked',
                                    default => 'Draft created',
                                } }}
                                <a href="{{ route('ec.register.edit', $change['id']) }}">Sec {{ $change['sec'] }}</a>
                                {{ $change['wo'] }}
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endif
        @endif

        @isset($rows)
            <div class="d-flex align-items-baseline flex-wrap gap-2 mb-2">
                @if($source === 'tdr')
                    <strong>TDR and removed records</strong>
                    <span class="small text-body-secondary">Machining (EC) and standalone EC on open workorders</span>
                @else
                    <strong>{{ $filename }}</strong>
                    <span class="small text-body-secondary">{{ $rows->count() }} differences or matches to review</span>
                @endif
                @if($source === 'tdr' && $rows->isNotEmpty())
                    @php($statusCounts = $rows->countBy('status'))
                    <div class="ms-auto d-flex flex-wrap gap-2 align-items-center">
                        <label for="ec-review-filter" class="small">Show</label>
                        <select class="form-select form-select-sm w-auto" id="ec-review-filter" data-ec-filter>
                            <option value="review" selected>Needs review ({{ $rows->count() - ($statusCounts['Linked'] ?? 0) }})</option>
                            @foreach(['Missing', 'Review link', 'Previously removed', 'Linked'] as $status)
                                @isset($statusCounts[$status])
                                    <option value="{{ $status }}">{{ $status }} ({{ $statusCounts[$status] }})</option>
                                @endisset
                            @endforeach
                            <option value="all">All ({{ $rows->count() }})</option>
                        </select>
                    </div>
                @endif
            </div>
            <div class="ec-check-results table-responsive border rounded" role="region" aria-label="EC comparison results"
                 tabindex="0" data-ec-results>
                @if($source === 'tdr')
                    @include('admin.ec.check.tdr')
                @else
                    @include('admin.ec.check.excel')
                @endif
            </div>
            <div @class(['d-flex align-items-center flex-wrap gap-2 py-2', 'justify-content-between' => $source === 'excel'])>
                <span class="small text-body-secondary" data-ec-selected aria-live="polite">0 selected</span>
                <button @class(['btn btn-sm', 'btn-primary' => $source === 'tdr', 'btn-info' => $source === 'excel'])
                        type="button" data-ec-review disabled>Review selected</button>
            </div>
            @if($source === 'tdr')
                <div class="alert alert-danger" role="alert" data-ec-confirm-error hidden>Unable to open confirmation. Reload Check EC and try again.</div>
                <form method="post" action="{{ route('ec.check.apply') }}" data-ec-apply hidden>
                    @csrf
                    <input type="hidden" name="actions">
                </form>
            @else
                <dialog class="rounded border p-3 text-body bg-body" aria-labelledby="ec-review-title" data-ec-confirm>
                    <h2 class="h6" id="ec-review-title">Proposed changes</h2>
                    <ul class="small" data-ec-summary></ul>
                    <form method="dialog">
                        <button class="btn btn-sm btn-outline-secondary" autofocus>Back to comparison</button>
                    </form>
                </dialog>
            @endif
        @endisset
    </section>
@endsection

@section('scripts')
    <script src="{{ asset('js/ec-check.js') }}?v={{ filemtime(public_path('js/ec-check.js')) }}" defer></script>
@endsection
