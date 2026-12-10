    @php
        $categoryHelp = [
            'estimates' => 'Each file uploaded under Estimate in Sales → Workorder → Files adds one item here.',
            'invoices' => 'Each file uploaded under Invoice in Sales → Workorder → Files adds one item here.',
            'follow-up' => 'The daily check adds one reminder per open WO after the configured number of calendar days (10 by default), if approval is still missing and the estimate amount, estimate date, or sent date is missing. The reminder appears here even without email recipients.',
            'urgent' => 'A Sales user adds an item using New urgent notice. Everyone with Sales access can see it. The sender can link it to a WO.',
        ];
    @endphp

    <section class="sales-notice" id="salesNotifications" data-endpoint="{{ route('marketing.notifications.index') }}" aria-labelledby="marketingNotificationsButton" hidden inert>
        <div class="sales-notice__inner">
            <div class="sales-notice__heading">
                <h2>Notifications</h2>
                <div class="sales-notice__actions">
                    <button class="btn btn-sm btn-outline-secondary" type="button" id="salesNoticeRefresh">
                        <i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i> Refresh
                    </button>
                    <button class="btn btn-sm btn-outline-danger" type="button" data-bs-toggle="modal"
                            data-bs-target="#salesUrgentNotice" aria-haspopup="dialog">
                        <i class="bi bi-plus-lg me-1" aria-hidden="true"></i> New urgent notice
                    </button>
                </div>
            </div>
            <div class="sales-notice__grid">
                @foreach($categories as $key => $category)
                    <section class="sales-notice-panel" data-category="{{ $key }}" aria-labelledby="salesNoticeTitle-{{ $key }}">
                        <header class="sales-notice-panel__header">
                            <button class="sales-notice-panel__icon" type="button"
                                    aria-label="Help for {{ $category['label'] }}" aria-haspopup="dialog"
                                    aria-expanded="false" aria-controls="salesNoticeHelp"
                                    data-bs-toggle="tooltip" data-bs-title="Click for help"
                                    data-notice-help="{{ $categoryHelp[$key] }}">
                                <i class="bi bi-{{ $category['icon'] }}" aria-hidden="true"></i>
                            </button>
                            <div class="sales-notice-panel__heading">
                                <h3 id="salesNoticeTitle-{{ $key }}">{{ $category['label'] }} <span class="sales-notice-panel__count" data-count></span></h3>
                                <p class="sales-notice-panel__description">{{ $category['description'] }}</p>
                            </div>
                            <button class="btn btn-sm btn-outline-secondary" type="button" data-clear-category
                                    aria-label="Clear all in {{ $category['label'] }}" disabled>Clear all</button>
                        </header>
                        <div class="sales-notice-panel__list" data-notice-scroll tabindex="0" role="region"
                             aria-label="{{ $category['label'] }} notifications">
                            <div data-items></div>
                            <p class="sales-notice-panel__empty" data-empty hidden>No notifications in this category.</p>
                            <div class="sales-notice-panel__loading" data-loading role="status" hidden>Loading notifications…</div>
                        </div>
                    </section>
                @endforeach
            </div>
        </div>
    </section>

@push('sales-notifications-dialogs')
    <div class="sales-notice-help" id="salesNoticeHelp" role="dialog" tabindex="-1"
         aria-labelledby="salesNoticeHelpTitle" aria-describedby="salesNoticeHelpText" hidden>
        <div class="sales-notice-help__content">
            <div class="sales-notice-help__header">
                <h4 id="salesNoticeHelpTitle"></h4>
                <button class="btn-close" type="button" aria-label="Close help"></button>
            </div>
            <p id="salesNoticeHelpText"></p>
        </div>
    </div>

    <template id="salesNoticeRowTemplate">
        <article class="sales-notice-row">
            <details>
                <summary>
                    <span>
                        <span class="sales-notice-row__title" data-title></span>
                        <span class="sales-notice-row__meta"><span data-context></span> · <time data-time></time></span>
                        <span class="visually-hidden" data-unread>Unread</span>
                    </span>
                    <i class="bi bi-chevron-down" aria-hidden="true"></i>
                </summary>
                <p class="sales-notice-row__message" data-message></p>
                <a class="sales-notice-row__link" data-link hidden>Open WO</a>
            </details>
            <button class="btn btn-sm sales-notice-row__remove" type="button" data-remove title="Remove notification">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </article>
    </template>

    <div class="modal fade" id="salesUrgentNotice" tabindex="-1" aria-labelledby="salesUrgentNoticeTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="salesUrgentNoticeForm" novalidate data-no-spinner>
                <header class="modal-header">
                    <h2 class="modal-title fs-5" id="salesUrgentNoticeTitle">New urgent notice</h2>
                    <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Close"></button>
                </header>
                <div class="modal-body">
                    <p class="small text-body-secondary">Visible to everyone with Sales access.</p>
                    <label class="form-label" for="salesUrgentWorkorder">WO number <span class="text-body-secondary">(optional)</span></label>
                    <input class="form-control mb-3" id="salesUrgentWorkorder" name="workorder_number" type="text"
                           maxlength="10" inputmode="numeric" autocomplete="off">
                    <label class="form-label" for="salesUrgentSubject">Subject</label>
                    <input class="form-control mb-3" id="salesUrgentSubject" name="subject" type="text" maxlength="90" autocomplete="off" required>
                    <label class="form-label" for="salesUrgentMessage">Message</label>
                    <textarea class="form-control" id="salesUrgentMessage" name="message" rows="4" maxlength="600" autocomplete="off" required></textarea>
                </div>
                <footer class="modal-footer">
                    <button class="btn btn-secondary" type="button" data-bs-dismiss="modal">Cancel</button>
                    <button class="btn btn-danger" type="submit">Send to Sales</button>
                </footer>
            </form>
        </div>
    </div>
@endpush

@push('sales-notifications-scripts')
    <script>
        (() => {
            const page = document.getElementById('salesNotifications');
            const endpoint = page.dataset.endpoint;
            const csrf = document.querySelector('meta[name="csrf-token"]').content;
            const template = document.getElementById('salesNoticeRowTemplate');
            const form = document.getElementById('salesUrgentNoticeForm');
            const modal = document.getElementById('salesUrgentNotice');
            const send = form.querySelector('[type="submit"]');
            const refresh = document.getElementById('salesNoticeRefresh');
            const categories = @json($categories);
            const help = document.getElementById('salesNoticeHelp');
            const helpTitle = document.getElementById('salesNoticeHelpTitle');
            const helpText = document.getElementById('salesNoticeHelpText');
            let helpTrigger = null;
            let helpPosition = null;
            const panels = [...page.querySelectorAll('[data-category]')].map(panel => ({
                key: panel.dataset.category,
                rows: panel.querySelector('[data-items]'),
                count: panel.querySelector('[data-count]'),
                empty: panel.querySelector('[data-empty]'),
                clear: panel.querySelector('[data-clear-category]'),
                scroll: panel.querySelector('[data-notice-scroll]'),
                loading: panel.querySelector('[data-loading]'),
                total: 0,
                through: null,
                busy: false,
            }));

            function showMessage(message, type = 'success') {
                const text = document.createElement('span');
                text.textContent = message;
                window.showNotification?.(text.innerHTML, type);
            }

            function closeHelp(restoreFocus = false) {
                if (!helpTrigger) return;
                const trigger = helpTrigger;
                helpTrigger = null;
                trigger.setAttribute('aria-expanded', 'false');
                helpPosition?.destroy();
                helpPosition = null;
                help.hidden = true;
                if (restoreFocus) {
                    trigger.focus({ preventScroll: true });
                    bootstrap.Tooltip.getInstance(trigger)?.hide();
                }
            }

            document.body.append(help);
            help.querySelector('.btn-close').addEventListener('click', () => closeHelp(true));
            document.addEventListener('keydown', event => {
                if (event.key !== 'Escape' || !helpTrigger) return;
                event.preventDefault();
                closeHelp(true);
            });
            document.addEventListener('focusin', event => {
                if (helpTrigger && event.target !== helpTrigger && !help.contains(event.target)) closeHelp();
            });
            document.addEventListener('click', event => {
                if (help.contains(event.target)) return;
                const trigger = event.target.closest('[data-notice-help]');
                const wasOpen = trigger === helpTrigger;
                closeHelp();
                if (!trigger || wasOpen) return;

                const key = trigger.closest('[data-category]').dataset.category;
                bootstrap.Tooltip.getInstance(trigger)?.hide();
                helpTitle.textContent = categories[key].label;
                helpText.textContent = trigger.dataset.noticeHelp;
                helpTrigger = trigger;
                trigger.setAttribute('aria-expanded', 'true');
                help.hidden = false;
                helpPosition = window.Popper.createPopper(trigger, help, {
                    placement: 'bottom-start',
                    strategy: 'fixed',
                    modifiers: [
                        { name: 'offset', options: { offset: [0, 5] } },
                        { name: 'preventOverflow', options: { padding: 10, altAxis: true } },
                        { name: 'flip', options: { padding: 10 } },
                    ],
                });
                helpPosition.forceUpdate();
                help.focus({ preventScroll: true });
            });

            async function request(url, method = 'GET', body) {
                const response = await fetch(url, {
                    method, spinner: false,
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: body ? JSON.stringify(body) : undefined,
                });
                const data = response.headers.get('Content-Type')?.includes('application/json') ? await response.json() : null;
                if (!response.ok || response.redirected) throw new Error(data?.message || 'Unable to load Sales notifications.');
                return data;
            }

            function createRow(item, panel) {
                const row = template.content.firstElementChild.cloneNode(true);
                const details = row.querySelector('details');
                const unread = row.querySelector('[data-unread]');
                const remove = row.querySelector('[data-remove]');
                const time = row.querySelector('[data-time]');
                const link = row.querySelector('[data-link]');
                row.querySelector('[data-title]').textContent = item.title;
                row.querySelector('[data-context]').textContent = item.context;
                time.textContent = item.time;
                time.dateTime = item.iso_time;
                row.querySelector('[data-message]').textContent = item.message;
                if (item.url) {
                    link.href = item.url;
                    link.textContent = ['estimates', 'invoices'].includes(panel.key) ? 'Open WO files' : 'Open WO';
                    link.hidden = false;
                }
                remove.setAttribute('aria-label', `Remove ${item.title}`);

                function showViewed() {
                    row.classList.toggle('is-viewed', Boolean(item.viewed));
                    unread.hidden = Boolean(item.viewed);
                }
                showViewed();
                details.addEventListener('toggle', async () => {
                    if (!details.open || item.viewed) return;
                    item.viewed = true;
                    showViewed();
                    try {
                        await request(`${endpoint}/${item.id}/read`, 'PATCH');
                    } catch (error) {
                        item.viewed = false;
                        showViewed();
                        showMessage(error.message, 'error');
                    }
                });
                remove.addEventListener('click', async () => {
                    if (panel.busy) return;
                    panel.busy = true;
                    panel.clear.disabled = true;
                    remove.disabled = true;
                    try {
                        await request(`${endpoint}/${item.id}`, 'DELETE');
                        const nearby = row.nextElementSibling || row.previousElementSibling;
                        row.remove();
                        updateCount(panel, Math.max(0, panel.total - 1));
                        (nearby?.querySelector('summary') || panel.scroll).focus({ preventScroll: true });
                    } catch (error) {
                        showMessage(error.message, 'error');
                    } finally {
                        panel.busy = false;
                        panel.clear.disabled = !panel.through || !panel.total;
                        remove.disabled = false;
                    }
                });
                return row;
            }

            function updateCount(panel, total) {
                panel.total = total;
                panel.count.textContent = `(${total})`;
                panel.empty.hidden = total > 0;
                if (!total) panel.through = null;
            }

            async function loadPanels(category = null) {
                const targets = panels.filter(panel => !panel.busy && (!category || panel.key === category));
                if (!targets.length) return;
                targets.forEach(panel => {
                    panel.busy = true;
                    panel.loading.hidden = false;
                    panel.clear.disabled = true;
                    panel.rows.setAttribute('aria-busy', 'true');
                });
                try {
                    const url = category ? `${endpoint}?${new URLSearchParams({ category })}` : endpoint;
                    const response = await request(url);
                    targets.forEach(panel => {
                        const data = category ? response : response[panel.key];
                        const fragment = document.createDocumentFragment();
                        data.items.forEach(item => fragment.append(createRow(item, panel)));
                        const position = panel.scroll.scrollTop;
                        panel.rows.replaceChildren(fragment);
                        panel.scroll.scrollTop = position;
                        panel.through = data.through_id;
                        updateCount(panel, data.count);
                    });
                } catch (error) {
                    showMessage(error.message, 'error');
                } finally {
                    targets.forEach(panel => {
                        panel.busy = false;
                        panel.loading.hidden = true;
                        panel.clear.disabled = !panel.through || !panel.total;
                        panel.rows.removeAttribute('aria-busy');
                    });
                }
            }

            panels.forEach(panel => {
                panel.clear.addEventListener('click', async () => {
                    if (panel.busy || !panel.through) return;
                    const throughId = panel.through;
                    if (typeof window.confirmDialog !== 'function') {
                        showMessage('Confirmation is unavailable. Reload the page and try again.', 'error');
                        return;
                    }
                    panel.busy = true;
                    panel.clear.disabled = true;
                    try {
                        const confirmed = await window.confirmDialog({
                            title: 'Clear this category?',
                            message: `Remove the notifications in ${categories[panel.key].label} from your list?`,
                            okText: 'Clear all',
                            danger: true,
                        });
                        if (confirmed !== true) return;
                        await request(endpoint, 'DELETE', { category: panel.key, through_id: throughId });
                    } catch (error) {
                        showMessage(error.message, 'error');
                        return;
                    } finally {
                        panel.busy = false;
                        panel.clear.disabled = !panel.through || !panel.total;
                    }
                    await loadPanels(panel.key);
                    refresh.focus();
                });
            });

            page.addEventListener('sales-notifications-shown', () => loadPanels());

            refresh.addEventListener('click', async () => {
                refresh.disabled = true;
                await loadPanels();
                refresh.disabled = false;
            });

            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (send.disabled) return;
                const subject = form.elements.subject.value.trim();
                const message = form.elements.message.value.trim();
                const workorderNumber = form.elements.workorder_number.value.trim();
                if (!subject || !message) {
                    showMessage('Enter a subject and message.', 'error');
                    return;
                }
                send.disabled = true;
                try {
                    await request(`${endpoint}/urgent`, 'POST', { subject, message, workorder_number: workorderNumber || null });
                    form.reset();
                    bootstrap.Modal.getInstance(modal)?.hide();
                    await loadPanels('urgent');
                    showMessage('Urgent notice sent to Sales.');
                } catch (error) {
                    showMessage(error.message, 'error');
                } finally {
                    send.disabled = false;
                }
            });
        })();
    </script>
@endpush
