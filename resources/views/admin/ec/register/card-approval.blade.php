@php
    $approvalRecord = $original ? $entry : $revision;
    $savedChoice = $original ? $entry->approvalLabel() : ($revision?->approval_choice['label'] ?? null);
    $stagedChoice = old('approval_choice');
    $clearRejection = $original && old('clear_approval_rejection');
    $choiceLabel = $stagedChoice === '_clear_choice' || $clearRejection ? null : ($stagedChoice ?: $savedChoice);
@endphp
<div class="ec-card-approval" data-ec-card-approval data-saved-choice="{{ $savedChoice }}">
    <label for="ec-card-approval-number">Approval / EC No.</label>
    <div class="input-group">
        <input id="ec-card-approval-number" name="approval_number" class="form-control" maxlength="100"
               value="{{ old('approval_number', $approvalRecord?->approval_number) }}">
        <details class="ec-card-approval-picker">
            <summary class="btn btn-outline-secondary" aria-label="Approval choices" title="Approval choices">
                <i class="bi bi-chevron-down" aria-hidden="true"></i>
            </summary>
            <div class="ec-card-approval-options">
                @foreach($approvalPresets['options'] as $choice)
                    <button type="button" class="ec-approval-option" data-ec-card-choice="{{ $choice['label'] }}"
                            data-ec-card-action="{{ $choice['action'] }}"
                            aria-pressed="{{ $choice['label'] === $choiceLabel ? 'true' : 'false' }}">{{ $choice['label'] }}</button>
                @endforeach
                @if($original && ($entry->status === 'rejected' || \App\Models\EcRegisterEntry::legacyApprovalAction($entry->approval_number) === 'rejected'))
                    <button type="button" class="ec-approval-option" data-ec-card-choice="_clear_rejection">Clear rejection</button>
                @elseif(!$original && $savedChoice)
                    <button type="button" class="ec-approval-option" data-ec-card-choice="_clear_choice">Clear approval choice</button>
                @endif
            </div>
        </details>
    </div>
    <small class="text-body-secondary" data-ec-card-choice-label @if(!$choiceLabel) hidden @endif>{{ $choiceLabel }}</small>
    <input type="hidden" name="approval_choice" value="{{ $stagedChoice }}">
    <input type="hidden" name="approval_choices_revision" value="{{ $approvalPresets['revision'] }}">
    @if($original)
        <input type="hidden" name="clear_approval_rejection" value="1" @disabled(!$clearRejection)>
    @endif
</div>
