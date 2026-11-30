<tr data-estimate-line>
    <td><input class="form-control form-control-sm" data-line="part_number" aria-label="{{ __('P/N or Service') }}" maxlength="120" value="{{ $line['part_number'] ?? '' }}"></td>
    <td><input class="form-control form-control-sm" data-line="description" aria-label="{{ __('Description') }}" maxlength="300" value="{{ $line['description'] ?? '' }}" required></td>
    <td><input class="form-control form-control-sm text-end" data-line="quantity" aria-label="{{ __('Qty') }}" type="number" min="0" max="99999" value="{{ $line['quantity'] }}" required></td>
    <td><input class="form-control form-control-sm" data-line="condition" aria-label="{{ __('Condition') }}" maxlength="12" value="{{ $line['condition'] ?? '' }}"></td>
    <td><input class="form-control form-control-sm" data-line="category" aria-label="{{ __('Category') }}" maxlength="60" value="{{ $line['category'] ?? '' }}"></td>
    <td><input class="form-control form-control-sm text-end" data-line="unit_price" aria-label="{{ __('Unit Price') }}" inputmode="decimal"
               pattern="[0-9]{1,8}([.,][0-9]{1,2})?" maxlength="11" value="{{ $line['unit_price'] ?? '' }}"></td>
    <td class="text-end text-nowrap" data-line-amount></td>
    <td class="text-end">
        <button type="button" class="btn btn-sm btn-outline-danger" data-remove-line aria-label="{{ __('Remove line') }}" title="{{ __('Remove line') }}">
            <i class="bi bi-x-lg" aria-hidden="true"></i>
        </button>
    </td>
</tr>
