(() => {
    const routeDialog = document.querySelector('[data-part-route]');
    routeDialog?.addEventListener('click', event => {
        const toggle = event.target.closest('[data-traveler-toggle]');
        if (!toggle) return;
        const expand = toggle.getAttribute('aria-expanded') !== 'true';
        toggle.setAttribute('aria-expanded', String(expand));
        for (const row of routeDialog.querySelectorAll('[data-traveler-member]')) {
            if (row.dataset.travelerMember === toggle.dataset.travelerToggle) row.hidden = !expand;
        }
    });
    let routeRequest;
    routeDialog?.addEventListener('close', () => {
        if (!routeDialog.open) routeRequest?.abort();
    });

    async function openProcesses(url, correspondence) {
        if (!routeDialog || routeDialog.open) return;
        const content = routeDialog.querySelector('.ec-route-body');
        const caption = routeDialog.querySelector('[data-route-caption]');
        routeRequest?.abort();
        const controller = routeRequest = new AbortController();
        caption.textContent = '';
        content.textContent = 'Loading part processes…';
        routeDialog.showModal();
        try {
            const response = await fetch(url, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                signal: controller.signal, cache: 'no-store', spinner: false,
            });
            if (response.redirected || !response.ok) throw new Error();
            const html = await response.text();
            if (controller.signal.aborted || !routeDialog.open) return;
            content.innerHTML = html;
            const context = content.querySelector('[data-route-context]').dataset.routeContext;
            caption.textContent = [context, correspondence].filter(Boolean).join(' · ');
            content.scrollTop = 0;
        } catch {
            if (!controller.signal.aborted) content.textContent = 'Unable to load part processes. Close this window and try again.';
        }
    }

    routeDialog?.addEventListener('show-processes', event => openProcesses(event.detail));
    document.querySelectorAll('[data-part-processes]').forEach(button => {
        button.addEventListener('click', () => {
            openProcesses(button.dataset.partProcesses, button.dataset.correspondence);
        });
    });
})();
