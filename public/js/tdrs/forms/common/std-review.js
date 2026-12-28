(() => {
    const editor = document.getElementById('std-review-editor');
    if (!editor) return;
    const open = document.getElementById('std-review-open');
    const search = document.getElementById('std-review-search');
    const save = document.getElementById('std-review-save');
    const status = document.getElementById('std-review-status');
    const error = document.getElementById('std-review-error');
    const excludedToggle = document.querySelector('[data-std-toggle-excluded]');
    let parts = [];
    let writing = false;

    function showError(message = '') {
        error.hidden = !message;
        error.textContent = message;
    }

    async function request(url, data) {
        const headers = { Accept: 'application/json' };
        const options = { headers };
        if (data) {
            options.method = 'PATCH';
            options.body = JSON.stringify(data);
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-TOKEN'] = editor.dataset.csrf;
        }
        const response = await fetch(url, options);
        const result = await response.json();
        if (!response.ok) throw new Error(Object.values(result.errors || {}).flat()[0] || result.message || 'Unable to update the STD list.');
        return result;
    }

    function choosePart() {
        const part = parts.find((candidate) => String(candidate.id) === save.elements.component.value);
        if (!part) return;
        save.elements.qty.value = part.qty;
        save.elements.qty.max = part.max_qty;
        save.elements.process.replaceChildren(new Option('Select process', ''), ...part.processes.map((process) => new Option(process.label, process.value)));
        save.elements.process.value = part.selected_process || (part.processes.length === 1 ? part.processes[0].value : '');
        status.textContent = part.processes.length ? `Available qty: ${part.max_qty}` : 'No specification is configured for this process in the part CMM.';
    }

    async function update(component, data, control) {
        if (writing || excludedToggle?.disabled) return;
        writing = true;
        const restoreFocus = document.activeElement === control;
        control.disabled = true;
        if (excludedToggle) excludedToggle.disabled = true;
        showError();
        try {
            await request(editor.dataset.updateUrl.replace('__part__', component), data);
        } catch (failure) {
            showError(failure.message);
            control.disabled = false;
            if (excludedToggle) excludedToggle.disabled = false;
            writing = false;
            return;
        }
        if (typeof BroadcastChannel === 'function') {
            const channel = new BroadcastChannel(`avia.std-papers.${editor.dataset.workorderId}`);
            channel.postMessage('saved');
            channel.close();
        }
        if (data.action === 'crossout' && typeof window.refreshStdSheetRows === 'function') {
            try {
                await window.refreshStdSheetRows();
                if (restoreFocus) {
                    const field = CSS.escape(control.dataset.stdReviewField);
                    const selector = `.std-review-crossout[data-component="${CSS.escape(component)}"][data-std-review-field="${field}"]`;
                    (document.querySelector(selector) ?? excludedToggle)?.focus();
                }
                return;
            } catch {
                // The change is saved. Recover the rendered sheet without retrying the write.
            } finally {
                if (excludedToggle) excludedToggle.disabled = false;
                writing = false;
            }
        }
        window.location.reload();
    }

    open.addEventListener('click', () => {
        editor.hidden = !editor.hidden;
        open.setAttribute('aria-expanded', String(!editor.hidden));
        if (!editor.hidden) search.elements.ipl.focus();
    });
    search.addEventListener('submit', async (event) => {
        event.preventDefault();
        showError();
        status.textContent = '';
        save.hidden = true;
        const query = new URL(editor.dataset.searchUrl, location.origin);
        query.searchParams.set('ipl', search.elements.ipl.value.trim());
        event.submitter.disabled = true;
        try {
            parts = (await request(query)).parts;
            save.elements.component.replaceChildren(...parts.map((part) => new Option(
                `${part.ipl} · ${part.part_number} · ${part.description} · ${part.cmm}`, part.id,
            )));
            save.hidden = parts.length === 0;
            if (save.hidden) status.textContent = 'No available part matches this IPL.';
            else choosePart();
        } catch (failure) {
            showError(failure.message);
        } finally {
            event.submitter.disabled = false;
        }
    });
    save.elements.component.addEventListener('change', choosePart);
    save.addEventListener('submit', (event) => {
        event.preventDefault();
        update(save.elements.component.value, {
            action: 'quantity', qty: Number(save.elements.qty.value), process: save.elements.process.value,
        }, event.submitter);
    });
    document.addEventListener('click', (event) => {
        const button = event.target.closest('.std-review-crossout');
        if (button) update(button.dataset.component, {
            action: 'crossout', crossed_out: button.getAttribute('aria-pressed') !== 'true',
        }, button);
    });
})();
