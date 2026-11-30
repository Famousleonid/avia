(() => {
    const form = document.querySelector('#workEstimate');
    if (!form) return;

    const fields = form.querySelector('[data-estimate-fields]');
    const lines = form.querySelector('[data-estimate-lines]');
    const search = form.querySelector('[data-row-search]');
    const unpricedOnly = form.querySelector('[data-unpriced-only]');
    const addLine = form.querySelector('[data-add-line]');
    const currency = form.querySelector('[data-header="currency"]');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const buttons = Array.from(form.querySelectorAll('button[type="submit"]'));
    const formatter = new Intl.NumberFormat('en-CA');
    let revision = Number(form.dataset.revision);
    let dirty = false;
    let saving = false;
    let confirming = false;

    function notify(message, type = 'error') {
        if (typeof window.showNotification === 'function') {
            const safe = document.createElement('span');
            safe.textContent = message;
            window.showNotification(safe.innerHTML, type);
            return;
        }

        const notice = form.querySelector('[data-fallback-notice]');
        notice.textContent = message;
        notice.classList.toggle('alert-danger', type === 'error');
        notice.classList.toggle('alert-success', type === 'success');
        notice.hidden = false;
        notice.scrollIntoView({ block: 'nearest' });
    }

    function amountInCents(row) {
        const price = row.querySelector('[data-line="unit_price"]').value.trim().replace(',', '.');
        const qty = row.querySelector('[data-line="quantity"]').value;
        if (!/^\d{1,8}(?:\.\d{1,2})?$/.test(price) || !/^\d{1,5}$/.test(qty)) return null;

        const [whole, fraction = ''] = price.split('.');
        return (BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0'))) * BigInt(qty);
    }

    function money(cents) {
        return `${formatter.format(cents / 100n)}.${String(cents % 100n).padStart(2, '0')}`;
    }

    function updateTotals() {
        let subtotal = 0n;
        let unpriced = 0;
        for (const row of lines.rows) {
            const amount = amountInCents(row);
            if (amount === null) unpriced++;
            else subtotal += amount;
            row.querySelector('[data-line-amount]').textContent = amount === null ? '' : money(amount);
        }

        const code = currency.value.trim().toUpperCase();
        form.querySelector('[data-estimate-subtotal]').textContent = [code, money(subtotal)].filter(Boolean).join(' ');
        form.querySelector('[data-unpriced-count]').textContent = unpriced ? `${unpriced} unpriced` : '';
    }

    function filterLines() {
        const term = search.value.trim().toLowerCase();
        let shown = 0;
        for (const row of lines.rows) {
            const part = row.querySelector('[data-line="part_number"]').value;
            const description = row.querySelector('[data-line="description"]').value;
            const matches = `${part} ${description}`.toLowerCase().includes(term);
            row.hidden = !matches || (unpricedOnly.checked && amountInCents(row) !== null);
            if (!row.hidden) shown++;
        }

        form.querySelector('[data-no-lines]').hidden = shown !== 0;
    }

    function collectValues(root, field) {
        return Object.fromEntries(Array.from(root.querySelectorAll(`[data-${field}]`), input => {
            const key = input.dataset[field];
            let value = input.value.trim();
            if (key === 'unit_price') value = value.replace(',', '.');
            if (key === 'currency') value = value.toUpperCase();
            return [key, value || null];
        }));
    }

    function groupRepairLines() {
        let firstOtherLine = null;
        for (const row of Array.from(lines.rows)) {
            const category = row.querySelector('[data-line="category"]').value.trim().toLowerCase();
            if (category !== 'repair') firstOtherLine ??= row;
            else if (firstOtherLine) lines.insertBefore(row, firstOtherLine);
        }
    }

    function focusInvalid(input) {
        search.value = '';
        unpricedOnly.checked = false;
        filterLines();
        input.focus();
        const label = input.labels?.[0]?.textContent.trim() || input.getAttribute('aria-label');
        notify(label ? `Check the value for ${label}.` : 'Check the highlighted value.');
    }

    function beginRequest() {
        saving = true;
        fields.disabled = true;
        buttons.forEach(button => { button.disabled = true; });
        const finishBusy = window.beginAppBusy?.();
        return () => {
            fields.disabled = false;
            buttons.forEach(button => { button.disabled = false; });
            saving = false;
            finishBusy?.();
        };
    }

    async function save() {
        const payload = {
            revision,
            header: collectValues(form, 'header'),
            sections: collectValues(form, 'section'),
            lines: Array.from(lines.rows, row => collectValues(row, 'line')),
        };

        const end = beginRequest();
        try {
            const response = await fetch(form.dataset.saveUrl, {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-No-Spinner': '1' },
                body: JSON.stringify(payload),
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok || !Number.isInteger(data.revision)) {
                const validationError = Object.values(data.errors || {})[0]?.[0];
                const message = validationError || ([403, 409, 422].includes(response.status) ? data.message : null);
                notify(message || 'Could not save the estimate. Your edits are still here.');
                return false;
            }

            revision = data.revision;
            groupRepairLines();
            dirty = false;
            form.querySelector('[data-fallback-notice]').hidden = true;
            return true;
        } catch {
            notify('Could not save the estimate. Your edits are still here.');
            return false;
        } finally {
            end();
        }
    }

    async function downloadPdf() {
        const end = beginRequest();
        try {
            const response = await fetch(form.dataset.pdfUrl, { headers: { 'Accept': 'application/pdf' } });
            if (!response.ok || !response.headers.get('Content-Type')?.includes('application/pdf')) {
                throw new Error('Expected a PDF response.');
            }

            const url = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');
            link.href = url;
            link.download = response.headers.get('Content-Disposition')?.match(/filename="?([^";]+)"?/i)?.[1] || 'Work-Estimate.pdf';
            link.click();
            setTimeout(() => URL.revokeObjectURL(url), 10000);
        } catch {
            notify('Could not download the estimate PDF. Try again.');
        } finally {
            end();
        }
    }

    async function confirm(options) {
        if (typeof window.confirmDialog !== 'function') {
            notify('Confirmation is unavailable. Please try again.');
            return false;
        }

        if (confirming) return false;
        confirming = true;
        try {
            return await window.confirmDialog(options);
        } catch {
            notify('Confirmation is unavailable. Please try again.');
            return false;
        } finally {
            confirming = false;
        }
    }

    form.addEventListener('input', event => {
        if (event.target === search) filterLines();
        if (!event.target.matches('[data-header], [data-section], [data-line]')) return;

        dirty = true;
        if (event.target === currency || event.target.matches('[data-line="quantity"], [data-line="unit_price"]')) updateTotals();
    });
    unpricedOnly.addEventListener('change', filterLines);

    addLine.addEventListener('click', () => {
        if (lines.rows.length >= Number(form.dataset.maxLines)) {
            notify('The estimate has reached its line limit.');
            return;
        }

        lines.append(form.querySelector('[data-empty-line]').content.cloneNode(true));
        search.value = '';
        unpricedOnly.checked = false;
        dirty = true;
        filterLines();
        updateTotals();
        lines.lastElementChild.querySelector('[data-line="part_number"]').focus();
    });

    lines.addEventListener('click', async event => {
        const button = event.target.closest('[data-remove-line]');
        if (!button || saving) return;

        if (await confirm({ title: 'Remove estimate line', message: 'Remove this line from the draft?', okText: 'Remove', danger: true })) {
            button.closest('tr').remove();
            dirty = true;
            filterLines();
            updateTotals();
            addLine.focus();
        }
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (saving || confirming) return;

        const action = event.submitter?.value || 'save';
        const invalid = Array.from(form.elements).find(input => input.willValidate && !input.validity.valid);
        if (invalid) {
            focusInvalid(invalid);
            return;
        }

        if ((dirty || !revision) && !await save()) return;

        if (action === 'pdf') await downloadPdf();
        else if (action === 'preview') window.location.assign(form.dataset.previewUrl);
        else if (action === 'print') window.location.assign(form.dataset.printUrl);
        else notify('Estimate draft saved.', 'success');
    });

    document.addEventListener('click', async event => {
        if (!dirty || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('a[href]');
        if (!link || link.target && link.target !== '_self' || link.hasAttribute('download')) return;
        const destination = new URL(link.href);
        if (!['http:', 'https:'].includes(destination.protocol) || link.getAttribute('href').startsWith('#')) return;

        event.preventDefault();
        if (saving) return;
        if (await confirm({ title: 'Unsaved estimate', message: 'Leave without saving the estimate?', okText: 'Leave', cancelText: 'Keep editing', danger: true })) {
            window.location.assign(destination.href);
        }
    });

    filterLines();
    updateTotals();
})();
