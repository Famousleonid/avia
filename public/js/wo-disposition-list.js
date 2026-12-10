(() => {
    const picker = document.querySelector('[data-disposition-picker]');
    if (!picker) return;

    const input = picker.querySelector('input');
    const clear = picker.querySelector('[data-disposition-clear]');
    const panel = picker.querySelector('[data-disposition-options]');
    const list = panel.querySelector('[role="listbox"]');
    const status = panel.querySelector('[role="status"]');
    let timer;
    let request;
    let active = -1;

    function close() {
        clearTimeout(timer);
        request?.abort();
        panel.hidden = true;
        list.replaceChildren();
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        active = -1;
    }

    async function suggest(number) {
        request = new AbortController();
        const { signal } = request;
        const url = new URL(input.form.action);
        url.search = new URLSearchParams({ number, suggestions: '1' });
        panel.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        status.hidden = false;
        status.textContent = 'Searching…';
        try {
            const response = await fetch(url, { signal, headers: { Accept: 'application/json' }, spinner: false });
            if (!response.ok) throw new Error('Search failed');
            const results = await response.json();
            if (signal.aborted) return;
            for (const [index, match] of results.entries()) {
                const option = document.createElement('a');
                option.id = `disposition-match-${index}`;
                option.href = match.url;
                option.tabIndex = -1;
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', 'false');
                option.textContent = match.number;
                const detail = [match.customer, match.part_number && `P/N ${match.part_number}`,
                    match.serial_number && `S/N ${match.serial_number}`].filter(Boolean).join(' · ');
                if (detail) {
                    const label = document.createElement('small');
                    label.textContent = detail;
                    option.append(label);
                }
                list.append(option);
            }
            status.hidden = results.length > 0;
            status.textContent = results.length ? '' : 'No matching workorders.';
        } catch {
            if (!signal.aborted) status.textContent = 'Could not load matches. Use Search to try again.';
        }
    }

    input.addEventListener('input', () => {
        close();
        const number = input.value.replace(/\D/g, '');
        clear.hidden = !input.value;
        if (number) timer = setTimeout(() => suggest(number), 180);
        else if (!input.value && document.querySelector('[data-report-rows]')) location.assign(input.form.action);
    });
    clear.addEventListener('click', () => {
        input.value = '';
        input.dispatchEvent(new Event('input'));
        input.focus();
    });
    input.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            if (!panel.hidden) event.preventDefault();
            close();
        }
        const options = [...list.children];
        if (!options.length) return;
        if (event.key === 'Enter' && active !== -1) {
            event.preventDefault();
            location.assign(options[active].href);
        }
        if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
        event.preventDefault();
        if (active !== -1) options[active].setAttribute('aria-selected', 'false');
        active = event.key === 'ArrowDown' ? (active + 1) % options.length : (active < 1 ? options.length - 1 : active - 1);
        options[active].setAttribute('aria-selected', 'true');
        input.setAttribute('aria-activedescendant', options[active].id);
        options[active].scrollIntoView({ block: 'nearest' });
    });
    picker.addEventListener('focusout', event => { if (event.relatedTarget && !picker.contains(event.relatedTarget)) close(); });
    document.addEventListener('click', event => { if (!picker.contains(event.target)) close(); });
})();

(() => {
    const more = document.querySelector('[data-report-more]');
    if (!more) return;

    const rows = document.querySelector('[data-report-rows]');
    const link = more.querySelector('a');
    const status = more.querySelector('[role="status"]');
    let loading = false;
    const observer = typeof IntersectionObserver === 'function' ? new IntersectionObserver(entries => {
        if (entries.some(entry => entry.isIntersecting)) loadMore();
    }, { root: more.closest('.wo-reports-scroll'), rootMargin: '180px 0px' }) : null;

    async function loadMore() {
        if (loading) return;
        loading = true;
        observer?.unobserve(more);
        status.textContent = 'Loading…';
        const url = new URL(link.href);
        url.searchParams.set('rows', '1');

        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, spinner: false });
            if (!response.ok) throw new Error('Unable to load workorders');
            const { html, next } = await response.json();
            rows.insertAdjacentHTML('beforeend', html);
            status.textContent = '';
            if (next) {
                link.href = next;
                observer?.observe(more);
            } else {
                more.remove();
            }
        } catch {
            status.textContent = 'Could not load workorders. Try again.';
        } finally {
            loading = false;
        }
    }

    link.addEventListener('click', event => {
        event.preventDefault();
        loadMore();
    });
    observer?.observe(more);
})();
