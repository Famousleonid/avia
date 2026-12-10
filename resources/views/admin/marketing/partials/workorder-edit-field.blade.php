@php($withCalendar = $withCalendar ?? false)
<div class="marketing-field">
    <label id="marketing-edit-{{ $field }}-label">{{ $label }}</label>
    @if($withCalendar)
        <div class="input-group input-group-sm">
    @endif
    <div id="marketing-edit-{{ $field }}" class="form-control{{ $withCalendar ? '' : ' form-control-sm' }}"
         role="textbox" contenteditable="plaintext-only" aria-labelledby="marketing-edit-{{ $field }}-label"
         @if(isset($placeholder)) aria-placeholder="{{ $placeholder }}" @endif
         data-marketing-sales-field="{{ $field }}" data-max-length="{{ $maxLength ?? 11 }}"
         inputmode="{{ $inputMode ?? 'text' }}" autocorrect="off" autocapitalize="off" spellcheck="false"></div>
    @if($withCalendar)
            <button type="button" class="btn btn-outline-secondary" data-marketing-sales-calendar hidden
                    aria-label="Open {{ $label }} calendar" aria-controls="marketing-calendar-{{ $field }}" aria-expanded="false">
                <i class="bi bi-calendar3" aria-hidden="true"></i>
            </button>
        </div>
    @endif
    <input type="hidden" name="{{ $field }}" @if($withCalendar) hidden data-project-date @endif>
</div>
