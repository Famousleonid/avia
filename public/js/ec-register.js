(() => {
    async function attachPdf(url, token, file, direction, workorderId, approval) {
        const data = new FormData();
        data.append('_token', token);
        data.append('direction', direction);
        data.append('pdf', file);
        if (workorderId) data.append('workorder_id', workorderId);
        if (approval) {
            data.append('approval_number', approval.number);
            data.append('version', approval.version);
        }

        const response = await fetch(url, { method: 'POST', body: data, headers: { Accept: 'application/json' } });
        const result = await response.json().catch(() => null);
        if (!response.ok || !result?.id) throw new Error(Object.values(result?.errors || {})[0]?.[0] || result?.message || 'Upload failed.');
        return result;
    }

    function bindWorksheetUploads(register) {
        const status = register.querySelector('[data-ec-sheet-status]');
        const token = document.querySelector('meta[name="csrf-token"]').content;
        const dialog = register.querySelector('[data-ec-pdf-dialog]');
        bindPdfDialogDrag(dialog);
        const dropArea = dialog.querySelector('[data-ec-pdf-drop]');
        const input = dialog.querySelector('[data-ec-pdf-input]');
        const browse = dialog.querySelector('[data-ec-pdf-browse]');
        const close = dialog.querySelector('[data-ec-pdf-close]');
        const fileSelection = dialog.querySelector('[data-ec-pdf-selection]');
        const dialogError = dialog.querySelector('[data-ec-pdf-error]');
        const categoryHelp = dialog.querySelector('#ec-pdf-category-help');
        const approvalInput = dialog.querySelector('[data-ec-pdf-approval]');
        const fileName = dialog.querySelector('[data-ec-pdf-file-name]');
        const categories = Array.from(dialog.querySelectorAll('[data-ec-pdf-direction]'));
        const containsFiles = event => Array.from(event.dataTransfer?.types || []).includes('Files');
        const linkedWorkorder = cell => cell?.dataset.ecUploadUrl && !cell.classList.contains('ec-cell-editing')
            && cell.dataset.ecValue === cell.dataset.ecSavedValue;
        let attachmentCell;
        let stagedFiles = [];
        let highlighted;
        let pending = false;
        let savedApproval;
        let rowVersion;

        function highlight(cell) {
            if (highlighted === cell) return;
            highlighted?.classList.remove('ec-wo-drop-active');
            highlighted = cell;
            highlighted?.classList.add('ec-wo-drop-active');
        }

        register.addEventListener('dragover', event => {
            if (!containsFiles(event)) return;
            event.preventDefault();
            event.dataTransfer.dropEffect = 'copy';
            const target = dialog.open ? event.target.closest('[data-ec-pdf-drop]') : event.target.closest('[data-ec-upload-url]');
            highlight(pending ? null : target);
        });
        register.addEventListener('dragleave', event => {
            if (highlighted && !highlighted.contains(event.relatedTarget)) highlight(null);
        });
        register.addEventListener('drop', event => {
            if (!containsFiles(event) && !event.dataTransfer?.files.length) return;
            event.preventDefault();
            highlight(null);
            if (dialog.open && !dropArea.contains(event.target)) return;
            const cell = dialog.open ? attachmentCell : event.target.closest('[data-ec-upload-url]');
            stageFiles(cell, Array.from(event.dataTransfer.files));
        });
        close.addEventListener('click', () => dialog.close());
        browse.addEventListener('click', () => input.click());
        dialog.addEventListener('cancel', event => { if (pending) event.preventDefault(); });
        dialog.addEventListener('close', () => highlight(null));
        approvalInput.addEventListener('input', () => {
            approvalInput.removeAttribute('aria-invalid');
            dialogError.hidden = true;
            showFileName();
        });
        input.addEventListener('change', () => {
            const files = Array.from(input.files);
            input.value = '';
            if (files.length) stageFiles(attachmentCell, files);
        });
        for (const category of categories) {
            category.addEventListener('click', () => uploadFiles(category.dataset.ecPdfDirection));
        }
        bindRowMenu(register, row => {
            const cell = row.querySelector('[data-ec-upload-url]');
            return Boolean(!pending && linkedWorkorder(cell));
        }, row => openAttachments(row.querySelector('[data-ec-upload-url]')));

        function openAttachments(cell) {
            attachmentCell = cell;
            const row = cell.parentElement;
            rowVersion = row.dataset.ecVersion;
            savedApproval = concessionNumber(row.querySelector('[data-ec-field="approval_number"]').dataset.ecValue);
            approvalInput.value = savedApproval;
            approvalInput.removeAttribute('aria-invalid');
            dialog.querySelector('[data-ec-pdf-workorder]').textContent = `W ${cell.dataset.ecUploadNumber}`;
            dialog.removeAttribute('data-ec-pdf-positioned');
            dialog.style.removeProperty('left');
            dialog.style.removeProperty('top');
            dialogError.hidden = true;
            selectFiles([]);
            dialog.showModal();
        }

        function selectFiles(files) {
            stagedFiles = files;
            dialog.toggleAttribute('data-ec-pdf-ready', files.length > 0);
            fileSelection.hidden = !files.length;
            fileSelection.textContent = files.length === 1 ? files[0].name : `${files.length} PDFs selected`;
            syncControls();
            showFileName();
        }

        function concessionNumber(value) {
            const number = value.trim();
            return /^(submitted|sent|(?:denied|declined)(?: by (?:customer|oem))?|rejected|not required)$/i.test(number.replace(/\s+/g, ' ')) ? '' : number;
        }

        function showFileName() {
            const number = concessionNumber(approvalInput.value).replace(/^EC\s+/i, '');
            fileName.hidden = !number;
            fileName.textContent = `Received document name: EC ${number}`;
        }

        function syncControls() {
            close.disabled = browse.disabled = pending;
            approvalInput.readOnly = pending || Boolean(savedApproval);
            categoryHelp.textContent = pending ? 'Uploading PDFs…' : stagedFiles.length
                ? 'Choose Send or Received to upload.' : 'Add a PDF, then choose a category to upload it.';
            for (const category of categories) category.disabled = pending || !stagedFiles.length;
        }

        function uploadError(message, level = 'error') {
            if (dialog.open) {
                dialogError.textContent = message;
                dialogError.hidden = false;
            } else {
                window.showNotification?.(message, level);
            }
        }

        function stageFiles(cell, files) {
            if (pending) return;
            if (!linkedWorkorder(cell)) {
                uploadError('Drop the PDF on a saved WO No. linked to a Work Order.', 'warning');
                return;
            }
            if (!files.length || files.some(file => file.type !== 'application/pdf' && !/\.pdf$/i.test(file.name))) {
                uploadError('Drop PDF attachments only.');
                return;
            }
            if (!dialog.open) openAttachments(cell);
            selectFiles(files);
            dialogError.hidden = true;
        }

        async function uploadFiles(direction) {
            if (pending || !dialog.open || !stagedFiles.length) return;
            const cell = attachmentCell;
            if (!linkedWorkorder(cell)) {
                uploadError('A saved Work Order is required to attach a PDF.', 'warning');
                return;
            }
            const number = direction === 'received' ? concessionNumber(approvalInput.value) : '';
            if (direction === 'received' && !number) {
                approvalInput.setAttribute('aria-invalid', 'true');
                uploadError('Enter the concession number in Approval No., then choose Received.');
                approvalInput.focus();
                return;
            }
            const files = stagedFiles;
            const { ecUploadUrl, ecUploadWo, ecUploadNumber } = cell.dataset;
            const entry = cell.parentElement.dataset.ecEntry;
            const workorder = `W ${ecUploadNumber}`;
            const uploaded = [];
            let correspondence;
            let approval;
            pending = true;
            dialogError.hidden = true;
            syncControls();
            try {
                for (const file of files) {
                    categoryHelp.textContent = status.textContent = `Uploading ${uploaded.length + 1} of ${files.length} PDFs…`;
                    const result = await attachPdf(ecUploadUrl, token, file, direction, ecUploadWo,
                        number ? { number, version: rowVersion } : null);
                    correspondence = result.correspondence;
                    uploaded.push(result);
                    if (result.approval) {
                        approval = result.approval;
                        rowVersion = approval.version;
                        savedApproval = approvalInput.value = approval.number;
                    }
                }
                status.textContent = `${uploaded.length} PDF${uploaded.length === 1 ? '' : 's'} attached to ${workorder} · EC`;
                dialog.close();
                window.showNotification?.(status.textContent, 'success');
            } catch (error) {
                status.textContent = uploaded.length ? `${uploaded.length} of ${files.length} PDFs attached. ${error.message}` : error.message;
                selectFiles(files.slice(uploaded.length));
                uploadError(status.textContent);
            } finally {
                pending = false;
                syncControls();
                register.ecWorksheet.updateDocuments(entry, uploaded, correspondence, approval);
            }
        }
    }

    function bindPdfDialogDrag(dialog) {
        const heading = dialog.querySelector('.ec-pdf-dialog-heading');
        let drag;

        function place(left, top) {
            const { width, height } = dialog.getBoundingClientRect();
            dialog.setAttribute('data-ec-pdf-positioned', '');
            dialog.style.left = `${Math.max(0, Math.min(left, window.innerWidth - width))}px`;
            dialog.style.top = `${Math.max(0, Math.min(top, window.innerHeight - height))}px`;
        }

        heading.addEventListener('pointerdown', event => {
            if (!event.isPrimary || event.button !== 0 || event.target.closest('button')) return;
            const { left, top } = dialog.getBoundingClientRect();
            drag = { id: event.pointerId, x: event.clientX - left, y: event.clientY - top };
            heading.setPointerCapture(event.pointerId);
            event.preventDefault();
        });
        heading.addEventListener('pointermove', event => {
            if (drag?.id === event.pointerId) place(event.clientX - drag.x, event.clientY - drag.y);
        });
        heading.addEventListener('lostpointercapture', () => { drag = null; });
        dialog.addEventListener('close', () => { drag = null; });

        function keepInView() {
            if (!dialog.open || !dialog.hasAttribute('data-ec-pdf-positioned')) return;
            const { left, top } = dialog.getBoundingClientRect();
            place(left, top);
        }
        new ResizeObserver(keepInView).observe(dialog);
        window.addEventListener('resize', keepInView);
    }

    function bindRowMenu(register, canAttach, openAttachments) {
        const table = register.querySelector('.ec-table-scroll');
        const menu = register.querySelector('[data-ec-row-menu]');
        const openForm = menu.querySelector('[data-ec-row-action="open"]');
        const addFile = menu.querySelector('[data-ec-row-action="file"]');
        let cell;
        let openTop;
        let openLeft;

        function closeMenu(restoreFocus = false) {
            if (menu.hidden) return;
            menu.hidden = true;
            if (restoreFocus && cell?.isConnected) cell.focus({ preventScroll: true });
            cell = null;
        }

        function openMenu(target, x, y) {
            const row = target?.closest('[data-ec-entry]');
            if (!row) return;
            cell = target;
            openTop = table.scrollTop;
            openLeft = table.scrollLeft;
            addFile.disabled = !canAttach(row);
            addFile.title = addFile.disabled ? 'Link a Work Order in WO No. and save the row to attach a PDF.' : '';
            menu.hidden = false;
            menu.style.left = `${Math.max(4, Math.min(x, window.innerWidth - menu.offsetWidth - 4))}px`;
            menu.style.top = `${Math.max(4, Math.min(y, window.innerHeight - menu.offsetHeight - 4))}px`;
            openForm.focus({ preventScroll: true });
        }

        table.addEventListener('contextmenu', event => {
            if (event.target.closest('input, textarea, select, [contenteditable]')) return;
            const target = event.target.closest('[data-ec-field]');
            if (!target?.closest('[data-ec-entry]')) return;
            event.preventDefault();
            openMenu(target, event.clientX, event.clientY);
        });
        table.addEventListener('keydown', event => {
            if (event.key !== 'ContextMenu' && !(event.shiftKey && event.key === 'F10')) return;
            if (!event.target.matches('[data-ec-entry] [data-ec-field]')) return;
            event.preventDefault();
            const { left, bottom } = event.target.getBoundingClientRect();
            openMenu(event.target, left, bottom);
        });
        menu.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                closeMenu(true);
            } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                const items = Array.from(menu.querySelectorAll('[role="menuitem"]:not(:disabled)'));
                const index = items.indexOf(document.activeElement) + (event.key === 'ArrowDown' ? 1 : -1);
                items[(index + items.length) % items.length].focus();
            } else if (event.key === 'Tab') {
                closeMenu(true);
            }
        });
        menu.addEventListener('click', async event => {
            const action = event.target.closest('[data-ec-row-action]')?.dataset.ecRowAction;
            if (!action || !cell) return;
            const rowId = CSS.escape(cell.parentElement.dataset.ecEntry);
            const field = CSS.escape(cell.dataset.ecField);
            const target = cell.isConnected ? cell : table.querySelector(`[data-ec-entry="${rowId}"] [data-ec-field="${field}"]`);
            if (!target) {
                closeMenu();
                return;
            }
            const row = target.parentElement;
            closeMenu(true);
            if (action === 'open') {
                const worksheet = register.ecWorksheet.returnLocation(row);
                if (!(await register.ecInline.finishForFilter())) return;
                const url = new URL(register.dataset.ecRowEdit.replace('__entry__', row.dataset.ecEntry));
                url.searchParams.set('worksheet_query', worksheet.search.slice(1));
                register.ecInline.selectRow(row.dataset.ecEntry);
                window.history.replaceState(window.history.state, '', worksheet);
                window.location.assign(url);
                return;
            }
            if (action === 'delete') register.ecInline.deleteRow(target);
            if (action === 'file' && canAttach(row)) openAttachments(row);
        });
        document.addEventListener('pointerdown', event => {
            if (!menu.contains(event.target)) closeMenu();
        });
        table.addEventListener('scroll', () => {
            if (table.scrollTop !== openTop || table.scrollLeft !== openLeft) closeMenu();
        }, { passive: true });
        window.addEventListener('resize', () => closeMenu());
    }

    const register = document.querySelector('[data-ec-register-url]');
    if (register) {
        bindWorksheetUploads(register);
        return;
    }
    const editor = document.querySelector('[data-ec-editor]');
    if (!editor) return;

    const form = editor.querySelector('#ec-editor-form');
    let edited = false;
    form.addEventListener('input', () => { edited = true; });
    form.addEventListener('submit', () => { edited = false; });

    if (typeof window.flatpickr === 'function') {
        form.querySelectorAll('[data-ec-date-picker]').forEach(input => {
            // A separate input lets Flatpickr open without changing manual entries on blur.
            const calendarInput = document.createElement('input');
            const picker = window.flatpickr(calendarInput, {
                dateFormat: 'd/M/Y',
                clickOpens: false,
                disableMobile: true,
                positionElement: input,
                ignoredFocusElements: [input],
                onChange(_dates, value) {
                    if (input.value !== value) {
                        input.value = value;
                        input.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                    input.focus({ preventScroll: true });
                },
            });
            picker.calendarContainer.classList.add('ec-cell-calendar');

            const open = () => {
                const value = input.value.trim().replaceAll('.', '/');
                const format = /^\d{4}-\d{2}-\d{2}$/.test(value) ? 'Y-m-d' : 'd/M/Y';
                picker.setDate(value || [], false, format);
                picker.open();
            };
            input.addEventListener('dblclick', open);
            input.setAttribute('aria-keyshortcuts', 'Alt+ArrowDown');
            input.addEventListener('keydown', event => {
                if (event.key !== 'ArrowDown' || !event.altKey) return;
                event.preventDefault();
                open();
                picker.calendarContainer.querySelector('.flatpickr-day.selected, .flatpickr-day.today')?.focus();
            });
        });
    }

    document.querySelector('.page-layout').addEventListener('click', async event => {
        const link = event.target.closest('a[href]');
        if (!edited || !link || link.target === '_blank' || link.hasAttribute('download')
            || !link.getAttribute('href').startsWith('http') || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

        event.preventDefault();
        event.stopPropagation();
        if (typeof window.confirmDialog !== 'function') {
            const warning = editor.querySelector('[data-ec-navigation-error]');
            warning.hidden = false;
            window.showNotification?.(warning.textContent.trim(), 'error');
            return;
        }
        const leave = await window.confirmDialog({
            title: 'Leave EC record?',
            message: 'Your unsaved changes will be discarded.',
            okText: 'Leave record',
        });
        if (leave) window.location.assign(link.href);
    }, true);

    const workorder = editor.querySelector('[data-wo-search]');
    const options = editor.querySelector('#ec-workorders');
    let lookup;
    let lookupTimer;

    workorder.addEventListener('input', () => {
        clearTimeout(lookupTimer);
        lookup?.abort();
        options.replaceChildren();
        const prefix = workorder.value.trim();
        if (!/^\d{2,12}$/.test(prefix)) return;

        lookupTimer = setTimeout(async () => {
            lookup = new AbortController();
            const url = new URL(editor.dataset.workordersUrl);
            url.searchParams.set('q', prefix);
            try {
                const response = await fetch(url, { signal: lookup.signal, headers: { Accept: 'application/json' } });
                if (response.ok && prefix === workorder.value.trim()) {
                    const matches = await response.json();
                    if (prefix === workorder.value.trim()) {
                        options.replaceChildren(...matches.map(number => new Option(number, number)));
                    }
                }
            } catch (error) {
                if (error.name !== 'AbortError') options.replaceChildren();
            }
        }, 200);
    });

    const upload = editor.querySelector('[data-ec-upload]');
    if (!upload) return;

    const zone = upload.querySelector('[data-ec-dropzone]');
    const input = upload.elements.pdf;
    const direction = upload.elements.direction;
    const message = upload.querySelector('[data-ec-upload-message]');
    let pending = false;

    async function uploadFiles(files) {
        if (!files.length || pending) return;
        if (edited) {
            message.textContent = 'Save your changes before attaching PDFs.';
            window.showNotification?.(message.textContent, 'error');
            return;
        }
        pending = true;
        const fileDirection = direction.value;
        direction.disabled = true;
        input.disabled = true;
        const failures = [];
        let saved = 0;
        for (const file of files) {
            message.textContent = `Uploading ${saved + failures.length + 1} of ${files.length}…`;
            try {
                const result = await attachPdf(upload.action, upload.elements._token.value, file, fileDirection);
                saved++;
                const item = document.createElement('li');
                const icon = document.createElement('i');
                icon.className = 'bi bi-file-earmark-pdf';
                const link = document.createElement('a');
                link.href = result.url;
                link.target = '_blank';
                link.rel = 'noopener';
                link.textContent = result.name;
                const date = document.createElement('small');
                date.textContent = result.date;
                item.dataset.mediaId = result.id;
                item.append(icon, ' ', link, date);
                const list = editor.querySelector('.ec-documents');
                if (!list.querySelector(`[data-media-id="${Number(result.id)}"]`)) list.append(item);
            } catch (error) {
                failures.push(`${file.name}: ${error.message}`);
            }
        }
        message.textContent = [saved ? `${saved} PDF${saved === 1 ? '' : 's'} saved.` : '', ...failures].filter(Boolean).join(' ');
        window.showNotification?.(failures.length ? 'Some PDFs could not be attached. See the upload details.' : message.textContent,
            failures.length ? 'error' : 'success');
        direction.disabled = false;
        input.disabled = false;
        input.value = '';
        pending = false;
    }

    input.addEventListener('change', () => uploadFiles(Array.from(input.files)));
    zone.addEventListener('dragover', event => {
        event.preventDefault();
        zone.classList.add('is-dragging');
    });
    zone.addEventListener('dragleave', event => {
        if (!zone.contains(event.relatedTarget)) zone.classList.remove('is-dragging');
    });
    zone.addEventListener('drop', event => {
        event.preventDefault();
        zone.classList.remove('is-dragging');
        const files = Array.from(event.dataTransfer.files);
        if (!files.length) {
            message.textContent = 'No file was provided. Save the email attachment as a PDF and drop it here.';
            return;
        }
        uploadFiles(files);
    });
    upload.addEventListener('submit', event => event.preventDefault());
})();
