(() => {
    const button = document.querySelector('[data-std-toggle-excluded]');
    if (!button) return;

    window.refreshStdSheetRows = async (show = button.getAttribute('aria-pressed') === 'true') => {
        const url = new URL(window.location.href);
        if (show) url.searchParams.set('show_excluded', '1');
        else url.searchParams.delete('show_excluded');
        const response = await fetch(url, {headers: {'Accept': 'text/html'}, cache: 'no-store'});
        if (!response.ok || response.redirected) throw new Error('Could not load process sheet rows. Please refresh the page and try again.');
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
        const sheets = [...doc.querySelectorAll('.std-sheet-container')];
        const first = document.querySelector('.std-sheet-container');
        if (!sheets.length || !first || !doc.getElementById(button.id)) throw new Error('Could not load process sheet rows.');
        // Keep the first page/header and its live QR host; replace the paginated table only.
        const sections = ['.page-rows-container', '.std-table-summary', '.std-footer']
            .map(selector => [first.querySelector(selector), sheets[0].querySelector(selector)]);
        if (sections.some(([current, next]) => !current || !next)) throw new Error('Could not load process sheet rows.');
        for (const [current, next] of sections) current.replaceWith(document.importNode(next, true));
        document.querySelectorAll('.std-sheet-container').forEach(sheet => { if (sheet !== first) sheet.remove(); });
        let last = first;
        for (const sheet of sheets.slice(1)) {
            const next = document.importNode(sheet, true);
            last.after(next);
            last = next;
        }
        button.setAttribute('aria-pressed', String(show));
        button.textContent = show ? 'Hide crossed-out rows' : 'Show crossed-out rows';
        window.history.replaceState(null, '', url);
    };

    button.addEventListener('click', async () => {
        button.disabled = true;
        try {
            await window.refreshStdSheetRows(button.getAttribute('aria-pressed') !== 'true');
        } catch (error) {
            window.showNotification(error.message, 'error');
        } finally {
            button.disabled = false;
        }
    });
})();
