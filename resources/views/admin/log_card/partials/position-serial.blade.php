@if($tdrPositionMissing)
    <span class="d-block small fw-semibold" title="{{ __('Reason for Removal') }}">{{ __('Missing') }}</span>
@else
<input type="text" class="form-control form-control-sm mt-1 lc-position-serial"
       name="lc_serial_numbers[{{ $rowGroupKey }}]" value="{{ $savedRow['serial_number'] ?? '' }}"
       aria-label="{{ __('Serial Number') }}" placeholder="{{ __('Serial Number') }}" maxlength="255"
       @readonly($logCardTdrReadOnly)>
@endif
