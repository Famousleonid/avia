(() => {
    const trigger = document.querySelector('[data-std-workflow-preview]');
    const dialog = document.getElementById('tdrStdWorkflowModal');
    if (!trigger || !dialog || !window.bootstrap?.Modal) return;

    const modal = window.bootstrap.Modal.getOrCreateInstance(dialog);
    const content = dialog.querySelector('[data-std-workflow-content]');
    const status = dialog.querySelector('[data-std-workflow-status]');
    const error = dialog.querySelector('[data-std-workflow-error]');
    const retry = dialog.querySelector('[data-std-workflow-retry]');
    const keep = dialog.querySelector('[data-std-workflow-keep]');
    const form = dialog.querySelector('form');
    const apply = form.querySelector('[type="submit"]');
    const dismissButtons = dialog.querySelectorAll('[data-bs-dismiss="modal"]');
    let previewRequest;
    let busy = false;
    let applied = false;

    const requestOptions = (accept) => ({
        headers: { 'Accept': accept, 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        cache: 'no-store',
        spinner: false,
    });

    function showError(message = '') {
        error.textContent = message;
        error.hidden = !message;
    }

    async function loadPreview() {
        const controller = new AbortController();
        previewRequest = controller;
        const url = new URL(trigger.href);
        url.searchParams.set('fragment', '1');
        status.textContent = 'Loading preview…';
        showError();
        content.replaceChildren();
        apply.hidden = true;
        retry.hidden = true;
        try {
            const response = await fetch(url, { ...requestOptions('text/html'), signal: controller.signal });
            if (!response.ok) throw new Error();
            const preview = new DOMParser().parseFromString(await response.text(), 'text/html')
                .querySelector('[data-std-workflow-summary]');
            if (!preview) throw new Error();
            if (controller.signal.aborted) return;
            content.append(preview);
            apply.hidden = preview.dataset.canApply !== '1';
        } catch (failure) {
            if (controller.signal.aborted) return;
            showError('Could not load the STD preview.');
            retry.hidden = false;
        } finally {
            if (previewRequest === controller) {
                status.textContent = '';
                previewRequest = null;
            }
        }
    }

    async function replacePaperGroups() {
        // Let an earlier PRL refresh finish before installing the new workflow's buttons.
        await window.tdrPrlPaperRefreshPromise;
        const response = await fetch(dialog.dataset.papersUrl, requestOptions('application/json'));
        if (!response.ok) throw new Error();
        const data = await response.json();
        const parser = new DOMParser();
        const std = parser.parseFromString(data.std, 'text/html').getElementById('tdr-std-paper-group');
        const prl = parser.parseFromString(data.prl, 'text/html').getElementById('tdr-prl-paper-group');
        const existingStd = document.getElementById('tdr-std-paper-group');
        const existingPrl = document.getElementById('tdr-prl-paper-group');
        if (!std || !prl || !existingStd || !existingPrl) throw new Error();

        const assy = existingPrl.querySelector('#woAssyConfigurationOpen');
        if (assy) prl.querySelector('#woAssyConfigurationOpen')?.replaceWith(assy);
        existingStd.replaceWith(std);
        existingPrl.replaceWith(prl);
    }

    async function finishTransition() {
        busy = true;
        for (const button of [...dismissButtons, apply, retry]) button.disabled = true;
        showError();
        let updated = false;
        try {
            if (!applied) {
                status.textContent = 'Applying STD Review…';
                const options = requestOptions('application/json');
                const response = await fetch(form.action, {
                    ...options,
                    method: 'PATCH',
                    headers: { ...options.headers, 'X-CSRF-TOKEN': form.elements._token.value },
                });
                const result = await response.json().catch(() => null);
                if (!response.ok || result?.applied !== true) {
                    const blocked = result?.errors?.std_workflow_version?.[0];
                    if (blocked || response.status === 403) apply.hidden = true;
                    throw new Error(blocked
                        || (response.status === 403 ? 'STD Review is no longer available for this work order.' : 'Could not apply STD Review.'));
                }
                applied = true;
                apply.hidden = true;
                keep.textContent = 'Close';
                content.replaceChildren();
            }
            status.textContent = 'Updating form buttons…';
            await replacePaperGroups();
            updated = true;
        } catch (failure) {
            showError(applied ? 'STD Review was saved. Refresh the form buttons to continue.' : failure.message);
            retry.hidden = !applied;
            retry.textContent = 'Refresh form buttons';
        } finally {
            busy = false;
            status.textContent = '';
            for (const button of [...dismissButtons, apply, retry]) button.disabled = false;
        }
        if (updated) {
            modal.hide();
            window.tdrShowNotify?.('STD Review applied to this work order.', 'success');
        }
    }

    trigger.addEventListener('click', (event) => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        event.stopPropagation();
        modal.show(trigger);
        if (!applied) loadPreview();
    });
    retry.addEventListener('click', () => applied ? finishTransition() : loadPreview());
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        if (!busy && !apply.hidden) finishTransition();
    });
    dialog.addEventListener('hide.bs.modal', (event) => {
        if (busy) event.preventDefault();
    });
    dialog.addEventListener('hidden.bs.modal', () => {
        previewRequest?.abort();
        previewRequest = null;
        const nextFocus = trigger.isConnected ? trigger : document.querySelector('#tdr-std-paper-group a');
        nextFocus?.focus();
    });
})();
