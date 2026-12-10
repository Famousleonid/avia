/**
 * SortableHandler - модуль для обработки drag & drop функциональности
 * Использует библиотеку SortableJS для изменения порядка процессов
 */
class SortableHandler {
    static assembleTravelerBlocks(tbody) {
        const table = tbody.closest('table');
        const groups = new Map();
        Array.from(tbody.children).forEach(row => {
            const group = Number(row.dataset.figTravelerGroup || 0);
            if (!row.matches('tr[data-id]') || !group) return;
            if (!groups.has(group)) groups.set(group, []);
            groups.get(group).push(row);
        });
        // Standalone page uses intrinsic columns; retain those proportions inside
        // each nested group instead of letting its cells become equal-width.
        if (groups.size && table.getBoundingClientRect().width > 0 && !table.querySelector(':scope > colgroup')) {
            const columns = document.createElement('colgroup');
            const width = table.getBoundingClientRect().width;
            Array.from(table.tHead.rows[0].cells).forEach(cell => {
                const column = document.createElement('col');
                column.style.width = (cell.getBoundingClientRect().width / width * 100) + '%';
                columns.appendChild(column);
            });
            table.prepend(columns);
        }
        groups.forEach((rows, group) => {
            const block = document.createElement('tr');
            block.className = 'traveler-sort-block process-sort-unit';
            block.dataset.sortBlock = String(group);
            block.dataset.processIds = JSON.stringify([...new Set(rows.map(row => row.dataset.id))]);
            const cell = document.createElement('td');
            cell.colSpan = Array.from(table.tHead.rows[0].cells).reduce((n, cell) => n + cell.colSpan, 0);
            const inner = document.createElement('table');
            inner.className = table.className + ' traveler-block-table';
            const columns = table.querySelector(':scope > colgroup');
            if (columns) inner.appendChild(columns.cloneNode(true));
            const heading = inner.createTHead().insertRow().insertCell();
            heading.colSpan = cell.colSpan;
            heading.className = 'traveler-block-heading';
            heading.textContent = '⠿ Traveler ' + group;
            heading.title = 'Drag the whole Traveler';
            const members = inner.createTBody();
            rows[0].before(block);
            rows.forEach(row => members.appendChild(row));
            cell.appendChild(inner);
            block.appendChild(cell);
        });
        Array.from(tbody.children).filter(row => row.matches('tr[data-id]'))
            .forEach(row => row.classList.add('process-sort-unit'));
        SortableHandler.renumberVisualRows(tbody);
    }

    static processIds(element) {
        return element.dataset.processIds
            ? JSON.parse(element.dataset.processIds).map(String)
            : [element.getAttribute('data-id') || element.value];
    }
    /**
     * Пересчитывает визуальную нумерацию всех строк процессов после сортировки.
     * Служебные строки Add/Create без data-id в нумерацию не входят.
     *
     * @param {HTMLElement} tbody
     */
    static renumberVisualRows(tbody) {
        if (!tbody) return;

        Array.from(tbody.querySelectorAll('tr[data-id]'))
            .forEach((row, index) => {
                const numberCell = row.querySelector('.process-row-number-cell');
                if (numberCell) numberCell.textContent = String(index + 1);
            });
    }

    /**
     * Собирает порядок именно записей TdrProcess. Состояние кнопок и полей внутри
     * строки не влияет на участие строки в сортировке.
     *
     * @param {HTMLElement} tbody
     * @returns {Array<{id: string, sort_order: number}>}
     */
    static collectProcessOrder(tbody) {
        const seenIds = new Set();

        return Array.from(tbody.children)
            .filter(row => row.matches && row.matches('tr[data-id], tr[data-sort-block]'))
            .reduce((order, row) => {
                SortableHandler.processIds(row).forEach(id => {
                    if (!id || seenIds.has(id)) return;
                    seenIds.add(id);
                    order.push({ id, sort_order: order.length + 1 });
                });

                return order;
            }, []);
    }

    /**
     * Инициализирует drag & drop для таблицы процессов
     * @param {string} updateOrderUrl - URL для обновления порядка
     * @param {Function} onOrderUpdated - Callback при успешном обновлении
     */
    static init(updateOrderUrl, onOrderUpdated, tbody = document.getElementById('sortable-tbody'), refreshMerged = null) {
        if (!tbody) {
            console.warn('Element #sortable-tbody not found');
            return;
        }

        Sortable.get(tbody)?.destroy();
        SortableHandler.assembleTravelerBlocks(tbody);
        let previousRows = [];
        const sortable = Sortable.create(tbody, {
            animation: 150,
            ghostClass: 'process-sort-ghost',
            dragClass: 'process-sort-drag',
            fallbackClass: 'process-sort-drag',
            forceFallback: true,
            fallbackOnBody: true,
            fallbackTolerance: 5,
            draggable: 'tr.process-sort-unit',
            filter: '[data-process-no-drag], a, button, input, select, textarea, label, form, [data-process-ro-delete-tooltip]',
            preventOnFilter: false,
            onChoose: function() {
                previousRows = Array.from(tbody.children);
            },
            onStart: function(evt) {
                window.getSelection()?.removeAllRanges();
                // A body-level drag preview escapes the table's bounded scroll area.
                const preview = document.querySelector('body > .process-sort-drag');
                if (preview) {
                    preview.style.width = evt.item.getBoundingClientRect().width + 'px';
                    Array.from(evt.item.cells).forEach((cell, index) => {
                        preview.cells[index].style.width = cell.getBoundingClientRect().width + 'px';
                    });
                }
            },
            onMove: function(evt) {
                return evt.related.matches('tr.process-sort-unit');
            },
            onEnd: async function(evt) {
                if (evt.oldIndex === evt.newIndex) return;
                SortableHandler.renumberVisualRows(tbody);
                sortable.option('disabled', true);
                let saved = false;
                let mergedData = null;
                const refresh = refreshMerged || (() => SortableHandler.refreshStandalone(tbody, updateOrderUrl, onOrderUpdated));
                try {
                    const data = await SortableHandler.updateProcessOrder(SortableHandler.collectProcessOrder(tbody), updateOrderUrl);
                    saved = true;
                    if (data.merged) {
                        mergedData = data;
                        await SortableHandler.showMerged(tbody, data, refresh);
                    }
                    if (onOrderUpdated) await onOrderUpdated(data);
                } catch (error) {
                    if (!saved) {
                        previousRows.forEach(row => tbody.appendChild(row));
                        SortableHandler.renumberVisualRows(tbody);
                    } else if (mergedData && tbody.isConnected) {
                        SortableHandler.offerMergeRefresh(tbody, mergedData, refresh);
                        return;
                    }
                    if (!error.cancelled) window.showNotification(error.message || 'Could not save process order.', 'error');
                } finally {
                    if (tbody.isConnected && !tbody.inert) sortable.option('disabled', false);
                }
            }
        });

        return sortable;
    }

    static async showMerged(tbody, data, refresh) {
        if (!tbody.isConnected) return;
        const scroll = [];
        for (let el = tbody.parentElement; el; el = el.parentElement) scroll.push([el.scrollTop, el.scrollLeft]);
        const oldPositions = new Map([...tbody.querySelectorAll('tr[data-id]')].map(row => [row.dataset.id, row.getBoundingClientRect().top]));
        const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const animations = [];
        tbody.inert = true;
        try {
            if (!reduced) for (const group of data.merge_groups || []) {
                const target = tbody.querySelector(`tr[data-id="${Number(group[0])}"]`);
                if (!target) continue;
                for (const id of group.slice(1)) {
                    const row = tbody.querySelector(`tr[data-id="${Number(id)}"]`);
                    if (!row) continue;
                    const dy = target.getBoundingClientRect().top - row.getBoundingClientRect().top;
                    animations.push(row.animate([{opacity: 1, transform: 'translateY(0)'}, {opacity: 0, transform: `translateY(${dy}px) scaleY(.35)`}],
                        {duration: 420, easing: 'ease-in-out', fill: 'forwards'}));
                }
            }
            await Promise.all(animations.map(animation => animation.finished.catch(() => {})));
            const fresh = await refresh();
            if (!fresh?.isConnected) return; // The user selected another part while saving.
            let level = 0;
            for (let el = fresh.parentElement; el && level < scroll.length; el = el.parentElement, level++) {
                [el.scrollTop, el.scrollLeft] = scroll[level];
            }
            const survivors = new Set((data.merge_groups || []).map(group => String(group[0])));
            if (!reduced) fresh.querySelectorAll('tr[data-id]').forEach(row => {
                const before = oldPositions.get(row.dataset.id);
                if (before !== undefined) row.animate([{transform: `translateY(${before - row.getBoundingClientRect().top}px)`}, {transform: 'translateY(0)'}], {duration: 260, easing: 'ease-out'});
                if (survivors.has(row.dataset.id)) [...row.cells].forEach(cell => cell.animate(
                    [{backgroundColor: 'rgba(13, 202, 240, .35)'}, {backgroundColor: getComputedStyle(cell).backgroundColor}], {duration: 850, easing: 'ease-out'}));
            });
        } finally {
            animations.forEach(animation => animation.cancel());
        }
    }

    static offerMergeRefresh(tbody, data, refresh) {
        tbody.inert = true; // The merge is committed: never restore stale, deleted rows as editable.
        const notice = document.createElement('div');
        notice.className = 'alert alert-warning d-flex flex-wrap gap-2 align-items-center';
        notice.setAttribute('role', 'status');
        notice.append('Merge saved. The process table could not be refreshed. ');
        const retry = document.createElement('button');
        retry.type = 'button'; retry.className = 'btn btn-sm btn-outline-primary'; retry.textContent = 'Refresh processes';
        notice.append(retry);
        tbody.closest('table').before(notice);
        retry.addEventListener('click', async () => {
            retry.disabled = true;
            try { await SortableHandler.showMerged(tbody, data, refresh); notice.remove(); }
            catch (_) { retry.disabled = false; }
        });
    }

    static async refreshStandalone(tbody, updateOrderUrl, onOrderUpdated) {
        const response = await fetch(window.location.href, {cache: 'no-store', headers: {Accept: 'text/html'}, spinner: false});
        if (!response.ok) throw new Error('Could not refresh processes.');
        const documentCopy = new DOMParser().parseFromString(await response.text(), 'text/html');
        const fresh = documentCopy.getElementById('sortable-tbody');
        if (!fresh) throw new Error('Process table missing from response.');
        if (!tbody.isConnected) return null;
        Sortable.get(tbody)?.destroy();
        tbody.replaceWith(fresh);
        SortableHandler.init(updateOrderUrl, onOrderUpdated, fresh);
        if (typeof VendorHandler !== 'undefined') VendorHandler.initVendorSelects();
        if (typeof FormLinkHandler !== 'undefined') FormLinkHandler.init(fresh);
        return fresh;
    }

    /**
     * Отправляет запрос на обновление порядка процессов
     * @param {Array} newOrder - Новый порядок процессов
     * @param {string} updateOrderUrl - URL для обновления
     * @param {Function} onOrderUpdated - Callback при успехе
     */
    static async updateProcessOrder(newOrder, updateOrderUrl) {
        const csrfToken = document.querySelector('meta[name="csrf-token"]');
        if (!updateOrderUrl || !csrfToken) {
            return Promise.reject(new Error('Reload the page before changing process order.'));
        }
        const send = (mergeToken) => fetch(updateOrderUrl, {
            method: 'POST',
            spinner: false,
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken.content,
                'Accept': 'application/json',
            },
            body: JSON.stringify({ process_ids: newOrder.map(item => item.id), ...(mergeToken ? {merge_token: mergeToken} : {}) }),
        });
        let response = await send();
        let data = await response.json();
        let mergeGroups = [];
        if (data.confirmation_required) {
            mergeGroups = data.merge_groups || [];
            if (typeof window.confirmDialog !== 'function') throw new Error('Confirmation is unavailable. Reload the page before merging Machining.');
            const confirmed = await window.confirmDialog({title: 'Merge Machining', message: data.message, okText: 'Merge', cancelText: 'Cancel'});
            if (!confirmed) { const error = new Error('Merge cancelled'); error.cancelled = true; throw error; }
            response = await send(data.merge_token);
            data = await response.json();
            if (data.confirmation_required) throw new Error('The processes changed while confirmation was open. Reload and try again.');
        }
        if (!response.ok || !data.success) throw new Error(data.message || 'Could not save process order.');
        if (data.merged) data.merge_groups = mergeGroups;
        return data;
    }
}

// Экспорт для использования в других модулях
if (typeof module !== 'undefined' && module.exports) {
    module.exports = SortableHandler;
}

