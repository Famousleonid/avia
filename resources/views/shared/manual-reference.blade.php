<span class="d-inline-flex flex-wrap align-items-baseline gap-1">
    <span>{{ __('Manual:') }} <strong>{{ $referenceManual?->number ?: '—' }}</strong></span>
    <span aria-hidden="true">·</span>
    <span>{{ __('Lib:') }} <strong>{{ filled($referenceManual?->lib) ? $referenceManual->lib : '—' }}</strong></span>
</span>
