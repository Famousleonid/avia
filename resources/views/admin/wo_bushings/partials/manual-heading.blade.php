<tr class="bushing-manual-heading" data-manual-id="{{ $headingManual?->id }}">
    <th colspan="{{ $headingColumns }}" scope="rowgroup"
        style="position: static; text-align: left; padding: .65rem .75rem !important; background: var(--bs-tertiary-bg, #303841); color: var(--bs-body-color, #dee2e6); border-top: 2px solid var(--bs-info, #0dcaf0); white-space: normal;">
        {{ __('Manual') }}: <strong>{{ $headingManual?->number ?? '—' }}</strong>
        @if($headingManual?->lib)
            <span class="ms-3 text-muted">Lib: {{ $headingManual->lib }}</span>
        @endif
    </th>
</tr>
