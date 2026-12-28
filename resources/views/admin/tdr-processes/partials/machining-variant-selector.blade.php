@php
    $machiningKind = \App\Services\TdrMachiningSelection::kind($current_tdr_processes->processName);
    $machiningVariants = $processNames->concat([$current_tdr_processes->processName])->filter(fn ($name) => \App\Services\TdrMachiningSelection::kind($name) !== null)->unique('id');
@endphp
@if($machiningKind && !$current_tdr->usesStandaloneEc())
    <div class="col-12">
    <label class="form-label" for="machining-variant">{{ __('Process Name') }}</label>
    <select id="machining-variant" name="processes[0][process_names_id]" class="form-select mb-2" data-edit-process-name data-machining-variant data-process-name="{{ $current_tdr_processes->processName?->name }}">
        @foreach($machiningVariants as $variant)
            <option value="{{ $variant->id }}" @selected($variant->id == $current_tdr_processes->process_names_id)>{{ $variant->name }}</option>
        @endforeach
    </select>
    <small class="text-muted d-block mb-3">{{ __('EC adds a linked EC row. Switching to AT keeps an EC row that already has dates.') }}</small>
    </div>
@else
    <input type="hidden" name="processes[0][process_names_id]" data-edit-process-name data-process-name="{{ $processNames->firstWhere('id', $current_tdr_processes->process_names_id)?->name ?? $current_tdr_processes->processName?->name }}" value="{{ $current_tdr_processes->process_names_id }}">
@endif
