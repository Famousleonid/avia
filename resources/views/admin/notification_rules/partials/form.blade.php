@php
    $formValue = fn ($field, $default) => $restoreInput ? old($field, $default) : $default;
    $recipientOptions = [
        'roles' => $roleNames,
        'dynamic' => $meta['dynamic_recipients'] ?? [],
        'users' => $userNames,
    ];
    $recipientTypes = ['roles' => 'role', 'dynamic' => 'dynamic', 'users' => 'user'];
    $ruleRecipients = ($rule?->recipients ?? collect())->groupBy('recipient_type');
    $selectedRecipients = [];
    $selectedLabels = [];

    foreach ($recipientOptions as $group => $options) {
        $savedValues = ($ruleRecipients[$recipientTypes[$group]] ?? collect())->pluck('recipient_value')->all();
        $values = $restoreInput ? (array) old('recipient_' . $group, []) : $savedValues;
        $validValues = array_filter($values, fn ($value) => is_string($value) || is_int($value));
        $selectedRecipients[$group] = array_intersect_key($options, array_flip($validValues));
        array_push($selectedLabels, ...array_values($selectedRecipients[$group]));
    }

    $savedEmailAddresses = ($ruleRecipients['email'] ?? collect())->pluck('recipient_value')->implode("\n");
    $emailAddressesInput = $formValue('recipient_email_addresses', $savedEmailAddresses);
    $emailAddresses = is_string($emailAddressesInput) ? $emailAddressesInput : '';
    $emailSummary = collect(preg_split('/[,;\r\n]+/', $emailAddresses) ?: [])
        ->map(fn ($address) => trim($address))
        ->filter()
        ->unique(fn ($address) => strtolower($address));
    $summaryGroups = [
        'app' => ['title' => 'Selected recipients', 'labels' => $selectedLabels, 'empty' => 'Nobody selected yet'],
        'email' => ['title' => 'Email recipients', 'labels' => $emailSummary->all(), 'empty' => 'No email addresses yet'],
    ];
@endphp

<input type="hidden" name="event_key" value="{{ $eventKey }}">
<input type="hidden" name="severity" value="{{ $formValue('severity', $rule?->severity ?? ($meta['default_severity'] ?? 'info')) }}">
<input type="hidden" name="repeat_policy" value="{{ $formValue('repeat_policy', $rule?->repeat_policy ?? 'event_default') }}">
<input type="hidden" name="repeat_every_minutes" value="{{ $formValue('repeat_every_minutes', $rule?->repeat_every_minutes) }}">
<input type="hidden" name="title_template" value="{{ $formValue('title_template', $rule?->title_template ?? ($meta['default_title'] ?? '')) }}">
<input type="hidden" name="message_template" value="{{ $formValue('message_template', $rule?->message_template ?? ($meta['default_message'] ?? '')) }}">
<input type="hidden" name="name" value="{{ $formValue('name', $rule?->name ?? ($meta['label'] ?? 'Notification')) }}">
<input type="hidden" name="respect_user_preferences" value="{{ (int) $formValue('respect_user_preferences', $rule?->respect_user_preferences ?? true) }}">
<input type="hidden" name="exclude_actor" value="{{ (int) $formValue('exclude_actor', $rule?->exclude_actor ?? true) }}">

<div class="row g-3">
    <div class="col-lg-6 d-grid gap-2 align-content-start">
        @foreach($summaryGroups as $group => $summary)
            <div>
                <div class="form-label fw-semibold mb-1" id="{{ $collapseId }}Recipients-{{ $group }}">{{ $summary['title'] }}</div>
                <div class="form-control recipient-summary-panel" role="group" aria-labelledby="{{ $collapseId }}Recipients-{{ $group }}"
                     aria-live="polite" data-recipient-summary="{{ $group }}">
                    <span class="text-muted" data-no-recipients @if($summary['labels']) hidden @endif>{{ $summary['empty'] }}</span>
                    <ul class="selected-recipients list-unstyled mb-0" data-selected-recipients @unless($summary['labels']) hidden @endunless>
                        @foreach($summary['labels'] as $label)
                            <li title="{{ $label }}">{{ $label }}</li>
                        @endforeach
                    </ul>
                </div>
            </div>
        @endforeach
    </div>

    <div class="col-lg-6 d-grid gap-2 align-content-start">
        <div class="d-flex justify-content-lg-end">
            <div class="form-check form-switch mb-0">
                <input type="hidden" name="enabled" value="0">
                <input class="form-check-input" type="checkbox" name="enabled" value="1" id="{{ $collapseId }}Enabled"
                       @checked($formValue('enabled', $rule?->enabled ?? false))>
                <label class="form-check-label" for="{{ $collapseId }}Enabled">Send this notification</label>
            </div>
        </div>

        @include('admin.notification_recipients.picker', [
            'pickerId' => $collapseId . 'Roles',
            'pickerLabel' => 'Roles',
            'groups' => ['roles' => null, 'dynamic' => 'Automatic recipients'],
            'searchable' => false,
        ])

        @include('admin.notification_recipients.picker', [
            'pickerId' => $collapseId . 'People',
            'pickerLabel' => 'People by name',
            'groups' => ['users' => null],
            'searchable' => true,
        ])

        @include('admin.notification_rules.partials.email-editor')
    </div>
</div>
