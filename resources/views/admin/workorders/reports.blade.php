@extends('admin.master')

@section('style')
<style>
.wo-reports{display:flex;flex:1 1 0;flex-direction:column;min-width:0;min-height:0;overflow:hidden;padding:12px;gap:12px;color:var(--avia-text,var(--bs-body-color))}
.wo-reports>nav,.wo-reports>form,.wo-reports>footer{flex-shrink:0}
.wo-reports-filter{display:flex;flex-wrap:wrap;align-items:end;gap:8px}
.wo-reports-filter label{display:block;font-size:13px;margin-bottom:4px}
.wo-reports-filter input{width:100%;max-width:240px}
.wo-disposition-picker{position:relative;z-index:3}
.wo-disposition-input{position:relative}
.wo-disposition-input input{padding-inline-end:2rem}
.wo-disposition-input input::-webkit-search-cancel-button{display:none}
.wo-disposition-clear{position:absolute;inset-block:0;inset-inline-end:.25rem;border:0;background:transparent;color:var(--avia-text,var(--bs-body-color));padding:0 .4rem}
.wo-disposition-options{position:absolute;inset:100% auto auto 0;width:min(27rem,calc(100vw - 2rem));max-height: min(20rem, 42vh);overflow:auto;margin-top:3px;border:1px solid var(--bs-border-color);border-radius:4px;background:var(--avia-surface-raised,var(--bs-body-bg));box-shadow:0 .45rem 1rem #0004}
.wo-disposition-options [role=option],.wo-disposition-options [role=status]{display:block;padding:.45rem .65rem;color:inherit;text-decoration:none;overflow-wrap:anywhere}
.wo-disposition-options [role=option]:hover,.wo-disposition-options [aria-selected=true]{background:var(--bs-primary-bg-subtle);color:var(--bs-emphasis-color)}
.wo-disposition-options small{display:block;color:var(--bs-secondary-color)}
.wo-reports-scroll{flex:1 1 0;min-height:0;min-width:0;overflow:auto;border:1px solid var(--avia-border,var(--bs-border-color))}
.wo-reports table{width:100%;min-width:720px;border-collapse:separate;border-spacing:0;font-size:13px}
.wo-reports th,.wo-reports td{padding:10px 12px;border-bottom:1px solid var(--avia-border,var(--bs-border-color));vertical-align:middle}
.wo-reports th{position:sticky;top:0;background:var(--avia-surface-raised,var(--bs-body-bg));z-index:1}
.wo-reports-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.wo-reports-more{padding:8px 12px}
.wo-reports tr.wo-report-selected td{background:var(--avia-surface-raised,var(--bs-tertiary-bg))}
.wo-reports footer .pagination{margin:0}
@media(max-width:575.98px){.wo-reports{padding:8px}.wo-reports-filter>div{flex:1 1 130px}.wo-reports-filter input{max-width:none}}
</style>
@endsection

@section('content')
<div class="wo-reports">
    @include('admin.workorders.partials.status-tabs')
    <form class="wo-reports-filter" action="{{ route($listRoute) }}" method="get">
        <div @if($kind === 'disposition') class="wo-disposition-picker" data-disposition-picker @endif>
            <label for="reportsWoNumber">Workorder number</label>
            @if($kind === 'disposition')<div class="wo-disposition-input">@endif
            <input id="reportsWoNumber" name="number" type="search" inputmode="numeric" autocomplete="off" class="form-control" placeholder="Search WO number…" maxlength="20" value="{{ $number !== '' ? $number : $selected?->number }}"
                   @if($kind === 'disposition') role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="dispositionSuggestions" @endif>
            @if($kind === 'disposition')
                <button type="button" class="wo-disposition-clear" data-disposition-clear aria-label="Clear search" {{ $number === '' && !$selected ? 'hidden' : '' }}>
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
                </div>
                <div class="wo-disposition-options" data-disposition-options hidden>
                    <div id="dispositionSuggestions" role="listbox" aria-label="Matching workorders"></div>
                    <span role="status" hidden></span>
                </div>
            @endif
        </div>
        <button type="submit" class="btn btn-outline-info">Search</button>
        @if($kind !== 'disposition' && ($number !== '' || $selected))<a class="btn btn-outline-secondary" href="{{ route($listRoute) }}">Clear</a>@endif
        @error('number')<span class="text-danger" role="alert">{{ $message }}</span>@enderror
    </form>
    @if($workorders !== null)
    <div class="wo-reports-scroll" tabindex="0" aria-label="Workorder reports">
        <table>
            <thead><tr><th scope="col">WO</th><th scope="col">Customer</th><th scope="col">P/N</th><th scope="col">S/N</th><th scope="col">{{ $kind === 'estimate' ? 'Estimate' : 'Disposition' }}</th></tr></thead>
            <tbody data-report-rows>
                @include('admin.workorders.partials.report-rows')
                @if($workorders->isEmpty() && !$showSelectedRow)<tr><td colspan="5">No workorders found.</td></tr>@endif
            </tbody>
        </table>
        @if($kind === 'disposition' && $workorders->nextPageUrl())
            <div class="wo-reports-more" data-report-more>
                <a class="btn btn-sm btn-outline-secondary" href="{{ $workorders->nextPageUrl() }}">Load more</a>
                <span class="ms-2" role="status"></span>
            </div>
        @endif
    </div>
    @endif
    @if($kind === 'estimate')<footer>{{ $workorders->links() }}</footer>@endif
</div>
@endsection

@section('scripts')
@if($kind === 'disposition')
    <script src="{{ asset('js/wo-disposition-list.js') }}?v={{ filemtime(public_path('js/wo-disposition-list.js')) }}" defer></script>
@endif
@endsection
