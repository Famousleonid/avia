@php
    $approvalRecord = $original ? $entry : $revision;
    $savedChoice = $original ? $entry->approvalLabel() : ($revision?->approval_choice['label'] ?? null);
    $decisionLocked = $decisionLocked ?? false;
    $savedOem = $approvalRecord && \App\Services\EcRepairHold::source(\App\Services\EcScrap::denial($entry, $revision ?? null) ?? '') === 'oem';
    $stagedChoice = $decisionLocked ? null : old('approval_choice');
    $clearRejection = !$decisionLocked && $original && old('clear_approval_rejection');
    $clearChoice = !$decisionLocked && ($stagedChoice === '_clear_choice' || old('clear_approval_choice'));
    $choiceLabel = $clearChoice || $clearRejection ? null : ($stagedChoice ?: $savedChoice);
    $choiceTone = static fn ($label, $action) => $action === 'rejected' && \App\Services\EcRepairHold::source($label) === 'customer'
        ? 'customer' : $action;
    $savedAction = $approvalRecord?->approval_choice['action'] ?? ($original ? $entry->status : null);
    $savedTone = $choiceTone($savedChoice ?? '', $savedAction);
    $activeTone = $savedTone;
    if ($stagedChoice && $choiceLabel) {
        $preset = collect($approvalPresets['options'])->firstWhere('label', $choiceLabel);
        $activeTone = $choiceTone($choiceLabel, $preset['action'] ?? null);
    }
@endphp
<div class="ec-card-approval"
     @unless($decisionLocked) data-ec-card-approval data-saved-choice="{{ $savedChoice }}" data-saved-tone="{{ $savedTone }}"
         data-saved-status="{{ $original ? $entry->status : '' }}" @endunless>
    <label id="ec-card-approval-title" for="ec-card-approval-number">Approval / EC No.</label>
    <div class="input-group">
        <div class="form-control ec-card-approval-value">
            <input id="ec-card-approval-number" name="approval_number" maxlength="100" placeholder=" "
                   aria-labelledby="ec-card-approval-title" aria-describedby="ec-card-approval-choice"
                   @readonly($decisionLocked) value="{{ $decisionLocked ? $approvalRecord?->approval_number : old('approval_number', $approvalRecord?->approval_number) }}">
            <span data-ec-card-choice-label data-tone="{{ $activeTone }}" @if(!$choiceLabel) hidden @endif>
                <label id="ec-card-approval-choice" for="ec-card-approval-number" aria-live="polite">{{ $choiceLabel }}</label>
                @unless($decisionLocked || $savedOem)
                    <button type="button" data-ec-clear-choice aria-label="Clear approval choice" title="Clear approval choice">&times;</button>
                @endunless
            </span>
        </div>
        @unless($decisionLocked)
            <details class="ec-card-approval-picker">
                <summary class="btn btn-outline-secondary" aria-label="Approval choices" title="Approval choices">
                    <i class="bi bi-chevron-down" aria-hidden="true"></i>
                </summary>
                <div class="ec-card-approval-options">
                    @foreach($approvalPresets['options'] as $choice)
                        <button type="button" class="ec-approval-option" data-ec-card-choice="{{ $choice['label'] }}"
                                data-ec-card-action="{{ $choice['action'] }}"
                                data-tone="{{ $choiceTone($choice['label'], $choice['action']) }}"
                                aria-pressed="{{ $choice['label'] === $choiceLabel ? 'true' : 'false' }}">{{ $choice['label'] }}</button>
                    @endforeach
                    @if(!$savedOem && $original && ($entry->status === 'rejected' || \App\Models\EcRegisterEntry::legacyApprovalAction($entry->approval_number) === 'rejected'))
                        <button type="button" class="ec-approval-option" data-ec-card-choice="_clear_rejection">Clear rejection</button>
                    @elseif(!$savedOem && !$original && $savedChoice)
                        <button type="button" class="ec-approval-option" data-ec-card-choice="_clear_choice">Clear approval choice</button>
                    @endif
                </div>
            </details>
        @endunless
    </div>
    @unless($decisionLocked)
        <input type="hidden" name="approval_choice" value="{{ !$original && $clearChoice ? '_clear_choice' : $stagedChoice }}">
        <input type="hidden" name="approval_choices_revision" value="{{ $approvalPresets['revision'] }}">
        @if($original)
            <input type="hidden" name="clear_approval_rejection" value="1" @disabled(!$clearRejection)>
            <input type="hidden" name="clear_approval_choice" value="1" @disabled(!$clearChoice)>
        @endif
        <small class="text-body-secondary" data-ec-clear-pending @if(!$clearRejection && !$clearChoice) hidden @endif>Save to clear the decision.</small>
    @endunless
</div>
