@extends('admin.master')
@section('style')
<link rel="stylesheet" href="{{ asset('css/mains/ro-matrix.css') }}?v={{ filemtime(public_path('css/mains/ro-matrix.css')) }}">
<style>
.wo-status.ws-restoring{visibility:hidden}
.wo-status{height:100%;min-height:0;display:flex;flex-direction:column;gap:16px;padding:20px;color:var(--dir-text);background:var(--dir-bg)}
.ws-header{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;flex-shrink:0}.ws-header h1{font-size:18px;font-weight:400;letter-spacing:0;margin:0;color:var(--bs-info,#0dcaf0)}.ws-sub{color:var(--dir-muted);font-size:12px;margin-top:5px}.ws-total{font-size:14px;font-weight:400;color:var(--bs-info,#0dcaf0)}.ws-total strong{font-size:16px;font-weight:400;color:inherit;margin-right:5px}
.ws-filters{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.25fr) minmax(30rem,1.4fr);gap:12px;align-items:end;padding:8px 12px;background:var(--dir-panel-bg);border:1px solid var(--dir-border);border-radius:12px;flex-shrink:0}.ws-filters label{font-size:11px;text-transform:uppercase;letter-spacing:1px;color:var(--dir-muted);display:block;line-height:1.15;margin-bottom:1px}.ws-filters .form-select,.ws-filters .form-control{background-color:var(--dir-input-bg);color:var(--dir-input-text);border-color:var(--dir-input-border);font-size:13px;min-height:34px;height:34px}.ws-filters option{background:var(--dir-input-bg);color:var(--dir-input-text)}
.ws-scroll{flex:1;min-height:0;min-width:0;overflow:auto;padding-right:4px;scrollbar-gutter:stable}
#wsCards{container-type:inline-size}
.ws-card{margin-bottom:20px;padding:0;overflow:hidden;background:transparent;min-width:0;border:1px solid color-mix(in srgb,var(--dir-border-2) 45%,var(--dir-muted) 55%);border-radius:5px}
.ws-identity{display:grid;grid-template-columns:minmax(0,30rem) max-content minmax(max-content,1fr);align-items:center;gap:6px 12px;font-size:14px;padding:8px 10px;background:var(--dir-panel-bg);cursor:pointer}
.ws-identity-data{grid-column:1;display:grid;grid-template-columns:max-content minmax(0,1.35fr) minmax(0,1fr);align-items:center;gap:8px 14px;min-width:0}
.ws-identity-pair{display:grid;gap:2px;min-width:0}
.ws-identity-pair>span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ws-number{color:#6edff6;font-weight:600;text-decoration:none;font-size:inherit}
.ws-estimates{--ws-ecd-form-width:9.25rem;--ws-ecd-extra-gap:14px;grid-column:2;display:grid;grid-template-columns:calc(var(--ws-ecd-form-width) + var(--ws-ecd-extra-gap)) 7.5rem 13rem 10.75rem max-content;align-items:center;column-gap:6px;white-space:nowrap}
.ws-estimates span{font-variant-numeric:tabular-nums}
.ws-ecd-form{display:grid;grid-template-columns:max-content minmax(0,1fr);position:relative;align-items:center;gap:4px;min-width:0;margin-inline-end:var(--ws-ecd-extra-gap);cursor:default}
.ws-ecd-input{width:100%;min-width:0;height:28px;padding:0 5px;border:1px solid var(--dir-input-border);border-radius:4px;background:var(--dir-input-bg);color:var(--dir-input-text);font:inherit;font-size:13px;font-variant-numeric:tabular-nums}
.ws-ecd-input[data-ecd-tone=warning]{color:var(--bs-warning-text-emphasis);background:var(--bs-warning-bg-subtle);border-color:var(--bs-warning-border-subtle);font-weight:600}
.ws-ecd-input[data-ecd-tone=danger]{color:var(--bs-danger-text-emphasis);background:var(--bs-danger-bg-subtle);border-color:var(--bs-danger-border-subtle);font-weight:600}
.ws-ecd-clear{position:absolute;inset-inline-end:2px;inset-block:0;margin-block:auto;width:24px;height:24px;padding:0;border:0;border-radius:3px;background:transparent;color:var(--dir-text);font-size:18px;line-height:1;cursor:pointer}
.ws-ecd-clear:not([hidden]){display:grid;place-items:center}
.ws-ecd-clear:hover,.ws-ecd-clear:focus-visible{background:var(--dir-row-active)}
.ws-ecd-input:not([data-saved=""]){padding-inline-end:26px}
.ws-ecd-saving{display:none;position:absolute;inset-inline-end:.4rem;inset-block:0;margin-block:auto;width:.8rem;height:.8rem;border-width:2px;pointer-events:none}
.ws-ecd-form[aria-busy=true] .ws-ecd-clear{visibility:hidden}
.ws-ecd-form[aria-busy=true] .ws-ecd-saving{display:block}
.ws-ecd-form[aria-busy=true] .ws-ecd-input{padding-inline-end:1.4rem;cursor:wait}
html[data-bs-theme=dark] .ws-ecd-calendar{color-scheme:dark;background:#243444;border:1px solid #526a80;box-shadow:0 8px 24px #0005}
html[data-bs-theme=dark] .ws-ecd-calendar :is(.flatpickr-month,.flatpickr-weekday,.flatpickr-day){color:#edf4fb;fill:#edf4fb}
html[data-bs-theme=dark] .ws-ecd-calendar :is(.flatpickr-prev-month,.flatpickr-next-month) svg{fill:#edf4fb}
html[data-bs-theme=dark] .ws-ecd-calendar :is(.flatpickr-day:hover,.flatpickr-day:focus,.flatpickr-day.today){background:#36546b;border-color:#6c89a0}
html[data-bs-theme=dark] .ws-ecd-calendar .flatpickr-day.selected{color:#fff;background:#2676a8;border-color:#2676a8}
html[data-bs-theme=dark] .ws-ecd-calendar :is(.prevMonthDay,.nextMonthDay){color:#a7b8c9}
.ws-no-processes .ws-identity{background:#173e30}
.ws-no-processes .ws-identity .ws-secondary-data{color:#a5c4b8}
html[data-bs-theme=light] .ws-no-processes .ws-identity{background:#bfeacb}
html[data-bs-theme=light] .ws-no-processes .ws-identity :is(.ws-secondary-data,.ws-awaiting-approval){color:#3f6455}
html[data-bs-theme=light] .ws-no-processes .ws-identity :is(.ws-active,.ws-esd-future,.ws-esd-returned){color:#10613e}
html[data-bs-theme=light] .ws-no-processes .ws-identity .ws-esd-soon{color:#795600}
html[data-bs-theme=light] .ws-no-processes .ws-identity .ws-esd-overdue{color:#a32330}
.ws-remaining-metric{grid-column:4;grid-row:1;display:flex;align-items:center;gap:5px;white-space:nowrap}
.ws-remaining-metric strong{font-variant-numeric:tabular-nums}
.ws-estimate-actions{grid-column:5;grid-row:1;display:flex;align-items:center;gap:.75rem;white-space:nowrap}
.ws-forecast-toggle,.ws-ro-toggle{border-radius:4px;background:transparent;color:var(--dir-link,#60cbee);cursor:pointer;font:inherit;font-size:12px}
.ws-forecast-toggle{width:6.5rem;border:0;padding:3px 5px;text-align:left}.ws-forecast-toggle:disabled{cursor:not-allowed;opacity:.65}.ws-forecast-toggle[aria-busy=true]{cursor:wait;opacity:1}
.ws-ro-toggle{border:1px solid var(--dir-input-border,currentColor);padding:3px 8px}
.ws-forecast-toggle:hover,.ws-ro-toggle:hover{background:var(--dir-row-active)}
.ws-forecast-toggle .spinner-border{width:.8rem;height:.8rem;border-width:2px;vertical-align:-.08em}
.ws-ro-dialog{--bs-modal-margin:clamp(.5rem,1.5vmin,1rem)}
.ws-ro-dialog .modal-dialog{
    width:max-content;min-width:min(26rem,calc(100% - 2 * var(--bs-modal-margin)));
    max-width:calc(100% - 2 * var(--bs-modal-margin));margin-inline:auto;
    min-height:calc(100dvh - 2 * var(--bs-modal-margin));
}
.ws-ro-dialog .modal-content{
    --main-pane-text:var(--dir-text,var(--bs-body-color));background:var(--dir-panel-bg,var(--bs-body-bg));color:var(--main-pane-text);
    min-width:0;max-height:calc(100dvh - 2 * var(--bs-modal-margin));
}
.ws-ro-content{display:flex;flex-direction:column;min-height:0;min-width:0;overflow:hidden}
.ws-ro-content .main-ro-scroll{flex:0 1 auto;min-width:0}
.ws-ro-content .main-ro-table thead th[scope=row]{color:#adb5bd}
html[data-bs-theme=light] .ws-ro-content .main-ro-table thead th[scope=row]{color:#535e69}
@media(max-width:575.98px){.ws-ro-content{padding:.75rem}}
.ws-card-controls{grid-column:3;grid-row:1;justify-self:end;display:flex;align-items:center;gap:4px}
.ws-card-toggle,.ws-fullscreen-toggle{display:grid;place-items:center;width:32px;height:28px;padding:0;border:0;border-radius:4px;background:transparent;color:var(--dir-link,#60cbee);cursor:pointer}
:is(.ws-card-toggle,.ws-fullscreen-toggle):is(:hover,:focus-visible){background:var(--dir-row-active)}
.ws-card-toggle[aria-expanded=true] i{transform:rotate(180deg)}
@container (max-width:80rem){
    .ws-identity{grid-template-columns:minmax(0,1fr) max-content}
    .ws-identity-data{max-width:30rem}
    .ws-estimates{grid-column:1/-1;grid-row:2;justify-content:start}
    .ws-card-controls{grid-column:2}
}
@container (max-width:59rem){
    .ws-estimates{grid-template-columns:calc(var(--ws-ecd-form-width) + var(--ws-ecd-extra-gap)) 7.5rem max-content;row-gap:5px}
    .ws-remaining-metric{grid-column:1/3;grid-row:2}
    .ws-estimate-actions{grid-column:3;grid-row:2}
}
@container (max-width:36rem){
    .ws-identity-data{grid-template-columns:max-content minmax(0,1.65fr) minmax(0,1fr);column-gap:8px;font-size:13px}
    .ws-estimates{grid-template-columns:7.5rem minmax(0,1fr);white-space:normal}
    .ws-estimates>span>span:not([data-ws-ecd-label]){white-space:nowrap}
    .ws-ecd-form{grid-column:1/-1;grid-row:1;width:min(var(--ws-ecd-form-width),100%);margin-inline-end:0;margin-block-end:4px}
    .ws-remaining-metric,.ws-estimate-actions{grid-column:1/-1;grid-row:auto}
}
@container (max-width:22rem){
    .ws-identity-data{grid-column:1/-1;grid-row:1;grid-template-columns:minmax(0,1.3fr) minmax(0,1fr);row-gap:5px}
    .ws-number{grid-column:1/-1;justify-self:start;align-content:center;min-height:28px}
    .ws-card-controls{align-self:start}
}
@container (max-width:18rem){
    .ws-estimate-actions{gap:.5rem}
    .ws-forecast-toggle,.ws-ro-toggle{font-size:11px}
    .ws-forecast-toggle{width:5.25rem;padding-inline:2px}
    .ws-ro-toggle{padding-inline:5px}
}
.ws-halves{--ws-ec-compact-width:3.5rem;display:grid;grid-template-columns:minmax(0,2fr) var(--ws-ec-track,minmax(0,1fr)) minmax(0,2fr);align-items:start}.ws-half{min-width:0;overflow:hidden;background:var(--dir-table-bg)}.ws-half+.ws-half{border-left:1px solid var(--dir-border-2)}
.ws-halves:has(> .ws-ec > .ws-half-toggle[aria-expanded=false]){--ws-ec-track:minmax(var(--ws-ec-compact-width),max-content)}
.ws-halves[hidden]{display:none}.ws-halves:not([hidden]){border-top:1px solid var(--dir-border-2)}
@container (max-width:48rem){
    .ws-halves{grid-template-columns:minmax(0,1fr)}
    .ws-half+.ws-half{border-left:0;border-top:1px solid var(--dir-border-2)}
    .ws-ec:has(> .ws-half-toggle[aria-expanded=false]){justify-self:start;width:max-content;min-width:var(--ws-ec-compact-width)}
}
.ws-half-toggle{display:flex;align-items:center;gap:16px;width:100%;border:0;border-bottom:1px solid var(--dir-border);padding:7px 10px;background:var(--dir-thead-bg);color:var(--dir-muted);font-size:12px;white-space:nowrap;overflow-x:auto;text-align:left}.ws-half-toggle>*{flex-shrink:0}.ws-half-label{font-weight:600;color:var(--dir-text);margin-right:auto}.ws-half-toggle strong{font-variant-numeric:tabular-nums;color:var(--dir-text);margin-left:4px}.ws-half-toggle i{font-size:10px}.ws-half-toggle[aria-expanded=true] i{transform:rotate(180deg)}.ws-half-toggle:hover,.ws-half-toggle:focus-visible{background:var(--dir-row-active)}
.ws-half-toggle[aria-expanded=false]{border-bottom:0}
.ws-ec > .ws-half-toggle{gap:8px}
.ws-ec > .ws-half-toggle[aria-expanded=false]{gap:6px;padding-inline:8px}
.ws-ec-heading{display:inline-flex;align-items:center;gap:5px}
.ws-ec-heading [data-ws-count]{font-weight:400}
.ws-ec [data-ws-count]:empty,.ws-ec > .ws-half-toggle[aria-expanded=false] > strong{display:none}
.ws-half:not(.ws-ec) .ws-half-label,.ws-secondary-data{color:#9ca3af}
html[data-bs-theme=light] .ws-half:not(.ws-ec) .ws-half-label,html[data-bs-theme=light] .ws-secondary-data{color:#6b7280}
.ws-detail{height:330px;max-height:330px;overflow:auto;width:100%;min-width:0}.ws-detail[hidden]{display:none!important}
.ws-fullscreen{
    position:fixed;inset:0;width:100%;height:100dvh;max-width:none;max-height:none;margin:0;padding:0;
    border:0;overflow:hidden;background:var(--dir-bg);color:var(--dir-text);container-type:inline-size;
}
.ws-fullscreen[open]{display:flex;flex-direction:column}
.ws-fullscreen-header{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-shrink:0;padding:8px 12px;background:var(--dir-panel-bg)}
.ws-fullscreen-header h2{margin:0;font-size:16px;font-weight:600}
.ws-fullscreen .ws-halves{flex:1;min-height:0;grid-template-rows:minmax(0,1fr);align-items:stretch;overflow:hidden}
.ws-fullscreen .ws-half{display:flex;flex-direction:column;min-height:0}
.ws-fullscreen .ws-half-toggle{flex:none}
.ws-fullscreen .ws-detail{flex:auto;min-height:0;height:auto;max-height:none;overscroll-behavior:contain}
@container (max-width:48rem){
    .ws-fullscreen .ws-halves{grid-template-rows:none;grid-auto-rows:max-content;align-content:start;overflow:auto;overscroll-behavior:contain}
    .ws-fullscreen .ws-detail{flex:none}
}
.ws-kit-summary{display:grid;gap:5px;padding:10px 12px;font-size:12px;color:var(--dir-text)}
.ws-kit-summary span{color:var(--dir-muted)}
.ws-parts-section-title{margin:0;padding:8px 10px;background:var(--dir-thead-bg);color:var(--dir-text);font-size:12px}
.ws-prl-heading{display:flex;align-items:center;flex-wrap:wrap;gap:6px 18px;padding:4px 10px;background:var(--dir-thead-bg);color:var(--dir-text);font-size:12px}
.ws-prl-summary{display:flex;align-items:baseline;gap:8px}
.ws-prl-heading .ws-parts-section-title{padding:0}
.ws-prl-search{flex:1 1 12rem;min-width:0;max-width:16rem;font-size:12px;background-color:var(--dir-input-bg);color:var(--dir-input-text);border-color:var(--dir-input-border)}
.ws-prl-search:focus{background-color:var(--dir-input-bg);color:var(--dir-input-text)}
.ws-prl-search::placeholder{color:var(--dir-muted)}
.ws-parts-disclosure > summary{cursor:pointer}
.ws-parts-disclosure > summary:is(:hover,:focus-visible){background:var(--dir-row-active)}
.ws-quantity-progress{display:inline-flex;align-items:baseline;gap:.55em;white-space:nowrap;font-variant-numeric:tabular-nums}
.ws-half-toggle .ws-quantity-progress strong{margin:0}
.ws-kit-details .ws-quantity-progress{margin-inline-start:8px}
.ws-table.ws-replacement-table{min-width:420px}
.ws-replacement-table th.num{padding-inline:3px}
.ws-reserve-box{
    --ws-box-edge:#000;
    --ws-box-shape:polygon(23% 0,100% 0,100% 64%,77% 100%,0 100%,0 36%);
    position:relative;display:inline-block;width:16px;height:11px;margin-inline-end:2px;
    color:#f4c454;background:var(--ws-box-edge);clip-path:var(--ws-box-shape);vertical-align:baseline;
}
.ws-reserve-box::before{
    content:"";position:absolute;inset:.7px;clip-path:var(--ws-box-shape);
    background:
        linear-gradient(var(--ws-box-edge),var(--ws-box-edge)) left 3.5px/80% 1px no-repeat,
        linear-gradient(var(--ws-box-edge),var(--ws-box-edge)) 11.3px 3.3px/1px 7px no-repeat,
        currentColor;
}
.ws-reserve-box::after{
    content:"";position:absolute;inset:1.5px 2.3px auto;height:2.5px;
    background:var(--dir-thead-bg);clip-path:polygon(24% 0,100% 0,76% 100%,0 100%);
}
.ws-quantity-progress .ws-progress-percent[data-tone=complete]{color:#46c997}
.ws-quantity-progress .ws-progress-percent[data-tone=partial]{color:#f4c454}
.ws-quantity-progress .ws-progress-percent[data-tone=low]{color:#ff8792}
html[data-bs-theme=light] .ws-reserve-box,html[data-bs-theme=light] .ws-quantity-progress .ws-progress-percent[data-tone=partial]{color:#91620a}
html[data-bs-theme=light] .ws-quantity-progress .ws-progress-percent[data-tone=complete]{color:#157347}
html[data-bs-theme=light] .ws-quantity-progress .ws-progress-percent[data-tone=low]{color:#af2937}
.ws-table{table-layout:fixed;width:100%;min-width:480px;border-collapse:collapse;font-size:12px;color:var(--dir-text);background:var(--dir-table-bg)}.ws-table th{position:sticky;top:0;z-index:2;background:var(--dir-thead-bg);font-size:11px;color:var(--dir-muted);text-align:left}.ws-table th,.ws-table td{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;padding:5px 6px;border:1px solid var(--dir-border-2);vertical-align:middle;line-height:20px}.ws-table .num{text-align:center;font-variant-numeric:tabular-nums}
.ws-empty{padding:15px!important;color:var(--dir-muted);font-size:12px;text-align:center}.ws-sent{color:#60cbee}
.ws-process-remaining{font-size:11px;line-height:16px;font-variant-numeric:tabular-nums}.ws-process-overdue{color:#ff737b}html[data-bs-theme=light] .ws-process-overdue{color:#c82333}
.ws-process-table tbody td{vertical-align:top}
.ws-route-steps{display:grid;gap:3px;margin:0;padding:0;list-style:none}
.ws-route-step{display:flex;align-items:baseline;gap:6px;min-width:0;white-space:nowrap}
.ws-route-step strong{min-width:0;overflow:hidden;text-overflow:ellipsis}
.ws-route-step :is(.ws-route-state,.ws-process-remaining){flex-shrink:0;font-size:11px}
.ws-filters .select2-selection__clear{font-size:18px;font-weight:400;color:var(--dir-muted);margin-right:22px}
.ws-filters>div{min-width:0}.ws-filters .select2-container{width:100%!important}.ws-filters .select2-selection--single{height:34px;background:var(--dir-input-bg);border:1px solid var(--dir-input-border);border-radius:6px}.ws-filters .select2-selection__rendered{line-height:32px!important;color:var(--dir-input-text)!important;font-size:13px}.ws-filters .select2-selection__arrow{height:32px!important}.ws-customer-dropdown{background:var(--dir-input-bg)!important;color:var(--dir-input-text)!important;border-color:var(--dir-input-border)!important}.ws-customer-dropdown .select2-search__field{background:var(--dir-input-bg);color:var(--dir-input-text);border:1px solid var(--dir-input-border)!important}.ws-customer-dropdown .select2-results__option{font-size:13px}.ws-customer-dropdown .select2-results__option--highlighted{background:#245d82!important;color:#fff!important}
html[data-bs-theme=light] .ws-number{color:#173f73}html[data-bs-theme=light] .ws-sent{color:#176681}
@media(max-width:1150px){.wo-status{padding:12px}.ws-filters{grid-template-columns:minmax(0,1fr) minmax(0,1.25fr)}}
.ws-awaiting-approval{color:var(--dir-muted)}.ws-active,.ws-esd-future,.ws-esd-returned{color:#46c997}.ws-esd-soon{color:#ffdc65}.ws-esd-overdue{color:#ff737b}
html[data-bs-theme=light] :is(.ws-active,.ws-esd-future,.ws-esd-returned){color:#157347}html[data-bs-theme=light] .ws-esd-soon{color:#946c00}html[data-bs-theme=light] .ws-esd-overdue{color:#c82333}
.ws-loading-dots{display:inline-flex;gap:3px;margin-left:4px;font-size:18px;line-height:1}.ws-loading-dots span{animation:ws-loading-dot 1s infinite}.ws-loading-dots span:nth-child(2){animation-delay:.15s}.ws-loading-dots span:nth-child(3){animation-delay:.3s}
@keyframes ws-loading-dot{0%,80%,100%{opacity:.25;transform:translateY(0)}40%{opacity:1;transform:translateY(-3px)}}
@media(prefers-reduced-motion:reduce){.ws-loading-dots span{animation:none;opacity:1}}
.ws-status-label{font-size:11px;text-transform:uppercase;letter-spacing:1px;color:var(--dir-muted);display:block;line-height:1.15;margin-bottom:1px}
.ws-status-options{--ws-status-gap:24px;display:flex;align-items:center;gap:8px var(--ws-status-gap);min-height:34px;flex-wrap:wrap}
.ws-status-checks{display:inline-flex;align-items:center;flex-wrap:wrap;gap:4px var(--ws-status-gap);max-width:100%}
.ws-filters .ws-status-options label{display:inline-flex;align-items:center;gap:6px;min-height:34px;margin:0;color:var(--dir-text);font-size:15px;font-weight:600;text-transform:none;letter-spacing:0;white-space:nowrap;cursor:pointer}
.ws-status-options .form-check-input{width:18px;height:18px;margin:0;flex-shrink:0}
.ws-status-options .form-check-input:not(:checked){border-color:var(--dir-muted)}
@media(max-width:1150px){.ws-filters>div:last-child{grid-column:1/-1}}
.ws-remaining-toggle{border:0;background:transparent;color:var(--dir-link,#60cbee);text-decoration:underline;cursor:pointer;padding:0 5px;font:inherit;min-width:24px}
.ws-remaining-popover{--ws-popup-bg:#3b3f44;--ws-popup-head:#4b5056;--ws-popup-border:#858b92;--ws-popup-text:#f4f4f4;position:fixed;z-index:1080;width:min(380px,calc(100vw - 16px));max-height:min(360px,calc(100vh - 16px));overflow:auto;padding:10px;background:var(--ws-popup-bg);color:var(--ws-popup-text);border:1px solid var(--ws-popup-border);border-radius:7px;box-shadow:0 10px 32px #0009;font-size:12px}.ws-forecast-popover{width:min(700px,calc(100vw - 16px));max-height:min(560px,calc(100vh - 16px))}.ws-forecast-route{margin-top:12px}.ws-forecast-critical{color:#ff9292}.ws-forecast-next{color:#ffd166}html[data-bs-theme=light] .ws-forecast-critical{color:#b42318}html[data-bs-theme=light] .ws-forecast-next{color:#856000}.ws-forecast-note{margin:6px 0;line-height:1.5}.ws-remaining-heading{display:flex;align-items:flex-start;gap:8px;font-weight:600;margin-bottom:7px;overflow-wrap:anywhere}.ws-remaining-heading span{flex:1;min-width:0}.ws-remaining-heading button{border:0;background:transparent;color:var(--ws-popup-text);font-size:22px;line-height:20px;padding:0 3px;cursor:pointer}.ws-remaining-table{width:100%;table-layout:fixed;border-collapse:collapse}.ws-remaining-table th,.ws-remaining-table td{padding:5px 4px;border:1px solid var(--ws-popup-border);white-space:normal;overflow-wrap:anywhere;line-height:17px;text-align:left}.ws-remaining-table th{background:var(--ws-popup-head);color:var(--ws-popup-text)}.ws-remaining-table td:last-child,.ws-remaining-table th:last-child{text-align:center}

.ws-ec-table{min-width:240px}.ws-ec-table td{font-size:11px;padding-inline:3px}.ws-ec-table th{padding-inline:3px}
.ws-part-reference{display:grid;grid-template-columns:var(--ws-ipl-width,9ch) minmax(0,1fr);align-items:baseline;column-gap:7px;min-width:0;font-variant-numeric:tabular-nums}.ws-part-ipl{text-align:right;font-family:ui-monospace,Consolas,monospace;font-size:11px;white-space:nowrap}.ws-part-pn{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.ws-ec-sent,.ws-ec-returned,.ws-ec-open{color:#198754;line-height:1;display:inline-block;vertical-align:middle}.ws-ec-sent{font-size:20px}.ws-ec-returned{font-size:22px}.ws-ec-open{font-size:12px;font-weight:600}
html[data-bs-theme=light] .ws-remaining-popover{--ws-popup-bg:#eeeeee;--ws-popup-head:#dedede;--ws-popup-border:#999999;--ws-popup-text:#292929;box-shadow:0 8px 26px #29292940}
html[data-bs-theme=light] :is(.wo-status,.ws-ro-dialog){
    --ws-info-text:#14577f;
    --ws-info-hover-text:#103e5c;
    --ws-info-bg:#eef6fc;
    --ws-info-hover-bg:#deedf8;
    --ws-info-border:#5e8099;
}
html[data-bs-theme=light] .wo-status :is(.ws-header h1,.ws-total,.nav-tabs .nav-link:not(.active),.ws-forecast-toggle,.ws-ro-toggle,.ws-card-toggle,.ws-fullscreen-toggle,.ws-remaining-toggle){
    color:var(--ws-info-text);
}
html[data-bs-theme=light] .wo-status :is(.ws-forecast-toggle,.ws-ro-toggle){font-weight:600}
html[data-bs-theme=light] .wo-status .ws-ro-toggle{background:var(--ws-info-bg);border-color:var(--ws-info-border)}
html[data-bs-theme=light] .wo-status :is(.ws-forecast-toggle:enabled,.ws-ro-toggle,.ws-card-toggle,.ws-fullscreen-toggle,.ws-remaining-toggle):hover{
    background:var(--ws-info-hover-bg);
    color:var(--ws-info-hover-text);
}
html[data-bs-theme=light] .wo-status .ws-forecast-toggle:disabled:not([aria-busy=true]){background:transparent;color:#526172;opacity:1}
html[data-bs-theme=light] .wo-status :is(.ws-forecast-toggle,.ws-ro-toggle,.ws-card-toggle,.ws-fullscreen-toggle,.ws-remaining-toggle,.ws-ecd-input,.ws-ecd-clear,.nav-tabs .nav-link):focus-visible{
    outline:2px solid var(--ws-info-text);
    outline-offset:2px;
}
html[data-bs-theme=light] :is(.wo-status,.ws-ro-dialog) .btn-outline-info{
    --bs-btn-color:var(--ws-info-text);
    --bs-btn-border-color:var(--ws-info-border);
    --bs-btn-hover-color:var(--ws-info-hover-text);
    --bs-btn-hover-bg:var(--ws-info-hover-bg);
    --bs-btn-hover-border-color:var(--ws-info-border);
    --bs-btn-active-color:var(--ws-info-hover-text);
    --bs-btn-active-bg:var(--ws-info-hover-bg);
    --bs-btn-active-border-color:var(--ws-info-border);
    --bs-btn-focus-shadow-rgb:20,87,127;
}
</style>
@endsection
@section('content')
<div class="wo-status ws-restoring">
    @include('admin.workorders.partials.status-tabs')
    <header class="ws-header"><h1>WO Status</h1><div class="ws-total"><strong id="wsTotal">{{ $workorders->total() }}</strong> workorders</div></header>
    <form method="get" action="{{ route('workorders.status') }}" class="ws-filters" id="woStatusFilters" data-no-spinner>
        <div><label for="wsCustomer">Customer</label><select id="wsCustomer" name="customer_id" class="form-select"><option value="">All customers</option>@foreach($customers as $customer)<option value="{{ $customer->id }}" @selected(request('customer_id') == $customer->id)>{{ $customer->name }}</option>@endforeach</select></div>
        <div><label for="wsWorkorder">Workorder number</label><input id="wsWorkorder" name="number" class="form-control" type="search" inputmode="numeric" autocomplete="off" placeholder="Search WO number…" value="{{ $selectedNumber }}" maxlength="20"></div>
        <div><span class="ws-status-label" id="wsStatusLabel">Status</span>
            <input type="hidden" id="wsState" name="state" value="{{ $uiState['filters']['state'] }}">
            <div class="ws-status-options">
                <div class="ws-status-checks" role="group" aria-labelledby="wsStatusLabel">
                    @foreach(['active'=>'Active','approved'=>'Approved'] as $key=>$label)
                        <label><input type="checkbox" class="form-check-input" data-ws-status="{{ $key }}" @checked(in_array($key, explode(',', $uiState['filters']['state']), true))> {{ $label }}</label>
                    @endforeach
                </div>
                <div class="ws-status-checks" role="group" aria-label="Sort workorders">
                    <label><input type="checkbox" class="form-check-input" id="wsSort" name="sort" value="remaining" @checked(($uiState['filters']['sort'] ?? null) === 'remaining')> Remaining processes ↑</label>
                    <label><input type="checkbox" class="form-check-input" id="wsSortEcd" name="sort" value="ecd" @checked(($uiState['filters']['sort'] ?? null) === 'ecd')> ECD ↑</label>
                </div>
            </div>
        </div>

    </form>
    <div class="ws-scroll">
        <div id="wsCards">@include('admin.workorders.partials.status-cards')</div>
        <dialog class="ws-fullscreen" id="wsFullscreen" aria-labelledby="wsFullscreenTitle">
            <header class="ws-fullscreen-header">
                <h2 id="wsFullscreenTitle"></h2>
                <button type="button" class="ws-fullscreen-toggle" data-ws-fullscreen-close aria-label="Exit full window" title="Exit full window" autofocus><i class="bi bi-fullscreen-exit" aria-hidden="true"></i></button>
            </header>
        </dialog>
        <div id="wsSentinel" class="ws-empty" role="status" aria-live="polite" data-next="{{ $nextUrl }}"></div>
        <button id="wsRetry" class="btn btn-outline-info d-none" type="button">Retry</button>
    </div>

</div>
<div class="modal fade ws-ro-dialog" id="wsRoModal" tabindex="-1" aria-labelledby="wsRoTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-6" id="wsRoTitle">RO Envelope</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body ws-ro-content" id="wsRoContent" aria-live="polite"></div>
        </div>
    </div>
</div>
@endsection
@section('scripts')
<script id="wsInitialState" type="application/json">@json($uiState)</script>
<script src="{{ asset('js/mains/ro-matrix.js') }}?v={{ filemtime(public_path('js/mains/ro-matrix.js')) }}"></script>
<script src="{{ asset('js/wo-status.js') }}?v={{ filemtime(public_path('js/wo-status.js')) }}"></script>
@endsection



