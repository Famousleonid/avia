@php
    $formKey = (string) ($notification?->id ?? 'new');
    $prefix = 'date-notification-' . $formKey;
    $restoreInput = $invalidForm === $formKey;
    $formValue = fn ($field, $default) => $restoreInput ? old($field, $default) : $default;
    $recipientTypes = ['roles' => 'role', 'dynamic' => 'dynamic', 'users' => 'user'];
    $savedRecipients = ($notification?->recipients ?? collect())->groupBy('recipient_type');
    $selectedRecipients = [];
    $selectedLabels = [];

    foreach ($recipientTypes as $group => $type) {
        $savedValues = ($savedRecipients[$type] ?? collect())->pluck('recipient_value')->all();
        $values = $restoreInput ? (array) old('recipient_' . $group, []) : $savedValues;
        $validValues = array_filter($values, fn ($value) => is_int($value) || is_string($value));
        $selectedRecipients[$group] = array_intersect_key($recipientOptions[$group], array_flip($validValues));
        array_push($selectedLabels, ...array_values($selectedRecipients[$group]));
    }

    $runOnValue = $formValue('run_on', $notification
        ? sprintf('%04d-%02d-%02d', $notification->run_year ?: now()->year, $notification->run_month, $notification->run_day)
        : now()->format('Y-m-d'));
    $repeatMode = $formValue('repeat_mode', ($notification && ! $notification->repeats_yearly) ? 'once' : 'yearly');
@endphp

<input type="hidden" name="_date_notification_form" value="{{ $formKey }}">

<div class="row g-3">
    <div class="col-lg-6">
        <label class="form-label" for="{{ $prefix }}-name">Name</label>
        <input type="text" name="name" id="{{ $prefix }}-name" class="form-control"
               value="{{ $formValue('name', $notification?->name) }}" placeholder="Christmas, New Year, Company meeting">
    </div>

    <div class="col-sm-6 col-lg-3">
        <label class="form-label" for="{{ $prefix }}-date">Date</label>
        <input type="date" name="run_on" id="{{ $prefix }}-date" class="form-control" value="{{ $runOnValue }}">
    </div>

    <div class="col-sm-6 col-lg-3">
        <label class="form-label" for="{{ $prefix }}-repeat">Repeat</label>
        <select name="repeat_mode" id="{{ $prefix }}-repeat" class="form-select">
            <option value="yearly" @selected($repeatMode === 'yearly')>Every year</option>
            <option value="once" @selected($repeatMode === 'once')>One time only</option>
        </select>
    </div>

    <div class="col-lg-6">
        <label class="form-label" for="{{ $prefix }}-title">Title</label>
        <input type="text" name="title" id="{{ $prefix }}-title" class="form-control"
               value="{{ $formValue('title', $notification?->title) }}" placeholder="Optional short title">
    </div>

    <div class="col-lg-6">
        <label class="form-label" for="{{ $prefix }}-message">Message</label>
        <textarea name="message" id="{{ $prefix }}-message" class="form-control" rows="3"
                  placeholder="Write the message people should receive.">{{ $formValue('message', $notification?->message) }}</textarea>
    </div>

    <div class="col-12 d-flex flex-wrap gap-3">
        <div class="form-check form-switch mb-0">
            <input type="hidden" name="enabled" value="0">
            <input class="form-check-input" type="checkbox" name="enabled" value="1" id="{{ $prefix }}-enabled"
                   @checked($formValue('enabled', $notification?->enabled ?? true))>
            <label class="form-check-label" for="{{ $prefix }}-enabled">Send this notification</label>
        </div>
        <div class="form-check mb-0">
            <input type="hidden" name="respect_user_preferences" value="0">
            <input class="form-check-input" type="checkbox" name="respect_user_preferences" value="1" id="{{ $prefix }}-preferences"
                   @checked($formValue('respect_user_preferences', $notification?->respect_user_preferences ?? true))>
            <label class="form-check-label" for="{{ $prefix }}-preferences">Respect each user's mute settings</label>
        </div>
    </div>
</div>

<div class="mt-3">
    <div class="form-label fw-semibold mb-1" id="{{ $prefix }}-recipients">Selected recipients</div>
    <div class="row g-3">
        <div class="col-lg-6 d-flex">
            <div class="form-control recipient-summary-panel" role="group" aria-labelledby="{{ $prefix }}-recipients"
                 aria-live="polite" data-recipient-summary="app">
                <span class="text-muted" data-no-recipients @if($selectedLabels) hidden @endif>Nobody selected yet</span>
                <ul class="selected-recipients list-unstyled mb-0" data-selected-recipients @unless($selectedLabels) hidden @endunless>
                    @foreach($selectedLabels as $label)
                        <li title="{{ $label }}">{{ $label }}</li>
                    @endforeach
                </ul>
            </div>
        </div>

        <div class="col-lg-6 d-grid gap-2">
            @include('admin.notification_recipients.picker', [
                'pickerId' => $prefix . '-roles',
                'pickerLabel' => 'Roles',
                'groups' => ['roles' => null, 'dynamic' => 'Automatic recipients'],
                'searchable' => false,
            ])
            @include('admin.notification_recipients.picker', [
                'pickerId' => $prefix . '-people',
                'pickerLabel' => 'People by name',
                'groups' => ['users' => null],
                'searchable' => true,
            ])
        </div>
    </div>
</div>
