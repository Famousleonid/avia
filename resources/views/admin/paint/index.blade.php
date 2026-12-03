@extends('admin.master')

@section('style')
    @include('admin.mains.partials.styles')
    <style>
        .paint-page-root {
            --paint-page-bg: #0e1319;
            --dir-bg: var(--paint-page-bg);
            background: var(--paint-page-bg);
            flex: 1 1 0;
            min-height: 0;
            overflow: hidden;
            display: flex;
            flex-direction: column;
        }
        .paint-page-root .dir-panel {
            background: var(--paint-page-bg);
            flex: 1 1 0;
            height: auto;
            max-height: none;
            min-height: 0;
            min-width: 0;
            overflow: hidden;
        }
        .paint-page-root > .card,
        .paint-page-root > .card > .card-body {
            flex: 1 1 0;
            min-height: 0;
            overflow: hidden;
        }
        .paint-page-root > .card > .card-header {
            flex: 0 0 auto;
        }
        .paint-page-root .paint-toolbar {
            flex-wrap: wrap;
        }
        .paint-page-root {
            --paint-sidebar-bg: var(--sidebar-bg, #343A40);
            --paint-sidebar-text: #fff;
            --paint-sidebar-text-strong: #fff;
            --paint-sidebar-muted: rgba(255, 255, 255, .82);
        }
        html[data-bs-theme] .paint-page-root,
        html[data-bs-theme] .paint-page-root > .card {
            background: var(--paint-page-bg) !important;
        }
        html[data-bs-theme="light"] .paint-page-root {
            --paint-page-bg: #e8edf2;
            --paint-sidebar-bg: #fff;
            --paint-sidebar-text: #243447;
            --paint-sidebar-text-strong: #172b40;
            --paint-sidebar-muted: #526477;
        }
        html[data-bs-theme="light"] :is(.paint-page-root, #paintDocumentsModal, #paintLostModal, #paintLostAddModal) {
            --bs-info: #08758b;
            --bs-info-rgb: 8, 117, 139;
        }
        html[data-bs-theme="light"] :is(.paint-page-root, #paintDocumentsModal, #paintLostModal, #paintLostAddModal) .btn-outline-info {
            --bs-btn-color: #08758b;
            --bs-btn-border-color: #08758b;
            --bs-btn-hover-bg: #08758b;
            --bs-btn-hover-border-color: #08758b;
            --bs-btn-hover-color: #fff;
            --bs-btn-active-bg: #08758b;
            --bs-btn-active-color: #fff;
            --bs-btn-disabled-color: #526477;
            --bs-btn-disabled-border-color: #9cabb9;
        }
        html[data-bs-theme="light"] #paint-wo-table tbody tr.paint-row-master:hover td { background: #e9f3fb !important; }
        html[data-bs-theme="light"] .paint-page-root .paint-owner-action { color: #344e68 !important; }
        html[data-bs-theme="light"] .paint-page-root .paint-queue-position-input.is-unqueued { color: #526477 !important; border-color: #9cabb9 !important; }
        html[data-bs-theme="light"] .paint-page-root .paint-drag-handle { color: #63788c; }
        html[data-bs-theme="light"] #paint-wo-table tbody input.paint-date-display { color-scheme: light; }
        .paint-table-outer.paint-table-scroll {
            flex: 1 1 0;
            min-height: 0;
            max-height: none;
        }
        #paintLostModal .modal-dialog { width: calc(100% - 2rem); max-width: 1000px; margin: 1rem auto; min-height: calc(100% - 2rem); }
        #paintLostModal .modal-content { height: min(70dvh, 640px); min-height: 0; overflow: hidden; }
        #paintLostModal .modal-header { flex: 0 0 auto; }
        #paintLostPanel { display: flex; flex-direction: column; min-height: 0; overflow: hidden; gap: 1rem; }
        .paint-lost-toolbar { display: flex; align-items: center; flex-wrap: wrap; gap: .75rem; flex: 0 0 auto; }
        .paint-lost-search-input { flex: 1 1 12rem; width: auto; max-width: 28rem; min-width: 0; }
        .paint-lost-scroll { flex: 1 1 0; min-height: 0; overflow: auto; padding: .4rem; }
        .paint-lost-track { display: grid; grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); gap: 1rem; align-content: start; }
        .paint-lost-item { min-width: 0; }
        .paint-lost-thumb { object-fit: cover; display: block; }
        @media (max-width: 767px) {
            #paintLostModal .modal-dialog { width: calc(100% - 1rem); margin: .5rem auto; min-height: calc(100% - 1rem); }
            #paintLostModal .modal-content { height: min(80dvh, 640px); }
        }
        .paint-drag-handle {
            cursor: grab;
            color: rgba(148, 163, 184, .42);
            user-select: none;
        }
        .paint-row-master:hover .paint-drag-handle {
            color: var(--bs-info);
        }
        .paint-drag-handle:active { cursor: grabbing; }
        #paint-sortable-tbody tr.sortable-chosen td {
            background: rgba(13, 110, 253, .16) !important;
        }
        #paint-sortable-tbody tr.sortable-ghost td {
            opacity: .92;
            background: rgba(13, 110, 253, .24) !important;
        }
        #paint-sortable-tbody tr.sortable-drag td {
            opacity: 1 !important;
            background: rgba(13, 110, 253, .28) !important;
            box-shadow: inset 0 0 0 1px rgba(13, 110, 253, .45);
        }
        /* Ширина колонок — colgroup + table-layout:fixed; без горизонтальной прокрутки */
        .paint-table-outer {
            width: 100%;
            max-width: 100%;
            overflow-x: hidden;
            overflow-y: auto;
            background: var(--paint-page-bg) !important;
        }
        #paint-wo-table {
            --dir-table-bg: var(--paint-sidebar-bg);
            --dir-text: var(--paint-sidebar-text);
            --dir-muted: var(--paint-sidebar-muted);
            --bs-table-bg: var(--paint-sidebar-bg);
            --bs-table-color: var(--paint-sidebar-text);
            --bs-table-hover-color: var(--paint-sidebar-text);
            --bs-table-active-color: var(--paint-sidebar-text);
            background: var(--paint-sidebar-bg) !important;
            color: var(--paint-sidebar-text) !important;
            table-layout: fixed;
            width: 100%;
            max-width: 100%;
        }
        /* Тело таблицы (без шапки): 14px; при ширине ≤1280px — 12px */
        #paint-wo-table tbody {
            font-size: 16px;
        }
        #paint-wo-table tbody td.small {
            font-size: 1em;
        }
        #paint-wo-table tbody .form-control,
        #paint-wo-table tbody .form-control-sm {
            font-size: 1em;
        }
        #paint-wo-table tbody .btn-sm {
            font-size: 1em;
        }
        @media (max-width: 1280px) {
            #paint-wo-table tbody {
                font-size: 13px;
            }
        }
        #paint-wo-table th,
        #paint-wo-table td {
            overflow: hidden;
            vertical-align: middle;
        }
        #paint-wo-table tbody > tr > td,
        #paint-wo-table tbody > tr > th {
            background: var(--paint-sidebar-bg) !important;
            color: var(--paint-sidebar-text) !important;
        }
        #paint-wo-table tbody tr {
            transition: background-color .18s ease, box-shadow .18s ease, opacity .18s ease;
        }
        #paint-wo-table tbody tr.paint-row-master td {
            border-top-color: rgba(13, 202, 240, .18);
        }
        #paint-wo-table tbody tr.paint-row-master:hover td {
            background: rgba(73, 80, 87, .72) !important;
        }
        #paint-wo-table tbody tr.paint-row-closed {
            opacity: .72;
        }
        #paint-wo-table tbody tr.paint-row-closed:hover {
            opacity: .92;
        }
        #paint-wo-table tbody tr.paint-row-unqueued td {
            color: var(--paint-sidebar-muted) !important;
        }
        #paint-wo-table .paint-col-wrap {
            white-space: normal;
            word-break: break-word;
            overflow-wrap: anywhere;
        }
        #paint-wo-table .paint-col-ellipsis {
            white-space: nowrap;
            text-overflow: ellipsis;
        }
        /* Сумма ~100%: фиксированное распределение без min-width в rem → без горизонтального скролла */
        #paint-wo-table col.paint-col-drag { width: 35px;}
        #paint-wo-table col.paint-col-num { width: 60px; }
        #paint-wo-table col.paint-col-wo { width: 95px; }
        #paint-wo-table col.paint-col-customer { width: auto; }
        #paint-wo-table col.paint-col-aircraft { width: auto; }
        #paint-wo-table col.paint-col-owner { width: auto; }
        #paint-wo-table col.paint-col-detail { width: 170px; }
        #paint-wo-table col.paint-col-date { width: 142px !important; min-width: 142px !important; max-width: 142px !important; }
        #paint-wo-table th.paint-col-date-cell,
        #paint-wo-table td.paint-col-date-cell {
            width: 142px !important;
            min-width: 142px !important;
            max-width: 142px !important;
        }
        #paint-wo-table:not(.paint-table-has-drag) col.paint-col-num { width: 125px; }
        .paint-col-priority {
            max-width: 100%;
        }
        .js-paint-position-input {
            min-width: 0;
            max-width: 100%;
            width: 100%;
            padding: .35rem .5rem;
            text-align: center;
            font-size: 1em;
            background: var(--dir-input-bg, rgba(33,37,41,.85)) !important;
            border-color: var(--dir-input-border) !important;
            color: var(--dir-text) !important;
        }
        .paint-queue-position-input {
            border-radius: 999px;
            font-weight: 700;
            letter-spacing: .03em;
            box-shadow: inset 0 0 0 1px rgba(13, 202, 240, .18);
            transition: background-color .18s ease, border-color .18s ease, box-shadow .18s ease, transform .18s ease;
        }
        .paint-queue-position-input.is-queued {
            background: rgba(13, 202, 240, .12) !important;
            border-color: rgba(13, 202, 240, .42) !important;
            color: var(--bs-info) !important;
        }
        .paint-queue-position-input.is-unqueued {
            background: rgba(148, 163, 184, .06) !important;
            border-color: rgba(148, 163, 184, .18) !important;
            color: rgba(148, 163, 184, .72) !important;
        }
        .paint-queue-position-input:focus {
            border-color: var(--bs-info) !important;
            box-shadow: 0 0 0 .16rem rgba(13, 202, 240, .18), inset 0 0 0 1px rgba(13, 202, 240, .38);
            transform: translateY(-1px);
        }
        .paint-queue-position-value {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 2.35rem;
            min-height: 1.55rem;
            border-radius: 999px;
            border: 1px solid rgba(13, 202, 240, .42);
            background: rgba(13, 202, 240, .12);
            color: var(--bs-info) !important;
            font-weight: 700;
            letter-spacing: .03em;
        }
        .js-paint-msg-owner {
            cursor: pointer;
            text-decoration: none;
        }
        .paint-owner-action {
            color: rgba(226, 232, 240, .82) !important;
            border-radius: 999px;
            max-width: 100%;
        }
        .paint-owner-action:hover {
            color: var(--bs-info) !important;
            background: rgba(13, 202, 240, .08);
        }
        .paint-dir-table thead th {
            color: var(--bs-info) !important;
            background: var(--dir-thead-bg, #343A40) !important;
        }
        .paint-wo-label {
            font-variant-numeric: tabular-nums;
            letter-spacing: 0.02em;
        }
        .paint-wo-prefix {
            color: var(--paint-sidebar-muted) !important;
        }
        .paint-wo-label {
            font-weight: 700;
        }
        #paint-wo-table .paint-wo-label,
        #paint-wo-table .paint-wo-label .text-light {
            color: var(--paint-sidebar-text-strong) !important;
        }
        html[data-bs-theme="light"] #paint-wo-table .paint-wo-label,
        html[data-bs-theme="light"] #paint-wo-table .paint-wo-label .text-light {
            color: var(--paint-sidebar-text-strong) !important;
        }
        html[data-bs-theme="light"] #paint-wo-table .paint-wo-label .paint-wo-prefix {
            color: var(--paint-sidebar-muted) !important;
        }
        .paint-detail-pill {
            display: inline-flex;
            max-width: 100%;
            min-height: 1.45rem;
            align-items: center;
            justify-content: center;
            padding: .05rem .45rem;
            border-radius: 999px;
            background: rgba(148, 163, 184, .08);
            color: rgba(226, 232, 240, .9);
            border: 1px solid rgba(148, 163, 184, .12);
        }
        html[data-bs-theme="light"] #paint-wo-table .paint-detail-pill {
            background: #edf4fa;
            border-color: #b9cbd9;
            color: #294b65 !important;
        }
        .paint-row-master .paint-detail-pill {
            background: rgba(13, 202, 240, .08);
            border-color: rgba(13, 202, 240, .14);
        }
        .paint-date-readonly.finish-input {
            cursor: default;
            pointer-events: none;
        }
        .paint-date-readonly.finish-input:not(.has-finish) {
            background-image: none !important;
            padding-right: 0.35em !important;
        }
        #paint-wo-table input.paint-date-readonly.finish-input.has-finish {
            background-image: none !important;
            background-color: rgba(25, 135, 84, .1);
            padding-right: 0.35em !important;
        }
        /* Видимая дата: dd.mon.yyyy; отступы в em — с масштабом tbody (≤1280px = 12px), без «запаса» mains 3.5rem под галочку */
        #paint-wo-table tbody input[type="text"].paint-date-display.finish-input {
            cursor: pointer;
            padding-right: 1.65em !important;
            padding-left: .72em !important;
            text-align: left;
            direction: ltr;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='%236c757d' viewBox='0 0 16 16'%3E%3Cpath d='M3 0a1 1 0 0 0-1 1v1H1.5A1.5 1.5 0 0 0 0 3.5v11A1.5 1.5 0 0 0 1.5 16h13a1.5 1.5 0 0 0 1.5-1.5v-11A1.5 1.5 0 0 0 14.5 2H14V1a1 1 0 0 0-2 0v1H4V1a1 1 0 0 0-1-1zM1 5h14v9.5a.5.5 0 0 1-.5.5h-13a.5.5 0 0 1-.5-.5V5z'/%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 0.15em center;
            background-size: 1em 1em;
        }
        #paint-wo-table tbody input[type="text"].paint-date-display.finish-input.has-finish {
            background-color: rgba(25, 135, 84, .1);
            /* только календарь, без галочки mains */
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='%236c757d' viewBox='0 0 16 16'%3E%3Cpath d='M3 0a1 1 0 0 0-1 1v1H1.5A1.5 1.5 0 0 0 0 3.5v11A1.5 1.5 0 0 0 1.5 16h13a1.5 1.5 0 0 0 1.5-1.5v-11A1.5 1.5 0 0 0 14.5 2H14V1a1 1 0 0 0-2 0v1H4V1a1 1 0 0 0-1-1zM1 5h14v9.5a.5.5 0 0 1-.5.5h-13a.5.5 0 0 1-.5-.5V5z'/%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 0.15em center;
            background-size: 1em 1em;
            padding-right: 1.65em !important;
            padding-left: .72em !important;
        }
        /* Служебный нативный input[type=date]: скрыт визуально, но открывается через showPicker по клику на display */
        .paint-date-input-wrap .js-paint-picker-aid {
            position: absolute;
            width: 1px;
            height: 1px;
            padding: 0;
            margin: -1px;
            overflow: hidden;
            clip: rect(0, 0, 0, 0);
            white-space: nowrap;
            border: 0;
            opacity: 0;
            pointer-events: none;
        }
        .paint-date-input-wrap .js-paint-picker-aid::-webkit-datetime-edit-fields-wrapper {
            opacity: 0;
        }
        .paint-date-input-wrap {
            position: relative;
            min-width: 0;
        }
        #paint-wo-table tbody input[type="text"].paint-date-display {
            color-scheme: dark;
            min-height: calc(1.8125rem + 2px);
            padding: 0.25em 1.65em 0.25em .72em !important;
            font-size: 1em;
            position: relative;
            z-index: 1;
            width: 100%;
            min-width: 0;
            max-width: none;
            box-sizing: border-box;
        }
        #paint-wo-table tbody .paint-date-display,
        #paint-wo-table tbody .paint-date-readonly {
            border-radius: 999px;
            border-color: rgba(148, 163, 184, .24) !important;
            background-color: rgba(15, 23, 42, .48) !important;
            color: rgba(226, 232, 240, .88) !important;
            box-shadow: inset 0 0 0 1px rgba(148, 163, 184, .06);
            transition: border-color .18s ease, box-shadow .18s ease, background-color .18s ease, transform .18s ease;
        }
        html[data-bs-theme="light"] #paint-wo-table tbody .paint-date-display,
        html[data-bs-theme="light"] #paint-wo-table tbody .paint-date-readonly {
            background-color: #fff !important;
            color: #000 !important;
            border-color: rgba(33, 37, 41, .24) !important;
        }
        #paint-wo-table tbody .paint-date-display:hover,
        #paint-wo-table tbody .paint-date-display:focus {
            border-color: rgba(13, 202, 240, .52) !important;
            box-shadow: 0 0 0 .12rem rgba(13, 202, 240, .12), inset 0 0 0 1px rgba(13, 202, 240, .24);
            transform: translateY(-1px);
        }
        #paint-wo-table tbody .paint-date-display.has-finish,
        #paint-wo-table tbody .paint-date-readonly.has-finish {
            border-color: rgba(25, 135, 84, .42) !important;
            background-color: rgba(25, 135, 84, .12) !important;
            color: rgba(229, 255, 239, .95) !important;
        }
        html[data-bs-theme="light"] #paint-wo-table tbody .paint-date-display.has-finish,
        html[data-bs-theme="light"] #paint-wo-table tbody .paint-date-readonly.has-finish {
            background-color: rgba(25, 135, 84, .10) !important;
            color: #000 !important;
        }
        #paint-wo-table tbody .paint-date-display.paint-date-empty {
            border-style: dashed;
            background-color: rgba(13, 202, 240, .035) !important;
            color: rgba(148, 163, 184, .76) !important;
        }
        html[data-bs-theme="light"] #paint-wo-table tbody .paint-date-display.paint-date-empty {
            background-color: rgba(13, 110, 253, .035) !important;
            color: #000 !important;
        }
        #paint-wo-table td.paint-col-date-cell {
            padding-left: 2px;
            padding-right: 2px;
        }
        .paint-date-fake-ph {
            display: none;
            position: absolute;
            left: 0.5rem;
            top: 50%;
            transform: translateY(-50%);
            pointer-events: none;
            color: var(--dir-muted, #6c757d);
            font-size: 0.9em;
            z-index: 0;
            line-height: 1;
        }
        .paint-date-input-wrap input.paint-date-display.paint-date-empty:not(:focus) + .paint-date-fake-ph {
            display: block;
        }
        #paint-wo-table td:has(.paint-date-display) {
            position: relative;
            z-index: 1;
        }
        .paint-header-search {
            min-width: 0;
            flex: 1 1 12rem;
            max-width: 456px;
        }
        .paint-header-search .form-control {
            max-width: 440px;
        }
        .paint-header-hide-closed {
            white-space: nowrap;
            font-size: .86rem;
            color: var(--dir-muted, #adb5bd);
        }
        .paint-header-filters {
            margin-left: auto;
            padding-right: .75rem;
            display: flex;
            align-items: center;
            gap: 1rem;
        }
        @media (max-width: 767px) {
            .paint-toolbar > :first-child { flex-basis: 100%; }
            .paint-header-search { flex-basis: 8rem; }
        }
        .paint-table-state {
            position: relative;
            min-width: 0;
            min-height: 0;
            flex: 1 1 0;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            background: var(--paint-page-bg);
        }
        .paint-table-state .paint-table-outer {
            transition: opacity .14s ease;
        }
        .paint-table-state.is-loading .paint-table-outer {
            opacity: 0;
            pointer-events: none;
        }
        .paint-table-state:not(.is-loading) .paint-table-loading {
            opacity: 0;
            pointer-events: none;
        }
        .paint-table-loading {
            position: absolute;
            inset: 0;
            z-index: 4;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 12rem;
            gap: .35rem;
            color: var(--bs-info);
            font-size: .95rem;
            font-weight: 600;
            letter-spacing: 0;
            background: var(--paint-sidebar-bg);
            transition: opacity .14s ease;
        }
        .paint-loading-dots {
            display: inline-flex;
            align-items: flex-end;
            gap: .08rem;
            min-width: 1.05rem;
        }
        .paint-loading-dots span {
            display: inline-block;
            animation: paintLoadingDot .85s ease-in-out infinite;
        }
        .paint-loading-dots span:nth-child(2) {
            animation-delay: .12s;
        }
        .paint-loading-dots span:nth-child(3) {
            animation-delay: .24s;
        }
        @keyframes paintLoadingDot {
            0%, 80%, 100% { transform: translateY(0); opacity: .45; }
            40% { transform: translateY(-.28rem); opacity: 1; }
        }
        #paint-wo-table .paint-col-owner .btn-link {
            display: inline-block;
            max-width: 100%;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            vertical-align: bottom;
        }
        #paint-wo-table .paint-col-date-cell .paint-date-readonly {
            font-size: 1em;
            padding-left: 0.35em !important;
            padding-right: 0.35em !important;
        }
    </style>
@endsection

@php
    $queuedCount = $queuedCount ?? 0;
@endphp

@section('content')
    <div class="container-fluid py-2 paint-page-root">
        <div class="card border-0 dir-page shadow-sm">
            <div class="card-header p-0 mx-0 bg-transparent border-0 dir-topbar">
                <div class="dir-topbar px-3 py-2">
                    <div class="row g-2 align-items-center paint-toolbar">
                        <div class="col-auto flex-shrink-0">
                            <h5 class="mb-0 text-info text-nowrap"
                                title="{{ $queuedCount }} workorder(s) in paint queue">
                                Paint
                                <span class="text-secondary">(</span>
                                <span class="text-success">{{ $queuedCount }}</span>
                                <span class="text-secondary small"> in queue</span>
                                <span class="text-secondary">)</span>
                            </h5>
                        </div>
                        <div class="col min-w-0 paint-header-search">
                            <label for="paintTableSearch" class="visually-hidden">Search table</label>
                            <input type="search"
                                   id="paintTableSearch"
                                   class="form-control form-control-sm dir-input w-100"
                                   placeholder="Search (WO, customer, P/N, owner, dates…)"
                                   autocomplete="off">
                        </div>
                        <div class="col-auto">
                            <button type="button" class="btn btn-outline-info btn-sm" id="paintDocumentsButton"
                                    data-bs-toggle="modal" data-bs-target="#paintDocumentsModal">Documents (<span data-paint-document-count>{{ $paintDocumentCount ?? 0 }}</span>)</button>
                        </div>
                        <div class="col-auto ms-3">
                            <button type="button" class="btn btn-outline-info btn-sm" id="paintLostButton"
                                    data-bs-toggle="modal" data-bs-target="#paintLostModal">Lost parts ({{ ($lostParts ?? collect())->count() }})</button>
                        </div>
                        <div class="col-auto flex-shrink-0 paint-header-filters">
                            <label class="d-inline-flex align-items-center gap-2 m-0 paint-header-hide-closed" for="paintOnlyDateStartRows">
                                <input type="checkbox" id="paintOnlyDateStartRows" checked>
                                <span>Date start only</span>
                            </label>
                            <label class="d-inline-flex align-items-center gap-2 m-0 paint-header-hide-closed" for="paintHideClosedRows">
                                <input type="checkbox" id="paintHideClosedRows">
                                <span>Hide closed</span>
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card-body pt-1 px-3 m-0 flex-grow-1 d-flex flex-column">
                <div class="dir-panel border p-0 px-2 pb-2">
                    <div id="paintTableState" class="paint-table-state is-loading">
                        <div class="paint-table-loading" role="status" aria-live="polite">
                            <span>Loading</span>
                            <span class="paint-loading-dots" aria-hidden="true">
                                <span>.</span><span>.</span><span>.</span>
                            </span>
                        </div>
                        <div class="dir-table-wrap paint-table-scroll paint-table-outer">
                        <table class="table table-sm table-hover align-middle mb-0 dir-table paint-dir-table {{ ($canReorderPaint ?? false) ? 'paint-table-has-drag' : '' }} " id="paint-wo-table">
                            <colgroup>
                                @if($canReorderPaint ?? false)
                                    <col class="paint-col-drag">
                                @endif
                                <col class="paint-col-num">
                                <col class="paint-col-wo">
                                <col class="paint-col-customer">
                                <col class="paint-col-aircraft">
                                <col class="paint-col-owner">
                                <col class="paint-col-detail">
                                <col class="paint-col-date">
                                <col class="paint-col-date">
                            </colgroup>
                            <thead>
                                <tr class="text-center text-small text-nowrap" style="font-size: 12px">
                                    @if($canReorderPaint ?? false)
                                        <th class="paint-col-drag" title="Drag"></th>
                                    @endif
                                    <th class="paint-col-priority" title="Queue position (from workorder)">№</th>
                                    <th>WO #</th>
                                    <th>Customer</th>
                                    <th>AirCraft Type</th>
                                    <th>Owner</th>
                                    <th>Detail (P/N)</th>
                                    <th class="paint-col-date-cell">Date start</th>
                                    <th class="paint-col-date-cell">Date finish</th>
                                </tr>
                            </thead>
                            <tbody id="paint-sortable-tbody">
                            @forelse ($rows as $row)
                                @php
                                    $wo = $row->workorder;
                                    $editTp = $row->edit_paint_process;
                                    $dateUpdateRoute = $editTp instanceof \App\Models\WorkorderStdProcess
                                        ? 'workorder_std_processes.updateDate'
                                        : 'tdrprocesses.updateDate';
                                    $woDigits = (string) ((int) $wo->number);
                                    $woPrefix = mb_substr($woDigits, 0, 3);
                                    $woTail = mb_substr($woDigits, 3);
                                    $fmtPaintDisp = static function ($d) {
                                        if ($d === null) {
                                            return '';
                                        }

                                        return $d->format('d') . '.' . strtolower($d->format('M')) . '.' . $d->format('Y');
                                    };
                                    $startStr = $fmtPaintDisp($row->date_start);
                                    $finishStr = $fmtPaintDisp($row->date_finish);
                                    $tpStartYmd = $editTp?->date_start?->format('Y-m-d') ?? '';
                                    $tpStartDisp = $fmtPaintDisp($editTp?->date_start);
                                    $tpFinishYmd = $editTp?->date_finish?->format('Y-m-d') ?? '';
                                    $tpFinishDisp = $fmtPaintDisp($editTp?->date_finish);
                                    $paintSearchBlob = implode(' ', array_filter([
                                        'w' . $wo->number,
                                        (string) ($wo->customer?->name ?? ''),
                                        (string) ($wo->unit?->manual?->plane?->type ?? ''),
                                        (string) ($wo->unit?->part_number ?? ''),
                                        (string) ($wo->user?->selection_name ?? ''),
                                        (string) ($row->detail_label ?? ''),
                                        $startStr,
                                        $finishStr,
                                    ]));
                                    $paintSearch = function_exists('mb_strtolower')
                                        ? mb_strtolower($paintSearchBlob, 'UTF-8')
                                        : strtolower($paintSearchBlob);
                                    $isClosed = $startStr !== '' && $finishStr !== '';
                                    $hasFinish = $finishStr !== '';
                                    $isQueued = $wo->paint_queue_order !== null;
                                    $isMaster = (bool) ($row->is_queue_master ?? false);
                                    $canAddToPaintQueue = ! $isQueued && $isMaster && ! $hasFinish;
                                    $startEditedBy = $editTp?->dateStartUpdatedBy?->selection_name ?: $editTp?->date_start_user;
                                    $finishEditedBy = $editTp?->dateFinishUpdatedBy?->selection_name ?: $editTp?->date_finish_user;
                                    $startDateTitle = $startEditedBy ? ('Start date last edited by ' . $startEditedBy) : 'Start date';
                                    $finishDateTitle = $finishEditedBy ? ('Finish date last edited by ' . $finishEditedBy) : 'Finish date';
                                @endphp
                                <tr data-wo-id="{{ (int) $wo->id }}"
                                    data-paint-search="{{ $paintSearch }}"
                                    data-paint-has-date-start="{{ $startStr !== '' ? '1' : '0' }}"
                                    data-paint-closed="{{ $isClosed ? '1' : '0' }}"
                                    class="{{ $isQueued ? 'paint-row-queued' : 'paint-row-unqueued' }} {{ $isMaster ? 'paint-row-master' : '' }} {{ $isClosed ? 'paint-row-closed' : 'paint-row-open' }}">
                                    @if($canReorderPaint ?? false)
                                        <td class="text-center {{ $isQueued && $isMaster ? 'paint-drag-handle' : '' }}"
                                            @if($isQueued && $isMaster) title="Drag" @endif>
                                            @if($isQueued && $isMaster)
                                                <i class="bi bi-three-dots-vertical " aria-hidden="true"></i>
                                            @endif
                                        </td>
                                    @endif
                                    <td class="text-center align-middle paint-col-priority">
                                        @if($canReorderPaint ?? false)
                                            @if($isQueued && $isMaster)
                                                <input type="text"
                                                       inputmode="numeric"
                                                       autocomplete="off"
                                                       class="form-control js-paint-position-input dir-input paint-queue-position-input is-queued text-info"
                                                       data-wo-id="{{ (int) $wo->id }}"
                                                       data-in-queue="1"
                                                       data-was="{{ (int) $row->paint_queue_position }}"
                                                       value="{{ (int) $row->paint_queue_position }}"
                                                       title="Position in queue (0 = remove from queue)">
                                            @elseif($canAddToPaintQueue)
                                                <input type="text"
                                                       inputmode="numeric"
                                                       autocomplete="off"
                                                       class="form-control js-paint-position-input dir-input paint-queue-position-input is-unqueued text-info"
                                                       data-wo-id="{{ (int) $wo->id }}"
                                                       data-in-queue="0"
                                                       data-was="0"
                                                       value=""
                                                       placeholder="+"
                                                       title="Enter queue position (0 = not in queue)">
                                            @elseif(! $isQueued && $isMaster && $hasFinish)
                                                <span class="text-muted small" title="Clear finish date before returning to queue">—</span>
                                            @elseif($isQueued)
                                                <span class="text-muted"> </span>
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        @else
                                            @if($isQueued)
                                                @if($isMaster)
                                                    <span class="paint-queue-position-value text-info">{{ $row->paint_queue_position }}</span>
                                                @else
                                                    <span class="text-muted"> </span>
                                                @endif
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="text-center text-light paint-wo-label paint-col-ellipsis">
                                        <span class="text-light">w</span><span class="paint-wo-prefix">{{ $woPrefix }}</span><span class="text-light">{{ $woTail }}</span>
                                    </td>
                                    <td class="text-center small paint-col-wrap">{{ $wo->customer?->name ?? '' }}</td>
                                    <td class="text-center small paint-col-wrap">{{ $wo->unit?->manual?->plane?->type ?? '' }}</td>
                                    <td class="text-center paint-col-owner">
                                        @if($wo->user_id && $wo->user)
                                            <button type="button"
                                                    class="btn btn-link btn-sm p-0 px-1 js-paint-msg-owner paint-owner-action"
                                                    data-user-id="{{ (int) $wo->user_id }}">
                                                {{ $wo->user->selection_name }}
                                            </button>
                                        @endif
                                    </td>
                                    <td class="text-center small paint-col-wrap">
                                        <span class="paint-detail-pill">{{ $row->detail_label ?? 'List' }}</span>
                                    </td>
                                    <td class="paint-col-date-cell">
                                        @if ($editTp)
                                            <form method="POST"
                                                  action="{{ route($dateUpdateRoute, $editTp) }}"
                                                  class="js-ajax mb-0"
                                                  data-no-spinner
                                                  data-success="Saved"
                                                  autocomplete="off">
                                                @csrf
                                                @method('PATCH')
                                                <input type="hidden" name="from_paint_index" value="1">
                                                <input type="hidden" name="paint_workorder_id" value="{{ $wo->id }}">
                                                <div class="paint-date-input-wrap">
                                                    <input type="hidden"
                                                           name="date_start"
                                                           value="{{ $tpStartYmd }}"
                                                           class="js-paint-date-ymd"
                                                           data-original="{{ $tpStartYmd }}">
                                                    <input type="text"
                                                           readonly
                                                           value="{{ $tpStartDisp }}"
                                                           class="form-control form-control-sm finish-input paint-native-date paint-date-display {{ $tpStartYmd !== '' ? 'has-finish' : '' }} {{ $tpStartYmd !== '' ? '' : 'paint-date-empty' }}"
                                                           data-date-kind="date_start"
                                                           title="{{ $startDateTitle }}"
                                                           tabindex="0"
                                                           inputmode="none"
                                                           autocomplete="off">
                                                    <span class="paint-date-fake-ph" aria-hidden="true">…</span>
                                                    <input type="date"
                                                           class="js-paint-picker-aid"
                                                           value="{{ $tpStartYmd }}"
                                                           tabindex="-1"
                                                           aria-hidden="true">
                                                </div>
                                            </form>
                                        @elseif ($startStr !== '')
                                            <input type="text"
                                                   readonly
                                                   tabindex="-1"
                                                   class="form-control form-control-sm finish-input has-finish paint-date-readonly w-100"
                                                   title="{{ $startDateTitle }}"
                                                   value="{{ $startStr }}">
                                        @else
                                            <span class="text-muted small d-block py-1">—</span>
                                        @endif
                                    </td>
                                    <td class="paint-col-date-cell">
                                        @if ($editTp && ($canEditPaintFinish ?? false))
                                            <form method="POST"
                                                  action="{{ route($dateUpdateRoute, $editTp) }}"
                                                  class="js-ajax mb-0"
                                                  data-no-spinner
                                                  data-success="Saved"
                                                  autocomplete="off">
                                                @csrf
                                                @method('PATCH')
                                                <input type="hidden" name="from_paint_index" value="1">
                                                <input type="hidden" name="paint_workorder_id" value="{{ $wo->id }}">
                                                <div class="paint-date-input-wrap">
                                                    <input type="hidden"
                                                           name="date_finish"
                                                           value="{{ $tpFinishYmd }}"
                                                           class="js-paint-date-ymd"
                                                           data-original="{{ $tpFinishYmd }}">
                                                    <input type="text"
                                                           readonly
                                                           value="{{ $tpFinishDisp }}"
                                                           class="form-control form-control-sm finish-input paint-native-date paint-date-display {{ $tpFinishYmd !== '' ? 'has-finish' : '' }} {{ $tpFinishYmd !== '' ? '' : 'paint-date-empty' }}"
                                                           data-date-kind="date_finish"
                                                           title="{{ $finishDateTitle }}"
                                                           tabindex="0"
                                                           inputmode="none"
                                                           autocomplete="off">
                                                    <span class="paint-date-fake-ph" aria-hidden="true">…</span>
                                                    <input type="date"
                                                           class="js-paint-picker-aid"
                                                           value="{{ $tpFinishYmd }}"
                                                           tabindex="-1"
                                                           aria-hidden="true">
                                                </div>
                                            </form>
                                        @elseif ($editTp)
                                            <input type="hidden" name="date_finish" class="js-paint-date-ymd" value="{{ $tpFinishYmd }}">
                                            <input type="text" readonly tabindex="-1" aria-readonly="true"
                                                   class="form-control form-control-sm finish-input paint-date-readonly w-100 {{ $tpFinishYmd !== '' ? 'has-finish' : '' }}"
                                                   title="Only Admin or technicians from Never stop`s team can edit the finish date."
                                                   value="{{ $tpFinishDisp }}" placeholder="—">
                                        @elseif ($finishStr !== '')
                                            <input type="text"
                                                   readonly
                                                   tabindex="-1"
                                                   class="form-control form-control-sm finish-input has-finish paint-date-readonly w-100"
                                                   title="{{ $finishDateTitle }}"
                                                   value="{{ $finishStr }}">
                                        @else
                                            <span class="text-muted small d-block py-1">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="{{ ($canReorderPaint ?? false) ? 10 : 9 }}" class="text-center text-muted py-4">No workorders (approved, open, not draft).</td>
                                </tr>
                            @endforelse
                            </tbody>
                        </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @include('admin.paint.partials.lost-parts', ['lostParts' => $lostParts ?? collect()])
    @include('admin.paint.partials.documents')
@endsection

@section('scripts')
    @include('admin.paint.partials.scripts')
    <script src="{{ asset('js/paint-documents.js') }}?v={{ filemtime(public_path('js/paint-documents.js')) }}"></script>
@endsection
