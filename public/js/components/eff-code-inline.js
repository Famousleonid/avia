(() => {
    'use strict';
    if (window.componentEffCodeInlineReady) return;
    window.componentEffCodeInlineReady = true;
    const selector = '.component-eff-code[data-eff-url]';
    const notify = (message, type) => {
        // Notification HTML must never interpret a server-supplied value as markup.
        const safe = document.createElement('span');
        safe.textContent = message;
        window.showNotification?.(safe.innerHTML, type);
    };

    function edit(cell) {
        if (cell.dataset.editing) return;
        cell.dataset.editing = '1';
        cell.removeAttribute('role');
        const original = cell.dataset.effCode || '';
        const editor = document.createElement('div');
        editor.className = 'd-flex flex-column gap-1';
        editor.style.minWidth = '0';
        const input = document.createElement('select');
        input.className = 'form-select form-select-sm ps-1 pe-3';
        input.style.width = '100%';
        input.style.minWidth = '0';
        input.append(new Option('—', ''), new Option('L', 'L'), new Option('R', 'R'));
        if (original && !['L', 'R'].includes(original)) {
            const legacy = new Option(original, original);
            legacy.disabled = true;
            input.append(legacy);
        }
        input.value = original;
        input.setAttribute('aria-label', 'EFF Code');
        input.title = 'L: Left. R: Right. Empty: both sides.';
        const actions = document.createElement('div');
        actions.className = 'd-flex justify-content-center gap-1';
        const button = (text, label, classes) => {
            const element = document.createElement('button');
            element.type = 'button';
            element.className = `btn btn-sm py-0 px-1 ${classes}`;
            element.textContent = text;
            element.title = label;
            element.setAttribute('aria-label', label);
            actions.append(element);
            return element;
        };
        const save = button('✓', 'Save EFF Code', 'btn-outline-success');
        const cancel = button('×', 'Cancel EFF Code edit', 'btn-outline-secondary');
        editor.append(input, actions);
        cell.replaceChildren(editor);
        let pending = false;
        function close(value) {
            cell.dataset.effCode = value || '';
            cell.textContent = value || '-';
            delete cell.dataset.editing;
            cell.setAttribute('role', 'button');
            cell.removeAttribute('aria-busy');
            cell.focus({preventScroll: true});
        }
        async function submit() {
            if (pending) return;
            const value = input.value.trim();
            if (value === original.trim()) return close(original);
            pending = true;
            input.disabled = save.disabled = cancel.disabled = true;
            cell.setAttribute('aria-busy', 'true');
            try {
                const response = await fetch(cell.dataset.effUrl, {
                    method: 'PATCH',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify({eff_code: value, previous_eff_code: original}),
                });
                const result = await response.json().catch(() => null);
                if (!result) throw new Error('Could not save EFF Code. Check your connection and sign-in, then try again.');
                if (!response.ok || !result.success) {
                    if (response.status === 409 && Object.hasOwn(result, 'eff_code')) {
                        close(result.eff_code);
                    }
                    throw new Error(Object.values(result.errors || {}).flat()[0] || result.message || 'Could not save EFF Code.');
                }
                close(result.eff_code);
                notify('EFF Code saved.', 'success');
            } catch (error) {
                notify(error.message || 'Could not save EFF Code.', 'error');
                if (cell.contains(input)) {
                    input.disabled = save.disabled = cancel.disabled = false;
                    input.focus({preventScroll: true});
                }
            } finally {
                pending = false;
                cell.removeAttribute('aria-busy');
            }
        }
        save.addEventListener('click', submit);
        cancel.addEventListener('click', () => { if (!pending) close(original); });
        editor.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                if (!pending) close(original);
            } else if (event.key === 'Enter' && event.target === input && !event.isComposing) {
                event.preventDefault();
                event.stopPropagation();
                submit();
            }
        });
        input.focus({preventScroll: true});
    }
    document.addEventListener('dblclick', event => {
        const cell = event.target.closest(selector);
        if (cell && !cell.dataset.editing) edit(cell);
    });
    document.addEventListener('keydown', event => {
        if (event.target.matches(selector) && !event.target.dataset.editing && ['Enter', 'F2'].includes(event.key)) {
            event.preventDefault();
            edit(event.target);
        }
    });
})();
