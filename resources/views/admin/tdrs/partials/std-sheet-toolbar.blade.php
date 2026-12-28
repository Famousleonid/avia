@php
    $stdReviewType = match(request()->route()?->getName()) {
        'tdrs.ndtStd' => 'ndt', 'tdrs.cadStd' => 'cad', 'tdrs.stressStd' => 'stress', default => null,
    };
    $stdReviewEditable = $stdReviewType && $current_wo->canEditStdReview(auth()->user());
    $showExcluded = $ndt_show_excluded ?? $cad_show_excluded ?? $stress_show_excluded ?? $paint_show_excluded ?? null;
    $excludedForm = $stdReviewType ?? 'paint';
@endphp
<div class="std-print-toolbar no-print">
    <button class="btn btn-outline-primary" onclick="window.print()">
        Print Form
    </button>
    <button class="btn btn-secondary" data-bs-toggle="modal" data-bs-target="#printSettingsModal">
        Print Settings
    </button>
    @if($stdReviewEditable)
        <button type="button" class="btn btn-outline-primary" id="std-review-open" aria-controls="std-review-editor" aria-expanded="false">+ Add by IPL</button>
    @endif
    @if($showExcluded !== null)
        <button type="button" class="btn btn-outline-secondary" id="{{ $excludedForm }}-toggle-excluded" data-std-toggle-excluded
                aria-pressed="{{ $showExcluded ? 'true' : 'false' }}">
            {{ $showExcluded ? 'Hide crossed-out rows' : 'Show crossed-out rows' }}
        </button>
    @endif
</div>
@if($stdReviewEditable)
    <div class="no-print px-3 mb-2">
        <p id="std-review-error" class="text-danger mb-1" role="alert" hidden></p>
        <div id="std-review-editor" hidden data-csrf="{{ csrf_token() }}" data-workorder-id="{{ $current_wo->id }}"
             data-search-url="{{ route('workorders.std-review.parts', [$current_wo, $stdReviewType]) }}"
             data-update-url="{{ route('workorders.std-review.update', [$current_wo, $stdReviewType, '__part__']) }}">
            <form id="std-review-search" class="d-flex flex-wrap align-items-end gap-2">
                <label>IPL <input type="search" name="ipl" class="form-control form-control-sm" required maxlength="64" autocomplete="off"></label>
                <button class="btn btn-sm btn-outline-secondary" type="submit">Find part</button>
            </form>
            <form id="std-review-save" class="mt-2" hidden>
                <div class="d-flex flex-wrap align-items-end gap-2">
                    <label>Part <select name="component" class="form-select form-select-sm" required></select></label>
                    <label>Process <select name="process" class="form-select form-select-sm" required></select></label>
                    <label>Qty <input name="qty" type="number" class="form-control form-control-sm" min="1" step="1" required style="width:6rem"></label>
                    <button class="btn btn-sm btn-primary" type="submit">Save position</button>
                </div>
            </form>
            <p id="std-review-status" class="my-1" role="status"></p>
        </div>
    </div>
    <script src="{{ asset('js/tdrs/forms/common/std-review.js') }}?v={{ hash_file('sha256', public_path('js/tdrs/forms/common/std-review.js')) }}" defer></script>
@endif
