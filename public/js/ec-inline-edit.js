(() => {
    const register = document.querySelector('[data-ec-register-url]');
    if (!register) return;

    const table = register.querySelector('.ec-sheet');
    const scroll = register.querySelector('.ec-table-scroll');
    const paper = table.parentElement;
    const selectionFrame = document.createElement('div');
    selectionFrame.className = 'ec-selection-flight';
    selectionFrame.hidden = true;
    selectionFrame.setAttribute('aria-hidden', 'true');
    paper.append(selectionFrame);
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const dateMonths = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const drafts = table.querySelector('[data-ec-drafts]');
    const blank = drafts.firstElementChild.cloneNode(true);
    const status = register.querySelector('[data-ec-sheet-status]');
    const palettes = Array.from(register.querySelectorAll('[data-ec-color-group]'), group => ({
        property: group.dataset.ecColorGroup,
        swatches: group.querySelectorAll('[data-ec-color-value]'),
        custom: group.querySelector('[data-ec-custom-color]'),
        reset: group.querySelector('[data-ec-reset-color]'),
    }));
    const boldButton = register.querySelector('[data-ec-bold]');
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    const states = new WeakMap();
    const changed = new Set();
    const replacements = new WeakMap();
    const suggestions = register.querySelector('#ec-workorder-options');
    const approvalMenu = register.querySelector('#ec-approval-menu');
    const approvalOptions = approvalMenu.querySelector('[data-ec-approval-options]');
    const approvalManage = approvalMenu.querySelector('[data-ec-approval-manage]');
    const approvalDialog = register.querySelector('[data-ec-approval-dialog]');
    const approvalForm = register.querySelector('[data-ec-approval-form]');
    const approvalRows = approvalForm.querySelector('[data-ec-approval-rows]');
    const approvalAdd = approvalForm.querySelector('[data-ec-approval-add]');
    const approvalError = approvalForm.querySelector('[data-ec-approval-error]');
    const approvalReload = approvalForm.querySelector('[data-ec-approval-reload]');
    const approvalCancel = approvalForm.querySelectorAll('[data-ec-approval-cancel]');
    const approvalSave = approvalForm.querySelector('[type="submit"]');
    let approvalPresets = JSON.parse(register.querySelector('[data-ec-approval-presets]').textContent);
    const approvalActions = JSON.parse(register.querySelector('[data-ec-approval-actions]').textContent);
    let approvalMenuEditor = null;
    let presetEditor = null;
    let savedPresets = null;
    let savingPresets = false;
    let selected;
    let focusAnchor;
    let active;
    let deleting = false;
    let editIntent = 0;
    let selectionFlight;

    function stateFor(row) {
        if (!states.has(row)) {
            const values = Object.fromEntries(Array.from(row.querySelectorAll('[data-ec-editable]'),
                cell => [cell.dataset.ecField, cell.dataset.ecValue]));
            const colors = { ...JSON.parse(row.dataset.ecColors) };
            states.set(row, {
                values,
                colors,
                original: JSON.stringify([values, colors]),
                token: Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join(''),
            });
        }
        return states.get(row);
    }

    function selectCell(cell) {
        const previous = selected;
        selected?.classList.remove('ec-cell-selected');
        selected = cell;
        cell?.classList.add('ec-cell-selected');
        if (cell !== previous) moveSelectionFrame(cell, previous?.isConnected);
        refreshGridFocus();
        updatePalette();
    }

    function stopSelectionFrame() {
        selectionFlight?.cancel();
        selectionFlight = null;
    }

    function moveSelectionFrame(cell, animate = false) {
        const from = animate && !selectionFrame.hidden ? selectionFrame.getBoundingClientRect() : null;
        stopSelectionFrame();
        selectionFrame.hidden = !cell?.isConnected;
        if (selectionFrame.hidden) return;

        const bounds = cell.getBoundingClientRect();
        const origin = paper.getBoundingClientRect();
        const grid = getComputedStyle(cell);
        const gridX = parseFloat(grid.borderRightWidth);
        const gridY = parseFloat(grid.borderBottomWidth);
        const scale = window.devicePixelRatio;
        const snap = value => Math.round(value * scale) / scale;
        const thickness = snap(2);
        selectionFrame.style.setProperty('--ec-frame-width', `${thickness}px`);
        // The neighboring cells own the top and left grid lines.
        const left = snap(bounds.left - gridX);
        const top = snap(bounds.top - gridY);
        const target = {
            left,
            top,
            width: snap(bounds.right - gridX + thickness) - left,
            height: snap(bounds.bottom - gridY + thickness) - top,
        };
        const frame = rect => ({
            left: `${rect.left - origin.left}px`,
            top: `${rect.top - origin.top}px`,
            width: `${rect.width}px`,
            height: `${rect.height}px`,
        });
        Object.assign(selectionFrame.style, frame(target));
        if (!from || reducedMotion.matches || !selectionFrame.animate) return;

        const animation = selectionFrame.animate([frame(from), frame(target)], {
            duration: 145,
            easing: 'cubic-bezier(.2,.65,.3,1)',
        });
        selectionFlight = animation;
        animation.onfinish = () => {
            if (selectionFlight === animation) selectionFlight = null;
        };
    }

    reducedMotion.addEventListener('change', event => {
        if (event.matches) stopSelectionFrame();
    });

    function refreshGridFocus() {
        if (focusAnchor) focusAnchor.tabIndex = -1;
        focusAnchor = selected?.isConnected && !selected.parentElement.hidden
            ? selected
            : table.querySelector('[data-ec-entry]:not([hidden]) [data-ec-field], [data-ec-draft] [data-ec-field]');
        if (focusAnchor) focusAnchor.tabIndex = 0;
    }

    function isBold(cell) {
        return cell && Number(getComputedStyle(cell).fontWeight) >= 600;
    }

    function updatePalette() {
        const colors = selected ? stateFor(selected.parentElement).colors[selected.dataset.ecField] || {} : {};
        for (const { property, custom, reset, swatches } of palettes) {
            const color = colors[property]?.toLowerCase();
            custom.value = color || custom.defaultValue;
            custom.disabled = !selected;
            reset.disabled = !color;
            for (const swatch of swatches) {
                swatch.setAttribute('aria-pressed', String(swatch.dataset.ecColorValue === color));
                swatch.disabled = !selected;
            }
        }
        boldButton.disabled = !selected;
        boldButton.setAttribute('aria-pressed', String(Boolean(isBold(selected))));
    }

    function revealCell(cell) {
        const viewport = scroll.getBoundingClientRect();
        const bounds = cell.getBoundingClientRect();
        const top = Math.max(viewport.top, table.tHead.getBoundingClientRect().bottom);
        const bottom = viewport.top + scroll.clientHeight;
        const right = viewport.left + scroll.clientWidth;
        if (bounds.top < top) scroll.scrollTop += bounds.top - top;
        else if (bounds.bottom > bottom) scroll.scrollTop += bounds.bottom - bottom;
        if (bounds.left < viewport.left) scroll.scrollLeft += bounds.left - viewport.left;
        else if (bounds.right > right) scroll.scrollLeft += bounds.right - right;
    }

    function focusCell(cell, reveal = true) {
        if (!cell?.isConnected) return;
        selectCell(cell);
        if (reveal) revealCell(cell);
        cell.focus({ preventScroll: true });
    }

    function adjacentCell(cell, key, shift = false) {
        const row = cell.parentElement;
        const column = cell.cellIndex;
        if (key === 'ArrowUp' || key === 'ArrowDown' || key === 'Enter') {
            const direction = key === 'ArrowUp' || (key === 'Enter' && shift) ? -1 : 1;
            return register.ecWorksheet.adjacentRow(row, direction)?.cells[column];
        }
        const previous = cell.previousElementSibling;
        const next = cell.nextElementSibling;
        const left = previous?.hasAttribute('data-ec-attachments') ? previous.previousElementSibling : previous;
        const right = next?.hasAttribute('data-ec-attachments') ? next.nextElementSibling : next;
        if (key === 'ArrowLeft') return left;
        if (key === 'ArrowRight') return right;
        if (key === 'Tab') return shift
            ? left || register.ecWorksheet.adjacentRow(row, -1)?.lastElementChild
            : right || register.ecWorksheet.adjacentRow(row, 1)?.firstElementChild;
        if (key === 'Home') return cell.parentElement.firstElementChild;
        if (key === 'End') return cell.parentElement.lastElementChild;
        return null;
    }

    function currentCell(cell) {
        if (!cell || cell.isConnected) return cell;
        let row = cell.parentElement;
        while (replacements.has(row)) row = replacements.get(row);
        return row.querySelector(`[data-ec-field="${cell.dataset.ecField}"]`);
    }

    function updateOverflowTitle(cell) {
        const text = cell.querySelector('[data-ec-cell-value]');
        const label = cell.querySelector('[data-ec-approval-label]:not([hidden])');
        const contents = label ? [text, label] : [text];
        const overflow = !cell.classList.contains('ec-cell-editing') && contents.some(part => part.scrollWidth > part.clientWidth);
        const title = overflow ? contents.map(part => part.textContent.trim()).filter(Boolean) : [];
        if (cell.hasAttribute('data-ec-processes')) title.push('Double-click to view Part Processes');
        if (title.length) cell.title = title.join(' · ');
        else cell.removeAttribute('title');
    }

    function updateValue(row, field, value) {
        const state = stateFor(row);
        const cell = row.querySelector(`[data-ec-field="${field}"]`);
        state.values[field] = value;
        cell.dataset.ecValue = value;
        cell.querySelector('[data-ec-cell-value]').textContent = value;
        updateOverflowTitle(cell);
        changed.add(row);
    }

    function updateSuggestions(editor) {
        editor.lookup?.abort();
        const lookup = new AbortController();
        editor.lookup = lookup;
        const typed = editor.input.value.trim();
        const digits = typed.replace(/^WO?\s*/i, '');
        editor.matches = [];
        editor.activeMatch = -1;
        editor.input.removeAttribute('aria-activedescendant');
        if (!/^\d{0,12}$/.test(digits)) {
            hideSuggestions(editor);
            return;
        }
        renderSuggestions(editor, 'Searching…');
        const url = new URL(register.dataset.ecWorkorders);
        if (digits) url.searchParams.set('q', digits);
        fetch(url, { headers: { Accept: 'application/json' }, signal: lookup.signal })
            .then(response => {
                if (!response.ok) throw new Error('Work Order search failed.');
                return response.json();
            })
            .then(numbers => {
                if (!lookup.signal.aborted && active === editor) {
                    editor.matches = numbers;
                    renderSuggestions(editor, 'No matching Work Orders.');
                }
            }).catch(() => {
                if (!lookup.signal.aborted && active === editor) renderSuggestions(editor, 'Could not load Work Orders.');
            });
    }

    function placeCellPopup(editor, popup, minimumWidth) {
        const box = editor.cell.getBoundingClientRect();
        const area = scroll.getBoundingClientRect();
        if (box.right < area.left || box.left > area.right || box.top < table.tHead.getBoundingClientRect().bottom || box.bottom > area.bottom) {
            return false;
        }
        const width = Math.min(Math.max(minimumWidth, box.width), window.innerWidth - 16);
        popup.style.width = `${width}px`;
        popup.style.left = `${Math.min(Math.max(8, box.left), window.innerWidth - width - 8)}px`;
        const y = box.bottom + 2;
        popup.style.top = `${y + popup.offsetHeight <= window.innerHeight - 8 ? y : Math.max(8, box.top - popup.offsetHeight - 2)}px`;
        return true;
    }

    function placeSuggestions(editor) {
        if (!placeCellPopup(editor, suggestions, 150)) hideSuggestions(editor);
    }

    function renderSuggestions(editor, message) {
        const items = editor.matches.map((number, index) => {
            const option = document.createElement('button');
            option.type = 'button';
            option.tabIndex = -1;
            option.id = `ec-wo-option-${index}`;
            option.className = 'ec-wo-option';
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            option.textContent = `W ${number}`;
            option.addEventListener('click', () => completeCell(editor, 'Enter', false, number));
            return option;
        });
        if (!items.length) {
            const feedback = document.createElement('div');
            feedback.className = 'ec-wo-options-status';
            feedback.setAttribute('role', 'status');
            feedback.textContent = message;
            items.push(feedback);
        }
        suggestions.replaceChildren(...items);
        suggestions.hidden = false;
        editor.input.setAttribute('aria-expanded', 'true');
        placeSuggestions(editor);
    }

    function hideSuggestions(editor) {
        suggestions.hidden = true;
        editor.input.setAttribute('aria-expanded', 'false');
        editor.input.removeAttribute('aria-activedescendant');
    }

    function moveSuggestion(editor, step) {
        const size = editor.matches.length;
        editor.activeMatch = editor.activeMatch < 0 && step < 0 ? size - 1 : (editor.activeMatch + step + size) % size;
        const options = suggestions.querySelectorAll('[role="option"]');
        options.forEach((option, index) => option.setAttribute('aria-selected', String(index === editor.activeMatch)));
        const selectedOption = options[editor.activeMatch];
        editor.input.setAttribute('aria-activedescendant', selectedOption.id);
        if (selectedOption.offsetTop + selectedOption.offsetHeight > suggestions.scrollTop + suggestions.clientHeight) {
            suggestions.scrollTop = selectedOption.offsetTop + selectedOption.offsetHeight - suggestions.clientHeight;
        } else if (selectedOption.offsetTop < suggestions.scrollTop) {
            suggestions.scrollTop = selectedOption.offsetTop;
        }
    }

    function showSaveError(row, error) {
        row.classList.add('ec-row-save-error');
        status.textContent = error.message;
        window.showNotification?.('EC change could not be saved. See the worksheet for details.', 'error');
    }

    function save(row) {
        const state = stateFor(row);
        if (state.pending) return state.pending;
        const snapshot = JSON.stringify([state.values, state.colors]);
        if (snapshot === state.original && !state.approvalChoice) {
            changed.delete(row);
            row.classList.remove('ec-row-save-error');
            return Promise.resolve(true);
        }
        if (!row.dataset.ecEntry && !state.approvalChoice && !Object.values(state.values).some(Boolean)) {
            changed.delete(row);
            return Promise.resolve(true);
        }

        const url = new URL(row.dataset.ecUpdate || register.dataset.ecStore);
        url.search = window.location.search;
        url.searchParams.delete('after_created_at');
        url.searchParams.delete('after_entry');
        status.textContent = 'Saving…';
        const data = {
            ...state.values,
            cell_colors: state.colors,
            inline: 1,
        };
        if (state.approvalChoice?.clearRejection) {
            data.clear_approval_rejection = true;
        } else if (state.approvalChoice) {
            data.approval_choice = state.approvalChoice.label;
            data.approval_choices_revision = state.approvalChoice.revision;
        }
        const previousWorkorder = JSON.parse(state.original)[0].workorder_number;
        if (row.dataset.ecEntry) {
            data.version = Number(row.dataset.ecVersion);
            if (data.workorder_number === previousWorkorder) delete data.workorder_number;
        } else {
            data.draft_token = state.token;
        }

        state.pending = (async () => {
            try {
                const response = await fetch(url, {
                    method: row.dataset.ecEntry ? 'PATCH' : 'POST',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
                    body: JSON.stringify(data),
                });
                const result = await response.json();
                if (!response.ok) {
                    throw new Error(Object.values(result.errors || {})[0]?.[0] || result.message || 'Could not save the EC record.');
                }
                const resultBody = document.createElement('tbody');
                resultBody.innerHTML = result.row;
                const savedRow = resultBody.firstElementChild;
                const currentField = selected?.parentElement === row ? selected.dataset.ecField : null;
                const restoreFocus = row.contains(document.activeElement);
                if (!row.dataset.ecEntry) drafts.append(blank.cloneNode(true));
                row.remove();
                replacements.set(row, savedRow);
                changed.delete(row);
                const visible = register.ecWorksheet.insertRow(savedRow);
                if (currentField) {
                    const savedCell = visible ? savedRow.querySelector(`[data-ec-field="${currentField}"]`) : null;
                    selectCell(savedCell);
                    if (restoreFocus) savedCell?.focus({ preventScroll: true });
                } else {
                    moveSelectionFrame(selected);
                }
                status.textContent = visible ? 'Saved' : 'Saved outside the current filters';
                if (result.scrapPrompt) window.showNotification?.(result.scrapPrompt.blocked || 'Decision saved. Open the EC card to review Scrap Part.', 'warning');
                if (!visible) {
                    const workorder = savedRow.querySelector('[data-ec-field="workorder_number"]').dataset.ecValue;
                    window.showNotification?.(`${workorder || 'EC row'} was saved. Clear the active filters to show it.`, 'info');
                }
                return true;
            } catch (error) {
                showSaveError(row, error);
                return false;
            } finally {
                state.pending = null;
            }
        })();
        return state.pending;
    }

    function normalizeDate(value) {
        if (!value) return '';
        const match = /^(\d{1,2})[/.\-](\d{1,2}|[a-z]{3})[/.\-](\d{4})$/i.exec(value);
        if (!match) return null;
        const [, day, month, year] = match;
        const monthIndex = /^\d/.test(month) ? Number(month) - 1 : dateMonths.findIndex(name => name.toLowerCase() === month.toLowerCase());
        if (monthIndex < 0 || monthIndex > 11 || Number(year) < 1000) return null;
        const date = new Date(Date.UTC(Number(year), monthIndex, Number(day)));
        if (date.getUTCMonth() !== monthIndex || date.getUTCDate() !== Number(day)) return null;
        return `${day.padStart(2, '0')}/${dateMonths[monthIndex]}/${year}`;
    }

    function finishCell(editor, discard = false) {
        if (active !== editor) return Promise.resolve(true);
        const typed = editor.input.value.trim();
        const value = !discard && editor.isDate ? normalizeDate(typed) : typed;
        if (value === null) {
            editor.input.setAttribute('aria-invalid', 'true');
            status.textContent = 'Enter a valid date, for example 10/Dec/2026 or 10/12/2026.';
            window.showNotification?.(status.textContent, 'warning');
            editor.input.focus({ preventScroll: true });
            return Promise.resolve(false);
        }
        active = null;
        editor.lookup?.abort();
        if (editor.isWorkorder) hideSuggestions(editor);
        editor.calendar?.destroy();
        editor.calendarInput?.remove();
        if (editor.approvalButton) {
            hideApprovalMenu(editor);
            editor.approvalButton.remove();
        }
        editor.input.remove();
        editor.cell.classList.remove('ec-cell-editing', 'ec-approval-editing');
        const row = editor.cell.parentElement;
        if (!discard && value !== editor.cell.dataset.ecValue) updateValue(row, editor.cell.dataset.ecField, value);
        if (!discard && editor.approvalChoice) {
            stateFor(row).approvalChoice = editor.approvalChoice;
            changed.add(row);
        }
        return discard ? Promise.resolve(true) : save(row);
    }

    function hideApprovalMenu(editor) {
        editor.approvalButton.setAttribute('aria-expanded', 'false');
        if (approvalMenuEditor === editor) {
            approvalMenu.hidden = true;
            approvalMenuEditor = null;
        }
    }

    function positionApprovalMenu(editor) {
        if (editor.cell.isConnected && placeCellPopup(editor, approvalMenu, 218)) return true;
        if (approvalMenu.contains(document.activeElement)) editor.input.focus({ preventScroll: true });
        hideApprovalMenu(editor);
        return false;
    }

    function openApprovalMenu(editor, focusChoice = true) {
        if (approvalMenuEditor && approvalMenuEditor !== editor) hideApprovalMenu(approvalMenuEditor);
        const { ecApprovalLabel, ecStatus } = (editor.revision ? editor.cell : editor.cell.parentElement).dataset;
        const selectedLabel = ecApprovalLabel || editor.cell.dataset.ecValue;
        let choices = approvalPresets.options;
        if (!editor.revision && ecStatus === 'rejected' && ecApprovalLabel && !choices.some(({ label, action }) => label === ecApprovalLabel && action === 'rejected')) {
            choices = [{ label: ecApprovalLabel, action: 'rejected' }, ...choices.filter(({ label }) => label !== ecApprovalLabel)];
        }
        approvalOptions.replaceChildren(...choices.map(({ label, action }) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'ec-approval-option';
            button.textContent = label;
            const selected = label === selectedLabel && (ecStatus !== 'rejected' || action === 'rejected');
            const clearRejection = !editor.revision && selected && action === 'rejected' &&
                (ecStatus === 'rejected' || /^(?:(?:denied|declined)(?: by (?:customer|oem))?|rejected)$/i.test(editor.cell.dataset.ecValue.trim()));
            button.title = clearRejection ? 'Clear rejection' : approvalActions[action];
            button.setAttribute('aria-pressed', String(selected));
            if (selected) {
                const mark = document.createElement('i');
                mark.className = 'bi bi-check2';
                mark.setAttribute('aria-hidden', 'true');
                button.append(mark);
            }
            button.addEventListener('click', () => {
                if (editor.revision) {
                    setRevisionApproval(editor, { label, action });
                    return;
                }
                editor.approvalChoice = { label, revision: approvalPresets.revision, clearRejection };
                editor.input.focus({ preventScroll: true });
                finishCell(editor).then(saved => { if (saved) focusCell(currentCell(editor.cell)); });
            });
            return button;
        }));
        if (editor.revision && ecApprovalLabel) {
            const clear = document.createElement('button');
            clear.type = 'button';
            clear.className = 'ec-approval-option';
            clear.textContent = 'Clear approval choice';
            clear.addEventListener('click', () => setRevisionApproval(editor, null));
            approvalOptions.append(clear);
        }
        approvalMenuEditor = editor;
        approvalMenu.hidden = false;
        editor.approvalButton.setAttribute('aria-expanded', 'true');
        if (positionApprovalMenu(editor) && focusChoice) {
            (approvalOptions.querySelector('[aria-pressed="true"]') || approvalOptions.firstElementChild || approvalManage).focus();
        }
    }

    function setRevisionApproval(editor, choice) {
        const { input, cell, approvalButton } = editor;
        const fields = input.form.elements;
        const label = choice?.label ?? '';
        fields.approval_choice.value = label;
        fields.approval_choices_revision.value = choice ? approvalPresets.revision : '';
        fields.clear_approval_choice.value = choice ? '' : '1';
        cell.dataset.ecApprovalLabel = label;
        cell.dataset.ecStatus = choice?.action ?? '';
        const badge = cell.querySelector('[data-ec-revision-approval-label]');
        badge.textContent = badge.title = label;
        badge.hidden = !choice;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        approvalButton.focus({ preventScroll: true });
        hideApprovalMenu(editor);
    }

    register.addEventListener('click', async event => {
        const approvalButton = event.target.closest('[data-ec-revision-approval-picker]');
        if (!approvalButton) return;
        if (approvalMenuEditor?.approvalButton === approvalButton) {
            hideApprovalMenu(approvalMenuEditor);
            return;
        }
        if (active && !(await finishCell(active))) return;
        if (!approvalButton.isConnected) return;
        const cell = approvalButton.closest('td');
        openApprovalMenu({ cell, input: cell.querySelector('[name="approval_number"]'), approvalButton, revision: true });
    });

    function leaveApprovalControl(editor, event) {
        const next = event.relatedTarget;
        if (editor.revision) {
            if (presetEditor !== editor && !editor.cell.contains(next) && !approvalMenu.contains(next)) {
                hideApprovalMenu(editor);
            }
            return;
        }
        if (active === editor && presetEditor !== editor && !editor.cell.contains(next) && !approvalMenu.contains(next)) {
            finishCell(editor);
        }
    }

    function addApprovalPicker(editor) {
        const picker = document.createElement('button');
        picker.type = 'button';
        picker.className = 'ec-approval-picker';
        picker.setAttribute('aria-label', 'Approval choices');
        picker.setAttribute('aria-controls', approvalMenu.id);
        picker.setAttribute('aria-expanded', 'false');
        const arrow = document.createElement('i');
        arrow.className = 'bi bi-chevron-down';
        arrow.setAttribute('aria-hidden', 'true');
        editor.approvalButton = picker;
        editor.cell.classList.add('ec-approval-editing');
        picker.append(arrow);
        editor.cell.append(picker);

        picker.addEventListener('click', () => {
            if (approvalMenuEditor !== editor) openApprovalMenu(editor);
            else {
                editor.input.focus({ preventScroll: true });
                hideApprovalMenu(editor);
            }
        });
        picker.addEventListener('blur', event => leaveApprovalControl(editor, event));
        picker.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                event.preventDefault();
                editor.input.focus({ preventScroll: true });
                hideApprovalMenu(editor);
            }
        });
    }

    function addApprovalChoice({ label = '', action = 'text' } = {}) {
        const row = document.createElement('div');
        row.className = 'ec-approval-choice';
        const input = document.createElement('input');
        input.className = 'form-control form-control-sm';
        input.type = 'text';
        input.maxLength = 100;
        input.value = label;
        input.setAttribute('aria-label', 'Approval choice');
        const statusSelect = document.createElement('select');
        statusSelect.className = 'form-select form-select-sm';
        statusSelect.setAttribute('aria-label', 'Status to apply');
        for (const [value, text] of Object.entries(approvalActions)) {
            statusSelect.add(new Option(text, value));
        }
        statusSelect.value = action;
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'btn btn-sm btn-outline-secondary';
        remove.setAttribute('aria-label', 'Remove approval choice');
        const icon = document.createElement('i');
        icon.className = 'bi bi-x-lg';
        icon.setAttribute('aria-hidden', 'true');
        remove.append(icon);
        remove.addEventListener('click', () => {
            const neighbor = row.nextElementSibling || row.previousElementSibling;
            row.remove();
            (neighbor?.querySelector('input') || approvalAdd).focus();
        });
        row.append(input, statusSelect, remove);
        approvalRows.append(row);
        return input;
    }

    function renderApprovalChoices() {
        approvalRows.replaceChildren();
        approvalPresets.options.forEach(addApprovalChoice);
        (approvalRows.querySelector('input') || approvalAdd).focus();
    }

    approvalMenu.addEventListener('focusout', event => {
        if (approvalMenuEditor) leaveApprovalControl(approvalMenuEditor, event);
    });
    document.addEventListener('pointerdown', event => {
        const editor = approvalMenuEditor;
        if (editor?.revision && !editor.cell.contains(event.target) && !approvalMenu.contains(event.target)) {
            hideApprovalMenu(editor);
        }
    });
    register.addEventListener('submit', event => {
        const editor = approvalMenuEditor;
        if (editor?.revision && editor.input.form === event.target) hideApprovalMenu(editor);
    });
    approvalMenu.addEventListener('keydown', event => {
        const editor = approvalMenuEditor;
        if (!editor) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            editor.input.focus({ preventScroll: true });
            hideApprovalMenu(editor);
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            const buttons = [...approvalMenu.querySelectorAll('button')];
            const index = buttons.indexOf(event.target);
            const next = index + (event.key === 'ArrowDown' ? 1 : -1);
            event.preventDefault();
            buttons[(next + buttons.length) % buttons.length]?.focus();
        }
    });
    approvalManage.addEventListener('click', () => {
        if (!approvalMenuEditor) return;
        presetEditor = approvalMenuEditor;
        hideApprovalMenu(presetEditor);
        approvalError.hidden = true;
        approvalReload.hidden = true;
        approvalDialog.returnValue = '';
        approvalDialog.showModal();
        renderApprovalChoices();
    });
    approvalAdd.addEventListener('click', () => addApprovalChoice().focus());
    approvalCancel.forEach(button => button.addEventListener('click', () => approvalDialog.close('cancel')));
    approvalDialog.addEventListener('cancel', event => {
        if (savingPresets) event.preventDefault();
    });
    approvalDialog.addEventListener('close', () => {
        const editor = presetEditor;
        presetEditor = null;
        if (savedPresets) approvalPresets = savedPresets;
        savedPresets = null;
        approvalSave.disabled = false;
        if (editor && (active === editor || (editor.revision && editor.cell.isConnected))) {
            editor.input.focus({ preventScroll: true });
            if (approvalDialog.returnValue === 'saved') openApprovalMenu(editor, false);
        }
    });
    approvalReload.addEventListener('click', () => {
        if (!savedPresets) return;
        approvalPresets = savedPresets;
        savedPresets = null;
        approvalReload.hidden = true;
        approvalError.hidden = true;
        approvalSave.disabled = false;
        renderApprovalChoices();
    });
    approvalForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (savingPresets || savedPresets) return;
        const options = [...approvalRows.children].map(row => ({
            label: row.querySelector('input').value.trim(), action: row.querySelector('select').value,
        })).filter(({ label }) => label);
        savingPresets = true;
        approvalSave.disabled = approvalAdd.disabled = true;
        approvalRows.inert = true;
        approvalCancel.forEach(button => { button.disabled = true; });
        approvalError.hidden = true;
        try {
            const response = await fetch(approvalForm.action, {
                method: 'PATCH',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
                body: JSON.stringify({ options, revision: approvalPresets.revision }),
            });
            const data = await response.json();
            if (!response.ok) {
                if (response.status === 409 && data.current) {
                    savedPresets = data.current;
                    approvalReload.hidden = false;
                }
                throw new Error(data.message || 'Unable to save approval choices.');
            }
            approvalPresets = data;
            approvalDialog.close('saved');
        } catch (error) {
            approvalError.textContent = error.message || 'Unable to save approval choices.';
            approvalError.hidden = false;
        } finally {
            savingPresets = false;
            approvalSave.disabled = Boolean(savedPresets);
            approvalRows.inert = false;
            approvalAdd.disabled = false;
            approvalCancel.forEach(button => { button.disabled = false; });
        }
    });

    async function completeCell(editor, key, shift, workorder) {
        const intent = editIntent;
        const neighbor = adjacentCell(editor.cell, key, shift);
        if (workorder !== undefined) editor.input.value = `W ${workorder}`;
        const saved = await finishCell(editor);
        if (intent === editIntent && active !== editor) focusCell(currentCell(saved && neighbor ? neighbor : editor.cell));
    }

    function openDatePicker(editor) {
        const { cell, input } = editor;
        // A separate Flatpickr input keeps the calendar from altering manually typed dates on blur.
        const calendarInput = document.createElement('input');
        calendarInput.type = 'hidden';
        cell.append(calendarInput);
        editor.calendarInput = calendarInput;
        editor.calendar = window.flatpickr(calendarInput, {
            dateFormat: 'd/M/Y',
            defaultDate: cell.dataset.ecValue || undefined,
            disableMobile: true,
            clickOpens: false,
            closeOnSelect: false,
            positionElement: cell,
            ignoredFocusElements: [input],
            onReady(_dates, date, picker) {
                picker.calendarContainer.classList.add('ec-cell-calendar');
                if (!date || (cell.dataset.ecField === 'issue_date' && cell.parentElement.dataset.ecStatus === 'approved')) return;

                const clear = document.createElement('button');
                clear.type = 'button';
                clear.className = 'btn btn-sm btn-outline-secondary ec-cell-calendar-clear';
                clear.textContent = 'Clear date';
                clear.addEventListener('click', () => picker.clear());
                picker.calendarContainer.append(clear);
            },
            onChange(_dates, value) {
                // Flatpickr still dispatches events to the input after its change hooks return.
                queueMicrotask(() => {
                    if (active !== editor) return;
                    input.value = value;
                    finishCell(editor);
                    focusCell(cell);
                });
            },
            onClose() {
                queueMicrotask(() => {
                    if (active === editor && document.activeElement !== input) finishCell(editor);
                });
            },
        });
        editor.calendar.open();
        editor.calendarAnchor = cell.getBoundingClientRect();
    }

    async function openCell(cell, firstCharacter = null) {
        if (!cell.hasAttribute('data-ec-editable')) return;
        const intent = ++editIntent;
        if (active?.cell === cell) return;
        if (active && !(await finishCell(active))) return;
        await stateFor(cell.parentElement).pending;
        if (intent !== editIntent) return;
        cell = currentCell(cell);
        if (!cell?.isConnected) return;
        const field = cell.dataset.ecField;
        selectCell(cell);
        const isWorkorder = field === 'workorder_number';
        const isDate = field === 'sent_on' || field === 'issue_date';
        const editor = { cell, isWorkorder, isDate, matches: [], activeMatch: -1, input: document.createElement('input') };
        const input = editor.input;
        if (isWorkorder) {
            input.setAttribute('role', 'combobox');
            input.setAttribute('aria-controls', suggestions.id);
            input.setAttribute('aria-expanded', 'false');
            input.setAttribute('aria-autocomplete', 'list');
            input.autocomplete = 'off';
            input.addEventListener('input', () => updateSuggestions(editor));
        }
        if (isDate) {
            input.placeholder = 'dd/Mmm/yyyy';
            input.autocomplete = 'off';
            input.addEventListener('input', () => input.removeAttribute('aria-invalid'));
        }
        input.value = firstCharacter ?? cell.dataset.ecValue;
        input.className = 'ec-cell-editor';
        input.setAttribute('aria-label', `Edit ${cell.getAttribute('aria-label')}`);
        if (field === 'approval_number') input.setAttribute('aria-keyshortcuts', 'Alt+ArrowDown');
        cell.classList.add('ec-cell-editing');
        cell.removeAttribute('title');
        cell.append(input);
        active = editor;
        if (field === 'approval_number') addApprovalPicker(editor);
        input.addEventListener('blur', event => {
            if (editor.approvalButton) return leaveApprovalControl(editor, event);
            if (!editor.calendar?.calendarContainer.contains(event.relatedTarget)) finishCell(editor);
        });
        input.addEventListener('keydown', event => {
            if (editor.approvalButton && event.altKey && event.key === 'ArrowDown') {
                event.preventDefault();
                openApprovalMenu(editor);
            } else if (editor.approvalButton && event.key === 'Escape' && !approvalMenu.hidden) {
                event.preventDefault();
                hideApprovalMenu(editor);
            } else if (event.key === 'Escape') {
                event.preventDefault();
                finishCell(editor, true);
                focusCell(cell);
            } else if (isWorkorder && !suggestions.hidden && editor.matches.length && ['ArrowUp', 'ArrowDown'].includes(event.key)) {
                event.preventDefault();
                moveSuggestion(editor, event.key === 'ArrowDown' ? 1 : -1);
            } else if (event.key === 'Enter' || event.key === 'Tab') {
                if (event.key === 'Tab' && !adjacentCell(cell, event.key, event.shiftKey)) return;
                event.preventDefault();
                const workorder = isWorkorder && !suggestions.hidden && event.key === 'Enter'
                    ? editor.matches[editor.activeMatch] ?? (editor.matches.length === 1 ? editor.matches[0] : undefined)
                    : undefined;
                completeCell(editor, event.key, event.shiftKey, workorder);
            }
        });
        revealCell(cell);
        input.focus({ preventScroll: true });
        if (isDate && firstCharacter === null) input.select();
        else input.setSelectionRange(input.value.length, input.value.length);
        if (isDate && typeof window.flatpickr === 'function') openDatePicker(editor);
        if (isWorkorder) updateSuggestions(editor);
    }

    table.addEventListener('click', event => {
        const cell = event.target.closest('[data-ec-field]');
        if (!cell || event.target.closest('a,button,input,select')) return;
        editIntent++;
        // Keep the pointer on the same row between the two clicks.
        focusCell(cell, !cell.hasAttribute('data-ec-processes'));
    });
    table.addEventListener('dblclick', event => {
        const cell = event.target.closest('[data-ec-field]');
        if (cell && !event.target.closest('a,button,input,select')) openCell(cell);
    });
    for (const eventName of ['pointerover', 'focusin']) {
        table.addEventListener(eventName, event => {
            const cell = event.target.closest('[data-ec-field]');
            if (cell) updateOverflowTitle(cell);
            if (eventName === 'focusin' && cell === event.target && selected !== cell) selectCell(cell);
        });
    }
    table.addEventListener('keydown', event => {
        const cell = event.target.closest('[data-ec-field]');
        if (!cell || event.target !== cell || event.ctrlKey || event.metaKey || event.altKey) return;
        if (cell.hasAttribute('data-ec-processes') && event.key === 'Enter' && !event.shiftKey) return;
        if (cell.hasAttribute('data-ec-editable') && event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            openCell(cell);
            return;
        }
        const neighbor = adjacentCell(cell, event.key, event.shiftKey);
        if (neighbor) {
            event.preventDefault();
            editIntent++;
            focusCell(neighbor);
        } else if (cell.hasAttribute('data-ec-editable') && (event.key === 'F2' || event.key.length === 1)) {
            event.preventDefault();
            openCell(cell, event.key === 'F2' ? null : event.key);
        }
    });

    async function applyFormat(property, value) {
        let cell = selected;
        while (cell?.isConnected) {
            const pending = stateFor(cell.parentElement).pending;
            if (!pending) break;
            await pending;
            cell = currentCell(cell);
        }
        if (!cell?.isConnected) return;
        const row = cell.parentElement;
        const field = cell.dataset.ecField;
        const state = stateFor(row);
        const colors = { ...state.colors[field] };
        if (value === null) delete colors[property];
        else colors[property] = property === 'bold' ? !isBold(cell) : value;
        if (Object.keys(colors).length) state.colors[field] = colors;
        else delete state.colors[field];
        cell.style.backgroundColor = colors.background || '';
        cell.style.color = colors.text || '';
        cell.style.fontWeight = colors.bold === undefined ? '' : (colors.bold ? '700' : '400');
        if (selected === cell) updatePalette();
        changed.add(row);
        await save(row);
    }

    async function deleteRow(cell) {
        const previousRow = cell?.parentElement;
        const id = previousRow?.dataset.ecEntry;
        if (!id || !cell.isConnected || deleting) return;
        if (typeof window.confirmDialog !== 'function') {
            status.textContent = 'The confirmation dialog could not be opened.';
            window.showNotification?.(status.textContent, 'error');
            return;
        }

        deleting = true;
        try {
            if (active?.cell.parentElement === previousRow) {
                if (!(await finishCell(active))) return;
            } else if (changed.has(previousRow) && !(await save(previousRow))) {
                return;
            }

            const row = currentCell(cell).parentElement;
            const number = row.querySelector('[data-ec-field="form_line"]').dataset.ecValue;
            const workorder = row.querySelector('[data-ec-field="workorder_number"]').dataset.ecValue;
            const label = workorder ? `row ${number} (${workorder})` : `row ${number}`;
            const removeProcess = row.dataset.ecRemovesStandaloneProcess === '1';
            if (!(await window.confirmDialog({
                title: removeProcess ? 'Archive EC and remove its TDR process?' : 'Delete EC row?',
                message: removeProcess
                    ? `Archive ${label} and remove its linked EC process from the part in TDR? Any PDFs will stay in the Work Order documents.`
                    : `Delete ${label} from the EC register? Any PDFs will stay in the Work Order documents.`,
                highlightText: label,
                okText: 'Delete row',
                danger: true,
            }))) return;

            const response = await fetch(row.dataset.ecUpdate, {
                method: 'DELETE',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
                body: JSON.stringify({ version: Number(row.dataset.ecVersion), remove_process: removeProcess }),
            });
            if (!response.ok) {
                const result = await response.json().catch(() => null);
                throw new Error(result?.errors?.version?.[0] || result?.errors?.entry?.[0] || result?.message || 'Could not delete the EC row.');
            }

            if (selected?.parentElement?.dataset.ecEntry === id) selectCell(null);
            register.ecWorksheet.removeRow(id);
            refreshGridFocus();
            status.textContent = 'Row deleted';
            window.showNotification?.('EC row deleted.', 'success');
        } catch (error) {
            status.textContent = error.message;
            window.showNotification?.(status.innerHTML, 'error');
        } finally {
            deleting = false;
        }
    }

    for (const { property, swatches, custom, reset } of palettes) {
        for (const swatch of swatches) {
            swatch.addEventListener('click', () => applyFormat(property, swatch.dataset.ecColorValue));
        }
        custom.addEventListener('change', () => applyFormat(property, custom.value));
        reset.addEventListener('click', () => applyFormat(property, null));
    }
    boldButton.addEventListener('click', () => applyFormat('bold'));
    suggestions.addEventListener('pointerdown', event => event.preventDefault());
    scroll.addEventListener('scroll', () => {
        if (active?.isWorkorder && !suggestions.hidden) placeSuggestions(active);
        if (approvalMenuEditor) positionApprovalMenu(approvalMenuEditor);
        if (active?.calendarAnchor) {
            const { left, top } = active.cell.getBoundingClientRect();
            if (left !== active.calendarAnchor.left || top !== active.calendarAnchor.top) active.calendar.close();
        }
    });
    window.addEventListener('resize', () => {
        moveSelectionFrame(selected);
        if (active?.isWorkorder && !suggestions.hidden) placeSuggestions(active);
        if (approvalMenuEditor) positionApprovalMenu(approvalMenuEditor);
        active?.calendar?.close();
    });
    table.addEventListener('paste', event => {
        const cell = event.target.closest('[data-ec-field]');
        const value = event.clipboardData?.getData('text');
        if (cell?.hasAttribute('data-ec-editable') && event.target === cell && value) {
            event.preventDefault();
            openCell(cell, value);
        }
    });

    register.ecInline = {
        deleteRow,
        selectRow(id) {
            const cell = table.querySelector(`[data-ec-entry="${CSS.escape(id)}"] [data-ec-field="description"]`);
            selectCell(cell);
        },
        refreshGridFocus() {
            if (selected && !selected.isConnected) selectCell(null);
            refreshGridFocus();
            moveSelectionFrame(selected);
        },
        async finishForFilter() {
            if (active && !(await finishCell(active))) return false;
            const results = await Promise.all(Array.from(changed, row => save(row)));
            if (results.every(Boolean)) {
                selectCell(null);
                return true;
            }
            return false;
        },
    };
    const position = JSON.parse(register.dataset.ecPosition || 'null');
    if (position?.select) {
        register.ecInline.selectRow(position.id);
    } else {
        refreshGridFocus();
        updatePalette();
    }

    document.addEventListener('click', async event => {
        const link = event.target.closest('a[href]');
        if ((!active && !changed.size) || !link || link.target === '_blank'
            || link.getAttribute('href').startsWith('#') || !/^https?:/.test(link.href)
            || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        event.stopPropagation();
        const saved = await register.ecInline.finishForFilter();
        if (saved && !changed.size) {
            window.location.assign(link.href);
            return;
        }
        if (typeof window.confirmDialog !== 'function') {
            status.textContent = 'Save or correct the worksheet changes before leaving.';
            window.showNotification?.(status.textContent, 'error');
            return;
        }
        const leave = await window.confirmDialog({
            title: 'Leave the EC worksheet?',
            message: 'Unsaved cell changes will be lost.',
            okText: 'Leave',
        });
        if (leave) window.location.assign(link.href);
    }, true);
})();
