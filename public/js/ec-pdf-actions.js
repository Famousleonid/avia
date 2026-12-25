(() => {
    const dialog = document.querySelector('[data-ec-rename-dialog]');
    const input = dialog.querySelector('input');
    dialog.querySelector('[data-cancel]').addEventListener('click', () => dialog.close('cancel'));

    function rename(name) {
        return new Promise(resolve => {
            dialog.returnValue = '';
            input.value = name;
            dialog.addEventListener('close', () => resolve(dialog.returnValue === 'rename' ? input.value.trim() : null), { once: true });
            dialog.showModal();
            input.setSelectionRange(0, name.replace(/\.pdf$/i, '').length);
        });
    }

    function show(menu, folder, x, y, linked = false) {
        const remove = menu.querySelector('[data-action="delete"]');
        remove.dataset.linked = linked ? '1' : '0';
        remove.textContent = linked ? 'Detach PDF' : 'Delete PDF';
        for (const option of menu.querySelectorAll('[data-folder]')) {
            option.hidden = option.dataset.folder === folder;
        }
        menu.hidden = false;
        menu.style.left = Math.max(4, Math.min(x, window.innerWidth - menu.offsetWidth - 4)) + 'px';
        menu.style.top = Math.max(4, Math.min(y, window.innerHeight - menu.offsetHeight - 4)) + 'px';
        menu.querySelector('button').focus({ preventScroll: true });
    }

    async function perform(button, { name, link, url, token, version, target }) {
        const { action, folder } = button.dataset;
        const linked = button.dataset.linked === '1';
        const body = version == null ? {} : { version: Number(version) };
        switch (action) {
            case 'open':
                link.click();
                return;
            case 'download':
                window.location.assign(link.dataset.ecCardPdf);
                return;
            case 'rename':
                body.name = await rename(name);
                if (!body.name || body.name === name) return;
                break;
            case 'move':
                body.direction = folder;
                break;
            case 'delete':
                if (!window.confirmDialog) throw new Error('The confirmation dialog could not be opened.');
                if (!await window.confirmDialog({
                    title: linked ? 'Detach PDF?' : 'Delete PDF?',
                    message: linked ? 'Detach ' + name + ' from ' + target + '? The source PDF will be kept.'
                        : 'Delete ' + name + ' from ' + target + '? The original WO document, if any, will be kept.',
                    highlightText: name, okText: linked ? 'Detach PDF' : 'Delete PDF', danger: true,
                })) return;
                break;
            default:
                return;
        }

        const response = await fetch(url, {
            method: action === 'delete' ? 'DELETE' : 'PATCH',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
            body: JSON.stringify(body),
        });
        const result = await response.json().catch(() => null);
        if (!response.ok || !result || (version != null && !result.version)) {
            throw new Error(Object.values(result?.errors || {})[0]?.[0] || result?.message || 'Could not update the PDF. Refresh and try again.');
        }
        return { result, action, notice: { delete: linked ? 'PDF detached.' : 'PDF deleted.', rename: 'PDF renamed.', move: 'PDF moved.' }[action] };
    }

    window.EcPdfActions = { show, perform };
})();
