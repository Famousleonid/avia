<button class="btn btn-outline-info text-start" type="button"
        aria-haspopup="dialog" aria-controls="{{ $pickerId }}Options" data-open-recipients>
    {{ $pickerLabel }}
</button>
<dialog id="{{ $pickerId }}Options" class="recipient-picker bg-body text-body border rounded-3 shadow p-0"
        aria-labelledby="{{ $pickerId }}Title">
    <div class="flex-shrink-0 border-bottom p-3">
        <div class="d-flex justify-content-between align-items-center gap-3">
            <h2 class="h5 mb-0" id="{{ $pickerId }}Title">{{ $pickerLabel }}</h2>
            <button class="btn-close flex-shrink-0" type="button" aria-label="Close" data-close-recipients></button>
        </div>
        @if($searchable)
            <input class="form-control mt-3" type="search" placeholder="Search names"
                   aria-label="Search names" data-recipient-search data-no-picker-submit>
        @endif
    </div>
    <div class="recipient-options p-3">
        @foreach($groups as $group => $groupLabel)
            @continue(! $recipientOptions[$group])
            <fieldset>
                @if($groupLabel)
                    <legend class="float-none fs-6 text-muted border-top mt-3 mb-2 pt-3">{{ $groupLabel }}</legend>
                @endif
                <div class="d-grid gap-1">
                    @foreach($recipientOptions[$group] as $value => $label)
                        <label class="recipient-option rounded">
                            <input class="form-check-input" type="checkbox" name="recipient_{{ $group }}[]"
                                   value="{{ $value }}" data-recipient-label="{{ $label }}"
                                   @checked(array_key_exists($value, $selectedRecipients[$group]))>
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
        @endforeach
        @if($searchable)
            <div class="text-muted small px-2 py-1" data-no-matching-people @if($recipientOptions['users']) hidden @endif>No matching people</div>
        @endif
    </div>
</dialog>
