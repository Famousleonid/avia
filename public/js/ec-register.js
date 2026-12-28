(() => {
    // Both Form 120 and the open card must confirm the exact revision and its current attachments.
    window.ecDeleteRevision = async function (button, version, pdfCount, csrfToken, dirty = false) {
        const { ecRevisionLabel: label, ecRevisionDelete: url } = button.dataset;
        if (typeof window.confirmDialog !== 'function') throw new Error('The confirmation dialog is unavailable.');
        const files = pdfCount ? ` This will remove ${pdfCount} PDF attachment${pdfCount === 1 ? '' : 's'}. Linked WO originals will be kept.` : ' This revision has no PDFs.';
        if (!await window.confirmDialog({
            title: 'Delete incorrect revision?',
            message: `Delete ${label}?${files}${dirty ? ' Unsaved changes will be lost.' : ''} This cannot be undone.`,
            highlightText: label,
            okText: 'Delete revision',
            danger: true,
        })) return null;

        const response = await fetch(url, {
            method: 'DELETE',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
            body: JSON.stringify({ version, pdf_count: pdfCount }),
        });
        if (response.redirected || !response.ok) {
            const result = await response.json().catch(() => ({}));
            throw new Error(result.message || 'The revision could not be deleted. Refresh the card and try again.');
        }
        return response;
    };

    async function attachPdf(url, token, file, direction, workorderId, approval, libraryId) {
        const data = new FormData();
        data.append('_token', token);
        data.append('direction', direction);
        if (libraryId) data.append('library_pdf_id', libraryId);
        else data.append('pdf', file);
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
        const approvalSection = dialog.querySelector('[data-ec-pdf-approval-section]');
        const fileName = dialog.querySelector('[data-ec-pdf-file-name]');
        const categories = Array.from(dialog.querySelectorAll('[data-ec-pdf-direction]'));
        const containsFiles = event => Array.from(event.dataTransfer?.types || []).includes('Files');
        const linkedWorkorder = cell => cell?.dataset.ecUploadUrl && !cell.classList.contains('ec-cell-editing')
            && cell.dataset.ecValue === cell.dataset.ecSavedValue;
        const revisionCell = cell => cell?.hasAttribute('data-ec-revision-pdf');
        const canAttach = cell => revisionCell(cell) || linkedWorkorder(cell);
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

        function attachmentTarget(target) {
            return target.closest('[data-ec-revision-pdf], [data-ec-upload-url]')
                ?? target.closest('[data-ec-attachments]')?.parentElement.querySelector('[data-ec-upload-url]');
        }

        register.addEventListener('click', event => {
            const button = event.target.closest('[data-ec-pdf-add]');
            if (button) openAttachments(attachmentTarget(button));
        });
        register.addEventListener('dblclick', event => {
            if (!event.target.closest('[data-ec-attachments], [data-ec-revision-pdf]') ||
                event.target.closest('a, button, input, select, label')) return;
            event.preventDefault();
            openAttachments(attachmentTarget(event.target));
        });

        register.addEventListener('dragover', event => {
            if (!containsFiles(event)) return;
            event.preventDefault();
            event.dataTransfer.dropEffect = 'copy';
            const target = dialog.open ? event.target.closest('[data-ec-pdf-drop]')
                : (canAttach(attachmentTarget(event.target))
                    ? event.target.closest('[data-ec-attachments], [data-ec-revision-pdf], [data-ec-upload-url]') : null);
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
            const cell = dialog.open ? attachmentCell : attachmentTarget(event.target);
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
            if (pending || dialog.open) return;
            if (!canAttach(cell)) {
                uploadError('Link a saved Work Order before attaching a PDF.', 'warning');
                return;
            }
            attachmentCell = cell;
            const row = cell.parentElement;
            const revision = revisionCell(cell);
            rowVersion = row.dataset.ecVersion;
            savedApproval = revision ? '' : concessionNumber(row.querySelector('[data-ec-field="approval_number"]').dataset.ecValue);
            approvalSection.hidden = revision;
            approvalInput.value = savedApproval;
            approvalInput.removeAttribute('aria-invalid');
            const line = revision ? '' : row.querySelector('[data-ec-field="form_line"]').dataset.ecValue;
            dialog.querySelector('[data-ec-pdf-workorder]').textContent = revision ? cell.dataset.ecRevisionPdf
                : `W ${cell.dataset.ecUploadNumber}${line ? ` · Sec ${line}` : ''}`;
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
            if (revisionCell(attachmentCell)) {
                categoryHelp.textContent = 'Choose a document type, then save the revision to upload its PDFs.';
            } else {
                categoryHelp.textContent = pending ? 'Uploading PDFs…' : stagedFiles.length
                    ? 'Choose a document type to upload.' : 'Add a PDF, then choose its document type.';
            }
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
            if (!canAttach(cell)) {
                uploadError('Drop PDFs on a revision PDF cell or a row linked to a saved Work Order.', 'warning');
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
            if (revisionCell(cell)) {
                const input = cell.querySelector(`input[name="${direction}[]"]`);
                if (!input?.isConnected) {
                    uploadError('The revision row changed. Reopen it before adding PDFs.');
                    return;
                }
                const files = [...input.files, ...stagedFiles];
                if (files.length > 10) {
                    uploadError('Choose up to 10 PDFs per category for a revision.');
                    return;
                }
                const selection = new DataTransfer();
                files.forEach(file => selection.items.add(file));
                input.files = selection.files;
                input.dispatchEvent(new Event('change', { bubbles: true }));
                dialog.close();
                status.textContent = 'PDFs selected. Save the revision to upload them.';
                return;
            }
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
            let skipped = 0;
            let warning = '';
            let correspondence;
            let approval;
            pending = true;
            dialogError.hidden = true;
            syncControls();
            try {
                for (const file of files) {
                    categoryHelp.textContent = status.textContent = `Uploading ${uploaded.length + skipped + 1} of ${files.length} PDFs…`;
                    const result = await attachPdf(ecUploadUrl, token, file, direction, ecUploadWo,
                        number ? { number, version: rowVersion } : null);
                    if (result.duplicate) {
                        skipped++;
                        warning = result.message;
                        continue;
                    }
                    correspondence = result.correspondence;
                    uploaded.push(result);
                    if (result.approval) {
                        approval = result.approval;
                        rowVersion = approval.version;
                        savedApproval = approvalInput.value = approval.number;
                    }
                }
                const success = uploaded.length ? `${uploaded.length} PDF${uploaded.length === 1 ? '' : 's'} attached to ${workorder} · EC.` : '';
                status.textContent = [success, warning].filter(Boolean).join(' ');
                dialog.close();
                window.showNotification?.(status.textContent, warning ? 'warning' : 'success');
            } catch (error) {
                const progress = uploaded.length ? `${uploaded.length} of ${files.length} PDFs attached.` : '';
                status.textContent = [progress, warning, error.message].filter(Boolean).join(' ');
                selectFiles(files.slice(uploaded.length + skipped));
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

    function bindCardWindow(register) {
        const dialog = document.querySelector('[data-ec-card-modal]');
        if (!dialog || !window.bootstrap?.Modal) return () => false;

        const frame = dialog.querySelector('[data-ec-card-window-frame]');
        const title = dialog.querySelector('.modal-title');
        const status = register.querySelector('[data-ec-sheet-status]');
        const modal = new window.bootstrap.Modal(dialog);
        const wideScreen = window.matchMedia('(min-width: 1280px)');
        let openCard;
        let confirming = false;
        let discardConfirmed = false;

        frame.addEventListener('load', () => {
            if (!openCard) return;
            const card = frame.contentDocument?.querySelector('[data-ec-editor]');
            if (card) title.textContent = [openCard.title, card.dataset.ecRevisionTitle].filter(Boolean).join(' · ');
        });

        dialog.addEventListener('hide.bs.modal', async event => {
            if (!openCard || discardConfirmed) return;
            let state;
            try { state = frame.contentWindow.ecCardState; } catch { /* An expired session may redirect the frame. */ }
            if (state?.closePreview()) {
                event.preventDefault();
                return;
            }
            if (!state?.busy && !state?.dirty && !confirming) return;
            event.preventDefault();
            if (state?.busy || confirming) return;
            if (!state?.confirmLeave) {
                window.showNotification?.('Unable to confirm closing. Save the record before leaving.', 'error');
                return;
            }

            confirming = true;
            try {
                const leave = await state.confirmLeave();
                if (leave) {
                    if (leave === 'saved') refreshCardRow();
                    discardConfirmed = true;
                    modal.hide();
                }
            } finally {
                confirming = false;
            }
        });

        function refreshCardRow() {
            const current = openCard;
            current.refresh = current.refresh.then(async () => {
                try {
                    await register.ecWorksheet.refreshEntry(current.id);
                    status.textContent = 'EC record updated.';
                } catch {
                    status.textContent = 'The record was saved. Reload the worksheet to see the latest row.';
                }
            });
        }

        window.addEventListener('message', event => {
            if (!openCard || event.origin !== window.location.origin || event.source !== frame.contentWindow) return;
            if (event.data === 'ec-card-close') modal.hide();
            if (event.data === 'ec-card-updated') refreshCardRow();
        });

        dialog.addEventListener('hidden.bs.modal', async () => {
            const closed = openCard;
            openCard = null;
            discardConfirmed = false;
            frame.removeAttribute('src');
            await closed?.refresh;
            if (!closed || openCard) return;
            const row = register.querySelector(`[data-ec-entry="${CSS.escape(closed.id)}"]`);
            const table = register.querySelector('.ec-table-scroll');
            const revision = closed.revisionId && table.querySelector(`[data-ec-revision-id="${CSS.escape(closed.revisionId)}"]`);
            (revision || row?.querySelector(`[data-ec-field="${CSS.escape(closed.field)}"]`) || table).focus({ preventScroll: true });
        });

        return (url, row, field, revision) => {
            if (!wideScreen.matches) return false;
            const workorder = row.querySelector('[data-ec-field="workorder_number"]').dataset.ecValue;
            const sec = row.querySelector('[data-ec-field="form_line"]').dataset.ecValue;
            const baseTitle = [workorder ? `WO ${workorder.replace(/^WO?\s*/i, '')}` : '', sec ? `Sec ${sec}` : '']
                .filter(Boolean).join(' · ') || 'EC record';
            title.textContent = revision ? baseTitle + ' · Rev. ' + revision.dataset.ecRevisionNumber : baseTitle;
            openCard = { id: row.dataset.ecEntry, title: baseTitle, field, revisionId: revision?.dataset.ecRevisionId, refresh: Promise.resolve() };
            url.searchParams.set('card_window', '1');
            frame.src = url.href;
            modal.show();
            return true;
        };
    }

    function bindRowMenu(register, canAttach, openAttachments) {
        const table = register.querySelector('.ec-table-scroll');
        const menu = register.querySelector('[data-ec-row-menu]');
        const openForm = menu.querySelector('[data-ec-row-action="open"]');
        const addFile = menu.querySelector('[data-ec-row-action="file"]');
        const originalActions = menu.querySelectorAll('[data-ec-original-action]');
        const showCard = bindCardWindow(register);
        let menuTarget;
        let openTop;
        let openLeft;
        let openingCard = false;

        function originalRow(target) {
            const entry = target?.dataset.ecRevisionEntry;
            return entry ? table.querySelector(`[data-ec-entry="${CSS.escape(entry)}"]`) : target?.closest('[data-ec-entry]');
        }

        function contextTarget(element) {
            if (element.closest('a[data-ec-document-id], [data-ec-pdf-group]')) return null;
            const revision = element.closest('[data-ec-revision-id]');
            if (revision) return revision;
            if (element.closest('input, textarea, select, [contenteditable]')) return null;
            return element.closest('[data-ec-field]');
        }

        async function openRecord(target) {
            if (openingCard) return;
            const row = originalRow(target);
            if (!row) return;
            const id = row.dataset.ecEntry;
            const revision = target.matches('[data-ec-revision-id]') ? target : null;
            const worksheet = register.ecWorksheet.returnLocation(row);
            openingCard = true;
            try {
                if (!(await register.ecInline.finishForFilter())) return;
                const url = new URL(register.dataset.ecRowEdit.replace('__entry__', id));
                if (revision) url.searchParams.set('revision', revision.dataset.ecRevisionId);
                url.searchParams.set('worksheet_query', worksheet.search.slice(1));
                register.ecInline.selectRow(id);
                if (showCard(url, row, target.dataset.ecField ?? 'form_line', revision)) return;
                if (revision && table.querySelector('[data-ec-revision-dirty]') && !(await window.confirmDialog?.({
                    title: 'Open EC form?',
                    message: 'Unsaved revision changes in the worksheet will be discarded.',
                    okText: 'Open Form',
                    cancelText: 'Keep editing',
                }))) return;
                window.history.replaceState(window.history.state, '', worksheet);
                window.location.assign(url);
            } finally {
                openingCard = false;
            }
        }

        function closeMenu(restoreFocus = false) {
            if (menu.hidden) return;
            menu.hidden = true;
            if (restoreFocus && menuTarget?.isConnected) menuTarget.focus({ preventScroll: true });
            menuTarget = null;
        }

        function openMenu(target, x, y) {
            const row = originalRow(target);
            if (!row) return false;
            menuTarget = target;
            const revision = target.hasAttribute('data-ec-revision-id');
            for (const action of originalActions) {
                action.hidden = revision || (row.dataset.ecOrderNew === '1' && action.dataset.ecRowAction === 'delete');
            }
            openTop = table.scrollTop;
            openLeft = table.scrollLeft;
            addFile.disabled = !canAttach(row);
            addFile.title = addFile.disabled ? 'Link a Work Order in WO No. and save the row to attach a PDF.' : '';
            menu.hidden = false;
            menu.style.left = `${Math.max(4, Math.min(x, window.innerWidth - menu.offsetWidth - 4))}px`;
            menu.style.top = `${Math.max(4, Math.min(y, window.innerHeight - menu.offsetHeight - 4))}px`;
            openForm.focus({ preventScroll: true });
            return true;
        }

        table.addEventListener('dblclick', event => {
            const processes = event.target.closest('[data-ec-processes]');
            if (processes && !event.target.closest('a, button, input, select, textarea')) {
                event.preventDefault();
                closeMenu();
                openProcesses(processes.dataset.ecProcesses);
                return;
            }
            const target = event.target.closest('[data-ec-open-card]')?.closest('[data-ec-field]');
            if (!target) return;
            event.preventDefault();
            closeMenu();
            openRecord(target);
        });
        table.addEventListener('contextmenu', event => {
            if (openMenu(contextTarget(event.target), event.clientX, event.clientY)) event.preventDefault();
        });
        table.addEventListener('keydown', event => {
            if (event.key === 'Enter' && !event.repeat && !event.shiftKey && !event.ctrlKey && !event.metaKey && !event.altKey
                && (event.target.hasAttribute('data-ec-processes')
                    || (event.target.matches('[data-ec-field="form_line"]') && event.target.querySelector('[data-ec-open-card]')))) {
                event.preventDefault();
                if (event.target.hasAttribute('data-ec-processes')) openProcesses(event.target.dataset.ecProcesses);
                else openRecord(event.target);
                return;
            }
            if (event.key !== 'ContextMenu' && !(event.shiftKey && event.key === 'F10')) return;
            const { left, bottom } = event.target.getBoundingClientRect();
            const target = contextTarget(event.target);
            if (target !== event.target && !target?.hasAttribute('data-ec-revision-id')) return;
            if (openMenu(target, left, bottom)) event.preventDefault();
        });
        menu.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                closeMenu(true);
            } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                const items = Array.from(menu.querySelectorAll('[role="menuitem"]:not([hidden], :disabled)'));
                const index = items.indexOf(document.activeElement) + (event.key === 'ArrowDown' ? 1 : -1);
                items[(index + items.length) % items.length].focus();
            } else if (event.key === 'Tab') {
                closeMenu(true);
            }
        });
        menu.addEventListener('click', event => {
            const action = event.target.closest('[data-ec-row-action]')?.dataset.ecRowAction;
            if (!action || !menuTarget) return;
            const revision = menuTarget.hasAttribute('data-ec-revision-id');
            let target = menuTarget;
            if (!target.isConnected && !revision) {
                const rowId = CSS.escape(target.parentElement.dataset.ecEntry);
                const field = CSS.escape(target.dataset.ecField);
                target = table.querySelector(`[data-ec-entry="${rowId}"] [data-ec-field="${field}"]`);
            }
            closeMenu(true);
            if (!target?.isConnected) return;
            if (action === 'open') openRecord(target);
            if (revision) return;
            if (action === 'delete') register.ecInline.deleteRow(target);
            if (action === 'file' && canAttach(target.parentElement)) openAttachments(target.parentElement);
        });
        document.addEventListener('pointerdown', event => {
            if (!menu.contains(event.target)) closeMenu();
        });
        table.addEventListener('scroll', () => {
            if (table.scrollTop !== openTop || table.scrollLeft !== openLeft) closeMenu();
        }, { passive: true });
        window.addEventListener('resize', () => closeMenu());
    }

    function bindPdfPreview(container) {
        const preview = container.querySelector('[data-ec-card-pdf-preview]');
        if (!preview) return;

        const frame = preview.querySelector('[data-ec-card-pdf-frame]');
        const download = preview.querySelector('[data-ec-card-pdf-download]');
        const title = preview.querySelector('h2');
        let backdropDown = false;

        function onBackdrop(event) {
            if (event.target !== preview) return false;
            const { left, right, top, bottom } = preview.getBoundingClientRect();
            return event.clientX < left || event.clientX > right || event.clientY < top || event.clientY > bottom;
        }

        container.addEventListener('click', event => {
            const link = event.target.closest('[data-ec-card-pdf]');
            if (event.defaultPrevented || !link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            title.textContent = link.dataset.ecPdfName || link.textContent.trim();
            download.href = link.dataset.ecCardPdf;
            frame.src = link.href;
            preview.showModal();
        });
        preview.querySelector('[data-ec-card-pdf-close]').addEventListener('click', () => preview.close());
        preview.addEventListener('pointerdown', event => { backdropDown = onBackdrop(event); });
        preview.addEventListener('click', event => {
            if (backdropDown && onBackdrop(event)) preview.close();
            backdropDown = false;
        });
        preview.addEventListener('close', () => {
            if (preview.open) return;
            frame.removeAttribute('src');
            download.removeAttribute('href');
            backdropDown = false;
        });
        preview.querySelector('[data-ec-card-pdf-print]').addEventListener('click', () => {
            try {
                frame.contentWindow.focus();
                frame.contentWindow.print();
            } catch {
                window.showNotification?.('Use the PDF viewer print button.', 'warning');
            }
        });
    }

    function openProcesses(url) {
        document.querySelector('[data-part-route]')?.dispatchEvent(new CustomEvent('show-processes', { detail: url }));
    }

    const register = document.querySelector('[data-ec-register-url]');
    if (register) {
        bindPdfPreview(register);
        bindWorksheetUploads(register);
        return;
    }
    const editor = document.querySelector('[data-ec-editor]');
    if (!editor) return;

    const form = editor.querySelector('#ec-editor-form');
    const fee = form.elements.namedItem('ec_fee');
    const totalFee = editor.querySelector('#ec-total-fee');
    if (fee && totalFee) {
        const usd = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' });
        const other = totalFee.dataset.otherCents;
        const previewFee = () => {
            if (!fee.validity.valid || (!fee.value && !other)) {
                totalFee.textContent = '—';
                return;
            }
            const cents = Math.round(Number(fee.value) * 100) + Number(other);
            totalFee.textContent = usd.format(cents / 100);
        };
        fee.addEventListener('input', previewFee);
        previewFee();
    }
    const embedded = editor.hasAttribute('data-ec-card-window') && window.parent !== window;
    const revisionContext = editor.dataset.ecRevisionContext;
    const newRevision = editor.hasAttribute('data-ec-new-revision');
    const unsaved = editor.querySelector('[data-ec-unsaved]');
    const saveButtons = editor.querySelectorAll('button[form="ec-editor-form"]');
    const needsSave = newRevision || editor.hasAttribute('data-ec-new-record') || Boolean(editor.querySelector('[data-ec-card-invalid]'));
    // PDF actions can advance the version independently of unsaved form fields.
    const formValues = () => {
        const data = new FormData(form);
        data.delete('version');
        return JSON.stringify(Array.from(data));
    };
    const initialValues = formValues();
    let edited = needsSave;
    let pending = false;
    let submitting = false;
    editor.addEventListener('click', event => {
        if (!event.target.closest('[data-ec-scrap-open]')) return;
        if (edited || pending || submitting) {
            window.showNotification?.('Save your changes before scrapping this part.', 'warning');
            if (!window.showNotification) editor.querySelector('[data-ec-navigation-error]').hidden = false;
            return;
        }
        window.openEcScrap(JSON.parse(event.target.closest('[data-ec-scrap-open]').dataset.ecScrapOpen));
    });
    const correction = editor.querySelector('[data-oem-dialog]');
    if (correction) {
        const find = selector => correction.querySelector(selector);
        const request = find('form');
        const pdf = request.elements.media_id;
        const ack = request.elements.confirmed;
        const link = find('[data-evidence]');
        const otherHold = find('[data-other-hold]');
        const error = find('[role="alert"]');
        const body = find('.ec-scrap-body');
        const back = find('[data-back]');
        const cancel = find('[data-cancel]');
        const next = find('[data-next]');
        const confirm = find('[data-confirm]');
        let token = null;

        function showStep(review = null) {
            token = review?.token ?? null;
            error.hidden = true;
            find('[data-edit]').hidden = next.hidden = Boolean(token);
            find('[data-review]').hidden = find('[data-ack]').hidden = back.hidden = confirm.hidden = !token;
            ack.checked = false;
            ack.disabled = !token;
            if (review) {
                otherHold.hidden = !review.other_url;
                if (review.other_url) otherHold.href = review.other_url;
                correction.querySelectorAll('[data-value]').forEach(node => {
                    node.textContent = review[node.dataset.value];
                });
            }
            body.scrollTop = 0;
            setBusy(false);
        }
        function setBusy(busy) {
            pending = busy;
            request.setAttribute('aria-busy', String(busy));
            cancel.disabled = back.disabled = busy;
            next.disabled = busy || Boolean(token) || pdf.options.length < 2;
            confirm.disabled = busy || !token || !ack.checked;
            find('[data-edit]').disabled = busy;
            ack.disabled = busy || !token;
        }
        editor.querySelector('[data-correct-oem]').addEventListener('click', () => {
            if (edited || pending || submitting) {
                editor.querySelector('[data-ec-navigation-error]').hidden = false;
                return;
            }
            request.reset();
            pdf.replaceChildren(new Option('Choose a PDF from this tab', ''));
            for (const item of editor.querySelectorAll('.ec-card-document-groups [data-media-id]')) {
                const file = item.querySelector('[data-ec-card-pdf]');
                if (!file) continue;
                const group = item.closest('[data-ec-doc-group]').querySelector('h3').firstChild.textContent.trim();
                const option = new Option(group + ' · ' + file.textContent.trim(), item.dataset.mediaId);
                option.dataset.url = file.href;
                option.dataset.download = file.dataset.ecCardPdf;
                pdf.add(option);
            }
            find('[data-pdf-hint]').textContent = pdf.options.length < 2
                ? 'Close this window and attach a supporting PDF in EC documents on this tab first.'
                : 'The selected PDF will be retained with the correction history.';
            link.hidden = true;
            showStep();
            correction.showModal();
        });
        pdf.addEventListener('change', () => {
            link.hidden = !pdf.value;
            link.href = pdf.selectedOptions[0].dataset.url || '';
            link.dataset.ecCardPdf = pdf.selectedOptions[0].dataset.download || '';
            link.dataset.ecPdfName = pdf.selectedOptions[0].textContent;
        });
        ack.addEventListener('change', () => { confirm.disabled = !ack.checked || pending; });
        back.addEventListener('click', () => { showStep(); request.elements.result.focus(); });
        cancel.addEventListener('click', () => correction.close());
        correction.addEventListener('cancel', event => { if (pending) event.preventDefault(); });
        request.addEventListener('submit', async event => {
            event.preventDefault();
            if (pending || submitting || (token && (!ack.checked || event.submitter !== confirm))) return;
            const data = new FormData(request);
            data.set('version', form.elements.version.value);
            data.set('stage', token ? 'confirm' : 'review');
            if (token) data.set('token', token);
            error.hidden = true;
            setBusy(true);
            try {
                const response = await fetch(request.action, { method: 'POST', body: data, headers: { Accept: 'application/json' } });
                const result = await response.json().catch(() => null);
                if (!response.ok || !(token ? result?.message : result?.token)) {
                    throw new Error(Object.values(result?.errors || {})[0]?.[0] || result?.message || 'Check the EC card and try again.');
                }
                if (token) {
                    window.location.reload();
                    return;
                }
                showStep(result);
                ack.focus({ preventScroll: true });
            } catch (exception) {
                setBusy(false);
                error.textContent = exception.message;
                error.hidden = false;
            }
        });
    }
    function notifyUpdated() {
        if (embedded) window.parent.postMessage('ec-card-updated', window.location.origin);
    }

    // Save before leaving only on explicit confirmation. A validation error keeps the current form intact.
    async function confirmCardChanges(action = 'leave') {
        if (pending || submitting) return false;
        const error = editor.querySelector('[data-ec-navigation-error]');
        const leave = action === 'leave' || action === 'close';
        const context = editor.dataset.ecCardContext || revisionContext || 'Original';
        if (typeof window.confirmDialog !== 'function') {
            error.hidden = false;
            return false;
        }
        pending = true;
        const focus = document.activeElement;
        try {
            const choice = await window.confirmDialog({
                title: revisionContext ? 'Save EC revision?' : 'Save EC record?',
                message: context + (leave
                    ? (newRevision ? ' has not been created yet.' : ' has unsaved changes.')
                    : ' must be saved before attaching PDFs.'),
                highlightText: context,
                okText: revisionContext ? 'Save revision' : 'Save record',
                cancelText: 'Keep editing',
                discardText: leave ? 'Discard changes' : '',
            });
            if (choice === 'discard' && leave) {
                edited = false;
                return true;
            }
            if (choice !== true) {
                focus?.focus({ preventScroll: true });
                return false;
            }
            if (!form.reportValidity()) return false;
            error.hidden = true;
            const data = new FormData(form);
            data.set('card_continue', '1');
            setSaving(true);
            editor.inert = true;
            const response = await fetch(form.action, {
                method: 'POST', body: data, headers: { Accept: 'application/json' },
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok || !result.saved || !result.url) {
                throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Unable to save the EC record.');
            }
            edited = false;
            // The host can remove the frame before a queued postMessage is delivered.
            if (action === 'close') return 'saved';
            notifyUpdated();
            if (leave) return true;
            submitting = true;
            window.location.replace(result.url + (action === 'library' ? '#wo-documents' : '#ec-documents'));
        } catch (failure) {
            error.textContent = failure.message;
            error.hidden = false;
            error.scrollIntoView({ block: 'nearest' });
        } finally {
            editor.inert = false;
            if (!submitting) setSaving(false);
            pending = false;
        }
        return false;
    }
    editor.querySelector('[data-ec-draft-library]')?.addEventListener('click', () => confirmCardChanges('library'));
    const deleteRevision = form.querySelector('[data-ec-revision-delete]');
    deleteRevision?.addEventListener('click', async () => {
        if (pending || submitting) return;
        const error = form.querySelector('[data-ec-revision-error]');
        error.hidden = true;
        pending = deleteRevision.disabled = true;
        try {
            const count = editor.querySelectorAll('[data-ec-doc-group] [data-media-id]').length;
            const result = await window.ecDeleteRevision(deleteRevision, form.elements.version.value, count,
                form.elements._token.value, edited);
            if (!result) return;
            edited = false;
            submitting = true;
            notifyUpdated();
            window.location.replace(editor.querySelector('[data-ec-original]').href);
        } catch (failure) {
            submitting = false;
            error.textContent = failure.message;
            error.hidden = false;
        } finally {
            pending = deleteRevision.disabled = false;
        }
    });
    if (embedded) {
        const activeRevision = editor.querySelector('.ec-card-revisions [aria-current="page"]');
        if (activeRevision) {
            const revisionMenu = activeRevision.parentElement;
            const hiddenHeight = activeRevision.getBoundingClientRect().bottom - revisionMenu.getBoundingClientRect().bottom;
            if (hiddenHeight > 0 && revisionMenu.scrollHeight > revisionMenu.clientHeight) revisionMenu.scrollTop += hiddenHeight;
        }
        window.ecCardState = {
            get dirty() { return edited; },
            get busy() { return pending || submitting || Boolean(document.querySelector('.modal.show')); },
            confirmLeave: () => confirmCardChanges('close'),
            closePreview() {
                const preview = editor.querySelector('dialog[open]');
                if (preview?.querySelector('[data-cancel]:disabled')) return true;
                preview?.close();
                return Boolean(preview);
            },
        };
        if (editor.querySelector('[data-ec-card-saved]')) notifyUpdated();
        document.addEventListener('keydown', event => {
            if (event.key !== 'Escape' || event.defaultPrevented || editor.querySelector('dialog[open]')
                || document.querySelector('.modal.show')) return;
            window.parent.postMessage('ec-card-close', window.location.origin);
        });
    }

    function updateEdited() {
        edited = needsSave || formValues() !== initialValues || Array.from(form.elements).some(field => field.validity?.badInput);
        setSaving(submitting);
        const saved = editor.querySelector('[data-ec-card-saved]');
        if (saved && edited) saved.hidden = true;
    }
    function markEdited(event) {
        if (event.target.form === form) updateEdited();
    }
    editor.addEventListener('input', markEdited);
    editor.addEventListener('change', markEdited);
    function setSaving(busy) {
        if (unsaved) unsaved.hidden = busy || !edited;
        for (const button of saveButtons) {
            button.dataset.idleLabel ??= button.textContent;
            button.disabled = busy || !edited;
            button.textContent = busy ? 'Saving…' : button.dataset.idleLabel;
        }
    }
    setSaving(false);
    form.addEventListener('submit', event => {
        if (!edited || pending || submitting || event.defaultPrevented) {
            event.preventDefault();
            return;
        }
        submitting = true;
        setSaving(true);
    });
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        submitting = false;
        updateEdited();
    });
    window.addEventListener('beforeunload', event => {
        if (!edited || submitting) return;
        event.preventDefault();
        event.returnValue = true;
    });

    const approval = form.querySelector('[data-ec-card-approval]');
    if (approval) {
        const picker = approval.querySelector('details');
        const trigger = picker.querySelector('summary');
        const label = approval.querySelector('[data-ec-card-choice-label]');
        const status = form.elements.status;
        const choiceField = form.elements.approval_choice;
        const clearRejection = form.elements.clear_approval_rejection;
        const clearChoice = form.elements.clear_approval_choice;
        const clearButton = approval.querySelector('[data-ec-clear-choice]');
        const clearPending = approval.querySelector('[data-ec-clear-pending]');
        const saved = approval.dataset;
        let statusBeforeChoice = choiceField.value ? saved.savedStatus : status?.value;

        function showChoice(name, tone) {
            label.hidden = !name;
            label.dataset.tone = name ? tone : (status?.value || '');
            label.querySelector('label').textContent = name;
            clearPending.hidden = !(choiceField.value === '_clear_choice' || clearRejection?.disabled === false || clearChoice?.disabled === false);
            for (const option of picker.querySelectorAll('[aria-pressed]')) {
                option.setAttribute('aria-pressed', String(option.dataset.ecCardChoice === name));
            }
        }

        function selectChoice(choice, action, tone) {
            const clearingRejection = choice === '_clear_rejection';
            const clearingChoice = choice === '_clear_choice';
            choiceField.value = clearingRejection || (clearingChoice && clearChoice) ? '' : choice;
            if (clearRejection) clearRejection.disabled = !clearingRejection;
            if (clearChoice) clearChoice.disabled = !clearingChoice;
            if (status) status.value = action && action !== 'text' ? action : statusBeforeChoice;
            showChoice(clearingRejection || clearingChoice ? '' : choice, tone);
            updateEdited();
            picker.open = false;
            trigger.focus();
        }
        picker.addEventListener('click', event => {
            const option = event.target.closest('[data-ec-card-choice]');
            if (!option) return;
            const { ecCardChoice, ecCardAction, tone } = option.dataset;
            selectChoice(ecCardChoice, ecCardAction, tone);
        });
        clearButton?.addEventListener('click', () => {
            // Undo a new selection first. Only a second, explicit clear can remove a prior decision.
            if (choiceField.value && choiceField.value !== saved.savedChoice) {
                selectChoice('');
                if (!status || status.value === saved.savedStatus) showChoice(saved.savedChoice, saved.savedTone);
                return;
            }
            const rejection = picker.querySelector('[data-ec-card-choice="_clear_rejection"]');
            selectChoice(rejection ? '_clear_rejection' : '_clear_choice');
        });
        picker.addEventListener('keydown', event => {
            if (event.key !== 'Escape' || !picker.open) return;
            event.preventDefault();
            picker.open = false;
            trigger.focus();
        });
        document.addEventListener('click', event => {
            if (picker.open && !picker.contains(event.target)) picker.open = false;
        });
        status?.addEventListener('change', () => {
            statusBeforeChoice = status.value;
            choiceField.value = '';
            if (clearRejection) clearRejection.disabled = true;
            if (clearChoice) clearChoice.disabled = true;
            showChoice(status.selectedOptions[0]?.defaultSelected ? approval.dataset.savedChoice : '', approval.dataset.savedTone);
        });
    }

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

    (document.querySelector('.page-layout') ?? editor).addEventListener('click', async event => {
        const link = event.target.closest('a[href]');
        if (!link || link.target === '_blank' || link.hasAttribute('download')
            || !link.getAttribute('href').startsWith('http') || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        if (!edited && !pending && !submitting) return;

        event.preventDefault();
        event.stopPropagation();
        if (pending || submitting) return;
        if (typeof window.confirmDialog !== 'function') {
            const warning = editor.querySelector('[data-ec-navigation-error]');
            warning.hidden = false;
            window.showNotification?.(warning.textContent.trim(), 'error');
            return;
        }
        const leave = await confirmCardChanges();
        if (leave) window.location.assign(link.href);
    }, true);

    const workorder = editor.querySelector('[data-wo-search]');
    const options = editor.querySelector('#ec-workorders');
    let lookup;
    let lookupTimer;

    workorder?.addEventListener('input', () => {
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

    bindPdfPreview(editor);

    const zone = upload.querySelector('[data-ec-dropzone]');
    const input = upload.elements.pdf;
    const direction = upload.elements.direction;
    const message = upload.querySelector('[data-ec-upload-message]');
    const library = editor.querySelector('[data-ec-card-library]');
    const libraryForm = library.querySelector('[data-ec-card-library-form]');
    const libraryFiles = library.querySelector('[data-ec-library-files]');
    const libraryStatus = library.querySelector('[data-ec-library-status]');
    const libraryAttach = library.querySelector('[data-ec-library-attach]');
    const chooser = upload.querySelector('[data-ec-browse-library]');
    const browse = upload.querySelector('[data-ec-browse-card-pdf]');
    const workorderId = upload.dataset.ecWorkorder;
    let revisionVersion = upload.dataset.ecRevisionVersion;
    let libraryRequest;

    const documentMenu = editor.querySelector('[data-ec-pdf-menu]');
    if (documentMenu) {
        let selectedPdf;

        function closeMenu(restoreFocus = false) {
            if (documentMenu.hidden) return;
            documentMenu.hidden = true;
            if (restoreFocus) selectedPdf?.focus({ preventScroll: true });
            selectedPdf = null;
        }

        function openMenu(event) {
            const link = event.target.closest('.ec-documents a[data-ec-card-pdf]')
                || event.target.closest('.ec-pdf-more')?.parentElement.querySelector('a[data-ec-card-pdf]');
            if (!link || pending) return;
            event.preventDefault();
            selectedPdf = link;
            const bounds = link.getBoundingClientRect();
            const x = event.type === 'contextmenu' ? event.clientX : bounds.left;
            const y = event.type === 'contextmenu' ? event.clientY : bounds.bottom;
            window.EcPdfActions.show(documentMenu, link.closest('[data-ec-doc-group]').dataset.ecDocGroup, x, y,
                link.closest('[data-media-id]').dataset.linked === '1');
        }

        editor.addEventListener('click', event => {
            if (event.target.closest('.ec-pdf-more')) openMenu(event);
        });
        editor.addEventListener('contextmenu', openMenu);
        editor.addEventListener('keydown', event => {
            if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) openMenu(event);
        });
        documentMenu.addEventListener('keydown', event => {
            if (event.key !== 'Escape') return;
            event.preventDefault();
            closeMenu(true);
        });
        document.addEventListener('pointerdown', event => { if (!documentMenu.contains(event.target)) closeMenu(); });
        document.addEventListener('scroll', () => closeMenu(), true);
        window.addEventListener('resize', () => closeMenu());

        documentMenu.addEventListener('click', async event => {
            const button = event.target.closest('[data-action]');
            if (!button || !selectedPdf || pending) return;
            const link = selectedPdf;
            const item = link.closest('[data-media-id]');
            const group = item.closest('[data-ec-doc-group]');
            closeMenu(true);
            pending = true;
            try {
                const change = await window.EcPdfActions.perform(button, {
                    name: link.textContent.trim(), link, token: upload.elements._token.value,
                    version: revisionVersion, target: revisionVersion ? 'this EC revision' : 'this EC',
                    url: upload.dataset.ecDocumentUrl.replace('__document__', item.dataset.mediaId),
                });
                if (!change) return;
                const { result, action, notice } = change;
                if (revisionVersion !== undefined) {
                    revisionVersion = result.version;
                    form.elements.version.value = result.version;
                }
                if (action === 'rename') {
                    link.textContent = result.displayName;
                } else {
                    item.remove();
                    updateDocumentGroup(group);
                    if (action === 'move') showDocument(result, result.direction);
                }
                message.textContent = notice;
                notifyUpdated();
            } catch (error) {
                message.textContent = error.message;
            } finally {
                pending = false;
            }
        });
    }

    function canAttach(action = 'upload') {
        if (pending || submitting) return false;
        if (!edited) return true;
        if (revisionContext) {
            confirmCardChanges(action);
            return false;
        }
        message.textContent = 'Save your changes before attaching PDFs.';
        window.showNotification?.(message.textContent, 'error');
        return false;
    }

    async function attachToRevision(file, category, libraryId) {
        const data = new FormData();
        data.append('_token', upload.elements._token.value);
        data.append('_method', 'PATCH');
        data.append('card_attachment', '1');
        data.append('workorder_id', workorderId);
        data.append('version', revisionVersion);
        if (libraryId) {
            data.append('library_pdf_id', libraryId);
            data.append('direction', category);
        } else {
            data.append(`${category}[]`, file);
        }
        const response = await fetch(upload.action, { method: 'POST', body: data, headers: { Accept: 'application/json' } });
        const result = await response.json().catch(() => null);
        if (!response.ok || !Array.isArray(result?.documents)) {
            throw new Error(Object.values(result?.errors || {})[0]?.[0] || result?.message || 'Upload failed.');
        }
        revisionVersion = result.version;
        form.elements.version.value = result.version;
        return result;
    }

    function showDocument(documentInfo, category) {
        const group = editor.querySelector(`[data-ec-doc-group="${category}"]`);
        const list = group.querySelector('.ec-documents');
        if (list.querySelector(`[data-media-id="${Number(documentInfo.id)}"]`)) return;
        const item = document.createElement('li');
        item.dataset.mediaId = documentInfo.id;
        item.dataset.linked = documentInfo.linked ? '1' : '0';
        const icon = document.createElement('i');
        icon.className = 'bi bi-file-earmark-pdf';
        icon.setAttribute('aria-hidden', 'true');
        const link = document.createElement('a');
        link.href = documentInfo.url;
        link.target = '_blank';
        link.rel = 'noopener';
        link.dataset.ecCardPdf = documentInfo.downloadUrl;
        link.textContent = documentInfo.displayName || documentInfo.originalName || documentInfo.name;
        const date = document.createElement('small');
        date.textContent = documentInfo.date;
        const more = document.createElement('button');
        more.type = 'button';
        more.className = 'ec-pdf-more';
        more.setAttribute('aria-haspopup', 'menu');
        more.setAttribute('aria-label', 'PDF actions');
        more.title = 'PDF actions';
        more.textContent = '⋯';
        item.append(icon, ' ', link, date, more);
        list.append(item);
        updateDocumentGroup(group);
    }

    function updateDocumentGroup(group) {
        const count = group.querySelector('.ec-documents').children.length;
        group.querySelector('[data-ec-doc-count]').textContent = count;
        group.querySelector('[data-ec-doc-empty]').hidden = count > 0;
    }

    async function uploadFiles(files) {
        if (!files.length || !canAttach()) return;
        pending = true;
        const fileDirection = direction.value;
        direction.disabled = input.disabled = browse.disabled = chooser.disabled = true;
        const failures = [];
        const duplicates = [];
        let saved = 0;
        for (const { file, id, name } of files) {
            message.textContent = `Uploading ${saved + duplicates.length + failures.length + 1} of ${files.length}…`;
            try {
                const result = revisionVersion !== undefined ? await attachToRevision(file, fileDirection, id)
                    : await attachPdf(upload.action, upload.elements._token.value, file, fileDirection, workorderId, null, id);
                if (result.duplicate) {
                    duplicates.push(`${name}: ${result.message}`);
                    continue;
                }
                const documents = result.documents ?? [result];
                saved += documents.length;
                documents.forEach(documentInfo => showDocument(documentInfo, fileDirection));
            } catch (error) {
                failures.push(`${name}: ${error.message}`);
            }
        }
        const success = saved ? `${saved} PDF${saved === 1 ? '' : 's'} saved.` : '';
        message.textContent = [success, ...duplicates, ...failures].filter(Boolean).join(' ');
        if (failures.length) {
            window.showNotification?.('Some PDFs could not be attached. See the upload details.', 'error');
        } else if (duplicates.length) {
            const folder = direction.selectedOptions[0].textContent.trim();
            const notice = duplicates.length === 1 ? `This PDF already exists in ${folder}.` : `${duplicates.length} PDFs already exist in ${folder}.`;
            window.showNotification?.([success, notice].filter(Boolean).join(' '), 'warning');
        } else {
            window.showNotification?.(success, 'success');
        }
        direction.disabled = input.disabled = browse.disabled = chooser.disabled = false;
        input.value = '';
        pending = false;
        if (saved) notifyUpdated();
    }

    let localSelection = [];
    const destination = libraryForm.elements.folder;
    const librarySearch = libraryForm.querySelector('[data-ec-wo-search]');
    const itemLinks = new WeakMap();
    librarySearch.addEventListener('input', () => {
        const q = librarySearch.value.trim().toLowerCase();
        for (const row of libraryFiles.children) {
            row.hidden = !row.querySelector('input:checked:not(:disabled)') && !row.textContent.toLowerCase().includes(q);
        }
        updateLibraryButton();
    });
    function openAttachmentPicker(files) {
        localSelection = files;
        library.querySelector('h2').textContent = files.length ? 'Upload PDFs' : 'WO Documents';
        destination.value = direction.value;
        libraryFiles.replaceChildren();
        librarySearch.hidden = files.length > 0;
        librarySearch.value = '';
        libraryStatus.textContent = files.length ? '' : 'Loading PDFs…';
        files.forEach(({ name }, i) => addPickerItem(i, name, '', true));
        updateLibraryButton();
        library.showModal();
    }

    function addPickerItem(id, name, info, checked = false, links = []) {
        const label = document.createElement('label');
        const box = document.createElement('input');
        box.type = 'checkbox';
        box.value = id;
        box.dataset.name = name;
        box.checked = checked;
        itemLinks.set(box, links);
        const detail = document.createElement('span');
        detail.textContent = name;
        if (info) {
            const category = document.createElement('small');
            category.textContent = info;
            detail.append(category);
        }
        for (const link of links) {
            const ref = document.createElement('small');
            ref.className = 'ec-existing-link';
            ref.textContent = link.label;
            detail.append(ref);
        }
        label.append(box, detail);
        libraryFiles.append(label);
    }

    function chooseLocal(files) {
        if (!files.length || !canAttach()) return;
        openAttachmentPicker(Array.from(files, file => ({ file, name: file.name })));
    }
    browse.addEventListener('click', () => { if (canAttach()) input.click(); });
    input.addEventListener('change', () => {
        chooseLocal(input.files);
        input.value = '';
    });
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
        chooseLocal(files);
    });
    upload.addEventListener('submit', event => event.preventDefault());

    function updateLibraryButton() {
        const folder = direction.querySelector('option[value="' + destination.value + '"]');
        let selected = 0;
        for (const box of libraryFiles.querySelectorAll('input')) {
            const linked = itemLinks.get(box).some(ref => String(ref.entry) === library.dataset.entry
                && String(ref.revision ?? '') === library.dataset.revision && ref.direction === destination.value);
            if (linked || box.disabled) box.checked = linked;
            box.disabled = linked;
            if (box.checked && !linked) selected++;
        }
        libraryAttach.textContent = (localSelection.length ? 'Upload' : 'Link') +
            (selected ? ' (' + selected + ')' : '') + ' to ' + folder.textContent.trim();
        libraryAttach.disabled = !selected;
    }

    chooser.addEventListener('click', async () => {
        if (!canAttach('library')) return;
        openAttachmentPicker([]);
        const lookup = new AbortController();
        libraryRequest = lookup;
        try {
            const response = await fetch(upload.dataset.ecLibraryUrl, { signal: lookup.signal, headers: { Accept: 'application/json' } });
            const result = await response.json();
            if (!response.ok || String(result.workorder_id) !== workorderId || !Array.isArray(result.documents)) {
                throw new Error(result.message || 'The Work Order library is unavailable.');
            }
            if (lookup !== libraryRequest || !library.open) return;
            for (const item of result.documents) {
                addPickerItem(item.id, item.name, [item.category, item.date].filter(Boolean).join(' · '), false, item.links);
            }
            libraryStatus.textContent = result.documents.length ? '' : 'No PDFs are available in this Work Order.';
            updateLibraryButton();
        } catch (error) {
            if (!lookup.signal.aborted) libraryStatus.textContent = error.message;
        }
    });
    library.querySelector('[data-ec-library-cancel]').addEventListener('click', () => library.close());
    library.addEventListener('close', () => {
        libraryRequest?.abort();
        libraryRequest = null;
        localSelection = [];
    });
    libraryForm.addEventListener('change', updateLibraryButton);
    libraryForm.addEventListener('submit', event => {
        event.preventDefault();
        const files = Array.from(libraryFiles.querySelectorAll('input:checked:not(:disabled)'), box =>
            localSelection.length ? localSelection[Number(box.value)] : { id: box.value, name: box.dataset.name });
        if (!files.length) return;
        direction.value = destination.value;
        library.close();
        uploadFiles(files);
    });
    if (revisionContext && !edited && location.hash === '#wo-documents') {
        history.replaceState(history.state, '', location.pathname + location.search);
        chooser.click();
    }
})();
