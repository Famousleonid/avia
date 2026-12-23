@if($canScrapPart && !$tdrProcessRow->processName?->hasIdentity('EC'))
    <button type="button" class="btn btn-outline-danger btn-sm ms-1" title="{{ __('Scrap Part') }}"
            data-scrap-process="{{ $tdrProcessRow->id }}" data-process-name="{{ $processName }}">{{ __('Scrap') }}</button>
@endif
