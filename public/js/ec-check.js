(() => {
    const root = document.querySelector('[data-ec-check]');
    const legacy = root?.querySelector('[data-legacy-results]');
    if (legacy) {
        const items = [...legacy.querySelectorAll('[data-legacy-row]')];
        root.querySelector('#ec-legacy-filter').addEventListener('input', event => {
            const query = event.target.value.trim().toLowerCase();
            for (const item of items) item.hidden = !item.dataset.reference.toLowerCase().includes(query);
            legacy.querySelector('[data-legacy-empty]').hidden = items.some(item => !item.hidden);
        });
        for (const item of items) {
            const dialog = item.querySelector('dialog');
            if (!dialog) continue;
            const form = dialog.querySelector('form');
            const {result, confirmed, reference} = form.elements;
            const submit = form.querySelector('[type="submit"]');
            function preview() {
                const notify = ['oem', 'customer'].includes(result.value);
                for (const line of form.querySelectorAll('[data-impact]')) {
                    const key = line.dataset.impact;
                    line.hidden = !result.value || (key === 'notify' ? !notify : key === 'note' ? notify : key !== result.value);
                }
                submit.disabled = !confirmed.checked || !result.value || !reference.value.trim();
            }
            form.addEventListener('input', event => {
                if (event.target !== confirmed) confirmed.checked = false;
                preview();
            });
            form.addEventListener('submit', () => { submit.disabled = true; });
            item.querySelector('[data-legacy-open]').addEventListener('click', () => {
                form.reset();
                preview();
                dialog.showModal();
            });
            item.querySelector('[data-legacy-cancel]').addEventListener('click', () => dialog.close());
        }
        return;
    }
    const review = root?.querySelector('[data-ec-review]');
    if (!review) return;

    const rows = [...root.querySelectorAll('[data-ec-row]')];
    const count = root.querySelector('[data-ec-selected]');
    const dialog = root.querySelector('[data-ec-confirm]');
    const summary = root.querySelector('[data-ec-summary]');
    const filter = root.querySelector('[data-ec-filter]');
    const results = root.querySelector('[data-ec-results]');
    const empty = root.querySelector('[data-ec-empty]');
    const applyForm = root.querySelector('[data-ec-apply]');
    const confirmError = root.querySelector('[data-ec-confirm-error]');
    let reviewPending = false;

    function selections() {
        return rows.flatMap(row => {
            const control = row.querySelector('[data-ec-action]:checked');
            if (!control?.value) return [];
            if (control.type === 'checkbox') {
                return [{ label: row.dataset.ecLabel + ' · ' + control.value }];
            }
            const action = control.value;
            const selectedTarget = action === 'link' ? row.querySelector('[data-ec-target]')?.selectedOptions[0] : null;
            const targetEntry = control.dataset.ecEntry || selectedTarget?.value;
            if (action === 'link' && !targetEntry) return [];
            const payload = { action };
            if (action !== 'restore') payload.process_id = Number(row.dataset.ecProcess);
            if (action === 'restore' || action === 'link') {
                payload.entry_id = Number(targetEntry ?? row.dataset.ecEntry);
                payload.version = Number(control.dataset.ecVersion ?? selectedTarget?.dataset.ecVersion ?? row.dataset.ecVersion);
            }
            return [{
                payload,
                label: row.dataset.ecLabel + ' · ' + control.labels[0].textContent.trim() +
                    (selectedTarget ? ' · ' + selectedTarget.textContent : ''),
            }];
        });
    }

    function refresh() {
        const size = selections().length;
        review.disabled = reviewPending || size === 0;
        count.textContent = size + ' selected';
    }

    function syncTarget(row) {
        const target = row.querySelector('[data-ec-target]');
        if (target) target.hidden = target.disabled = row.querySelector('[data-ec-action]:checked')?.value !== 'link';
    }

    function refreshDecisions() {
        rows.forEach(syncTarget);
        refresh();
    }

    root.addEventListener('change', event => {
        if (event.target === filter) {
            rows.forEach(row => {
                const status = row.dataset.ecRow;
                row.hidden = filter.value === 'review' ? status === 'Linked' : filter.value !== 'all' && status !== filter.value;
            });
            empty.hidden = rows.some(row => !row.hidden);
            results.scrollTop = 0;
        }
        if (event.target.matches('input[type="radio"][data-ec-action]')) {
            syncTarget(event.target.closest('[data-ec-row]'));
        }
        refresh();
    });

    review.addEventListener('click', async () => {
        if (reviewPending) return;
        const selected = selections();
        if (!selected.length) return;

        if (applyForm) {
            if (typeof window.confirmDialog !== 'function') {
                confirmError.hidden = false;
                return;
            }
            reviewPending = review.disabled = true;
            let submitted = false;
            try {
                const confirmed = await window.confirmDialog({
                    title: 'Proposed changes',
                    message: selected.map(selection => selection.label).join('\n'),
                    okText: 'Apply selected',
                    cancelText: 'Back to comparison',
                });
                if (confirmed) {
                    applyForm.elements.actions.value = JSON.stringify(selected.map(selection => selection.payload));
                    applyForm.requestSubmit();
                    submitted = true;
                }
            } catch (error) {
                confirmError.hidden = false;
            } finally {
                if (!submitted) {
                    reviewPending = false;
                    refresh();
                    review.focus();
                }
            }
            return;
        }

        const items = selected.map(selection => {
            const item = document.createElement('li');
            item.textContent = selection.label;
            return item;
        });
        summary.replaceChildren(...items);
        dialog.showModal();
    });

    refreshDecisions();
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        reviewPending = false;
        refreshDecisions();
    });
})();
