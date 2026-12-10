{{--
    Скрипты Print Settings для Special Process Form (specProcessForm, specProcessFormEmp).
--}}
@php
    $formConfig = $formConfig ?? config('process_forms.spec_process_form', []);
    $storageKey = $formConfig['storage_key'] ?? 'specProcessForm_print_settings';
@endphp
<script>
(function() {
    const PRINT_SETTINGS_KEY = '{{ $storageKey }}_v7';
    const SETTINGS_VERSION = 7;
    const defaultSettings = {
        processTableMinRows: {{ $formConfig['process_table_min_rows'] ?? 10 }},
        processTableExtraEmptyRows: {{ $formConfig['process_table_extra_empty_rows'] ?? 0 }},
        processTableRowHeight: {{ $formConfig['process_table_row_height'] ?? 22 }},
        processNameFontSize: {{ $formConfig['process_name_font_size'] ?? 14 }},
        componentDescriptionFontSize: {{ $formConfig['component_description_font_size'] ?? 14 }},
        componentPartNoFontSize: {{ $formConfig['component_part_no_font_size'] ?? 14 }},
        componentSerialNoFontSize: {{ $formConfig['component_serial_no_font_size'] ?? 14 }}
    };

    function loadPrintSettings() {
        window.UserScopedStorage.removeItem('{{ $storageKey }}');
        const saved = window.UserScopedStorage.getItem(PRINT_SETTINGS_KEY);
        if (saved) {
            try {
                const parsed = JSON.parse(saved);
                if (parsed._version !== SETTINGS_VERSION) {
                    window.UserScopedStorage.removeItem(PRINT_SETTINGS_KEY);
                    return defaultSettings;
                }
                delete parsed.processTableEmptyRows;
                delete parsed.processTableMinRows;
                return { ...defaultSettings, ...parsed };
            } catch (e) { return defaultSettings; }
        }
        return defaultSettings;
    }

    function applyPrintSettings(settings) {
        const root = document.documentElement;
        root.style.setProperty('--spec-process-row-height', (settings.processTableRowHeight || defaultSettings.processTableRowHeight) + 'px');
        root.style.setProperty('--spec-process-name-font-size', (settings.processNameFontSize || defaultSettings.processNameFontSize) + 'px');
        root.style.setProperty('--spec-component-description-font-size', (settings.componentDescriptionFontSize || defaultSettings.componentDescriptionFontSize) + 'px');
        root.style.setProperty('--spec-component-part-no-font-size', (settings.componentPartNoFontSize || defaultSettings.componentPartNoFontSize) + 'px');
        root.style.setProperty('--spec-component-serial-no-font-size', (settings.componentSerialNoFontSize || defaultSettings.componentSerialNoFontSize) + 'px');
    }

    function fitSerialNumbers() {
        document.querySelectorAll('.spec-component-serial-text').forEach(function(text) {
            const cell = text.closest('.spec-component-serial-no');
            const styles = window.getComputedStyle(cell);
            const width = cell.clientWidth - (parseFloat(styles.paddingLeft) || 0)
                - (parseFloat(styles.paddingRight) || 0) - 1;
            const height = cell.clientHeight - (parseFloat(styles.paddingTop) || 0)
                - (parseFloat(styles.paddingBottom) || 0) - 1;
            if (width <= 0 || height <= 0) return;

            // Measure in layout pixels, without the page's display/print transform.
            // Reset first so a wider page or smaller text can regain the chosen size.
            const maximum = Math.min(parseFloat(styles.fontSize), height);
            text.style.fontSize = maximum + 'px';
            if (text.scrollWidth <= width) return;
            let low = 0;
            let high = maximum;
            for (let i = 0; i < 12; i++) {
                const size = (low + high) / 2;
                text.style.fontSize = size + 'px';
                if (text.scrollWidth <= width) low = size;
                else high = size;
            }
            text.style.fontSize = (Math.floor(low * 100) / 100) + 'px';
        });
    }

    function syncDescriptionRowHeight() {
        document.querySelectorAll('.container-fluid').forEach(function(page) {
            page.classList.remove('spec-description-row-expanded');

            const needsExtraRow = Array.from(page.querySelectorAll('.spec-component-description-text'))
                .some(function(content) {
                    const cell = content.closest('.spec-component-description');
                    if (!cell) {
                        return false;
                    }

                    const styles = window.getComputedStyle(cell);
                    const availableHeight = cell.clientHeight
                        - (parseFloat(styles.paddingTop) || 0)
                        - (parseFloat(styles.paddingBottom) || 0);

                    const verticalBreathingRoom = 4;

                    return content.getBoundingClientRect().height + verticalBreathingRoom > availableHeight + 0.5;
                });

            page.classList.toggle('spec-description-row-expanded', needsExtraRow);
        });
    }

    function addEmptyProcessRows(extraEmptyRows, columnCount) {
        const containers = document.querySelectorAll('.spec-process-table-body');
        containers.forEach(function(container, index) {
            if (container.closest('[data-sp-preview-page]')?.hidden) return;
            container.querySelectorAll('.spec-process-compensation-hidden').forEach(function(row) {
                row.classList.remove('spec-process-compensation-hidden');
            });

            const dataRows = container.querySelectorAll('.spec-process-name-row').length;
            const existing = container.querySelectorAll('.spec-process-empty-row').length;
            const minRows = Math.max(10, dataRows);
            const minEmpty = Math.max(0, minRows - dataRows);
            const needsCompensation = container.closest('.container-fluid')
                ?.classList.contains('spec-description-row-expanded') ?? false;
            const previewCapacity = Number(container.dataset.previewCapacity) || 0;
            const normalTotal = previewCapacity
                ? Math.max(0, previewCapacity - dataRows)
                : minEmpty + (extraEmptyRows || 0);
            const totalNeeded = Math.max(0, normalTotal - (needsCompensation ? 1 : 0));
            const toAdd = Math.max(0, totalNeeded - existing);
            for (let i = 0; i < toAdd; i++) {
                const row = document.createElement('div');
                row.className = 'row g-0 fs-7 spec-process-empty-row';
                const cells = [];
                for (let c = 0; c < columnCount; c++) {
                    const isLast = c === columnCount - 1;
                    cells.push('<div class="col ' + (isLast ? 'border-l-b-r' : 'border-l-b') + ' text-center spec-process-row-cell" style="position:relative"><div class="border-r spec-process-row-inner"></div><div class="spec-process-empty-divider"></div></div>');
                }
                row.innerHTML = '<div class="col-2 border-l-b ps-1 spec-process-name-cell"><div class="spec-process-name-inner"></div></div><div class="col-10"><div class="row g-0">' + cells.join('') + '</div></div>';
                container.appendChild(row);
            }
            const toRemove = existing - totalNeeded;
            if (toRemove > 0) {
                const emptyRows = container.querySelectorAll('.spec-process-empty-row');
                for (let i = 0; i < toRemove && emptyRows.length > 0; i++) {
                    emptyRows[emptyRows.length - 1 - i].remove();
                }
            }

            if (needsCompensation && normalTotal === 0) {
                const placeholderRows = Array.from(container.querySelectorAll('.spec-process-name-row'))
                    .filter(function(row) {
                        return !(row.querySelector('.spec-process-name-inner')?.textContent || '').trim();
                    });
                const lastPlaceholder = placeholderRows[placeholderRows.length - 1];
                lastPlaceholder?.classList.add('spec-process-compensation-hidden');
            }
        });
    }

    function removeAllEmptyRows() {
        document.querySelectorAll('.spec-process-empty-row').forEach(el => el.remove());
        document.querySelectorAll('.spec-process-compensation-hidden').forEach(function(row) {
            row.classList.remove('spec-process-compensation-hidden');
        });
    }

    let previewProcessRows = null;
    function fillPreviewPages(settings) {
        const pages = Array.from(document.querySelectorAll('[data-sp-preview-page]'));
        if (!pages.length) return;
        const footers = Array.from(document.querySelectorAll('[data-sp-preview-footer]'));
        const breaks = Array.from(document.querySelectorAll('[data-sp-preview-break]'));
        if (previewProcessRows === null) {
            previewProcessRows = pages.flatMap(page => Array.from(page.querySelectorAll('.spec-process-name-row')));
        }
        // The controller supplies 15 process rows per page. Extra rows are
        // available slots, so consume them before starting another page.
        const capacity = 15 + Math.max(0, Number(settings.processTableExtraEmptyRows) || 0);
        const pageCount = Math.max(1, Math.ceil(previewProcessRows.length / capacity));
        pages.forEach((page, index) => {
            const body = page.querySelector('.spec-process-table-body');
            body.replaceChildren(...previewProcessRows.slice(index * capacity, (index + 1) * capacity));
            body.dataset.previewCapacity = String(capacity);
            page.hidden = index >= pageCount;
            if (footers[index]) {
                footers[index].hidden = page.hidden;
                footers[index].querySelector('[data-sp-preview-page-number]').textContent = `${index + 1} of ${pageCount}`;
            }
            if (breaks[index]) breaks[index].hidden = index >= pageCount - 1;
        });
    }

    function refreshProcessFormLayout(settings) {
        applyPrintSettings(settings);
        removeAllEmptyRows();
        fillPreviewPages(settings);
        fitSerialNumbers();
        syncDescriptionRowHeight();
        const columnCount = parseInt(document.querySelector('.spec-process-table-body')?.dataset?.columnCount) || 6;
        addEmptyProcessRows(settings.processTableExtraEmptyRows || 0, columnCount);
    }

    window.specProcessFormSavePrintSettings = function() {
        try {
            const g = (id) => document.getElementById(id);
            const settings = {
                processTableExtraEmptyRows: Math.max(0, parseInt(g('processTableExtraEmptyRows')?.value, 10) || 0),
                processTableRowHeight: parseInt(g('processTableRowHeight')?.value, 10) || defaultSettings.processTableRowHeight,
                processNameFontSize: parseFloat(g('processNameFontSize')?.value) || defaultSettings.processNameFontSize,
                componentDescriptionFontSize: parseFloat(g('componentDescriptionFontSize')?.value) || defaultSettings.componentDescriptionFontSize,
                componentPartNoFontSize: parseFloat(g('componentPartNoFontSize')?.value) || defaultSettings.componentPartNoFontSize,
                componentSerialNoFontSize: parseFloat(g('componentSerialNoFontSize')?.value) || defaultSettings.componentSerialNoFontSize
            };
            settings._version = SETTINGS_VERSION;
            window.UserScopedStorage.setItem(PRINT_SETTINGS_KEY, JSON.stringify(settings));
            refreshProcessFormLayout(settings);
            const modal = window.bootstrap?.Modal?.getInstance(document.getElementById('printSettingsModal'));
            if (modal) {
                document.getElementById('printSettingsModal').addEventListener('hidden.bs.modal', function reload() {
                    this.removeEventListener('hidden.bs.modal', reload);
                    setTimeout(() => window.location.reload(), 100);
                }, { once: true });
                modal.hide();
            } else {
                setTimeout(() => window.location.reload(), 100);
            }
        } catch (e) {
            console.error('Error saving print settings:', e);
            setTimeout(() => window.location.reload(), 100);
        }
    };

    window.specProcessFormResetPrintSettings = async function() {
        if (await (window.appConfirm ? window.appConfirm('Reset all print settings to default values?') : Promise.resolve(confirm('Reset all print settings to default values?')))) {
            window.UserScopedStorage.removeItem(PRINT_SETTINGS_KEY);
            refreshProcessFormLayout(defaultSettings);
            const modal = window.bootstrap?.Modal?.getInstance(document.getElementById('printSettingsModal'));
            if (modal) {
                document.getElementById('printSettingsModal').addEventListener('hidden.bs.modal', function reload() {
                    this.removeEventListener('hidden.bs.modal', reload);
                    setTimeout(() => window.location.reload(), 100);
                }, { once: true });
                modal.hide();
            } else {
                setTimeout(() => window.location.reload(), 100);
            }
        }
    };

    document.addEventListener('DOMContentLoaded', function() {
        const settings = loadPrintSettings();
        refreshProcessFormLayout(settings);
        window.specProcessFormRefreshLayout = function() {
            refreshProcessFormLayout(loadPrintSettings());
        };

        if (document.fonts?.ready) {
            document.fonts.ready.then(window.specProcessFormRefreshLayout);
        }
        window.addEventListener('beforeprint', window.specProcessFormRefreshLayout);
        window.addEventListener('afterprint', fitSerialNumbers);
        window.addEventListener('resize', fitSerialNumbers);
        if (window.ResizeObserver) {
            const serialResizeObserver = new ResizeObserver(fitSerialNumbers);
            document.querySelectorAll('.spec-component-serial-no').forEach(function(cell) {
                serialResizeObserver.observe(cell);
            });
        }

        const modal = document.getElementById('printSettingsModal');
        if (modal) {
            modal.addEventListener('show.bs.modal', function() {
                const s = loadPrintSettings();
                const g = (id) => document.getElementById(id);
                if (g('processTableExtraEmptyRows')) g('processTableExtraEmptyRows').value = s.processTableExtraEmptyRows || 0;
                if (g('processTableRowHeight')) g('processTableRowHeight').value = s.processTableRowHeight;
                if (g('processNameFontSize')) g('processNameFontSize').value = s.processNameFontSize;
                if (g('componentDescriptionFontSize')) g('componentDescriptionFontSize').value = s.componentDescriptionFontSize;
                if (g('componentPartNoFontSize')) g('componentPartNoFontSize').value = s.componentPartNoFontSize;
                if (g('componentSerialNoFontSize')) g('componentSerialNoFontSize').value = s.componentSerialNoFontSize;
            });
        }
    });
})();
</script>
