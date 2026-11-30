// main.js

// =====================================================
// Delayed activity indicator: short operations do not flash.
// =====================================================

// элемент с data-spinner или старым классом .press-spinner
// <form data-no-spinner>...</form> - если нужно не включать спинер
// fetch(url, { method:'POST', body: fd, spinner: false }); - если нужно не включать спинер

(function () {
    const SHOW_DELAY_MS = 500;
    const RING_DELAY_MS = 2000;

    let pendingSpinner = 0;
    let showTimer = null;
    let ringTimer = null;
    let visible = false;
    const operations = new Set();

    function getSpinnerEl() {
        let el = document.querySelector('#spinner-load');
        if (!el && document.body) {
            el = document.createElement('div');
            el.id = 'spinner-load';
            el.className = 'spinner-win d-none';
            el.setAttribute('role', 'status');
            document.body.append(el);
        }
        return el;
    }

    function showNow() {
        const el = getSpinnerEl();
        if (!el || visible) return;
        visible = true;
        el.classList.remove('spinner-border', 'app-busy-ring');
        el.classList.add('app-busy-dots');
        if (!el.querySelector('.app-busy-dot')) {
            el.innerHTML = '<span class="app-busy-dot"></span><span class="app-busy-dot"></span><span class="app-busy-dot"></span><span class="visually-hidden">Loading...</span>';
        }
        el.classList.remove('d-none');
        ringTimer = setTimeout(() => {
            ringTimer = null;
            if (!visible) return;
            el.classList.replace('app-busy-dots', 'app-busy-ring');
            el.innerHTML = '<span class="spinner-border text-warning" aria-hidden="true"></span><span class="visually-hidden">Loading...</span>';
        }, RING_DELAY_MS);
    }

    function hideNow() {
        const el = getSpinnerEl();
        if (!el) return;
        if ([...operations].some(op => op.visible)) return;
        clearTimeout(ringTimer);
        ringTimer = null;
        visible = false;
        el.classList.add('d-none');
    }

    // Independent leases survive legacy safeHideSpinner calls from form validation.
    window.beginAppBusy = function () {
        const operation = { visible: false };
        operations.add(operation);
        const timer = setTimeout(() => { operation.visible = true; showNow(); }, SHOW_DELAY_MS);
        return function end() {
            clearTimeout(timer);
            operations.delete(operation);
            if (!pendingSpinner) hideNow();
        };
    };

    // публичные (совместимость со старым кодом)
    window.showLoadingSpinner = function () {

        pendingSpinner++;

        if (pendingSpinner < 1) pendingSpinner = 1;

        // уже ждём показ — второй таймер не ставим
        if (showTimer) return;

        showTimer = setTimeout(() => {
            showTimer = null;
            // показываем только если всё ещё есть ожидание
            if (pendingSpinner > 0) showNow();
        }, SHOW_DELAY_MS);

    };

    window.hideLoadingSpinner = function () {
        pendingSpinner = Math.max(0, pendingSpinner - 1);
        if (pendingSpinner === 0) {
            if (showTimer) {
                clearTimeout(showTimer);
                showTimer = null;
            }
            hideNow();
        }
    };

    // ====== SAFE SPINNER (global) ======
    window.safeShowSpinner = function () {
        try { window.showLoadingSpinner(); } catch (e) { /* ignore */ }
    };

    // делаем "жёсткое" скрытие (сброс счётчиков)
    window.safeHideSpinner = function () {
        pendingSpinner = 0;
        if (showTimer) {
            clearTimeout(showTimer);
            showTimer = null;
        }
        try { hideNow(); } catch (e) { /* ignore */ }
    };

    window.addEventListener('pageshow', function () {
        window.safeHideSpinner();
    });
})();


// =====================================================
// GLOBAL SPINNER CLICK (delegation)
// =====================================================
(function () {
    if (window.__spinnerDelegationBound) return;
    window.__spinnerDelegationBound = true;

    document.addEventListener('click', function (e) {

        if (e.target.closest('[data-no-spinner]')) return;
        if (e.target.closest('[data-bs-toggle]')) return;
        if (e.target.closest('#showAll')) return;
        if (e.target.closest('#showAll') || e.target.closest('label[for="showAll"]')) return;

        // 2) ищем ближайший элемент с data-spinner или старым классом .press-spinner
        const target = e.target.closest('[data-spinner], .press-spinner');
        if (!target) return;

        if (e.defaultPrevented) return;
        if (typeof window.safeShowSpinner === 'function') {

            window.safeShowSpinner();
        } else if (typeof window.showLoadingSpinner === 'function') {
            try { window.showLoadingSpinner(); } catch (_) {}
        }
    }, true);
})();

// =====================================================
// GLOBAL FORM SUBMIT SPINNER (all forms)
// =====================================================
(function () {
    if (window.__globalSubmitSpinnerBound) return;
    window.__globalSubmitSpinnerBound = true;

    document.addEventListener('submit', function (e) {

        const form = e.target;
        if (!form || form.tagName !== 'FORM') return;

        // отключение спиннера для конкретной формы
        if (form.hasAttribute('data-no-spinner')) return;

        if (form.classList.contains('js-ajax')) return;

        if (typeof window.safeShowSpinner === 'function') window.safeShowSpinner();
    }, true);
})();


// =====================================================
// GLOBAL FETCH SPINNER (with pending counter)
// =====================================================
(function () {
    if (window.__fetchSpinnerWrapped) return;
    window.__fetchSpinnerWrapped = true;

    // если fetch недоступен — просто выходим
    if (typeof window.fetch !== 'function') return;

    const originalFetch = window.fetch.bind(window);

    function shouldSkipSpinner(input, init) {
        // Writes are foreground operations by default. Background callers opt out.
        const method = String(init?.method || input?.method || 'GET').toUpperCase();
        if (init.spinner !== true && ['GET', 'HEAD'].includes(method)) return true;

        // explicit off still supported
        if (init && init.spinner === false) return true;

        // 2) заголовок-выключатель
        const h = init && init.headers;
        if (h) {
            const getHeader = (name) => {
                if (h instanceof Headers) return h.get(name);
                if (Array.isArray(h)) {
                    const found = h.find(([k]) => String(k).toLowerCase() === name.toLowerCase());
                    return found ? found[1] : null;
                }
                return h[name] || h[name.toLowerCase()] || null;
            };
            if (getHeader('X-No-Spinner')) return true;
        }

        // 3) если URL содержит маркер
        const url = (typeof input === 'string') ? input : (input && input.url) ? input.url : '';
        if (url.includes('no_spinner=1')) return true;
        if (url.includes('/_debugbar/')) return true;

        return false;
    }

    window.fetch = function (input, init = {}) {
        init = init || {};

        const skip = shouldSkipSpinner(input, init);

        const finishBusy = skip ? null : window.beginAppBusy?.();

        return originalFetch(input, init)
            .finally(() => {
                finishBusy?.();
            });
    };
    function bindAjaxActivity() {
        if (!window.jQuery || window.__ajaxActivityBound) return;
        window.__ajaxActivityBound = true;
        const active = new WeakMap();
        window.jQuery(document).on('ajaxSend.appActivity', function (_event, xhr, settings) {
            if (!shouldSkipSpinner(settings.url, { ...settings, method: settings.type })) {
                active.set(xhr, window.beginAppBusy?.());
            }
        }).on('ajaxComplete.appActivity', function (_event, xhr) {
            active.get(xhr)?.();
            active.delete(xhr);
        });
    }
    bindAjaxActivity();
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bindAjaxActivity, { once: true });
})();


// =====================================================
// SESSION EXPIRY TRACKER + SERVER CHECK
// =====================================================
(function () {
    if (window.__sessionHeartbeatBound) return;
    window.__sessionHeartbeatBound = true;

    const config = window.appSessionConfig || {};
    if (!config.enabled || typeof window.fetch !== 'function') return;

    const heartbeatUrl = config.heartbeatUrl || '/session/heartbeat';
    const loginUrl = config.loginUrl || '/login';
    const lifetimeMinutes = Math.max(1, Number(config.lifetimeMinutes || 120));
    const lifetimeMs = lifetimeMinutes * 60 * 1000;
    const graceMs = 1500;

    let redirecting = false;
    let expiryTimer = null;
    let expiryCheckInFlight = false;
    let expectedExpiryAt = Date.now() + lifetimeMs;

    function isSessionExpiredResponse(response) {
        return !!response && (response.status === 401 || response.status === 419);
    }

    function buildRequestUrl(input) {
        if (typeof input === 'string') return input;
        if (input && typeof input.url === 'string') return input.url;
        return '';
    }

    function isHeartbeatRequest(input) {
        const url = buildRequestUrl(input);
        return !!url && url.indexOf(heartbeatUrl) !== -1;
    }

    function getRequestHeader(input, init, name) {
        const expected = String(name || '').toLowerCase();
        const sources = [];

        if (init && init.headers) sources.push(init.headers);
        if (input && typeof input.headers !== 'undefined') sources.push(input.headers);

        for (const headers of sources) {
            if (!headers) continue;

            if (typeof Headers !== 'undefined' && headers instanceof Headers) {
                const value = headers.get(name);
                if (value !== null) return String(value);
                continue;
            }

            if (Array.isArray(headers)) {
                const match = headers.find((header) => String(header[0] || '').toLowerCase() === expected);
                if (match) return String(match[1] || '');
                continue;
            }

            if (typeof headers === 'object') {
                const key = Object.keys(headers).find((header) => header.toLowerCase() === expected);
                if (key) return String(headers[key] || '');
            }
        }

        return '';
    }

    function isAjaxJsonRequest(input, init) {
        const accept = getRequestHeader(input, init, 'Accept').toLowerCase();
        const requestedWith = getRequestHeader(input, init, 'X-Requested-With').toLowerCase();

        return requestedWith === 'xmlhttprequest' || accept.indexOf('application/json') !== -1;
    }

    function redirectToLogin(reason) {
        if (redirecting) return;
        redirecting = true;

        try {
            if (typeof window.safeHideSpinner === 'function') window.safeHideSpinner();
        } catch (e) { /* ignore */ }

        if (typeof window.showNotification === 'function') {
            const message = reason === 'expired'
                ? 'Session expired. Redirecting to login...'
                : 'Authentication required. Redirecting to login...';
            try { window.showNotification(message, 'warning', 2500); } catch (e) { /* ignore */ }
        }

        const target = window.location.href || loginUrl;
        window.setTimeout(() => {
            const nextUrl = loginUrl + (loginUrl.indexOf('?') === -1 ? '?' : '&') + 'next=' + encodeURIComponent(target);
            window.location.assign(nextUrl);
        }, 150);
    }

    function scheduleExpiryCheck() {
        if (expiryTimer) {
            window.clearTimeout(expiryTimer);
            expiryTimer = null;
        }

        const delay = Math.max(0, expectedExpiryAt - Date.now() + graceMs);
        expiryTimer = window.setTimeout(runExpiryCheck, delay);
    }

    function bumpExpectedExpiry() {
        expectedExpiryAt = Date.now() + lifetimeMs;
        scheduleExpiryCheck();
    }

    function runExpiryCheck() {
        if (redirecting || expiryCheckInFlight) return;

        // If the page came back into activity and expiry moved, just reschedule.
        if (Date.now() + 250 < expectedExpiryAt) {
            scheduleExpiryCheck();
            return;
        }

        expiryCheckInFlight = true;

        window.fetch(heartbeatUrl, {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            cache: 'no-store',
            ignoreSessionExpiry: true,
        })
            .then((response) => {
                if (isSessionExpiredResponse(response)) {
                    redirectToLogin(response.status === 419 ? 'expired' : 'unauthenticated');
                    return;
                }

                // Session is still alive, likely because another request refreshed it.
                bumpExpectedExpiry();
            })
            .catch(() => {
                // Network glitch: try again a bit later without forcing logout.
                expectedExpiryAt = Date.now() + 30000;
                scheduleExpiryCheck();
            })
            .finally(() => {
                expiryCheckInFlight = false;
            });
    }

    window.handleExpiredSession = redirectToLogin;

    const originalFetch = window.fetch.bind(window);
    window.fetch = function (input, init = {}) {
        return originalFetch(input, init).then((response) => {
            const ignoreSessionExpiry = !!(init && init.ignoreSessionExpiry);
            const heartbeatRequest = isHeartbeatRequest(input);
            const localErrorHandler = isAjaxJsonRequest(input, init);

            if (!ignoreSessionExpiry && !heartbeatRequest && !localErrorHandler && isSessionExpiredResponse(response)) {
                redirectToLogin(response.status === 419 ? 'expired' : 'unauthenticated');
                return response;
            }

            if (!heartbeatRequest && response && response.ok) {
                bumpExpectedExpiry();
            }

            return response;
        });
    };

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible' && Date.now() >= expectedExpiryAt) {
            runExpiryCheck();
        }
    });

    scheduleExpiryCheck();
})();


// =====================================================
// NOTIFICATIONS
// =====================================================

/**
 * Глобальная система уведомлений для JSON ответов и других сообщений
 * Использование:
 *   showNotification('Success message', 'success')
 *   showNotification('Error message', 'error')
 *   showNotification('Info message', 'info')
 *   showNotification('Warning message', 'warning')
 */
function showNotification(message, type = 'info', duration = 4000) {
    if (type === 'warning' || type === 'error' || type === 'danger') duration = Math.max(10000, duration);
    if (typeof window.notify === 'function') {
        window.notify(message, type, duration);
        return;
    }

    // Удаляем предыдущие уведомления, если есть
    const existingNotifications = document.querySelectorAll('.custom-notification');
    existingNotifications.forEach(notif => {
        if (notif.parentNode) {
            notif.remove();
        }
    });

    // Создаем контейнер для уведомлений, если его нет
    let notificationContainer = document.getElementById('notification-container');
    if (!notificationContainer) {
        notificationContainer = document.createElement('div');
        notificationContainer.id = 'notification-container';
        notificationContainer.style.cssText = `
    position: fixed;
    bottom: 20px;
    right: 20px;
    z-index: 10000;
    display: flex;
    flex-direction: column-reverse;
    gap: 10px;
    max-width: 400px;
    pointer-events: none;
`;
        document.body.appendChild(notificationContainer);
    }

    // Определяем цвета и иконки в зависимости от типа
    const types = {
        success: {
            bg: '#198754',
            icon: '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="currentColor" viewBox="0 0 16 16"><path d="M10.97 4.97a.75.75 0 0 1 1.07 1.05l-3.99 4.99a.75.75 0 0 1-1.08.02L4.324 8.384a.75.75 0 1 1 1.06-1.06l2.094 2.093 3.473-4.425a.267.267 0 0 1 .02-.022z"/></svg>',
            border: '#146c43' // чуть темнее (как btn-success hover)
        },
        error: {
            bg: '#dc3545',
            icon: '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="currentColor" viewBox="0 0 16 16"><path d="M16 8A8 8 0 1 1 0 8a8 8 0 0 1 16 0zM5.354 4.646a.5.5 0 1 0-.708.708L7.293 8l-2.647 2.646a.5.5 0 0 0 .708.708L8 8.707l2.646 2.647a.5.5 0 0 0 .708-.708L8.707 8l2.647-2.646a.5.5 0 0 0-.708-.708L8 7.293 5.354 4.646z"/></svg>',
            border: '#b02a37'
        },
        warning: {
            bg: '#ffc107',
            icon: '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="#212529" viewBox="0 0 16 16"><path d="M8.982 1.566a1.13 1.13 0 0 0-1.96 0L.165 13.233c-.457.778.091 1.767.98 1.767h13.713c.889 0 1.438-.99.98-1.767L8.982 1.566zM8 5c.535 0 .954.462.9.995l-.35 3.507a.552.552 0 0 1-1.1 0L7.1 5.995A.905.905 0 0 1 8 5zm.002 6a1 1 0 1 1 0 2 1 1 0 0 1 0-2z"/></svg>',
            border: '#cc9a06',
            text: '#212529' // важно: тёмный текст для warning
        },
        info: {
            bg: '#0dcaf0',
            icon: '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="#212529" viewBox="0 0 16 16"><path d="M8 16A8 8 0 1 0 8 0a8 8 0 0 0 0 16zm.93-9.412-1 4.705c-.07.34.029.533.304.533.194 0 .487-.07.686-.246l-.088.416c-.287.346-.92.598-1.465.598-.703 0-1.002-.422-.808-1.319l.738-3.468c.064-.293.006-.399-.287-.47l-.451-.081.082-.381 2.29-.287zM8 5.5a1 1 0 1 1 0-2 1 1 0 0 1 0 2z"/></svg>',
            border: '#0aa2c0',
            text: '#212529'
        }
    };

    const config = types[type] || types.info;

    const notification = document.createElement('div');
    notification.className = 'custom-notification';
    notification.style.cssText = `
        background: ${config.bg};
        color: ${config.text || 'white'};
        padding: 16px 20px;
        border-radius: 8px;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.3);
        display: flex;
        align-items: center;
        gap: 12px;
        min-width: 300px;
        max-width: 400px;
        animation: slideInRight 0.3s ease-out;
        pointer-events: auto;
        border-left: 4px solid ${config.border};
        font-size: 14px;
        line-height: 1.5;
    `;

    notification.innerHTML = `
        <div style="flex-shrink: 0; display: flex; align-items: center;">
            ${config.icon}
        </div>
        <div style="flex: 1; word-wrap: break-word;">
            ${message}
        </div>
        <button type="button" class="btn-close btn-close-white" style="flex-shrink: 0; opacity: 0.8;" aria-label="Close"></button>
    `;

    if (!document.getElementById('notification-styles')) {
        const style = document.createElement('style');
        style.id = 'notification-styles';
        style.textContent = `
            @keyframes slideInRight {
                from { transform: translateX(100%); opacity: 0; }
                to { transform: translateX(0); opacity: 1; }
            }
            @keyframes slideOutRight {
                from { transform: translateX(0); opacity: 1; }
                to { transform: translateX(100%); opacity: 0; }
            }
            .custom-notification { transition: all 0.3s ease-out; }
        `;
        document.head.appendChild(style);
    }

    const closeBtn = notification.querySelector('.btn-close');
    const closeNotification = () => {
        notification.style.animation = 'slideOutRight 0.3s ease-out';
        setTimeout(() => {
            if (notification.parentNode) {
                notification.remove();
            }
        }, 300);
    };

    closeBtn.addEventListener('click', closeNotification);

    notificationContainer.appendChild(notification);

    const timeout = setTimeout(closeNotification, duration);

    notification.addEventListener('mouseenter', () => {
        clearTimeout(timeout);
    });

    notification.addEventListener('mouseleave', () => {
        setTimeout(closeNotification, duration);
    });
}

// aliases
function showSuccessMessage(message, duration) { showNotification(message, 'success', duration); }
function showErrorMessage(message, duration)   { showNotification(message, 'error', duration); }
function showInfoMessage(message, duration)    { showNotification(message, 'info', duration); }
function showWarningMessage(message, duration) { showNotification(message, 'warning', duration); }

window.showNotification = showNotification;


window.notify = function (message, type = 'info', durationMs = 6000) {
    if (type === 'warning' || type === 'error' || type === 'danger') durationMs = Math.max(10000, durationMs);
    // убираем предыдущие (как у тебя)
    document.querySelectorAll('.notify-status').forEach(el => el.remove());

    const map = {
        success: 'alert-success',
        error: 'alert-danger',
        danger: 'alert-danger',
        warning: 'alert-warning',
        info: 'alert-info'
    };

    const cls = map[type] || map.info;

    const sec = Math.max(2, Math.round(durationMs / 1000));

    const el = document.createElement('div');
    el.className = `notify-status alert ${cls}`;
    el.setAttribute('role', 'alert');

    el.innerHTML = `
    <div class="notify-text" style="flex:1; min-width: 0;">${String(message)}</div>
    <button type="button" class="btn-close" aria-label="Close"></button>
    <span class="notify-countdown">${sec}</span>
  `;

    document.body.appendChild(el);

    const countdownEl = el.querySelector('.notify-countdown');
    const closeBtn = el.querySelector('.btn-close');

    let value = sec;
    let closed = false;

    const cleanup = () => {
        if (closed) return;
        closed = true;
        el.classList.add('hide');
        el.classList.remove('show');

        clearInterval(tick);

        // убрать после анимации
        setTimeout(() => el.remove(), 1100);
    };

    // показать
    setTimeout(() => el.classList.add('show'), 80);

    // countdown
    const tick = setInterval(() => {
        value--;
        if (value <= 0) {
            countdownEl.textContent = '0';
            cleanup();
        } else {
            countdownEl.textContent = String(value);
        }
    }, 1000);

    // авто-скрытие
    const autoTimer = setTimeout(cleanup, durationMs);

    // крестик
    closeBtn.addEventListener('click', () => {
        clearTimeout(autoTimer);
        cleanup();
    });
};

window.notifySuccess = (msg, ms) => window.notify(msg, 'success', ms ?? 6000);
window.notifyError   = (msg, ms) => window.notify(msg, 'error',   ms ?? 5000);
window.notifyInfo    = (msg, ms) => window.notify(msg, 'info',    ms ?? 6000);
window.notifyWarn    = (msg, ms) => window.notify(msg, 'warning', ms ?? 6000);


window.confirmDialog = function ({
                                     title = 'Confirm',
                                     titleDanger = false,
                                     message = 'Are you sure?',
                                     highlightText = '',
                                     discardText = '',
                                     okText = 'OK',
                                     cancelText = 'Cancel',
                                     danger = false
                                 } = {}) {
    return new Promise((resolve) => {
        // создаём один раз
        let modalEl = document.getElementById('globalConfirmModal');
        if (!modalEl) {
            modalEl = document.createElement('div');
            modalEl.id = 'globalConfirmModal';
            modalEl.className = 'modal fade';
            modalEl.tabIndex = -1;
            modalEl.innerHTML = `
        <div class="modal-dialog modal-dialog-centered">
          <div class="modal-content bg-dark text-light border border-secondary">
            <div class="modal-header">
              <h5 class="modal-title" id="globalConfirmTitle"></h5>
              <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="globalConfirmBody"></div>
            <div class="modal-footer">
              <button type="button" class="btn btn-outline-secondary" data-cancel></button>
              <button type="button" class="btn" data-ok></button>
            </div>
          </div>
        </div>
      `;
            document.body.appendChild(modalEl);
        }

        const titleEl  = modalEl.querySelector('#globalConfirmTitle');
        const bodyEl   = modalEl.querySelector('#globalConfirmBody');
        const okBtn    = modalEl.querySelector('[data-ok]');
        const cancelBtn= modalEl.querySelector('[data-cancel]');

        let discardBtn = modalEl.querySelector('[data-discard]');
        if (!discardBtn) {
            discardBtn = document.createElement('button');
            discardBtn.type = 'button'; discardBtn.className = 'btn btn-outline-warning';
            discardBtn.dataset.discard = ''; okBtn.before(discardBtn);
        }
        discardBtn.hidden = !discardText; discardBtn.textContent = discardText;
        titleEl.textContent = title;
        titleEl.classList.toggle('text-danger', titleDanger);
        bodyEl.textContent = message;
        if (highlightText && message.includes(highlightText)) {
            const index = message.indexOf(highlightText);
            const highlight = document.createElement('span');
            highlight.className = 'text-info';
            highlight.textContent = highlightText;
            bodyEl.replaceChildren(document.createTextNode(message.slice(0, index)), highlight,
                document.createTextNode(message.slice(index + highlightText.length)));
        }
        cancelBtn.textContent = cancelText;
        okBtn.textContent = okText;

        okBtn.className = danger ? 'btn btn-danger' : 'btn btn-info';

        const bsModal = bootstrap.Modal.getOrCreateInstance(modalEl, { backdrop: 'static' });
        const parentModal = [...document.querySelectorAll('.modal.show')]
            .filter(el => el !== modalEl)
            .sort((a, b) => (parseInt(getComputedStyle(b).zIndex) || 0) - (parseInt(getComputedStyle(a).zIndex) || 0))[0];
        const confirmZ = Math.max(11000, (parseInt(parentModal && getComputedStyle(parentModal).zIndex) || 0) + 20);
        modalEl.style.zIndex = String(confirmZ);

        let resolved = false;
        let shown = false;
        let choice;
        const closeBtn = modalEl.querySelector('[data-bs-dismiss="modal"]');

        const cleanup = () => {
            okBtn.removeEventListener('click', onOk);
            discardBtn.removeEventListener('click', onDiscard);
            cancelBtn.removeEventListener('click', onCancel);
            closeBtn.removeEventListener('click', onCancel);
            modalEl.removeEventListener('shown.bs.modal', onShown);
            modalEl.removeEventListener('hidden.bs.modal', onHidden);
        };

        const finish = (val) => {
            if (resolved) return;
            resolved = true;
            cleanup();
            resolve(val);
        };

        // Bootstrap ignores hide() during its opening transition. Remember an
        // early tap and hide after shown; resolve only when the modal is gone.
        const choose = (value) => {
            if (resolved || choice !== undefined) return;
            choice = value;
            if (shown) bsModal.hide();
        };
        const onShown = () => {
            shown = true;
            if (choice !== undefined) bsModal.hide();
        };
        const onOk = () => {
            if (typeof window.hapticTap === 'function') window.hapticTap(20);
            choose(true);
        };

        const onCancel = () => {
            if (typeof window.hapticTap === 'function') window.hapticTap(10);
            choose(false);
        };

        const onHidden = () => {
            if (parentModal?.classList.contains('show')) {
                document.body.classList.add('modal-open');
                bootstrap.Modal.getInstance(parentModal)?._focustrap?.activate();
            }
            // если закрыли крестиком/тапом
            finish(choice === undefined ? false : choice);
        };

        const onDiscard = () => choose('discard');
        discardBtn.addEventListener('click', onDiscard);
        okBtn.addEventListener('click', onOk);
        cancelBtn.addEventListener('click', onCancel);
        closeBtn.addEventListener('click', onCancel);
        modalEl.addEventListener('shown.bs.modal', onShown);
        modalEl.addEventListener('hidden.bs.modal', onHidden);

        bsModal.show();
        const backdrops = document.querySelectorAll('.modal-backdrop');
        if (backdrops.length) backdrops[backdrops.length - 1].style.zIndex = String(confirmZ - 5);
    });
};

window.inputDialog = function ({
                                   title = 'Input',
                                   message = '',
                                   value = '',
                                   placeholder = '',
                                   okText = 'OK',
                                   cancelText = 'Cancel',
                                   pattern = null,
                                   invalidMessage = 'Invalid value'
                               } = {}) {
    return new Promise((resolve) => {
        let modalEl = document.getElementById('globalInputModal');
        if (!modalEl) {
            modalEl = document.createElement('div');
            modalEl.id = 'globalInputModal';
            modalEl.className = 'modal fade';
            modalEl.tabIndex = -1;
            modalEl.innerHTML = `
        <div class="modal-dialog modal-dialog-centered modal-sm">
          <div class="modal-content bg-dark text-light border border-secondary">
            <div class="modal-header">
              <h5 class="modal-title" id="globalInputTitle"></h5>
              <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
              <div class="small text-secondary mb-2" id="globalInputMessage"></div>
              <input type="text" class="form-control" id="globalInputField">
              <div class="invalid-feedback" id="globalInputInvalid"></div>
            </div>
            <div class="modal-footer py-2">
              <button type="button" class="btn btn-outline-secondary btn-sm" data-cancel></button>
              <button type="button" class="btn btn-info btn-sm" data-ok></button>
            </div>
          </div>
        </div>
      `;
            document.body.appendChild(modalEl);
        }

        const titleEl = modalEl.querySelector('#globalInputTitle');
        const messageEl = modalEl.querySelector('#globalInputMessage');
        const inputEl = modalEl.querySelector('#globalInputField');
        const invalidEl = modalEl.querySelector('#globalInputInvalid');
        const okBtn = modalEl.querySelector('[data-ok]');
        const cancelBtn = modalEl.querySelector('[data-cancel]');
        const regex = pattern ? new RegExp(pattern) : null;

        titleEl.textContent = title;
        messageEl.textContent = message;
        messageEl.classList.toggle('d-none', !message);
        inputEl.value = value || '';
        inputEl.placeholder = placeholder || '';
        inputEl.classList.remove('is-invalid');
        invalidEl.textContent = invalidMessage;
        cancelBtn.textContent = cancelText;
        okBtn.textContent = okText;

        const bsModal = bootstrap.Modal.getOrCreateInstance(modalEl, { backdrop: 'static' });
        let resolved = false;

        const cleanup = () => {
            okBtn.removeEventListener('click', onOk);
            cancelBtn.removeEventListener('click', onCancel);
            modalEl.removeEventListener('shown.bs.modal', onShown);
            modalEl.removeEventListener('hidden.bs.modal', onHidden);
            inputEl.removeEventListener('keydown', onKeydown);
            inputEl.removeEventListener('input', clearInvalid);
        };

        const finish = (val) => {
            if (resolved) return;
            resolved = true;
            cleanup();
            resolve(val);
        };

        const clearInvalid = () => inputEl.classList.remove('is-invalid');

        const onOk = () => {
            const nextValue = inputEl.value.trim();
            if (regex && !regex.test(nextValue)) {
                inputEl.classList.add('is-invalid');
                inputEl.focus();
                return;
            }
            if (typeof window.hapticTap === 'function') window.hapticTap(20);
            bsModal.hide();
            finish(nextValue);
        };

        const onCancel = () => {
            if (typeof window.hapticTap === 'function') window.hapticTap(10);
            bsModal.hide();
            finish(null);
        };

        const onHidden = () => finish(null);
        const onShown = () => {
            inputEl.focus();
            inputEl.select();
        };
        const onKeydown = (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                onOk();
            }
        };

        okBtn.addEventListener('click', onOk);
        cancelBtn.addEventListener('click', onCancel);
        modalEl.addEventListener('shown.bs.modal', onShown);
        modalEl.addEventListener('hidden.bs.modal', onHidden);
        inputEl.addEventListener('keydown', onKeydown);
        inputEl.addEventListener('input', clearInvalid);

        bsModal.show();
    });
};




// ====== HAPTIC FEEDBACK (mobile) ======
window.hapticTap = function (pattern = 10) {
    if (!('vibrate' in navigator)) return;    try {
        navigator.vibrate(pattern);
    } catch (e) {
        // silently ignore
    }
};

// =====================================================
// GLOBAL AJAX FORM SUBMIT (for inline save without reload)
// usage: window.ajaxSubmit(form) or just ajaxSubmit(form)
// =====================================================
(function () {
    if (window.__ajaxSubmitBound) return;
    window.__ajaxSubmitBound = true;

    function getToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    }

    function clearFieldErrors(form) {
        form.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
        form.querySelectorAll('.invalid-feedback').forEach(el => el.remove());
    }

    function showFieldErrors(form, errors) {
        clearFieldErrors(form);

        if (!errors) return;

        Object.keys(errors || {}).forEach((field) => {
            const input = form.querySelector(`[name="${field}"]`);
            if (!input) return;

            // если это flatpickr с altInput — подсветим ВИДИМЫЙ input
            const visible = input._flatpickr?.altInput || input;

            visible.classList.add('is-invalid');
            setTimeout(() => visible.classList.remove('is-invalid'), 2000);
        });
    }
// ===== WO bushing: счётчики finished/total и класс «готово» без перезагрузки =====
    function refreshWoBushingStripCounts(form) {
        if (!form?.closest?.('.wo-bushings-list')) return;

        const body = form.closest('.accordion-body');
        if (!body) return;

        const blocks = body.querySelectorAll('.wo-bush-process-block');
        let sectionFinished = 0;
        let sectionTotal = 0;

        blocks.forEach((block) => {
            let t = 0;
            let f = 0;
            block.querySelectorAll('tbody tr').forEach((tr) => {
                const q = parseInt(tr.getAttribute('data-bush-line-qty') || '0', 10);
                const lineQty = Number.isFinite(q) && q > 0 ? q : 0;
                t += lineQty;
                const inp = tr.querySelector('input[name="date_finish"]');
                const hasFinish = inp ? String(inp.value || '').trim() !== '' : tr.dataset.bushFinished === '1';
                if (hasFinish) f += lineQty;
            });

            sectionFinished += f;
            sectionTotal += t;

            const countEl = block.querySelector('.wo-bush-strip-count.wo-bush-strip-count--sm');
            if (countEl) {
                const a = countEl.querySelector('.wo-bush-strip-count-a');
                const b = countEl.querySelector('.wo-bush-strip-count-b');
                if (a) a.textContent = String(f);
                if (b) b.textContent = String(t);
                countEl.classList.toggle('wo-bush-strip-count--done', t > 0 && f === t);
            }
        });

        const item = body.closest('.accordion-item');
        const stripCount = item?.querySelector('.accordion-header .wo-bush-strip-count');
        if (stripCount && !stripCount.classList.contains('wo-bush-strip-count--sm')) {
            const a = stripCount.querySelector('.wo-bush-strip-count-a');
            const b = stripCount.querySelector('.wo-bush-strip-count-b');
            if (a) a.textContent = String(sectionFinished);
            if (b) b.textContent = String(sectionTotal);
            stripCount.classList.toggle('wo-bush-strip-count--done', sectionTotal > 0 && sectionFinished === sectionTotal);
        }
    }

    window.refreshWoBushingStripCounts = refreshWoBushingStripCounts;

// ===== helper =====
    function applyGeneralTaskButtonState(form, data) {
        if (!form?.classList?.contains('js-main-inline-ajax')) return;
        const raw = data?.general_task_all_finished;
        if (raw === undefined || raw === null) return;
        const allFinished = raw === true || raw === 1 || raw === '1' || raw === 'true';

        let gtId = form?.dataset?.gtId;
        if (!gtId) {
            gtId = form?.closest?.('.js-gt-pane')?.dataset?.gtId;
        }
        if (!gtId) return;

        const buttons = document.querySelectorAll(`.js-gt-btn[data-gt-id="${gtId}"]`);
        if (!buttons.length) return;
        buttons.forEach((btn) => {
            btn.classList.toggle('btn-outline-success', allFinished);
            btn.classList.toggle('btn-outline-danger', !allFinished);
        });
    }

    function dateValue(row, name) {
        return String(row?.querySelector(`input.finish-input[name="${name}"]`)?.value || '').trim();
    }

    function rowComplete(row) {
        return dateValue(row, 'date_start') !== '' && dateValue(row, 'date_finish') !== '';
    }

    function applyMainsRightShowAllFilter(root = document) {
        const checkbox = document.getElementById('showAll');
        const rightPanel = root.querySelector?.('.bottom-col.right') || document.querySelector('.bottom-col.right');
        if (!rightPanel) return;

        const showAll = checkbox
            ? !!checkbox.checked
            : window.UserScopedStorage.getItem('avia_show_all_right') === '1';

        rightPanel.querySelectorAll('tr[data-closed]').forEach((tr) => {
            if (tr.dataset.stdRow === '1') {
                tr.style.display = '';
                return;
            }

            const isClosed = tr.dataset.closed === '1';
            tr.style.display = (!showAll && isClosed) ? 'none' : '';
        });
    }

    window.applyMainsRightShowAllFilter = applyMainsRightShowAllFilter;

    function applyRowDateSavedState(form, data) {
        if (!data || (!Object.prototype.hasOwnProperty.call(data, 'date_start') && !Object.prototype.hasOwnProperty.call(data, 'date_finish'))) {
            return false;
        }

        const table = form?.closest?.('.main-std-processes-block table, .main-parts-processes-block table, .wo-bushings-list table');
        if (!table) return false;

        const tr = form.closest('tr');
        if (!tr || !table.contains(tr)) return false;

        tr.querySelectorAll('input.finish-input[name="date_start"], input.finish-input[name="date_finish"]').forEach(inp => {
            const field = inp.name;
            const fpInst = inp._flatpickr;
            const userField = field === 'date_start' ? 'date_start_user' : 'date_finish_user';

            if (Object.prototype.hasOwnProperty.call(data, field)) {
                const v = data[field] ?? '';
                inp.value = v;
                if (fpInst) {
                    if (v) {
                        fpInst.setDate(v, false, 'Y-m-d');
                    } else {
                        fpInst.clear(false);
                    }
                }
            }

            if (Object.prototype.hasOwnProperty.call(data, userField)) {
                const label = field === 'date_start' ? 'Start date' : 'Finish date';
                const userName = data[userField] || '';
                const title = userName
                    ? `${label} last edited by ${userName}`
                    : `${label} editor: not recorded`;
                inp.title = title;
                inp.dataset.userTitle = title;
                if (fpInst?.altInput) fpInst.altInput.title = title;
            }

            const hasValue = String(inp.value ?? '').trim() !== '';
            inp.classList.toggle('has-finish', hasValue);
            if (inp.classList && inp.classList.contains('paint-native-date')) {
                inp.classList.toggle('paint-date-empty', !hasValue);
            }

            const alt = fpInst?.altInput;
            if (alt && alt.classList.contains('finish-input')) {
                alt.classList.toggle('has-finish', hasValue);
            }

            inp.classList.add('is-saved-field');
            setTimeout(() => inp.classList.remove('is-saved-field'), 800);

            inp.dataset.original = inp.value ?? '';
        });

        tr.setAttribute('data-closed', rowComplete(tr) ? '1' : '0');
        applyMainsRightShowAllFilter();
        return true;
    }

    function applySavedState(form, data) {
        const tr = form.closest('tr');
        const userCell = tr?.querySelector('.js-last-user');
        if (userCell && data && (Object.prototype.hasOwnProperty.call(data, 'user_name') || Object.prototype.hasOwnProperty.call(data, 'user'))) {
            const userName = data.user_name ?? data.user ?? '';
            userCell.textContent = userName;
            const tooltip = `<span style='color:#adb5bd'>Date updated by:</span> <span style='color:#0dcaf0;font-weight:500'>${userName || '—'}</span>`;
            userCell.setAttribute('data-tippy-content', tooltip);
            if (userCell._tippy) userCell._tippy.setContent(tooltip);
        }

        const icon = form.querySelector('.save-indicator');
        if (icon) icon.classList.add('d-none');

        const repairInp = form.querySelector('input[name="repair_order"]');
        if (repairInp) {
            repairInp.dataset.original = repairInp.value ?? '';
        }

        if (data && Object.prototype.hasOwnProperty.call(data, 'repair_order')) {
            const roValue = String(data.repair_order || '').trim();
            const roCell = tr?.querySelector('.main-readonly-ro');
            if (roCell) {
                roCell.textContent = roValue || '--';
                roCell.classList.toggle('has-value', roValue !== '');
                roCell.classList.toggle('is-empty', roValue === '');
            }
            if (repairInp) {
                repairInp.value = roValue;
                repairInp.dataset.original = roValue;
            }
        }

        const rowDatesUpdated = applyRowDateSavedState(form, data);

        if (!rowDatesUpdated) form.querySelectorAll('input.finish-input[name="date_start"], input.finish-input[name="date_finish"]').forEach(inp => {
            const field = inp.name;
            const fpInst = inp._flatpickr;
            const userField = field === 'date_start' ? 'date_start_user' : 'date_finish_user';
            if (data && Object.prototype.hasOwnProperty.call(data, field)) {
                const v = data[field] ?? '';
                inp.value = v;
                if (fpInst) {
                    if (v) {
                        fpInst.setDate(v, false, 'Y-m-d');
                    } else {
                        fpInst.clear(false);
                    }
                }
            }
            if (data && Object.prototype.hasOwnProperty.call(data, userField)) {
                const label = field === 'date_start' ? 'Start date' : 'Finish date';
                const userName = data[userField] || '';
                const title = userName
                    ? `${label} last edited by ${userName}`
                    : `${label} editor: not recorded`;
                inp.title = title;
                if (fpInst?.altInput) fpInst.altInput.title = title;
            }

            const hasValue = String(inp.value ?? '').trim() !== '';
            inp.classList.toggle('has-finish', hasValue);
            if (inp.classList && inp.classList.contains('paint-native-date')) {
                inp.classList.toggle('paint-date-empty', !hasValue);
            }

            const alt = fpInst?.altInput;
            if (alt && alt.classList.contains('finish-input')) {
                alt.classList.toggle('has-finish', hasValue);
            }

            inp.classList.add('is-saved-field');
            setTimeout(() => inp.classList.remove('is-saved-field'), 800);

            inp.dataset.original = inp.value ?? '';
        });

        const stdIgnoreCheckbox = form.querySelector('.js-std-ignore-row');
        if (stdIgnoreCheckbox && data && Object.prototype.hasOwnProperty.call(data, 'ignore_row')) {
            stdIgnoreCheckbox.checked = !!data.ignore_row;
            if (typeof window.applyStdIgnoreState === 'function') {
                window.applyStdIgnoreState(stdIgnoreCheckbox, data);
            }
        }

        refreshWoBushingStripCounts(form);
        applyGeneralTaskButtonState(form, data);
    }

    function applyNotesSavedState(form, data) {
        const ta = form.querySelector('textarea[name="notes"]');
        if (!ta) return;

        // обновить оригинал = текущее значение
        ta.dataset.original = ta.value ?? '';

        // спрятать 💾 в шапке
        const box = form.closest('.wo-notes-box');
        const icon = box ? box.querySelector('.js-notes-save-indicator') : null;
        if (icon) icon.classList.add('d-none');
    }

    function setNotesSaving(form, on) {
        const box = form.closest('.wo-notes-box');
        if (!box) return;

        const saving = box.querySelector('.js-notes-saving');
        if (saving) saving.classList.toggle('d-none', !on);
    }

    async function _ajaxSubmit(form) {
        if (form.classList.contains('is-saving')) return;
        if (form.querySelector('textarea[name="notes"]')) setNotesSaving(form, true);
        const url = form?.getAttribute?.('action');
        if (!url) return;

        const fd = new FormData(form);
        const stdIgnoreCheckbox = form.querySelector('.js-std-ignore-row');
        if (stdIgnoreCheckbox && !stdIgnoreCheckbox.disabled) {
            fd.set('ignore_row', stdIgnoreCheckbox.checked ? '1' : '0');
        }
        form.classList.add('is-saving');

        try {
            const res = await fetch(url, {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
                    'Accept': 'application/json',
                },
                body: fd,
                spinner: false,
            });

            const data = await res.json().catch(() => ({}));

            if (res.status === 422 && data?.training_required === true) {
                // Restore the saved date without firing another submit or showing success.
                const input = form.querySelector('input[name="date_finish"]');
                if (input) {
                    const original = input.dataset.original ?? input.defaultValue ?? '';
                    if (input._flatpickr) input._flatpickr.setDate(original || null, false, 'Y-m-d');
                    else input.value = original;
                    input.classList.toggle('has-finish', original !== '');
                    input._flatpickr?.altInput?.classList.toggle('has-finish', original !== '');
                }
                if (typeof window.confirmDialog !== 'function') {
                    window.showNotification?.(data.message, 'error');
                    return;
                }
                const go = await window.confirmDialog({title: 'Training required', titleDanger: true, message: data.message,
                    okText: data.training_url ? 'Create training' : 'OK', cancelText: 'Stay here'});
                if (go && data.training_url) window.location.assign(data.training_url);
                return;
            }

            // ✅ ошибки
            if (res.status === 422 || data?.success === false) {

                // 1) toast (у тебя уже есть готовый notifyError)
                const firstMsg = data?.errors ? Object.values(data.errors)?.[0]?.[0] : 'Validation error';
                if (firstMsg && typeof window.notifyError === 'function') {
                    window.notifyError(firstMsg, 5000);
                }

                // 2) сразу очистить невалидные поля (flatpickr + data-original)
                Object.keys(data.errors || {}).forEach((field) => {
                    const input = form.querySelector(`[name="${field}"]`);
                    if (!input) return;

                    const fp = input._flatpickr || null;
                    const visible = fp?.altInput || input;
                    visible.classList.add('is-invalid');
                    setTimeout(() => visible.classList.remove('is-invalid'), 1200);

                    if (fp) {
                        fp.clear();
                    } else {
                        input.value = '';
                    }
                    const hasValue = String(input.value ?? '').trim() !== '';
                    input.classList.toggle('has-finish', hasValue);
                    if (input.classList && input.classList.contains('paint-native-date')) {
                        input.classList.toggle('paint-date-empty', !hasValue);
                    }
                    const alt = fp?.altInput;
                    if (alt && alt.classList.contains('finish-input')) {
                        alt.classList.toggle('has-finish', hasValue);
                    }
                    input.setAttribute('data-original', input.value ?? '');
                });
                return;
            }

            // ✅ на всякий случай: реальные ошибки сервера
            if (!res.ok) throw new Error('Request failed');

            clearFieldErrors(form);

            if (form.querySelector('textarea[name="notes"]')) {
                applyNotesSavedState(form, data);
            } else {
                applySavedState(form, data);
            }

            // Notes: только индикатор 💾 / «Saving…», без зелёного toast (см. data-no-success-toast на форме).
            const suppressSuccessToast =
                form.hasAttribute('data-no-success-toast')
                || Boolean(form.querySelector('textarea[name="notes"]'));

            if (!suppressSuccessToast && typeof window.showNotification === 'function') {
                const okText = data?.message || form.getAttribute('data-success') || 'Saved';
                window.showNotification(okText, 'success', 2000);
            }

            // §4 gates: the finished process is a gate anchor — the verdict
            // must be recorded on Inspect and the plan rebuilt.
            if (data?.gate_reached && typeof window.showNotification === 'function') {
                window.showNotification('Gate process completed — record the verdict (Inspect) and press Update Processes', 'warning', 12000);
            }

            // Machining index: даты через js-ajax — перерисовка таблицы без полного reload (см. machining scripts)
            if (form.closest('#machining-wo-table') && form.querySelector('.machining-date-input-wrap')) {
                if (typeof window.refreshMachiningTableAfterEdits === 'function') {
                    window.refreshMachiningTableAfterEdits({ skipSpinner: true });
                } else {
                    setTimeout(() => window.location.reload(), 350);
                }
            }

        } catch (e) {
            console.error(e);
            if (typeof window.notifyError === 'function') window.notifyError('Request failed', 5000);
        } finally {
            if (form.querySelector('textarea[name="notes"]')) setNotesSaving(form, false);
            form.classList.remove('is-saving');
            if (typeof window.safeHideSpinner === 'function') window.safeHideSpinner();
        }
    }

// Notes autosave (blur / Ctrl+Enter): слушатели в resources/views/admin/mains/partials/js/mains-common.blade.php
// (дубликат здесь убран — иначе двойной ajaxSubmit и лишний success-toast после blur).



    // делаем глобально (и как window.ajaxSubmit, и как ajaxSubmit)
    window.ajaxSubmit = _ajaxSubmit;
    // чтобы можно было вызывать просто ajaxSubmit(form)
    if (typeof window.ajaxSubmit === 'function') {
        window.ajaxSubmitForm = _ajaxSubmit;
    }

    // загрузка юзеров + отправка сообщения
    (function () {
        const modalEl = document.getElementById('sendMsgModal');
        if (!modalEl) return;

        const sel = document.getElementById('msgUsers');
        const txt = document.getElementById('msgText');
        const len = document.getElementById('msgLen');
        const err = document.getElementById('msgErr');
        const ok  = document.getElementById('msgOk');
        const btn = document.getElementById('btnSendMsg');

        if (!sel || window.__sendMsgModalBound) return;

        function showErr(message){
            err.textContent = message || 'Error';
            err.classList.remove('d-none');
            ok.classList.add('d-none');
        }
        function showOk(){
            err.classList.add('d-none');
            ok.classList.remove('d-none');
            setTimeout(()=> ok.classList.add('d-none'), 1500);
        }

        txt.addEventListener('input', ()=> len.textContent = (txt.value || '').length);

        // при открытии — грузим список пользователей
        modalEl.addEventListener('show.bs.modal', async () => {
            err.classList.add('d-none');
            ok.classList.add('d-none');
            txt.value = '';
            len.textContent = '0';

            // если уже загружали - не грузим снова
            if (sel.options.length) return;

            try {
                const res = await fetch('/admin/messages/users', {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                const data = await res.json();

                sel.innerHTML = '';
                data.forEach(u => {
                    const opt = document.createElement('option');
                    opt.value = u.id;
                    opt.textContent = u.name;
                    sel.appendChild(opt);
                });
            } catch (e) {
                showErr('Cannot load users');
            }
        });

        btn.addEventListener('click', async () => {
            const userIds = Array.from(sel.selectedOptions).map(o => o.value);
            const message = (txt.value || '').trim();

            if (!userIds.length) return showErr('Select at least one user');
            if (!message) return showErr('Type a message');

            btn.disabled = true;

            try {
                const token = document.querySelector('meta[name="csrf-token"]').getAttribute('content');

                const res = await fetch('/admin/messages/send', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': token,
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: JSON.stringify({ user_ids: userIds, message })
                });

                const data = await res.json();
                if (!res.ok || !data.ok) {
                    return showErr(data.message || 'Send failed');
                }

                showOk();
                txt.value = '';
                len.textContent = '0';
                sel.selectedIndex = -1;
            } catch (e) {
                showErr('Send failed');
            } finally {
                btn.disabled = false;
            }
        });
    })();






})();
// Shared specification label for process selectors (text is never treated as HTML).
window.renderProcessChoiceLabel = function (label, process) {
    if (!label) return;
    label.classList.add('process-choice-label');
    label.textContent = process.process || '';
    if (process.process_comment) {
        const comment = document.createElement('span');
        comment.className = 'process-choice-comment';
        comment.textContent = process.process_comment;
        label.appendChild(comment);
    }
};
