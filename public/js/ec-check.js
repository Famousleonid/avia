(() => {
    const root = document.querySelector('[data-ec-check]');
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

    function selections() {
        return rows.flatMap(row => {
            const control = row.querySelector('[data-ec-action]');
            if (!control) return [];
            if (control.type === 'checkbox') {
                return control.checked ? [{ label: row.dataset.ecLabel + ' · ' + control.value }] : [];
            }
            if (!control.value) return [];
            const action = control.value;
            const selectedTarget = action === 'link' ? row.querySelector('[data-ec-target]').selectedOptions[0] : null;
            if (action === 'link' && !selectedTarget?.value) return [];
            const payload = { action };
            if (action !== 'restore') payload.process_id = Number(row.dataset.ecProcess);
            if (action === 'restore' || action === 'link') {
                payload.entry_id = Number(selectedTarget?.value ?? row.dataset.ecEntry);
                payload.version = Number(selectedTarget?.dataset.ecVersion ?? row.dataset.ecVersion);
            }
            return [{
                payload,
                label: row.dataset.ecLabel + ' · ' + control.selectedOptions[0].textContent +
                    (selectedTarget ? ' · ' + selectedTarget.textContent : ''),
            }];
        });
    }

    function refresh() {
        const size = selections().length;
        review.disabled = size === 0;
        count.textContent = size + ' selected';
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
        if (event.target.matches('select[data-ec-action]')) {
            const target = event.target.closest('tr').querySelector('[data-ec-target]');
            if (target) target.hidden = event.target.value !== 'link';
        }
        refresh();
    });

    review.addEventListener('click', async () => {
        const selected = selections();
        if (!selected.length) return;

        if (applyForm) {
            if (typeof window.confirmDialog !== 'function') {
                confirmError.hidden = false;
                return;
            }
            review.disabled = true;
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
})();
