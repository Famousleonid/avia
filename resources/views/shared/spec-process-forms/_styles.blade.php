{{-- CSS variables and styles for Print Settings (specProcessForm, specProcessFormEmp) --}}
<style>
:root {
    --spec-process-row-height: 22px;
    --spec-process-name-font-size: 14px;
    --spec-component-description-font-size: 14px;
    --spec-component-part-no-font-size: 14px;
    --spec-component-serial-no-font-size: 14px;
}
.spec-process-name-cell .spec-process-name-inner { height: var(--spec-process-row-height); min-height: 1em; }
.spec-process-row-cell .spec-process-row-inner {
    height: var(--spec-process-row-height);
    width: 30px;
}
.spec-process-row-cell .spec-process-number-list {
    font-size: max(12px, calc(var(--spec-process-name-font-size) * 0.72)) !important;
    letter-spacing: -0.2px;
    white-space: nowrap;
}
.spec-process-empty-divider {
    position: absolute;
    left: 29px;
    top: 0;
    bottom: 0;
    width: 1px;
    border-left: 1px solid black;
}
.spec-process-table-body,
.spec-process-table-body .spec-process-name-cell,
.spec-process-table-body .spec-process-row-cell,
.spec-process-table-body .spec-process-row-inner,
.spec-process-table-body .spec-process-empty-row {
    font-size: var(--spec-process-name-font-size);
}
.spec-component-description { font-size: var(--spec-component-description-font-size); }
.container-fluid.spec-description-row-expanded .spec-component-description {
    height: calc(32px + var(--spec-process-row-height)) !important;
}
.spec-process-compensation-hidden {
    display: none !important;
}
.spec-component-part-no { font-size: var(--spec-component-part-no-font-size); }
.spec-component-serial-no {
    font-size: var(--spec-component-serial-no-font-size);
    padding-inline: 2px;
    min-width: 0;
    overflow: hidden;
    white-space: nowrap;
    display: flex;
    align-items: center;
    justify-content: center;
}
.spec-component-serial-text {
    display: inline-block;
    flex: 0 0 auto;
    white-space: nowrap;
    line-height: 1;
}
.print-settings-modal .form-label { font-weight: 500; margin-bottom: 0.5rem; }
.print-settings-modal .form-control { margin-bottom: 1rem; }
</style>
