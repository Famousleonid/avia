(() => {
    // Part Processes inserts its dialog dynamically. Both entry points use the same field.
    let openField = null;
    let pending = null;

    function closeList() {
        if (!openField) return;
        pending?.abort();
        openField.querySelector('[data-reason-menu]').hidden = true;
        openField.querySelector('[data-reason-toggle]').setAttribute('aria-expanded', 'false');
        openField = null;
    }

    function choose(field, reason) {
        const input = field.querySelector('textarea');
        const current = input.value.trimEnd();
        // Preserve a prefilled EC decision or a technician's own notes.
        const base = input.closest('[data-scrap-dialog]') ? ''
            : current === input.dataset.lastChoice ? input.dataset.beforeChoice : current;
        const next = base && base !== reason ? base + ' — ' + reason : reason;
        if (next.length > input.maxLength) {
            field.querySelector('[data-reason-list]').textContent = 'Shorten the reason first. Maximum 1,000 characters.';
            return;
        }
        closeList();
        input.dataset.beforeChoice = base;
        input.dataset.lastChoice = next;
        input.value = next;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.focus();
        input.setSelectionRange(next.length, next.length);
    }

    async function openList(field) {
        openField = field;
        const menu = field.querySelector('[data-reason-menu]');
        const list = field.querySelector('[data-reason-list]');
        const edit = field.querySelector('[data-reason-edit]');
        field.querySelector('[data-reason-toggle]').setAttribute('aria-expanded', 'true');
        menu.hidden = false;
        list.textContent = 'Loading…';
        if (edit) edit.disabled = true;
        pending = new AbortController();
        const { signal } = pending;
        try {
            const response = await fetch(field.dataset.scrapReasons, {
                headers: { Accept: 'application/json' }, cache: 'no-store', signal,
            });
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (signal.aborted) return;
            list.textContent = data.options.length ? '' : 'No saved reasons. Type a reason above.';
            for (const reason of data.options) {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'list-group-item list-group-item-action py-1 px-2 text-break';
                button.textContent = reason;
                button.onclick = () => choose(field, reason);
                list.append(button);
            }
            if (edit) {
                edit.disabled = false;
                edit.onclick = () => editList(field, data);
            }
            menu.scrollIntoView({ block: 'nearest' });
        } catch {
            if (!signal.aborted) list.textContent = 'Unable to load the list. You can still type a reason.';
        }
    }

    function editList(field, data) {
        closeList();
        const editor = field.querySelector('[data-reason-editor]').content.firstElementChild.cloneNode(true);
        const rows = editor.querySelector('[data-reason-rows]');
        const controls = editor.querySelector('fieldset');
        const error = editor.querySelector('[role=alert]');
        const reload = editor.querySelector('[data-reload]');
        const add = editor.querySelector('[data-add]');
        const save = editor.querySelector('[data-save]');
        const toggle = field.querySelector('[data-reason-toggle]');

        function refresh() {
            add.disabled = rows.childElementCount >= 50;
            for (const row of rows.children) {
                row.querySelector('[data-move="-1"]').disabled = !row.previousElementSibling;
                row.querySelector('[data-move="1"]').disabled = !row.nextElementSibling;
            }
        }

        function appendRow(value) {
            const row = editor.querySelector('[data-reason-row]').content.firstElementChild.cloneNode(true);
            const input = row.querySelector('input');
            input.value = value;
            row.querySelector('[data-remove]').onclick = () => {
                row.remove();
                refresh();
            };
            for (const button of row.querySelectorAll('[data-move]')) {
                button.onclick = () => {
                    if (button.dataset.move === '-1') row.previousElementSibling.before(row);
                    else row.nextElementSibling.after(row);
                    refresh();
                    input.focus();
                };
            }
            rows.append(row);
            return input;
        }

        function render() {
            rows.replaceChildren();
            data.options.forEach(appendRow);
            refresh();
            error.textContent = '';
            reload.hidden = true;
            save.disabled = false;
        }

        add.onclick = () => {
            appendRow('').focus();
            refresh();
        };
        editor.querySelector('[data-close]').onclick = () => editor.close();
        editor.oncancel = event => { if (controls.disabled) event.preventDefault(); };
        editor.onclose = () => {
            editor.remove();
            toggle.focus();
        };
        save.onclick = async () => {
            const inputs = Array.from(rows.querySelectorAll('input'));
            if (inputs.some(input => !input.reportValidity())) return;
            controls.disabled = true;
            error.textContent = '';
            try {
                const response = await fetch(field.dataset.scrapReasons, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json', Accept: 'application/json',
                        'X-CSRF-TOKEN': field.closest('form').elements._token.value,
                    },
                    body: JSON.stringify({ revision: data.revision, options: inputs.map(input => input.value.trim()) }),
                });
                const result = await response.json();
                if (response.status === 409) {
                    save.disabled = true;
                    reload.hidden = false;
                    reload.onclick = () => { data = result.current; render(); };
                }
                if (!response.ok) {
                    error.textContent = Object.values(result.errors || {}).flat()[0] || result.message;
                    return;
                }
                editor.close();
                openList(field);
            } catch {
                error.textContent = 'Unable to save the reasons. Please try again.';
            } finally {
                controls.disabled = false;
            }
        };
        render();
        field.closest('dialog').append(editor);
        editor.showModal();
    }

    document.addEventListener('reset', event => {
        const input = event.target.querySelector('[data-scrap-reasons] textarea');
        if (!input) return;
        delete input.dataset.lastChoice;
        delete input.dataset.beforeChoice;
    });
    document.addEventListener('click', event => {
        const toggle = event.target.closest('[data-reason-toggle]');
        if (!toggle && event.target.closest('[data-reason-menu]')) return;
        const previous = openField;
        closeList();
        if (toggle && !previous?.contains(toggle)) openList(toggle.closest('[data-scrap-reasons]'));
    }, true);
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || !openField) return;
        event.preventDefault();
        event.stopPropagation();
        openField.querySelector('[data-reason-toggle]').focus();
        closeList();
    }, true);
    document.addEventListener('close', event => {
        if (openField && event.target.contains(openField)) closeList();
    }, true);
})();
