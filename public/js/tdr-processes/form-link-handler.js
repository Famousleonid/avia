/**
 * FormLinkHandler - модуль для обработки ссылок на формы процессов
 * Добавляет vendor_id в URL при клике на кнопку "Form"
 */
class FormLinkHandler {
    /**
     * Инициализирует обработчики для ссылок на формы
     * @param {ParentNode} [root] - искать только внутри узла (например после AJAX); по умолчанию document
     */
    static init(root) {
        const scope = root && root.querySelectorAll ? root : document;
        const formLinks = scope.querySelectorAll('.form-link:not(.disabled)');
        formLinks.forEach(link => {
            link.addEventListener('click', function(e) {
                // Пропускаем неактивные ссылки
                if (this.classList.contains('disabled') || this.hasAttribute('aria-disabled')) {
                    e.preventDefault();
                    return;
                }
                e.preventDefault();
                FormLinkHandler.updateFormLinkUrl(this);
                const target = this.getAttribute('target');
                if (target === '_blank') {
                    window.open(this.href, '_blank');
                } else {
                    window.location.href = this.href;
                }
            });
        });
    }

    /**
     * Обновляет URL ссылки на форму с учетом выбранного vendor
     * @param {HTMLElement} link - Элемент ссылки
     */
    static updateFormLinkUrl(link) {
        const tdrProcessId = link.getAttribute('data-tdr-process-id');
        const process = link.getAttribute('data-process');
        const processNameId = link.getAttribute('data-process-name-id');

        // Сначала ищем вендор в той же строке таблицы / блоке процессов (TDR show, модалки), иначе — по всему document
        const row = link.closest('tr');
        const localRoot = row || link.closest('.processes-modal-body') || document;

        let vendorSelect = null;

        // Ищем селект vendor по tdrProcessId и process (для обычных процессов - несколько строк на tdr_process)
        if (tdrProcessId && process) {
            vendorSelect = localRoot.querySelector(
                `select.vendor-select[data-tdr-process-id="${tdrProcessId}"][data-process="${process}"]`
            )
                || document.querySelector(
                    `select.vendor-select[data-tdr-process-id="${tdrProcessId}"][data-process="${process}"]`
                );
        }

        // Если не нашли, ищем по tdrProcessId только (NDT с plus — одна строка без data-process на ссылке)
        if (!vendorSelect && tdrProcessId) {
            const pool = localRoot.querySelectorAll(`select.vendor-select[data-tdr-process-id="${tdrProcessId}"]`);
            vendorSelect = pool.length ? pool[0] : null;
            if (!vendorSelect) {
                const globalPool = document.querySelectorAll(`select.vendor-select[data-tdr-process-id="${tdrProcessId}"]`);
                vendorSelect = globalPool.length ? globalPool[0] : null;
            }
        }

        // Если не нашли, ищем по processNameId (групповые формы в модалке на полной странице процессов)
        if (!vendorSelect && processNameId) {
            vendorSelect = document.querySelector(
                `select.vendor-select[data-process-name-id="${processNameId}"]`
            );
        }

        const currentUrl = new URL(link.getAttribute('href') || link.href, window.location.origin);
        if (vendorSelect && vendorSelect.value) {
            currentUrl.searchParams.set('vendor_id', vendorSelect.value);
        } else {
            currentUrl.searchParams.delete('vendor_id');
        }
        if (link.classList.contains('travel-form-link')) {
            [...currentUrl.searchParams.keys()].filter(key => key.startsWith('row_vendor_ids[')).forEach(key => currentUrl.searchParams.delete(key));
            const processTable = link.closest('.tdr-processes-table') || link.closest('table') || localRoot;
            processTable.querySelectorAll('select.vendor-select:not(.traveler-vendor-select)[data-tdr-process-id]').forEach(select => {
                if (select.value && !select.disabled) {
                    currentUrl.searchParams.set(`row_vendor_ids[${select.dataset.tdrProcessId}][${select.dataset.process || '0'}]`, select.value);
                }
            });
        }
        link.setAttribute('href', currentUrl.pathname + currentUrl.search + currentUrl.hash);
    }
}

// Кнопки doc (2c.1) — теперь обычные ссылки на process-documents.view (новая
// вкладка, печать/Save PDF внутри неё); отдельный JS-обработчик не нужен.

// Экспорт для использования в других модулях
if (typeof module !== 'undefined' && module.exports) {
    module.exports = FormLinkHandler;
}




