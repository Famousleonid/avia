@php
    $occupiedColumns = $historyLine->processes->map(fn ($row) => \App\Support\WoBushingProcessColumnKey::fromProcess($row->process));
    $availableColumns = collect(array_keys($appendColumnLabels))->diff($occupiedColumns);
@endphp
@if($availableColumns->isNotEmpty())
    <details class="bushing-batch-process mt-1" data-append-batch-process data-line-id="{{ $historyLine->id }}"
             data-available-columns="{{ $availableColumns->implode(',') }}">
        <summary class="text-info">{{ __('Add process to batch') }}</summary>
        <div class="bushing-batch-process-fields d-flex flex-wrap align-items-end gap-2 py-1">
            <label class="mb-0">
                {{ __('Source RO') }}
                <select class="form-select form-select-sm" data-append-source>
                    @foreach($sources as $source)
                        <option value="{{ $source->id }}">{{ $source->batch->repair_order ?: $source->repair_order }}
                            · {{ $source->process?->process_name?->name }} · {{ __('Qty') }} {{ $source->qty }}</option>
                    @endforeach
                </select>
            </label>
            <label class="bushing-batch-process-spec mb-0">
                {{ __('Process specification') }}
                <select class="form-select form-select-sm w-100" data-append-spec>
                    <option value="">{{ __('Select specification') }}</option>
                </select>
            </label>
            <button type="button" class="btn btn-outline-info btn-sm" data-append-submit disabled>{{ __('Add to batch') }}</button>
        </div>
    </details>
@endif
