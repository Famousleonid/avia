(() => {
    const form = document.getElementById('woStatusFilters');
    if (!form) return;
    const scroll = document.querySelector('.ws-scroll');
    const cards = document.getElementById('wsCards');
    const fullscreen = document.getElementById('wsFullscreen');
    const sentinel = document.getElementById('wsSentinel');
    const retry = document.getElementById('wsRetry');
    const total = document.getElementById('wsTotal');
    const roDialog = document.getElementById('wsRoModal');
    const roTitle = document.getElementById('wsRoTitle');
    const roContent = document.getElementById('wsRoContent');
    const sortBoxes = [...form.querySelectorAll('input[name="sort"]')];
    const ecdSort = document.getElementById('wsSortEcd');
    let next = sentinel.dataset.next || null;
    let loading = false, controller = null, generation = 0, timer = null, failed = null;
    const initial = JSON.parse(document.getElementById('wsInitialState').textContent);
    let appended = false;
    let restoring = true, dirty = false, saveTimer = null, pendingSave = null, saving = null;
    let remainingPopover = null, remainingTrigger = null, remainingAnchor = null;
    let savedDetailScroll = {...initial.detailScroll};
    const forecastResults = new WeakMap();
    const pendingEcdSaves = new Set();
    let activeEcdPicker = null, pressedEcdPicker = null, dismissingEcd = false;
    let roTrigger = null, roRequest = null, roMatrix = null;
    let fullscreenView = null;

    const initEcdTooltips = () => window.tippy?.delegate?.(cards, {
        target: '.ws-ecd-input',
        theme: 'avia-dark',
        delay: [500, 0],
        duration: [100, 0],
        touch: false,
        allowHTML: false,
        onShow(tooltip) {
            const input = tooltip.reference;
            if (input.disabled || input._projectDatePicker?.isOpen) return false;
            tooltip.setContent(input.dataset.ecdHistory);
        },
    });
    let ecdTooltips = initEcdTooltips();

    function openEcdCalendar(input) {
        input._tippy?.hide();
        if (!input._projectDatePicker) {
            input.dataset.projectDate = '';
            input.dataset.clickOpens = 'false';
            window.initProjectDatePickers?.(input.form);
        }
        const picker = input._projectDatePicker;
        if (!picker) {
            window.showNotification?.('Calendar unavailable. Enter the ECD manually.', 'error');
            return;
        }
        if (picker.isOpen) {
            picker.close();
            return;
        }

        activeEcdPicker = picker;
        picker.calendarContainer.classList.add('ws-ecd-calendar');
        picker.open();
    }

    // Flatpickr can close on mouse or touch press before the accordion sees the click.
    document.addEventListener('pointerdown', () => {
        pressedEcdPicker = activeEcdPicker?.isOpen ? activeEcdPicker : null;
    }, true);
    document.addEventListener('click', event => {
        const picker = activeEcdPicker?.isOpen ? activeEcdPicker : (event.detail > 0 ? pressedEcdPicker : null);
        pressedEcdPicker = null;
        dismissingEcd = Boolean(picker && event.target !== picker.input && !picker.calendarContainer.contains(event.target));
        if (dismissingEcd && picker.isOpen) picker.close();
    }, true);
    document.addEventListener('keydown', event => {
        const picker = activeEcdPicker;
        if (event.key !== 'Escape' || !picker?.isOpen) return;

        event.preventDefault();
        event.stopPropagation();
        if (picker.calendarContainer.contains(document.activeElement)) picker.input.focus({preventScroll:true});
        picker.close();
    }, true);

    function saveCompletionDate(editor, value = editor.elements.expected_completion_date.value.trim()) {
        if (editor.hasAttribute('aria-busy')) return;

        const input = editor.elements.expected_completion_date;
        const displayDate = date => {
            input._projectDatePicker?.setDate(date, false);
            input.value = date;
        };
        if (value === '' || (value ?? '') === input.dataset.saved) {
            displayDate(input.dataset.saved);
            return;
        }

        const clear = editor.querySelector('[data-ws-clear-ecd]');
        editor.setAttribute('aria-busy', 'true');
        input._tippy?.hide();
        if (value === null) input._projectDatePicker?.close();
        input.disabled = true;
        if (clear) clear.disabled = true;
        const save = (async () => {
            try {
                const response = await fetch(editor.action, {
                    method: 'PATCH', keepalive: true,
                    headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': editor.elements._token.value},
                    body: JSON.stringify({expected_completion_date: value}),
                });
                if (response.status === 422) throw new Error('Enter a valid ECD.');
                if (!response.ok) throw new Error('Could not save ECD. Try again.');
                const data = await response.json().catch(() => null);
                if (data?.date !== null && typeof data?.date !== 'string') throw new Error('Could not save ECD. Try again.');
                const saved = data.date ?? '';
                input.dataset.saved = saved;
                if (typeof data.ecd_history === 'string') input.dataset.ecdHistory = data.ecd_history;
                input.dataset.ecdTone = data.ecd_tone ?? '';
                displayDate(saved);
                if (clear) clear.hidden = saved === '';
                window.showNotification?.(saved ? 'ECD saved.' : 'ECD cleared.', 'success');
                if (ecdSort?.checked) refresh();
            } catch (error) {
                displayDate(input.dataset.saved);
                window.showNotification?.(error instanceof TypeError ? 'Could not save ECD. Try again.' : error.message, 'error');
            } finally {
                input.disabled = false;
                if (clear) clear.disabled = false;
                editor.removeAttribute('aria-busy');
            }
        })();
        pendingEcdSaves.add(save);
        save.finally(() => pendingEcdSaves.delete(save));
    }

    async function openRo(button) {
        roTrigger = button;
        roTitle.textContent = 'RO Envelope · ' + button.dataset.wsNumber;
        window.bootstrap.Modal.getOrCreateInstance(roDialog).show(button);
        roRequest?.abort();
        roMatrix?.destroy();
        roMatrix = null;
        const request = new AbortController();
        roRequest = request;
        roContent.setAttribute('aria-busy', 'true');
        roContent.innerHTML = '<p class="ws-empty" role="status">Loading RO Envelope…</p>';
        try {
            const response = await fetch(button.dataset.wsRo, {
                headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                cache: 'no-store', signal: request.signal,
            });
            if (!response.ok || response.redirected) throw new Error('RO request failed.');
            const data = await response.json();
            if (typeof data.html !== 'string') throw new Error('Invalid RO response.');
            if (roRequest !== request) return;
            roContent.innerHTML = data.html;
            roMatrix = window.initWorkorderRoMatrix(roContent, () => roDialog);
        } catch {
            if (roRequest !== request) return;
            roContent.innerHTML = '<p class="ws-empty" role="alert">Could not load RO Envelope. <button type="button" class="btn btn-sm btn-outline-info" data-ws-ro-retry>Retry</button></p>';
        } finally {
            if (roRequest === request) roContent.removeAttribute('aria-busy');
        }
    }

    if (roDialog) {
        document.body.append(roDialog);
        roDialog.addEventListener('click', event => {
            if (event.target.closest('[data-ws-ro-retry]')) {
                roDialog.querySelector('[data-bs-dismiss="modal"]').focus();
                openRo(roTrigger);
            }
        });
        roDialog.addEventListener('hide.bs.modal', () => {
            roRequest?.abort();
            roRequest = null;
            roMatrix?.destroy();
            roMatrix = null;
        });
        roDialog.addEventListener('hidden.bs.modal', () => {
            if (roTrigger?.isConnected) roTrigger.focus({preventScroll:true});
            roTrigger = null;
            roContent.replaceChildren();
        });
    }

    async function fetchPanels(url) {
        const response = await fetch(url, {headers: {'Accept': 'application/json'}});
        if (!response.ok) throw new Error('Unable to load workorder details.');
        return (await response.json()).panels;
    }
    function closeRemaining(restoreFocus = false) {
        const trigger = remainingTrigger;
        remainingPopover?.remove();
        trigger?.setAttribute('aria-expanded', 'false');
        remainingPopover = remainingTrigger = null;
        remainingAnchor = null;
        if (restoreFocus && trigger?.isConnected) trigger.focus({preventScroll:true});
    }
    function openRemaining(button) {
        const same = remainingTrigger === button;
        closeRemaining();
        if (same) return;
        const template = document.getElementById(button.dataset.wsRemaining + '-template');
        const forecastHtml = forecastResults.get(button);
        if (!template && !forecastHtml) return;
        const popup = document.createElement('div');
        popup.className = 'ws-remaining-popover' + (forecastHtml ? ' ws-forecast-popover' : '');
        popup.id = button.dataset.wsRemaining;
        popup.setAttribute('role', 'dialog');
        popup.setAttribute('aria-label', button.getAttribute('aria-label'));
        if (template) popup.append(template.content.cloneNode(true));
        else popup.innerHTML = forecastHtml;
        (fullscreen.contains(button) ? fullscreen : document.body).append(popup);
        remainingPopover = popup; remainingTrigger = button;
        button.setAttribute('aria-expanded', 'true');
        positionRemaining(button, popup);
        popup.querySelector('[data-ws-remaining-close]').focus({preventScroll:true});
    }
    function positionRemaining(button, popup) {
        const anchor = button.getBoundingClientRect();
        remainingAnchor = {left:anchor.left, top:anchor.top};
        const width = popup.offsetWidth, height = popup.offsetHeight;
        popup.style.left = Math.max(8, Math.min(anchor.right - width, innerWidth - width - 8)) + 'px';
        const top = anchor.bottom + 6 + height <= innerHeight - 8 ? anchor.bottom + 6 : anchor.top - height - 6;
        popup.style.top = Math.max(8, Math.min(top, innerHeight - height - 8)) + 'px';
    }
    async function calculateForecast(button) {
        if (button.disabled) return;
        const estimates = button.closest('.ws-estimates');
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        button.innerHTML = '<i class="spinner-border" aria-hidden="true"></i> Calculating…';
        try {
            const {forecast} = await fetchPanels(button.dataset.wsForecast);
            if (typeof forecast?.html !== 'string' || typeof forecast.days !== 'number' || typeof forecast.date !== 'string') {
                throw new Error('Invalid forecast response.');
            }
            if (!cards.contains(button)) return;

            const days = estimates.querySelector('[data-ws-days]');
            const date = estimates.querySelector('[data-ws-ecd]');
            const dateLabel = estimates.querySelector('[data-ws-ecd-label]');
            if (forecast.last_return && dateLabel) {
                days.textContent = '0';
                days.parentElement.title = 'All forecast operations have returned.';
                dateLabel.textContent = 'Last return:';
                date.textContent = forecast.last_return;
                date.classList.add('ws-esd-returned');
            } else {
                days.textContent = forecast.days;
                date.textContent = forecast.date;
                if (['overdue', 'soon', 'future'].includes(forecast.tone)) date.classList.add('ws-esd-' + forecast.tone);
            }
            forecastResults.set(button, forecast.html);
            button.innerHTML = '<i class="bi bi-eye" aria-hidden="true"></i> Details';
            button.setAttribute('aria-label', button.getAttribute('aria-label').replace('Calculate forecast', 'Process days breakdown'));
            button.setAttribute('aria-haspopup', 'dialog');
            button.setAttribute('aria-expanded', 'false');
        } catch {
            if (!cards.contains(button)) return;
            button.innerHTML = '<i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Retry';
            window.showNotification?.('Could not calculate the forecast. Try again.', 'error');
        } finally {
            button.disabled = false;
            button.removeAttribute('aria-busy');
        }
    }

    document.addEventListener('click', event => {
        if (event.target.closest('[data-ws-remaining-close]')) closeRemaining(true);
        else if (remainingPopover && !remainingPopover.contains(event.target) && !event.target.closest('[data-ws-remaining]')) closeRemaining();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && remainingPopover) { event.preventDefault(); closeRemaining(true); }
    });
    document.addEventListener('scroll', event => {
        if (!remainingPopover || remainingPopover.contains(event.target)) return;
        const anchor = remainingTrigger?.getBoundingClientRect();
        if (!remainingTrigger?.isConnected || !anchor || Math.abs(anchor.left - remainingAnchor.left) > 1 || Math.abs(anchor.top - remainingAnchor.top) > 1) closeRemaining();
    }, true);
    window.addEventListener('resize', () => closeRemaining());

    async function loadCardPanels(card, section) {
        const parts = section === 'parts';
        const panels = [...card.querySelectorAll(parts ? '[data-ws-panel="parts"]' : '[data-ws-panel="processes"], [data-ws-panel="ec"]')];
        if (!panels.length || panels[0].getAttribute('aria-busy') === 'true'
            || (!parts && panels[0].hasAttribute('data-ws-loaded'))) return;
        panels.forEach(panel => {
            panel.setAttribute('aria-busy', 'true');
            panel.innerHTML = '<div class="ws-empty" role="status">Loading…</div>';
        });

        try {
            const result = await fetchPanels(parts ? card.dataset.wsPartsUrl : card.dataset.wsProcessesUrl);
            if (!cards.contains(card)) return;
            if (!panels.every(panel => typeof result?.[panel.dataset.wsPanel]?.html === 'string' && result[panel.dataset.wsPanel].counts)) {
                throw new Error('Invalid panel response.');
            }
            panels.forEach(panel => {
                const {html, counts, progress} = result[panel.dataset.wsPanel];
                panel.innerHTML = html;
                panel.setAttribute('data-ws-loaded', '');
                const header = panel.previousElementSibling;
                header.querySelectorAll('[data-ws-count]').forEach(counter => {
                    counter.textContent = counts[counter.dataset.wsCount];
                    counter.hidden = false;
                });
                const progressSlot = header.querySelector('[data-ws-panel-progress]');
                if (progressSlot && typeof progress === 'string') {
                    progressSlot.innerHTML = progress;
                    progressSlot.hidden = false;
                }
                restoreDetailScroll(panel);
            });
        } catch {
            if (!cards.contains(card)) return;
            panels.forEach(panel => {
                panel.innerHTML = '<div class="ws-empty" role="status">Unable to load details. <button type="button" class="btn btn-sm btn-outline-info" data-ws-panel-retry>Retry</button></div>';
            });
        } finally {
            panels.forEach(panel => panel.removeAttribute('aria-busy'));
        }
    }

    function restoreDetailScroll(panel) {
        const position = savedDetailScroll[panel.id];
        if (!position || panel.hidden || panel.closest('.ws-halves[hidden]') || fullscreen.contains(panel)) return;
        delete savedDetailScroll[panel.id];
        panel.scrollTop = position.top || 0;
        panel.scrollLeft = position.left || 0;
    }

    const panelAnimations = new WeakMap();
    function setPanelOpen(button, open, animate = true) {
        const detail = document.getElementById(button.dataset.wsDetail);
        if (!detail) return;
        animate = animate && !fullscreen.contains(detail);
        const from = animate && !detail.hidden ? detail.getBoundingClientRect().height : 0;
        panelAnimations.get(detail)?.cancel();
        panelAnimations.delete(detail);
        button.setAttribute('aria-expanded', String(open));
        if (!animate || window.matchMedia('(prefers-reduced-motion: reduce)').matches || !detail.animate) {
            detail.hidden = !open;
            detail.style.overflow = '';
            return;
        }
        detail.hidden = false;
        const to = open ? parseFloat(getComputedStyle(detail).height) : 0;
        detail.style.overflow = 'hidden';
        const animation = detail.animate([{height: `${from}px`}, {height: `${to}px`}], {
            duration: 260, easing: 'cubic-bezier(.22,.61,.36,1)', fill: 'forwards',
        });
        panelAnimations.set(detail, animation);
        animation.onfinish = () => {
            if (panelAnimations.get(detail) !== animation) return;
            detail.hidden = !open;
            detail.style.overflow = '';
            animation.cancel();
            panelAnimations.delete(detail);
        };
    }
    function toggleCard(button) {
        const details = document.getElementById(button.getAttribute('aria-controls'));
        const open = details.hidden;
        closeRemaining();
        if (open) {
            details.querySelectorAll('[data-ws-detail]').forEach(panel => {
                setPanelOpen(panel, panel.hasAttribute('data-ws-default-open'), false);
            });
        }
        details.hidden = !open;
        button.setAttribute('aria-expanded', String(open));
        if (open) {
            const card = button.closest('.ws-card');
            loadCardPanels(card, 'processes');
            details.querySelectorAll('[data-ws-loaded]').forEach(restoreDetailScroll);
        }
        remember();
    }

    function toggleDetail(button) {
        const detail = document.getElementById(button.dataset.wsDetail);
        if (!detail) return;
        const open = button.getAttribute('aria-expanded') !== 'true';
        closeRemaining();
        setPanelOpen(button, open);
        if (open) {
            loadCardPanels(button.closest('.ws-card'), detail.dataset.wsPanel);
            if (detail.hasAttribute('data-ws-loaded')) restoreDetailScroll(detail);
        }
        remember();
    }

    function openFullscreen(trigger) {
        const card = trigger.closest('.ws-card');
        const details = card.querySelector('.ws-halves');
        const collapsed = details.hidden;
        const panelScroll = new Map();
        const placeholder = document.createElement('div');
        placeholder.style.height = `${details.getBoundingClientRect().height}px`;
        fullscreenView = {trigger, details, collapsed, placeholder, panelScroll, top: scroll.scrollTop, left: scroll.scrollLeft};

        closeRemaining();
        details.querySelectorAll('[data-ws-detail]').forEach(button => {
            const panel = document.getElementById(button.dataset.wsDetail);
            panelScroll.set(panel, {top: panel.scrollTop, left: panel.scrollLeft});
            setPanelOpen(button, collapsed ? button.hasAttribute('data-ws-default-open') : button.getAttribute('aria-expanded') === 'true', false);
        });
        details.before(placeholder);
        details.hidden = false;
        card.append(fullscreen);
        fullscreen.append(details);
        fullscreen.querySelector('h2').textContent = card.querySelector('.ws-number').textContent;
        fullscreen.showModal();
        details.scrollTop = 0;
        loadCardPanels(card, 'processes');
    }

    function closeFullscreen() {
        if (!fullscreenView) return;
        const {trigger, details, collapsed, placeholder, panelScroll, top, left} = fullscreenView;
        closeRemaining();
        fullscreen.close();
        details.hidden = collapsed;
        placeholder.replaceWith(details);
        sentinel.before(fullscreen);
        panelScroll.forEach((position, panel) => {
            panel.scrollTop = position.top;
            panel.scrollLeft = position.left;
            restoreDetailScroll(panel);
        });
        scroll.scrollTop = top;
        scroll.scrollLeft = left;
        trigger.focus({preventScroll:true});
        fullscreenView = null;
        remember();
    }

    fullscreen.querySelector('[data-ws-fullscreen-close]').addEventListener('click', closeFullscreen);
    fullscreen.addEventListener('cancel', event => {
        event.preventDefault();
        closeFullscreen();
    });

    function snapshot() {
        const detailScroll = {};
        const openPanels = [...cards.querySelectorAll('.ws-card-toggle[aria-expanded="true"], .ws-halves:not([hidden]) [data-ws-detail][aria-expanded="true"]')]
            .filter(button => !(fullscreenView?.collapsed && fullscreen.contains(button)))
            .map(button => document.getElementById(button.getAttribute('aria-controls'))).filter(Boolean);
        openPanels.forEach(element => {
            if (element.classList.contains('ws-detail')) {
                detailScroll[element.id] = savedDetailScroll[element.id] ?? fullscreenView?.panelScroll.get(element) ?? {top: element.scrollTop, left: element.scrollLeft};
            }
        });
        return {
            filters: Object.fromEntries(new FormData(form)),
            open: openPanels.map(element => element.id),
            ecClosedByDefault: true,
            scroll: {left: scroll.scrollLeft}, detailScroll,
        };
    }
    function flushState() {
        clearTimeout(saveTimer);
        if (dirty) { pendingSave = snapshot(); dirty = false; }
        if (!saving && pendingSave) {
            saving = (async () => {
                while (pendingSave) {
                    const value = pendingSave;
                    pendingSave = null;
                    await window.UserUiSettings.set('wo-status', 'state', value, {keepalive: true});
                }
            })().finally(() => { saving = null; });
        }
        return saving || Promise.resolve();
    }
    function remember() {
        if (restoring) return;
        dirty = true;
        clearTimeout(saveTimer);
        saveTimer = setTimeout(flushState, 250);
    }

    function showLoading() {
        sentinel.innerHTML = 'Loading<span class="ws-loading-dots" aria-hidden="true"><span>.</span><span>.</span><span>.</span></span>';
    }

    function filterUrl() {
        const url = new URL(form.action);
        for (const [key, value] of new FormData(form)) if (String(value).trim()) url.searchParams.set(key, String(value).trim());
        return url.toString();
    }
    function nearEnd() {
        return sentinel.getBoundingClientRect().top <= scroll.getBoundingClientRect().bottom + Math.max(240, scroll.clientHeight);
    }
    function maybeLoad() {
        if (!restoring && !fullscreenView && next && !loading && !failed && nearEnd()) load(next, false);
    }
    async function load(url, replace) {
        if (loading) return;
        closeRemaining();
        loading = true;
        const version = generation;
        const request = new AbortController();
        controller = request;
        showLoading();
        retry.classList.add('d-none');
        scroll.setAttribute('aria-busy', 'true');
        try {
            if (replace && pendingEcdSaves.size) await Promise.all(pendingEcdSaves);
            if (version !== generation) return;
            const response = await fetch(url, {headers: {'Accept': 'application/json'}, signal: request.signal});
            if (!response.ok) throw new Error('Unable to load workorders.');
            const data = await response.json();
            if (version !== generation) return;
            if (replace) {
                closeFullscreen();
                savedDetailScroll = {};
                activeEcdPicker = pressedEcdPicker = null;
                cards.querySelectorAll('.ws-ecd-input[data-project-date]').forEach(input => input._projectDatePicker?.destroy());
                ecdTooltips?.destroy();
                cards.innerHTML = data.html;
                ecdTooltips = initEcdTooltips();
                scroll.scrollTop = 0;
                remember();
            } else cards.insertAdjacentHTML('beforeend', data.html);
            appended = !replace;
            total.textContent = data.total;
            next = data.next;
            failed = null;
            sentinel.textContent = next ? '' : (data.total ? 'All matching workorders loaded' : '');
            if (replace) history.replaceState(null, '', url);
        } catch (error) {
            if (version !== generation || error.name === 'AbortError') return;
            failed = {url, replace};
            sentinel.textContent = 'Unable to load workorders. Please retry.';
            retry.classList.remove('d-none');
        } finally {
            if (version === generation) {
                loading = false;
                scroll.setAttribute('aria-busy', 'false');
            }
        }
    }
    function refresh(delay = 0) {
        clearTimeout(timer);
        generation++;
        controller?.abort();
        loading = false;
        failed = null;
        next = null;
        retry.classList.add('d-none');
        showLoading();
        timer = setTimeout(() => load(filterUrl(), true), delay);
    }
    window.jQuery('#wsCustomer').select2({
        width: '100%', minimumResultsForSearch: 0, placeholder: 'All customers', allowClear: true
    }).on('select2:open', () => {
        window.jQuery('.select2-container--open .select2-dropdown').addClass('ws-customer-dropdown');
    }).on('change', () => refresh());
    document.getElementById('wsWorkorder').addEventListener('input', () => refresh(300));
    sortBoxes.forEach(box => box.addEventListener('change', () => {
        if (box.checked) sortBoxes.forEach(other => { if (other !== box) other.checked = false; });
        refresh();
    }));
    const statusBoxes = [...form.querySelectorAll('[data-ws-status]')];
    statusBoxes.forEach(box => box.addEventListener('change', () => {
        document.getElementById('wsState').value = statusBoxes.filter(item => item.checked).map(item => item.dataset.wsStatus).join(',') || 'all';
        refresh();
    }));
    form.addEventListener('submit', event => { event.preventDefault(); refresh(); });
    cards.addEventListener('pointerdown', event => {
        if (event.target.closest('[data-ws-clear-ecd]')) event.preventDefault();
    });
    cards.addEventListener('click', event => {
        const editor = event.target.closest('.ws-ecd-form');
        if (editor) {
            if (event.target.matches('.ws-ecd-input')) openEcdCalendar(event.target);
            else if (event.target.closest('[data-ws-clear-ecd]')) saveCompletionDate(editor, null);
            else if (dismissingEcd && event.target.closest('label')?.control === activeEcdPicker?.input) event.preventDefault();
            return;
        }
        const roButton = event.target.closest('[data-ws-ro]');
        if (roButton) {
            closeRemaining();
            openRo(roButton);
            return;
        }
        if (event.target.closest('[data-ws-panel-retry]')) {
            const panel = event.target.closest('[data-ws-panel]');
            panel.previousElementSibling.focus({preventScroll:true});
            loadCardPanels(panel.closest('.ws-card'), panel.dataset.wsPanel);
            return;
        }
        const remainingButton = event.target.closest('[data-ws-remaining]');
        if (remainingButton) {
            if (remainingButton.hasAttribute('data-ws-forecast') && !forecastResults.has(remainingButton)) calculateForecast(remainingButton);
            else openRemaining(remainingButton);
            return;
        }
        const identity = event.target.closest('.ws-identity');
        if (identity) {
            if (dismissingEcd) return;
            const fullscreenButton = event.target.closest('[data-ws-fullscreen]');
            if (fullscreenButton) {
                openFullscreen(fullscreenButton);
                return;
            }
            const toggle = identity.querySelector('.ws-card-toggle');
            if (toggle && (toggle.contains(event.target) || (!event.target.closest('a,button') && !window.getSelection()?.toString()))) {
                toggleCard(toggle);
            }
            return;
        }
        const button = event.target.closest('[data-ws-detail]');
        if (button && !dismissingEcd) toggleDetail(button);
    });
    cards.addEventListener('input', event => {
        const search = event.target.closest('[data-ws-prl-search]');
        if (!search) return;

        const section = search.closest('section');
        const query = search.value.trim().replace(/\s+/g, ' ').toLocaleLowerCase();
        let hasMatches = false;
        section.querySelectorAll('tbody tr').forEach(row => {
            row.hidden = !Array.from(row.cells).slice(0, 3).some(cell =>
                cell.textContent.trim().replace(/\s+/g, ' ').toLocaleLowerCase().includes(query));
            hasMatches ||= !row.hidden;
        });
        section.querySelector('[data-ws-prl-no-matches]').hidden = hasMatches;
    });
    cards.addEventListener('change', event => {
        if (event.target.matches('.ws-ecd-input')) saveCompletionDate(event.target.form);
    });
    cards.addEventListener('keydown', event => {
        if (event.key !== 'Enter' || event.isComposing || !event.target.matches('.ws-ecd-input')) return;
        event.preventDefault();
        event.stopPropagation();
        const input = event.target;
        if (input.value.trim() === input.dataset.saved && !input._projectDatePicker?.isOpen) {
            openEcdCalendar(input);
        } else {
            saveCompletionDate(input.form, input.value.trim() || null);
            input._projectDatePicker?.close();
        }
    }, true);
    cards.addEventListener('submit', event => {
        if (!event.target.matches('.ws-ecd-form')) return;
        event.preventDefault();
        saveCompletionDate(event.target);
    });
    cards.addEventListener('scroll', event => {
        if (!fullscreen.contains(event.target)) remember();
    }, true);
    // Wait for the latest write before navigating, including an immediately opened WO.
    document.addEventListener('click', async event => {
        const link = event.target.closest('a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || link.target === '_blank') return;
        const url = new URL(link.href, location.href);
        if (url.origin !== location.origin || url.pathname === location.pathname && url.hash) return;
        if (!dirty && !saving && !pendingSave && !pendingEcdSaves.size) return;
        event.preventDefault();
        await Promise.all([flushState(), ...pendingEcdSaves]);
        location.assign(link.href);
    });
    window.addEventListener('pagehide', flushState);
    document.addEventListener('visibilitychange', () => { if (document.hidden) flushState(); });
    retry.addEventListener('click', () => { if (failed) load(failed.url, failed.replace); });
    sentinel.textContent = next ? '' : (cards.querySelector('.ws-card') ? 'All matching workorders loaded' : '');
    cards.querySelectorAll('.ws-card-toggle[aria-expanded="true"]').forEach(button => {
        loadCardPanels(button.closest('.ws-card'), 'processes');
    });
    if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
    scroll.scrollTop = 0;
    scroll.scrollLeft = initial.scroll?.left || 0;
    let previousTop = scroll.scrollTop;
    let previousLeft = scroll.scrollLeft;
    scroll.addEventListener('scroll', () => {
        const {scrollTop, scrollLeft} = scroll;
        if (scrollTop > previousTop) maybeLoad();
        if (scrollLeft !== previousLeft) remember();
        previousTop = scrollTop;
        previousLeft = scrollLeft;
    }, {passive:true});

    // A downward gesture can request the next page even when the current cards fit.
    function loadAtBottom(event) {
        if (scroll.scrollHeight - scroll.clientHeight - scroll.scrollTop <= 1
            && !event.target.closest('.ws-detail')) maybeLoad();
    }
    scroll.addEventListener('wheel', event => {
        if (event.deltaY > 0) loadAtBottom(event);
    }, {passive:true});
    let touchY = null;
    scroll.addEventListener('touchstart', event => {
        touchY = event.touches.length === 1 ? event.touches[0].clientY : null;
    }, {passive:true});
    scroll.addEventListener('touchend', event => {
        if (touchY !== null && event.changedTouches[0]?.clientY < touchY - 8) loadAtBottom(event);
        touchY = null;
    }, {passive:true});
    scroll.addEventListener('keydown', event => {
        if (['ArrowDown', 'PageDown', 'End'].includes(event.key)
            && !event.target.matches('input, textarea, select, [contenteditable="true"]')) loadAtBottom(event);
    });
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        if (appended) location.reload();
        else scroll.scrollTop = 0;
    });
    document.querySelector('.wo-status').classList.remove('ws-restoring');
    requestAnimationFrame(() => { restoring = false; });
})();
