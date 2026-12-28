@php
    $dateParams = match ($column) {
        'sent_on' => ['sent_from', 'sent_to'],
        'I' => ['from', 'to'],
        default => null,
    };
    $isFiltered = isset($filters['columns'][$column])
        || isset($filters['text'][$column])
        || ($dateParams && (isset($filters[$dateParams[0]]) || isset($filters[$dateParams[1]])));
    $placeholder = ['C' => 'Description', 'D' => 'P/N', 'E' => 'P/N', 'H' => 'Approval No.', 'J' => 'WO #', 'K' => 'Notes'][$column] ?? null;
    $sortColumn = ['A' => 'sec', 'C' => 'description', 'J' => 'wo'][$column] ?? null;
    $defaultLabel = $dateParams ? 'Date' : 'All';
@endphp
@if($column === 'customer')
    @php($selectedCustomer = (string) ($filters['customer'] ?? (isset($filters['columns']['customer']) ? 'legacy' : '')))
    <div class="ec-customer-filter">
        <select @class(['form-select form-select-sm ec-column-trigger', 'ec-column-trigger-active' => $selectedCustomer !== ''])
                data-ec-customer aria-label="Filter Customer">
            <option value="">All customers</option>
            @foreach($customers as $id => $name)
                <option value="{{ $id }}" @selected($selectedCustomer === (string) $id)>{{ $name }}</option>
            @endforeach
            @if($selectedCustomer === 'legacy')
                <option value="legacy" selected>Saved customer filter</option>
            @elseif($selectedCustomer !== '' && !$customers->has((int) $selectedCustomer))
                <option value="{{ $selectedCustomer }}" selected>Customer #{{ $selectedCustomer }}</option>
            @endif
        </select>
        <button type="button" class="ec-customer-clear" data-ec-customer-clear
                aria-label="Clear Customer filter" title="Clear Customer filter" @if($selectedCustomer === '') hidden @endif>
            <span aria-hidden="true">&times;</span>
        </button>
    </div>
@elseif($placeholder || $sortColumn)
    @if($sortColumn)
        <div @class(['ec-column-filter-with-sort', 'ec-column-sort-only' => !$placeholder])>
    @endif
    @if($placeholder)
        <input type="search" @class(['ec-column-text', 'ec-column-trigger-active' => $isFiltered])
               data-ec-text-column="{{ $column }}" value="{{ $filters['text'][$column] ?? '' }}" maxlength="150"
               placeholder="{{ $placeholder }}" aria-label="Filter {{ $label }}">
    @endif
    @if($sortColumn)
        <button type="button" class="ec-column-text ec-column-sort" data-ec-sort="{{ $sortColumn }}" data-ec-sort-label="{{ $label }}"
                aria-label="Sort {{ $label }} ascending" title="Sort {{ $label }} ascending"><span data-ec-sort-arrow aria-hidden="true">↕</span></button>
        </div>
    @endif
@else
<button type="button" @class(['form-select form-select-sm ec-column-trigger', 'ec-column-trigger-active' => $isFiltered])
        data-ec-column="{{ $column }}" data-ec-column-label="{{ $label }}"
        data-ec-column-default="{{ $defaultLabel }}"
        @if($dateParams)
            data-ec-range-from="{{ $dateParams[0] }}" data-ec-range-to="{{ $dateParams[1] }}"
            data-ec-range-from-value="{{ $filters[$dateParams[0]] ?? '' }}" data-ec-range-to-value="{{ $filters[$dateParams[1]] ?? '' }}"
        @endif
        aria-label="Filter {{ $label }}{{ $isFiltered ? ' (active)' : '' }}" aria-haspopup="dialog"
        aria-controls="ec-column-picker" aria-expanded="false" title="Filter {{ $label }}">
    <span>{{ $defaultLabel }}</span>
</button>
@endif
