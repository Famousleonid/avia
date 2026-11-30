<div class="d-flex gap-2">
    <button class="btn btn-outline-info text-start flex-grow-1" type="button" aria-haspopup="dialog"
            aria-controls="{{ $collapseId }}EmailOptions" data-open-recipients>
        Email
    </button>
    <button class="btn btn-outline-info" type="button" aria-haspopup="dialog"
            aria-controls="{{ $collapseId }}EmailTemplate" aria-label="Edit email template" title="Edit email template"
            data-open-recipients>
        <i class="bi bi-envelope-paper" aria-hidden="true"></i>
    </button>
</div>
<dialog id="{{ $collapseId }}EmailOptions" class="recipient-picker recipient-email-picker bg-body text-body border rounded-3 shadow p-0"
        aria-labelledby="{{ $collapseId }}EmailTitle">
    <div class="d-flex justify-content-between align-items-center gap-3 flex-shrink-0 border-bottom p-3">
        <h2 class="h5 mb-0" id="{{ $collapseId }}EmailTitle">Email</h2>
        <button class="btn-close flex-shrink-0" type="button" aria-label="Close" data-close-recipients></button>
    </div>
    <div class="recipient-options p-3 d-grid gap-3">
        <div>
            <label class="form-label" for="{{ $collapseId }}EmailAddresses">Email addresses</label>
            <textarea class="form-control" id="{{ $collapseId }}EmailAddresses" name="recipient_email_addresses"
                      rows="3" maxlength="16000" placeholder="One address per line" data-email-addresses>{{ $emailAddresses }}</textarea>
        </div>
    </div>
</dialog>

<dialog id="{{ $collapseId }}EmailTemplate" class="recipient-picker recipient-email-editor bg-body text-body border rounded-3 shadow p-0"
        aria-labelledby="{{ $collapseId }}EmailTemplateTitle" data-event-email-editor
        data-preview-url="{{ route('admin.notification-rules.email-preview') }}">
    <div class="d-flex justify-content-between align-items-start gap-3 flex-shrink-0 border-bottom p-3">
        <div>
            <h2 class="h5 mb-1" id="{{ $collapseId }}EmailTemplateTitle">Email template</h2>
            <div class="small text-body-secondary">{{ $meta['label'] ?? $eventKey }}</div>
        </div>
        <button class="btn-close flex-shrink-0" type="button" aria-label="Close" data-close-recipients></button>
    </div>
    <div class="recipient-options notification-email-layout p-3">
        <div class="notification-email-compose">
            <label class="form-label" for="{{ $collapseId }}EmailSubject">Subject</label>
            <input class="form-control mb-3" type="text" id="{{ $collapseId }}EmailSubject" name="email_subject_template"
                   maxlength="255" value="{{ $formValue('email_subject_template', $rule?->email_subject_template) }}"
                   placeholder="{{ $formValue('title_template', $rule?->title_template ?? ($meta['default_title'] ?? '')) }}"
                   data-no-picker-submit>
            <label class="form-label" id="{{ $collapseId }}EmailBodyLabel" for="{{ $collapseId }}EmailBody">Message</label>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2" role="group" aria-label="Text formatting" data-email-tools hidden>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-email-bold aria-pressed="false"
                        aria-label="Bold" title="Bold"><i class="bi bi-type-bold" aria-hidden="true"></i></button>
                <select class="form-select form-select-sm w-auto" data-email-size aria-label="Font size">
                    <option value="">Font size</option>
                    @foreach(\App\Services\NotificationEventEmailTemplate::SIZES as $index => $size)
                        <option value="{{ $index + 1 }}">{{ $size }} px</option>
                    @endforeach
                </select>
                <select class="form-select form-select-sm w-auto" data-email-color aria-label="Text color">
                    <option value="">Text color</option>
                    <option value="#212529">Black</option>
                    <option value="#b42318">Red</option>
                    <option value="#1d4ed8">Blue</option>
                    <option value="#166534">Green</option>
                    <option value="#6b21a8">Purple</option>
                    <option value="#9a3412">Orange</option>
                    <option value="#475569">Gray</option>
                </select>
                @if(!empty($meta['variables']))
                    <select class="form-select form-select-sm w-auto" data-email-variable aria-label="Insert field">
                        <option value="">Insert field</option>
                        @foreach($meta['variables'] as $field)
                            <option value="{{ '{' . $field . '}' }}">{{ str_replace('_', ' ', ucfirst($field)) }}</option>
                        @endforeach
                    </select>
                @endif
            </div>
            <textarea class="form-control" id="{{ $collapseId }}EmailBody" name="email_body_template" data-email-plain
                      rows="7" maxlength="10000" placeholder="{{ $formValue('message_template', $rule?->message_template ?? ($meta['default_message'] ?? '')) }}">{{ $formValue('email_body_template', $rule?->email_body_template) }}</textarea>
            <div class="form-control notification-email-body" role="textbox" aria-labelledby="{{ $collapseId }}EmailBodyLabel"
                 aria-multiline="true" contenteditable="true" data-email-body hidden></div>
            @php($richTemplate = $formValue('email_body_rich_template', json_encode($rule?->email_body_rich_template)))
            <input type="hidden" name="email_body_rich_template" data-email-rich
                   value="{{ is_string($richTemplate) && $richTemplate !== 'null' ? $richTemplate : '' }}">
        </div>
        <div class="notification-email-preview">
            <button class="btn btn-sm btn-outline-info" type="button" data-email-preview>
                <i class="bi bi-eye me-1" aria-hidden="true"></i>Preview
            </button>
            <p class="small text-body-secondary my-2">Preview uses sample event data.</p>
            <div class="alert alert-danger py-2 mb-2" role="alert" data-email-error hidden></div>
            <div class="notification-email-paper border rounded p-3" data-email-paper hidden>
                <div class="fw-semibold border-bottom pb-2 mb-3" data-email-preview-subject></div>
                <div data-email-preview-body></div>
            </div>
        </div>
    </div>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 flex-shrink-0 border-top p-3">
        <span class="small text-body-secondary">Save the event to apply changes.</span>
        <button class="btn btn-sm btn-primary" type="button" data-close-recipients>Done</button>
    </div>
</dialog>
