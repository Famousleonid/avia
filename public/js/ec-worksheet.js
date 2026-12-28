(() => {
    const register = document.querySelector('[data-ec-register-url]');
    if (!register) return;

    const scroll = register.querySelector('.ec-table-scroll');
    const headings = scroll.querySelector('.ec-sheet thead');
    const empty = scroll.querySelector('[data-ec-empty]');
    const countValue = register.querySelector('[data-ec-count-value]');
    const countLabel = register.querySelector('[data-ec-count-label]');
    const printButton = register.querySelector('[data-ec-print]');
    const exportButton = register.querySelector('[data-ec-export]');
    const pdfList = register.querySelector('[data-ec-row-pdf-list]');
    const pdfMenu = register.querySelector('[data-ec-pdf-menu]');
    const pdfPreview = register.querySelector('[data-ec-card-pdf-preview]');
    const pdfCategories = { preparation: 'Preparation', send: 'Sent Package', received: 'Received Response', legacy: 'Uncategorized' };
    const pdfIcons = { preparation: 'bi-folder2-open', send: 'bi-send-fill', received: 'bi-inbox-fill', legacy: 'bi-file-earmark-pdf' };
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
    const groups = Object.fromEntries(Array.from(scroll.querySelectorAll('[data-ec-records]'),
        group => [group.dataset.ecRecords, group]));
    const drafts = scroll.querySelector('[data-ec-drafts]');
    const draft = drafts.firstElementChild.cloneNode(true);
    const rowSource = register.querySelector('[data-ec-worksheet-rows]');
    const columnFields = {
        customer: 'customer', C: 'description', D: 'assembly_part_number', E: 'affected_part_number',
        F: 'applicability', G: 'applicability_variant', H: 'approval_number', I: 'issue_date', J: 'workorder_number', K: 'notes',
    };
    const searchFields = ['C', 'D', 'E', 'H', 'J'];
    const descriptionOrder = new Intl.Collator('en-CA', { sensitivity: 'base' });
    const normalize = value => value.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
    const stripWorkorderPrefix = value => value.replace(/^wo?\s*(?=\d)/, '');
    const records = new Map();
    const afterImportedRows = Number.MAX_SAFE_INTEGER;
    const compareEntryOrder = (left, right) => (left.sourceRow ?? afterImportedRows) - (right.sourceRow ?? afterImportedRows)
        || (left.addedAt || '').localeCompare(right.addedAt || '') || Number(BigInt(left.id) - BigInt(right.id));
    const rowHeight = parseFloat(getComputedStyle(register).getPropertyValue('--ec-row-height'));
    const overscan = 12;
    let parameters = new URLSearchParams(register.dataset.ecFilterQuery);
    let matchesFilters = buildMatcher(parameters);
    let filterRevision = 0;
    let exporting = false;
    let visibleRows = { CONC: [], RDA: [] };
    let scrollFrame;
    let printing = false;
    let position = JSON.parse(register.dataset.ecPosition || 'null');
    let positionTimer;
    let positionChanged = false;
    let positionWrite = Promise.resolve();
    let lastTop = scroll.scrollTop;
    let lastLeft = scroll.scrollLeft;
    let pdfTrigger;
    let pdfMenuTarget;
    let deletingPdf = false;
    const revisionPanels = new Map();
    const collapsedRevisions = new Set();

    function compareRows(left, right) {
        const [column, direction] = (parameters.get('sort') ?? '').split(':');
        if (column) {
            const leftValue = left.sortValues[column];
            const rightValue = right.sortValues[column];
            const missing = Number(!leftValue) - Number(!rightValue);
            if (missing) return missing;
            const difference = column === 'description' ? descriptionOrder.compare(leftValue, rightValue) : leftValue - rightValue;
            if (difference) return direction === 'desc' ? -difference : difference;
        }
        return compareEntryOrder(left, right);
    }

    function indexRecord(record) {
        record.normalized = Object.fromEntries(Object.entries(columnFields).map(([column, field]) =>
            [column, normalize(record.values[field] || '')]));
        if (record.approvalLabel) record.normalized.H += ' ' + normalize(record.approvalLabel);
        record.sortValues = {
            wo: Number(String(record.values.workorder_number ?? '').match(/\d{1,12}/)?.[0] ?? 0),
            sec: Number(record.values.form_line) || 0,
            description: (record.values.description ?? '').trim(),
        };
        records.set(record.id, record);
        return record;
    }

    function fitColumns() {
        const measure = document.createElement('canvas').getContext('2d');
        if (!measure) return;
        const bodyFont = getComputedStyle(scroll.querySelector('.ec-sheet'));
        const normal = bodyFont.fontWeight + ' ' + bodyFont.fontSize + ' ' + bodyFont.fontFamily;
        const bold = '700 ' + bodyFont.fontSize + ' ' + bodyFont.fontFamily;
        for (const [column, widthProperty, minimum, allowance, maximum = Infinity] of [
            ['C', '--ec-description-width', 164, 19],
            ['D', '--ec-assembly-width', 72, 9],
            ['E', '--ec-part-width', 72, 9],
            ['F', '--ec-applicability-width', 60, 19],
            ['G', '--ec-applicability-variant-width', 60, 19],
            ['H', '--ec-approval-width', 76, 19, 180],
        ]) {
            const field = columnFields[column];
            let contentWidth = 0;
            for (const record of records.values()) {
                const text = column === 'H' && record.approvalLabel
                    ? `${record.values[field] || ''} ${record.approvalLabel}` : record.values[field];
                if (!text) continue;
                const isBold = record.colors?.[field]?.bold ?? record.format?.[column]?.includes('ec-sheet-red-bold');
                measure.font = isBold ? bold : normal;
                contentWidth = Math.max(contentWidth, measure.measureText(text.replace(/\s+/g, ' ').trim()).width);
            }
            const width = Math.min(maximum, Math.max(minimum, Math.ceil(contentWidth + allowance)));
            register.style.setProperty(widthProperty, width + 'px');
        }
    }

    function entryUrl(url, id) {
        return url.replace('__entry__', id);
    }

    function createRow(record) {
        if (record.row) return record.row;
        const { id, values, colors, workorder } = record;
        const row = draft.cloneNode(true);
        delete row.dataset.ecDraft;
        Object.assign(row.dataset, {
            ecEntry: id, ecVersion: record.version, ecStatus: record.status, ecAddedAt: record.addedAt || '',
            ecSourceRow: record.sourceRow ?? '', ecApprovalLabel: record.approvalLabel || '',
            ecRemovesStandaloneProcess: record.removesStandaloneProcess ? '1' : '0',
            ecOrderNew: record.orderNew ? '1' : '0',
            ecScrapped: record.scrapped ? '1' : '0',
            ecUnsentDraft: record.unsentDraft ? '1' : '0',
            ecUpdate: entryUrl(register.dataset.ecRowUpdate, id), ecColors: JSON.stringify(colors || {}),
        });
        for (const cell of row.querySelectorAll('[data-ec-field]')) {
            const { ecField: field, ecSheetColumn: column } = cell.dataset;
            const value = values[field];
            const display = field === 'issue_date' ? value ?? record.issueDateText : value;
            cell.dataset.ecValue = value ?? '';
            if (display !== null && display !== undefined) cell.setAttribute('aria-label', `${cell.getAttribute('aria-label')} ${display}`);
            const cellValue = cell.querySelector('[data-ec-cell-value]');
            cellValue.textContent = display ?? '';
            if (field === 'form_line' && display !== null && display !== undefined && display !== '') {
                cellValue.dataset.ecOpenCard = '';
                cellValue.title = record.orderNew ? 'Repair closed · Order New. Double-click to open EC form' : 'Double-click to open EC form';
            }
            if (field === 'approval_number' && record.approvalLabel) {
                const label = cell.querySelector('[data-ec-approval-label]');
                label.textContent = label.title = record.approvalLabel;
                label.hidden = false;
                cell.setAttribute('aria-label', `${cell.getAttribute('aria-label')} ${record.approvalLabel}`);
            }
            const classes = record.format[column]?.match(/\S+/g);
            if (classes) cell.classList.add(...classes);
            const style = colors?.[field];
            if (style?.background) cell.style.backgroundColor = style.background;
            if (style?.text) cell.style.color = style.text;
            if (typeof style?.bold === 'boolean') cell.style.fontWeight = style.bold ? '700' : '400';
            if (field === 'workorder_number' && workorder) {
                Object.assign(cell.dataset, {
                    ecUploadUrl: entryUrl(register.dataset.ecRowUpload, id), ecUploadWo: workorder.id,
                    ecUploadNumber: workorder.number, ecSavedValue: value ?? '',
                });
                if (workorder.url && display) {
                    const link = document.createElement('a');
                    link.dataset.ecWorkorderLink = '';
                    link.href = workorder.url;
                    link.textContent = display;
                    cellValue.replaceChildren(link);
                }
            }
        }
        record.row = row;
        setupConcessionRow(record);
        renderPdfLinks(record);
        return row;
    }

    function setupConcessionRow(record) {
        if (record.values.type !== 'CONC') return;
        for (const cell of record.row.querySelectorAll('[data-ec-field="description"], [data-ec-field="affected_part_number"]')) {
            cell.dataset.ecProcesses = entryUrl(register.dataset.ecRowProcesses, record.id);
            cell.setAttribute('aria-haspopup', 'dialog');
            cell.title = 'Double-click to view Part Processes';
        }
        for (const button of record.row.querySelectorAll('.ec-revision-toggle')) button.remove();
        const controls = [['form_line', 'history'], ['form_line', 'add']];
        if (record.workorder && record.values.workorder_number) {
            controls.push(['workorder_number', 'history'], ['workorder_number', 'add']);
        }
        for (const [field, action] of controls) {
            if ((record.orderNew || record.scrapped) && action === 'add') continue;
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'ec-revision-toggle';
            button.dataset.ecRevisions = record.id;
            button.dataset.ecRevisionAction = action;
            record.row.querySelector(`[data-ec-field="${field}"]`).append(button);
        }
        updateRevisionToggle(record);
    }

    function updateRevisionToggle(record) {
        if (!record?.row || record.values.type !== 'CONC') return;
        const expanded = revisionPanels.has(record.id);
        const status = record.revisionWaiting ? ', awaiting reply' : '';
        const description = record.values.description?.trim();
        const workorder = record.values.workorder_number?.trim();
        const sec = `Sec ${record.values.form_line || '—'}`;
        for (const button of record.row.querySelectorAll('[data-ec-revision-action]')) {
            const workorderSuffix = workorder && button.parentElement.dataset.ecField === 'workorder_number' ? ` (${workorder})` : '';
            if (button.dataset.ecRevisionAction === 'add') {
                button.textContent = '+';
                button.title = `Add revision for ${description || workorder || sec}${description ? workorderSuffix : ''}`;
            } else {
                button.hidden = !expanded && !record.revisionCount;
                button.textContent = expanded ? '▾' : '▸';
                button.title = `${expanded ? 'Hide' : 'Show'} revisions for ${sec}${workorderSuffix} (${record.revisionCount}${status})`;
                button.setAttribute('aria-expanded', String(expanded));
            }
            button.setAttribute('aria-label', button.title);
        }
    }

    async function displayRevisions(panel, response, savedForm) {
        const contents = document.createElement('template');
        contents.innerHTML = await response.text();
        const details = contents.content.querySelector('[data-ec-revisions-content]');
        if (!response.ok || !details) throw new Error('Revisions could not be loaded.');
        panel.draftTemplate = details.querySelector('[data-ec-revision-draft]')?.cloneNode(true);
        const pending = panel.rows.flatMap(row => {
            const form = row.querySelector('[data-ec-revision-dirty]');
            return form && form.id !== savedForm ? [[form.id, row]] : [];
        });
        const byForm = new Map(pending);
        panel.rows = Array.from(details.tBodies[0].rows, row => {
            const draftRow = byForm.get(row.querySelector('form')?.id);
            if (draftRow) return draftRow;
            const cell = row.querySelector('[data-ec-revision-documents]');
            if (cell) renderRevisionPdfLinks(cell);
            return row;
        });
        const record = records.get(panel.id);
        if (!record || revisionPanels.get(panel.id) !== panel) return;
        record.revisionCount = Number(details.dataset.count);
        record.revisionWaiting = details.dataset.waiting === '1';
        if (!record.revisionCount && !panel.adding) revisionPanels.delete(panel.id);
        updateRevisionToggle(record);
    }

    function revealRevisionDraft(panel) {
        const row = panel.rows.find(item => item.hasAttribute('data-ec-revision-draft'));
        if (row) row.hidden = false;
        renderWindow(panel.id);
        row?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        row?.querySelector('[name="sent_on"]')?.focus({ preventScroll: true });
    }

    function dismissRevisionDraft(panel, draftRow, entry) {
        if (draftRow) {
            draftRow.querySelector('[data-ec-revision-form]').reset();
            const blank = panel.draftTemplate.cloneNode(true);
            renderRevisionPdfLinks(blank.querySelector('[data-ec-revision-documents]'));
            panel.rows[panel.rows.indexOf(draftRow)] = blank;
        }

        panel.adding = false;
        const record = records.get(panel.id);
        if (!record?.revisionCount) {
            revisionPanels.delete(panel.id);
            updateRevisionToggle(record);
        }
        renderWindow(entry);
    }

    scroll.addEventListener('click', async event => {
        const row = event.target.closest('[data-ec-entry], [data-ec-draft]');
        if (!row) return;
        const panel = Array.from(revisionPanels.values()).find(item => item.adding);
        const entry = row?.dataset.ecEntry;
        if (!panel || entry === panel.id || event.target.closest('[data-ec-revision-action="history"]')) return;
        const addingElsewhere = event.target.closest('[data-ec-revision-action="add"]');
        if (panel.saving || panel.confirmingDraft) {
            if (addingElsewhere) event.stopPropagation();
            return;
        }

        const draftRow = panel.rows.find(row => row.hasAttribute('data-ec-revision-draft'));
        if (draftRow) {
            const form = draftRow.querySelector('[data-ec-revision-form]');
            const fields = draftRow.querySelectorAll('.ec-revision-input, input[type="file"], [name="approval_choice"]');
            const hasData = Array.from(fields).some(field => field.type === 'file' ? field.files.length > 0
                : field.validity.badInput || field.value.trim() !== '');
            if (hasData) {
                if (!addingElsewhere && event.target.closest('a, button, input, select, textarea, [contenteditable]')) return;
                if (addingElsewhere) event.stopPropagation();
                const label = draftRow.querySelector('[data-ec-revision-pdf]').dataset.ecRevisionPdf;
                panel.confirmingDraft = true;
                try {
                    const save = await window.confirmDialog?.({
                        title: 'Save EC revision?',
                        message: `Save changes to ${label}? Cancel discards this draft.`,
                        highlightText: label,
                        okText: 'Save',
                        cancelText: 'Keep editing',
                        discardText: 'Cancel',
                    });
                    if (revisionPanels.get(panel.id) !== panel || panel.saving || !form.isConnected) return;
                    if (save === 'discard') {
                        dismissRevisionDraft(panel, draftRow, entry);
                        scroll.querySelector('.ec-cell-selected')?.focus({ preventScroll: true });
                    } else if (save === true) form.requestSubmit(form.querySelector('.ec-revision-save'));
                    else form.elements.sent_on.focus({ preventScroll: true });
                } finally {
                    panel.confirmingDraft = false;
                }
                return;
            }
        }
        dismissRevisionDraft(panel, draftRow, entry);
    }, { capture: true });

    register.addEventListener('click', async event => {
        const button = event.target.closest('[data-ec-revisions]');
        if (!button) return;
        const id = button.dataset.ecRevisions;
        const adding = button.dataset.ecRevisionAction === 'add';
        const sourceField = button.parentElement.dataset.ecField;
        const previous = revisionPanels.get(id);
        if (previous?.saving || previous?.confirmingDraft) return;
        if (previous && adding && !previous.failed) {
            previous.adding = true;
            previous.sourceField = sourceField;
            revealRevisionDraft(previous);
            return;
        }
        if (previous?.rows.some(row => row.querySelector('[data-ec-revision-dirty]'))) {
            const discard = await window.confirmDialog?.({
                title: 'Close revisions?',
                message: 'Unsaved revision changes will be discarded.',
                okText: 'Discard changes',
                danger: true,
            });
            if (!discard || revisionPanels.get(id) !== previous || previous.saving) return;
        }
        if (previous && !adding) {
            revisionPanels.delete(id);
            collapsedRevisions.add(id);
            updateRevisionToggle(records.get(id));
            renderWindow(id);
            if (button.hidden) {
                button.parentElement.querySelector('[data-ec-revision-action="add"]')?.focus({ preventScroll: true });
            }
            return;
        }

        collapsedRevisions.delete(id);
        loadRevisions(id, adding, sourceField);
        renderWindow(id);
    });

    async function loadRevisions(id, adding = false, sourceField = 'form_line') {
        const row = document.createElement('tr');
        row.className = 'ec-revision-row';
        const cell = row.insertCell();
        cell.colSpan = draft.cells.length;
        cell.textContent = 'Loading revisions…';
        const panel = { id, rows: [row], adding, sourceField, saving: false, loading: true };
        revisionPanels.set(id, panel);
        updateRevisionToggle(records.get(id));
        try {
            const response = await fetch(entryUrl(register.dataset.ecRowRevisions, id), { spinner: false });
            if (revisionPanels.get(id) !== panel) return;
            await displayRevisions(panel, response);
            panel.loading = false;
            if (revisionPanels.get(id) !== panel) return scheduleWindow();
            if (panel.adding) revealRevisionDraft(panel);
            else scheduleWindow();
        } catch (error) {
            panel.loading = false;
            panel.failed = true;
            panel.adding = false;
            cell.textContent = error.message;
            scheduleWindow();
        }
    }

    for (const eventName of ['input', 'change']) {
        register.addEventListener(eventName, event => {
            const form = event.target.form;
            if (!form?.hasAttribute('data-ec-revision-form')) return;
            form.dataset.ecRevisionDirty = '';
            form.querySelector('.ec-revision-save').hidden = false;
            form.querySelector('[data-ec-revision-saved]').hidden = true;
        });
    }

    register.addEventListener('change', event => {
        if (!event.target.matches('input[type="file"]')) return;
        const cell = event.target.closest('[data-ec-revision-documents]');
        if (cell) updateRevisionPdfAdd(cell);
    });

    register.addEventListener('submit', async event => {
        const form = event.target.closest('[data-ec-revision-form]');
        if (!form) return;
        event.preventDefault();
        const row = form.closest('tr');
        const panel = revisionPanels.get(row.querySelector('[data-ec-revision-documents]').dataset.ecEntryId);
        if (!panel || panel.saving || !panel.rows.includes(row)) return;
        const error = form.querySelector('[data-ec-revision-error]');
        const submit = event.submitter ?? form.querySelector('button[type="submit"]');
        if (!submit || submit.hidden) return;
        const deleteUrl = submit.dataset.ecRevisionDelete;
        error.textContent = error.title = '';
        panel.saving = submit.disabled = true;
        if (!deleteUrl) submit.textContent = 'Saving…';
        try {
            let response;
            if (deleteUrl) {
                const pdfCount = Number(submit.dataset.ecRevisionPdfCount);
                response = await window.ecDeleteRevision(submit, form.elements.version.value, pdfCount, csrfToken,
                    form.hasAttribute('data-ec-revision-dirty'));
                if (!response) return;
            } else {
                response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' } });
            }
            if (!response.ok) {
                const result = await response.json().catch(() => ({}));
                throw new Error(result.message || (deleteUrl ? 'The revision could not be deleted.' : 'The revision could not be saved.'));
            }
            await displayRevisions(panel, response, form.id);
            const warning = response.headers.get('X-EC-PDF-Warning');
            if (warning) {
                register.querySelector('[data-ec-sheet-status]').textContent = warning;
                window.showNotification?.(warning, 'warning');
            }
            panel.adding = panel.rows.some(row => row.hasAttribute('data-ec-revision-draft') && !row.hidden);
            if (!panel.adding && !records.get(panel.id)?.revisionCount) {
                revisionPanels.delete(panel.id);
                updateRevisionToggle(records.get(panel.id));
            }
            drawRows(matchesFilters, panel.id);
            const source = records.get(panel.id)?.row?.querySelector(`[data-ec-field="${panel.sourceField}"] [data-ec-revision-action="add"]`);
            source?.focus({ preventScroll: true });
            const prompt = response.headers.get('X-EC-Scrap');
            if (prompt) window.showNotification?.(JSON.parse(decodeURIComponent(prompt)).blocked || 'Decision saved. Open the revision card to review Scrap Part.', 'warning');
        } catch (failure) {
            error.textContent = error.title = failure.message;
        } finally {
            panel.saving = submit.disabled = false;
            if (!deleteUrl) submit.textContent = 'Save';
        }
    });

    function pdfLink(documentInfo, text, entry) {
        const link = document.createElement('a');
        link.href = documentInfo.url;
        link.target = '_blank';
        link.rel = 'noopener';
        link.textContent = text;
        link.title = documentInfo.displayName || documentInfo.originalName || documentInfo.name;
        if (documentInfo.downloadUrl) link.dataset.ecCardPdf = documentInfo.downloadUrl;
        link.dataset.ecPdfName = link.title;
        link.dataset.ecDocumentId = documentInfo.id;
        link.dataset.ecEntryId = entry;
        return link;
    }

    function closePdfList(restoreFocus = false) {
        if (!pdfTrigger) return;
        const trigger = pdfTrigger;
        pdfTrigger = null;
        pdfList.hidden = true;
        trigger.setAttribute('aria-expanded', 'false');
        if (restoreFocus && trigger.isConnected) trigger.focus({ preventScroll: true });
    }

    function groupFiles(documents, group) {
        return documents.filter(pdf => pdf.direction === group);
    }

    function renderPdfLinks(record) {
        const cell = record.row?.querySelector('[data-ec-attachments]');
        if (!cell) return;
        const addLabel = record.workorder ? `Add PDFs to Sec ${record.values.form_line || '—'} (W ${record.workorder.number})` : '';
        renderPdfControls(cell, record.documents ?? [], record.id, addLabel);
    }

    function renderRevisionPdfLinks(cell) {
        const { ecRevisionDocuments, ecEntryId, ecRevisionPdf } = cell.dataset;
        renderPdfControls(cell, JSON.parse(ecRevisionDocuments), ecEntryId, ecRevisionPdf ? `Add PDFs to ${ecRevisionPdf}` : '');
        updateRevisionPdfAdd(cell);
    }

    function updateRevisionPdfAdd(cell) {
        const add = cell.querySelector('[data-ec-pdf-add]');
        if (!add) return;
        const count = Array.from(cell.querySelectorAll('input[type="file"]')).reduce((total, input) => total + input.files.length, 0);
        const label = `Add PDFs to ${cell.dataset.ecRevisionPdf}`;
        add.title = count ? `${label} · ${count} selected. Save the revision to upload.` : label;
        add.setAttribute('aria-label', add.title);
        add.toggleAttribute('data-ec-pdf-staged', count > 0);
    }

    function renderPdfControls(cell, documents, entry, addLabel) {
        if (pdfTrigger && cell.contains(pdfTrigger)) closePdfList();
        cell.querySelector('.ec-row-pdf-actions')?.remove();
        if (!documents.length && !addLabel) return;

        const controls = document.createElement('span');
        controls.className = 'ec-row-pdf-actions';
        for (const group of Object.keys(pdfCategories)) {
            const files = groupFiles(documents, group);
            if (!files.length) continue;
            const single = files.length === 1 && group !== 'legacy';
            const control = single ? pdfLink(files[0], '', entry) : document.createElement('button');
            const icon = document.createElement('i');
            icon.className = `bi ${pdfIcons[group]}`;
            icon.setAttribute('aria-hidden', 'true');
            control.append(icon);
            const label = `${pdfCategories[group]} PDF`;
            if (single) {
                control.title = `${label} · ${control.title}`;
            } else {
                control.type = 'button';
                control.title = `${label}s (${files.length})`;
                control.setAttribute('aria-expanded', 'false');
                control.setAttribute('aria-controls', pdfList.id);
                control.dataset.ecPdfGroup = group;
            }
            if (files.length > 1) {
                const count = document.createElement('span');
                count.className = 'ec-row-pdf-count';
                count.textContent = files.length > 99 ? '99+' : String(files.length);
                count.setAttribute('aria-hidden', 'true');
                control.append(count);
            }
            control.setAttribute('aria-label', control.title);
            control.className = 'ec-row-pdf-control';
            control.dataset.direction = group;
            controls.append(control);
        }
        if (addLabel) {
            const add = document.createElement('button');
            add.type = 'button';
            add.className = 'ec-row-pdf-control ec-row-pdf-add';
            add.dataset.ecPdfAdd = '';
            add.title = addLabel;
            add.setAttribute('aria-label', add.title);
            const icon = document.createElement('i');
            icon.className = 'bi bi-paperclip';
            icon.setAttribute('aria-hidden', 'true');
            add.append(icon);
            controls.append(add);
        }
        cell.append(controls);
    }

    scroll.addEventListener('click', event => {
        const trigger = event.target.closest('[data-ec-pdf-group]');
        if (!trigger) return;
        if (pdfTrigger === trigger) closePdfList(true);
        else openPdfList(trigger);
    });

    function pdfSource(control) {
        const trigger = pdfList.contains(control) ? pdfTrigger : control;
        const revisionCell = trigger?.closest('[data-ec-revision-documents]');
        if (revisionCell) {
            return { revisionCell, entry: revisionCell.dataset.ecEntryId, documents: JSON.parse(revisionCell.dataset.ecRevisionDocuments) };
        }
        const entry = trigger?.dataset.ecEntryId ?? trigger?.closest('[data-ec-entry]')?.dataset.ecEntry;
        const record = records.get(entry);
        return { record, entry, documents: record?.documents ?? [] };
    }

    function openPdfList(trigger) {
        closePdfList();
        const { revisionCell, entry, documents } = pdfSource(trigger);
        const files = groupFiles(documents, trigger.dataset.ecPdfGroup);
        if (!files.length) return;
        pdfList.replaceChildren(...files.map(pdf => {
            const link = pdfLink(pdf, pdf.displayName || pdf.originalName || pdf.name, entry);
            const category = revisionCell ? pdf.category : (pdf.direction === 'legacy' ? pdfCategories.legacy : null);
            const details = [category, pdf.date].filter(Boolean).join(' · ');
            if (details) {
                const meta = document.createElement('small');
                meta.textContent = details;
                link.append(meta);
            }
            if (revisionCell || pdf.direction !== 'legacy') return link;

            const item = document.createElement('div');
            item.className = 'ec-row-pdf-item';
            item.dataset.ecEntryId = entry;
            item.dataset.ecDocumentId = pdf.id;
            const actions = document.createElement('div');
            actions.className = 'ec-row-pdf-categories';
            for (const group of ['preparation', 'send', 'received']) {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-outline-secondary btn-sm';
                button.dataset.ecAssignCategory = group;
                button.textContent = pdfCategories[group];
                button.setAttribute('aria-label', `Mark ${pdf.displayName || pdf.originalName || pdf.name} as ${pdfCategories[group]}`);
                actions.append(button);
            }
            item.append(link, actions);
            return item;
        }));
        pdfTrigger = trigger;
        trigger.setAttribute('aria-expanded', 'true');
        pdfList.hidden = false;
        const bounds = trigger.getBoundingClientRect();
        const left = Math.max(4, Math.min(bounds.left, window.innerWidth - pdfList.offsetWidth - 4));
        const below = bounds.bottom + 4;
        const top = below + pdfList.offsetHeight <= window.innerHeight - 4 ? below : Math.max(4, bounds.top - pdfList.offsetHeight - 4);
        pdfList.style.left = `${left}px`;
        pdfList.style.top = `${top}px`;
        pdfList.querySelector('a')?.focus({ preventScroll: true });
    }
    pdfList.addEventListener('click', async event => {
        const button = event.target.closest('[data-ec-assign-category]');
        const item = button?.closest('[data-ec-document-id]');
        if (!item || item.hasAttribute('aria-busy')) return;
        const { ecEntryId, ecDocumentId } = item.dataset;
        const direction = button.dataset.ecAssignCategory;
        const url = entryUrl(register.dataset.ecDocumentCategory, ecEntryId).replace('__document__', ecDocumentId);
        item.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, {
                method: 'PATCH',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({ direction }),
            });
            const result = await response.json().catch(() => null);
            if (!response.ok || !result) throw new Error(result?.message || 'The PDF category could not be saved.');
            updateDocuments(ecEntryId, [result], result.correspondence);
            window.showNotification?.(`PDF marked as ${pdfCategories[direction]}.`, 'success');
        } catch (error) {
            window.showNotification?.(error.message, 'error');
        } finally {
            item.removeAttribute('aria-busy');
        }
    });
    document.addEventListener('pointerdown', event => {
        if (pdfPreview?.open || pdfMenu?.contains(event.target)) return;
        closePdfMenu();
        if (!pdfList.contains(event.target) && !pdfTrigger?.contains(event.target)) closePdfList();
    });
    pdfList.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        event.preventDefault();
        closePdfList(true);
    });
    pdfList.addEventListener('focusout', event => {
        if (!pdfPreview?.open && event.relatedTarget !== pdfTrigger && !pdfList.contains(event.relatedTarget)
            && !pdfMenu?.contains(event.relatedTarget)) closePdfList();
    });

    function closePdfMenu(restoreFocus = false) {
        if (!pdfMenuTarget) return;
        const { control } = pdfMenuTarget;
        pdfMenuTarget = null;
        pdfMenu.hidden = true;
        if (restoreFocus && control.isConnected) control.focus({ preventScroll: true });
    }

    function openPdfMenu(event, fromKeyboard = false) {
        const control = event.target.closest('a[data-ec-document-id], [data-ec-pdf-group]');
        if (!control || deletingPdf) return;
        const { revisionCell, record, documents } = pdfSource(control);
        if (!record && !revisionCell) return;
        const { ecDocumentId: documentId, ecPdfGroup: group } = control.dataset;
        event.preventDefault();
        closePdfMenu();
        if (group) {
            openPdfList(control);
            return;
        }
        const pdf = documents.find(item => String(item.id) === documentId);
        if (!pdf) return;

        pdfMenuTarget = { control, record, pdf, revisionCell };
        const bounds = control.getBoundingClientRect();
        window.EcPdfActions.show(pdfMenu, pdf.direction,
            fromKeyboard ? bounds.left : event.clientX, fromKeyboard ? bounds.bottom : event.clientY, pdf.linked);
    }

    function updateRevisionPdf(cell, form, pdfId, change) {
        const { action, result } = change;
        const group = cell.contains(pdfTrigger) ? pdfTrigger.dataset.ecPdfGroup : null;
        const documents = JSON.parse(cell.dataset.ecRevisionDocuments)
            .filter(pdf => action !== 'delete' || pdf.id !== pdfId)
            .map(pdf => pdf.id === pdfId ? { ...pdf, ...result, category: pdfCategories[result.direction] } : pdf);
        cell.dataset.ecRevisionDocuments = JSON.stringify(documents);
        form.elements.version.value = result.version;
        form.querySelector('[data-ec-revision-delete]').dataset.ecRevisionPdfCount = documents.length;
        renderRevisionPdfLinks(cell);
        if (!cell.isConnected) return;
        const trigger = group && cell.querySelector(`[data-ec-pdf-group="${group}"]`);
        if (trigger) openPdfList(trigger);
        else (cell.querySelector(`[data-direction="${group}"]`) ?? cell.querySelector('[data-ec-pdf-add]'))?.focus({ preventScroll: true });
    }

    if (pdfMenu) {
        register.addEventListener('contextmenu', openPdfMenu);
        register.addEventListener('keydown', event => {
            if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) openPdfMenu(event, true);
        });
        pdfMenu.addEventListener('keydown', event => {
            if (event.key !== 'Escape' && event.key !== 'Tab') return;
            if (event.key === 'Escape') event.preventDefault();
            closePdfMenu(true);
        });
        pdfMenu.addEventListener('click', async event => {
            const button = event.target.closest('[data-action]');
            if (!button || !pdfMenuTarget || deletingPdf) return;
            const { control, record, pdf, revisionCell } = pdfMenuTarget;
            const revision = revisionCell?.closest('tr');
            const form = revision?.querySelector('[data-ec-revision-form]');
            const panel = revisionCell ? revisionPanels.get(revisionCell.dataset.ecEntryId) : null;
            closePdfMenu(true);
            if (revisionCell && (!panel?.rows.includes(revision) || panel.saving || !form)) return;
            deletingPdf = true;
            if (panel) panel.saving = true;
            try {
                const change = await window.EcPdfActions.perform(button, {
                    name: pdf.displayName || pdf.originalName || pdf.name, link: control, token: csrfToken,
                    version: form?.elements.version.value,
                    target: revisionCell?.dataset.ecRevisionPdf || 'the EC register',
                    url: form ? pdf.deleteUrl : entryUrl(register.dataset.ecDocumentDelete, record.id).replace('__document__', pdf.id),
                });
                if (!change) return;
                if (form) {
                    updateRevisionPdf(revisionCell, form, pdf.id, change);
                } else if (change.action === 'delete') {
                    record.documents = record.documents.filter(document => document.id !== pdf.id);
                    refreshDocumentRow(record, change.result.correspondence);
                } else {
                    updateDocuments(String(record.id), [change.result], change.result.correspondence);
                }
                window.showNotification?.(change.notice, 'success');
            } catch (error) {
                window.showNotification?.(error.message, 'error');
            } finally {
                deletingPdf = false;
                if (panel) panel.saving = false;
            }
        });
    }

    function buildMatcher(params, ignoreColumn) {
        const customer = params.get('customer');
        const status = params.get('status');
        const receivedOnly = params.get('received') === '1';
        const waitingOnly = !receivedOnly && params.get('waiting') === '1';
        const type = params.get('type');
        const applicability = normalize(params.get('applicability') || '');
        const term = normalize((params.get('q') || '').trim());
        const number = stripWorkorderPrefix(term);
        const ranges = [
            ['issueDate', params.get('from'), params.get('to')],
            ['sentOn', params.get('sent_from'), params.get('sent_to')],
        ].filter(([, from, to]) => from || to);
        const searches = [];
        const choices = [];
        for (const column of Object.keys(columnFields)) {
            const text = normalize((params.get(`text[${column}]`) || '').trim());
            if (text) searches.push([column, column === 'J' ? stripWorkorderPrefix(text) : text]);
            const selection = params.get(`columns[${column}]`);
            if (selection && column !== ignoreColumn) {
                choices.push([column, selection[0] === 'x', new Set(selection.slice(1).split(','))]);
            }
        }
        return record => {
            const { values, normalized, ids } = record;
            if (customer && String(record.customerId) !== customer) return false;
            if (status && record.status !== status) return false;
            const received = record.correspondence === 'received';
            if (receivedOnly && !received) return false;
            if (waitingOnly && !record.revisionWaiting && (received || record.status === 'not_required' || !record.sentOn || record.issueDate || record.issueDateText?.trim())) return false;
            if (type && values.type !== type) return false;
            if (applicability && normalized.F !== applicability) return false;
            if (term && !searchFields.some(column => normalized[column].includes(term)) && !normalized.J.includes(number)) return false;
            for (const [column, text] of searches) {
                if (!normalized[column].includes(text)) return false;
            }
            for (const [column, exclude, selected] of choices) {
                const selectedValue = selected.has(ids[column]) || (column === 'J' && selected.has(ids.JRaw));
                if (selectedValue === exclude) return false;
            }
            for (const [field, from, to] of ranges) {
                const date = record[field];
                if (!date || (from && date < from) || (to && date > to)) return false;
            }
            return true;
        };
    }

    function columnOptions(column, search, limit) {
        const matches = buildMatcher(parameters, column);
        const term = normalize(search);
        const unique = new Map();
        for (const record of records.values()) {
            if (record.normalized[column].includes(term) && matches(record)) {
                unique.set(record.ids[column], record.values[columnFields[column]] || '');
            }
        }
        const sorted = [...unique].sort(([, left], [, right]) => left < right ? -1 : Number(left > right));
        return {
            values: sorted.slice(0, limit).map(([id, label]) => ({ id, label })),
            more: sorted.length > limit,
        };
    }

    function setCount(total) {
        countValue.textContent = total.toLocaleString('en-CA');
        countLabel.textContent = total === 1 ? 'record' : 'records';
        empty.hidden = total > 0;
    }

    function insertRow(row) {
        const { ecEntry: id, ecVersion: version, ecStatus: status, ecCustomerId: customerId, ecIssueDate: issueDate,
            ecIssueDateText: issueDateText, ecSentOn: sentOn, ecAddedAt: addedAt, ecSourceRow, ecFilterIds,
            ecCorrespondence: correspondence, ecDocuments, ecApprovalLabel: approvalLabel,
            ecRevisionCount, ecRevisionWaiting } = row.dataset;
        const values = Object.fromEntries(Array.from(row.querySelectorAll('[data-ec-field]'),
            cell => [cell.dataset.ecField, cell.dataset.ecValue]));
        const workorderCell = row.querySelector('[data-ec-field="workorder_number"]');
        const { ecUploadWo, ecUploadNumber } = workorderCell.dataset;
        const workorder = ecUploadWo ? {
            id: ecUploadWo, number: ecUploadNumber, url: workorderCell.querySelector('[data-ec-workorder-link]')?.href,
        } : null;
        records.get(id)?.row?.remove();
        const sourceRow = ecSourceRow ? Number(ecSourceRow) : null;
        const record = indexRecord({ id, version, status, customerId, issueDate, issueDateText, sentOn, sourceRow, addedAt, row, values, workorder, approvalLabel,
            revisionCount: Number(ecRevisionCount), revisionWaiting: ecRevisionWaiting === '1', orderNew: row.dataset.ecOrderNew === '1',
            scrapped: row.dataset.ecScrapped === '1',
            unsentDraft: row.dataset.ecUnsentDraft === '1',
            ids: JSON.parse(ecFilterIds), correspondence, documents: JSON.parse(ecDocuments || '[]') });
        record.colors = JSON.parse(row.dataset.ecColors || '{}');
        record.format = Object.fromEntries(Object.entries(columnFields).map(([column, field]) =>
            [column, row.querySelector('[data-ec-field="' + field + '"]')?.className]));
        fitColumns();
        setupConcessionRow(record);
        renderPdfLinks(record);
        const visible = matchesFilters(record);
        drawRows(matchesFilters, visible ? id : undefined);
        return visible;
    }

    async function refreshEntry(id) {
        const response = await fetch(entryUrl(register.dataset.ecRowRefresh, id), { headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error('The EC row could not be refreshed.');
        const result = await response.json();
        const contents = document.createElement('template');
        contents.innerHTML = `<table><tbody>${result.row}</tbody></table>`;
        const row = contents.content.querySelector('[data-ec-entry]');
        if (row?.dataset.ecEntry !== id) throw new Error('The EC row could not be refreshed.');
        const panel = revisionPanels.get(id);
        if (!panel?.saving && !panel?.adding && !panel?.rows.some(item => item.querySelector('[data-ec-revision-dirty]'))) {
            revisionPanels.delete(id);
            collapsedRevisions.delete(id);
        }
        insertRow(row);
        register.ecInline?.selectRow(id);
    }

    function removeRow(id) {
        revisionPanels.delete(id);
        collapsedRevisions.delete(id);
        records.get(id)?.row?.remove();
        records.delete(id);
        fitColumns();
        drawRows(matchesFilters);
    }

    function updateDocuments(id, uploaded, correspondence, approval) {
        const record = records.get(id);
        if (!record || !uploaded.length) return;
        const documents = new Map((record.documents ?? []).map(pdf => [pdf.id, pdf]));
        for (const pdf of uploaded) documents.set(pdf.id, pdf);
        record.documents = [...documents.values()];
        if (approval) {
            record.values.approval_number = approval.number;
            record.ids.H = approval.filterId;
            record.version = approval.version;
            record.status = approval.status;
            record.approvalLabel = approval.label;
            record.row?.remove();
            delete record.row;
            indexRecord(record);
            fitColumns();
            if (correspondence !== undefined) record.correspondence = correspondence;
            drawRows(matchesFilters);
            register.ecInline?.refreshGridFocus();
        } else {
            refreshDocumentRow(record, correspondence);
        }
    }

    function refreshDocumentRow(record, correspondence) {
        renderPdfLinks(record);
        if (correspondence === undefined || record.correspondence === correspondence) return;
        record.correspondence = correspondence;
        if (record.row) record.row.dataset.ecCorrespondence = correspondence ?? '';
        drawRows(matchesFilters);
        register.ecInline?.refreshGridFocus();
    }

    function drawRows(matches, force) {
        visibleRows = { CONC: [], RDA: [] };
        for (const record of records.values()) {
            if (matches(record)) visibleRows[record.values.type].push(record);
        }
        for (const rows of Object.values(visibleRows)) {
            rows.sort(compareRows);
        }
        setCount(visibleRows.CONC.length + visibleRows.RDA.length);
        renderWindow(force);
        scheduleWindow();
    }

    function capturePosition() {
        if (printing || (scroll.scrollTop === lastTop && scroll.scrollLeft === lastLeft)) return;
        lastTop = scroll.scrollTop;
        lastLeft = scroll.scrollLeft;
        if (!visibleRows.CONC.length && !visibleRows.RDA.length) return;

        position = { top: lastTop, left: lastLeft, id: null, offset: 0 };
        const headerBottom = headings.getBoundingClientRect().bottom;
        const viewportBottom = scroll.getBoundingClientRect().top + scroll.clientTop + scroll.clientHeight;
        for (const [type, group] of Object.entries(groups)) {
            const { top } = group.getBoundingClientRect();
            const offsets = rowOffsets(visibleRows[type]);
            const index = Math.max(0, indexAt(headerBottom - top, offsets));
            const row = visibleRows[type][index];
            if (row && top + rowOffset(index, offsets) < viewportBottom) {
                position.id = row.id;
                position.offset = top + rowOffset(index, offsets) - headerBottom;
                break;
            }
        }
        positionChanged = true;
    }

    function restorePosition() {
        if (!position) return;
        const anchor = records.get(position.id);
        const type = anchor?.values.type;
        const rows = visibleRows[type];
        if (rows?.length) {
            const next = rows.findIndex(row => compareRows(row, anchor) >= 0);
            const index = next < 0 ? rows.length - 1 : next;
            const rowTop = groups[type].getBoundingClientRect().top + rowOffset(index, rowOffsets(rows));
            scroll.scrollTop += rowTop - headings.getBoundingClientRect().bottom - (Number(position.offset) || 0);
        } else {
            scroll.scrollTop = visibleRows.CONC.length || visibleRows.RDA.length ? Number(position.top) || 0 : 0;
        }
        scroll.scrollLeft = Number(position.left) || 0;
        lastTop = scroll.scrollTop;
        lastLeft = scroll.scrollLeft;
        renderWindow();
    }

    function returnLocation(row) {
        const url = new URL(register.dataset.ecRegisterUrl);
        url.search = parameters.toString();
        const offset = row.getBoundingClientRect().top - headings.getBoundingClientRect().bottom;
        url.searchParams.set('worksheet_position', [row.dataset.ecEntry, Math.round(scroll.scrollTop),
            Math.round(scroll.scrollLeft), Math.round(offset)].join(','));
        return url;
    }

    function savePosition() {
        clearTimeout(positionTimer);
        capturePosition();
        if (!positionChanged) return;
        positionChanged = false;
        const snapshot = position;
        positionWrite = positionWrite.then(() => window.UserUiSettings?.set(register.dataset.ecCorrespondenceScope,
            'position', snapshot, { keepalive: true, spinner: false }));
    }

    function spacer(rows) {
        const row = document.createElement('tr');
        row.className = 'ec-sheet-spacer';
        row.setAttribute('aria-hidden', 'true');
        const cell = row.insertCell();
        cell.colSpan = draft.cells.length;
        cell.style.height = `${rows * rowHeight}px`;
        return row;
    }

    // Reserve space for all saved revisions, but fetch editable rows only near the viewport.
    function rowOffsets(rows) {
        const offsets = [0];
        for (const record of rows) {
            let count = 0;
            if (!printing && record.values.type === 'CONC' && !collapsedRevisions.has(record.id)) {
                const panel = revisionPanels.get(record.id);
                count = panel && !panel.loading ? panel.rows.filter(row => !row.hidden).length
                    : Math.max(panel ? 1 : 0, record.revisionCount || 0);
            }
            offsets.push(offsets[offsets.length - 1] + 1 + count);
        }
        return offsets;
    }

    function rowOffset(index, offsets) {
        return offsets[index] * rowHeight;
    }

    function indexAt(offset, offsets) {
        let low = 0, high = offsets.length;
        while (low < high) {
            const mid = (low + high) >>> 1;
            if (rowOffset(mid, offsets) <= offset) low = mid + 1;
            else high = mid;
        }
        return low - 1;
    }

    function renderWindow(force) {
        const viewport = scroll.getBoundingClientRect();
        const selectedRow = scroll.querySelector('.ec-cell-selected')?.parentElement;
        const layouts = Object.entries(groups).map(([type, group]) => [type, group, group.getBoundingClientRect().top]);
        for (const [type, group, top] of layouts) {
            const rows = visibleRows[type];
            const offsets = rowOffsets(rows);
            const start = printing ? 0 : Math.max(0, indexAt(viewport.top - top, offsets) - overscan);
            const end = printing ? rows.length : Math.max(start, Math.min(rows.length, indexAt(viewport.bottom - top, offsets) + overscan + 1));
            const indices = rows.slice(start, end).map((_, index) => start + index);
            const active = document.activeElement?.closest('.ec-revision-row')?.querySelector('[data-ec-revision-documents]');
            for (const pinned of [selectedRow?.dataset.ecEntry, active?.dataset.ecEntryId, force]) {
                if (!pinned) continue;
                const index = rows.findIndex(record => record.id === pinned);
                if (index >= 0 && !indices.includes(index)) indices.push(index);
            }
            indices.sort((left, right) => left - right);
            const nodes = [];
            let previous = -1;
            for (const index of indices) {
                const gap = offsets[index] - offsets[previous + 1];
                if (gap > 0) nodes.push(spacer(gap));
                const record = rows[index];
                nodes.push(createRow(record));
                const count = offsets[index + 1] - offsets[index] - 1;
                if (count) {
                    if (!revisionPanels.has(record.id)) loadRevisions(record.id);
                    const panel = revisionPanels.get(record.id);
                    nodes.push(...panel.rows.filter(row => !row.hidden));
                    if (panel.loading && count > 1) nodes.push(spacer(count - 1));
                }
                previous = index;
            }
            const trailing = offsets[rows.length] - offsets[previous + 1];
            if (trailing > 0) nodes.push(spacer(trailing));

            // Keep the focused cell attached when its row is still part of the window.
            const wanted = new Set(nodes);
            for (const child of Array.from(group.children)) if (!wanted.has(child)) child.remove();
            let cursor = group.firstElementChild;
            for (const node of nodes) {
                if (node === cursor) cursor = cursor.nextElementSibling;
                else group.insertBefore(node, cursor);
            }
        }
        if (pdfTrigger && !pdfTrigger.isConnected) closePdfList();
    }

    function adjacentRow(row, direction) {
        const blocks = [visibleRows.CONC, Array.from(drafts.children), visibleRows.RDA];
        const block = row.parentElement === drafts ? 1 : row.parentElement === groups.CONC ? 0 : 2;
        const index = blocks[block].findIndex(item => item === row || item.row === row);
        let next = blocks[block][index + direction];
        for (let i = block + direction; !next && i >= 0 && i < blocks.length; i += direction) {
            next = blocks[i].at(direction < 0 ? -1 : 0);
        }
        if (!next || !next.id) return next;
        if (!next.row?.isConnected) renderWindow(next.id);
        return next.row;
    }

    async function filter(url) {
        const revision = ++filterRevision;
        printButton.disabled = true;
        exportButton.disabled = true;
        try {
            if (!(await (register.ecInline?.finishForFilter() ?? true)) || revision !== filterRevision) return false;
            capturePosition();
            const destination = new URL(url);
            destination.searchParams.delete('worksheet_position');
            const sortChanged = parameters.get('sort') !== destination.searchParams.get('sort');
            parameters = destination.searchParams;
            matchesFilters = buildMatcher(parameters);
            if (sortChanged) {
                position = null;
                scroll.scrollTop = 0;
            }
            drawRows(matchesFilters);
            if (!sortChanged) restorePosition();
            register.ecInline?.refreshGridFocus();
            window.history.replaceState(window.history.state, '', destination);
            return true;
        } finally {
            if (revision === filterRevision) {
                printButton.disabled = false;
                exportButton.disabled = exporting;
            }
        }
    }

    for (const record of JSON.parse(rowSource.textContent)) indexRecord(record);
    fitColumns();
    drawRows(record => record.visible);
    restorePosition();
    rowSource.remove();
    function scheduleWindow() {
        if (scrollFrame || printing) return;
        scrollFrame = requestAnimationFrame(() => {
            scrollFrame = null;
            renderWindow();
        });
    }

    scroll.addEventListener('scroll', () => {
        closePdfMenu();
        closePdfList();
        scheduleWindow();
        if (printing) return;
        clearTimeout(positionTimer);
        positionTimer = setTimeout(savePosition, 250);
    }, { passive: true });
    window.addEventListener('pagehide', savePosition);
    window.addEventListener('resize', () => {
        closePdfMenu();
        closePdfList();
        scheduleWindow();
    });
    window.addEventListener('beforeprint', () => {
        savePosition();
        printing = true;
        renderWindow();
    });
    window.addEventListener('afterprint', () => {
        printing = false;
        renderWindow();
        restorePosition();
    });
    printButton.addEventListener('click', () => window.print());
    exportButton.addEventListener('click', async () => {
        if (exporting) return;
        exporting = true;
        exportButton.disabled = true;
        const revision = filterRevision;
        try {
            if (!(await (register.ecInline?.finishForFilter() ?? true)) || revision !== filterRevision) return;
            const url = new URL(register.dataset.ecExportUrl);
            url.search = parameters.toString();
            const response = await fetch(url);
            if (!response.ok || !response.headers.get('Content-Type')?.includes('application/vnd.ms-excel')) {
                throw new Error('The EC workbook could not be exported.');
            }
            const fileUrl = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');
            link.href = fileUrl;
            link.download = 'EC Register.xls';
            document.body.append(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(fileUrl), 30000);
        } catch (error) {
            window.showNotification?.(error.message, 'error');
        } finally {
            exporting = false;
            exportButton.disabled = printButton.disabled;
        }
    });
    function markScrapped(ids) {
        for (const id of ids) {
            const record = records.get(String(id));
            if (!record) continue;
            record.scrapped = true;
            if (record.row) {
                record.row.dataset.ecScrapped = '1';
                setupConcessionRow(record);
            }
        }
    }
    register.ecWorksheet = { filter, insertRow, refreshEntry, removeRow, updateDocuments, columnOptions, adjacentRow, returnLocation, markScrapped };
})();
