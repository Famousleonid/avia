{{--
    Скрипты для настроек печати форм процессов.
    Переменные: $module, $formConfig (storage_key, ndt_table_rows, stress_table_rows, other_table_rows)
--}}
@php
    $storageKey = $formConfig['storage_key'] ?? 'processesForm_print_settings';
    $defaultNdt = $formConfig['ndt_table_rows'] ?? 17;
    $defaultStress = $formConfig['stress_table_rows'] ?? 21;
    $defaultOther = $formConfig['other_table_rows'] ?? 21;
    $defaultContainerWidth = $formConfig['container_max_width'] ?? 1200;
    $defaultNdtProcessFontSize = $formConfig['ndt_process_font_size'] ?? 16;
    $isTravelForm = ($module ?? '') === 'travel-form';
@endphp
<script>
if (typeof window.processesFormScriptInitialized === 'undefined') {
    window.processesFormScriptInitialized = true;

    // Multiline specifications use space otherwise occupied by blank writing rows.
    function restoreProcessBlankRows() {
        document.querySelectorAll('[data-hidden-for-process-height]').forEach(row => {
            row.classList.remove('print-hide-row');
            row.removeAttribute('data-hidden-for-process-height');
        });
    }
    function fitProcessBlankRows() {
        restoreProcessBlankRows();
        document.querySelectorAll('.form-page-block').forEach(block => {
            const pageHeight = parseFloat(getComputedStyle(block).minHeight);
            if (!Number.isFinite(pageHeight) || pageHeight <= 0) return;
            const blanks = Array.from(block.querySelectorAll('.empty-row')).reverse();
            for (const row of blanks) {
                if (block.getBoundingClientRect().height <= pageHeight + 1) break;
                if (row.classList.contains('print-hide-row')) continue;
                row.dataset.hiddenForProcessHeight = '1';
                row.classList.add('print-hide-row');
            }
        });
    }

    const PRINT_SETTINGS_KEY = '{{ $storageKey }}';
    const IS_TRAVEL_FORM = @json($isTravelForm);
    const PRINT_SETTINGS_LAYOUT_VERSION = IS_TRAVEL_FORM ? 'travel-form-v2' : 'process-form-v2';
    const defaultSettings = {
        layoutVersion: PRINT_SETTINGS_LAYOUT_VERSION,
        pageMargin: '8mm',
        bodyWidth: '100%',
        bodyHeight: '100%',
        bodyMarginLeft: '0px',
        containerMaxWidth: '100%',
        containerPadding: '0px',
        containerMarginLeft: '0px',
        containerMarginRight: '0px',
        containerMaxHeight: '100vh',
        footerWidth: '100%',
        footerFontSize: '12px',
        footerPadding: '0',
        footerBottom: '0px',
        ndtTableRows: '{{ $defaultNdt }}',
        stressTableRows: '{{ $defaultStress }}',
        otherTableRows: '{{ $defaultOther }}',
        tableDataFontSize: '13',
        componentNameFontSize: '16',
        ndtProcessFontSize: '{{ $defaultNdtProcessFontSize }}',
        ndtTableDataFontSize: '13',
        stressTableDataFontSize: '13',
        otherTableDataFontSize: '13'
    };

    function normalizePrintSettings(settings) {
        const normalized = Object.assign({}, defaultSettings, settings || {});
        const saved = settings || {};
        const isCurrentLayout = saved.layoutVersion === PRINT_SETTINGS_LAYOUT_VERSION;
        const tableDataFontSize = isCurrentLayout
            ? (saved.tableDataFontSize || saved.otherTableDataFontSize || saved.ndtTableDataFontSize || saved.stressTableDataFontSize || defaultSettings.tableDataFontSize)
            : defaultSettings.tableDataFontSize;
        if (IS_TRAVEL_FORM && !isCurrentLayout) {
            normalized.otherTableRows = defaultSettings.otherTableRows;
        }
        Object.assign(normalized, {
            layoutVersion: PRINT_SETTINGS_LAYOUT_VERSION,
            pageMargin: '8mm',
            bodyWidth: '100%',
            bodyHeight: '100%',
            bodyMarginLeft: '0px',
            containerMaxWidth: '100%',
            containerPadding: '0px',
            containerMarginLeft: '0px',
            containerMarginRight: '0px',
            footerWidth: '100%',
            footerFontSize: '12px',
            footerPadding: '0',
            footerBottom: '0px',
            componentNameFontSize: '16',
            ndtProcessFontSize: defaultSettings.ndtProcessFontSize,
            tableDataFontSize: tableDataFontSize,
            ndtTableDataFontSize: tableDataFontSize,
            stressTableDataFontSize: tableDataFontSize,
            otherTableDataFontSize: tableDataFontSize
        });
        return normalized;
    }

    function loadPrintSettings() {
        const saved = window.UserScopedStorage.getItem(PRINT_SETTINGS_KEY);
        if (saved) {
            try { return normalizePrintSettings(JSON.parse(saved)); } catch (e) { return normalizePrintSettings(defaultSettings); }
        }
        return normalizePrintSettings(defaultSettings);
    }

    window.savePrintSettings = function() {
        try {
            const saved = loadPrintSettings();
            const g = (id) => document.getElementById(id);
            const settings = normalizePrintSettings({
                layoutVersion: PRINT_SETTINGS_LAYOUT_VERSION,
                pageMargin: (g('pageMargin')?.value ?? parseFloat(saved.pageMargin) ?? 1) + 'mm',
                bodyWidth: (g('bodyWidth')?.value ?? parseFloat(saved.bodyWidth) ?? 98) + '%',
                bodyHeight: (g('bodyHeight')?.value ?? parseFloat(saved.bodyHeight) ?? 99) + '%',
                bodyMarginLeft: (g('bodyMarginLeft')?.value ?? parseFloat(saved.bodyMarginLeft) ?? 2) + 'px',
                containerMaxWidth: (g('containerMaxWidth')?.value ?? parseFloat(saved.containerMaxWidth) ?? 1200) + 'px',
                containerPadding: (g('containerPadding')?.value ?? parseFloat(saved.containerPadding) ?? 5) + 'px',
                containerMarginLeft: (g('containerMarginLeft')?.value ?? parseFloat(saved.containerMarginLeft) ?? 10) + 'px',
                containerMarginRight: (g('containerMarginRight')?.value ?? parseFloat(saved.containerMarginRight) ?? 10) + 'px',
                containerMaxHeight: g('containerMaxHeight')?.value ?? saved.containerMaxHeight ?? '100vh',
                footerWidth: (g('footerWidth')?.value ?? parseFloat(saved.footerWidth) ?? 800) + 'px',
                footerFontSize: (g('footerFontSize')?.value ?? parseFloat(saved.footerFontSize) ?? 12) + 'px',
                footerPadding: g('footerPadding')?.value ?? saved.footerPadding ?? '3px 3px',
                footerBottom: (g('footerBottom')?.value ?? parseFloat(saved.footerBottom) ?? 0) + 'px',
                ndtTableRows: g('ndtTableRows')?.value ?? saved.ndtTableRows ?? defaultSettings.ndtTableRows,
                stressTableRows: g('stressTableRows')?.value ?? saved.stressTableRows ?? defaultSettings.stressTableRows,
                otherTableRows: g('otherTableRows')?.value ?? saved.otherTableRows ?? defaultSettings.otherTableRows,
                tableDataFontSize: g('tableDataFontSize')?.value ?? saved.tableDataFontSize ?? defaultSettings.tableDataFontSize,
                componentNameFontSize: g('componentNameFontSize')?.value ?? saved.componentNameFontSize ?? defaultSettings.componentNameFontSize,
                ndtProcessFontSize: g('ndtProcessFontSize')?.value ?? saved.ndtProcessFontSize ?? defaultSettings.ndtProcessFontSize,
                ndtTableDataFontSize: g('ndtTableDataFontSize')?.value ?? saved.ndtTableDataFontSize ?? defaultSettings.ndtTableDataFontSize,
                stressTableDataFontSize: g('stressTableDataFontSize')?.value ?? saved.stressTableDataFontSize ?? defaultSettings.stressTableDataFontSize,
                otherTableDataFontSize: g('otherTableDataFontSize')?.value ?? saved.otherTableDataFontSize ?? defaultSettings.otherTableDataFontSize
            });
            const persistSettings = window.UserScopedStorage.setItem(PRINT_SETTINGS_KEY, JSON.stringify(settings));
            applyPrintSettings(settings);
            const modal = window.bootstrap?.Modal?.getInstance(document.getElementById('printSettingsModal'));
            const reloadAfterPersist = () => Promise.resolve(persistSettings).finally(() => setTimeout(() => window.location.reload(), 100));
            if (modal) {
                document.getElementById('printSettingsModal').addEventListener('hidden.bs.modal', reloadAfterPersist, { once: true });
                modal.hide();
            } else {
                reloadAfterPersist();
            }
        } catch (error) {
            console.error('Error saving print settings:', error);
            const modal = window.bootstrap?.Modal?.getInstance(document.getElementById('printSettingsModal'));
            if (modal) modal.hide();
            setTimeout(() => window.location.reload(), 100);
        }
    };

    function applyPrintSettings(settings) {
        if (IS_TRAVEL_FORM) applyTravelerTableRows(settings.otherTableRows);
        const root = document.documentElement;
        root.style.setProperty('--print-page-margin', settings.pageMargin || defaultSettings.pageMargin);
        root.style.setProperty('--print-body-width', settings.bodyWidth || defaultSettings.bodyWidth);
        root.style.setProperty('--print-body-height', settings.bodyHeight || defaultSettings.bodyHeight);
        root.style.setProperty('--print-body-margin-left', settings.bodyMarginLeft || defaultSettings.bodyMarginLeft);
        root.style.setProperty('--print-container-max-width', settings.containerMaxWidth || defaultSettings.containerMaxWidth);
        root.style.setProperty('--print-container-padding', settings.containerPadding || defaultSettings.containerPadding);
        root.style.setProperty('--print-container-margin-left', settings.containerMarginLeft || defaultSettings.containerMarginLeft);
        root.style.setProperty('--print-container-margin-right', settings.containerMarginRight || defaultSettings.containerMarginRight);
        root.style.setProperty('--print-container-max-height', settings.containerMaxHeight || defaultSettings.containerMaxHeight);
        root.style.setProperty('--print-footer-width', settings.footerWidth || defaultSettings.footerWidth);
        root.style.setProperty('--print-footer-font-size', settings.footerFontSize || defaultSettings.footerFontSize);
        root.style.setProperty('--print-footer-padding', settings.footerPadding || defaultSettings.footerPadding);
        root.style.setProperty('--print-footer-bottom', settings.footerBottom || defaultSettings.footerBottom);
        root.style.setProperty('--component-name-font-size', (settings.componentNameFontSize || defaultSettings.componentNameFontSize) + 'px');
        root.style.setProperty('--ndt-process-font-size', (settings.ndtProcessFontSize || defaultSettings.ndtProcessFontSize) + 'px');
        root.style.setProperty('--process-table-header-font-size', '12px');
        root.style.setProperty('--process-header-data-font-size', '16px');
        const tableDataFontSize = settings.tableDataFontSize || settings.otherTableDataFontSize || defaultSettings.tableDataFontSize;
        root.style.setProperty('--ndt-table-data-font-size', tableDataFontSize + 'px');
        root.style.setProperty('--stress-table-data-font-size', tableDataFontSize + 'px');
        root.style.setProperty('--other-table-data-font-size', tableDataFontSize + 'px');
    }

    function applyTravelerTableRows(value) {
        const body = document.querySelector('.traveler-process-table tbody');
        const meta = document.getElementById('traveler-table-meta');
        const template = document.getElementById('traveler-empty-rows-fragment');
        if (!body || !meta || !template) return;
        const dataRows = Number(meta.dataset.dateRows) || 0;
        const requested = parseInt(value, 10);
        if (!Number.isFinite(requested) || requested < 1) return;
        const target = Math.max(dataRows, Math.min(100, requested));
        // Only trailing blank rows may be removed; populated process rows stay intact.
        while (body.rows.length > target) body.deleteRow(body.rows.length - 1);
        while (body.rows.length < target) body.appendChild(template.content.cloneNode(true));
        meta.dataset.totalRows = String(body.rows.length);
    }

    function addEmptyRowNDT(rowIndex, container) {
        if (!container) return;
        const row = document.createElement('div');
        row.className = 'row fs-85 data-row-ndt empty-row';
        row.setAttribute('data-row-index', rowIndex);
        row.innerHTML = '<div class="col-1 border-l-b details-row text-center" style="height: 32px"></div><div class="col-3 border-l-b details-row text-center" style="height: 32px"></div><div class="col-3 border-l-b details-row text-center" style="height: 32px"></div><div class="col-2 border-l-b details-row text-center" style="height: 32px"></div><div class="col-1 border-l-b details-row text-center" style="height: 32px"></div><div class="col-1 border-l-b details-row text-center" style="height: 32px"></div><div class="col-1 border-l-b-r details-row text-center" style="height: 32px"></div>';
        container.appendChild(row);
    }

    function addEmptyRowRegular(rowIndex, container, isStress = false) {
        if (!container) return;
        const row = document.createElement('div');
        row.className = 'row empty-row data-row';
        row.setAttribute('data-row-index', rowIndex);
        if (isStress) row.setAttribute('data-stress', 'true');
        row.innerHTML = '<div class="col-1 border-l-b text-center" style="height: 32px"></div><div class="col-2 border-l-b text-center" style="height: 32px"></div><div class="col-2 border-l-b text-center" style="height: 32px"></div><div class="col-4 border-l-b text-center" style="height: 32px"></div><div class="col-1 border-l-b text-center" style="height: 32px"></div><div class="col-2 border-l-b-r text-center" style="height: 32px"></div>';
        container.appendChild(row);
    }

    function applyTableRowLimits(settings, container, printing) {
        const block = container.querySelector('.form-page-block-first');
        const dataContainer = block?.querySelector('.ndt-data-container, .data-page');
        if (!dataContainer) return;

        const isNdt = dataContainer.classList.contains('ndt-data-container');
        const isStress = Boolean(dataContainer.querySelector('[data-stress="true"]'));
        const dataSelector = isNdt ? '.ndt-data-container' : '.data-page';
        const rowSelector = isNdt ? '.data-row-ndt[data-row-index]' : '.data-row[data-row-index]';
        const configuredLimit = isNdt ? settings.ndtTableRows : isStress ? settings.stressTableRows : settings.otherTableRows;
        const parsedLimit = parseInt(configuredLimit, 10) || (isNdt ? 17 : 21);
        const continuations = Array.from(block.parentElement.children)
            .filter(page => page.classList.contains('form-page-block-continuation'));
        const pages = [block, ...continuations];
        const rows = pages.flatMap(page =>
            Array.from(page.querySelectorAll(rowSelector + ':not(.empty-row)')));
        const pageContainer = block.parentElement;
        const total = pageContainer.querySelector('[data-bushing-batch-total]');
        const totalRows = total ? 1 : 0;
        const maxRows = Math.max(1 + totalRows, parsedLimit);

        // Read the rows and total off the continuation pages before rebuilding them.
        total?.remove();
        continuations.forEach(page => page.remove());
        dataContainer.replaceChildren();

        let heightLimit = Infinity;
        let totalHeight = 0;
        const rowHeights = new Map();
        if (total && printing) {
            pageContainer.classList.add('bushing-print-measure');
            dataContainer.append(...rows);
            dataContainer.after(total);
            const pageHeight = parseFloat(getComputedStyle(pageContainer).maxHeight);
            totalHeight = total.getBoundingClientRect().height;
            const headerAndFooter = block.getBoundingClientRect().height
                - dataContainer.getBoundingClientRect().height - totalHeight;
            // Leave room for print layout rounding.
            heightLimit = pageHeight - headerAndFooter - 3;
            rows.forEach(row => rowHeights.set(row, row.getBoundingClientRect().height));
            dataContainer.replaceChildren();
            total.remove();
            pageContainer.classList.remove('bushing-print-measure');
        }

        const rowsHeight = [...rowHeights.values()].reduce((sum, height) => sum + height, 0);
        const spareHeight = heightLimit - rowsHeight - totalHeight;
        if (rows.length <= maxRows - totalRows && spareHeight >= 0) {
            dataContainer.append(...rows);
            const lastBlank = Math.min(maxRows - totalRows, rows.length + Math.floor(spareHeight / 32));
            for (let index = rows.length + 1; index <= lastBlank; index++) {
                if (isNdt) addEmptyRowNDT(index, dataContainer);
                else addEmptyRowRegular(index, dataContainer, isStress);
            }
            if (total) dataContainer.after(total);
            return;
        }

        let previousPage = block;
        for (let offset = 0; offset < rows.length;) {
            const chunk = [];
            let pageHeight = 0;
            for (const row of rows.slice(offset, offset + maxRows)) {
                const lastDetail = offset + chunk.length === rows.length - 1;
                const height = rowHeights.get(row) ?? 0;
                // Keep the last detail row with the total when either limit is reached.
                if (chunk.length && (pageHeight + height + (lastDetail ? totalHeight : 0) > heightLimit
                    || (lastDetail && total && chunk.length + 1 === maxRows))) break;
                chunk.push(row);
                pageHeight += height;
            }
            const page = offset === 0 ? block : block.cloneNode(true);
            const pageData = page.querySelector(dataSelector);
            pageData.replaceChildren(...chunk);
            if (page !== block) {
                page.classList.replace('form-page-block-first', 'form-page-block-continuation');
                previousPage.after(page);
                previousPage = page;
            }
            offset += chunk.length;
            if (total && offset === rows.length) pageData.after(total);
        }
    }


    function loadSettingsToForm(settings) {
        const parseNum = (v) => parseFloat(String(v).replace(/[^\d.-]/g, '')) || 0;
        const el = id => document.getElementById(id);
        if (el('pageMargin')) el('pageMargin').value = parseNum(settings.pageMargin) || 1;
        if (el('bodyWidth')) el('bodyWidth').value = parseNum(settings.bodyWidth) || 98;
        if (el('bodyHeight')) el('bodyHeight').value = parseNum(settings.bodyHeight) || 99;
        if (el('bodyMarginLeft')) el('bodyMarginLeft').value = parseNum(settings.bodyMarginLeft) || 2;
        if (el('containerMaxWidth')) el('containerMaxWidth').value = parseNum(settings.containerMaxWidth) || 1200;
        if (el('containerPadding')) el('containerPadding').value = parseNum(settings.containerPadding) || 5;
        if (el('containerMarginLeft')) el('containerMarginLeft').value = parseNum(settings.containerMarginLeft) || 10;
        if (el('containerMarginRight')) el('containerMarginRight').value = parseNum(settings.containerMarginRight) || 10;
        if (el('containerMaxHeight')) el('containerMaxHeight').value = settings.containerMaxHeight || '100vh';
        if (el('footerWidth')) el('footerWidth').value = parseNum(settings.footerWidth) || 800;
        if (el('footerFontSize')) el('footerFontSize').value = parseNum(settings.footerFontSize) || 12;
        if (el('footerPadding')) el('footerPadding').value = settings.footerPadding || '3px 3px';
        if (el('footerBottom')) el('footerBottom').value = parseNum(settings.footerBottom) || 0;
        if (el('ndtTableRows')) el('ndtTableRows').value = settings.ndtTableRows || defaultSettings.ndtTableRows;
        if (el('stressTableRows')) el('stressTableRows').value = settings.stressTableRows || defaultSettings.stressTableRows;
        if (el('otherTableRows')) el('otherTableRows').value = settings.otherTableRows || defaultSettings.otherTableRows;
        if (el('tableDataFontSize')) el('tableDataFontSize').value = parseNum(settings.tableDataFontSize || settings.otherTableDataFontSize) || 13;
        if (el('componentNameFontSize')) el('componentNameFontSize').value = parseNum(settings.componentNameFontSize) || 16;
        if (el('ndtProcessFontSize')) el('ndtProcessFontSize').value = parseNum(settings.ndtProcessFontSize) || defaultSettings.ndtProcessFontSize;
        if (el('ndtTableDataFontSize')) el('ndtTableDataFontSize').value = parseNum(settings.ndtTableDataFontSize) || 13;
        if (el('stressTableDataFontSize')) el('stressTableDataFontSize').value = parseNum(settings.stressTableDataFontSize) || 13;
        if (el('otherTableDataFontSize')) el('otherTableDataFontSize').value = parseNum(settings.otherTableDataFontSize) || 13;
    }

    async function resetPrintSettings() {
        if (await (window.appConfirm ? window.appConfirm('Reset all print settings to default values?') : Promise.resolve(confirm('Reset all print settings to default values?')))) {
            window.UserScopedStorage.removeItem(PRINT_SETTINGS_KEY);
            loadSettingsToForm(defaultSettings);
            applyPrintSettings(defaultSettings);
        }
    }

    function paginateProcessForms(settings, printing = false) {
        const wrappers = document.querySelectorAll('.form-wrapper');
        const containers = wrappers.length ? wrappers : document.querySelectorAll('.container-fluid');
        containers.forEach(container => applyTableRowLimits(settings, container, printing));
    }

    if (!window.processesFormDOMInitialized) {
        window.processesFormDOMInitialized = true;
        document.addEventListener('DOMContentLoaded', function() {
            const settings = loadPrintSettings();
            applyPrintSettings(settings);
            loadSettingsToForm(settings);
            if (IS_TRAVEL_FORM) {
                document.getElementById('otherTableRows')?.addEventListener('input', event => {
                    applyTravelerTableRows(event.target.value);
                });
            }
            paginateProcessForms(settings);
            const modal = document.getElementById('printSettingsModal');
            if (modal) modal.addEventListener('show.bs.modal', () => loadSettingsToForm(loadPrintSettings()));
        });
    }

    window.addEventListener('beforeprint', function() {
        paginateProcessForms(loadPrintSettings(), true);
        fitProcessBlankRows();
    });
    window.addEventListener('afterprint', function() {
        restoreProcessBlankRows();
        const settings = loadPrintSettings();
        document.querySelectorAll('.bushing-process-form').forEach(container => applyTableRowLimits(settings, container, false));
    });
}
</script>
