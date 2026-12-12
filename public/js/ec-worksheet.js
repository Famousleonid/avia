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
    const pdfCategories = { send: 'Send', received: 'Received', legacy: 'Uncategorized PDF' };
    const pdfIcons = { send: 'bi-send-fill', received: 'bi-inbox-fill', legacy: 'bi-file-earmark-pdf' };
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
            ecUpdate: entryUrl(register.dataset.ecRowUpdate, id), ecColors: JSON.stringify(colors || {}),
        });
        for (const cell of row.querySelectorAll('[data-ec-field]')) {
            const { ecField: field, ecSheetColumn: column } = cell.dataset;
            const value = values[field];
            const display = field === 'issue_date' ? value ?? record.issueDateText : value;
            cell.dataset.ecValue = value ?? '';
            if (display !== null && display !== undefined) cell.setAttribute('aria-label', `${cell.getAttribute('aria-label')} ${display}`);
            cell.querySelector('[data-ec-cell-value]').textContent = display ?? '';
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
                    cell.firstElementChild.replaceChildren(link);
                }
            }
        }
        record.row = row;
        renderPdfLinks(record);
        return row;
    }

    function pdfLink(documentInfo, text, entry) {
        const link = document.createElement('a');
        link.href = documentInfo.url;
        link.target = '_blank';
        link.rel = 'noopener';
        link.textContent = text;
        link.title = documentInfo.originalName || documentInfo.name;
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
        const categorized = documents.filter(pdf => pdf.direction === group);
        return group === 'send' ? categorized : categorized.concat(documents.filter(pdf => pdf.direction === 'legacy'));
    }

    function renderPdfLinks(record) {
        const cell = record.row?.querySelector('[data-ec-attachments]');
        if (!cell) return;
        if (pdfTrigger && cell.contains(pdfTrigger)) closePdfList();
        const documents = record.documents ?? [];
        cell.replaceChildren();
        if (!documents.length) return;

        const controls = document.createElement('span');
        controls.className = 'ec-row-pdf-actions';
        for (const group of ['send', 'received']) {
            const files = groupFiles(documents, group);
            if (!files.length) continue;
            const categorizedCount = files.filter(pdf => pdf.direction === group).length;
            const direction = categorizedCount ? group : 'legacy';
            const hasLegacy = categorizedCount < files.length;
            const single = files.length === 1 && !hasLegacy;
            const control = single ? pdfLink(files[0], '', record.id) : document.createElement('button');
            const icon = document.createElement('i');
            icon.className = `bi ${pdfIcons[direction]}`;
            icon.setAttribute('aria-hidden', 'true');
            control.append(icon);
            const label = `${pdfCategories[group]} PDF`;
            if (single) {
                control.title = `${label} · ${control.title}`;
            } else {
                control.type = 'button';
                control.title = `${label}s (${files.length})`;
                if (hasLegacy) {
                    const uncategorized = `Uncategorized PDFs (${files.length - categorizedCount})`;
                    control.title = categorizedCount ? `Received (${categorizedCount}) · ${uncategorized}` : uncategorized;
                }
                control.setAttribute('aria-expanded', 'false');
                control.setAttribute('aria-controls', pdfList.id);
                control.dataset.ecPdfGroup = group;
            }
            const badgeCount = categorizedCount || files.length;
            if (badgeCount > 1) {
                const count = document.createElement('span');
                count.className = 'ec-row-pdf-count';
                count.textContent = badgeCount > 99 ? '99+' : String(badgeCount);
                count.setAttribute('aria-hidden', 'true');
                control.append(count);
            }
            control.setAttribute('aria-label', control.title);
            control.className = 'ec-row-pdf-control';
            control.dataset.direction = direction;
            controls.append(control);
        }
        cell.append(controls);
    }

    scroll.addEventListener('click', event => {
        const trigger = event.target.closest('[data-ec-pdf-group]');
        if (!trigger) return;
        if (pdfTrigger === trigger) closePdfList(true);
        else openPdfList(trigger);
    });

    function openPdfList(trigger) {
        closePdfList();
        const row = records.get(trigger.closest('[data-ec-entry]').dataset.ecEntry);
        const files = groupFiles(row.documents, trigger.dataset.ecPdfGroup);
        const mixed = files.some(pdf => pdf.direction !== files[0].direction);
        pdfList.replaceChildren(...files.map(pdf => {
            const link = pdfLink(pdf, pdf.originalName || pdf.name, row.id);
            const details = [mixed || pdf.direction === 'legacy' ? pdfCategories[pdf.direction] : null, pdf.date].filter(Boolean).join(' · ');
            if (details) {
                const meta = document.createElement('small');
                meta.textContent = details;
                link.append(meta);
            }
            if (pdf.direction !== 'legacy') return link;

            const item = document.createElement('div');
            item.className = 'ec-row-pdf-item';
            item.dataset.ecEntryId = row.id;
            item.dataset.ecDocumentId = pdf.id;
            const actions = document.createElement('div');
            actions.className = 'ec-row-pdf-categories';
            for (const group of ['send', 'received']) {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-outline-secondary btn-sm';
                button.dataset.ecAssignCategory = group;
                button.textContent = pdfCategories[group];
                button.setAttribute('aria-label', `Mark ${pdf.originalName || pdf.name} as ${pdfCategories[group]}`);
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
        if (pdfMenu?.contains(event.target)) return;
        closePdfMenu();
        if (!pdfList.contains(event.target) && !pdfTrigger?.contains(event.target)) closePdfList();
    });
    pdfList.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        event.preventDefault();
        closePdfList(true);
    });
    pdfList.addEventListener('focusout', event => {
        if (event.relatedTarget !== pdfTrigger && !pdfList.contains(event.relatedTarget)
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
        const { ecDocumentId: documentId, ecPdfGroup: group } = control.dataset;
        const entry = control.dataset.ecEntryId ?? control.closest('[data-ec-entry]')?.dataset.ecEntry;
        const record = records.get(entry);
        if (!record) return;
        event.preventDefault();
        closePdfMenu();
        const files = group ? groupFiles(record.documents, group) : record.documents.filter(pdf => String(pdf.id) === documentId);
        if (files.length > 1) {
            openPdfList(control);
            return;
        }
        if (!files.length) return;

        pdfMenuTarget = { control, record, pdf: files[0] };
        pdfMenu.hidden = false;
        const bounds = control.getBoundingClientRect();
        const x = fromKeyboard ? bounds.left : event.clientX;
        const y = fromKeyboard ? bounds.bottom : event.clientY;
        pdfMenu.style.left = `${Math.max(4, Math.min(x, window.innerWidth - pdfMenu.offsetWidth - 4))}px`;
        pdfMenu.style.top = `${Math.max(4, Math.min(y, window.innerHeight - pdfMenu.offsetHeight - 4))}px`;
        pdfMenu.querySelector('button').focus({ preventScroll: true });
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
        pdfMenu.querySelector('button').addEventListener('click', async () => {
            if (!pdfMenuTarget || deletingPdf) return;
            const { record, pdf } = pdfMenuTarget;
            closePdfMenu(true);
            if (typeof window.confirmDialog !== 'function') {
                window.showNotification?.('The confirmation dialog could not be opened.', 'error');
                return;
            }

            deletingPdf = true;
            try {
                const name = pdf.originalName || pdf.name;
                const accepted = await window.confirmDialog({
                    title: 'Delete PDF?',
                    message: `Remove ${name} from the EC register and Work Order documents?`,
                    highlightText: name,
                    okText: 'Delete PDF',
                    danger: true,
                });
                if (!accepted) return;
                const url = entryUrl(register.dataset.ecDocumentDelete, record.id).replace('__document__', pdf.id);
                const response = await fetch(url, {
                    method: 'DELETE', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
                });
                if (!response.ok) throw new Error('The PDF could not be deleted. Refresh the worksheet and try again.');
                const { correspondence } = await response.json();
                record.documents = record.documents.filter(document => document.id !== pdf.id);
                refreshDocumentRow(record, correspondence);
                window.showNotification?.('PDF deleted.', 'success');
            } catch (error) {
                window.showNotification?.(error.message, 'error');
            } finally {
                deletingPdf = false;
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
            if (waitingOnly && (received || record.status === 'not_required' || !record.sentOn || record.issueDate || record.issueDateText?.trim())) return false;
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
            ecCorrespondence: correspondence, ecDocuments, ecApprovalLabel: approvalLabel } = row.dataset;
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
            ids: JSON.parse(ecFilterIds), correspondence, documents: JSON.parse(ecDocuments || '[]') });
        record.colors = JSON.parse(row.dataset.ecColors || '{}');
        record.format = Object.fromEntries(Object.entries(columnFields).map(([column, field]) =>
            [column, row.querySelector('[data-ec-field="' + field + '"]')?.className]));
        fitColumns();
        renderPdfLinks(record);
        const visible = matchesFilters(record);
        drawRows(matchesFilters, visible ? id : undefined);
        return visible;
    }

    function removeRow(id) {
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
            const index = Math.max(0, Math.floor((headerBottom - top) / rowHeight));
            const row = visibleRows[type][index];
            if (row && top + index * rowHeight < viewportBottom) {
                position.id = row.id;
                position.offset = top + index * rowHeight - headerBottom;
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
            const rowTop = groups[type].getBoundingClientRect().top + index * rowHeight;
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

    function renderWindow(force) {
        const viewport = scroll.getBoundingClientRect();
        const selectedRow = scroll.querySelector('.ec-cell-selected')?.parentElement;
        const layouts = Object.entries(groups).map(([type, group]) => [type, group, group.getBoundingClientRect().top]);
        for (const [type, group, top] of layouts) {
            const rows = visibleRows[type];
            const start = printing ? 0 : Math.min(rows.length, Math.max(0, Math.floor((viewport.top - top) / rowHeight) - overscan));
            const end = printing ? rows.length : Math.max(start, Math.min(rows.length, Math.ceil((viewport.bottom - top) / rowHeight) + overscan));
            const indices = rows.slice(start, end).map((_, index) => start + index);
            for (const pinned of [selectedRow?.dataset.ecEntry, force]) {
                if (!pinned) continue;
                const index = rows.findIndex(record => record.id === pinned);
                if (index >= 0 && !indices.includes(index)) indices.push(index);
            }
            indices.sort((left, right) => left - right);
            const nodes = [];
            let previous = -1;
            for (const index of indices) {
                const gap = index - previous - 1;
                if (gap > 0) nodes.push(spacer(gap));
                nodes.push(createRow(rows[index]));
                previous = index;
            }
            const trailing = rows.length - previous - 1;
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
    register.ecWorksheet = { filter, insertRow, removeRow, updateDocuments, columnOptions, adjacentRow, returnLocation };
})();
