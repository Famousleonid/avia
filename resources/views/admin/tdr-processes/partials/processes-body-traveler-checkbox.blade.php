@php
    $tdrProcessRow = $tdrProcessRow ?? $processes ?? null;
    $travelerGroup = $inTr && $tdrProcessRow ? (int) ($tdrProcessRow->traveler_group ?: 1) : 0;
    $showTravelerCheckbox = $showTravelerCheckbox ?? true;
    $travelerGroupLocked = $inTr
        && in_array($travelerGroup, $roLockedTravelerGroups ?? [], true);
    $processRoLocked = ($assignedRoStructureRestricted ?? false)
        && ($tdrProcessRow?->hasAssignedExternalRo() ?? false);
    $travelerSelectionLocked = $travelerGroupLocked || $processRoLocked;
@endphp
<td data-process-no-drag class="text-center align-middle traveler-select-cell">
    @if($showTravelerCheckbox && $tdrProcessRow)
        <div class="d-inline-flex align-items-center justify-content-center gap-1"
             @if($travelerSelectionLocked) title="{{ __('Assigned RO: only Admin or Manager can change Traveler grouping for this process.') }}" @endif>
            <input type="checkbox"
                   class="form-check-input traveler-row-checkbox"
                   value="{{ $tdrProcessRow->id }}"
                   aria-label="{{ __('Select process row :number', ['number' => $processVisualRowNumber]) }}"
                   data-in-traveler="{{ $inTr ? '1' : '0' }}"
                   data-traveler-group="{{ $travelerGroup }}"
                   @if(isset($travelerSpecificationId)) data-specification-id="{{ $travelerSpecificationId }}" @endif
                   @if($travelerSelectionLocked) disabled aria-disabled="true" data-process-ro-locked="grouping" @endif
                   @if($travelerGroupLocked) data-traveler-ro-locked="1" @endif>
            @if($inTr)
                @if($travelerSelectionLocked)
                    <i class="bi bi-lock-fill text-warning" role="img" title="{{ __('Assigned RO: only Admin or Manager can change Traveler grouping for this process.') }}" aria-label="{{ __('Traveler locked') }}"></i>
                @else
                    <i class="bi bi-check-circle-fill text-success" role="img" title="{{ __('Traveler created') }}" aria-label="{{ __('Traveler created') }}"></i>
                @endif
                <span class="small text-info text-nowrap">{{ __('Traveler') }} {{ $travelerGroup ?: 1 }}</span>
            @endif
        </div>
    @else
        <span class="text-muted small">—</span>
    @endif
</td>
