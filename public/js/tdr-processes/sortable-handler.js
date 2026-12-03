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
    static init(updateOrderUrl, onOrderUpdated, tbody = document.getElementById('sortable-tbody')) {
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
                try {
                    await SortableHandler.updateProcessOrder(SortableHandler.collectProcessOrder(tbody), updateOrderUrl, onOrderUpdated);
                } catch (error) {
                    previousRows.forEach(row => tbody.appendChild(row));
                    SortableHandler.renumberVisualRows(tbody);
                    window.showNotification(error.message || 'Could not save process order.', 'error');
                } finally {
                    sortable.option('disabled', false);
                }
            }
        });

        return sortable;
    }

    /**
     * Отправляет запрос на обновление порядка процессов
     * @param {Array} newOrder - Новый порядок процессов
     * @param {string} updateOrderUrl - URL для обновления
     * @param {Function} onOrderUpdated - Callback при успехе
     */
    static updateProcessOrder(newOrder, updateOrderUrl, onOrderUpdated) {
        const csrfToken = document.querySelector('meta[name="csrf-token"]');
        if (!updateOrderUrl || !csrfToken) {
            return Promise.reject(new Error('Reload the page before changing process order.'));
        }
        return fetch(updateOrderUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken.content,
                'Accept': 'application/json',
            },
            body: JSON.stringify({ process_ids: newOrder.map(item => item.id) }),
        }).then(async response => {
            const data = await response.json();
            if (!response.ok || !data.success) throw new Error(data.message || 'Could not save process order.');
            if (onOrderUpdated) onOrderUpdated(data);
            return data;
        });
    }
}

// Экспорт для использования в других модулях
if (typeof module !== 'undefined' && module.exports) {
    module.exports = SortableHandler;
}

