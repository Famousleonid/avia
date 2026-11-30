(() => {
    const archive = document.querySelector('[data-main-archived-tasks]');
    if (!archive) return;

    const toggle = archive.querySelector('#main-archived-tasks-toggle');
    const panel = archive.querySelector('#main-archived-tasks-panel');
    const loading = archive.querySelector('[data-archive-loading]');
    const content = archive.querySelector('[data-archive-content]');
    const heading = archive.querySelector('.wo-notes-head');
    const scroller = archive.closest('.main-tasks-notes-window');
    const leftColumn = scroller.closest('.main-gt-scroll-area');
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    let loaded = false;

    const archiveSize = new ResizeObserver(([entry]) => {
        leftColumn.style.setProperty('--main-archive-height', `${entry.contentRect.height}px`);
    });
    archiveSize.observe(panel);

    function reveal() {
        if (panel.inert) return;
        const bounds = panel.getBoundingClientRect();
        const header = heading.getBoundingClientRect();
        const viewportTop = scroller.getBoundingClientRect().top + scroller.clientTop;
        if (bounds.top >= header.bottom - 1 && bounds.bottom <= viewportTop + scroller.clientHeight) return;

        const top = bounds.top - viewportTop + scroller.scrollTop - header.height;
        scroller.scrollTo({ top, behavior: reducedMotion.matches ? 'instant' : 'smooth' });
    }

    panel.addEventListener('transitionend', event => {
        if (event.target === panel && event.propertyName === 'grid-template-rows') reveal();
    });

    toggle.addEventListener('click', async () => {
        if (!panel.inert) {
            toggle.setAttribute('aria-expanded', 'false');
            panel.inert = true;
            panel.classList.remove('is-open');
            return;
        }

        if (!loaded) {
            toggle.disabled = true;
            toggle.setAttribute('aria-busy', 'true');
            loading.hidden = false;
            try {
                const response = await fetch(archive.dataset.mainArchivedTasks, {
                    headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
                    spinner: false,
                });
                if (!response.ok || response.redirected) throw new Error('Archive request failed');
                content.innerHTML = await response.text();
                loaded = true;
            } catch {
                window.showNotification('Could not load archived task dates. Try again.', 'error');
                return;
            } finally {
                toggle.disabled = false;
                toggle.removeAttribute('aria-busy');
                loading.hidden = true;
            }
        }

        toggle.setAttribute('aria-expanded', 'true');
        panel.inert = false;
        panel.classList.add('is-open');
        if (reducedMotion.matches) requestAnimationFrame(reveal);
    });
})();
