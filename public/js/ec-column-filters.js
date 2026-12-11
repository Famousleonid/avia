(() => {
    const register = document.querySelector('[data-ec-column-state]');
    if (!register) return;

    const picker = register.querySelector('#ec-column-picker');
    const valueFields = picker.querySelector('[data-ec-value-fields]');
    const dateFields = picker.querySelector('[data-ec-date-fields]');
    const from = dateFields.querySelector('[data-ec-range-input=from]');
    const to = dateFields.querySelector('[data-ec-range-input=to]');
    const dateInputs = [from, to];
    window.initProjectDatePickers?.(dateFields);
    for (const input of dateInputs) input._projectDatePicker?.calendarContainer.classList.add('ec-cell-calendar');
    const search = picker.querySelector('input[type="search"]');
    const options = picker.querySelector('.ec-column-options');
    const message = picker.querySelector('.ec-column-message');
    const clear = picker.querySelector('[data-ec-column-clear]');
    const customer = register.querySelector('[data-ec-customer]');
    const customerClear = register.querySelector('[data-ec-customer-clear]');
    const sortButtons = register.querySelectorAll('[data-ec-sort]');
    const sortOptions = {
        '': { next: 'asc', arrow: '↕', state: 'none' },
        asc: { next: 'desc', arrow: '↑', state: 'ascending' },
        desc: { next: '', arrow: '↓', state: 'descending' },
    };
    const customerPicker = window.jQuery?.fn.select2
        ? window.jQuery(customer).select2({ width: '100%', minimumResultsForSearch: 0 })
        : null;
    const searchInputs = [
        { input: register.querySelector('[data-ec-quick-search]'), parameter: 'q' },
        ...Array.from(register.querySelectorAll('[data-ec-text-column]'), input => ({
            input,
            parameter: `text[${input.dataset.ecTextColumn}]`,
        })),
    ];
    const searchValues = () => searchInputs.map(({ input }) => input.value.trim());
    const correspondenceFilters = Array.from(register.querySelectorAll('[data-ec-correspondence-filter]'));
    const correspondenceValues = () => correspondenceFilters.map(input => input.checked);
    const dateColumns = new Map();
    let applied = { ...JSON.parse(register.dataset.ecColumnState) };
    for (const { dataset } of register.querySelectorAll('[data-ec-range-from]')) {
        dateColumns.set(dataset.ecColumn, { from: dataset.ecRangeFrom, to: dataset.ecRangeTo });
        const range = { from: dataset.ecRangeFromValue, to: dataset.ecRangeToValue };
        if (range.from || range.to) applied[dataset.ecColumn] = range;
    }
    let desired = { ...applied };
    let appliedSearch = searchValues();
    let appliedCorrespondence = correspondenceValues();
    let saveCorrespondence = false;
    let settingsWrite = Promise.resolve();
    let appliedCustomer = customer.value;
    let appliedSort = new URLSearchParams(register.dataset.ecFilterQuery).get('sort') ?? '';
    let desiredSort = appliedSort;
    const maxValues = 60;
    let trigger;
    let mode;
    let selection;
    let worksheetSearchTimer;
    let revision = 0;
    let outsideStart = false;

    function placePicker() {
        const bounds = trigger.getBoundingClientRect();
        const left = Math.max(8, Math.min(bounds.left, window.innerWidth - picker.offsetWidth - 8));
        const below = bounds.bottom + 4;
        const above = bounds.top - picker.offsetHeight - 4;
        const top = below + picker.offsetHeight <= window.innerHeight - 8 ? below : Math.max(8, above);
        picker.style.left = `${left}px`;
        picker.style.top = `${top}px`;
    }

    function closePicker(returnFocus = false) {
        if (!trigger) return;
        for (const input of dateInputs) input._projectDatePicker?.close();
        trigger.setAttribute('aria-expanded', 'false');
        picker.hidden = true;
        if (returnFocus) trigger.focus();
        trigger = null;
    }

    function syncSelection() {
        for (const checkbox of options.querySelectorAll('input')) {
            checkbox.checked = selection.has(checkbox.value) === (mode === 'i');
        }
        clear.disabled = !desired[trigger.dataset.ecColumn];
    }

    function loadOptions() {
        const { values, more } = register.ecWorksheet.columnOptions(trigger.dataset.ecColumn, search.value, maxValues);
        options.replaceChildren(...values.map(value => {
            const label = document.createElement('label');
            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.className = 'form-check-input';
            checkbox.value = value.id;
            label.append(checkbox, value.label || '(Blanks)');
            return label;
        }));
        search.hidden = !more && !search.value;
        message.textContent = more ? 'Showing 60 values. Search to narrow the list.' : (values.length ? '' : 'No matching values.');
        syncSelection();
        placePicker();
        if (document.activeElement === picker) {
            (search.hidden ? options.querySelector('input') : search)?.focus({ preventScroll: true });
        }
    }

    function submitValues(reset = false) {
        const column = trigger.dataset.ecColumn;
        if (selection.size > maxValues) {
            message.textContent = 'Select up to 60 values for this column.';
            return;
        }
        if (reset || selection.size === 0) {
            delete desired[column];
        } else {
            desired[column] = mode + Array.from(selection).join(',');
        }
        syncSelection();
        applyFilters();
    }

    function submitRange() {
        if (!trigger || dateFields.hidden) return;
        const column = trigger.dataset.ecColumn;
        const [start, end] = dateInputs.map(input => {
            if (!input.value.trim()) return '';
            const date = input._projectDatePicker?.parseDate(input.value.trim(), 'd/M/Y');
            return date ? window.flatpickr.formatDate(date, 'Y-m-d') : null;
        });
        if (start === null || end === null) {
            message.textContent = 'Enter a date as dd/Mmm/yyyy, for example 09/Dec/2026.';
            return;
        }
        if (start && end && start > end) {
            message.textContent = 'Choose an end date on or after the start date.';
            return;
        }
        if (start || end) desired[column] = { from: start, to: end };
        else delete desired[column];
        message.textContent = '';
        clear.disabled = !desired[column];
        applyFilters();
    }

    function setRange(range = {}) {
        for (const input of dateInputs) {
            const value = range[input.dataset.ecRangeInput];
            const calendar = input._projectDatePicker;
            if (!calendar) input.value = '';
            else if (value) calendar.setDate(window.flatpickr.parseDate(value, 'Y-m-d'), false);
            else calendar.clear(false);
        }
    }

    function saveCorrespondenceSettings(values) {
        const selection = Object.fromEntries(correspondenceFilters.map(({ dataset }, index) =>
            [dataset.ecCorrespondenceFilter, values[index]]));
        settingsWrite = settingsWrite.then(async () => {
            const saved = await window.UserUiSettings?.set(register.dataset.ecCorrespondenceScope, 'correspondence', selection,
                { keepalive: true, spinner: false });
            if (!saved) window.showNotification?.('Could not remember the EC correspondence filters.', 'error');
        });
    }

    async function applyFilters() {
        clearTimeout(worksheetSearchTimer);
        const target = { ...desired };
        const queries = searchValues();
        const correspondence = correspondenceValues();
        const selectedCustomer = customer.value;
        const sort = desiredSort;
        const current = ++revision;
        const destination = new URL(register.dataset.ecRegisterUrl);
        destination.search = window.location.search;
        destination.searchParams.delete('after_created_at');
        destination.searchParams.delete('after_entry');
        destination.searchParams.delete('wo_sort');
        if (sort) destination.searchParams.set('sort', sort);
        else destination.searchParams.delete('sort');
        if (selectedCustomer && selectedCustomer !== 'legacy') destination.searchParams.set('customer', selectedCustomer);
        else destination.searchParams.delete('customer');
        searchInputs.forEach(({ parameter }, index) => {
            if (queries[index]) destination.searchParams.set(parameter, queries[index]);
            else destination.searchParams.delete(parameter);
        });
        correspondenceFilters.forEach(({ dataset }, index) => {
            if (correspondence[index]) destination.searchParams.set(dataset.ecCorrespondenceFilter, '1');
            else destination.searchParams.delete(dataset.ecCorrespondenceFilter);
        });
        for (const params of dateColumns.values()) {
            destination.searchParams.delete(params.from);
            destination.searchParams.delete(params.to);
        }
        for (const [key] of Array.from(destination.searchParams)) {
            if (key.startsWith('columns[')) destination.searchParams.delete(key);
        }
        for (const [column, state] of Object.entries(target)) {
            if (typeof state === 'string') {
                destination.searchParams.set(`columns[${column}]`, state);
            } else {
                const params = dateColumns.get(column);
                if (state.from) destination.searchParams.set(params.from, state.from);
                if (state.to) destination.searchParams.set(params.to, state.to);
            }
        }
        try {
            const changed = await register.ecWorksheet.filter(destination.href);
            if (current !== revision) return;
            if (!changed) throw new Error('Finish the unsaved cell edit before filtering.');
            applied = target;
            appliedSearch = queries;
            appliedCorrespondence = correspondence;
            if (saveCorrespondence) {
                saveCorrespondence = false;
                saveCorrespondenceSettings(correspondence);
            }
            appliedCustomer = selectedCustomer;
            appliedSort = sort;
            syncControls();
        } catch (error) {
            if (current !== revision) return;
            saveCorrespondence = false;
            desired = { ...applied };
            desiredSort = appliedSort;
            if (customer.value === selectedCustomer) {
                customer.value = appliedCustomer;
                customerPicker?.trigger('change.select2');
                customerClear.hidden = !customer.value;
            }
            searchInputs.forEach(({ input }, index) => {
                if (input.value.trim() === queries[index]) input.value = appliedSearch[index];
            });
            correspondenceFilters.forEach((input, index) => {
                if (input.checked === correspondence[index]) input.checked = appliedCorrespondence[index];
            });
            if (trigger) {
                restorePicker();
                message.textContent = error.message;
            } else {
                window.showNotification?.(error.message, 'error');
            }
        }
    }

    function restorePicker() {
        const column = trigger.dataset.ecColumn;
        const date = dateColumns.has(column);
        dateFields.hidden = !date;
        valueFields.hidden = date;
        picker.dataset.kind = date ? 'date' : 'values';
        if (date) {
            from.setAttribute('aria-label', `${trigger.dataset.ecColumnLabel} from`);
            to.setAttribute('aria-label', `${trigger.dataset.ecColumnLabel} to`);
            setRange(desired[column]);
            clear.disabled = !desired[column];
            return;
        }
        const saved = desired[column] || 'i';
        mode = saved[0];
        selection = new Set(saved.slice(1).split(',').filter(Boolean));
        syncSelection();
    }

    function syncControls() {
        const [column, direction] = appliedSort.split(':');
        for (const button of sortButtons) {
            const active = button.dataset.ecSort === column;
            const option = sortOptions[active ? direction : ''];
            const label = option.next ? `Sort ${button.dataset.ecSortLabel} ${sortOptions[option.next].state}` : 'Restore original row order';
            register.querySelector(`[data-ec-sort-heading="${button.dataset.ecSort}"]`).setAttribute('aria-sort', option.state);
            button.querySelector('[data-ec-sort-arrow]').textContent = option.arrow;
            button.setAttribute('aria-label', label);
            button.title = label;
            button.classList.toggle('ec-column-trigger-active', active);
        }
        customer.classList.toggle('ec-column-trigger-active', Boolean(appliedCustomer));
        if (!applied.customer) customer.querySelector('option[value=legacy]')?.remove();
        for (const button of register.querySelectorAll('[data-ec-column]')) {
            const state = applied[button.dataset.ecColumn];
            const active = Boolean(state);
            let label = button.dataset.ecColumnDefault;
            if (active) {
                if (dateColumns.has(button.dataset.ecColumn)) label = 'Range';
                else label = `${state.slice(1).split(',').filter(Boolean).length} ${state[0] === 'x' ? 'excluded' : 'selected'}`;
            }
            button.querySelector('span').textContent = label;
            button.classList.toggle('ec-column-trigger-active', active);
            button.setAttribute('aria-label', `Filter ${button.dataset.ecColumnLabel}${active ? ' (active)' : ''}`);
        }
        searchInputs.forEach(({ input }, index) => {
            const column = input.dataset.ecTextColumn;
            if (column) input.classList.toggle('ec-column-trigger-active', Boolean(appliedSearch[index] || applied[column]));
        });
    }

    register.addEventListener('click', event => {
        const button = event.target.closest('[data-ec-column]');
        if (!button) return;
        const wasOpen = trigger === button;
        closePicker();
        if (wasOpen) return;

        trigger = button;
        picker.querySelector('strong').textContent = `Filter ${button.dataset.ecColumnLabel}`;
        search.value = '';
        search.hidden = true;
        message.textContent = '';
        trigger.setAttribute('aria-expanded', 'true');
        picker.hidden = false;
        restorePicker();
        placePicker();
        picker.focus({ preventScroll: true });
        if (dateFields.hidden) loadOptions();
    });

    search.addEventListener('input', loadOptions);
    options.addEventListener('change', event => {
        const checkbox = event.target;
        if (checkbox.checked === (mode === 'i')) {
            selection.add(checkbox.value);
        } else {
            selection.delete(checkbox.value);
        }
        if (selection.size > maxValues) {
            selection.delete(checkbox.value);
            syncSelection();
            message.textContent = 'Select up to 60 values for this column.';
            return;
        }
        submitValues();
    });
    dateFields.addEventListener('change', submitRange);
    clear.addEventListener('click', () => {
        if (!dateFields.hidden) {
            setRange();
            submitRange();
            return;
        }
        mode = 'i';
        selection.clear();
        submitValues(true);
    });
    picker.querySelector('[data-ec-filter-close]').addEventListener('click', () => closePicker(true));
    const isOutside = target => !picker.contains(target) && !target.closest('[data-ec-column]')
        && !dateInputs.some(input => input._projectDatePicker?.calendarContainer.contains(target));
    document.addEventListener('pointerdown', event => { outsideStart = isOutside(event.target); });
    document.addEventListener('click', event => {
        if (trigger && (outsideStart || event.detail === 0) && isOutside(event.target)) closePicker();
    });
    document.addEventListener('keydown', event => {
        if (trigger && event.key === 'Escape') closePicker(true);
    });
    register.querySelector('.ec-table-scroll').addEventListener('scroll', event => {
        if (!trigger) return;
        const cell = trigger.getBoundingClientRect();
        const area = event.currentTarget.getBoundingClientRect();
        if (cell.left < area.left || cell.right > area.right) closePicker();
        else placePicker();
    });
    window.addEventListener('resize', () => { if (trigger) placePicker(); });
    function applyCustomer() {
        closePicker();
        customerClear.hidden = !customer.value;
        if (customer.value !== 'legacy') delete desired.customer;
        applyFilters();
    }
    customerClear.addEventListener('click', () => {
        customer.value = '';
        if (customerPicker) {
            customerPicker.trigger('change');
            customerPicker.next().find('.select2-selection').trigger('focus');
        } else {
            applyCustomer();
            customer.focus();
        }
    });
    if (customerPicker) {
        const selection = customerPicker.next().find('.select2-selection');
        selection.attr('aria-labelledby', `ec-customer-heading ${selection.attr('aria-labelledby')}`);
        customerPicker.on('select2:open', () => {
            closePicker();
            const dropdown = document.querySelector('.select2-container--open .select2-dropdown');
            dropdown?.classList.add('ec-customer-dropdown');
            const field = dropdown?.querySelector('.select2-search__field');
            field?.setAttribute('placeholder', 'Search customers…');
            field?.setAttribute('aria-label', 'Search customers');
        }).on('change', applyCustomer);
    } else {
        customer.addEventListener('change', applyCustomer);
    }
    for (const { input } of searchInputs) {
        input.addEventListener('input', () => {
            if (input.dataset.ecTextColumn) delete desired[input.dataset.ecTextColumn];
            clearTimeout(worksheetSearchTimer);
            worksheetSearchTimer = setTimeout(applyFilters, 80);
        });
    }
    for (const button of sortButtons) {
        button.addEventListener('click', () => {
            const [column, direction] = desiredSort.split(':');
            const next = sortOptions[button.dataset.ecSort === column ? direction : ''].next;
            desiredSort = next ? `${button.dataset.ecSort}:${next}` : '';
            applyFilters();
        });
    }
    for (const input of correspondenceFilters) {
        input.addEventListener('change', () => {
            if (input.checked) {
                for (const other of correspondenceFilters) {
                    if (other !== input) other.checked = false;
                }
            }
            saveCorrespondence = true;
            applyFilters();
        });
    }
    syncControls();
})();
