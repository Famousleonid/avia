@extends('admin.master')

@section('style')
    @include('admin.notification_recipients.styles')
    <style>
        .content {
            overflow-y: auto !important;
        }

        .content-inner {
            display: block !important;
            height: auto !important;
            min-height: 100%;
        }

        .notification-rule-page .card,
        .notification-rule-page .accordion-item {
            border-radius: 10px;
        }

        .notification-rule-page .recipient-email-picker {
            width: min(32rem, calc(100% - 2rem));
        }

        .notification-rule-page .recipient-email-editor {
            width: min(68rem, calc(100% - 2rem));
            max-width: min(68rem, calc(100% - 2rem));
        }

        .notification-email-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
            gap: 1rem;
            align-items: start;
        }

        .notification-rule-page .recipient-email-editor .notification-email-body.form-control,
        .notification-email-paper {
            background: #fff;
            color: #212529;
            color-scheme: light;
            overflow-wrap: anywhere;
        }

        .notification-email-body.form-control {
            min-height: 11rem;
            white-space: pre-wrap;
            font: 16px/1.5 Arial, sans-serif;
        }

        @media (max-width: 767.98px) {
            .notification-email-layout {
                grid-template-columns: minmax(0, 1fr);
            }
        }

        .notification-rule-page .rule-heading {
            gap: .125rem 1rem;
            min-width: 0;
            overflow-wrap: anywhere;
        }

        .notification-rule-page .rule-summary {
            display: -webkit-box;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 1;
            overflow: hidden;
            font-size: 13px;
        }
    </style>
@endsection

@section('scripts')
    <script defer src="{{ asset('js/notification-event-email-editor.js') }}?v={{ filemtime(public_path('js/notification-event-email-editor.js')) }}"></script>
@endsection

@section('content')
    @php
        $activeEvent = old('event_key') ?? request()->query('event');
        $roleNames = $roles->pluck('name', 'id')->all();
        $userNames = $users->pluck('selection_name', 'id')->all();
        $recipientSummary = function ($rule, $dynamicLabels) use ($roleNames, $userNames) {
            $summary = $rule?->recipients->map(function ($recipient) use ($roleNames, $userNames, $dynamicLabels) {
                $labels = match ($recipient->recipient_type) {
                    'role' => $roleNames,
                    'user' => $userNames,
                    default => $dynamicLabels,
                };

                return $labels[$recipient->recipient_value] ?? $recipient->recipient_value;
            })->filter()->implode(', ');

            return $summary ?: 'Nobody selected yet';
        };
    @endphp

    <div class="container-fluid notification-rule-page notification-recipient-page py-3 pb-5">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <h4 class="mb-1">Notification Events</h4>
                <div class="text-muted small">
                    Simple setup: choose who should get each notification and whether it is on or off.
                </div>
            </div>
        </div>

        <div class="card bg-gradient">
            <div class="card-header d-flex justify-content-between align-items-center">
                <strong>Events</strong>
                <span class="text-muted small">{{ count($events) }} available</span>
            </div>
            <div class="card-body">
                <div class="accordion" id="notificationEventsAccordion">
                    @foreach($events as $eventKey => $meta)
                        @php
                            $rule = $rulesByEvent[$eventKey] ?? null;
                            $collapseId = 'notificationEventCollapse' . md5($eventKey);
                            $restoreInput = old('event_key') === $eventKey;
                            $expanded = $activeEvent === $eventKey;
                        @endphp

                        <div class="accordion-item bg-transparent border-secondary mb-2">
                            <h2 class="accordion-header">
                                <button class="accordion-button bg-transparent {{ $expanded ? '' : 'collapsed' }}"
                                        type="button" data-bs-toggle="collapse" data-bs-target="#{{ $collapseId }}"
                                        aria-controls="{{ $collapseId }}" aria-expanded="{{ $expanded ? 'true' : 'false' }}"
                                        data-rule-event="{{ $eventKey }}" data-notification-section="{{ $eventKey }}">
                                    <span class="me-2 badge bg-{{ $rule?->enabled ? 'success' : 'secondary' }}" data-rule-status>
                                        {{ $rule?->enabled ? 'On' : 'Off' }}
                                    </span>
                                    <span class="rule-heading d-flex flex-wrap align-items-baseline">
                                        <span>{{ $meta['label'] ?? $eventKey }}</span>
                                        <span class="text-muted small rule-summary">{{ $recipientSummary($rule, $meta['dynamic_recipients'] ?? []) }}</span>
                                    </span>
                                </button>
                            </h2>
                            <div id="{{ $collapseId }}" class="accordion-collapse collapse {{ $expanded ? 'show' : '' }}" data-bs-parent="#notificationEventsAccordion">
                                <div class="accordion-body">
                                    <form data-notification-rule data-notification-draft data-no-spinner @if($restoreInput) data-restored-draft @endif
                                          method="POST" action="{{ $rule ? route('admin.notification-rules.update', $rule) : route('admin.notification-rules.store') }}">
                                        @csrf
                                        @if($rule)
                                            @method('PUT')
                                        @endif

                                        @include('admin.notification_rules.partials.form')
                                        <button class="btn {{ $restoreInput ? 'btn-warning' : 'btn-outline-primary' }} mt-3"
                                                type="submit" data-notification-save>Save</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
    <script>
        (() => {
            const accordion = document.getElementById('notificationEventsAccordion');
            @include('admin.notification_recipients.scripts')

            function refreshRecipients(form) {
                const addresses = form.querySelector('[data-email-addresses]').value.split(/[\r\n,;]+/);
                const emails = new Map();
                addresses.forEach(value => {
                    const address = value.trim();
                    if (address && !emails.has(address.toLowerCase())) emails.set(address.toLowerCase(), address);
                });
                refreshAppRecipients(form);
                updateRecipientList(form.querySelector('[data-recipient-summary="email"]'), emails.values());
            }

            @include('admin.notification_recipients.draft-guard')

            accordion.addEventListener('input', ({ target }) => {
                if (target.matches('[data-email-addresses]')) refreshRecipients(target.form);
            });

            installNotificationDraftGuard('event', refreshRecipients, (form, saved) => {
                form.action = saved.update_url;
                if (!form.elements.namedItem('_method')) {
                    const method = document.createElement('input');
                    method.type = 'hidden';
                    method.name = '_method';
                    method.value = 'PUT';
                    form.append(method);
                }

                const heading = form.closest('.accordion-item').querySelector('[data-rule-event]');
                const status = heading.querySelector('[data-rule-status]');
                status.textContent = saved.enabled ? 'On' : 'Off';
                status.classList.toggle('bg-success', saved.enabled);
                status.classList.toggle('bg-secondary', !saved.enabled);
                const recipients = form.querySelectorAll('[data-recipient-label]:checked');
                heading.querySelector('.rule-summary').textContent = Array.from(recipients, input => input.dataset.recipientLabel)
                    .join(', ') || 'Nobody selected yet';
                window.showNotification?.(saved.message, 'success');
            });
        })();
    </script>
@endsection
