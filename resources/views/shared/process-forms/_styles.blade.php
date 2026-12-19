<style>
body { margin: 0; padding: 0; font-family: "Times New Roman", serif; }
.container-fluid {
    max-width: var(--container-max-width, 960px);
    width: 100% !important;
    height: 98%;
    padding: var(--container-padding, 0);
    margin-left: var(--container-margin-left, 10px);
    margin-right: var(--container-margin-right, 10px);
    position: relative;
}
.form-page-block > footer {
    width: var(--print-footer-width, 100%);
    margin: var(--process-footer-gap, 8mm) auto 0;
    text-align: center;
    font-size: var(--print-footer-font-size, 12px);
    background-color: #fff;
    padding: var(--print-footer-padding, 0);
}
@media print {
    @page { size: letter; margin: var(--print-page-margin, 8mm); }
    html, body { height: auto; min-height: auto; width: auto; max-width: none; margin: 0; padding: 0; background: #fff; }
    .parent { max-width: 100% !important; width: 100% !important; grid-template-columns: repeat(3, minmax(0, 1fr)) !important; }
    table, h1, p { page-break-inside: avoid; }
    .no-print { display: none; }
    .form-wrapper footer, .container-fluid footer {
        position: static; width: var(--print-footer-width, 100%); margin: auto auto 0 auto;
        text-align: center; font-size: var(--print-footer-font-size, 12px);
        background-color: #fff; padding: var(--print-footer-padding, 0);
        padding-top: var(--process-footer-gap, 8mm);
        page-break-before: avoid; page-break-inside: avoid;
    }
    .form-page-block {
        min-height: calc(279.4mm - (var(--print-page-margin, 8mm) * 2));
        display: flex;
        flex-direction: column;
        box-sizing: border-box;
    }
    .form-wrapper { position: relative; min-height: 100vh; page-break-after: always; }
    .form-page-block { page-break-inside: avoid; }
    .form-page-block-continuation { page-break-before: always; }
    .form-wrapper:last-child { page-break-after: auto; }
    .form-wrapper + .form-wrapper { page-break-before: always; }
    .data-page { page-break-inside: auto; }
    .ndt-data-container { page-break-inside: auto; }
    .print-page-break-after { page-break-after: always; }
    .table-header { page-break-after: avoid; }
    .container-fluid footer { page-break-before: avoid; page-break-inside: avoid; }
    .container { max-height: var(--print-container-max-height, 100vh); overflow: hidden; }
    .container-fluid {
        max-width: var(--print-container-max-width, 100%);
        width: 100% !important;
        margin: 0 !important;
        padding: var(--print-container-padding, 0);
        box-sizing: border-box;
    }
    table { width: 100% !important; max-width: 100% !important; min-width: 100% !important; table-layout: auto !important; }
    table td, table th { padding: 2px 4px !important; }
    .print-hide-row { display: none !important; }
    .container-fluid.bushing-process-form { height: auto; }
    .bushing-process-form .form-page-block { min-height: 0; }
}
.print-hide-row { display: none !important; }
.border-all { border: 1px solid black; }
.border-l-t-b { border-left: 1px solid black; border-top: 1px solid black; border-bottom: 1px solid black; }
.border-l-b-r { border-left: 1px solid black; border-bottom: 1px solid black; border-right: 1px solid black; }
.border-l-t-r { border-left: 1px solid black; border-top: 1px solid black; border-right: 1px solid black; }
.border-l-b { border-left: 1px solid black; border-bottom: 1px solid black; }
.border-t-r { border-top: 1px solid black; border-right: 1px solid black; }
.border-t-b { border-top: 1px solid black; border-bottom: 1px solid black; }
.border-t-r-b { border-top: 1px solid black; border-right: 1px solid black; border-bottom: 1px solid black; }
.border-r-b { border-right: 1px solid black; border-bottom: 1px solid black; }
.border-b { border-bottom: 1px solid black; }
.process-text-long { font-size: 0.95em; line-height: 1; letter-spacing: -0.5px; transform-origin: left; display: inline-block;
    vertical-align: middle; }
.description-text-long { font-size: 0.9rem; line-height: 1.1; letter-spacing: -0.3px; display: inline-block; vertical-align: top; }
.header-page { font-size: var(--process-header-data-font-size, 16px); }
.header-page .process-header-field-row { min-height: 32px; }
.header-page .process-header-field-row > [class*="col-"] {
    min-width: 0;
    overflow-wrap: anywhere;
}
.header-page .component-name-value { font-size: var(--component-name-font-size, 16px) !important; }
.header-page .component-name-value[data-long="1"] {
    display: block;
    line-height: 1.1;
    letter-spacing: -0.3px;
}
.process-sheet-title-row {
    min-width: 0;
}
.process-sheet-title-row--machining {
    box-sizing: border-box;
    display: grid !important;
    grid-template-columns: minmax(0, 1fr) minmax(0, auto);
    padding-right: var(--process-header-qr-clearance, calc(var(--print-mark-qr-size, 40px) + 8mm));
    width: 100%;
}
.process-sheet-title-row--machining > h4 {
    min-width: 0;
}
.machining-sheet-header-meta {
    justify-self: end;
    max-width: 240px;
    overflow-wrap: anywhere;
    position: relative;
    text-align: right;
    top: -8px;
    line-height: 1.1;
    min-width: 0;
    white-space: normal;
}
@media print {
    .process-sheet-title-row--machining {
        grid-template-columns: minmax(0, 1fr);
        grid-template-rows: minmax(6mm, auto) auto;
        margin-top: 0 !important;
        padding-right: 25mm;
        row-gap: 0 !important;
    }
    .process-sheet-title-row--machining > h4 {
        grid-row: 2;
    }
    .process-sheet-title-row--machining > .machining-sheet-header-meta {
        grid-row: 1;
        justify-self: end;
        max-width: 100%;
        position: static;
        text-align: right !important;
    }
    .system-print-qr.system-print-qr--machining {
        /* The 29-module symbol takes 10 mm. The SVG and outer padding give it a 2 mm margin. */
        --machining-qr-artwork: calc(10mm * 37 / 29);
        box-sizing: border-box;
        height: 14mm;
        justify-content: center;
        width: 14mm;
    }
    .system-print-qr--machining .system-print-qr__code {
        flex: 0 0 var(--machining-qr-artwork);
        height: var(--machining-qr-artwork);
        width: var(--machining-qr-artwork);
    }
    .system-print-qr--machining .system-print-qr__code svg,
    .system-print-qr--machining .system-print-qr__code img {
        height: var(--machining-qr-artwork);
        width: var(--machining-qr-artwork);
    }
}
@media screen and (max-width: 767.98px) {
    .process-sheet-title-row--machining {
        grid-template-columns: minmax(0, 1fr);
    }
    .machining-sheet-header-meta {
        justify-self: start;
        text-align: left;
    }
}
.process-ro-line {
    display: flex;
    justify-content: flex-end;
    align-items: center;
    padding-top: 0 !important;
}
.process-ro-box {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 32px;
    height: 22px;
    padding: 0 6px;
    border: 1px solid black;
    line-height: 1;
}
.text-center { text-align: center; }
.text-black { color: #000; }
.fs-7 { font-size: 0.9rem; }
.fs-75 { font-size: 0.8rem; }
.fs-85 { font-size: 0.85rem; }
.fs-8 { font-size: 0.8rem; }
.table-header,
.data-page,
.ndt-data-container {
    width: 100%;
    max-width: 100%;
}
.table-header > .row,
.data-page > .row,
.ndt-data-container > .row {
    --bs-gutter-x: 0;
    margin-left: 0 !important;
    margin-right: 0 !important;
    width: 100%;
}
.table-header > .row > [class*="col-"],
.data-page > .row > [class*="col-"],
.ndt-data-container > .row > [class*="col-"] {
    padding-left: 2px !important;
    padding-right: 2px !important;
}
.ndt-data-container .data-row-ndt { font-size: var(--ndt-table-data-font-size, 13px); }
.parent ~ .table-header .row { font-size: var(--process-table-header-font-size, 12px); }
.data-page .data-row[data-stress="true"] { font-size: var(--stress-table-data-font-size, 13px); }
.table-header:has(+ .data-page .data-row[data-stress="true"]) .row { font-size: var(--process-table-header-font-size, 12px); }
.data-page .data-row:not([data-stress="true"]) { font-size: var(--other-table-data-font-size, 13px); }
.table-header:has(+ .data-page .data-row:not([data-stress="true"])) .row { font-size: var(--process-table-header-font-size, 12px); }
.details-row { display: flex; justify-content: center; align-items: center; height: 36px; }
.ndt-data-container .data-row-us-measurement > div,
.ndt-data-container .data-row-ndt-specification > div { min-height: 32px; height: auto !important; }
.ndt-data-container .data-row-ndt > div:first-child,
.data-page .data-row > div:first-child,
.table-header .row > div:first-child { line-height: 1.1; }
.details-cell { display: flex; justify-content: center; align-items: center; }
.data-row { align-items: stretch; break-inside: avoid; }
.bushing-batch-total {
    padding: 4px 2px 0;
    text-align: right;
    font-size: var(--other-table-data-font-size, 13px);
    font-weight: bold;
    line-height: 20px;
    break-inside: avoid;
}
.container-fluid.bushing-print-measure {
    width: calc(215.9mm - 2 * var(--print-page-margin, 8mm)) !important;
    max-width: none;
    max-height: calc(279.4mm - 2 * var(--print-page-margin, 8mm));
    height: auto;
    margin: 0 !important;
}
.bushing-print-measure .form-page-block {
    display: flex;
    flex-direction: column;
    min-height: 0;
}
.bushing-print-measure .form-page-block > footer {
    margin: 0 auto;
    padding-top: var(--process-footer-gap, 8mm);
}
.bushing-print-measure .parent { grid-template-columns: repeat(3, minmax(0, 1fr)) !important; }
.process-cell { min-width: 0; height: auto; overflow-wrap: anywhere; padding-top: 4px; padding-bottom: 4px; }
.process-cell > span { min-width: 0; max-width: 100%; }
.process-content { display: block; min-width: 0; max-width: 100%; overflow-wrap: anywhere; }
.process-description { display: block; white-space: pre-line; }
.parent { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 0; width: 100%; font-size: var(--ndt-process-font-size, 16px); }
.parent > div { padding: 0 5px; }
.ndt-process-row { min-height: 26px; line-height: 1; }
.ndt-process-row-tall { min-height: 30px; }
.ndt-process-row-cmm { height: 56px; }
.ndt-process-label { min-height: 26px; }
.print-settings-modal .form-label { font-weight: 500; margin-bottom: 0.5rem; }
.print-settings-modal .form-control { margin-bottom: 1rem; }
</style>
