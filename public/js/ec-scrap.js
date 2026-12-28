(() => {
    const dialog = document.querySelector('[data-ec-scrap-dialog]');
    if (!dialog) return;
    const form = dialog.querySelector('form');
    const fields = form.elements;
    const confirm = form.querySelector('[type="submit"]');
    const cancel = form.querySelector('[data-cancel]');
    const error = form.querySelector('[role="alert"]');
    const options = form.querySelector('fieldset');
    const outcome = form.querySelector('[data-outcome]');
    const opener = document.querySelector('[data-ec-scrap-open]');
    const worksheet = () => document.querySelector('[data-ec-register-url]')?.ecWorksheet;
    let saving = false;

    window.addEventListener('message', event => {
        if (event.origin === location.origin && event.source === document.querySelector('[data-ec-card-window-frame]')?.contentWindow
            && event.data?.type === 'ec-scrapped') worksheet()?.markScrapped(event.data.entries);
    });
    function showEffect() {
        const reuse = window.updateScrapAssembly(form);
        form.querySelector('[data-effect]').hidden = reuse;
        form.querySelector('[data-effect]').textContent = form.querySelector('[value="order_new"]').disabled
            ? 'No orderable ASSY is configured for this NP part.'
            : fields.decision.value === 'order_new'
            ? 'Stop the repair and add the replacement to Parts List.'
            : fields.decision.value === 'scrap_only' ? 'Stop the repair without ordering a replacement.' : 'Select an option.';
    }
    form.addEventListener('change', showEffect);
    function renderWork(work) {
        const container = form.querySelector('[data-ec-work]');
        container.replaceChildren();
        for (const [field, groups] of Object.entries(work || {})) {
            for (const [group, members] of Object.entries(groups)) {
                const box = document.createElement('details');
                box.className = 'border rounded-3';
                box.open = true;
                const summary = document.createElement('summary');
                const heading = field === 'performed' ? 'Machining' : 'Traveler #' + group;
                const counter = document.createElement('span');
                counter.className = 'ms-auto';
                summary.append(heading, counter);
                box.append(summary);
                const count = () => {
                    counter.textContent = 'Performed (' + box.querySelectorAll('input:checked').length + '/' + Object.keys(members).length + ')';
                };
                for (const [id, item] of Object.entries(members)) {
                    const label = document.createElement('label');
                    label.className = 'd-flex gap-2 align-items-start';
                    const off = document.createElement('input');
                    off.type = 'hidden';
                    off.name = field + '[' + group + '][' + id + ']';
                    off.value = '0';
                    const flag = document.createElement('input');
                    flag.type = 'checkbox';
                    flag.name = off.name;
                    flag.value = '1';
                    flag.checked = !!item.finished;
                    flag.className = 'form-check-input flex-shrink-0';
                    flag.addEventListener('change', count);
                    label.append(off, flag, document.createTextNode(item.name));
                    box.append(label);
                }
                count();
                container.append(box);
            }
        }
    }
    window.openEcScrap = prompt => {
        if (dialog.open) return;
        form.reset();
        error.hidden = true;
        cancel.textContent = prompt.blocked ? 'Close' : 'Cancel';
        confirm.hidden = options.hidden = Boolean(prompt.blocked);
        form.querySelector('[data-reference]').textContent = prompt.reference || '';
        form.querySelector('[data-part]').textContent = prompt.part || '';
        outcome.textContent = prompt.blocked || (prompt.reason + ' saved. ' + (prompt.source === 'oem'
            ? 'Scrap required. Closing this dialog keeps the repair locked.'
            : 'Cancel keeps this decision without scrapping the part.'));
        renderWork(prompt.work);
        if (!prompt.blocked) {
            form.action = prompt.url;
            fields.revision_id.value = prompt.revision_id ?? '';
            fields.token.value = prompt.token;
            fields.scrap_reason.value = prompt.reason;
            const assemblies = prompt.assemblies || [];
            fields.assembly_id.replaceChildren();
            if (assemblies.length > 1) fields.assembly_id.add(new Option('Select assembly', ''));
            for (const item of assemblies) {
                const option = new Option(item.label, item.id);
                option.dataset.existing = item.existing ? '1' : '0';
                option.dataset.order = item.reuse?.id ?? 0;
                option.dataset.archived = item.reuse?.archived ? '1' : '0';
                option.dataset.partial = item.partial ? '1' : '0';
                fields.assembly_id.add(option);
            }
            fields.decision.value = !prompt.allowOrder ? 'scrap_only' : 'order_new';
            form.querySelector('[value="order_new"]').disabled = !prompt.allowOrder;
            form.querySelector('[data-technician]').textContent = prompt.technician
                ? 'Notify ' + prompt.technician + ' in AVIA.' : 'No technician assigned. No notification will be sent.';
            showEffect();
        }
        dialog.showModal();
        form.querySelector('.ec-scrap-body').scrollTop = 0;
    };
    dialog.addEventListener('cancel', event => { if (saving) event.preventDefault(); });
    cancel.addEventListener('click', () => dialog.close());
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (saving || options.hidden) return;
        saving = confirm.disabled = cancel.disabled = true;
        error.hidden = true;
        try {
            const response = await fetch(form.action, {
                method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' },
            });
            const result = await response.json();
            if (!response.ok) throw new Error(Object.values(result.errors || {}).flat()[0] || result.message || 'Unable to confirm scrap.');
            options.hidden = confirm.hidden = true;
            cancel.textContent = 'Close';
            outcome.textContent = (result.order_reused ? 'Part scrapped. Existing order #' + result.replacement_id + ' linked. Quantity unchanged.'
                : result.replacement_id ? 'Part scrapped. Replacement added to Parts List.' : 'Part scrapped. No replacement requested.')
                + (result.notified ? ' Technician notified.' : ' No technician assigned.');
            worksheet()?.markScrapped(result.entries);
            if (opener) {
                if (parent !== window) parent.postMessage({ type: 'ec-scrapped', entries: result.entries }, location.origin);
                location.reload();
            }
            cancel.focus();
        } catch (failure) {
            error.textContent = failure.message;
            error.hidden = false;
        } finally {
            saving = confirm.disabled = cancel.disabled = false;
        }
    });
})();
