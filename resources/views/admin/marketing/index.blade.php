@extends('admin.master')

@section('style')
    <style>
        .marketing-page {
            --marketing-control-sm-height: 31px;
            --marketing-control-sm-inner-height: 29px;
            flex: 1 1 auto;
            min-height: 0;
            position: relative;
            isolation: isolate;
            display: grid;
            grid-template-columns: minmax(0, 1fr);
            grid-template-rows: auto minmax(0, 1fr);
            overflow: hidden;
            background: #eef1f4;
        }

        html[data-bs-theme="dark"] .marketing-page {
            background: var(--avia-bg);
        }

        .marketing-toolbar {
            grid-area: 1 / 1;
            display: grid;
            grid-template-columns: auto minmax(0, 1fr);
            align-items: center;
            gap: 10px;
            padding: 12px 14px;
            border-bottom: 1px solid rgba(52, 58, 64, .14);
            background: #fff;
        }

        html[data-bs-theme="dark"] .marketing-toolbar,
        html[data-bs-theme="dark"] .marketing-table-panel,
        html[data-bs-theme="dark"] .marketing-detail {
            background: var(--avia-surface);
            border-color: var(--avia-border);
        }

        .marketing-title {
            margin: 0;
            color: #1f252b;
            font-size: 1.18rem;
            font-weight: 800;
            letter-spacing: 0;
        }

        html[data-bs-theme="dark"] .marketing-title {
            color: #f4f6f8;
        }

        html[data-bs-theme="dark"] .marketing-muted {
            color: #aeb6bd;
        }

        .marketing-company-filters {
            --marketing-filter-control-height: var(--marketing-control-sm-height);
            --marketing-filter-control-inner-height: var(--marketing-control-sm-inner-height);
            display: flex;
            flex-wrap: wrap;
            align-items: end;
            gap: 10px;
        }

        .marketing-filter {
            position: relative;
            flex: 1 1 120px;
            min-width: 120px;
            max-width: 150px;
        }

        .marketing-filter--search {
            flex: 0 1 210px;
            min-width: 175px;
            max-width: 210px;
        }

        .marketing-filter label {
            margin-bottom: 3px;
            color: #66707a;
            font-size: .72rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0;
        }

        html[data-bs-theme="dark"] .marketing-filter label {
            color: #b9c1c8;
        }

        .marketing-filter.is-active label {
            color: var(--bs-info);
        }

        .marketing-company-filters .form-control-sm,
        .marketing-company-filters .form-select-sm,
        .marketing-company-filters .select2-container--default .select2-selection--single {
            height: var(--marketing-filter-control-height) !important;
            min-height: var(--marketing-filter-control-height) !important;
            max-height: var(--marketing-filter-control-height) !important;
            box-sizing: border-box;
        }

        .marketing-filter.is-active .form-control,
        .marketing-filter.is-active .form-select,
        .marketing-filter.is-active .select2-container--default .select2-selection--single {
            border-color: var(--bs-info);
            box-shadow: 0 0 0 .12rem rgba(var(--bs-info-rgb), .18);
        }

        html[data-bs-theme="dark"] .marketing-filter.is-active label {
            color: var(--avia-info);
        }

        html[data-bs-theme="dark"] .marketing-filter.is-active .form-control,
        html[data-bs-theme="dark"] .marketing-filter.is-active .form-select,
        html[data-bs-theme="dark"] .marketing-filter.is-active .select2-container--default .select2-selection--single {
            border-color: var(--avia-info);
            box-shadow: 0 0 0 .12rem rgba(var(--bs-info-rgb), .18);
        }

        .marketing-filter .select2-container {
            display: block;
            width: 100% !important;
            margin: 0;
            vertical-align: bottom;
        }

        .marketing-filter .select2-container--default .select2-selection--single {
            height: var(--marketing-filter-control-height) !important;
            min-height: var(--marketing-filter-control-height) !important;
            max-height: var(--marketing-filter-control-height) !important;
            box-sizing: border-box !important;
            padding: 0 !important;
            border: 1px solid var(--bs-border-color);
            border-radius: var(--bs-border-radius-sm);
            background: var(--bs-body-bg);
        }

        html[data-bs-theme="dark"] .marketing-company-filters .marketing-filter .select2-container--default .select2-selection--single {
            height: var(--marketing-filter-control-height) !important;
            min-height: var(--marketing-filter-control-height) !important;
            max-height: var(--marketing-filter-control-height) !important;
            padding: 0 !important;
            border-radius: var(--bs-border-radius-sm) !important;
        }

        .marketing-filter .select2-container--default .select2-selection--single .select2-selection__rendered {
            height: var(--marketing-filter-control-inner-height) !important;
            min-height: var(--marketing-filter-control-inner-height) !important;
            padding-left: .5rem !important;
            padding-right: 2rem !important;
            color: var(--bs-body-color);
            font-size: .875rem;
            line-height: var(--marketing-filter-control-inner-height) !important;
        }

        html[data-bs-theme="dark"] .marketing-company-filters .marketing-filter .select2-container--default .select2-selection--single .select2-selection__rendered {
            height: var(--marketing-filter-control-inner-height) !important;
            min-height: var(--marketing-filter-control-inner-height) !important;
            padding-left: .5rem !important;
            padding-right: 2rem !important;
            line-height: var(--marketing-filter-control-inner-height) !important;
        }

        .marketing-filter .select2-container--default .select2-selection--single .select2-selection__arrow {
            height: var(--marketing-filter-control-inner-height) !important;
            right: 4px;
        }

        html[data-bs-theme="dark"] .marketing-company-filters .marketing-filter .select2-container--default .select2-selection--single .select2-selection__arrow {
            height: var(--marketing-filter-control-inner-height) !important;
        }

        .marketing-filter.has-clear .form-select {
            padding-right: 2rem;
            background-image: none;
        }

        .marketing-filter.has-clear .select2-container--default .select2-selection--single .select2-selection__arrow,
        .marketing-filter.has-clear .select2-container--default .select2-selection--single .select2-selection__clear {
            display: none;
        }

        .marketing-filter-clear {
            position: absolute;
            right: 6px;
            bottom: 4px;
            z-index: 4;
            display: none;
            align-items: center;
            justify-content: center;
            width: 23px;
            height: 23px;
            padding: 0;
            border: 0;
            border-radius: 50%;
            background: transparent;
            color: var(--bs-info);
            line-height: 1;
        }

        .marketing-filter.has-clear .marketing-filter-clear {
            display: inline-flex;
        }

        .marketing-filter-clear:hover,
        .marketing-filter-clear:focus-visible {
            color: #fff;
            background: var(--bs-info);
            outline: 0;
        }

        .marketing-shell {
            grid-area: 2 / 1;
            min-width: 0;
            min-height: 0;
            display: flex;
            padding: 12px;
            overflow: hidden;
        }

        .marketing-shell[hidden] {
            display: none;
        }

        .marketing-page:not(.is-layout-ready) :is(.marketing-shell, .sales-notice, .marketing-company-info-viewport, .marketing-customer-controls, .marketing-toolbar-actions) {
            visibility: hidden;
        }

        .marketing-table-panel,
        .marketing-detail {
            min-width: 0;
            min-height: 0;
            display: flex;
            flex-direction: column;
            border: 1px solid rgba(52, 58, 64, .14);
            border-radius: 8px;
            background: #fff;
            overflow: hidden;
        }

        .marketing-table-head {
            flex: 0 0 auto;
            display: flex;
            flex-direction: column;
            gap: 10px;
            padding: 10px 12px;
            border-bottom: 1px solid rgba(52, 58, 64, .12);
        }

        .marketing-table-title-row {
            flex: 0 0 auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
            white-space: nowrap;
        }

        html[data-bs-theme="dark"] .marketing-table-head,
        html[data-bs-theme="dark"] .marketing-detail-tabs {
            border-color: rgba(255, 255, 255, .10);
        }

        .marketing-table-scroll {
            flex: 1 1 auto;
            min-height: 0;
            overflow: auto;
        }

        .marketing-table {
            min-width: 1230px;
            margin: 0;
        }

        .marketing-table th {
            position: sticky;
            top: 0;
            z-index: 2;
            height: 38px;
            border-bottom: 1px solid rgba(52, 58, 64, .14);
            background: #f8f9fa;
            color: #4a535c;
            font-size: .74rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0;
            white-space: nowrap;
        }

        html[data-bs-theme="dark"] .marketing-table th {
            background: #242728;
            color: #c7cdd3;
            border-color: rgba(255, 255, 255, .12);
        }

        .marketing-table td {
            max-width: 240px;
            height: 48px;
            color: #27313a;
            font-size: .86rem;
            vertical-align: middle;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .marketing-table th:first-child,
        .marketing-table td:first-child {
            padding-left: 12px;
        }

        html[data-bs-theme="dark"] .marketing-table td {
            color: #d8dee3;
        }

        .marketing-table tbody tr {
            cursor: pointer;
        }

        .marketing-table tbody tr.is-active td {
            background: rgba(13, 110, 253, .10) !important;
        }

        html[data-bs-theme="dark"] .marketing-table tbody tr.is-active td {
            background: rgba(var(--bs-primary-rgb), .24) !important;
        }

        .marketing-name {
            display: block;
            max-width: 100%;
            padding: 0;
            border: 0;
            background: transparent;
            color: #0b5ed7;
            font-weight: 700;
            text-align: left;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        html[data-bs-theme="dark"] .marketing-name {
            color: #7ad7ea;
        }

        .marketing-chip-list {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            max-width: 100%;
            overflow: hidden;
        }

        .marketing-chip {
            display: inline-flex;
            align-items: center;
            min-width: 0;
            max-width: 94px;
            height: 22px;
            padding: 0 7px;
            border: 1px solid rgba(13, 110, 253, .22);
            border-radius: 999px;
            color: #0b5ed7;
            background: rgba(13, 110, 253, .07);
            font-size: .74rem;
            line-height: 1;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        html[data-bs-theme="dark"] .marketing-chip {
            color: var(--avia-info);
            background: rgba(var(--bs-info-rgb), .12);
            border-color: rgba(var(--bs-info-rgb), .32);
        }

        .marketing-badge {
            display: inline-flex;
            align-items: center;
            min-height: 24px;
            padding: 3px 8px;
            border-radius: 999px;
            font-size: .74rem;
            font-weight: 800;
            border: 1px solid transparent;
        }

        .marketing-badge--existing { background: rgba(25, 135, 84, .13); color: #198754; font-weight: 400; }
        .marketing-badge--potential { background: rgba(13, 110, 253, .13); color: #0d6efd; }
        .marketing-badge--inactive { background: rgba(108, 117, 125, .16); color: #6c757d; }
        .marketing-badge--due { background: rgba(220, 53, 69, .14); color: #dc3545; }
        .marketing-badge--upcoming { background: rgba(255, 193, 7, .18); color: #8a6500; }
        .marketing-badge--none { background: rgba(108, 117, 125, .14); color: #6c757d; }

        html[data-bs-theme="dark"] .marketing-badge--existing {
            color: #71e7b8;
            background: rgba(var(--bs-success-rgb), .15);
            border-color: rgba(var(--bs-success-rgb), .32);
        }

        .marketing-detail {
            flex: 1 1 0;
        }

        .marketing-detail[hidden] {
            display: none;
        }

        .marketing-customer-controls {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
            padding: 10px 14px 0;
        }

        .marketing-toolbar-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px 24px;
            white-space: nowrap;
        }

        .marketing-section-tabs {
            display: flex;
            gap: 2px;
            border-bottom: 1px solid var(--bs-border-color);
        }

        .marketing-section-tabs .marketing-tab {
            height: var(--marketing-control-sm-height);
            padding-inline: 8px;
            font-size: .9375rem;
            font-weight: 600;
            text-decoration: none;
        }

        .marketing-section-tabs .marketing-tab.is-active::before,
        .marketing-section-tabs .marketing-tab.is-active::after {
            width: 5px;
        }

        .marketing-section-tabs .marketing-tab.is-active::before {
            left: -5px;
        }

        .marketing-section-tabs .marketing-tab.is-active::after {
            right: -5px;
        }

        .marketing-estimate-settings-button {
            min-width: var(--marketing-control-sm-height);
            color: var(--bs-info-text-emphasis);
        }

        #marketingEstimateEmailSettingsModal {
            --bs-modal-width: min(1120px, calc(100vw - 2 * var(--bs-modal-margin)));
        }

        #marketingEstimateEmailSettingsModal.fade .modal-dialog {
            transform: none;
            transition: none;
        }

        #marketingEstimateEmailSettingsModal .modal-content {
            height: 43rem;
            transform-origin: top left;
        }

        #marketingEstimateEmailSettingsModal .modal-body {
            min-height: 0;
            scrollbar-gutter: stable;
        }

        #marketingEstimateEmailSettingsModal.is-opening .modal-content {
            opacity: 0;
        }

        .marketing-estimate-settings-grid {
            display: grid;
            grid-template-columns: minmax(0, .85fr) minmax(0, 1fr) minmax(0, 1.65fr);
            min-width: 0;
            gap: 16px;
        }

        .marketing-estimate-settings-grid > section {
            min-width: 0;
        }

        .marketing-estimate-settings-grid > section + section {
            border-inline-start: 1px solid var(--bs-border-color);
            padding-inline-start: 16px;
        }

        .marketing-estimate-event {
            color: var(--bs-body-color);
            background: transparent;
            border: 1px solid var(--bs-border-color);
        }

        .marketing-estimate-event:hover,
        .marketing-estimate-event[aria-pressed="true"] {
            color: var(--bs-info-text-emphasis);
            background: var(--bs-info-bg-subtle);
            border: 1px solid var(--bs-info-border-subtle);
        }

        .marketing-estimate-email-preview {
            background: #fff;
            color: #212529;
            font: 14px/1.45 Arial, sans-serif;
            overflow-wrap: anywhere;
        }

        .marketing-estimate-email-preview a {
            color: #0a58ca;
        }

        .marketing-estimate-email-preview :is(th, td) {
            padding: 6px;
        }

        @media (max-width: 767.98px) {
            .marketing-estimate-settings-grid {
                grid-template-columns: minmax(0, 1fr);
            }

            .marketing-estimate-settings-grid > section + section {
                border-inline-start: 0;
                border-block-start: 1px solid var(--bs-border-color);
                padding-inline-start: 0;
                padding-block-start: 16px;
            }
        }

        .marketing-customer-picker {
            flex: 0 1 25rem;
            min-width: 0;
        }

        .marketing-customer-picker .select2-selection--single {
            height: var(--marketing-control-sm-height);
        }

        .marketing-customer-picker .select2-selection--single .select2-selection__rendered {
            color: var(--bs-info-text-emphasis);
            font-weight: 700;
            line-height: var(--marketing-control-sm-inner-height);
        }

        .marketing-customer-picker .select2-selection--single .select2-selection__arrow {
            height: var(--marketing-control-sm-inner-height);
        }

        .marketing-detail-tabs {
            position: relative;
            flex: 0 0 auto;
            display: flex;
            gap: 2px;
            padding: 8px 14px 0;
            overflow-x: auto;
        }

        .marketing-detail-tabs[hidden] {
            display: none;
        }

        .marketing-detail-tabs::after {
            content: "";
            position: absolute;
            left: 14px;
            right: 14px;
            bottom: 0;
            z-index: 0;
            height: 1px;
            background: rgba(52, 58, 64, .14);
            pointer-events: none;
        }

        html[data-bs-theme="dark"] .marketing-detail-tabs::after {
            background: rgba(255, 255, 255, .14);
        }

        .marketing-tab {
            position: relative;
            z-index: 1;
            flex: 0 0 auto;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            height: 34px;
            margin-bottom: -1px;
            padding: 0 11px;
            border: 2px solid transparent;
            border-bottom: 0;
            border-radius: 7px 7px 0 0;
            background: transparent;
            color: #4d5963;
            font-size: .82rem;
            font-weight: 800;
        }

        .marketing-tab.is-active {
            z-index: 3;
            border-color: var(--bs-info);
            border-bottom: 0;
            color: #0d6efd;
            background: #fff;
        }

        .marketing-tab.is-active::before,
        .marketing-tab.is-active::after {
            content: "";
            position: absolute;
            bottom: 0;
            z-index: 4;
            width: 12px;
            height: 2px;
            background: var(--bs-info);
            pointer-events: none;
        }

        .marketing-tab.is-active::before {
            left: -12px;
        }

        .marketing-tab.is-active::after {
            right: -12px;
        }

        html[data-bs-theme="dark"] .marketing-tab {
            color: #c5ccd2;
        }

        html[data-bs-theme="dark"] .marketing-tab.is-active {
            color: var(--avia-info);
            border-color: var(--avia-info);
            border-bottom: 0;
            background: var(--avia-surface);
        }

        html[data-bs-theme="dark"] .marketing-tab.is-active::before,
        html[data-bs-theme="dark"] .marketing-tab.is-active::after {
            background: var(--avia-info);
        }

        .marketing-detail-body {
            flex: 1 1 auto;
            min-height: 0;
            overflow: auto;
            padding: 12px;
        }

        .marketing-pane {
            display: none;
        }

        .marketing-pane.is-active {
            display: block;
        }

        .marketing-detail-body.is-workorders {
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .marketing-pane.marketing-workorders-tab.is-active {
            display: flex;
            flex-direction: column;
            flex: 1 1 0;
            min-height: 0;
            min-width: 0;
        }

        .marketing-company-info-viewport {
            position: absolute;
            grid-area: 2 / 1;
            inset: 0;
            z-index: 20;
            padding: 8px;
            overflow: hidden;
            overflow: clip;
            cursor: pointer;
            background-color: rgba(0, 0, 0, .16);
        }

        .marketing-table-panel {
            height: 100%;
            cursor: auto;
        }

        .marketing-section {
            margin-bottom: 14px;
        }

        .marketing-section-title {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin: 0 0 8px;
            color: #27313a;
            font-size: .86rem;
            font-weight: 900;
            letter-spacing: 0;
        }

        html[data-bs-theme="dark"] .marketing-section-title {
            color: #eef2f5;
        }

        .marketing-form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 9px;
        }

        .marketing-form-grid .span-2 {
            grid-column: 1 / -1;
        }

        .marketing-field label {
            display: block;
            margin-bottom: 3px;
            color: #68717a;
            font-size: .72rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0;
        }

        html[data-bs-theme="dark"] .marketing-field label {
            color: #b9c1c8;
        }

        .marketing-field .form-control-sm:not(textarea),
        .marketing-field .form-select-sm,
        .marketing-field .select2-container--default .select2-selection--single {
            height: var(--marketing-control-sm-height) !important;
            min-height: var(--marketing-control-sm-height) !important;
            max-height: var(--marketing-control-sm-height) !important;
            box-sizing: border-box;
        }

        .marketing-field textarea.form-control-sm {
            min-height: var(--marketing-control-sm-height);
            max-height: none;
            overflow: auto;
            resize: vertical;
            line-height: 1.35;
        }

        .marketing-field textarea[name="company_notes"] {
            min-height: var(--marketing-control-sm-height);
        }

        .marketing-address-line {
            grid-column: 1 / -1;
            display: grid;
            grid-template-columns: 10% minmax(0, 1fr);
            gap: 9px;
            align-items: start;
            min-width: 0;
        }

        .marketing-post-code-field .form-control-sm {
            padding-right: .35rem;
            padding-left: .35rem;
            font-size: .8rem;
        }

        .marketing-page input::placeholder,
        .marketing-page textarea::placeholder,
        .marketing-page .form-control::placeholder,
        .marketing-page .form-control-sm::placeholder {
            color: rgba(108, 117, 125, .52);
            opacity: 1;
        }

        html[data-bs-theme="dark"] .marketing-page input::placeholder,
        html[data-bs-theme="dark"] .marketing-page textarea::placeholder,
        html[data-bs-theme="dark"] .marketing-page .form-control::placeholder,
        html[data-bs-theme="dark"] .marketing-page .form-control-sm::placeholder {
            color: rgba(222, 226, 230, .38);
            opacity: 1;
        }

        .marketing-page .select2-container--default .select2-selection--single .select2-selection__placeholder {
            color: rgba(108, 117, 125, .58);
        }

        html[data-bs-theme="dark"] .marketing-page .select2-container--default .select2-selection--single .select2-selection__placeholder {
            color: rgba(222, 226, 230, .42);
        }

        #marketingWorkorderSalesModal > .flatpickr-calendar {
            /* Flatpickr's opening animation overrides the transform used by Popper. */
            animation: none;
        }

        #marketingWorkorderSalesModal > .flatpickr-calendar:not([data-popper-placement]) {
            visibility: hidden;
        }

        #marketingWorkorderSalesModal [data-marketing-edit-drag-handle] {
            cursor: grab;
            user-select: none;
        }

        #marketingWorkorderSalesModal [data-marketing-edit-drag-handle].is-dragging {
            cursor: grabbing;
        }

        #marketingWorkorderSalesModal .btn-close {
            cursor: pointer;
        }

        #marketingWorkorderSalesModal [data-marketing-sales-field] {
            cursor: text;
            overflow: hidden;
            white-space: pre;
        }

        #marketingWorkorderSalesModal [data-marketing-sales-field]:empty::before {
            color: var(--bs-secondary-color);
            content: attr(aria-placeholder);
            pointer-events: none;
        }

        .marketing-field .marketing-country-select + .select2,
        .marketing-field .marketing-aircraft-select + .select2 {
            width: 100% !important;
        }

        .marketing-field .marketing-country-select + .select2 .select2-selection--single {
            height: var(--marketing-control-sm-height) !important;
            min-height: var(--marketing-control-sm-height) !important;
            max-height: var(--marketing-control-sm-height) !important;
            padding: 0 !important;
            border-radius: 6px !important;
        }

        .marketing-field .marketing-country-select + .select2 .select2-selection__rendered {
            height: var(--marketing-control-sm-inner-height) !important;
            min-height: var(--marketing-control-sm-inner-height) !important;
            padding-left: .75rem !important;
            padding-right: 2rem !important;
            line-height: var(--marketing-control-sm-inner-height) !important;
        }

        html[data-bs-theme="dark"] .marketing-page .marketing-field .marketing-country-select + .select2 .select2-selection--single .select2-selection__rendered {
            padding-left: .75rem !important;
        }

        .marketing-field .marketing-country-select + .select2 .select2-selection__arrow {
            height: var(--marketing-control-sm-inner-height) !important;
        }

        .marketing-field .marketing-aircraft-select + .select2 .select2-selection--multiple {
            min-height: 31px;
            max-height: 86px;
            overflow-y: auto;
            border-radius: 6px;
        }

        .marketing-field .marketing-aircraft-select + .select2 .select2-selection__rendered {
            padding: 2px 6px;
        }

        .marketing-address-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 8px;
        }

        .marketing-address-item {
            min-width: 0;
            padding: 9px;
            border: 1px solid rgba(52, 58, 64, .14);
            border-radius: 6px;
            background: rgba(248, 249, 250, .78);
        }

        html[data-bs-theme="dark"] .marketing-address-item {
            background: rgba(255, 255, 255, .04);
            border-color: rgba(255, 255, 255, .12);
        }

        .marketing-address-label {
            margin-bottom: 4px;
            color: #68717a;
            font-size: .7rem;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: 0;
        }

        .marketing-address-text {
            color: #27313a;
            font-size: .8rem;
            line-height: 1.32;
            white-space: pre-line;
            overflow-wrap: anywhere;
        }

        html[data-bs-theme="dark"] .marketing-address-text {
            color: #e7ecef;
        }

        .marketing-address-category-switcher {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
        }

        .marketing-address-category-button {
            flex: 0 0 auto;
            font-weight: 800;
        }

        .marketing-address-category-button.is-active {
            color: #fff;
            background: var(--bs-info);
            border-color: var(--bs-info);
        }

        .marketing-overview-footer {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            gap: 12px;
            align-items: end;
            margin-top: 10px;
        }

        .marketing-overview-footer .marketing-section {
            min-width: 0;
            margin-bottom: 0;
        }

        .marketing-overview-footer .marketing-actions {
            align-self: end;
            margin-top: 0;
        }

        .marketing-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 8px;
            margin-top: 10px;
        }

        .marketing-save-button {
            transition: background-color .15s ease, border-color .15s ease, color .15s ease, box-shadow .15s ease;
        }

        .marketing-save-button.is-dirty {
            color: #1f252b !important;
            background: #ffc107 !important;
            border-color: #ffc107 !important;
            box-shadow: 0 0 0 .12rem rgba(255, 193, 7, .25);
        }

        .marketing-save-button.is-saving {
            pointer-events: none;
            opacity: .82;
        }

        .marketing-save-button [data-save-icon] {
            width: 1em;
            height: 1em;
        }

        .marketing-empty {
            padding: 28px 16px;
            color: #68717a;
            text-align: center;
        }

        html[data-bs-theme="dark"] .marketing-empty {
            color: var(--avia-text-muted);
        }

        .marketing-note {
            padding: 10px 0;
            border-bottom: 1px solid rgba(52, 58, 64, .12);
        }

        html[data-bs-theme="dark"] .marketing-note {
            border-color: rgba(255, 255, 255, .10);
        }

        .marketing-note:last-child {
            border-bottom: 0;
        }

        .marketing-note-meta {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 5px;
            color: #68717a;
            font-size: .76rem;
            font-weight: 700;
        }

        .marketing-note-text {
            color: #27313a;
            font-size: .86rem;
            line-height: 1.35;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }

        .marketing-note-subject {
            margin-bottom: 4px;
            color: #27313a;
            font-size: .88rem;
            font-weight: 800;
            line-height: 1.25;
            overflow-wrap: anywhere;
        }

        html[data-bs-theme="dark"] .marketing-note-text {
            color: #e7ecef;
        }

        html[data-bs-theme="dark"] .marketing-note-subject {
            color: #f5f8fa;
        }

        .marketing-contacts-wrap {
            max-width: 100%;
            overflow-x: auto;
        }

        .marketing-contacts-table {
            min-width: 1050px;
            margin: 0;
            table-layout: fixed;
        }

        .marketing-contacts-table th {
            font-size: .72rem;
            white-space: nowrap;
        }

        .marketing-contacts-table td {
            height: 39px;
            padding: 4px 5px;
            vertical-align: middle;
        }

        .marketing-contacts-table .marketing-contact-col-first,
        .marketing-contacts-table .marketing-contact-col-last,
        .marketing-contacts-table .marketing-contact-col-position {
            width: 11%;
        }

        .marketing-contacts-table .marketing-contact-col-email,
        .marketing-contacts-table .marketing-contact-col-email2 {
            width: 15%;
        }

        .marketing-contacts-table .marketing-contact-col-phone,
        .marketing-contacts-table .marketing-contact-col-cell {
            width: 11%;
        }

        .marketing-contacts-table .marketing-contact-col-type {
            width: 16%;
        }

        .marketing-contacts-table .marketing-contact-col-primary {
            width: 58px;
        }

        .marketing-contacts-table .marketing-contact-col-actions {
            width: 112px;
        }

        .marketing-contact-sort-button {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 0;
            border: 0;
            background: transparent;
            color: inherit;
            font: inherit;
            font-weight: inherit;
        }

        .marketing-contact-cell-control.form-control-sm,
        .marketing-contact-cell-control.form-select-sm {
            height: 27px;
            min-height: 27px;
            padding-top: 2px;
            padding-bottom: 2px;
            font-size: .78rem;
        }

        .marketing-contact-row:not(.is-editing) .marketing-contact-cell-control {
            border-color: transparent;
            background-color: transparent;
            box-shadow: none;
            color: inherit;
            cursor: default;
        }

        .marketing-contact-row:not(.is-editing) select.marketing-contact-cell-control {
            appearance: none;
            padding-right: .25rem;
            background-image: none;
            opacity: 1;
        }

        .marketing-contact-row.is-new > td {
            background: rgba(13, 202, 240, .06) !important;
        }

        .marketing-contact-actions {
            display: inline-flex;
            align-items: center;
            justify-content: flex-end;
            gap: 4px;
            width: 100%;
        }

        .marketing-contact-copy-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            flex-wrap: wrap;
            gap: 6px;
        }

        .marketing-contact-row:not(.is-editing) .marketing-contact-save,
        .marketing-contact-row:not(.is-editing) .marketing-contact-cancel,
        .marketing-contact-row:not(.is-editing) .js-contact-delete,
        .marketing-contact-row.is-editing .marketing-contact-edit,
        .marketing-contact-row.is-new .marketing-contact-edit,
        .marketing-contact-row.is-new .js-contact-delete {
            display: none;
        }

        #aiAssistantWidget,
        .ai-widget {
            display: none !important;
        }

        .marketing-workorders-view {
            --marketing-column-settings-offset: var(--marketing-control-sm-height);
            padding: 12px;
        }

        .marketing-workorders-section {
            display: flex;
            flex-direction: column;
            min-height: 0;
            min-width: 0;
            flex: 1 1 0;
            margin-bottom: 0;
        }

        .marketing-workorders-wrap.dir-table-wrap {
            flex: 1 1 0;
            min-height: 0;
            overflow: auto;
            scrollbar-gutter: stable;
            position: relative;
        }

        .marketing-workorders-empty-cell {
            height: 116px;
            padding: 0 !important;
            text-align: left !important;
        }

        .marketing-workorders-empty-content {
            position: sticky;
            left: 14px;
            display: inline-flex;
            align-items: center;
            max-width: calc(100vw - 48px);
            min-height: 104px;
            padding: 12px 18px;
            white-space: normal;
            line-height: 1.45;
        }

        .marketing-workorders-table {
            --marketing-approval-color: #347352;
            --marketing-estimate-overdue-color: #a01927;
            table-layout: fixed;
            margin: 0;
        }

        html[data-bs-theme="dark"] .marketing-workorders-table {
            --marketing-approval-color: #a7ceb7;
            --marketing-estimate-overdue-color: #ff9ca4;
        }

        .marketing-workorders-table th {
            font-size: .72rem;
            text-transform: uppercase;
            letter-spacing: 0;
            white-space: nowrap;
        }

        .marketing-workorders-table.dir-table thead {
            position: sticky !important;
            top: 0;
            z-index: 13;
            box-shadow: 0 3px 7px rgba(0, 0, 0, .20);
        }

        .marketing-workorders-table.dir-table thead th {
            position: static;
            box-shadow: none;
        }

        .marketing-workorders-table :is(th, td)[hidden] {
            display: none !important;
        }

        .marketing-workorders-table.dir-table thead th:first-child,
        .marketing-workorders-table.dir-table tbody > tr[data-workorder-id] > td:first-child {
            position: sticky;
            left: 0;
            z-index: 1;
        }

        .marketing-workorders-table.dir-table tbody > tr[data-workorder-id]:not(.marketing-workorder-complete) > td:first-child {
            background-image:
                linear-gradient(var(--marketing-wo-number-tint, transparent), var(--marketing-wo-number-tint, transparent)),
                linear-gradient(var(--dir-table-bg), var(--dir-table-bg)) !important;
        }

        .marketing-workorders-table.dir-table tbody > tr:hover > td:first-child {
            --marketing-wo-number-tint: var(--dir-row-hover);
        }

        .marketing-workorders-table.dir-table tbody > tr:focus-within > td:first-child {
            --marketing-wo-number-tint: var(--dir-row-active);
        }

        .marketing-workorder-choice-trigger {
            font: inherit;
            color: inherit;
            white-space: nowrap;
        }

        .marketing-workorder-choice-trigger.is-active,
        .marketing-workorder-choice-trigger:hover {
            color: var(--bs-info);
        }

        .marketing-workorder-choice-menu {
            position: fixed;
            z-index: 5001;
            max-width: min(24rem, calc(100vw - 16px));
            overflow: auto;
        }

        .marketing-workorder-choice-menu label {
            cursor: pointer;
            white-space: normal;
        }

        .marketing-workorders-table td {
            font-size: .82rem;
            vertical-align: middle;
            white-space: nowrap;
        }

        .marketing-estimate-overdue {
            color: var(--marketing-estimate-overdue-color);
        }

        .marketing-workorder-stage {
            color: var(--work-stage-display-color, inherit);
        }

        td[data-workorder-stage-history] {
            cursor: pointer;
        }

        .marketing-workorders-table thead th.marketing-approval-heading {
            --dir-muted: var(--marketing-approval-color);
        }

        .marketing-workorders-table thead th.marketing-stage-heading {
            --dir-muted: var(--bs-info-text-emphasis);
            background: color-mix(in srgb, var(--bs-info) 15%, var(--dir-thead-bg)) !important;
        }

        .marketing-workorder-customer-filter {
            position: relative;
        }

        #marketingWorkordersCustomerFilter,
        .marketing-workorder-choice-select {
            min-width: 0;
            font-size: .72rem;
            border-radius: 4px;
            text-overflow: ellipsis;
        }

        .marketing-workorder-choice-select {
            overflow: hidden;
            white-space: nowrap;
        }

        .marketing-workorders-filter-row button.marketing-workorder-choice-select:is(.is-active, [aria-expanded="true"]) {
            border-color: var(--bs-info);
            color: var(--bs-info);
        }

        .marketing-workorders-filter-row th.is-active #marketingWorkordersCustomerFilter {
            border-color: var(--bs-info);
            color: var(--bs-info);
            background-position: right 2rem center;
            padding-right: 3.25rem;
        }

        .marketing-workorders-table .marketing-wo-number {
            color: var(--avia-info, var(--bs-info));
            font-size: 1rem;
            font-weight: 400;
            text-decoration: none;
        }

        .marketing-wo-number-prefix {
            display: inline-block;
            width: 1.25em;
            font-size: .7em;
        }

        .marketing-workorders-table .marketing-workorder-complete .marketing-wo-number {
            color: inherit;
        }

        .marketing-approval-button {
            display: block;
            width: 100%;
            padding: 0;
            border: 0;
            background: transparent;
            color: var(--marketing-approval-color);
            font: inherit;
            font-weight: 400;
            text-align: left;
            text-decoration: none;
        }

        .marketing-approval-editor {
            --marketing-approval-surface: #e9ecef;
            --marketing-calendar-surface: #f4f5f6;
            position: fixed;
            z-index: 5002;
            width: min(21rem, calc(100vw - 16px));
            max-height: calc(100dvh - 16px);
            overflow: auto;
            overscroll-behavior: contain;
            padding: 10px;
            border: 1px solid var(--bs-border-color);
            border-radius: .5rem;
            background: var(--marketing-approval-surface);
            color: var(--bs-body-color);
            box-shadow: var(--bs-box-shadow);
        }

        html[data-bs-theme="dark"] .marketing-approval-editor {
            --marketing-approval-surface: #393d42;
            --marketing-calendar-surface: #e1e4e8;
        }

        .marketing-approval-editor .flatpickr-calendar.inline {
            top: 0;
            background: var(--marketing-calendar-surface);
            color-scheme: light;
            box-shadow: none;
        }

        .marketing-approval-editor :is(.flatpickr-calendar, .flatpickr-rContainer, .flatpickr-days, .dayContainer) {
            width: 100%;
            min-width: 0;
            max-width: none;
        }

        .marketing-approval-editor .dayContainer {
            display: grid;
            grid-template-columns: repeat(7, minmax(0, 1fr));
            justify-items: center;
        }

        .marketing-approval-editor .flatpickr-day {
            width: 100%;
        }

        .marketing-workorders-table tbody tr[data-workorder-id] {
            cursor: pointer;
        }

        .marketing-workorders-table.dir-table tbody > tr.marketing-workorder-complete > td,
        .marketing-workorders-table.dir-table.table-hover tbody > tr.marketing-workorder-complete:hover > td {
            background: var(--dir-table-bg) !important;
            color: #6c757d !important;
        }

        html[data-bs-theme="dark"] .marketing-workorders-table.dir-table tbody > tr.marketing-workorder-complete > td,
        html[data-bs-theme="dark"] .marketing-workorders-table.dir-table.table-hover tbody > tr.marketing-workorder-complete:hover > td {
            background: var(--dir-table-bg) !important;
            color: #aeb6bd !important;
        }

        .marketing-workorders-toolbar {
            flex: 0 0 auto;
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(0, calc(min(40%, 440px) + var(--marketing-column-settings-offset, 0px)));
            align-items: center;
            gap: 10px;
            margin-bottom: 8px;
        }

        .marketing-workorders-toolbar-label {
            display: flex;
            align-items: center;
            min-width: 0;
            gap: 8px;
        }

        .marketing-workorders-heading {
            display: flex;
            align-items: center;
            min-height: 24px;
            gap: 4px;
            flex: 0 0 auto;
        }

        .marketing-workorders-reset-filters {
            width: 24px;
            height: 24px;
            padding: 0;
            line-height: 1;
        }

        .marketing-workorders-filter-summary {
            min-width: 0;
            height: 1.35em;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            line-height: 1.35;
        }

        .marketing-workorders-filter-summary:empty {
            display: none;
        }

        .marketing-workorders-filter-name {
            color: var(--bs-secondary-color);
            font-size: .85em;
        }

        .marketing-workorders-text-tooltip .tooltip-inner {
            max-width: min(42rem, calc(100vw - 24px));
            overflow-wrap: anywhere;
            text-align: left;
        }

        .marketing-workorders-progress {
            flex: 0 0 auto;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .marketing-workorders-toolbar .marketing-section-title {
            flex: 0 0 auto;
            margin-bottom: 0;
        }

        .marketing-workorders-active-filter {
            display: flex;
            align-items: center;
            gap: .5rem;
            flex: 0 0 auto;
            white-space: nowrap;
            cursor: pointer;
        }

        .marketing-workorders-active-filter input {
            width: 22px;
            height: 22px;
            flex: 0 0 auto;
            cursor: pointer;
        }

        .marketing-workorders-search {
            flex: 1 1 320px;
            max-width: 320px;
            min-width: 0;
        }

        .marketing-workorders-toolbar-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 10px;
            min-width: 0;
        }

        .marketing-workorder-columns-button {
            flex: 0 0 auto;
            width: var(--marketing-control-sm-height);
            height: var(--marketing-control-sm-height);
            margin-inline-end: var(--marketing-column-settings-offset, 0px);
            padding: 0;
        }

        #marketingWorkorderColumnList > li[draggable="true"] {
            cursor: grab;
        }

        #marketingWorkorderColumnList [data-reorder-column] {
            cursor: grab;
        }

        #marketingWorkorderColumnList > .is-drop-target {
            box-shadow: inset 0 0 0 2px var(--bs-info);
        }

        .marketing-workorders-search .form-control-sm {
            height: var(--marketing-control-sm-height);
        }

        .marketing-clearable-search {
            position: relative;
        }

        .marketing-workorders-search .form-control-sm,
        .marketing-filter.is-active .marketing-clearable-search .form-control-sm {
            padding-right: 2rem;
        }

        .marketing-clearable-search input::-webkit-search-cancel-button {
            display: none;
        }

        .marketing-search-clear {
            position: absolute;
            top: 50%;
            right: 4px;
            z-index: 2;
            display: none;
            align-items: center;
            justify-content: center;
            width: 24px;
            height: 24px;
            padding: 0;
            border: 0;
            border-radius: 50%;
            background: transparent;
            color: var(--bs-info);
            line-height: 1;
            transform: translateY(-50%);
        }

        .marketing-search-clear:not([hidden]) {
            display: inline-flex;
        }

        .marketing-search-clear:hover,
        .marketing-search-clear:focus-visible {
            color: #fff;
            background: var(--bs-info);
            outline: 0;
        }

        .marketing-workorders-filter-row th {
            padding: 4px 6px !important;
        }

        .marketing-workorders-filter-row input {
            width: 100%;
            min-width: 72px;
            height: 25px;
            padding: 2px 6px;
            border: 1px solid var(--bs-border-color);
            border-radius: 4px;
            background: var(--bs-body-bg);
            color: var(--bs-body-color);
            font-size: .74rem;
            line-height: 19px;
        }

        .marketing-workorders-filter-row input:focus {
            border-color: var(--bs-info);
            box-shadow: 0 0 0 .1rem rgba(var(--bs-info-rgb), .18);
            outline: 0;
        }

        .marketing-workorder-date-filter {
            display: flex;
            align-items: center;
            gap: 4px;
        }

        .marketing-workorder-date-filter input {
            min-width: 5.6rem;
        }

        .marketing-workorder-date-operator {
            flex: 0 0 22px;
            height: 25px;
            padding: 0;
            border: 0;
            color: var(--bs-secondary-color);
            line-height: 1;
        }

        .marketing-workorder-date-operator:hover,
        .marketing-workorder-date-operator:focus-visible {
            color: var(--bs-body-color);
            background-color: var(--bs-secondary-bg);
        }

        .marketing-workorders-filter-row th.is-active input {
            border-color: var(--bs-info);
            color: var(--bs-info);
        }

        .marketing-sales-report-toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 8px;
        }

        .marketing-sales-report-heading {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            min-width: 0;
        }

        .marketing-sales-report-company {
            min-width: 0;
            color: var(--bs-info);
            font-size: .86rem;
            font-weight: 800;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .marketing-sales-report-filters {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .marketing-sales-report-mode {
            flex: 0 0 auto;
        }

        .marketing-sales-report-mode .btn {
            font-weight: 800;
        }

        .marketing-sales-report-date {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            white-space: nowrap;
        }

        .marketing-sales-report-aircraft {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            white-space: nowrap;
        }

        .marketing-sales-report-filters label {
            display: inline-block;
            margin: 0;
            color: #68717a;
            font-size: .72rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0;
        }

        .marketing-sales-report-date .form-control-sm {
            width: 140px;
        }

        .marketing-sales-report-aircraft .form-select-sm,
        .marketing-sales-report-aircraft .select2-container {
            width: 180px !important;
        }

        .marketing-sales-report-component-control {
            display: inline-grid;
            min-width: 260px;
        }

        .marketing-sales-report-component-control > .marketing-sales-report-component-sizer,
        .marketing-sales-report-component-control > .form-select-sm,
        .marketing-sales-report-component-control > .select2-container {
            grid-area: 1 / 1;
        }

        .marketing-sales-report-component-sizer {
            box-sizing: content-box;
            min-width: 210px;
            padding: 0 42px 0 .5rem;
            visibility: hidden;
            font-size: .875rem;
            line-height: var(--marketing-control-sm-inner-height);
            pointer-events: none;
            white-space: nowrap;
        }

        .marketing-sales-report-component .form-select-sm,
        .marketing-sales-report-component .select2-container {
            width: 100% !important;
        }

        .marketing-sales-report-aircraft .select2-container--default .select2-selection--single {
            height: var(--marketing-control-sm-height) !important;
            min-height: var(--marketing-control-sm-height) !important;
            max-height: var(--marketing-control-sm-height) !important;
            border: 1px solid var(--bs-border-color);
            border-radius: var(--bs-border-radius-sm);
            background: var(--bs-body-bg);
        }

        .marketing-sales-report-aircraft .select2-container--default .select2-selection--single .select2-selection__rendered {
            height: var(--marketing-control-sm-inner-height) !important;
            padding-left: .5rem !important;
            padding-right: 1.6rem !important;
            color: var(--bs-body-color);
            font-size: .875rem;
            line-height: var(--marketing-control-sm-inner-height) !important;
        }

        .marketing-sales-report-component .select2-selection__rendered,
        .marketing-report-component-dropdown .select2-results__option {
            white-space: nowrap !important;
        }

        .marketing-report-component-dropdown .select2-results__option {
            font-size: .875rem;
        }

        .marketing-sales-report-aircraft .select2-container--default .select2-selection--single .select2-selection__arrow {
            height: var(--marketing-control-sm-inner-height) !important;
        }

        .marketing-sales-report-aircraft.has-clear .select2-container--default .select2-selection--single .select2-selection__arrow {
            display: none;
        }

        .marketing-sales-report-aircraft.has-clear .select2-container--default .select2-selection--single .select2-selection__clear {
            position: absolute;
            top: 0;
            right: 7px;
            z-index: 2;
            height: var(--marketing-control-sm-inner-height);
            margin-right: 0;
            color: var(--bs-info);
            font-weight: 800;
            line-height: var(--marketing-control-sm-inner-height);
        }

        html[data-bs-theme="dark"] .marketing-sales-report-filters label {
            color: #b9c1c8;
        }

        .marketing-sales-report-wrap {
            max-height: min(62vh, 620px);
            overflow: auto;
            position: relative;
        }

        .marketing-sales-report-table {
            min-width: 1080px;
            margin: 0;
        }

        .marketing-sales-report-table th {
            font-size: .72rem;
            text-transform: uppercase;
            letter-spacing: 0;
            white-space: nowrap;
        }

        .marketing-sales-report-table td {
            font-size: .82rem;
            vertical-align: middle;
            white-space: nowrap;
        }

        .marketing-sales-report-money {
            text-align: right;
        }

        .marketing-sales-report-total td {
            font-weight: 800;
        }

        .marketing-sales-report-warning {
            color: #ffc107;
            font-size: .84rem;
            font-weight: 600;
            line-height: 1.25;
        }

        .marketing-sales-report-note {
            margin-top: 8px;
            color: #68717a;
            font-size: .8rem;
        }

        html[data-bs-theme="dark"] .marketing-sales-report-note {
            color: #b9c1c8;
        }

        html[data-bs-theme="dark"] .marketing-sales-report-warning {
            color: #ffda6a;
        }

        .marketing-loading-dots {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            margin-left: 3px;
            vertical-align: middle;
        }

        .marketing-loading-dots span {
            width: 4px;
            height: 4px;
            border-radius: 50%;
            background: currentColor;
            animation: marketingLoadingDot 1s infinite ease-in-out;
        }

        .marketing-loading-dots span:nth-child(2) {
            animation-delay: .15s;
        }

        .marketing-loading-dots span:nth-child(3) {
            animation-delay: .3s;
        }

        @keyframes marketingLoadingDot {
            0%, 80%, 100% { transform: translateY(0); opacity: .35; }
            40% { transform: translateY(-4px); opacity: 1; }
        }

        .marketing-media-grid,
        .marketing-file-gallery-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(0, min(100%, max(116px, var(--marketing-file-preview-size)))));
            gap: 12px;
        }

        .marketing-media-group + .marketing-media-group {
            margin-top: 18px;
        }

        .marketing-media-group-title {
            display: flex;
            align-items: center;
            gap: 10px;
            margin: 0 0 10px;
            color: #68717a;
            font-size: .76rem;
            font-weight: 800;
            letter-spacing: 0;
            text-transform: uppercase;
        }

        .marketing-media-group-title::after {
            content: "";
            flex: 1 1 auto;
            min-width: 24px;
            border-top: 1px solid rgba(52, 58, 64, .22);
        }

        html[data-bs-theme="dark"] .marketing-media-group-title {
            color: var(--avia-text-secondary);
        }

        html[data-bs-theme="dark"] .marketing-media-group-title::after {
            border-color: var(--avia-border);
        }

        .marketing-media-thumb {
            display: block;
            border: 1px solid rgba(52, 58, 64, .14);
            border-radius: 8px;
            overflow: hidden;
            background: #f8f9fa;
        }

        .marketing-media-thumb img {
            display: block;
            width: 100%;
            height: var(--marketing-file-preview-size);
            object-fit: contain;
        }

        html[data-bs-theme="dark"] .marketing-media-thumb {
            background: var(--avia-surface-raised);
            border-color: var(--avia-border);
        }

        .marketing-files-shell {
            --marketing-file-preview-size: 128px;
            display: flex;
            flex-direction: column;
            gap: 12px;
            min-width: 0;
            min-height: 0;
        }

        #marketingMediaModal .modal-dialog {
            width: min(96vw, 1380px);
            max-width: min(96vw, 1380px);
            margin-top: 1rem;
            margin-bottom: 1rem;
        }

        #marketingMediaModal .modal-content {
            height: calc(100dvh - 2rem);
            max-height: calc(100dvh - 2rem);
        }

        #marketingMediaModal .modal-body {
            min-height: 0;
            overflow: hidden;
        }

        #marketingMediaModal [data-marketing-media-drag-handle] {
            cursor: grab;
            touch-action: none;
            user-select: none;
        }

        #marketingMediaModal .modal-dialog.is-dragging [data-marketing-media-drag-handle] {
            cursor: grabbing;
        }

        #marketingMediaModal .modal-header .btn-close {
            cursor: pointer;
            touch-action: manipulation;
        }

        .marketing-files-panel {
            min-width: 0;
            min-height: 0;
            padding: 12px;
            border: 1px solid rgba(52, 58, 64, .14);
            border-radius: 8px;
            background: var(--bs-body-bg);
        }

        html[data-bs-theme="dark"] .marketing-files-panel {
            background: var(--avia-panel);
            border-color: var(--avia-border);
        }

        .marketing-files-panel-title {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin: 0 0 10px;
            font-size: .92rem;
            font-weight: 900;
        }

        .marketing-file-dropzone {
            flex: 0 0 auto;
            display: flex;
            min-height: clamp(104px, 17dvh, 144px);
            margin: 0;
            padding: 10px 12px;
            align-items: center;
            justify-content: center;
            gap: 10px;
            border: 1px dashed #7b8794;
            border-radius: 7px;
            background: rgba(13, 110, 253, .035);
            color: var(--bs-body-color);
            cursor: pointer;
            text-align: center;
            text-transform: none;
            transition: border-color .15s ease, background-color .15s ease, box-shadow .15s ease;
        }

        .marketing-file-dropzone:hover,
        .marketing-file-dropzone:focus-visible,
        #marketingFileInput:focus-visible + .marketing-file-dropzone,
        .marketing-file-dropzone.is-dragover {
            border-color: var(--bs-info);
            background: rgba(13, 202, 240, .1);
            box-shadow: 0 0 0 2px rgba(13, 202, 240, .12);
            outline: 0;
        }

        .marketing-file-dropzone.has-files {
            border-style: solid;
            border-color: var(--bs-success);
            background: rgba(25, 135, 84, .08);
        }

        .marketing-file-dropzone-icon {
            flex: 0 0 auto;
            color: var(--bs-info);
            font-size: 1.4rem;
            line-height: 1;
        }

        .marketing-file-dropzone-copy {
            min-width: 0;
        }

        .marketing-file-dropzone-title,
        .marketing-file-dropzone-status {
            display: block;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .marketing-file-dropzone-title {
            color: var(--bs-body-color);
            font-size: .8rem;
            font-weight: 600;
            line-height: 1.25;
        }

        .marketing-file-dropzone-status {
            margin-top: 3px;
            color: var(--bs-secondary-color, #6c757d);
            font-size: .68rem;
            font-weight: 400;
            line-height: 1.25;
            white-space: nowrap;
        }

        html[data-bs-theme="dark"] .marketing-file-dropzone {
            border-color: var(--avia-border-strong);
            background: rgba(13, 202, 240, .025);
        }

        html[data-bs-theme="dark"] .marketing-file-dropzone:hover,
        html[data-bs-theme="dark"] .marketing-file-dropzone:focus-visible,
        html[data-bs-theme="dark"] #marketingFileInput:focus-visible + .marketing-file-dropzone,
        html[data-bs-theme="dark"] .marketing-file-dropzone.is-dragover {
            border-color: var(--bs-info);
            background: rgba(13, 202, 240, .09);
        }

        html[data-bs-theme="dark"] .marketing-file-dropzone.has-files {
            border-color: var(--bs-success);
            background: rgba(25, 135, 84, .1);
        }

        .marketing-files-toolbar {
            flex: 0 0 auto;
            display: flex;
            justify-content: space-between;
            align-items: end;
            flex-wrap: wrap;
            gap: 8px 20px;
        }

        .marketing-files-toolbar > div:first-child {
            flex: 0 1 20rem;
            min-width: 0;
        }

        .marketing-files-preview-control {
            display: grid;
            grid-template-columns: auto minmax(64px, 8rem) 3.2rem;
            align-items: center;
            gap: 8px;
            max-width: 100%;
            white-space: nowrap;
        }

        .marketing-files-preview-control output {
            text-align: right;
        }

        .marketing-files-content {
            flex: 1 1 0;
            min-height: 0;
            overflow: auto;
            scrollbar-gutter: stable;
        }

        .marketing-files-content > form {
            margin-bottom: 14px;
        }

        .marketing-pending-file-names {
            max-height: 6.5rem;
            overflow: auto;
            overflow-wrap: anywhere;
        }

        .marketing-file-recipient-list {
            max-height: 10rem;
            overflow: auto;
            overscroll-behavior: contain;
        }

        .marketing-file-recipient {
            display: flex;
            gap: 8px;
            align-items: start;
            padding: 6px 8px;
            font-size: .82rem;
            overflow-wrap: anywhere;
            cursor: pointer;
        }

        .marketing-file-recipient:hover {
            background: var(--bs-tertiary-bg);
        }

        .marketing-file-item {
            min-width: 0;
            border: 1px solid var(--bs-border-color);
            border-radius: 7px;
            overflow: hidden;
            background: var(--bs-body-bg);
        }

        .marketing-file-preview {
            display: grid;
            height: var(--marketing-file-preview-size);
            place-items: center;
            background: var(--bs-tertiary-bg);
            color: var(--bs-info-text-emphasis);
            text-decoration: none;
        }

        .marketing-file-preview img {
            width: 100%;
            height: 100%;
            min-height: 0;
            object-fit: contain;
        }

        .marketing-file-preview i {
            font-size: clamp(1.5rem, calc(var(--marketing-file-preview-size) / 3), 6rem);
            line-height: 1;
        }

        .marketing-file-summary {
            padding: 6px 8px;
            font-size: .74rem;
        }

        .marketing-file-summary > span {
            display: block;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .marketing-file-name {
            color: var(--bs-body-color);
            font-size: .78rem;
        }

        .marketing-file-summary > .marketing-file-name {
            white-space: normal;
            overflow-wrap: anywhere;
        }

        .marketing-file-actions {
            display: flex;
            gap: 4px;
            padding: 0 8px 8px;
        }


        .marketing-files-cell-button {
            position: relative;
            white-space: nowrap;
        }

        .marketing-files-count.has-files {
            color: var(--avia-success, #198754);
            font-weight: 700;
        }

        .marketing-files-cell-button.is-window-open {
            border-color: var(--bs-warning) !important;
            background: rgba(255, 193, 7, .12) !important;
            color: var(--bs-warning) !important;
            box-shadow: 0 0 0 2px rgba(255, 193, 7, .65), 0 0 12px rgba(255, 193, 7, .24) !important;
        }

        .marketing-files-unread {
            position: absolute;
            top: -5px;
            right: -5px;
            min-width: 17px;
            height: 17px;
            padding: 0 4px;
            border: 2px solid var(--bs-body-bg);
            border-radius: 999px;
            background: var(--bs-danger);
            color: #fff;
            font-size: .62rem;
            font-weight: 900;
            line-height: 13px;
            text-align: center;
        }

        /* Calm typography: visual hierarchy without the previous 700–900 weight everywhere. */
        .marketing-title,
        .marketing-section-title,
        .marketing-files-panel-title {
            font-weight: 600;
        }

        .marketing-table th,
        .marketing-contacts-table th,
        .marketing-sales-report-table th,
        .marketing-media-group-title,
        .marketing-sales-report-total td {
            font-weight: 600;
        }

        .marketing-note-meta {
            font-weight: 400;
        }

        .marketing-filter label,
        .marketing-field label,
        .marketing-address-label,
        .marketing-sales-report-filters label,
        .marketing-name,
        .marketing-chip,
        .marketing-badge,
        .marketing-tab,
        .marketing-address-category-button,
        .marketing-note-subject,
        .marketing-sales-report-company,
        .marketing-sales-report-mode .btn,
        .marketing-sales-report-aircraft .select2-container--default .select2-selection__clear,
        .marketing-file-name {
            font-weight: 500;
        }

        .marketing-badge--existing {
            font-weight: 400;
        }

        .marketing-sales-report-warning {
            font-weight: 500;
        }

        .marketing-files-unread {
            font-weight: 600;
        }

        @media (max-width: 767.98px) {
            #marketingMediaModal .modal-dialog {
                width: auto;
                max-width: none;
            }
        }

        @media (max-width: 991.98px) {
            .marketing-filter,
            .marketing-filter--search {
                flex: 1 1 8rem;
                min-width: 0;
                max-width: none;
            }
        }

        @media (max-height: 650px) {
            .marketing-table-head {
                max-height: 65%;
            }

            .marketing-company-filters {
                min-height: 0;
                overflow: auto;
                padding: 2px;
                margin: -2px;
            }
        }

        @media (max-width: 575.98px) {
            .marketing-shell {
                padding: 8px;
            }

            .marketing-toolbar {
                padding: 10px 8px;
                grid-template-columns: minmax(0, 1fr);
                row-gap: 8px;
            }

            .marketing-toolbar-actions {
                column-gap: 14px;
            }

            .marketing-section-tabs {
                gap: 1px;
            }

            .marketing-section-tabs .marketing-tab {
                padding-inline: 1px;
                font-size: .8125rem;
            }

            .marketing-estimate-settings-button {
                width: var(--marketing-control-sm-height);
                padding-inline: 0;
            }

            .marketing-company-filters {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 6px 8px;
            }

            .marketing-company-filters > button {
                justify-self: end;
            }

            .marketing-company-load-state {
                display: none;
            }

            .marketing-table-title-row {
                gap: 4px;
                font-size: .875rem;
            }

            .marketing-table-title-row .btn {
                padding-inline: .3rem;
                font-size: .8rem;
            }

            #marketingCompanyInfoClose {
                width: 26px;
                padding-inline: 0;
            }

            .marketing-form-grid,
            .marketing-address-grid {
                grid-template-columns: 1fr;
            }

            .marketing-address-line {
                grid-template-columns: 1fr;
            }

            .marketing-overview-footer {
                grid-template-columns: 1fr;
            }

            .marketing-overview-footer .marketing-actions {
                justify-content: flex-start;
            }

            .marketing-contacts-table {
                min-width: 980px;
            }
        }

        @media (max-width: 767.98px) {
            .marketing-workorders-toolbar {
                gap: 6px;
                grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
            }

            .marketing-workorders-toolbar-label {
                display: contents;
            }

            .marketing-workorders-heading {
                grid-row: 1;
                grid-column: 1 / -1;
                justify-self: start;
            }

            .marketing-workorders-toolbar-actions {
                grid-row: 2;
                grid-column: 1 / -1;
            }

            .marketing-workorders-progress {
                grid-row: 1;
                grid-column: 2;
                justify-self: end;
            }

            .marketing-workorders-filter-summary,
            .marketing-workorders-filter-summary:empty {
                display: block;
                grid-row: 3;
                grid-column: 1 / -1;
            }
        }

        @media (max-width: 399.98px) {
            .marketing-workorders-progress {
                display: none;
            }
        }

        @media print {
            @page {
                size: letter landscape;
                margin: 8mm;
            }

            html.is-marketing-sales-report-print,
            html.is-marketing-sales-report-print body,
            body.is-marketing-sales-report-print,
            body.is-marketing-sales-report-print .container-fluid,
            body.is-marketing-sales-report-print .page-layout,
            body.is-marketing-sales-report-print .content,
            body.is-marketing-sales-report-print .content-inner {
                height: auto !important;
                min-height: 0 !important;
                overflow: visible !important;
                background: #fff !important;
            }

            body.is-marketing-sales-report-print #sidebarColumn,
            body.is-marketing-sales-report-print .marketing-toolbar,
            body.is-marketing-sales-report-print .marketing-company-info-viewport,
            body.is-marketing-sales-report-print .marketing-detail-tabs,
            body.is-marketing-sales-report-print .marketing-sales-report-actions,
            body.is-marketing-sales-report-print .marketing-sales-report-mode,
            body.is-marketing-sales-report-print .marketing-sales-report-aircraft,
            body.is-marketing-sales-report-print footer,
            body.is-marketing-sales-report-print #spinner-load {
                display: none !important;
            }

            body.is-marketing-sales-report-print .row.page-layout,
            body.is-marketing-sales-report-print .marketing-page,
            body.is-marketing-sales-report-print .marketing-shell,
            body.is-marketing-sales-report-print .marketing-detail,
            body.is-marketing-sales-report-print .marketing-detail-body {
                display: block !important;
                height: auto !important;
                min-height: 0 !important;
                overflow: visible !important;
                border: 0 !important;
                border-radius: 0 !important;
                padding: 0 !important;
                background: #fff !important;
                box-shadow: none !important;
            }

            body.is-marketing-sales-report-print .marketing-pane {
                display: none !important;
            }

            body.is-marketing-sales-report-print #marketingPaneSalesReport {
                display: block !important;
                color: #000 !important;
                background: #fff !important;
            }

            body.is-marketing-sales-report-print .marketing-sales-report-wrap {
                max-height: none !important;
                overflow: visible !important;
            }

            body.is-marketing-sales-report-print .marketing-sales-report-table {
                min-width: 0 !important;
            }

            body.is-marketing-sales-report-print .marketing-sales-report-warning {
                display: none !important;
            }

            body.is-marketing-sales-report-print #marketingPaneSalesReport .marketing-section-title {
                color: #000 !important;
                font-weight: 400 !important;
            }

            body.is-marketing-sales-report-print .marketing-sales-report-company,
            body.is-marketing-sales-report-print .marketing-sales-report-note,
            body.is-marketing-sales-report-print .marketing-sales-report-table,
            body.is-marketing-sales-report-print .marketing-sales-report-table th,
            body.is-marketing-sales-report-print .marketing-sales-report-table td,
            body.is-marketing-sales-report-print .marketing-sales-report-table a {
                color: #000 !important;
            }

            body.is-marketing-sales-report-print .marketing-sales-report-table {
                --bs-table-bg: #fff;
                --bs-table-color: #000;
                --bs-table-hover-bg: #fff;
                --bs-table-hover-color: #000;
                background: #fff !important;
            }

            body.is-marketing-sales-report-print #marketingPaneSalesReport .marketing-sales-report-table.dir-table thead th {
                border-color: #222 !important;
                background: #e9ecef !important;
                color: #000 !important;
                box-shadow: none !important;
                transition: none !important;
            }

            body.is-marketing-sales-report-print #marketingPaneSalesReport .marketing-sales-report-table.dir-table tbody > tr > td {
                border-color: #222 !important;
                background: #fff !important;
                color: #000 !important;
                box-shadow: none !important;
                transition: none !important;
            }
        }
    </style>
    @include('admin.marketing.partials.notifications-styles')
@endsection

@section('content')
    <div class="marketing-page" data-marketing-page>
        <div class="marketing-toolbar">
            <h1 class="marketing-title">Sales</h1>
            <div class="marketing-toolbar-actions">
                <div class="marketing-section-tabs" role="group" aria-label="Sales navigation">
                    <button id="marketingWorkordersButton" class="marketing-tab" type="button" aria-pressed="false" aria-controls="marketingPaneAllWorkorders">Workorder</button>
                    <button id="marketingCompanyInfoButton" class="marketing-tab is-active" type="button" aria-expanded="true" aria-controls="marketingPaneCompanyInfo">Company Info</button>
                    <button id="marketingCustomersButton" class="marketing-tab" type="button" aria-pressed="false" aria-controls="marketingDetail">Customers</button>
                    <button id="marketingNotificationsButton" class="marketing-tab" type="button" aria-pressed="false" aria-controls="salesNotifications">Notifications</button>
                </div>
                <button id="marketingEstimateEmailSettingsButton" class="btn btn-sm btn-outline-info marketing-estimate-settings-button" type="button"
                        data-bs-toggle="modal" data-bs-target="#marketingEstimateEmailSettingsModal" aria-controls="marketingEstimateEmailSettingsModal"
                        aria-haspopup="dialog" aria-label="Event email notifications" title="Event email notifications">
                    <i class="bi bi-envelope-exclamation" aria-hidden="true"></i>
                </button>
            </div>
        </div>

        <div class="marketing-shell" id="marketingShell" inert>
            <section class="marketing-detail" id="marketingDetail" aria-label="Company workspace">
                <div class="marketing-customer-controls">
                    <div class="marketing-customer-picker">
                        <select id="marketingCustomerPicker" class="form-select form-select-sm" aria-label="Customer">
                            <option value="">Select company</option>
                        </select>
                    </div>
                    <span id="marketingCustomerLoading" class="marketing-muted small" role="status" hidden>
                        Loading<span class="marketing-loading-dots"><span></span><span></span><span></span></span>
                    </span>
                </div>
                <div class="marketing-detail-tabs" role="tablist" aria-label="Marketing detail tabs" hidden>
                    <button id="marketingTabOverview" class="marketing-tab is-active" type="button" data-tab="overview" role="tab" aria-selected="true" aria-controls="marketingPaneOverview"><i class="bi bi-building" aria-hidden="true"></i>Overview</button>
                    <button id="marketingTabContacts" class="marketing-tab" type="button" data-tab="contacts" role="tab" aria-selected="false" aria-controls="marketingPaneContacts"><i class="bi bi-person-lines-fill" aria-hidden="true"></i>Contacts</button>
                    <button id="marketingTabNotes" class="marketing-tab" type="button" data-tab="notes" role="tab" aria-selected="false" aria-controls="marketingPaneNotes"><i class="bi bi-journal-text" aria-hidden="true"></i>Notes</button>
                    <button id="marketingTabWorkorders" class="marketing-tab" type="button" data-tab="workorders" role="tab" aria-selected="false" aria-controls="marketingPaneWorkorders"><i class="bi bi-wrench" aria-hidden="true"></i>WO</button>
                    <button id="marketingTabSalesReport" class="marketing-tab" type="button" data-tab="sales_report" role="tab" aria-selected="false" aria-controls="marketingPaneSalesReport"><i class="bi bi-graph-up-arrow" aria-hidden="true"></i>Sales Report</button>
                </div>

                <div class="marketing-detail-body">
                    <div id="marketingCompanyInfoEmpty" class="marketing-muted small p-3">Select a company</div>

                    <div id="marketingPaneOverview" class="marketing-pane" data-pane="overview" role="tabpanel" aria-labelledby="marketingTabOverview">
                        <form id="marketingProfileForm" data-no-spinner autocomplete="off">
                            <div class="marketing-section">
                                <h3 class="marketing-section-title">Company (Name)</h3>
                                <div class="marketing-form-grid">
                                    <div class="marketing-field span-2">
                                        <label class="visually-hidden" for="detailName">Company Name</label>
                                        <input id="detailName" name="name" class="form-control form-control-sm" type="text" maxlength="250" autocomplete="off" autocorrect="on" autocapitalize="words" spellcheck="true">
                                    </div>
                                    <div class="marketing-field">
                                        <label for="detailLifecycle">Status</label>
                                        <select id="detailLifecycle" name="lifecycle_status" class="form-select form-select-sm" autocomplete="off">
                                            @foreach($lifecycleOptions as $value => $label)
                                                <option value="{{ $value }}">{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="marketing-field">
                                        <label for="detailSegment">Segment</label>
                                        <select id="detailSegment" name="segment_id" class="form-select form-select-sm" autocomplete="off">
                                            <option value=""></option>
                                            @foreach($segments as $segment)
                                                <option value="{{ $segment->id }}">{{ $segment->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="marketing-field">
                                        <label for="detailCompanyType">Type of Business</label>
                                        <select id="detailCompanyType" name="company_type_id" class="form-select form-select-sm" autocomplete="off">
                                            <option value=""></option>
                                            @foreach($companyTypes as $type)
                                                <option value="{{ $type->id }}">{{ $type->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="marketing-field">
                                        <label for="detailCountryId">Country</label>
                                        <select id="detailCountryId" name="country_id" class="form-select form-select-sm marketing-country-select" autocomplete="off">
                                            <option value=""></option>
                                            @foreach($countries as $country)
                                                <option value="{{ $country->id }}">{{ $country->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="marketing-field">
                                        <label for="detailCity">City</label>
                                        <input id="detailCity" name="city" class="form-control form-control-sm marketing-city-input" type="text" maxlength="120" list="detailCityOptions" data-country-select="#detailCountryId" autocomplete="off" autocorrect="on" autocapitalize="words" spellcheck="true" placeholder="Type city">
                                        <datalist id="detailCityOptions"></datalist>
                                    </div>
                                    <div class="marketing-field">
                                        <label for="detailStateProvince">State/Province</label>
                                        <input id="detailStateProvince" name="state_province" class="form-control form-control-sm" type="text" maxlength="120" autocomplete="off" autocorrect="on" autocapitalize="words" spellcheck="true">
                                    </div>
                                    <div class="marketing-address-line span-2">
                                        <div class="marketing-field marketing-post-code-field">
                                            <label for="detailPostCode">Post Code</label>
                                            <input id="detailPostCode" name="post_code" class="form-control form-control-sm" type="text" maxlength="40" autocomplete="off" autocorrect="off" autocapitalize="characters" spellcheck="false">
                                        </div>
                                        <div class="marketing-field">
                                            <label for="detailStreetAddress">Street Address</label>
                                            <textarea id="detailStreetAddress" name="street_address" class="form-control form-control-sm" rows="1" autocomplete="off" autocorrect="on" autocapitalize="sentences" spellcheck="true"></textarea>
                                        </div>
                                    </div>
                                    <div class="marketing-field span-2">
                                        <label for="detailCompanyNotes">Company Notes</label>
                                        <textarea id="detailCompanyNotes" name="company_notes" class="form-control form-control-sm" rows="1" autocomplete="off" autocorrect="on" autocapitalize="sentences" spellcheck="true"></textarea>
                                    </div>
                                    <div class="marketing-field span-2">
                                        <label for="detailTerms">Terms</label>
                                        <input id="detailTerms" name="terms_label" class="form-control form-control-sm" type="text" maxlength="120" autocomplete="off" autocorrect="on" autocapitalize="words" spellcheck="true">
                                    </div>
                                    <div class="marketing-field span-2">
                                        <label for="detailAircraft">A/C Type</label>
                                        <select id="detailAircraft" name="aircraft_ids[]" class="form-select form-select-sm marketing-aircraft-select" multiple autocomplete="off">
                                            @foreach($planes as $plane)
                                                <option value="{{ $plane->id }}">{{ $plane->type }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                            </div>

                            <div class="marketing-overview-footer">
                                <div class="marketing-section">
                                    <h3 class="marketing-section-title">Address by Category</h3>
                                    <div id="marketingAddressCategories" class="marketing-address-category-switcher" role="group" aria-label="Address categories"></div>
                                </div>
                                <div class="marketing-actions">
                                    <button class="btn btn-sm btn-primary marketing-save-button" type="button" data-save-button data-profile-save-button title="Save">
                                        <i class="bi bi-check-lg" data-save-icon></i>
                                        <span>Save</span>
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>

                    <div id="marketingPaneContacts" class="marketing-pane" data-pane="contacts" role="tabpanel" aria-labelledby="marketingTabContacts">
                        <div class="marketing-section">
                            <h3 class="marketing-section-title">
                                <span>Contacts</span>
                                <span class="marketing-contact-copy-actions">
                                    <button class="btn btn-sm btn-outline-primary" type="button" data-contact-new-toggle aria-expanded="false" title="Add new contact">
                                        <i class="bi bi-plus-lg"></i>
                                        <span>New Contact</span>
                                    </button>
                                    <button class="btn btn-sm btn-outline-secondary" type="button" data-contact-copy="all" title="Copy all contact info">
                                        <i class="bi bi-clipboard"></i>
                                        <span>All copy</span>
                                    </button>
                                    <button class="btn btn-sm btn-outline-secondary" type="button" data-contact-copy="emails" title="Copy all emails">
                                        <i class="bi bi-envelope"></i>
                                        <span>Email copy</span>
                                    </button>
                                    <button class="btn btn-sm btn-outline-secondary" type="button" data-contact-copy="phones" title="Copy all phone numbers">
                                        <i class="bi bi-telephone"></i>
                                        <span>Phone copy</span>
                                    </button>
                                </span>
                            </h3>
                            <div id="marketingContactsList"></div>
                        </div>
                    </div>

                    <div id="marketingPaneNotes" class="marketing-pane" data-pane="notes" role="tabpanel" aria-labelledby="marketingTabNotes">
                        <form id="marketingNoteForm" class="marketing-section" data-no-spinner autocomplete="off">
                            <h3 class="marketing-section-title">New Note</h3>
                            <div class="marketing-form-grid">
                                <div class="marketing-field">
                                    <label>Contact</label>
                                    <select name="contact_id" class="form-select form-select-sm" id="noteContact" autocomplete="off"></select>
                                </div>
                                <div class="marketing-field">
                                    <label>Date</label>
                                    <input name="interaction_at" class="form-control form-control-sm" type="text" maxlength="11" placeholder=".... /.... /......" data-project-date data-project-date-capital autocomplete="off">
                                </div>
                                <div class="marketing-field">
                                    <label>Status</label>
                                    <select name="follow_up_status" class="form-select form-select-sm" autocomplete="off">
                                        <option value="open">Open</option>
                                        <option value="done">Done</option>
                                        <option value="cancelled">Cancelled</option>
                                    </select>
                                </div>
                                <div class="marketing-field">
                                    <label>Follow-up</label>
                                    <input name="follow_up_at" class="form-control form-control-sm" type="text" maxlength="11" placeholder=".... /.... /......" data-project-date data-project-date-capital autocomplete="off">
                                </div>
                                <div class="marketing-field span-2">
                                    <label>Subject Line</label>
                                    <input name="subject" class="form-control form-control-sm" type="text" maxlength="255" autocomplete="off" autocorrect="on" autocapitalize="sentences" spellcheck="true">
                                </div>
                                <div class="marketing-field span-2">
                                    <label>Notes</label>
                                    <textarea name="note" class="form-control form-control-sm" rows="4" required autocomplete="off" autocorrect="on" autocapitalize="sentences" spellcheck="true"></textarea>
                                </div>
                            </div>
                            <div class="marketing-actions">
                                <button class="btn btn-sm btn-outline-primary" type="submit">
                                    <i class="bi bi-plus-lg"></i>
                                    <span>Add</span>
                                </button>
                            </div>
                        </form>

                        <div class="marketing-section">
                            <h3 class="marketing-section-title">Timeline</h3>
                            <div id="marketingNotesList"></div>
                        </div>
                    </div>

                    <div id="marketingPaneWorkorders" class="marketing-pane marketing-workorders-tab" data-pane="workorders" role="tabpanel" aria-labelledby="marketingTabWorkorders"></div>
                    <div id="marketingPaneSalesReport" class="marketing-pane" data-pane="sales_report" role="tabpanel" aria-labelledby="marketingTabSalesReport">
                        <div class="marketing-section">
                            <div class="marketing-sales-report-toolbar">
                                <div class="marketing-sales-report-heading">
                                    <h3 class="marketing-section-title mb-0">Sales Report</h3>
                                    <span id="marketingSalesReportCompany" class="marketing-sales-report-company"></span>
                                    <span id="marketingSalesReportWarning" class="marketing-sales-report-warning" hidden></span>
                                </div>
                                <div class="marketing-sales-report-filters marketing-sales-report-actions">
                                    <div class="btn-group btn-group-sm marketing-sales-report-mode" role="group" aria-label="Sales report type">
                                        <input class="btn-check" type="radio" name="marketingSalesReportMode" id="marketingSalesReportModeCustomer" value="customer" autocomplete="off" checked>
                                        <label class="btn btn-outline-info" for="marketingSalesReportModeCustomer">Customer</label>
                                        <input class="btn-check" type="radio" name="marketingSalesReportMode" id="marketingSalesReportModeAircraft" value="aircraft" autocomplete="off">
                                        <label class="btn btn-outline-info" for="marketingSalesReportModeAircraft">A/C Type</label>
                                        <input class="btn-check" type="radio" name="marketingSalesReportMode" id="marketingSalesReportModeComponent" value="component" autocomplete="off">
                                        <label class="btn btn-outline-info" for="marketingSalesReportModeComponent">Component</label>
                                    </div>
                                    <div id="marketingSalesReportAircraftWrap" class="marketing-sales-report-aircraft" hidden>
                                        <label for="marketingSalesReportAircraft">A/C Type</label>
                                        <select id="marketingSalesReportAircraft" class="form-select form-select-sm marketing-report-aircraft-select" autocomplete="off">
                                            <option value=""></option>
                                            @foreach($planes as $plane)
                                                <option value="{{ $plane->id }}">{{ $plane->type }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div id="marketingSalesReportComponentWrap" class="marketing-sales-report-aircraft marketing-sales-report-component" hidden>
                                        <label for="marketingSalesReportComponent">Component</label>
                                        @php
                                            $componentManualLabels = $componentManuals->map(static function ($manual): string {
                                                $title = trim((string) $manual->title);
                                                return ($title !== '' ? $title . ' — ' : '') . $manual->number;
                                            });
                                            $longestComponentManualLabel = $componentManualLabels
                                                ->sortByDesc(static fn (string $label): int => mb_strlen($label))
                                                ->first() ?? 'Select Component';
                                        @endphp
                                        <span class="marketing-sales-report-component-control">
                                            <span class="marketing-sales-report-component-sizer" aria-hidden="true">{{ $longestComponentManualLabel }}</span>
                                            <select id="marketingSalesReportComponent" class="form-select form-select-sm marketing-report-component-select" autocomplete="off">
                                                <option value=""></option>
                                                @foreach($componentManuals as $manual)
                                                    <option value="{{ $manual->id }}">
                                                        {{ trim((string) $manual->title) !== '' ? $manual->title . ' — ' : '' }}{{ $manual->number }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </span>
                                    </div>
                                    <div class="marketing-sales-report-date">
                                        <label for="marketingSalesDateFrom">From</label>
                                        <input id="marketingSalesDateFrom" class="form-control form-control-sm" type="date" value="{{ now()->startOfYear()->format('Y-m-d') }}">
                                    </div>
                                    <div class="marketing-sales-report-date">
                                        <label for="marketingSalesDateTo">To</label>
                                        <input id="marketingSalesDateTo" class="form-control form-control-sm" type="date" value="{{ now()->endOfYear()->format('Y-m-d') }}">
                                    </div>
                                    <button id="marketingSalesReportRefresh" class="btn btn-sm btn-outline-primary" type="button">
                                        <i class="bi bi-arrow-clockwise"></i>
                                        <span>Build</span>
                                    </button>
                                    <button id="marketingSalesReportPrint" class="btn btn-sm btn-outline-info" type="button">
                                        <i class="bi bi-printer"></i>
                                        <span>Print</span>
                                    </button>
                                </div>
                            </div>

                            <div class="marketing-sales-report-wrap dir-table-wrap">
                                <table class="table table-sm table-hover align-middle mb-0 dir-table dir-table--ellipsis marketing-sales-report-table">
                                    <thead>
                                    <tr>
                                        <th data-sales-report-aircraft-col hidden>AC Type</th>
                                        <th data-sales-report-customer-col hidden>Customer</th>
                                        <th>WO#</th>
                                        <th>P/N</th>
                                        <th>S/N</th>
                                        <th>Description</th>
                                        <th>Invoiced Amount</th>
                                        <th>Date</th>
                                    </tr>
                                    </thead>
                                    <tbody id="marketingSalesReportRows">
                                    <tr><td colspan="6" class="text-center text-muted py-4">Select company</td></tr>
                                    </tbody>
                                </table>
                            </div>

                            <div class="marketing-sales-report-note" id="marketingSalesReportNote">*NOTE: Report based on one customer</div>
                        </div>
                    </div>
                </div>
            </section>
            <section id="marketingPaneAllWorkorders" class="marketing-detail marketing-workorders-view" aria-labelledby="marketingWorkordersButton" hidden>
                <div id="marketingWorkordersSection" class="marketing-section marketing-workorders-section">
                    <div class="marketing-workorders-toolbar">
                        <div class="marketing-workorders-toolbar-label">
                            <div class="marketing-workorders-heading">
                                <h3 class="marketing-section-title">Workorders <span id="marketingWorkordersTotal" class="text-info fw-normal" hidden>( <span id="marketingWorkordersCount"></span> )</span></h3>
                                <button id="marketingWorkordersResetFilters" class="btn btn-sm btn-link text-info marketing-workorders-reset-filters"
                                        type="button" title="Clear all workorder filters" aria-label="Clear all workorder filters" hidden>
                                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                                </button>
                            </div>
                            <span id="marketingWorkordersFilterSummary" class="marketing-workorders-filter-summary small text-info" tabindex="-1"></span>
                            <div id="marketingWorkordersMore" class="marketing-workorders-progress marketing-muted small" role="status" hidden></div>
                        </div>
                        <div class="marketing-workorders-toolbar-actions">
                            <button id="marketingWorkorderColumnsButton" class="btn btn-sm btn-outline-info marketing-workorder-columns-button"
                                    type="button" data-bs-toggle="modal" data-bs-target="#marketingWorkorderColumnsModal"
                                    aria-label="Arrange workorder columns" title="Arrange workorder columns" hidden>
                                <i class="bi bi-layout-three-columns" aria-hidden="true"></i>
                            </button>
                            <label class="marketing-workorders-active-filter">
                                <input id="marketingWorkordersOnlyActive" class="form-check-input m-0" type="checkbox" autocomplete="off" @checked($initialWorkordersOnlyActive)>
                                <span>WO Active</span>
                            </label>
                            <div class="marketing-workorders-search marketing-clearable-search">
                                <input id="marketingWorkordersSearch" class="form-control form-control-sm" type="search" placeholder="Search..." autocomplete="off">
                                <button id="marketingWorkordersSearchClear" class="marketing-search-clear" type="button" title="Clear search" aria-label="Clear workorders search" hidden>
                                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                    <div class="marketing-workorders-wrap dir-table-wrap" id="marketingWorkordersScroll">
                        <table class="table table-sm table-hover align-middle mb-0 dir-table dir-table--ellipsis marketing-workorders-table">
                            <thead>
                            <tr>
                                <th scope="col" style="width: 90px">WO #</th>
                                <th scope="col" style="width: 134px">
                                    <button id="marketingWoStageFilter" class="btn btn-link btn-sm text-decoration-none marketing-workorder-choice-trigger p-0" type="button"
                                            data-workorder-choice="stages" aria-expanded="false" aria-controls="marketing-workorder-choice-stages">
                                        Stage<span data-choice-count></span> <i class="bi bi-funnel" aria-hidden="true"></i>
                                    </button>
                                </th>
                                <th scope="col" style="width: 132px">RO#</th>
                                <th scope="col" style="width: 112px">Part Number</th>
                                <th scope="col" style="width: 154px">Description</th>
                                <th scope="col" style="width: 116px">Serial Number</th>
                                <th scope="col" style="width: 110px">
                                    <button id="marketingWoTaskFilter" class="btn btn-link btn-sm text-decoration-none marketing-workorder-choice-trigger p-0" type="button"
                                            data-workorder-choice="task_ids" aria-expanded="false" aria-controls="marketing-workorder-choice-task_ids">
                                        Task<span data-choice-count></span> <i class="bi bi-funnel" aria-hidden="true"></i>
                                    </button>
                                </th>
                                <th scope="col" style="width: 88px">Terms</th>
                                <th scope="col" style="width: 100px">WO Estimate</th>
                                <th scope="col" style="width: 132px">WO Estimate Date</th>
                                <th scope="col" style="width: 132px" class="marketing-approval-heading">Approval Date</th>
                                <th scope="col" style="width: 126px">Invoiced Amount</th>
                                <th scope="col" style="width: 132px">Invoice Date</th>
                                <th scope="col" style="width: 132px">Invoice Paid</th>
                                <th scope="col" style="width: 132px">Ship Date</th>
                                <th scope="col" style="width: 112px">AWB #</th>
                            </tr>
                            <tr class="marketing-workorders-filter-row">
                                <th><input type="search" data-workorder-filter="number" placeholder="WO #"></th>
                                <th></th>
                                <th><input type="search" data-workorder-filter="ro" placeholder="RO#"></th>
                                <th><input type="search" data-workorder-filter="part" placeholder="P/N"></th>
                                <th><input type="search" data-workorder-filter="description" placeholder="Description"></th>
                                <th><input type="search" data-workorder-filter="serial" placeholder="S/N"></th>
                                <th></th>
                                <th><input type="search" data-workorder-filter="terms" placeholder="Terms"></th>
                                <th><input type="search" data-workorder-filter="estimate" placeholder="Estimate"></th>
                                @include('admin.marketing.partials.workorder-date-filter', ['field' => 'estimate_date', 'label' => 'WO Estimate Date'])
                                @include('admin.marketing.partials.workorder-date-filter', ['field' => 'approval_date', 'label' => 'Approval Date'])
                                <th><input type="search" data-workorder-filter="invoice" placeholder="Amount"></th>
                                @include('admin.marketing.partials.workorder-date-filter', ['field' => 'invoice_date', 'label' => 'Invoice Date'])
                                @include('admin.marketing.partials.workorder-date-filter', ['field' => 'invoice_paid', 'label' => 'Invoice Paid'])
                                @include('admin.marketing.partials.workorder-date-filter', ['field' => 'ship_date', 'label' => 'Ship Date'])
                                <th><input type="search" data-workorder-filter="awb" placeholder="AWB #"></th>
                            </tr>
                            </thead>
                            <tbody id="marketingWorkordersRows">
                            <tr><td colspan="16" class="marketing-workorders-empty-cell text-muted"><span class="marketing-workorders-empty-content">Select a company in Customers to view workorders.</span></td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <template id="marketingAllWorkordersHead">
                    @include('admin.marketing.partials.all-workorders-head')
                </template>
                @foreach([
                    ['marketing-workorder-choice-stages', 'marketingWoStageFilter', 'Clear stage filter', $workorderStageOptions],
                    ['marketing-workorder-choice-task_ids', 'marketingWoTaskFilter', 'Clear task filter', $workorderTaskOptions],
                    ['marketing-all-workorder-choice-stages', 'marketingAllWoStageFilter', 'Clear stage filter', $workorderStageOptions],
                    ['marketing-all-workorder-choice-task_ids', 'marketingAllWoTaskFilter', 'Clear task filter', $workorderTaskOptions],
                ] as [$menuId, $trigger, $clearLabel, $options])
                    <div id="{{ $menuId }}" class="dropdown-menu marketing-workorder-choice-menu p-2" role="group"
                         aria-labelledby="{{ $trigger }}" hidden>
                        @foreach($options as $value => $label)
                            <label class="dropdown-item d-flex align-items-center gap-2 rounded">
                                <input class="form-check-input flex-shrink-0 m-0" type="checkbox" value="{{ $value }}">
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                        <div class="dropdown-divider"></div>
                        <button type="button" class="dropdown-item rounded" data-clear-choice disabled>{{ $clearLabel }}</button>
                    </div>
                @endforeach
            </section>
        </div>

        @include('admin.marketing.notifications', ['categories' => $salesNotificationCategories])

        <div class="marketing-company-info-viewport" id="marketingCompanyInfoViewport">
            <section id="marketingPaneCompanyInfo" class="marketing-table-panel" aria-labelledby="marketingCompanyInfoButton">
                <div class="marketing-table-head">
                    <div class="marketing-table-title-row">
                        <div class="fw-bold">Companies (<span id="marketingResultCount" class="text-info fw-normal">0</span>)</div>
                        <div class="d-flex align-items-center gap-1 flex-shrink-0">
                            <div class="marketing-muted small marketing-company-load-state" id="marketingLoadState"></div>
                            <button class="btn btn-sm btn-primary text-nowrap" type="button" data-bs-toggle="modal" data-bs-target="#marketingCreateModal" aria-label="Add company">
                                <i class="bi bi-plus-lg" aria-hidden="true"></i> Company
                            </button>
                            <button id="marketingCompanyInfoClose" class="btn btn-sm btn-outline-secondary" type="button" aria-label="Close Company Info">
                                <i class="bi bi-x-lg" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>
                    <div class="marketing-company-filters" role="group" aria-label="Company filters">
                        <div class="marketing-filter marketing-filter--search">
                            <label for="marketingSearch">Search</label>
                            <div class="marketing-clearable-search">
                                <input id="marketingSearch" class="form-control form-control-sm" type="search" autocomplete="off" placeholder="Company, contact, country, city, A/C">
                                <button id="marketingSearchClear" class="marketing-search-clear" type="button" title="Clear search" aria-label="Clear company search" hidden>
                                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>

                        <div class="marketing-filter">
                            <label for="marketingLifecycle">Status</label>
                            <select id="marketingLifecycle" class="form-select form-select-sm">
                                <option value="">All</option>
                                @foreach($lifecycleOptions as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="marketing-filter">
                            <label for="marketingCountry">Country</label>
                            <select id="marketingCountry" class="form-select form-select-sm marketing-country-select">
                                <option value="">All</option>
                                @foreach($countries as $country)
                                    <option value="{{ $country->id }}">{{ $country->name }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="marketing-filter">
                            <label for="marketingCompanyType">Type of Business</label>
                            <select id="marketingCompanyType" class="form-select form-select-sm">
                                <option value="">All</option>
                                @foreach($companyTypes as $type)
                                    <option value="{{ $type->id }}">{{ $type->name }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="marketing-filter">
                            <label for="marketingSegment">Segment</label>
                            <select id="marketingSegment" class="form-select form-select-sm">
                                <option value="">All</option>
                                @foreach($segments as $segment)
                                    <option value="{{ $segment->id }}">{{ $segment->name }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="marketing-filter">
                            <label for="marketingAircraft">A/C Type</label>
                            <select id="marketingAircraft" class="form-select form-select-sm">
                                <option value="">All</option>
                                @foreach($planes as $plane)
                                    <option value="{{ $plane->id }}">{{ $plane->type }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="marketing-filter">
                            <label for="marketingFollowUp">Follow-up</label>
                            <select id="marketingFollowUp" class="form-select form-select-sm">
                                <option value="">All</option>
                                <option value="due">Due</option>
                                <option value="upcoming">Upcoming</option>
                                <option value="none">None</option>
                            </select>
                        </div>

                        <button id="marketingResetFilters" class="btn btn-sm btn-outline-secondary" type="button" title="Reset filters" aria-label="Reset company filters">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </button>
                    </div>
                </div>

                <div class="marketing-table-scroll" id="marketingTableScroll">
                    <table class="table table-sm table-hover align-middle mb-0 dir-table dir-table--ellipsis marketing-table">
                        <thead>
                        <tr>
                            <th scope="col" style="width: 220px;">Company</th>
                            <th scope="col" style="width: 110px;">Status</th>
                            <th scope="col" style="width: 120px;">Country</th>
                            <th scope="col" style="width: 150px;">Type of Business</th>
                            <th scope="col" style="width: 150px;">Segment</th>
                            <th scope="col" style="width: 260px;">A/C Type</th>
                            <th scope="col" style="width: 120px;">Contacts</th>
                            <th scope="col" style="width: 120px;">WO</th>
                            <th scope="col" style="width: 150px;">Follow-up</th>
                        </tr>
                        </thead>
                        <tbody id="marketingRows">
                                <tr id="marketingCompanyListMessage">
                                    <td colspan="9" class="text-center text-muted py-4">Loading<span class="marketing-loading-dots"><span></span><span></span><span></span></span></td>
                        </tr>
                        </tbody>
                    </table>
                </div>

            </section>
        </div>
    </div>

    <div class="modal fade" id="marketingCreateModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <form class="modal-content" id="marketingCreateForm" data-no-spinner autocomplete="off">
                <div class="modal-header">
                    <h5 class="modal-title">Add Company</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="marketing-form-grid">
                        <div class="marketing-field span-2">
                            <label>Name</label>
                            <input name="name" class="form-control form-control-sm" type="text" required maxlength="250" autocomplete="off" autocorrect="on" autocapitalize="words" spellcheck="true">
                        </div>
                        <div class="marketing-field">
                            <label>Status</label>
                            <select name="lifecycle_status" class="form-select form-select-sm" autocomplete="off">
                                @foreach($lifecycleOptions as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="marketing-field">
                            <label>Country</label>
                            <select id="createCountryId" name="country_id" class="form-select form-select-sm marketing-country-select" autocomplete="off">
                                <option value=""></option>
                                @foreach($countries as $country)
                                    <option value="{{ $country->id }}">{{ $country->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="marketing-field">
                            <label>Type of Business</label>
                            <select name="company_type_id" class="form-select form-select-sm" autocomplete="off">
                                <option value=""></option>
                                @foreach($companyTypes as $type)
                                    <option value="{{ $type->id }}">{{ $type->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="marketing-field">
                            <label>Segment</label>
                            <select name="segment_id" class="form-select form-select-sm" autocomplete="off">
                                <option value=""></option>
                                @foreach($segments as $segment)
                                    <option value="{{ $segment->id }}">{{ $segment->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="marketing-field">
                            <label>City</label>
                            <input id="createCity" name="city" class="form-control form-control-sm marketing-city-input" type="text" maxlength="120" list="createCityOptions" data-country-select="#createCountryId" autocomplete="off" autocorrect="on" autocapitalize="words" spellcheck="true" placeholder="Type city">
                            <datalist id="createCityOptions"></datalist>
                        </div>
                        <div class="marketing-field">
                            <label>State/Province</label>
                            <input name="state_province" class="form-control form-control-sm" type="text" maxlength="120" autocomplete="off" autocorrect="on" autocapitalize="words" spellcheck="true">
                        </div>
                        <div class="marketing-address-line span-2">
                            <div class="marketing-field marketing-post-code-field">
                                <label>Post Code</label>
                                <input name="post_code" class="form-control form-control-sm" type="text" maxlength="40" autocomplete="off" autocorrect="off" autocapitalize="characters" spellcheck="false">
                            </div>
                            <div class="marketing-field">
                                <label>Street Address</label>
                                <textarea name="street_address" class="form-control form-control-sm" rows="1" autocomplete="off" autocorrect="on" autocapitalize="sentences" spellcheck="true"></textarea>
                            </div>
                        </div>
                        <div class="marketing-field span-2">
                            <label>Company Notes</label>
                            <textarea name="company_notes" class="form-control form-control-sm" rows="1" autocomplete="off" autocorrect="on" autocapitalize="sentences" spellcheck="true"></textarea>
                        </div>
                        <div class="marketing-field span-2">
                            <label>A/C Type</label>
                            <select name="aircraft_ids[]" class="form-select form-select-sm marketing-aircraft-select" multiple autocomplete="off">
                                @foreach($planes as $plane)
                                    <option value="{{ $plane->id }}">{{ $plane->type }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-primary">
                        <i class="bi bi-check-lg"></i>
                        <span>Save</span>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="marketingWorkorderSalesModal" tabindex="-1" aria-labelledby="marketingWorkorderSalesTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <form class="modal-content" id="marketingWorkorderSalesForm" data-no-spinner autocomplete="off">
                <div class="modal-header" data-marketing-edit-drag-handle>
                    <h5 class="modal-title" id="marketingWorkorderSalesTitle">Edit WO</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="marketing-form-grid">
                        @include('admin.marketing.partials.workorder-edit-field', ['field' => 'wo_terms', 'label' => 'Terms', 'maxLength' => 120])
                        @include('admin.marketing.partials.workorder-edit-field', ['field' => 'wo_estimate_amount', 'label' => 'WO Estimate', 'maxLength' => 60, 'inputMode' => 'decimal', 'placeholder' => '$0.00'])
                        @include('admin.marketing.partials.workorder-edit-field', ['field' => 'estimate_date', 'label' => 'WO Estimate Date', 'withCalendar' => true, 'placeholder' => '.... /.... /......'])
                        @include('admin.marketing.partials.workorder-edit-field', ['field' => 'wo_estimate_sent_at', 'label' => 'WO Estimate Sent Date', 'withCalendar' => true, 'placeholder' => '.... /.... /......'])
                        @include('admin.marketing.partials.workorder-edit-field', ['field' => 'approve_date', 'label' => 'Approval Date', 'withCalendar' => true, 'placeholder' => '.... /.... /......'])
                        @include('admin.marketing.partials.workorder-edit-field', ['field' => 'sales_invoice_amount', 'label' => 'Invoiced Amount', 'maxLength' => 60, 'inputMode' => 'decimal', 'placeholder' => '$0.00'])
                        @include('admin.marketing.partials.workorder-edit-field', ['field' => 'sales_invoice_date', 'label' => 'Invoice Date', 'withCalendar' => true, 'placeholder' => '.... /.... /......'])
                        @include('admin.marketing.partials.workorder-edit-field', ['field' => 'sales_invoice_paid_at', 'label' => 'Invoice Paid', 'withCalendar' => true, 'placeholder' => '.... /.... /......'])
                        @include('admin.marketing.partials.workorder-edit-field', ['field' => 'shipping_shipment_at', 'label' => 'Ship Date', 'withCalendar' => true, 'placeholder' => '.... /.... /......'])
                        @include('admin.marketing.partials.workorder-edit-field', ['field' => 'shipping_awb_no', 'label' => 'AWB #', 'maxLength' => 255])
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-primary">
                        <i class="bi bi-check-lg" aria-hidden="true"></i>
                        <span>Save</span>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <div id="marketingApprovalEditor" class="marketing-approval-editor" role="dialog" tabindex="-1" aria-labelledby="marketingApprovalTitle" hidden>
        <form id="marketingApprovalForm" class="d-flex flex-column gap-2" data-no-spinner autocomplete="off">
            <div class="d-flex align-items-center justify-content-between gap-2">
                <h2 class="h6 mb-0" id="marketingApprovalTitle">Approval Date</h2>
                <button id="marketingApprovalClose" type="button" class="btn-close" aria-label="Close approval editor"></button>
            </div>
            <input id="marketingApprovalDate" class="form-control form-control-sm" type="text" maxlength="11"
                   placeholder="DD/Mmm/YYYY" data-project-date data-project-date-capital data-project-date-inline
                   aria-label="Approval Date" aria-required="true">
            <div class="d-flex justify-content-end gap-2">
                <button id="marketingApprovalClear" type="button" class="btn btn-sm btn-outline-danger" hidden>Clear date</button>
                <button type="submit" class="btn btn-sm btn-primary">Save</button>
            </div>
        </form>
    </div>

    @include('admin.marketing.partials.workorder-files')
    @include('admin.marketing.partials.workorder-stage-history')

    @include('admin.marketing.partials.wo-estimate-email-settings')
    @include('admin.marketing.partials.workorder-column-settings')
    @stack('sales-notifications-dialogs')
@endsection

@section('scripts')
    @stack('sales-notifications-scripts')
    <script>
        (function () {
            const routes = {
                customers: @json(route('marketing.customers.index')),
                cities: @json(route('marketing.cities')),
                storeCustomer: @json(route('marketing.customers.store')),
                showCustomer: @json(route('marketing.customers.show', ['customer' => '__ID__'])),
                updateProfile: @json(route('marketing.customers.profile.update', ['customer' => '__ID__'])),
                workorders: @json(route('marketing.customers.workorders', ['customer' => '__ID__'])),
                allWorkorders: @json(route('marketing.workorders.index')),
                workorderStageHistory: @json(route('marketing.workorders.stage-history', ['workorder' => '__ID__'])),
                saveUiSetting: @json(route('user-ui-settings.store')),
                updateWorkorderSalesFields: @json(route('marketing.workorders.sales-fields.update', ['workorder' => '__ID__'])),
                updateWorkorderApproval: @json(route('marketing.workorders.approval.update', ['workorder' => '__ID__'])),
                salesReport: @json(route('marketing.customers.sales-report', ['customer' => '__ID__'])),
                aircraftSalesReport: @json(route('marketing.sales-report.aircraft')),
                componentSalesReport: @json(route('marketing.sales-report.component')),
                storeContact: @json(route('marketing.contacts.store', ['customer' => '__ID__'])),
                updateContact: @json(route('marketing.contacts.update', ['contact' => '__ID__'])),
                destroyContact: @json(route('marketing.contacts.destroy', ['contact' => '__ID__'])),
                storeNote: @json(route('marketing.notes.store', ['customer' => '__ID__'])),
                updateNote: @json(route('marketing.notes.update', ['note' => '__ID__'])),
                destroyNote: @json(route('marketing.notes.destroy', ['note' => '__ID__'])),
            };

            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const scope = 'marketing.index';
            const filtersKey = 'filters';
            const tabKey = 'active_tab';
            const customerTabKey = 'customer_tab';
            const companyInfoOpenKey = 'company_info_open';
            const workordersOnlyActiveKey = 'workorders_only_active';
            const workorderColumnOrderKey = 'workorders_column_order';
            const selectedCustomerKey = 'selected_customer_id';
            const overviewTextareaHeightsKey = 'overview_textarea_heights';
            const defaultTab = 'overview';
            const customerTabs = [defaultTab, 'contacts', 'notes', 'workorders', 'sales_report'];
            const allWorkordersTab = 'all_workorders';
            const companyInfoTab = 'company_info';
            const notificationsTab = 'notifications';
            const initialParams = new URLSearchParams(window.location.search);
            const initialWorkorderSearch = initialParams.get('wo');
            const initialFilesWorkorderNumber = initialParams.get('files') === '1'
                ? initialWorkorderSearch?.trim().match(/^W?(\d+)$/i)?.[1]
                : null;
            const savedWorkorderFilters = @json($savedWorkorderFilters);
            const initialAllWorkorderFilters = @json($initialAllWorkorderFilters);
            let initialAllWorkorders = @json($initialAllWorkorders);
            const workordersPageSize = initialAllWorkorders.pagination.per_page;
            const allowedTabs = [...customerTabs, allWorkordersTab, notificationsTab];
            const addressCategoryLabels = @json($addressCategoryLabels);
            const addressCategoryKeys = Object.keys(addressCategoryLabels);
            const contactTypeOptions = ['WO Estimates', 'WO Estimates/ Invoices', 'Invoices', 'Other'];
            const profileAddressFieldNames = ['country_id', 'city', 'state_province', 'post_code', 'street_address'];
            const companyCountryAliases = Object.fromEntries(Object.entries(@json($companyCountryAliases))
                .map(([id, aliases]) => [id, aliases.map(normalizeCompanySearchText)]));
            const companyNameOrder = new Intl.Collator('en', { sensitivity: 'base' });

            const shell = document.getElementById('marketingShell');
            const marketingPage = shell.parentElement;
            const rowsEl = document.getElementById('marketingRows');
            const companyListMessage = document.getElementById('marketingCompanyListMessage');
            const loadState = document.getElementById('marketingLoadState');
            const resultCount = document.getElementById('marketingResultCount');
            const detail = document.getElementById('marketingDetail');
            const detailBody = detail.querySelector('.marketing-detail-body');
            const detailTabs = detail.querySelector('.marketing-detail-tabs');
            const workordersPane = document.getElementById('marketingPaneWorkorders');
            const allWorkordersPane = document.getElementById('marketingPaneAllWorkorders');
            const workordersSection = document.getElementById('marketingWorkordersSection');
            const workordersButton = document.getElementById('marketingWorkordersButton');
            const customersButton = document.getElementById('marketingCustomersButton');
            const notificationsButton = document.getElementById('marketingNotificationsButton');
            const notificationsPane = document.getElementById('salesNotifications');
            const companyInfoButton = document.getElementById('marketingCompanyInfoButton');
            const companyInfoClose = document.getElementById('marketingCompanyInfoClose');
            const companyInfoViewport = document.getElementById('marketingCompanyInfoViewport');
            const companyInfoPanel = document.getElementById('marketingPaneCompanyInfo');
            const companyInfoEmpty = document.getElementById('marketingCompanyInfoEmpty');
            let companyInfoOpen = true;
            const customerPicker = document.getElementById('marketingCustomerPicker');
            const customerLoading = document.getElementById('marketingCustomerLoading');
            const profileForm = document.getElementById('marketingProfileForm');
            const contactNewToggle = document.querySelector('[data-contact-new-toggle]');
            const noteForm = document.getElementById('marketingNoteForm');
            const createForm = document.getElementById('marketingCreateForm');
            const contactsList = document.getElementById('marketingContactsList');
            const notesList = document.getElementById('marketingNotesList');
            const addressCategories = document.getElementById('marketingAddressCategories');
            const overviewTextareaFields = {
                street_address: document.getElementById('detailStreetAddress'),
                company_notes: document.getElementById('detailCompanyNotes'),
            };
            const noteContact = document.getElementById('noteContact');
            const workordersRows = document.getElementById('marketingWorkordersRows');
            const workorderTable = workordersRows.closest('table');
            const customerWorkordersHead = workorderTable.tHead;
            const allWorkordersHead = document.getElementById('marketingAllWorkordersHead').content.firstElementChild;
            const workorderColumnLabels = new Map([...allWorkordersHead.rows[0].cells]
                .map(cell => [cell.dataset.woColumn, cell.textContent.trim()]));
            const defaultWorkorderColumnOrder = [...workorderColumnLabels.keys()];
            const [fixedWorkorderColumn, ...movableWorkorderColumns] = defaultWorkorderColumnOrder;
            let workorderColumnOrder = defaultWorkorderColumnOrder;
            let hiddenWorkorderColumns = new Set();
            const workorderColumnsButton = document.getElementById('marketingWorkorderColumnsButton');
            const workordersCustomerFilter = allWorkordersHead.querySelector('#marketingWorkordersCustomerFilter');
            const workordersCustomerClear = allWorkordersHead.querySelector('#marketingWorkordersCustomerClear');
            const workorderHeads = [customerWorkordersHead, allWorkordersHead];
            const workordersScroll = document.getElementById('marketingWorkordersScroll');
            const workordersMore = document.getElementById('marketingWorkordersMore');
            const workordersTotal = document.getElementById('marketingWorkordersTotal');
            const workordersCount = document.getElementById('marketingWorkordersCount');
            const workordersResetFilters = document.getElementById('marketingWorkordersResetFilters');
            const workordersFilterSummary = document.getElementById('marketingWorkordersFilterSummary');
            const workordersOnlyActive = document.getElementById('marketingWorkordersOnlyActive');
            const workordersSearch = document.getElementById('marketingWorkordersSearch');
            const workordersSearchClear = document.getElementById('marketingWorkordersSearchClear');
            const workorderFilterInputs = workorderHeads.flatMap(head => [...head.querySelectorAll('[data-workorder-filter]')]);
            const workorderDateComparisons = [
                { key: 'lt', symbol: '<', label: 'Before selected date' },
                { key: 'gt', symbol: '>', label: 'After selected date' },
                { key: 'eq', symbol: '=', label: 'On selected date' },
            ];
            const workorderChoiceFilters = workorderHeads.flatMap(head => [...head.querySelectorAll('[data-workorder-choice]')]).map((trigger) => {
                const menu = document.getElementById(trigger.getAttribute('aria-controls'));
                return {
                    key: trigger.dataset.workorderChoice,
                    trigger,
                    menu,
                    checkboxes: Array.from(menu.querySelectorAll('input[type="checkbox"]')),
                    count: trigger.querySelector('[data-choice-count]'),
                    clear: menu.querySelector('[data-clear-choice]'),
                };
            });
            const salesReportRows = document.getElementById('marketingSalesReportRows');
            const salesReportCompany = document.getElementById('marketingSalesReportCompany');
            const salesReportWarning = document.getElementById('marketingSalesReportWarning');
            const salesReportNote = document.getElementById('marketingSalesReportNote');
            const salesReportModeInputs = document.querySelectorAll('input[name="marketingSalesReportMode"]');
            const salesReportAircraftWrap = document.getElementById('marketingSalesReportAircraftWrap');
            const salesReportAircraft = document.getElementById('marketingSalesReportAircraft');
            const salesReportComponentWrap = document.getElementById('marketingSalesReportComponentWrap');
            const salesReportComponent = document.getElementById('marketingSalesReportComponent');
            const salesReportDateFrom = document.getElementById('marketingSalesDateFrom');
            const salesReportDateTo = document.getElementById('marketingSalesDateTo');
            const salesReportRefresh = document.getElementById('marketingSalesReportRefresh');
            const salesReportPrint = document.getElementById('marketingSalesReportPrint');
            const workorderSalesModalEl = document.getElementById('marketingWorkorderSalesModal');
            const workorderSalesForm = document.getElementById('marketingWorkorderSalesForm');
            const workorderSalesDateInputs = workorderSalesForm
                ? Array.from(workorderSalesForm.querySelectorAll('input[data-project-date]'))
                : [];
            const workorderSalesTitle = document.getElementById('marketingWorkorderSalesTitle');
            const workorderSalesSubmit = workorderSalesForm.querySelector('[type="submit"]');
            const workorderSalesApprovalDate = workorderSalesForm.elements.approve_date;
            const workorderSalesEditors = new Map(Array.from(workorderSalesForm.querySelectorAll('[data-marketing-sales-field]'),
                editor => [editor.dataset.marketingSalesField, editor]));
            const approvalEditor = document.getElementById('marketingApprovalEditor');
            const approvalForm = document.getElementById('marketingApprovalForm');
            const approvalInput = document.getElementById('marketingApprovalDate');
            const approvalClear = document.getElementById('marketingApprovalClear');
            const approvalClose = document.getElementById('marketingApprovalClose');
            const approvalTitle = document.getElementById('marketingApprovalTitle');
            const approvalSubmit = approvalForm.querySelector('[type="submit"]');
            let approvalTrigger = null;
            let approvalPosition = null;
            let approvalWorkorder = null;
            let approvalSaving = false;
            const mediaModalEl = document.getElementById('marketingMediaModal');
            const mediaDialogEl = mediaModalEl?.querySelector('.modal-dialog');
            const mediaDialogHeaderEl = mediaModalEl?.querySelector('.modal-header');
            const mediaDragHandles = Array.from(mediaModalEl?.querySelectorAll('[data-marketing-media-drag-handle]') || []);
            const mediaWoNumber = document.getElementById('marketingMediaWoNumber');
            const mediaBody = document.getElementById('marketingMediaBody');
            const marketingFileUploadForm = document.getElementById('marketingFileUploadForm');
            const marketingFileNotifyForm = document.getElementById('marketingFileNotifyForm');
            const marketingFileCategoryPrompt = document.getElementById('marketingFileCategoryPrompt');
            const marketingFileInput = document.getElementById('marketingFileInput');
            const marketingFileDropzone = document.getElementById('marketingFileDropzone');
            const marketingFileDropzoneStatus = document.getElementById('marketingFileDropzoneStatus');
            const marketingFileCategory = document.getElementById('marketingFileCategory');
            const marketingUploadCategory = document.getElementById('marketingUploadCategory');
            const marketingFilesContent = document.getElementById('marketingFilesContent');
            const marketingFilePreviewSize = document.getElementById('marketingFilePreviewSize');
            const marketingFilePreviewSizeValue = document.getElementById('marketingFilePreviewSizeValue');
            const marketingPendingFileNames = document.getElementById('marketingPendingFileNames');
            const marketingPendingFileCount = document.getElementById('marketingPendingFileCount');
            const marketingUploadedFileNames = document.getElementById('marketingUploadedFileNames');
            const marketingUploadedFileCount = document.getElementById('marketingUploadedFileCount');
            const marketingFileRecipientSearch = document.getElementById('marketingFileRecipientSearch');
            const marketingFileRecipients = document.getElementById('marketingFileRecipients');
            const marketingFileRecipientCount = document.getElementById('marketingFileRecipientCount');
            const marketingFileNoRecipients = document.getElementById('marketingFileNoRecipients');
            const marketingFileSendEmail = document.getElementById('marketingFileSendEmail');
            const marketingCancelFileBatch = document.getElementById('marketingCancelFileBatch');
            const marketingRetryFileBatch = document.getElementById('marketingRetryFileBatch');
            const marketingSkipFileNotify = document.getElementById('marketingSkipFileNotify');
            const marketingNotifyFiles = document.getElementById('marketingNotifyFiles');
            const marketingManagerFilesList = document.getElementById('marketingManagerFilesList');
            const marketingFilePreviewSteps = [80, 128, 192, 256, 320];
            let marketingPreviewSizeChanged = false;
            let marketingPendingFiles = [];
            let marketingUploadedFiles = [];
            const companySearchClear = document.getElementById('marketingSearchClear');
            const filterEls = {
                q: document.getElementById('marketingSearch'),
                lifecycle_status: document.getElementById('marketingLifecycle'),
                country_id: document.getElementById('marketingCountry'),
                company_type_id: document.getElementById('marketingCompanyType'),
                segment_id: document.getElementById('marketingSegment'),
                plane_id: document.getElementById('marketingAircraft'),
                follow_up: document.getElementById('marketingFollowUp'),
            };

            let state = {
                companyDirectory: new Map(),
                companyDirectoryLoaded: false,
                selectedId: null,
                selectedCustomer: null,
                switchingCustomer: false,
                activeTab: defaultTab,
                customerTab: defaultTab,
                workordersScope: null,
                workordersPage: 1,
                workordersHasMore: false,
                workordersLoaded: false,
                workordersLoading: false,
                workordersRequestController: null,
                workordersRequestSeq: 0,
                workordersById: new Map(),
                editingWorkorder: null,
                salesReportLoaded: false,
                salesReportLoading: false,
                salesReportRequestSeq: 0,
                salesReportMode: 'customer',
                activeAddressCategory: addressCategoryKeys[0] || '',
                addressDrafts: [],
                contactDraftOpen: false,
                activeWorkorderFiles: null,
            };
            let overviewTextareaHeights = {};
            let marketingMediaDrag = null;
            let overviewTextareaHeightsRestored = false;
            const citySuggestionTimers = new WeakMap();
            let overviewTextareaHeightsSaveTimer = null;
            let applyingOverviewTextareaHeights = false;
            let unsavedPromptPromise = null;
            const unsavedChangesMessage = 'You have unsaved changes. Continue without saving?';

            const loadingDotsHtml = '<span class="marketing-loading-dots"><span></span><span></span><span></span></span>';

            function loadingHtml(label = 'Loading') {
                return `${escapeHtml(label)}${loadingDotsHtml}`;
            }

            function urlFor(template, id) {
                return template.replace('__ID__', encodeURIComponent(String(id)));
            }

            function escapeHtml(value) {
                return String(value ?? '')
                    .replaceAll('&', '&amp;')
                    .replaceAll('<', '&lt;')
                    .replaceAll('>', '&gt;')
                    .replaceAll('"', '&quot;')
                    .replaceAll("'", '&#039;');
            }

            function slugForAttribute(value) {
                return String(value ?? '')
                    .trim()
                    .toLowerCase()
                    .replace(/[^a-z0-9_-]+/g, '-')
                    .replace(/^-+|-+$/g, '') || 'group';
            }

            function notify(message, type = 'success') {
                window.showNotification?.(escapeHtml(message), type);
            }

            function disableAutocomplete(root = document) {
                root.querySelectorAll('form, input, select, textarea').forEach((el) => {
                    el.setAttribute('autocomplete', 'off');
                });

                root.querySelectorAll('input:not([type="checkbox"]):not([type="radio"]), textarea').forEach((el) => {
                    const type = String(el.getAttribute('type') || (el.tagName === 'TEXTAREA' ? 'textarea' : 'text')).toLowerCase();
                    const fieldName = String(el.getAttribute('name') || el.id || '').toLowerCase();
                    const hasDatalist = el.matches('input[list]');
                    const supportsWritingAssist = !['date', 'email', 'hidden', 'number', 'password', 'search', 'tel', 'url'].includes(type)
                        && !el.matches('[data-project-date]')
                        && !fieldName.includes('email')
                        && !fieldName.includes('phone')
                        && !fieldName.includes('alpha2')
                        && !fieldName.includes('amount')
                        && !fieldName.includes('awb');

                    el.setAttribute('autocomplete', hasDatalist ? 'off' : 'new-password');
                    el.setAttribute('autocorrect', supportsWritingAssist ? 'on' : 'off');
                    el.setAttribute('autocapitalize', supportsWritingAssist ? (el.tagName === 'TEXTAREA' ? 'sentences' : 'words') : 'off');
                    el.setAttribute('spellcheck', supportsWritingAssist ? 'true' : 'false');

                    if (!el.matches('[readonly]') && !el.matches('[type="date"], [type="search"], [data-project-date]')) {
                        el.setAttribute('readonly', 'readonly');
                        el.dataset.autofillReadonly = '1';
                    }
                });
            }

            function unlockAutofillBlockedField(target) {
                const el = target?.closest?.('input[data-autofill-readonly="1"], textarea[data-autofill-readonly="1"]');
                if (!el) return;

                el.removeAttribute('readonly');
                delete el.dataset.autofillReadonly;
            }

            function isMarketingAutofillScope(target) {
                return !!target?.closest?.('[data-marketing-page], #marketingCreateModal, #marketingWorkorderSalesModal');
            }

            async function requestJson(url, options = {}) {
                const response = await fetch(url, {
                    ...options,
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'X-Requested-With': 'XMLHttpRequest',
                        ...(options.headers || {}),
                    },
                    spinner: false,
                });

                const data = await response.json().catch(() => ({}));

                if (!response.ok) {
                    const message = data.message || Object.values(data.errors || {}).flat().join(' ') || `HTTP ${response.status}`;
                    throw new Error(message);
                }

                return data;
            }

            async function requestFormData(url, formData, method = 'POST') {
                const response = await fetch(url, {
                    method,
                    body: formData,
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    spinner: false,
                });

                const data = await response.json().catch(() => ({}));
                if (!response.ok) {
                    const message = data.message || Object.values(data.errors || {}).flat().join(' ') || `HTTP ${response.status}`;
                    throw new Error(message);
                }

                return data;
            }

            function formDataObject(form) {
                const data = {};

                const appendValue = (key, value) => {
                    if (key.endsWith('[]')) {
                        const cleanKey = key.slice(0, -2);
                        data[cleanKey] = data[cleanKey] || [];
                        if (String(value) !== '') data[cleanKey].push(value);
                        return;
                    }

                    data[key] = value === '' ? null : value;
                };

                if (form?.tagName === 'FORM') {
                    const fd = new FormData(form);
                    fd.forEach((value, key) => appendValue(key, value));
                } else {
                    form?.querySelectorAll?.('input[name], select[name], textarea[name]')?.forEach((field) => {
                        if (field.type === 'checkbox') {
                            data[field.name] = field.checked ? 1 : 0;
                            return;
                        }

                        if (field.multiple) {
                            const key = field.name.replace(/\[\]$/, '');
                            data[key] = Array.from(field.selectedOptions).map((option) => option.value);
                            return;
                        }

                        appendValue(field.name, field.value);
                    });
                }

                form?.querySelectorAll?.('input[type="checkbox"][name]')?.forEach((input) => {
                    data[input.name] = input.checked ? 1 : 0;
                });

                form?.querySelectorAll?.('select[multiple][name]')?.forEach((select) => {
                    const key = select.name.replace(/\[\]$/, '');
                    data[key] = Array.from(select.selectedOptions).map((option) => option.value);
                });

                if (form === profileForm) {
                    data.address_categories = addressCategoriesForSubmit();
                } else if (form === createForm) {
                    data.address_categories = addressCategoriesFromForm(createForm);
                }

                return data;
            }

            function formStateSignature(form) {
                const data = formDataObject(form);

                if (form === profileForm) {
                    profileAddressFieldNames.forEach((key) => delete data[key]);
                }

                return JSON.stringify(data);
            }

            function setSaveButtonDirty(form, dirty) {
                const button = form?.querySelector?.('[data-save-button]');
                if (!button) return;
                if (button.classList.contains('is-saving')) return;

                button.classList.toggle('is-dirty', dirty);
                button.title = dirty ? 'Unsaved changes' : 'Save';
                const icon = button.querySelector('[data-save-icon]');
                if (icon) icon.className = dirty ? 'bi bi-exclamation-lg' : 'bi bi-check-lg';
            }

            function setSaveButtonSaving(form, saving) {
                const button = form?.querySelector?.('[data-save-button]');
                if (!button) return;

                button.classList.toggle('is-saving', saving);
                button.disabled = saving;
                button.setAttribute('aria-busy', saving ? 'true' : 'false');

                const icon = button.querySelector('[data-save-icon]');
                if (icon && saving) {
                    icon.className = 'spinner-border spinner-border-sm';
                }

                if (!saving) refreshFormDirtyState(form);
            }

            function markFormClean(form) {
                if (!form?.querySelector?.('[data-save-button]')) return;

                form.dataset.cleanState = formStateSignature(form);
                setSaveButtonDirty(form, false);
            }

            function refreshFormDirtyState(form) {
                if (!form?.querySelector?.('[data-save-button]')) return;

                const cleanState = form.dataset.cleanState;
                setSaveButtonDirty(form, !!cleanState && formStateSignature(form) !== cleanState);
            }

            function hasUnsavedChanges() {
                return Boolean(document.querySelector('[data-marketing-page] .marketing-save-button.is-dirty'));
            }

            function confirmMarketingAction(options) {
                if (typeof window.confirmDialog !== 'function' || !window.bootstrap?.Modal) {
                    notify('Confirmation is unavailable. Reload the page and try again.', 'error');
                    return Promise.resolve(false);
                }

                return window.confirmDialog(options);
            }

            function setupEstimateEmailSettings() {
                const modal = document.getElementById('marketingEstimateEmailSettingsModal');
                const form = document.getElementById('marketingEstimateEmailSettingsForm');
                const settingsButton = document.getElementById('marketingEstimateEmailSettingsButton');
                const fields = form.querySelector('fieldset');
                const recipients = form.elements.marketing_wo_estimate_email_recipients;
                const sendImmediately = form.elements.send_immediately;
                const repeatDays = form.elements.repeat_every_days;
                const repeatEnabled = form.elements.repeat_enabled;
                const inputs = Array.from(fields.querySelectorAll('[name]'));
                const eventButtons = Array.from(fields.querySelectorAll('[data-estimate-email-event]'));
                const dateOnly = fields.querySelectorAll('[data-estimate-date-only]');
                const openOnly = fields.querySelectorAll('[data-estimate-open-only]');
                const save = form.querySelector('[type="submit"]');
                const previewButton = document.getElementById('marketingEstimateEmailPreviewButton');
                const editor = document.getElementById('marketingEstimateEmailEditor');
                const preview = document.getElementById('marketingEstimateEmailPreview');
                const previewSubject = document.getElementById('marketingEstimateEmailPreviewSubject');
                const previewBody = document.getElementById('marketingEstimateEmailPreviewBody');
                const valueOf = (input) => input.type === 'checkbox' ? input.checked : input.value;
                const values = () => Object.fromEntries(inputs.map(input => [input.name, valueOf(input)]));
                const setValues = (state) => inputs.forEach(input => {
                    if (input.type === 'checkbox') {
                        input.checked = state[input.name];
                    } else {
                        input.value = state[input.name];
                    }
                });
                const openReminder = @json($woEstimateOpenReminder);
                const saved = {
                    estimate_date_entered: values(),
                    estimate_not_sent: {
                        marketing_wo_estimate_email_recipients: openReminder.emails.join('\n'),
                        send_immediately: false,
                        repeat_every_days: String(openReminder.days),
                        repeat_enabled: false,
                        subject_template: openReminder.subject_template,
                        body_template: openReminder.body_template,
                    },
                };
                let activeEvent = 'estimate_date_entered';
                let saving = false;
                let confirmingClose = false;
                let openingAnimation;
                let closingAnimation;
                let previewRequest;
                let templateField = form.elements.body_template;
                document.body.appendChild(modal);

                const isOpenReminder = () => activeEvent === 'estimate_not_sent';
                const isDirty = () => inputs.some(input => valueOf(input) !== saved[activeEvent][input.name]);
                const canAnimate = () => !!form.animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                const gearFrame = (opacity) => {
                    const anchor = settingsButton.getBoundingClientRect();
                    const card = form.getBoundingClientRect();
                    return {
                        transform: 'translate(' + (anchor.left - card.left) + 'px, ' + (anchor.top - card.top) + 'px) '
                            + 'scale(' + (anchor.width / card.width) + ', ' + (anchor.height / card.height) + ')',
                        opacity,
                    };
                };
                const refreshSave = () => {
                    repeatEnabled.disabled = isOpenReminder() || repeatDays.valueAsNumber === 0;
                    if (repeatEnabled.disabled) repeatEnabled.checked = false;

                    const dirty = isDirty();
                    save.classList.toggle('btn-warning', dirty);
                    save.classList.toggle('btn-primary', !dirty);
                    save.disabled = saving || !dirty;
                };
                form.addEventListener('input', refreshSave);
                editor.addEventListener('focusin', (event) => {
                    if (event.target.matches('[name="subject_template"], [name="body_template"]')) {
                        templateField = event.target;
                    }
                });
                editor.addEventListener('click', (event) => {
                    const button = event.target.closest('[data-email-variable]');
                    if (!button) return;

                    const variable = button.dataset.emailVariable;
                    const { selectionStart, selectionEnd, value, maxLength } = templateField;
                    if (value.length - (selectionEnd - selectionStart) + variable.length > maxLength) {
                        notify('This variable would exceed the field limit.', 'error');
                        return;
                    }

                    templateField.setRangeText(variable, selectionStart, selectionEnd, 'end');
                    templateField.focus();
                    templateField.dispatchEvent(new Event('input', { bubbles: true }));
                });

                const showPreview = (visible) => {
                    const label = visible ? 'Back to template' : 'Preview email';
                    preview.hidden = !visible;
                    editor.hidden = visible;
                    previewButton.title = label;
                    previewButton.setAttribute('aria-label', label);
                    previewButton.setAttribute('aria-expanded', String(visible));
                    previewButton.querySelector('i').className = visible ? 'bi bi-pencil' : 'bi bi-file-earmark-text';
                };

                eventButtons.forEach(button => button.addEventListener('click', async () => {
                    const selection = button.dataset.estimateEmailEvent;
                    if (selection === activeEvent || saving || confirmingClose) return;
                    if (isDirty()) {
                        confirmingClose = true;
                        const discard = await confirmMarketingAction({
                            title: 'Unsaved changes',
                            message: 'Discard changes before switching email events?',
                            okText: 'Discard changes',
                            cancelText: 'Keep editing',
                            danger: true,
                        }).finally(() => {
                            confirmingClose = false;
                        });
                        if (discard !== true) return;
                    }

                    previewRequest?.abort();
                    showPreview(false);
                    activeEvent = selection;
                    setValues(saved[activeEvent]);
                    saved[activeEvent] = values();
                    templateField = form.elements.body_template;
                    dateOnly.forEach(element => element.hidden = isOpenReminder());
                    openOnly.forEach(element => element.hidden = !isOpenReminder());
                    repeatDays.min = isOpenReminder() ? '1' : '0';
                    repeatDays.setAttribute('aria-describedby', isOpenReminder() ? 'marketingEstimateOpenHelp' : 'marketingEstimateRepeatHelp');
                    eventButtons.forEach(eventButton => eventButton.setAttribute('aria-pressed', String(eventButton === button)));
                    refreshSave();
                    button.focus();
                }));

                previewBody.addEventListener('click', (event) => {
                    if (event.target.closest('a')) event.preventDefault();
                });
                previewButton.addEventListener('click', async () => {
                    if (!preview.hidden) {
                        showPreview(false);
                        form.elements.subject_template.focus();
                        return;
                    }

                    const request = new AbortController();
                    previewRequest = request;
                    previewButton.disabled = true;
                    previewButton.setAttribute('aria-busy', 'true');
                    try {
                        const { subject_template, body_template, repeat_every_days } = values();
                        const result = await requestJson(previewButton.dataset.previewUrl, {
                            method: 'POST',
                            body: JSON.stringify({ event: activeEvent, subject_template, body_template, repeat_every_days }),
                            signal: request.signal,
                        });
                        if (request.signal.aborted) return;

                        previewSubject.textContent = result.subject;
                        // The email view escapes the draft text before rendering HTML.
                        previewBody.innerHTML = result.html;
                        showPreview(true);
                        previewSubject.focus();
                    } catch (error) {
                        if (!request.signal.aborted) notify(error.message || 'Unable to preview email.', 'error');
                    } finally {
                        if (previewRequest === request) {
                            previewRequest = null;
                            previewButton.disabled = false;
                            previewButton.removeAttribute('aria-busy');
                        }
                    }
                });

                modal.addEventListener('show.bs.modal', () => {
                    modal.classList.toggle('is-opening', canAnimate());
                });
                modal.addEventListener('shown.bs.modal', () => {
                    if (modal.classList.contains('is-opening')) {
                        openingAnimation = form.animate([
                            gearFrame(.25),
                            { transform: 'none', opacity: 1 },
                        ], { duration: 300, easing: 'cubic-bezier(.18,.8,.25,1)' });
                        modal.classList.remove('is-opening');
                    }
                    recipients.focus({ preventScroll: true });
                });
                modal.addEventListener('hidden.bs.modal', () => {
                    previewRequest?.abort();
                    showPreview(false);
                    templateField = form.elements.body_template;
                    openingAnimation?.cancel();
                    closingAnimation?.cancel();
                    closingAnimation = null;
                    form.inert = false;
                });

                modal.addEventListener('hide.bs.modal', async (event) => {
                    if (closingAnimation?.playState === 'finished') return;
                    if (saving || confirmingClose || closingAnimation) {
                        event.preventDefault();
                        return;
                    }
                    if (!isDirty()) {
                        previewRequest?.abort();
                        if (!canAnimate()) return;

                        event.preventDefault();
                        const style = getComputedStyle(form);
                        const current = { transform: style.transform, opacity: Number(style.opacity) };
                        openingAnimation?.cancel();
                        form.inert = true;
                        modal.focus({ preventScroll: true });
                        closingAnimation = form.animate([current, gearFrame(0)], {
                            duration: 260, easing: 'cubic-bezier(.75,0,.82,.2)', fill: 'forwards',
                        });
                        closingAnimation.onfinish = () => bootstrap.Modal.getInstance(modal).hide();
                        return;
                    }

                    event.preventDefault();
                    confirmingClose = true;
                    const choice = await confirmMarketingAction({
                        title: 'Unsaved changes',
                        message: 'Save changes to this email event before closing?',
                        okText: 'Save and close',
                        discardText: 'Close without saving',
                        cancelText: 'Keep editing',
                    }).finally(() => {
                        confirmingClose = false;
                    });
                    if (choice === 'discard') {
                        setValues(saved[activeEvent]);
                        refreshSave();
                        bootstrap.Modal.getInstance(modal).hide();
                    } else if (choice === true) {
                        form.requestSubmit();
                    }
                });

                form.addEventListener('submit', async (event) => {
                    event.preventDefault();
                    if (saving || confirmingClose || !isDirty()) return;

                    const data = { event: activeEvent, ...values() };
                    saving = true;
                    fields.disabled = true;
                    refreshSave();
                    modal.focus();
                    try {
                        const result = await requestJson(form.action, { method: 'PATCH', body: JSON.stringify(data) });
                        setValues(result);
                        saved[activeEvent] = values();
                        notify('Email settings saved.');
                    } catch (error) {
                        notify(error.message || 'Unable to save email settings.', 'error');
                        return;
                    } finally {
                        saving = false;
                        fields.disabled = false;
                        refreshSave();
                        if (isDirty()) recipients.focus();
                    }
                    bootstrap.Modal.getInstance(modal).hide();
                });
            }

            function confirmDiscardUnsavedChanges() {
                if (!hasUnsavedChanges()) return Promise.resolve(true);
                if (unsavedPromptPromise) return unsavedPromptPromise;

                unsavedPromptPromise = confirmMarketingAction({
                    title: 'Unsaved changes',
                    message: unsavedChangesMessage,
                    okText: 'Discard changes',
                    cancelText: 'Keep editing',
                    danger: true,
                }).finally(() => {
                    unsavedPromptPromise = null;
                });

                return unsavedPromptPromise;
            }

            function handleDirtyFieldChange(event) {
                const form = event.target.closest('#marketingProfileForm, .js-contact-row');
                if (form) refreshFormDirtyState(form);
            }

            function currentFilters() {
                return Object.fromEntries(Object.entries(filterEls).map(([key, el]) => [key, el.value || '']).filter(([, value]) => value !== ''));
            }

            function setFilters(filters) {
                Object.entries(filterEls).forEach(([key, el]) => {
                    setSelectValue(el, filters?.[key] || '');
                });
                updateFilterStates();
            }

            function updateFilterStates() {
                companySearchClear.hidden = !filterEls.q.value;
                Object.values(filterEls).forEach((el) => {
                    const isActive = String(el.value || '') !== '';
                    const filter = el.closest('.marketing-filter');

                    filter?.classList.toggle('is-active', isActive);
                    filter?.classList.toggle('has-clear', isActive && el.tagName === 'SELECT');
                });
            }

            function initFilterClearButtons() {
                Object.values(filterEls).forEach((el) => {
                    if (el.tagName !== 'SELECT') return;

                    const filter = el.closest('.marketing-filter');
                    if (!filter || filter.querySelector('.marketing-filter-clear')) return;

                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'marketing-filter-clear';
                    button.innerHTML = '<i class="bi bi-x-lg"></i>';
                    button.title = 'Clear filter';
                    button.setAttribute('aria-label', 'Clear filter');

                    button.addEventListener('click', (event) => {
                        event.preventDefault();
                        event.stopPropagation();

                        setSelectValue(el, '');
                        applyCompanyFilterChange();
                    });

                    filter.appendChild(button);
                });

                updateFilterStates();
            }

            function currentWorkorderFilters(includeEmptyDateOperators = false) {
                const filters = {};
                const search = String(workordersSearch?.value || '').trim();

                if (workordersOnlyActive.checked) filters.only_active = 1;

                if (search !== '') {
                    filters.wo_q = search;
                }

                workorderFilterInputs.forEach((input) => {
                    if (!workorderTable.contains(input)) return;
                    const key = input.dataset.workorderFilter;
                    const value = String(input.value || '').trim();
                    if (value !== '') filters[`wo_${key}`] = value;
                    const comparison = input.closest('.marketing-workorder-date-filter')?.querySelector('button');
                    const operator = comparison?.dataset.workorderDateOperator;
                    if (operator && (value || (includeEmptyDateOperators && operator !== 'lt'))) {
                        filters[`wo_${key}_op`] = operator;
                    }
                });

                workorderChoiceFilters.forEach(({ key, trigger, checkboxes }) => {
                    if (!workorderTable.contains(trigger)) return;
                    const selected = checkboxes.filter(input => input.checked).map(input => input.value);
                    if (selected.length) filters[`wo_${key}`] = selected.join(',');
                });

                return filters;
            }

            function setWorkorderDateOperator(button, comparison) {
                const input = button.closest('.marketing-workorder-date-filter').querySelector('input');
                button.dataset.workorderDateOperator = comparison.key;
                button.textContent = comparison.symbol;
                button.title = comparison.label;
                button.setAttribute('aria-label', `${input.getAttribute('aria-label')}: ${comparison.label}`);
            }

            function setWorkorderSalesDateValue(input, value) {
                if (!input) return;

                input.value = value || '';
                const picker = input._projectDatePicker || input._flatpickr;
                picker?.setDate(input.value || null, false);
            }

            function applyWorkorderFilters(filters) {
                workordersSearch.value = filters.wo_q ?? '';
                workorderFilterInputs.forEach(input => {
                    if (!workorderTable.contains(input)) return;
                    const key = `wo_${input.dataset.workorderFilter}`;
                    const value = filters[key] ?? '';
                    const button = input.closest('.marketing-workorder-date-filter')?.querySelector('button');
                    if (button) {
                        const comparison = workorderDateComparisons.find(operator => operator.key === filters[`${key}_op`]);
                        setWorkorderDateOperator(button, comparison ?? workorderDateComparisons[0]);
                        setWorkorderSalesDateValue(input, value);
                    } else {
                        input.value = value;
                    }
                });
                workorderChoiceFilters.forEach(({ key, trigger, checkboxes }) => {
                    if (!workorderTable.contains(trigger)) return;
                    const selected = new Set(String(filters[`wo_${key}`] ?? '').split(','));
                    checkboxes.forEach(input => { input.checked = selected.has(input.value); });
                });
            }

            function workorderFilterView(workordersScope) {
                return workordersScope === allWorkordersTab ? 'all' : 'customer';
            }

            function normalizeWorkorderColumnOrder(savedOrder) {
                const saved = Array.isArray(savedOrder) ? savedOrder : [];
                const movable = saved.filter(key => movableWorkorderColumns.includes(key));
                const order = [fixedWorkorderColumn, ...new Set([...movable, ...movableWorkorderColumns])];
                if (!movable.includes('invoice_paid')) {
                    order.splice(order.indexOf('invoice_paid'), 1);
                    order.splice(order.indexOf('invoice_date') + 1, 0, 'invoice_paid');
                }
                return order;
            }

            function applyWorkorderColumnSettings(settings) {
                const order = normalizeWorkorderColumnOrder(Array.isArray(settings) ? settings : settings?.order);
                const hidden = new Set((Array.isArray(settings?.hidden) ? settings.hidden : [])
                    .filter(key => movableWorkorderColumns.includes(key)));
                const reordered = order.some((key, index) => key !== workorderColumnOrder[index]);
                if (!reordered && hidden.size === hiddenWorkorderColumns.size
                    && [...hidden].every(key => hiddenWorkorderColumns.has(key))) return;

                const indices = order.slice(1).map(key => workorderColumnOrder.indexOf(key));
                const rows = [...allWorkordersHead.rows];
                const mounted = state.workordersScope === allWorkordersTab;
                if (mounted) {
                    rows.push(...workordersRows.querySelectorAll('tr[data-workorder-id]'));
                }
                for (const row of rows) {
                    if (reordered) {
                        const cells = [...row.cells];
                        row.append(...indices.map(index => cells[index]));
                    }
                    order.forEach((key, index) => { row.cells[index].hidden = hidden.has(key); });
                }
                if (mounted) {
                    const statusCell = workordersRows.querySelector('tr:not([data-workorder-id]) > td');
                    if (statusCell) statusCell.colSpan = order.length - hidden.size;
                }
                workorderColumnOrder = order;
                hiddenWorkorderColumns = hidden;
            }

            function initWorkorderColumnSettings() {
                const modal = document.getElementById('marketingWorkorderColumnsModal');
                const form = document.getElementById('marketingWorkorderColumnsForm');
                const list = document.getElementById('marketingWorkorderColumnList');
                const reset = document.getElementById('marketingWorkorderColumnsReset');
                const save = document.getElementById('marketingWorkorderColumnsSave');
                const errorMessage = document.getElementById('marketingWorkorderColumnsError');
                let draggedItem = null;
                let dropTarget = null;

                function renderColumnList(order, hidden = new Set()) {
                    list.innerHTML = order.map(key => {
                        const label = escapeHtml(workorderColumnLabels.get(key));
                        const fixed = key === fixedWorkorderColumn;
                        const handle = fixed
                            ? '<i class="bi bi-lock text-muted" role="img" aria-label="Fixed first column"></i>'
                            : `<button type="button" class="btn btn-link text-muted p-0" data-reorder-column draggable="true"
                                      aria-label="Reorder ${label} with Up and Down" title="Drag or use Up and Down">
                                   <i class="bi bi-grip-vertical" aria-hidden="true"></i>
                               </button>`;
                        return `<li class="list-group-item d-flex align-items-center gap-3 py-2" data-column="${key}" ${fixed ? '' : 'draggable="true"'}>
                            ${handle}
                            <span>${label}</span>
                            <input class="form-check-input ms-auto mt-0 me-2" type="checkbox" data-column-visible aria-label="Show ${label}"
                                   ${hidden.has(key) ? '' : 'checked'} ${fixed ? 'disabled' : ''}>
                        </li>`;
                    }).join('');
                    list.parentElement.scrollTop = 0;
                }

                function moveColumn(item, target) {
                    if (item.compareDocumentPosition(target) & Node.DOCUMENT_POSITION_FOLLOWING) {
                        target.after(item);
                    } else {
                        target.before(item);
                    }
                }

                function highlightDropTarget(target) {
                    if (dropTarget === target) return;
                    dropTarget?.classList.remove('is-drop-target');
                    dropTarget = target;
                    dropTarget?.classList.add('is-drop-target');
                }

                modal.addEventListener('show.bs.modal', () => {
                    errorMessage.hidden = true;
                    renderColumnList(workorderColumnOrder, hiddenWorkorderColumns);
                });
                modal.addEventListener('hide.bs.modal', event => {
                    if (save.disabled) event.preventDefault();
                });
                reset.addEventListener('click', () => renderColumnList(defaultWorkorderColumnOrder));
                list.addEventListener('keydown', event => {
                    const button = event.target.closest('[data-reorder-column]');
                    if (!button || !['ArrowUp', 'ArrowDown'].includes(event.key)) return;
                    event.preventDefault();
                    const item = button.closest('li');
                    const target = event.key === 'ArrowUp' ? item.previousElementSibling : item.nextElementSibling;
                    if (!target?.draggable) return;
                    moveColumn(item, target);
                    button.focus();
                });

                list.addEventListener('dragstart', event => {
                    draggedItem = event.target.closest('li[draggable="true"]');
                    if (!draggedItem) return;
                    event.dataTransfer.setData('text/plain', draggedItem.dataset.column);
                    event.dataTransfer.effectAllowed = 'move';
                });
                list.addEventListener('dragover', event => {
                    const target = event.target.closest('li[draggable="true"]');
                    highlightDropTarget(draggedItem && target !== draggedItem ? target : null);
                    if (!dropTarget) return;
                    event.preventDefault();
                    event.dataTransfer.dropEffect = 'move';
                });
                list.addEventListener('drop', event => {
                    if (!draggedItem || !dropTarget) return;
                    event.preventDefault();
                    moveColumn(draggedItem, dropTarget);
                    draggedItem = null;
                    highlightDropTarget(null);
                });
                list.addEventListener('dragend', () => {
                    draggedItem = null;
                    highlightDropTarget(null);
                });

                form.addEventListener('submit', async event => {
                    event.preventDefault();
                    if (save.disabled) return;
                    const order = Array.from(list.children, item => item.dataset.column);
                    const hidden = [...list.querySelectorAll('[data-column-visible]:not(:checked)')]
                        .map(input => input.closest('li').dataset.column);
                    const settings = { order, hidden };
                    errorMessage.hidden = true;
                    save.disabled = true;
                    reset.disabled = true;
                    list.inert = true;
                    try {
                        const result = await requestJson(routes.saveUiSetting, {
                            method: 'POST',
                            keepalive: true,
                            body: JSON.stringify({ scope, key: workorderColumnOrderKey, value: settings }),
                        });
                        if (!result.ok) throw new Error();
                        applyWorkorderColumnSettings(settings);
                    } catch (_) {
                        errorMessage.textContent = 'Could not save the column settings. Try again.';
                        errorMessage.hidden = false;
                    } finally {
                        list.inert = false;
                        reset.disabled = false;
                        save.disabled = false;
                    }
                    if (errorMessage.hidden) bootstrap.Modal.getInstance(modal)?.hide();
                    else save.focus();
                });
            }

            function rememberWorkorderFilters() {
                const view = workorderFilterView(state.workordersScope);
                const filters = currentWorkorderFilters(true);
                delete filters.only_active;
                savedWorkorderFilters[view] = filters;
                return view;
            }

            const workorderFilterSaveQueues = { all: Promise.resolve(), customer: Promise.resolve() };

            function saveWorkorderFilters(view) {
                const filters = savedWorkorderFilters[view];
                workorderFilterSaveQueues[view] = workorderFilterSaveQueues[view].then(() => window.UserUiSettings?.set(
                    scope,
                    `workorders_filters_${view}`,
                    Object.keys(filters).length ? filters : null,
                    { keepalive: true, spinner: false }
                ));
            }

            function changeWorkorderFilters() {
                saveWorkorderFilters(rememberWorkorderFilters());
                reloadWorkordersForFilterChange();
            }

            function updateWorkorderFilterStates() {
                const hasSearch = String(workordersSearch?.value || '').trim() !== '';
                if (workordersSearchClear) workordersSearchClear.hidden = !hasSearch;
                workordersCustomerClear.hidden = !workordersCustomerFilter.value;

                workorderFilterInputs.forEach((input) => {
                    input.closest('th')?.classList.toggle('is-active', String(input.value || '').trim() !== '');
                });

                workorderChoiceFilters.forEach(({ trigger, checkboxes, count, clear }) => {
                    const selected = checkboxes.filter(input => input.checked).length;
                    trigger.classList.toggle('is-active', selected > 0);
                    if (trigger.classList.contains('form-select')) {
                        count.textContent = selected ? `${selected} selected` : 'All';
                    } else {
                        count.textContent = selected ? ` (${selected})` : '';
                    }
                    clear.disabled = selected === 0;
                });
                updateWorkorderFilterSummary();
            }

            function updateWorkorderFilterSummary() {
                const filters = currentWorkorderFilters(true);
                delete filters.only_active;
                const parts = [];
                function addFilter(name, value, operator = '') {
                    const label = document.createElement('span');
                    label.className = 'marketing-workorders-filter-name';
                    label.textContent = operator ? name : `${name}:`;
                    parts.push(' · ', label, operator ? ` ${operator} ${value}` : ` ${value}`);
                }
                if (filters.wo_q) addFilter('Search', filters.wo_q);

                workorderFilterInputs.forEach(input => {
                    if (!workorderTable.contains(input)) return;
                    const key = input.dataset.workorderFilter;
                    const value = filters[`wo_${key}`];
                    if (!value) return;

                    if (input === workordersCustomerFilter) {
                        addFilter('Customer', input.selectedOptions[0].textContent);
                        return;
                    }

                    const label = { estimate: 'WO Estimate', invoice: 'Invoiced' }[key]
                        || input.getAttribute('aria-label')?.replace(/ filter$/i, '')
                        || input.placeholder;
                    const comparison = workorderDateComparisons.find(({ key: operator }) => operator === filters[`wo_${key}_op`]);
                    addFilter(label, value, comparison?.symbol);
                });

                workorderChoiceFilters.forEach(({ key, trigger, checkboxes }) => {
                    if (!workorderTable.contains(trigger)) return;
                    const selected = checkboxes
                        .filter(input => input.checked)
                        .map(input => input.closest('label').textContent.trim());
                    if (selected.length) addFilter(key === 'stages' ? 'Stage' : 'Task', selected.join(', '));
                });

                const text = parts.map(part => typeof part === 'string' ? part : part.textContent).join('');
                if (text !== workordersFilterSummary.textContent) {
                    bootstrap.Tooltip.getInstance(workordersFilterSummary)?.hide();
                    workordersFilterSummary.replaceChildren(...parts);
                    workordersFilterSummary.tabIndex = parts.length ? 0 : -1;
                }
                workordersResetFilters.hidden = Object.keys(filters).length === 0;
            }

            let workorderClickDismissedPopup = false;

            function consumeWorkorderRowClick(event) {
                if (!workordersRows.contains(event.target)) return;

                workorderClickDismissedPopup = true;
                event.preventDefault();
                event.stopPropagation();
            }

            function initWorkorderChoiceFilters() {
                let activeFilter = null;
                let anchorScrollLeft = 0;

                function closeMenu() {
                    if (!activeFilter) return;

                    activeFilter.menu.classList.remove('show');
                    activeFilter.menu.hidden = true;
                    activeFilter.trigger.setAttribute('aria-expanded', 'false');
                    activeFilter = null;
                }

                workorderChoiceFilters.forEach((filter) => {
                    const { trigger, menu, checkboxes, clear } = filter;
                    document.body.append(menu);

                    trigger.addEventListener('click', () => {
                        const wasOpen = activeFilter === filter;
                        closeMenu();
                        if (wasOpen) return;

                        const anchor = trigger.getBoundingClientRect();
                        const below = window.innerHeight - anchor.bottom - 12;
                        const above = anchor.top - 12;
                        menu.style.maxHeight = `${Math.max(0, above, below)}px`;
                        menu.hidden = false;
                        menu.classList.add('show');
                        const { width, height } = menu.getBoundingClientRect();
                        const openBelow = height <= below || below >= above;
                        menu.style.left = `${Math.max(8, Math.min(anchor.left, window.innerWidth - width - 8))}px`;
                        menu.style.top = `${Math.max(8, openBelow ? anchor.bottom + 4 : anchor.top - height - 4)}px`;
                        trigger.setAttribute('aria-expanded', 'true');
                        activeFilter = filter;
                        anchorScrollLeft = workordersScroll.scrollLeft;
                        (checkboxes.find(input => input.checked) || checkboxes[0])?.focus({ preventScroll: true });
                    });

                    menu.addEventListener('change', changeWorkorderFilters);
                    clear.addEventListener('click', () => {
                        checkboxes.forEach(input => { input.checked = false; });
                        changeWorkorderFilters();
                        checkboxes[0]?.focus({ preventScroll: true });
                    });
                });

                document.addEventListener('click', (event) => {
                    if (!activeFilter || activeFilter.menu.contains(event.target) || activeFilter.trigger.contains(event.target)) return;

                    closeMenu();
                    consumeWorkorderRowClick(event);
                }, true);
                document.addEventListener('keydown', (event) => {
                    if (!activeFilter || event.key !== 'Escape') return;

                    event.preventDefault();
                    const trigger = activeFilter.trigger;
                    closeMenu();
                    trigger.focus({ preventScroll: true });
                });
                window.addEventListener('resize', closeMenu);
                detailBody.addEventListener('scroll', closeMenu);
                workordersScroll.addEventListener('scroll', () => {
                    if (workordersScroll.scrollLeft !== anchorScrollLeft) closeMenu();
                });
            }

            function clearWorkorderSearch() {
                if (!workordersSearch) return;

                workordersSearch.value = '';
                changeWorkorderFilters();
                workordersSearch.focus();
            }

            function reloadWorkordersForFilterChange() {
                updateWorkorderFilterStates();
                state.workordersLoaded = false;

                if (activeWorkordersScope() !== null) {
                    loadWorkorders(true);
                }
            }

            async function restoreActiveTab() {
                const requestedTab = initialParams.get('tab');
                const urlTab = initialFilesWorkorderNumber && requestedTab !== notificationsTab ? allWorkordersTab : requestedTab;
                let savedTab = defaultTab;
                let savedCompanyInfo = null;
                try {
                    savedTab = await window.UserUiSettings?.get(scope, tabKey, defaultTab);
                    const savedCustomerTab = await window.UserUiSettings?.get(scope, customerTabKey, defaultTab);
                    if (customerTabs.includes(savedCustomerTab)) state.customerTab = savedCustomerTab;
                    if (customerTabs.includes(savedTab)) state.customerTab = savedTab;
                    savedCompanyInfo = await window.UserUiSettings?.get(scope, companyInfoOpenKey);
                } catch (_) {}

                const hasExplicitTab = allowedTabs.includes(urlTab);
                await switchTab(hasExplicitTab ? urlTab : savedTab, false, { skipUnsavedCheck: true });
                if (urlTab === notificationsTab && (savedTab !== notificationsTab || savedCompanyInfo !== false)) {
                    saveSalesTabs({ [tabKey]: notificationsTab, [companyInfoOpenKey]: false });
                }
                if (hasExplicitTab) return false;
                return urlTab === companyInfoTab ? true : savedCompanyInfo;
            }

            function overviewTextareaEntries() {
                return Object.entries(overviewTextareaFields).filter(([, element]) => element instanceof HTMLElement);
            }

            function overviewTextareaMinHeight(element) {
                const minHeight = Number.parseFloat(window.getComputedStyle(element).minHeight);
                return Number.isFinite(minHeight) ? minHeight : 0;
            }

            function applyOverviewTextareaHeights() {
                applyingOverviewTextareaHeights = true;
                overviewTextareaEntries().forEach(([key, element]) => {
                    const savedHeight = Number(overviewTextareaHeights?.[key] || 0);

                    if (savedHeight > 0) {
                        const minHeight = Math.ceil(overviewTextareaMinHeight(element));
                        element.style.height = `${Math.max(Math.round(savedHeight), minHeight)}px`;
                    } else {
                        element.style.height = '';
                    }
                });

                window.requestAnimationFrame(() => {
                    applyingOverviewTextareaHeights = false;
                });
            }

            async function restoreOverviewTextareaHeights() {
                try {
                    const saved = await window.UserUiSettings?.get(scope, overviewTextareaHeightsKey, {});
                    overviewTextareaHeights = saved && typeof saved === 'object' ? saved : {};
                } catch (_) {
                    overviewTextareaHeights = {};
                } finally {
                    overviewTextareaHeightsRestored = true;
                    applyOverviewTextareaHeights();
                }
            }

            function currentOverviewTextareaHeights() {
                const nextHeights = { ...(overviewTextareaHeights || {}) };

                overviewTextareaEntries().forEach(([key, element]) => {
                    const renderedHeight = element.getBoundingClientRect().height;
                    if (renderedHeight <= 0) return;

                    nextHeights[key] = Math.round(Math.max(renderedHeight, overviewTextareaMinHeight(element)));
                });

                return nextHeights;
            }

            function scheduleOverviewTextareaHeightSave() {
                if (!overviewTextareaHeightsRestored || applyingOverviewTextareaHeights) return;

                window.clearTimeout(overviewTextareaHeightsSaveTimer);
                overviewTextareaHeightsSaveTimer = window.setTimeout(() => {
                    overviewTextareaHeights = currentOverviewTextareaHeights();
                    window.UserUiSettings?.set(scope, overviewTextareaHeightsKey, overviewTextareaHeights)?.catch(() => {});
                }, 220);
            }

            function initOverviewTextareaResizePersistence() {
                const entries = overviewTextareaEntries();
                if (!entries.length) return;

                if ('ResizeObserver' in window) {
                    const trackedElements = new Set(entries.map(([, element]) => element));
                    const observer = new ResizeObserver((resizeEntries) => {
                        if (resizeEntries.some((entry) => trackedElements.has(entry.target))) {
                            scheduleOverviewTextareaHeightSave();
                        }
                    });

                    entries.forEach(([, element]) => observer.observe(element));
                    return;
                }

                entries.forEach(([, element]) => {
                    element.addEventListener('mouseup', scheduleOverviewTextareaHeightSave);
                    element.addEventListener('keyup', scheduleOverviewTextareaHeightSave);
                });
            }

            function queryString(params) {
                const qs = new URLSearchParams();
                Object.entries(params).forEach(([key, value]) => {
                    if (value !== null && value !== undefined && String(value) !== '') qs.set(key, value);
                });
                return qs.toString();
            }

            function followUpBadge(customer) {
                const stateName = customer.follow_up_state || 'none';
                const label = customer.next_follow_up_at?.display || 'None';
                return `<span class="marketing-badge marketing-badge--${escapeHtml(stateName)}">${escapeHtml(label)}</span>`;
            }

            function lifecycleBadge(customer) {
                return `<span class="marketing-badge marketing-badge--${escapeHtml(customer.lifecycle_status || 'existing')}">${escapeHtml(customer.lifecycle_label || 'Existing')}</span>`;
            }

            function aircraftChips(customer) {
                const items = customer.aircraft || [];
                if (!items.length) return '<span class="text-muted">-</span>';

                const chips = items.slice(0, 4).map((item) => `<span class="marketing-chip" title="${escapeHtml(item.type)}">${escapeHtml(item.type)}</span>`).join('');
                const more = items.length > 4 ? `<span class="marketing-chip">+${items.length - 4}</span>` : '';

                return `<span class="marketing-chip-list">${chips}${more}</span>`;
            }

            function normalizeCompanySearchText(value) {
                return String(value ?? '').normalize('NFD').replace(/\p{M}/gu, '').trim().toLowerCase();
            }

            function companyMatchesSearch(company, search) {
                return !search || company.directory_filter.search_terms.some(term => term.includes(search));
            }

            function sortedCompanyDirectory() {
                return Array.from(state.companyDirectory.values())
                    .sort((first, second) => companyNameOrder.compare(first.name, second.name) || first.id - second.id);
            }

            function renderWorkordersCustomerOptions() {
                const selection = workordersCustomerFilter.value;
                workordersCustomerFilter.options.length = 1;
                workordersCustomerFilter.append(...sortedCompanyDirectory().map(company => new Option(company.name, company.id)));
                workordersCustomerFilter.value = selection;
                updateWorkorderFilterSummary();
            }

            function applyCompanyFilters() {
                if (!state.companyDirectoryLoaded) return;

                const filters = currentFilters();
                const search = normalizeCompanySearchText(filters.q);
                const countryAliases = companyCountryAliases[filters.country_id] ?? [];
                let visibleCount = 0;

                for (const row of rowsEl.rows) {
                    if (!row.dataset.customerId) continue;
                    const company = state.companyDirectory.get(Number(row.dataset.customerId));
                    const metadata = company.directory_filter;
                    const matches = companyMatchesSearch(company, search)
                        && (!filters.lifecycle_status || company.lifecycle_status === filters.lifecycle_status)
                        && (!filters.country_id || String(company.country_id) === filters.country_id
                            || (!company.country_id && countryAliases.includes(metadata.legacy_country)))
                        && (!filters.company_type_id || String(company.company_type_id) === filters.company_type_id)
                        && (!filters.segment_id || String(company.segment_id) === filters.segment_id)
                        && (!filters.plane_id || company.aircraft.some(aircraft => String(aircraft.id) === filters.plane_id))
                        && (!filters.follow_up || (metadata.has_profile && company.follow_up_state === filters.follow_up));
                    row.hidden = !matches;
                    if (matches) visibleCount += 1;
                }

                resultCount.textContent = String(visibleCount);
                companyListMessage.hidden = visibleCount > 0;
            }

            function applyCompanyFilterChange() {
                updateFilterStates();
                applyCompanyFilters();
                scheduleCompanyFilterSave();
            }

            function renderRows() {
                if (!state.companyDirectoryLoaded) return;

                rowsEl.innerHTML = sortedCompanyDirectory().map((customer) => {
                    const name = escapeHtml(customer.name);
                    const primary = customer.primary_contact;
                    const contactLabel = primary
                        ? [primary.full_name, primary.position].filter(Boolean).join(' / ')
                        : `${customer.contacts_count || 0} contacts`;

                    return `
<tr data-customer-id="${customer.id}" class="${Number(state.selectedId) === Number(customer.id) ? 'is-active' : ''}">
  <td><button type="button" class="marketing-name" title="${name}">${name}</button></td>
  <td>${lifecycleBadge(customer)}</td>
  <td title="${escapeHtml(customer.country)}">${escapeHtml(customer.country || '-')}</td>
  <td title="${escapeHtml(customer.company_type)}">${escapeHtml(customer.company_type || '-')}</td>
  <td title="${escapeHtml(customer.segment)}">${escapeHtml(customer.segment || '-')}</td>
  <td title="${escapeHtml(customer.aircraft_text)}">${aircraftChips(customer)}</td>
  <td title="${escapeHtml(contactLabel)}">${escapeHtml(contactLabel || '-')}</td>
  <td>${Number(customer.workorders_count || 0)}</td>
  <td>${followUpBadge(customer)}</td>
</tr>`;
                }).join('');
                rowsEl.append(companyListMessage);
                applyCompanyFilters();
            }

            async function loadCustomers() {
                loadState.innerHTML = loadingHtml('Loading');

                try {
                    const data = await requestJson(`${routes.customers}?directory=1`);
                    if (!Array.isArray(data.items) || data.pagination) {
                        throw new Error('Could not load the full company list.');
                    }
                    data.items.forEach((company) => {
                        if (!state.companyDirectory.has(Number(company.id))) updateRowCache(company);
                    });
                    state.companyDirectoryLoaded = true;
                    renderWorkordersCustomerOptions();
                    companyListMessage.cells[0].textContent = 'No companies found';
                    renderRows();
                } catch (error) {
                    const cell = companyListMessage.cells[0];
                    cell.classList.replace('text-muted', 'text-danger');
                    cell.textContent = error.message;
                } finally {
                    loadState.textContent = '';
                }
            }

            async function saveFilters() {
                try {
                    await window.UserUiSettings?.set(scope, filtersKey, currentFilters());
                } catch (_) {}
            }

            async function saveSelectedCustomer(id) {
                try {
                    await window.UserUiSettings?.set(scope, selectedCustomerKey, id ? String(id) : null);
                } catch (_) {}
            }

            async function restoreSelectedCustomerId() {
                const urlCustomerId = new URLSearchParams(window.location.search).get('customer');
                if (urlCustomerId) return urlCustomerId;

                try {
                    return await window.UserUiSettings?.get(scope, selectedCustomerKey, null);
                } catch (_) {
                    return null;
                }
            }

            function debounce(fn, wait) {
                let timer = null;
                return function (...args) {
                    clearTimeout(timer);
                    timer = setTimeout(() => fn.apply(this, args), wait);
                };
            }

            async function openCustomer(id, options = {}) {
                if (state.switchingCustomer) return false;
                if (String(id) === String(state.selectedId)) {
                    if (!options.keepCompanyInfo) await showActiveSection(options);
                    return true;
                }

                state.switchingCustomer = true;
                try {
                    if (!(await confirmDiscardUnsavedChanges())) return false;

                    if (state.activeTab !== allWorkordersTab) closeWorkorderApproval();
                    customerPicker.disabled = true;
                    customerLoading.hidden = false;
                    syncCustomerInteraction();
                    const data = await requestJson(urlFor(routes.showCustomer, id));

                    state.selectedId = data.customer.id;
                    state.selectedCustomer = data.customer;
                    if (state.salesReportMode === 'customer') {
                        state.salesReportLoaded = false;
                        state.salesReportLoading = false;
                        state.salesReportRequestSeq += 1;
                    }

                    const nextUrl = new URL(window.location.href);
                    nextUrl.searchParams.set('customer', data.customer.id);
                    window.history.replaceState({}, '', nextUrl.toString());
                    saveSelectedCustomer(data.customer.id);
                    updateRowCache(data.customer);
                    renderRows();
                    renderDetail();
                    renderCustomerDetails();
                    detailBody.scrollTop = 0;

                    if (options.keepCompanyInfo) {
                        loadActiveCustomerTab();
                    } else {
                        await showActiveSection(options);
                    }
                } catch (error) {
                    notify(error.message, 'error');
                    return false;
                } finally {
                    customerLoading.hidden = true;
                    customerPicker.disabled = false;
                    state.switchingCustomer = false;
                    syncCustomerInteraction();
                }

                return true;
            }

            function selectedAircraftIds(customer) {
                return (customer.aircraft || []).map((item) => String(item.id));
            }

            function setSelectMultiple(select, values) {
                const set = new Set((values || []).map(String));
                Array.from(select.options).forEach((option) => {
                    option.selected = set.has(String(option.value));
                });

                if (window.jQuery?.fn?.select2 && window.jQuery(select).data('select2')) {
                    window.jQuery(select).val(Array.from(set)).trigger('change.select2');
                }
            }

            function setSelectValue(select, value) {
                if (!select) return;

                select.value = value ? String(value) : '';

                if (window.jQuery?.fn?.select2 && window.jQuery(select).data('select2')) {
                    window.jQuery(select).val(select.value).trigger('change.select2');
                }
            }

            function resetEnhancedSelects(root) {
                root.querySelectorAll('select').forEach((select) => {
                    if (window.jQuery?.fn?.select2 && window.jQuery(select).data('select2')) {
                        window.jQuery(select).val(select.multiple ? [] : '').trigger('change.select2');
                    }
                });
            }

            function countrySelectForCity(select) {
                const selector = select?.dataset?.countrySelect || '';
                return selector ? document.querySelector(selector) : select?.closest('form')?.querySelector('[name="country_id"]');
            }

            function setCitySelectValue(select, value) {
                if (!select) return;

                const clean = value ? String(value) : '';
                if (select.tagName !== 'SELECT') {
                    select.value = clean;
                    return;
                }

                if (clean && !Array.from(select.options).some((option) => option.value === clean)) {
                    select.add(new Option(clean, clean, true, true));
                }

                setSelectValue(select, clean);
            }

            function cityDatalistForInput(input) {
                const listId = input?.getAttribute?.('list') || '';

                return listId ? document.getElementById(listId) : null;
            }

            function renderCitySuggestions(input, cities) {
                const datalist = cityDatalistForInput(input);
                if (!datalist) return;

                datalist.replaceChildren(...(cities || []).map((item) => {
                    const option = document.createElement('option');
                    option.value = item.text || item.id || '';

                    return option;
                }));
            }

            async function loadCitySuggestions(input) {
                if (!input || !input.isConnected) return;

                const params = new URLSearchParams();
                const q = String(input.value || '').trim();
                const countryId = countrySelectForCity(input)?.value || '';

                if (q !== '') params.set('q', q);
                if (countryId !== '') params.set('country_id', countryId);

                try {
                    const query = params.toString();
                    const data = await requestJson(query ? `${routes.cities}?${query}` : routes.cities);
                    renderCitySuggestions(input, data.results || []);
                } catch (error) {
                    renderCitySuggestions(input, []);
                }
            }

            function scheduleCitySuggestions(input, delay = 180) {
                const previous = citySuggestionTimers.get(input);
                if (previous) window.clearTimeout(previous);

                const timer = window.setTimeout(() => {
                    citySuggestionTimers.delete(input);
                    loadCitySuggestions(input);
                }, delay);

                citySuggestionTimers.set(input, timer);
            }

            function initMarketingCityInputs(root = document) {
                root.querySelectorAll('.marketing-city-input').forEach((input) => {
                    if (input.dataset.marketingCityInputReady === '1') return;

                    input.dataset.marketingCityInputReady = '1';
                    input.addEventListener('focus', () => scheduleCitySuggestions(input, 0));
                    input.addEventListener('input', () => scheduleCitySuggestions(input));

                    countrySelectForCity(input)?.addEventListener('change', () => {
                        scheduleCitySuggestions(input, 0);
                    });
                });
            }

            function ownValue(object, key, fallback = '') {
                if (object && Object.prototype.hasOwnProperty.call(object, key)) {
                    return object[key] ?? '';
                }

                return fallback ?? '';
            }

            function addressCategoryLabel(key) {
                return addressCategoryLabels[key] || key;
            }

            function addressDraftValue(object, key, fallback = '') {
                const value = ownValue(object, key, fallback);
                return value === null || typeof value === 'undefined' ? '' : String(value);
            }

            function normalizeAddressDraft(item, key, fallback = {}) {
                return {
                    key,
                    label: addressCategoryLabel(key),
                    country_id: addressDraftValue(item, 'country_id', fallback.country_id),
                    city: addressDraftValue(item, 'city', fallback.city),
                    state_province: addressDraftValue(item, 'state_province', fallback.state_province),
                    post_code: addressDraftValue(item, 'post_code', fallback.post_code),
                    street_address: addressDraftValue(item, 'street_address', fallback.street_address),
                };
            }

            function findAddressCategory(categories, key) {
                return (categories || []).find((item) => item?.key === key) || null;
            }

            function baseAddressFromCustomer(customer) {
                const profile = customer?.profile || {};

                return {
                    country_id: profile.country_id || customer?.country_id || '',
                    city: profile.city || customer?.city || '',
                    state_province: profile.state_province || customer?.state_province || '',
                    post_code: profile.post_code || customer?.post_code || '',
                    street_address: profile.street_address || profile.address || customer?.street_address || customer?.address || '',
                };
            }

            function addressCategoriesFromCustomer(customer) {
                const profile = customer?.profile || {};
                const categories = Array.isArray(profile.address_categories)
                    ? profile.address_categories
                    : (Array.isArray(customer?.address_categories) ? customer.address_categories : []);
                const fallback = baseAddressFromCustomer(customer);

                return addressCategoryKeys.map((key) => normalizeAddressDraft(findAddressCategory(categories, key), key, fallback));
            }

            function baseAddressFromForm(form) {
                return {
                    country_id: form?.elements?.country_id?.value || '',
                    city: form?.elements?.city?.value || '',
                    state_province: form?.elements?.state_province?.value || '',
                    post_code: form?.elements?.post_code?.value || '',
                    street_address: form?.elements?.street_address?.value || '',
                };
            }

            function addressCategoriesFromForm(form) {
                const fallback = baseAddressFromForm(form);
                return addressCategoryKeys.map((key) => normalizeAddressDraft({}, key, fallback));
            }

            function collectCurrentAddressDraft() {
                return normalizeAddressDraft(baseAddressFromForm(profileForm), state.activeAddressCategory);
            }

            function stashActiveAddressDraft() {
                if (!state.activeAddressCategory || !profileForm) return;

                const current = collectCurrentAddressDraft();
                const byKey = new Map((state.addressDrafts || []).map((item) => [item.key, item]));
                byKey.set(state.activeAddressCategory, current);
                state.addressDrafts = addressCategoryKeys.map((key) => normalizeAddressDraft(byKey.get(key), key));
            }

            function addressCategoriesForSubmit() {
                stashActiveAddressDraft();
                const byKey = new Map((state.addressDrafts || []).map((item) => [item.key, item]));

                return addressCategoryKeys.map((key) => normalizeAddressDraft(byKey.get(key), key));
            }

            function renderAddressCategoryButtons() {
                if (!addressCategories) return;

                addressCategories.innerHTML = addressCategoryKeys.map((key) => {
                    const active = key === state.activeAddressCategory;
                    return `<button class="btn btn-sm btn-outline-info marketing-address-category-button ${active ? 'is-active' : ''}" type="button" data-address-category="${escapeHtml(key)}" aria-pressed="${active ? 'true' : 'false'}">${escapeHtml(addressCategoryLabel(key))}</button>`;
                }).join('');
            }

            function applyAddressDraftToForm(key) {
                const draft = (state.addressDrafts || []).find((item) => item.key === key) || normalizeAddressDraft({}, key);

                setSelectValue(profileForm.country_id, draft.country_id || '');
                setCitySelectValue(profileForm.city, draft.city || '');
                profileForm.state_province.value = draft.state_province || '';
                profileForm.post_code.value = draft.post_code || '';
                profileForm.street_address.value = draft.street_address || '';
            }

            function selectAddressCategory(key) {
                if (!addressCategoryKeys.includes(key) || key === state.activeAddressCategory) return;

                stashActiveAddressDraft();
                state.activeAddressCategory = key;
                applyAddressDraftToForm(key);
                renderAddressCategoryButtons();
                refreshFormDirtyState(profileForm);
            }

            function renderAddressCategories(customer) {
                const previousKey = state.activeAddressCategory;
                state.addressDrafts = addressCategoriesFromCustomer(customer);
                state.activeAddressCategory = addressCategoryKeys.includes(previousKey)
                    ? previousKey
                    : (state.addressDrafts[0]?.key || addressCategoryKeys[0] || '');
                renderAddressCategoryButtons();
                applyAddressDraftToForm(state.activeAddressCategory);
            }

            function initMarketingCountrySelects(root = document) {
                if (!window.jQuery?.fn?.select2) return;

                window.jQuery(root).find('.marketing-country-select').each(function () {
                    const $select = window.jQuery(this);
                    if ($select.data('select2')) return;

                    const modal = this.closest('.modal');
                    $select.select2({
                        width: '100%',
                        placeholder: this.id === 'marketingCountry' ? 'All' : 'Select country',
                        allowClear: true,
                        dropdownParent: modal ? window.jQuery(modal) : window.jQuery(document.body),
                    });
                });
            }

            function initMarketingCitySelects(root = document) {
                initMarketingCityInputs(root);
            }

            function initCustomerPicker(loadingCompanies) {
                if (!window.jQuery?.fn?.select2) return;

                const modules = window.jQuery.fn.select2.amd;
                const utils = modules.require('select2/utils');
                const SelectAdapter = modules.require('select2/data/select');
                let queryRevision = 0;

                function CompanyDirectoryAdapter($element, options) {
                    SelectAdapter.call(this, $element, options);
                }

                utils.Extend(CompanyDirectoryAdapter, SelectAdapter);
                CompanyDirectoryAdapter.prototype.query = async function (params, callback) {
                    const revision = ++queryRevision;
                    if (!state.companyDirectoryLoaded) await loadingCompanies;
                    if (revision !== queryRevision || !this.container.isOpen()) return;

                    if (!state.companyDirectoryLoaded) {
                        this.trigger('results:message', { message: 'errorLoading' });
                        return;
                    }

                    const search = normalizeCompanySearchText(params.term);
                    const results = sortedCompanyDirectory()
                        .filter(company => companyMatchesSearch(company, search))
                        .map(company => this._normalizeItem({ id: company.id, text: company.name }));
                    callback({ results });
                };

                const $picker = window.jQuery(customerPicker);
                $picker.select2({
                    width: '100%',
                    placeholder: 'Select company',
                    dataAdapter: CompanyDirectoryAdapter,
                });
                const widget = $picker.data('select2');
                const dropdown = widget.dropdown.$dropdown[0];
                const results = widget.results.$results[0];

                $picker.on('select2:opening', () => {
                    widget.results.$results.children(':not(.loading-results)').remove();
                    results.scrollTop = 0;
                });
                widget.on('results:all', ({ query }) => {
                    if (!widget.isOpen() || query.term) return;

                    // Select2 highlights and scrolls to the selected company by default.
                    widget.results.$results.find('[role="option"][aria-selected]').first().trigger('mouseenter');
                    results.scrollTop = 0;
                });

                function fitCustomerResults() {
                    if (!results.isConnected) return;

                    const viewport = window.visualViewport;
                    const viewportTop = viewport?.offsetTop || 0;
                    const viewportBottom = viewportTop + (viewport?.height || window.innerHeight);
                    const anchor = widget.$container[0].getBoundingClientRect();
                    const above = dropdown.classList.contains('select2-dropdown--above');
                    const room = above ? anchor.top - viewportTop : viewportBottom - anchor.bottom;
                    const dropdownChrome = dropdown.offsetHeight - results.offsetHeight;
                    results.style.maxHeight = `${Math.max(0, Math.floor(room - dropdownChrome - 4))}px`;
                }

                const refit = () => window.requestAnimationFrame(fitCustomerResults);
                $picker.on('select2:open', fitCustomerResults);
                window.addEventListener('resize', refit);
                window.visualViewport?.addEventListener('resize', refit);
                window.visualViewport?.addEventListener('scroll', refit);
                $picker.on('select2:selecting', (event) => {
                    event.preventDefault();
                    $picker.select2('close');
                    openCustomer(event.params.args.data.id);
                });
            }

            function initMarketingAircraftSelects(root = document) {
                if (!window.jQuery?.fn?.select2) return;

                window.jQuery(root).find('.marketing-aircraft-select').each(function () {
                    const $select = window.jQuery(this);
                    if ($select.data('select2')) return;

                    const modal = this.closest('.modal');
                    $select.select2({
                        width: '100%',
                        placeholder: 'Select A/C Type',
                        allowClear: true,
                        closeOnSelect: false,
                        dropdownParent: modal ? window.jQuery(modal) : window.jQuery(document.body),
                    });
                });
            }

            function renderDetail() {
                const customer = state.selectedCustomer;
                if (!customer) return;

                const selectedOption = customerPicker.options[1];
                if (selectedOption?.value !== String(customer.id) || selectedOption.text !== customer.name) {
                    selectedOption?.remove();
                    customerPicker.add(new Option(customer.name, customer.id));
                }
                setSelectValue(customerPicker, customer.id);

                profileForm.name.value = customer.name || '';
                profileForm.lifecycle_status.value = customer.profile?.lifecycle_status || 'existing';
                profileForm.company_notes.value = customer.profile?.company_notes || '';
                profileForm.company_type_id.value = customer.profile?.company_type_id || '';
                profileForm.segment_id.value = customer.profile?.segment_id || '';
                profileForm.terms_label.value = customer.profile?.terms_label || '';
                renderAddressCategories(customer);
                applyOverviewTextareaHeights();
                setSelectMultiple(document.getElementById('detailAircraft'), selectedAircraftIds(customer));
                markFormClean(profileForm);
                setNewContactFormVisible(false);

                renderContacts(customer.contacts || []);
                renderNoteContactOptions(customer.contacts || []);
                renderNotes(customer.notes || []);
                disableAutocomplete(detail);
                window.initProjectDatePickers?.(detail);
            }

            function setContactFormEditing(form, editing) {
                if (!form) return;

                form.classList.toggle('is-editing', editing);
                form.querySelectorAll('input[name="first_name"], input[name="last_name"], input[name="position"], input[name="email"], input[name="email_2"], input[name="phone"], input[name="cell_phone"]').forEach((input) => {
                    input.readOnly = !editing;
                });

                form.querySelectorAll('input[type="checkbox"][name="is_primary"]').forEach((input) => {
                    input.disabled = !editing;
                });

                form.querySelectorAll('select[name="contact_type"]').forEach((select) => {
                    select.disabled = !editing;
                });

                refreshFormDirtyState(form);
            }

            function contactCopyText(contacts, mode) {
                if (mode === 'emails') {
                    return contacts.flatMap((contact) => [contact.email || '', contact.email_2 || '']).filter(Boolean).join('\n');
                }

                if (mode === 'phones') {
                    return contacts.flatMap((contact) => [contact.phone || '', contact.cell_phone || '']).filter(Boolean).join('\n');
                }

                return contacts.map((contact) => {
                    const lines = [
                        contact.full_name || [contact.first_name, contact.last_name].filter(Boolean).join(' '),
                        contact.position,
                        contact.email,
                        contact.email_2,
                        contact.phone,
                        contact.cell_phone,
                        contact.contact_type,
                        contact.is_primary ? 'Primary contact' : '',
                    ].filter(Boolean);

                    return lines.join('\n');
                }).filter(Boolean).join('\n\n');
            }

            async function copyTextToClipboard(text) {
                if (!text.trim()) {
                    notify('Nothing to copy', 'error');
                    return;
                }

                try {
                    if (navigator.clipboard?.writeText) {
                        await navigator.clipboard.writeText(text);
                    } else {
                        const textarea = document.createElement('textarea');
                        textarea.value = text;
                        textarea.setAttribute('readonly', 'readonly');
                        textarea.style.position = 'fixed';
                        textarea.style.left = '-9999px';
                        document.body.appendChild(textarea);
                        textarea.select();
                        document.execCommand('copy');
                        textarea.remove();
                    }

                    notify('Copied');
                } catch (error) {
                    notify('Copy failed', 'error');
                }
            }

            function copyMarketingContacts(mode) {
                const contacts = state.selectedCustomer?.contacts || [];
                copyTextToClipboard(contactCopyText(contacts, mode));
            }

            function setNewContactFormVisible(visible) {
                state.contactDraftOpen = !!visible;
                contactNewToggle?.classList.toggle('active', visible);
                contactNewToggle?.setAttribute('aria-expanded', visible ? 'true' : 'false');
                renderContacts(state.selectedCustomer?.contacts || []);

                if (visible) {
                    contactsList.querySelector('.js-contact-row.is-new input[name="first_name"]')?.focus();
                }
            }

            function contactTypeRank(value) {
                const rank = contactTypeOptions.indexOf(String(value || ''));
                return rank >= 0 ? rank : contactTypeOptions.length;
            }

            function sortedContacts(contacts) {
                return [...contacts].sort((a, b) => (
                    contactTypeRank(a.contact_type) - contactTypeRank(b.contact_type)
                    || Number(a.sort_order || 0) - Number(b.sort_order || 0)
                    || String(a.last_name || '').localeCompare(String(b.last_name || ''))
                    || String(a.first_name || '').localeCompare(String(b.first_name || ''))
                    || Number(a.id || 0) - Number(b.id || 0)
                ));
            }

            function contactTypeSelectHtml(value = '') {
                return `<select name="contact_type" class="form-select form-select-sm marketing-contact-cell-control" autocomplete="off" disabled>
  <option value=""></option>
  ${contactTypeOptions.map((option) => `<option value="${escapeHtml(option)}" ${String(value || '') === option ? 'selected' : ''}>${escapeHtml(option)}</option>`).join('')}
</select>`;
            }

            function contactTextInputHtml(name, value, placeholder, options = {}) {
                return `<input name="${name}" class="form-control form-control-sm marketing-contact-cell-control" type="${options.type || 'text'}" maxlength="${options.maxlength || 120}" value="${escapeHtml(value || '')}" placeholder="${escapeHtml(placeholder)}" autocomplete="off" autocorrect="${options.autocorrect || 'off'}" autocapitalize="${options.autocapitalize || 'off'}" spellcheck="${options.spellcheck || 'false'}" readonly>`;
            }

            function contactRowHtml(contact, isNew = false) {
                return `
<tr class="marketing-contact-row js-contact-row ${isNew ? 'is-editing is-new' : ''}" ${isNew ? 'data-contact-new="1"' : `data-contact-id="${contact.id}"`} data-no-spinner>
  <td class="marketing-contact-col-first">${contactTextInputHtml('first_name', contact.first_name, 'First Name', { autocorrect: 'on', autocapitalize: 'words', spellcheck: 'true' })}</td>
  <td class="marketing-contact-col-last">${contactTextInputHtml('last_name', contact.last_name, 'Last Name', { autocorrect: 'on', autocapitalize: 'words', spellcheck: 'true' })}</td>
  <td class="marketing-contact-col-position">${contactTextInputHtml('position', contact.position, 'Position', { maxlength: 160, autocorrect: 'on', autocapitalize: 'words', spellcheck: 'true' })}</td>
  <td class="marketing-contact-col-email">${contactTextInputHtml('email', contact.email, 'Email', { type: 'email', maxlength: 190 })}</td>
  <td class="marketing-contact-col-email2">${contactTextInputHtml('email_2', contact.email_2, 'Email 2', { type: 'email', maxlength: 190 })}</td>
  <td class="marketing-contact-col-phone">${contactTextInputHtml('phone', contact.phone, 'Office #', { maxlength: 80 })}</td>
  <td class="marketing-contact-col-cell">${contactTextInputHtml('cell_phone', contact.cell_phone, 'Cell #', { maxlength: 80 })}</td>
  <td class="marketing-contact-col-type">${contactTypeSelectHtml(contact.contact_type)}</td>
  <td class="marketing-contact-col-primary text-center">
    <input name="is_primary" class="form-check-input mt-0" type="checkbox" value="1" ${contact.is_primary ? 'checked' : ''} disabled title="Primary">
  </td>
  <td class="marketing-contact-col-actions">
    <div class="marketing-contact-actions">
      <button class="btn btn-sm btn-outline-secondary marketing-contact-edit" type="button" title="Edit contact" aria-label="Edit contact"><i class="bi bi-pencil"></i></button>
      <button class="btn btn-sm btn-outline-secondary marketing-contact-cancel" type="button" title="Cancel editing" aria-label="Cancel editing"><i class="bi bi-x-lg"></i></button>
      <button class="btn btn-sm btn-outline-primary marketing-save-button marketing-contact-save" type="button" data-save-button title="Save" aria-label="Save contact"><i class="bi bi-check-lg" data-save-icon></i></button>
      <button class="btn btn-sm btn-outline-danger js-contact-delete" type="button" title="Delete" aria-label="Delete contact"><i class="bi bi-trash"></i></button>
    </div>
  </td>
</tr>`;
            }

            function renderContacts(contacts) {
                if (!contacts.length && !state.contactDraftOpen) {
                    contactsList.innerHTML = '<div class="marketing-empty">No contacts</div>';
                    return;
                }

                const rows = sortedContacts(contacts).map((contact) => contactRowHtml(contact));
                if (state.contactDraftOpen) {
                    rows.push(contactRowHtml({
                        first_name: '',
                        last_name: '',
                        position: '',
                        email: '',
                        email_2: '',
                        phone: '',
                        cell_phone: '',
                        contact_type: '',
                        is_primary: contacts.length === 0,
                    }, true));
                }

                contactsList.innerHTML = `
<div class="marketing-contacts-wrap dir-table-wrap">
  <table class="table table-sm table-hover align-middle mb-0 dir-table dir-table--ellipsis marketing-contacts-table">
    <thead>
      <tr>
        <th class="marketing-contact-col-first">First Name</th>
        <th class="marketing-contact-col-last">Last Name</th>
        <th class="marketing-contact-col-position">Position</th>
        <th class="marketing-contact-col-email">Email</th>
        <th class="marketing-contact-col-email2">Email 2</th>
        <th class="marketing-contact-col-phone">Office #</th>
        <th class="marketing-contact-col-cell">Cell #</th>
        <th class="marketing-contact-col-type">
          <button class="marketing-contact-sort-button" type="button" data-contact-sort="type" title="Sorted: WO Estimates, WO Estimates/ Invoices, Invoices, Other">
            <span>Type of Contact</span>
            <i class="bi bi-sort-down"></i>
          </button>
        </th>
        <th class="marketing-contact-col-primary text-center" title="Primary contact">Primary</th>
        <th class="marketing-contact-col-actions text-end">Action</th>
      </tr>
    </thead>
    <tbody>${rows.join('')}</tbody>
  </table>
</div>`;
                disableAutocomplete(contactsList);
                contactsList.querySelectorAll('.js-contact-row').forEach((form) => {
                    setContactFormEditing(form, form.classList.contains('is-new'));
                    markFormClean(form);
                });
            }

            function renderNoteContactOptions(contacts) {
                noteContact.innerHTML = '<option value=""></option>' + contacts.map((contact) => {
                    const label = contact.full_name || contact.email || contact.phone || `Contact ${contact.id}`;
                    return `<option value="${contact.id}">${escapeHtml(label)}</option>`;
                }).join('');
            }

            function renderNotes(notes) {
                if (!notes.length) {
                    notesList.innerHTML = '<div class="marketing-empty">No notes</div>';
                    return;
                }

                notesList.innerHTML = notes.map((note) => {
                    const follow = note.follow_up_at?.display
                        ? `<span class="marketing-badge marketing-badge--${note.follow_up_status === 'open' ? 'upcoming' : 'none'}">${escapeHtml(note.follow_up_at.display)}</span>`
                        : '';

                    return `
<div class="marketing-note" data-note-id="${note.id}">
  <div class="marketing-note-meta">
    <span>${escapeHtml(note.interaction_at?.display || '')} ${note.contact_name ? '/ ' + escapeHtml(note.contact_name) : ''}</span>
    <span>${follow}</span>
  </div>
  ${note.subject ? `<div class="marketing-note-subject">${escapeHtml(note.subject)}</div>` : ''}
  <div class="marketing-note-text">${escapeHtml(note.note)}</div>
  <div class="marketing-actions">
    ${note.follow_up_status === 'open' ? `<button class="btn btn-sm btn-outline-success js-note-done" type="button" title="Mark follow-up as done"><i class="bi bi-check2-circle"></i><span>Follow-up done</span></button>` : ''}
    ${note.follow_up_status !== 'cancelled' ? `<button class="btn btn-sm btn-outline-secondary js-note-cancel" type="button" title="Cancel follow-up reminder"><i class="bi bi-slash-circle"></i><span>Cancel follow-up</span></button>` : ''}
    <button class="btn btn-sm btn-outline-danger js-note-delete" type="button" title="Delete note"><i class="bi bi-trash"></i><span>Delete</span></button>
  </div>
</div>`;
                }).join('');
            }

            async function saveProfile(event = null) {
                event?.preventDefault?.();
                if (!state.selectedCustomer) return;

                setSaveButtonSaving(profileForm, true);

                try {
                    const data = await requestJson(urlFor(routes.updateProfile, state.selectedCustomer.id), {
                        method: 'PATCH',
                        body: JSON.stringify(formDataObject(profileForm)),
                    });
                    state.selectedCustomer = data.customer;
                    updateRowCache(data.customer);
                    renderDetail();
                    renderRows();
                    notify('Saved');
                } catch (error) {
                    notify(error.message, 'error');
                } finally {
                    setSaveButtonSaving(profileForm, false);
                    window.safeHideSpinner?.();
                }
            }

            function updateRowCache(customer) {
                const metadata = customer.directory_filter;
                const nameChanged = state.companyDirectory.get(Number(customer.id))?.name !== customer.name;
                state.companyDirectory.set(Number(customer.id), {
                    ...customer,
                    directory_filter: {
                        ...metadata,
                        search_terms: (metadata?.search_terms ?? [customer.name]).map(normalizeCompanySearchText),
                        legacy_country: normalizeCompanySearchText(metadata?.legacy_country),
                    },
                });
                if (state.companyDirectoryLoaded && nameChanged) renderWorkordersCustomerOptions();
            }

            async function addContact(row) {
                if (!state.selectedCustomer) return;
                setSaveButtonSaving(row, true);

                try {
                    const data = await requestJson(urlFor(routes.storeContact, state.selectedCustomer.id), {
                        method: 'POST',
                        body: JSON.stringify(formDataObject(row)),
                    });
                    state.contactDraftOpen = false;
                    contactNewToggle?.classList.remove('active');
                    contactNewToggle?.setAttribute('aria-expanded', 'false');
                    state.selectedCustomer = data.customer;
                    updateRowCache(data.customer);
                    renderDetail();
                    renderRows();
                    notify('Contact added');
                } catch (error) {
                    notify(error.message, 'error');
                } finally {
                    setSaveButtonSaving(row, false);
                    window.safeHideSpinner?.();
                }
            }

            async function saveContact(form) {
                const id = form.dataset.contactId;
                setSaveButtonSaving(form, true);

                try {
                    const data = await requestJson(urlFor(routes.updateContact, id), {
                        method: 'PATCH',
                        body: JSON.stringify(formDataObject(form)),
                    });
                    state.selectedCustomer = data.customer;
                    updateRowCache(data.customer);
                    renderDetail();
                    renderRows();
                    notify('Contact saved');
                } catch (error) {
                    notify(error.message, 'error');
                } finally {
                    setSaveButtonSaving(form, false);
                    window.safeHideSpinner?.();
                }
            }

            async function deleteContact(button) {
                const form = button.closest('.js-contact-row');
                const id = form?.dataset.contactId;
                if (!id || !await confirmMarketingAction({ message: 'Delete contact?', okText: 'Delete', danger: true })) return;

                try {
                    const data = await requestJson(urlFor(routes.destroyContact, id), { method: 'DELETE' });
                    state.selectedCustomer = data.customer;
                    updateRowCache(data.customer);
                    renderDetail();
                    renderRows();
                    notify('Contact deleted');
                } catch (error) {
                    notify(error.message, 'error');
                }
            }

            async function addNote(event) {
                event.preventDefault();
                if (!state.selectedCustomer) return;

                try {
                    const data = await requestJson(urlFor(routes.storeNote, state.selectedCustomer.id), {
                        method: 'POST',
                        body: JSON.stringify(formDataObject(noteForm)),
                    });
                    noteForm.reset();
                    noteForm.follow_up_status.value = 'open';
                    state.selectedCustomer = data.customer;
                    updateRowCache(data.customer);
                    renderDetail();
                    renderRows();
                    notify('Note added');
                } catch (error) {
                    notify(error.message, 'error');
                } finally {
                    window.safeHideSpinner?.();
                }
            }

            async function updateNoteStatus(button, status) {
                const noteEl = button.closest('[data-note-id]');
                const id = noteEl?.dataset.noteId;
                if (!id) return;

                try {
                    const data = await requestJson(urlFor(routes.updateNote, id), {
                        method: 'PATCH',
                        body: JSON.stringify({ follow_up_status: status }),
                    });
                    state.selectedCustomer = data.customer;
                    updateRowCache(data.customer);
                    renderDetail();
                    renderRows();
                    notify('Note updated');
                } catch (error) {
                    notify(error.message, 'error');
                }
            }

            async function deleteNote(button) {
                const noteEl = button.closest('[data-note-id]');
                const id = noteEl?.dataset.noteId;
                if (!id || !await confirmMarketingAction({ message: 'Delete note?', okText: 'Delete', danger: true })) return;

                try {
                    const data = await requestJson(urlFor(routes.destroyNote, id), { method: 'DELETE' });
                    state.selectedCustomer = data.customer;
                    updateRowCache(data.customer);
                    renderDetail();
                    renderRows();
                    notify('Note deleted');
                } catch (error) {
                    notify(error.message, 'error');
                }
            }

            async function addCompany(event) {
                event.preventDefault();

                try {
                    const data = await requestJson(routes.storeCustomer, {
                        method: 'POST',
                        body: JSON.stringify(formDataObject(createForm)),
                    });
                    createForm.reset();
                    resetEnhancedSelects(createForm);
                    bootstrap.Modal.getInstance(document.getElementById('marketingCreateModal'))?.hide();
                    updateRowCache(data.customer);
                    renderRows();
                    await openCustomer(data.customer.id, { showOverview: true });
                    notify('Company added');
                } catch (error) {
                    notify(error.message, 'error');
                } finally {
                    window.safeHideSpinner?.();
                }
            }

            function renderWorkorderRow(wo) {
                const stageStyle = /^#[a-f0-9]{6}$/i.test(wo.stage_color || '')
                    ? ` style="--work-stage-color: ${wo.stage_color}"`
                    : '';
                const textCell = value => `<td data-workorder-overflow>${escapeHtml(value || '-')}</td>`;
                const number = `<td data-workorder-overflow><a class="marketing-wo-number" href="${escapeHtml(wo.urls.open)}"><span class="marketing-wo-number-prefix">${wo.is_complete ? '' : 'w'}</span>${escapeHtml(wo.number)}</a></td>`;
                const stage = `<td data-workorder-overflow data-workorder-stage-history tabindex="0" aria-label="${escapeHtml(wo.status || 'No stage')}. Open Work Stage history"><span class="marketing-workorder-stage work-stage-color"${stageStyle}>${escapeHtml(wo.status ?? '')}</span></td>`;
                const estimate = textCell(wo.estimate_amount?.display);
                const estimateDate = wo.estimate_date_overdue
                    ? `<td data-workorder-overflow="${escapeHtml(wo.estimate_date.display)}"><span class="marketing-estimate-overdue">${escapeHtml(wo.estimate_date.display)}</span><span class="visually-hidden"> · Awaiting approval for at least 5 days</span></td>`
                    : textCell(wo.estimate_date?.display);
                const invoice = textCell(wo.sales_invoice_amount?.display);
                const invoiceDate = textCell(wo.sales_invoice_date?.display);
                const invoicePaid = wo.invoice_paid_tooltip
                    ? `<td title="${escapeHtml(wo.invoice_paid_tooltip)}">${escapeHtml(wo.sales_invoice_paid_at?.display || '-')}</td>`
                    : textCell(wo.sales_invoice_paid_at?.display);
                const approval = `<td class="marketing-approval-cell"><button type="button" class="marketing-approval-button" aria-label="Edit approval date for ${escapeHtml(wo.number_label)}" aria-haspopup="dialog" aria-controls="marketingApprovalEditor" aria-expanded="false"
                    ${wo.approval_tooltip ? `data-approval-tooltip data-bs-title="${escapeHtml(wo.approval_tooltip)}"` : ''}>${escapeHtml(wo.approval_date?.display || '…')}</button></td>`;
                const part = textCell(wo.part_number);
                const description = textCell(wo.description);
                const serial = textCell(wo.serial_number);
                const rowStart = `<tr class="${wo.is_complete ? 'marketing-workorder-complete' : ''}" data-workorder-id="${Number(wo.id || 0)}">`;

                if (state.workordersScope === allWorkordersTab) {
                    const approved = Boolean(wo.approval_date?.iso);
                    const filesWindowOpen = Number(state.activeWorkorderFiles?.workorderId || 0) === Number(wo.id || 0);
                    const cells = {
                        number, part, description, serial,
                        customer: textCell(wo.customer_name),
                        task: textCell(wo.task),
                        received_date: textCell(wo.received_date?.display),
                        terms: textCell(wo.terms),
                        estimate,
                        estimate_date: estimateDate,
                        estimate_approval: `<td><span class="${approved ? 'text-success' : 'text-danger'}">${approved ? 'Y' : 'N'}</span></td>`,
                        approval_date: approval,
                        invoice,
                        invoice_date: invoiceDate,
                        invoice_paid: invoicePaid,
                        ro: textCell(wo.ro_number),
                        stage,
                        stage_date: textCell(wo.stage_date?.display),
                        ecd: textCell(wo.expected_completion_date?.display),
                        files: `<td>
                            <button class="btn btn-sm btn-outline-info marketing-files-cell-button js-marketing-files${filesWindowOpen ? ' is-window-open' : ''}" type="button" data-workorder-id="${Number(wo.id || 0)}" data-files-url="${escapeHtml(wo.urls.files)}" data-wo-label="${escapeHtml(wo.number_label)}" aria-controls="marketingMediaModal" aria-pressed="${filesWindowOpen ? 'true' : 'false'}" title="Manager and production files">
                                <i class="bi bi-paperclip"></i> Files <span class="marketing-files-count${Number(wo.marketing_file_count) > 0 ? ' has-files' : ''}">${Number(wo.marketing_file_count || 0)}</span>
                                <span class="marketing-files-unread"${Number(wo.marketing_unread_file_count) > 0 ? '' : ' hidden'}>${Number(wo.marketing_unread_file_count || 0)}</span>
                            </button>
                        </td>`,
                    };
                    const columns = workorderColumnOrder.map(key => hiddenWorkorderColumns.has(key)
                        ? cells[key].replace('<td', '<td hidden')
                        : cells[key]);
                    return `${rowStart}${columns.join('')}</tr>`;
                }

                return `
${rowStart}
  ${number}${stage}${textCell(wo.ro_number)}${part}${description}${serial}${textCell(wo.task)}${textCell(wo.terms)}
  ${estimate}${estimateDate}${approval}${invoice}${invoiceDate}${invoicePaid}${textCell(wo.shipping_shipment_at?.display)}${textCell(wo.shipping_awb_no)}
</tr>`;
            }

            function workorderStatusRow(content, tone = 'muted') {
                const columnCount = [...workorderTable.tHead.rows[0].cells].filter(cell => !cell.hidden).length;
                return `<tr><td colspan="${columnCount}" class="marketing-workorders-empty-cell text-${escapeHtml(tone)}"><span class="marketing-workorders-empty-content">${content}</span></td></tr>`;
            }

            function renderWorkorders(items, append = false) {
                if (!append) {
                    disposeWorkorderTooltips(workordersRows);
                    state.workordersById.clear();
                }

                if (!items.length && !append) {
                    const company = state.workordersScope === allWorkordersTab ? '' : state.selectedCustomer?.name;
                    workordersRows.innerHTML = workorderStatusRow(company
                        ? `No workorders for ${escapeHtml(company)}.`
                        : 'No matching workorders.');
                    return;
                }

                items.forEach((wo) => state.workordersById.set(Number(wo.id), wo));
                const html = items.map(renderWorkorderRow).join('');

                if (append) {
                    workordersRows.insertAdjacentHTML('beforeend', html);
                } else {
                    workordersRows.innerHTML = html;
                }
            }

            function setWorkorderSalesField(field, value) {
                const text = value ?? '';
                workorderSalesEditors.get(field).textContent = text;
                workorderSalesForm.elements[field].value = text;
            }

            function normalizeWorkorderSalesDate(input) {
                const picker = input._projectDatePicker;
                const editor = workorderSalesEditors.get(input.name);
                const text = editor.textContent;
                const date = picker?.config.parseDate(text);
                const value = date ? picker.config.formatDate(date) : text;
                if (value !== text) editor.textContent = value;
                input.value = value;
                return date || null;
            }

            function initWorkorderSalesCalendars() {
                workorderSalesDateInputs.forEach(input => {
                    const button = input.parentElement.querySelector('[data-marketing-sales-calendar]');
                    const editor = workorderSalesEditors.get(input.name);
                    const picker = input._projectDatePicker;
                    if (!button?.hidden || !picker || !window.Popper) return;

                    const calendar = picker.calendarContainer;
                    calendar.id = button.getAttribute('aria-controls');
                    workorderSalesModalEl.append(calendar);
                    let position = null;
                    picker.set({
                        clickOpens: false,
                        allowInput: false,
                        ignoredFocusElements: [button, editor],
                        position() {
                            if (position) {
                                position.update();
                                return;
                            }

                            position = window.Popper.createPopper(editor, calendar, {
                                strategy: 'fixed',
                                placement: 'bottom-start',
                                modifiers: [
                                    { name: 'offset', options: { offset: [0, 4] } },
                                    { name: 'flip', options: { padding: 8 } },
                                    { name: 'preventOverflow', options: { padding: 8 } },
                                ],
                            });
                            position.forceUpdate();
                            button.setAttribute('aria-expanded', 'true');
                            const day = calendar.querySelector('.flatpickr-day.selected')
                                || calendar.querySelector('.flatpickr-day.today')
                                || calendar.querySelector('.flatpickr-day:not(.flatpickr-disabled):not(.prevMonthDay):not(.nextMonthDay)');
                            day?.focus({ preventScroll: true });
                        },
                    });
                    picker.config.onChange.push(() => {
                        editor.textContent = input.value;
                    });
                    picker.config.onClose.push(() => {
                        button.setAttribute('aria-expanded', 'false');
                        position?.destroy();
                        position = null;
                        if (calendar.contains(document.activeElement)) {
                            button.focus({ preventScroll: true });
                        }
                    });
                    calendar.addEventListener('keydown', event => {
                        if (event.key !== 'Escape') return;
                        event.preventDefault();
                        event.stopImmediatePropagation();
                        picker.close();
                    }, true);
                    button.addEventListener('click', () => {
                        button.focus({ preventScroll: true });
                        if (!picker.isOpen) {
                            const date = normalizeWorkorderSalesDate(input);
                            const rawDate = input.value;
                            picker.setDate(date, false);
                            if (!date) input.value = rawDate;
                        }
                        picker.toggle();
                    });
                    button.hidden = false;
                });
            }

            function closeWorkorderSalesCalendars() {
                workorderSalesDateInputs.forEach(input => {
                    if (input._projectDatePicker?.isOpen) input._projectDatePicker.close();
                });
            }

            function setupWorkorderSalesDialogDrag() {
                const handle = workorderSalesForm.querySelector('[data-marketing-edit-drag-handle]');
                let drag = null;
                let offsetX = 0;
                let offsetY = 0;

                const positionDialog = (x, y) => {
                    const rect = workorderSalesForm.getBoundingClientRect();
                    offsetX = Math.max(offsetX - rect.left, Math.min(x, offsetX + workorderSalesModalEl.clientWidth - rect.right));
                    offsetY = Math.max(offsetY - rect.top, Math.min(y, offsetY + workorderSalesModalEl.clientHeight - rect.bottom));
                    workorderSalesForm.style.translate = `${offsetX}px ${offsetY}px`;
                };

                handle.addEventListener('pointerdown', event => {
                    if (event.pointerType !== 'mouse' || event.button !== 0 || event.target.closest('button')) return;

                    closeWorkorderSalesCalendars();
                    drag = { id: event.pointerId, x: event.clientX - offsetX, y: event.clientY - offsetY };
                    handle.setPointerCapture(event.pointerId);
                    handle.classList.add('is-dragging');
                    event.preventDefault();
                });
                handle.addEventListener('pointermove', event => {
                    if (drag?.id !== event.pointerId) return;
                    positionDialog(event.clientX - drag.x, event.clientY - drag.y);
                });
                handle.addEventListener('lostpointercapture', () => {
                    drag = null;
                    handle.classList.remove('is-dragging');
                });
                window.addEventListener('resize', () => {
                    if (offsetX || offsetY) positionDialog(offsetX, offsetY);
                });
                workorderSalesModalEl.addEventListener('hidden.bs.modal', () => {
                    if (drag && handle.hasPointerCapture(drag.id)) handle.releasePointerCapture(drag.id);
                    offsetX = 0;
                    offsetY = 0;
                    workorderSalesForm.style.removeProperty('translate');
                });
            }

            function openWorkorderSalesModal(id) {
                const wo = state.workordersById.get(Number(id));
                if (!wo || workorderSalesSubmit.disabled) return;

                state.editingWorkorder = wo;
                workorderSalesTitle.textContent = `Edit ${wo.number_label || 'WO'}`;
                setWorkorderSalesField('wo_terms', wo.terms);
                setWorkorderSalesField('wo_estimate_amount', wo.estimate_amount?.value);
                setWorkorderSalesField('estimate_date', wo.estimate_date?.display);
                setWorkorderSalesField('wo_estimate_sent_at', wo.estimate_sent_date?.display);
                workorderSalesApprovalDate.dataset.originalDate = wo.approval_date?.display || '';
                setWorkorderSalesField('approve_date', wo.approval_date?.display);
                setWorkorderSalesField('sales_invoice_amount', wo.sales_invoice_amount?.value);
                setWorkorderSalesField('sales_invoice_date', wo.sales_invoice_date?.display);
                setWorkorderSalesField('sales_invoice_paid_at', wo.sales_invoice_paid_at?.display);
                setWorkorderSalesField('shipping_shipment_at', wo.shipping_shipment_at?.display);
                setWorkorderSalesField('shipping_awb_no', wo.shipping_awb_no);
                bootstrap.Modal.getOrCreateInstance(workorderSalesModalEl).show();
            }

            const stageHistoryModal = document.getElementById('marketingStageHistoryModal');
            const stageHistoryTitle = document.getElementById('marketingStageHistoryTitle');
            const stageHistoryBody = document.getElementById('marketingStageHistoryBody');
            let stageHistoryRequest = null;

            async function openWorkorderStageHistory(cell) {
                const wo = state.workordersById.get(Number(cell.closest('tr').dataset.workorderId));
                if (!wo) return;

                stageHistoryRequest?.abort();
                const request = new AbortController();
                stageHistoryRequest = request;
                stageHistoryTitle.textContent = `${wo.number_label} · Work Stage history`;
                stageHistoryBody.innerHTML = loadingHtml('Loading Work Stage history');
                bootstrap.Modal.getOrCreateInstance(stageHistoryModal).show(cell);

                try {
                    const { items } = await requestJson(urlFor(routes.workorderStageHistory, wo.id), { signal: request.signal });
                    if (request.signal.aborted) return;
                    stageHistoryBody.innerHTML = items.length ? `
                        <div class="table-responsive"><table class="table table-sm table-bordered align-middle mb-0">
                            <thead><tr><th scope="col">From</th><th scope="col">Work Stage</th><th scope="col">Date</th><th scope="col">Changed by</th></tr></thead>
                            <tbody>${items.map(item => `<tr>
                                <td>${escapeHtml(item.recorded_only ? '—' : item.from || 'No stage')}</td>
                                <td>${escapeHtml(item.stage || 'No stage')}</td>
                                <td>${escapeHtml([item.date, item.time].filter(Boolean).join(' ') || '—')}${item.recorded_only ? '<small class="d-block text-muted">Date on record</small>' : ''}</td>
                                <td>${escapeHtml(item.author || '—')}</td>
                            </tr>`).join('')}</tbody>
                        </table></div>` : '<div class="text-muted">No Work Stage history recorded.</div>';
                } catch (error) {
                    if (request.signal.aborted) return;
                    stageHistoryBody.textContent = error.message || 'Work Stage history could not be loaded.';
                    notify(stageHistoryBody.textContent, 'error');
                }
            }

            stageHistoryModal.addEventListener('hide.bs.modal', () => stageHistoryRequest?.abort());

            function replaceRenderedWorkorderRow(wo) {
                state.workordersById.set(Number(wo.id), wo);
                const row = workordersRows.querySelector(`tr[data-workorder-id="${Number(wo.id)}"]`);
                if (row) {
                    disposeWorkorderTooltips(row);
                    row.outerHTML = renderWorkorderRow(wo);
                }
            }

            function disposeWorkorderTooltips(root) {
                if (approvalTrigger && root.contains(approvalTrigger)) closeWorkorderApproval();
                root.querySelectorAll('[data-approval-tooltip], [data-workorder-overflow]')
                    .forEach(el => bootstrap.Tooltip.getInstance(el)?.dispose());
            }

            function refreshEditedWorkorder(wo, editedScope) {
                initialAllWorkorders = null;
                if (!wo || (editedScope !== state.workordersScope && !state.workordersById.has(Number(wo.id)))) return;

                const filters = currentWorkorderFilters();
                const mutableFilters = ['q', 'stages', 'terms', 'estimate', 'estimate_date', 'approval_date', 'invoice', 'invoice_date', 'invoice_paid', 'ship_date', 'awb'];
                if (state.workordersLoading || mutableFilters.some(key => filters[`wo_${key}`])) {
                    reloadWorkordersForFilterChange();
                } else if (state.workordersById.has(Number(wo.id))) {
                    replaceRenderedWorkorderRow(wo);
                }
            }

            function confirmWorkorderApprovalClear(wo) {
                return confirmMarketingAction({
                    title: 'Clear approval date?',
                    message: `Clear the approval date for ${wo.number_label}?`,
                    okText: 'Clear date',
                    danger: true,
                });
            }

            function openWorkorderApproval(cell) {
                const wo = state.workordersById.get(Number(cell.closest('tr').dataset.workorderId));
                if (!wo || approvalSaving) return;

                const button = cell.querySelector('button');
                if (approvalTrigger === button) {
                    closeWorkorderApproval(true);
                    return;
                }

                closeWorkorderApproval();

                bootstrap.Tooltip.getInstance(button)?.hide();
                approvalTrigger = button;
                approvalWorkorder = wo;
                button.setAttribute('aria-expanded', 'true');
                approvalTitle.textContent = `Approval Date · ${wo.number_label}`;
                setWorkorderSalesDateValue(approvalInput, wo.approval_date?.display);
                approvalClear.hidden = !wo.approval_date?.iso;
                approvalEditor.hidden = false;
                approvalPosition = window.Popper.createPopper(cell, approvalEditor, {
                    strategy: 'fixed',
                    placement: 'bottom-start',
                    modifiers: [
                        { name: 'offset', options: { offset: [0, 6] } },
                        { name: 'flip', options: { padding: 8, fallbackPlacements: ['top-start', 'bottom-end', 'top-end', 'left-start', 'right-start'] } },
                        { name: 'preventOverflow', options: { padding: 8, altAxis: true, tether: false } },
                    ],
                });
                approvalEditor.focus({ preventScroll: true });
            }

            function closeWorkorderApproval(restoreFocus = false) {
                if (!approvalTrigger) return;

                const trigger = approvalTrigger;
                approvalTrigger = null;
                approvalWorkorder = null;
                approvalEditor.hidden = true;
                approvalPosition?.destroy();
                approvalPosition = null;
                trigger.setAttribute('aria-expanded', 'false');
                if (restoreFocus && trigger.isConnected) trigger.focus({ preventScroll: true });
            }

            function checkApprovalAnchor() {
                if (!approvalTrigger) return;

                const cell = approvalTrigger.closest('td');
                if (!cell?.isConnected) {
                    closeWorkorderApproval();
                    return;
                }
                const anchor = cell.getBoundingClientRect();
                const scrollBounds = workordersScroll.getBoundingClientRect();
                const headerBottom = workordersScroll.querySelector('thead').getBoundingClientRect().bottom;
                if (anchor.bottom <= headerBottom || anchor.top >= scrollBounds.bottom
                    || anchor.right <= scrollBounds.left || anchor.left >= scrollBounds.right) {
                    closeWorkorderApproval();
                }
            }

            async function saveWorkorderApproval(date) {
                const wo = approvalWorkorder;
                if (!wo || approvalSaving) return;
                const editedScope = state.workordersScope;

                approvalSaving = true;
                approvalSubmit.disabled = true;
                approvalClear.disabled = true;
                try {
                    if (date === null && !await confirmWorkorderApprovalClear(wo)) return;

                    const data = await requestJson(urlFor(routes.updateWorkorderApproval, wo.id), {
                        method: 'PATCH',
                        body: JSON.stringify({ approve_date: date }),
                    });
                    closeWorkorderApproval();
                    refreshEditedWorkorder(data.workorder, editedScope);
                    notify(date === null ? 'Approval date cleared' : 'Approval date saved');
                } catch (error) {
                    notify(error.message, 'error');
                } finally {
                    approvalSubmit.disabled = false;
                    approvalClear.disabled = false;
                    approvalSaving = false;
                }
            }

            async function saveWorkorderSalesFields(event) {
                event.preventDefault();

                const wo = state.editingWorkorder;
                if (!wo || workorderSalesSubmit.disabled) return;
                const editedScope = state.workordersScope;

                workorderSalesDateInputs.forEach(normalizeWorkorderSalesDate);
                const payload = formDataObject(workorderSalesForm);
                if ((payload.sales_invoice_paid_at || '') === (wo.sales_invoice_paid_at?.display || '')) {
                    delete payload.sales_invoice_paid_at;
                }
                const approvalDate = payload.approve_date?.trim() || '';
                const originalApprovalDate = workorderSalesApprovalDate.dataset.originalDate;
                if (approvalDate === originalApprovalDate) {
                    delete payload.approve_date;
                } else {
                    payload.approve_date = approvalDate || null;
                }

                workorderSalesSubmit.disabled = true;
                try {
                    if (payload.approve_date === null && !await confirmWorkorderApprovalClear(wo)) return;

                    const data = await requestJson(urlFor(routes.updateWorkorderSalesFields, wo.id), {
                        method: 'PATCH',
                        body: JSON.stringify(payload),
                    });

                    bootstrap.Modal.getInstance(workorderSalesModalEl)?.hide();
                    refreshEditedWorkorder(data.workorder, editedScope);
                    notify('WO fields saved');
                } catch (error) {
                    notify(error.message, 'error');
                } finally {
                    workorderSalesSubmit.disabled = false;
                    window.safeHideSpinner?.();
                }
            }

            async function loadWorkorders(reset = false) {
                const workordersScope = activeWorkordersScope();
                if (workordersScope === null) return;
                if (state.workordersLoading && !reset) return;
                state.workordersRequestController?.abort();

                const controller = new AbortController();
                state.workordersRequestController = controller;
                if (reset) {
                    state.workordersPage = 1;
                    state.workordersLoaded = false;
                    state.workordersHasMore = false;
                }

                state.workordersLoading = true;
                workorderTable.setAttribute('aria-busy', 'true');
                const requestSeq = ++state.workordersRequestSeq;
                const isCurrentRequest = () => requestSeq === state.workordersRequestSeq
                    && workordersScope === state.workordersScope;
                if (!reset) {
                    workordersMore.hidden = false;
                    workordersMore.innerHTML = loadingHtml('Loading');
                }

                let finishBusy;
                try {
                    const filters = currentWorkorderFilters();
                    const endpoint = workordersScope === allWorkordersTab
                        ? routes.allWorkorders
                        : urlFor(routes.workorders, workordersScope);
                    const url = `${endpoint}?${queryString({
                        ...filters,
                        page: state.workordersPage,
                        per_page: workordersPageSize,
                    })}`;
                    const useInitialPage = initialAllWorkorders && workordersScope === allWorkordersTab
                        && reset && performance.now() < 30_000
                        && Object.keys(filters).length === Object.keys(initialAllWorkorderFilters).length
                        && Object.entries(filters).every(([key, value]) => String(value) === String(initialAllWorkorderFilters[key]));
                    const initialPage = useInitialPage ? initialAllWorkorders : null;
                    if (workordersScope === allWorkordersTab) initialAllWorkorders = null;
                    if (reset && !initialPage) finishBusy = window.beginAppBusy?.();
                    const data = initialPage ?? await requestJson(url, { signal: controller.signal });
                    if (!isCurrentRequest()) return;

                    state.workordersHasMore = !!data.pagination?.has_more;
                    state.workordersPage = data.pagination?.next_page || state.workordersPage + 1;
                    state.workordersLoaded = true;
                    workordersCount.textContent = data.pagination.total;
                    workordersTotal.hidden = false;
                    workordersMore.hidden = !state.workordersHasMore;
                    workordersMore.innerHTML = state.workordersHasMore
                        ? '<span class="d-none d-sm-inline">Scroll for more</span><span class="d-sm-none">More</span>'
                        : '';
                    const { scrollTop, scrollLeft } = workordersScroll;
                    renderWorkorders(data.items || [], !reset);
                    if (reset) {
                        workordersScroll.scrollTop = scrollTop;
                        workordersScroll.scrollLeft = scrollLeft;
                    }
                    if (state.workordersHasMore) requestAnimationFrame(() => maybeLoadMoreWorkorders(0));
                } catch (error) {
                    if (error.name !== 'AbortError' && isCurrentRequest()) {
                        workordersMore.hidden = true;
                        if (state.workordersById.size) {
                            notify(error.message, 'error');
                        } else {
                            workordersRows.innerHTML = workorderStatusRow(escapeHtml(error.message), 'danger');
                        }
                    }
                } finally {
                    finishBusy?.();
                    if (requestSeq === state.workordersRequestSeq) {
                        state.workordersLoading = false;
                        state.workordersRequestController = null;
                        workorderTable.removeAttribute('aria-busy');
                    }
                }
            }

            function maybeLoadMoreWorkorders(threshold) {
                if (activeWorkordersScope() === null || !state.workordersLoaded || !state.workordersHasMore || state.workordersLoading) return;
                if (!workordersScroll.clientHeight) return;

                const remaining = workordersScroll.scrollHeight - workordersScroll.scrollTop - workordersScroll.clientHeight;
                if (remaining <= threshold) loadWorkorders(false);
            }

            function initWorkorderEdgeScroll() {
                let frame = 0;
                let direction = 0;
                let enteredAt = null;
                let lastFrameAt = null;

                function stop() {
                    if (frame) cancelAnimationFrame(frame);
                    frame = 0;
                    direction = 0;
                    enteredAt = null;
                    lastFrameAt = null;
                }

                function scroll(now) {
                    if (shell.inert || approvalTrigger || workordersScroll.scrollWidth <= workordersScroll.clientWidth
                        || document.querySelector('.marketing-workorder-choice-menu.show, .modal.show, .flatpickr-calendar.open')) {
                        stop();
                        return;
                    }

                    enteredAt ??= now;
                    if (now - enteredAt >= 180) {
                        const elapsed = Math.min(now - lastFrameAt, 32);
                        const previous = workordersScroll.scrollLeft;
                        workordersScroll.scrollLeft += direction * Math.max(1, elapsed * .65);
                        // A reserved scrollbar gutter can make the reported width exceed the actual scroll range.
                        if (workordersScroll.scrollLeft === previous) {
                            stop();
                            return;
                        }
                    }
                    lastFrameAt = now;
                    frame = requestAnimationFrame(scroll);
                }

                shell.addEventListener('pointermove', (event) => {
                    if (event.pointerType !== 'mouse' || event.buttons || !workordersScroll.clientWidth) {
                        stop();
                        return;
                    }

                    const bounds = workordersScroll.getBoundingClientRect();
                    const left = bounds.left + workordersScroll.clientLeft;
                    const right = left + workordersScroll.clientWidth;
                    const top = bounds.top + workordersScroll.clientTop;
                    const bottom = top + workordersScroll.clientHeight;
                    if (event.clientY < top || event.clientY >= bottom) {
                        stop();
                        return;
                    }

                    const nextDirection = event.clientX <= left + 22 ? -1 : event.clientX >= right - 22 ? 1 : 0;
                    if (nextDirection === direction) return;

                    stop();
                    if (!nextDirection) return;
                    direction = nextDirection;
                    frame = requestAnimationFrame(scroll);
                });
                shell.addEventListener('pointerleave', stop);
                shell.addEventListener('pointerdown', stop);
                window.addEventListener('blur', stop);
                window.addEventListener('resize', stop);
            }

            function formatSalesMoney(value) {
                if (value === null || value === undefined || value === '') return '-';

                const amount = Number(value);
                if (!Number.isFinite(amount)) return escapeHtml(value);

                const decimals = Math.abs(amount - Math.round(amount)) < 0.005 ? 0 : 2;
                return `$${amount.toLocaleString('en-US', {
                    minimumFractionDigits: decimals,
                    maximumFractionDigits: decimals,
                })}`;
            }

            function salesReportMode() {
                const checked = Array.from(salesReportModeInputs || []).find((input) => input.checked);
                return ['customer', 'aircraft', 'component'].includes(checked?.value)
                    ? checked.value
                    : 'customer';
            }

            function selectedSalesReportAircraftLabel() {
                const option = salesReportAircraft?.selectedOptions?.[0];
                return option?.value ? option.textContent.trim() : '';
            }

            function selectedSalesReportComponentLabel() {
                const option = salesReportComponent?.selectedOptions?.[0];
                return option?.value ? option.textContent.trim() : '';
            }

            function selectedSalesReportTargetLabel(mode = salesReportMode()) {
                if (mode === 'aircraft') return selectedSalesReportAircraftLabel();
                if (mode === 'component') return selectedSalesReportComponentLabel();

                return state.selectedCustomer?.name || '';
            }

            function salesReportColumnCount(mode = salesReportMode()) {
                if (mode === 'component') return 8;
                if (mode === 'aircraft') return 7;

                return 6;
            }

            function setSalesReportMessage(message) {
                salesReportRows.innerHTML = `<tr><td colspan="${salesReportColumnCount()}" class="text-center text-muted py-4">${message}</td></tr>`;
            }

            function updateSalesReportModeUi() {
                state.salesReportMode = salesReportMode();
                const isAircraft = state.salesReportMode === 'aircraft';
                const isComponent = state.salesReportMode === 'component';
                if (salesReportAircraftWrap) {
                    salesReportAircraftWrap.hidden = !isAircraft;
                    salesReportAircraftWrap.classList.toggle('has-clear', isAircraft && !!salesReportAircraft?.value);
                }
                if (salesReportComponentWrap) {
                    salesReportComponentWrap.hidden = !isComponent;
                    salesReportComponentWrap.classList.toggle('has-clear', isComponent && !!salesReportComponent?.value);
                }
                document.querySelectorAll('[data-sales-report-aircraft-col]').forEach((el) => {
                    el.hidden = !isComponent;
                });
                document.querySelectorAll('[data-sales-report-customer-col]').forEach((el) => {
                    el.hidden = !(isAircraft || isComponent);
                });

                if (salesReportCompany) {
                    salesReportCompany.textContent = selectedSalesReportTargetLabel(state.salesReportMode);
                }
                if (salesReportNote) {
                    const noteByMode = {
                        customer: 'Report based on one customer',
                        aircraft: 'Report based on one A/C type',
                        component: 'Report based on one component',
                    };
                    salesReportNote.textContent = `*NOTE: ${noteByMode[state.salesReportMode]}`;
                }
            }

            function initMarketingReportAircraftSelects(root = document) {
                if (!window.jQuery?.fn?.select2) return;

                window.jQuery(root).find('.marketing-report-aircraft-select, .marketing-report-component-select').each(function () {
                    const $select = window.jQuery(this);
                    if ($select.data('select2')) return;
                    const isComponent = $select.hasClass('marketing-report-component-select');

                    $select.select2({
                        width: '100%',
                        placeholder: isComponent ? 'Select Component' : 'Select A/C Type',
                        allowClear: true,
                        dropdownParent: window.jQuery(document.body),
                    });

                    if (isComponent) {
                        $select
                            .off('select2:open.marketingReportComponentWidth')
                            .on('select2:open.marketingReportComponentWidth', () => {
                                const dropdowns = document.querySelectorAll('.select2-container--open .select2-dropdown');
                                dropdowns[dropdowns.length - 1]?.classList.add('marketing-report-component-dropdown');
                            });
                    }
                });
            }

            function renderSalesReport(report) {
                if (!salesReportRows) return;

                const rows = report?.rows || [];
                const mode = ['customer', 'aircraft', 'component'].includes(report?.report_type)
                    ? report.report_type
                    : salesReportMode();
                const isAircraft = mode === 'aircraft';
                const isComponent = mode === 'component';
                const showsCustomer = isAircraft || isComponent;
                const colspan = salesReportColumnCount(mode);
                const totalColspan = colspan - 2;

                document.querySelectorAll('[data-sales-report-aircraft-col]').forEach((el) => {
                    el.hidden = !isComponent;
                });
                document.querySelectorAll('[data-sales-report-customer-col]').forEach((el) => {
                    el.hidden = !showsCustomer;
                });

                if (salesReportCompany) {
                    salesReportCompany.textContent = selectedSalesReportTargetLabel(mode)
                        || (isAircraft ? rows[0]?.aircraft_type : rows[0]?.company)
                        || '';
                }

                if (salesReportWarning) {
                    salesReportWarning.hidden = !report?.warning;
                    salesReportWarning.textContent = report?.warning || '';
                }

                if (salesReportNote) {
                    salesReportNote.textContent = `*NOTE: ${report?.note || 'Report based on one customer'}`;
                }

                if (!rows.length) {
                    salesReportRows.innerHTML = `<tr><td colspan="${colspan}" class="text-center text-muted py-4">No sales report rows</td></tr>`;
                    return;
                }

                const html = rows.map((row) => {
                    return `
<tr>
  ${isComponent ? `<td title="${escapeHtml(row.aircraft_type || '')}">${escapeHtml(row.aircraft_type || '-')}</td>` : ''}
  ${showsCustomer ? `<td title="${escapeHtml(row.company || '')}">${escapeHtml(row.company || '-')}</td>` : ''}
  <td>${escapeHtml(row.wo_number || '-')}</td>
  <td title="${escapeHtml(row.part_number || '')}">${escapeHtml(row.part_number || '-')}</td>
  <td title="${escapeHtml(row.serial_number || '')}">${escapeHtml(row.serial_number || '-')}</td>
  <td title="${escapeHtml(row.description || '')}">${escapeHtml(row.description || '-')}</td>
  <td class="marketing-sales-report-money">${formatSalesMoney(row.invoiced_amount)}</td>
  <td>${escapeHtml(row.date_label || report?.period_label || '-')}</td>
</tr>`;
                }).join('');

                salesReportRows.innerHTML = `${html}
<tr class="marketing-sales-report-total">
  <td colspan="${totalColspan}" class="text-end">TOTAL</td>
  <td class="marketing-sales-report-money">${formatSalesMoney(report?.total ?? 0)}</td>
  <td></td>
</tr>`;
            }

            async function loadSalesReport(reset = false) {
                if (!salesReportRows) return;

                const mode = salesReportMode();
                state.salesReportMode = mode;
                updateSalesReportModeUi();

                if (salesReportWarning) {
                    salesReportWarning.hidden = true;
                    salesReportWarning.textContent = '';
                }

                if (mode === 'customer' && !state.selectedCustomer) {
                    if (salesReportCompany) salesReportCompany.textContent = '';
                    setSalesReportMessage('Select company');
                    return;
                }

                if (mode === 'aircraft' && !salesReportAircraft?.value) {
                    if (salesReportCompany) salesReportCompany.textContent = '';
                    setSalesReportMessage('Select A/C Type');
                    return;
                }

                if (mode === 'component' && !salesReportComponent?.value) {
                    if (salesReportCompany) salesReportCompany.textContent = '';
                    setSalesReportMessage('Select Component');
                    return;
                }

                if (state.salesReportLoading) return;
                state.salesReportLoading = true;
                const requestSeq = ++state.salesReportRequestSeq;

                if (reset) {
                    state.salesReportLoaded = false;
                    if (salesReportCompany) {
                        salesReportCompany.textContent = selectedSalesReportTargetLabel(mode);
                    }
                    setSalesReportMessage(loadingHtml('Loading'));
                }

                salesReportRefresh && (salesReportRefresh.disabled = true);
                salesReportPrint && (salesReportPrint.disabled = true);

                try {
                    const params = {
                        date_from: salesReportDateFrom?.value || '',
                        date_to: salesReportDateTo?.value || '',
                    };
                    let url;
                    if (mode === 'aircraft') {
                        url = `${routes.aircraftSalesReport}?${queryString({ ...params, plane_id: salesReportAircraft?.value || '' })}`;
                    } else if (mode === 'component') {
                        url = `${routes.componentSalesReport}?${queryString({ ...params, manual_id: salesReportComponent?.value || '' })}`;
                    } else {
                        url = `${urlFor(routes.salesReport, state.selectedCustomer.id)}?${queryString(params)}`;
                    }
                    const report = await requestJson(url, { method: 'GET', headers: { 'Content-Type': 'application/json' } });
                    if (requestSeq !== state.salesReportRequestSeq) return;
                    renderSalesReport(report);
                    state.salesReportLoaded = true;
                } catch (error) {
                    if (requestSeq !== state.salesReportRequestSeq) return;
                    const colspan = salesReportColumnCount(mode);
                    salesReportRows.innerHTML = `<tr><td colspan="${colspan}" class="text-center text-danger py-4">${escapeHtml(error.message)}</td></tr>`;
                } finally {
                    if (requestSeq === state.salesReportRequestSeq) {
                        state.salesReportLoading = false;
                        salesReportRefresh && (salesReportRefresh.disabled = false);
                        salesReportPrint && (salesReportPrint.disabled = false);
                    }
                }
            }

            async function printSalesReport() {
                if (!state.salesReportLoaded) {
                    await loadSalesReport(true);
                }

                if (!state.salesReportLoaded) return;

                document.body.classList.add('is-marketing-sales-report-print');
                document.documentElement.classList.add('is-marketing-sales-report-print');
                window.print();
                window.setTimeout(() => {
                    document.body.classList.remove('is-marketing-sales-report-print');
                    document.documentElement.classList.remove('is-marketing-sales-report-print');
                }, 800);
            }

            window.addEventListener('afterprint', () => {
                document.body.classList.remove('is-marketing-sales-report-print');
                document.documentElement.classList.remove('is-marketing-sales-report-print');
            });

            function normalizePhotoPayload(data) {
                if (Array.isArray(data.photos)) {
                    const items = data.photos.map((item) => ({
                        thumb: item.thumb_url || item.thumb || item.big_url || item.big || '',
                        big: item.big_url || item.big || item.thumb_url || item.thumb || '',
                        label: item.alt || item.name || 'Photo',
                    })).filter((item) => item.big || item.thumb);
                    return items.length ? [{ key: 'photos', label: 'Photos', items }] : [];
                }

                const groups = data.groups || {};
                const media = data.media || {};
                return Object.entries(groups).map(([group, label]) => {
                    const items = (media[group] || []).map((item, index) => ({
                        thumb: item.thumb || item.thumb_url || item.big || item.big_url || '',
                        big: item.big || item.big_url || item.thumb || item.thumb_url || '',
                        label: item.name || item.file_name || `${label || group} ${index + 1}`,
                    })).filter((item) => item.big || item.thumb);

                    return { key: group, label: label || group, items };
                }).filter((group) => group.items.length);
            }

            function marketingPhotoThumbnail(url, size) {
                const thumbnail = new URL(url, window.location.href);
                thumbnail.searchParams.set('size', size);
                thumbnail.searchParams.set('preview', '2');
                return thumbnail.href;
            }

            function applyMarketingFilePreviewSize(value) {
                const size = marketingFilePreviewSteps.includes(Number(value)) ? Number(value) : 128;
                marketingFilePreviewSize.value = String(marketingFilePreviewSteps.indexOf(size));
                marketingFilePreviewSize.setAttribute('aria-valuetext', `${size}px`);
                marketingFilePreviewSizeValue.value = `${size}px`;
                mediaBody.style.setProperty('--marketing-file-preview-size', `${size}px`);
                marketingManagerFilesList.querySelectorAll('[data-marketing-main-thumb]').forEach(image => {
                    image.src = marketingPhotoThumbnail(image.dataset.marketingMainThumb, size);
                });
            }

            function renderMarketingMainPhotos(workspace) {
                const groups = workspace.photoGroups;
                if (!groups.length) {
                    marketingManagerFilesList.innerHTML = '<div class="marketing-empty">No photos in Main.</div>';
                    return;
                }

                const groupName = `marketing-${workspace.workorderId}-photos`;
                const size = marketingFilePreviewSteps[Number(marketingFilePreviewSize.value)];
                marketingManagerFilesList.innerHTML = groups.map(group => `
<section class="marketing-media-group">
  <h6 class="marketing-media-group-title">${escapeHtml(group.label)} <span class="badge bg-secondary">${group.items.length}</span></h6>
  <div class="marketing-media-grid">${group.items.map(item => {
      const thumb = item.thumb || item.big;
      return `<a class="marketing-media-thumb" href="${escapeHtml(item.big)}" data-fancybox="${groupName}-${escapeHtml(slugForAttribute(group.key))}"
                 data-caption="${escapeHtml(item.label)}" title="${escapeHtml(item.label)}">
        <img loading="lazy" src="${escapeHtml(marketingPhotoThumbnail(thumb, size))}" data-marketing-main-thumb="${escapeHtml(thumb)}" alt="${escapeHtml(item.label)}">
      </a>`;
  }).join('')}</div>
</section>`).join('');
            }

            function marketingFileIcon(mime) {
                if (String(mime || '').startsWith('image/')) return 'bi-file-earmark-image';
                if (String(mime || '').includes('pdf')) return 'bi-file-earmark-pdf';
                if (String(mime || '').includes('spreadsheet') || String(mime || '').includes('excel') || String(mime || '').includes('csv')) return 'bi-file-earmark-spreadsheet';
                if (String(mime || '').includes('word')) return 'bi-file-earmark-word';
                return 'bi-file-earmark';
            }

            function renderManagerFiles(files, workspace) {
                if (!files.length) {
                    marketingManagerFilesList.innerHTML = '<div class="marketing-empty">No files in this category.</div>';
                    return;
                }

                const previewGroup = `marketing-manager-${workspace.workorderId}`;
                marketingManagerFilesList.innerHTML = `<div class="marketing-file-gallery-grid">${files.map(file => {
                    const recipients = (file.recipients || []).join(', ');
                    const name = escapeHtml(file.display_name);
                    const previewUrl = escapeHtml(file.urls.preview);
                    const downloadUrl = escapeHtml(file.urls.download);
                    const fileInfo = [file.category_label, file.size_label, file.uploader_name, file.uploaded_at, file.comment, file.notification_label, recipients]
                        .filter(Boolean).join(' · ');
                    const image = String(file.mime_type).startsWith('image/') && file.is_previewable;
                    const pdf = file.mime_type === 'application/pdf' && file.is_previewable;
                    let previewAttrs = '';
                    if (image) previewAttrs = `data-fancybox="${previewGroup}-images" data-type="image" data-caption="${name}"`;
                    else if (pdf) previewAttrs = `data-fancybox="${previewGroup}-pdfs" data-type="iframe" data-options='{"iframe":{"preload":false,"css":{"width":"90vw","height":"85vh"}}}' data-caption="${name}"`;
                    else if (file.is_previewable) previewAttrs = 'target="_blank" rel="noopener"';

                    return `
<article class="marketing-file-item" data-marketing-file-id="${Number(file.id)}">
  <a class="marketing-file-preview" href="${file.is_previewable ? previewUrl : downloadUrl}" ${previewAttrs}
     aria-label="${file.is_previewable ? 'Preview' : 'Download'} ${name}">
    ${image ? `<img loading="lazy" src="${previewUrl}" alt="">` : `<i class="bi ${marketingFileIcon(file.mime_type)}" aria-hidden="true"></i>`}
  </a>
  <div class="marketing-file-summary" title="${escapeHtml(fileInfo)}">
    <span class="marketing-file-name" title="${name}">${name}</span>
    <span class="text-muted">${escapeHtml(file.size_label)} · ${escapeHtml(file.uploader_name)}</span>
    <span class="text-muted">${escapeHtml(file.uploaded_at)}</span>
    <span class="text-muted">${escapeHtml(file.notification_label)}${recipients ? ` · ${escapeHtml(recipients)}` : ''}</span>
    ${file.comment ? `<span>${escapeHtml(file.comment)}</span>` : ''}
  </div>
  <div class="marketing-file-actions">
    <a class="btn btn-sm btn-outline-primary" href="${downloadUrl}" title="Download" aria-label="Download ${name}"><i class="bi bi-download"></i></a>
    ${file.can_delete ? `<button class="btn btn-sm btn-outline-danger js-marketing-file-delete" type="button" data-delete-url="${escapeHtml(file.urls.delete)}" data-file-name="${name}" title="Delete" aria-label="Delete ${name}"><i class="bi bi-trash"></i></button>` : ''}
  </div>
</article>`;
                }).join('')}</div>`;
            }

            function updateMarketingFileCategoryCounts(workspace) {
                const counts = new Map();
                for (const file of workspace.managerFiles) {
                    counts.set(file.category, (counts.get(file.category) || 0) + 1);
                }
                counts.set('main_photos', workspace.mainPhotoCount);
                marketingFileCategory.querySelectorAll('[data-file-category-label]').forEach(option => {
                    option.textContent = workspace.uploadUrl
                        ? `${option.dataset.fileCategoryLabel} (${counts.get(option.value) || 0})`
                        : option.dataset.fileCategoryLabel;
                });
            }

            function applyManagerFileCategoryFilter() {
                const workspace = state.activeWorkorderFiles;
                if (!workspace) return;

                const category = marketingFileCategory.value;
                if (workspace.error) {
                    marketingManagerFilesList.innerHTML = `<div class="marketing-empty text-danger">${escapeHtml(workspace.error)}</div>`;
                } else if (!category) {
                    marketingManagerFilesList.innerHTML = '<div class="marketing-empty">Choose a category to view files.</div>';
                } else if (!workspace.uploadUrl) {
                    marketingManagerFilesList.innerHTML = `<div class="marketing-empty">${loadingHtml('Loading')}</div>`;
                } else if (category === 'main_photos') {
                    if (workspace.photoGroups) renderMarketingMainPhotos(workspace);
                    else loadMarketingMainPhotos(workspace);
                } else {
                    renderManagerFiles(workspace.managerFiles.filter(file => file.category === category), workspace);
                }
            }

            function updateWorkorderFileSummary(workspace, summary) {
                const workorder = state.workordersById.get(workspace.workorderId);
                if (!workorder || !summary) return;

                const count = Number(summary.manager_count || 0);
                const unreadCount = Number(summary.unread_count || 0);
                workorder.marketing_file_count = count;
                workorder.marketing_unread_file_count = unreadCount;

                const button = workordersRows.querySelector(`.js-marketing-files[data-workorder-id="${workspace.workorderId}"]`);
                if (!button) return;

                const countLabel = button.querySelector('.marketing-files-count');
                countLabel.textContent = String(count);
                countLabel.classList.toggle('has-files', count > 0);

                const unreadLabel = button.querySelector('.marketing-files-unread');
                unreadLabel.textContent = String(unreadCount);
                unreadLabel.hidden = unreadCount === 0;
            }

            async function loadMarketingMainPhotos(workspace) {
                if (!workspace.mainPhotoCount) {
                    workspace.photoGroups = [];
                    renderMarketingMainPhotos(workspace);
                    return;
                }
                marketingManagerFilesList.innerHTML = `<div class="marketing-empty">${loadingHtml('Loading photos')}</div>`;
                if (workspace.photosLoading) return;
                workspace.photosLoading = true;
                try {
                    const photos = await requestJson(workspace.photosUrl);
                    workspace.photoGroups = normalizePhotoPayload(photos);
                    workspace.mainPhotoCount = workspace.photoGroups.reduce((count, group) => count + group.items.length, 0);
                    if (state.activeWorkorderFiles !== workspace) return;
                    updateMarketingFileCategoryCounts(workspace);
                    if (marketingFileCategory.value === 'main_photos') renderMarketingMainPhotos(workspace);
                } catch (error) {
                    if (state.activeWorkorderFiles === workspace && marketingFileCategory.value === 'main_photos') {
                        marketingManagerFilesList.innerHTML = `<div class="marketing-empty text-danger">${escapeHtml(error.message || 'Photos could not be loaded.')}</div>`;
                    }
                } finally {
                    workspace.photosLoading = false;
                }
            }

            function renderFilesWorkspace(data, workspace) {
                if (state.activeWorkorderFiles !== workspace) return;
                workspace.uploadUrl = data.urls.upload;
                workspace.notifyUrl = data.urls.notify;
                workspace.managerFiles = Array.isArray(data.manager_files) ? data.manager_files : [];
                const knownIds = new Set(workspace.managerFiles.map(file => file.id));
                marketingUploadedFiles = marketingUploadedFiles.filter(file => knownIds.has(file.id));
                workspace.photosUrl = data.production?.photos_url;
                if (!workspace.photoGroups) workspace.mainPhotoCount = Number(data.summary?.production_image_count || 0);
                updateMarketingFileCategoryCounts(workspace);
                updateWorkorderFileSummary(workspace, data.summary);
                applyManagerFileCategoryFilter();
                syncMarketingFileBatch();
                syncMarketingFileNotifications();
            }

            async function reloadActiveWorkorderFiles(workspace) {
                const data = await requestJson(workspace.filesUrl);
                renderFilesWorkspace(data, workspace);
            }

            const marketingFileUploadRules = {
                maxFiles: 10,
                maxBytes: 10 * 1024 * 1024,
                extensions: new Set(['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt']),
            };
            let marketingFileDragDepth = 0;

            function marketingFileValidationError(files) {
                if (files.length < 1) return 'Choose at least one file.';
                if (files.length > marketingFileUploadRules.maxFiles) return 'Choose no more than 10 files.';

                const unsupported = files.find(file => !marketingFileUploadRules.extensions.has(file.name.split('.').pop().toLowerCase()));
                if (unsupported) return `${unsupported.name}: this file type is not accepted.`;

                const tooLarge = files.find(file => file.size > marketingFileUploadRules.maxBytes);
                return tooLarge ? `${tooLarge.name}: the file is larger than 10 MB.` : '';
            }

            function refreshMarketingFileRecipients() {
                const search = marketingFileRecipientSearch.value.trim().toLowerCase();
                let visible = 0;
                let selected = 0;
                marketingFileRecipients.querySelectorAll('.marketing-file-recipient').forEach(label => {
                    label.hidden = !label.textContent.toLowerCase().includes(search);
                    if (!label.hidden) visible++;
                    if (label.querySelector('input').checked) selected++;
                });
                marketingFileNoRecipients.hidden = visible > 0;
                marketingFileRecipientCount.textContent = selected ? `(${selected})` : '';
                marketingFileSendEmail.disabled = selected === 0;
                if (!selected) marketingFileSendEmail.checked = false;
                marketingNotifyFiles.disabled = !selected || !state.activeWorkorderFiles?.notifyUrl;
            }

            function renderMarketingFileNames(element, names) {
                element.replaceChildren(...names.map(name => {
                    const item = document.createElement('li');
                    item.textContent = name;
                    return item;
                }));
            }

            function syncMarketingFileBatch() {
                const workspace = state.activeWorkorderFiles;
                const count = marketingPendingFiles.length;
                marketingFileCategoryPrompt.hidden = !count || !!workspace?.saving;
                marketingRetryFileBatch.hidden = !workspace?.uploadFailed;
                marketingFileDropzone.classList.toggle('has-files', count > 0);
                marketingPendingFileCount.textContent = String(count);
                marketingFileDropzoneStatus.textContent = workspace?.saving
                    ? 'Uploading files…'
                    : count ? `${count} ${count === 1 ? 'file' : 'files'} waiting to upload.`
                    : 'Up to 10 files, 10 MB each. PDF, images, Word, Excel, CSV or TXT.';
                renderMarketingFileNames(marketingPendingFileNames, marketingPendingFiles.map(file => file.name));
                marketingFileUploadForm.elements.display_name.disabled = count > 1;
            }

            function resetMarketingFileBatch() {
                marketingPendingFiles = [];
                marketingFileInput.value = '';
                marketingFileUploadForm.reset();
                marketingFileUploadForm.querySelector('details').open = false;
                if (state.activeWorkorderFiles) state.activeWorkorderFiles.uploadFailed = false;
                syncMarketingFileBatch();
            }

            function syncMarketingFileNotifications() {
                marketingFileNotifyForm.hidden = marketingUploadedFiles.length === 0;
                marketingUploadedFileCount.textContent = String(marketingUploadedFiles.length);
                renderMarketingFileNames(marketingUploadedFileNames, marketingUploadedFiles.map(file => file.display_name));
                refreshMarketingFileRecipients();
            }

            function resetMarketingFileNotifications() {
                marketingUploadedFiles = [];
                marketingFileNotifyForm.reset();
                syncMarketingFileNotifications();
            }

            function marketingFilesBusy(workspace) {
                return workspace?.saving || workspace?.notifying || workspace?.deleting;
            }

            function stageMarketingFiles(fileList) {
                const workspace = state.activeWorkorderFiles;
                if (!workspace || marketingFilesBusy(workspace) || !fileList?.length) return;
                const firstBatch = marketingPendingFiles.length === 0;
                const files = [...marketingPendingFiles, ...fileList];
                const error = marketingFileValidationError(files);
                if (error) {
                    notify(error, 'error');
                    return;
                }

                marketingPendingFiles = files;
                if (firstBatch && marketingFileCategory.value !== 'main_photos') {
                    marketingUploadCategory.value = marketingFileCategory.value;
                }
                syncMarketingFileBatch();
                marketingFilesContent.scrollTop = 0;
                if (marketingUploadCategory.value) uploadMarketingFiles();
                else if (firstBatch) marketingUploadCategory.focus({ preventScroll: true });
            }

            function clearMarketingFileDragState() {
                marketingFileDragDepth = 0;
                marketingFileDropzone.classList.remove('is-dragover');
            }

            function isMarketingFileDrag(event) {
                return Array.from(event.dataTransfer?.types || []).includes('Files');
            }

            function syncMarketingFilesWindowButton() {
                const activeWorkorderId = Number(state.activeWorkorderFiles?.workorderId || 0);
                document.querySelectorAll('.js-marketing-files').forEach((button) => {
                    const isOpen = activeWorkorderId > 0 && Number(button.dataset.workorderId || 0) === activeWorkorderId;
                    button.classList.toggle('is-window-open', isOpen);
                    button.setAttribute('aria-pressed', isOpen ? 'true' : 'false');
                });
            }

            function marketingMediaPositionBounds() {
                if (!mediaDialogEl || !mediaDialogHeaderEl) return null;
                const dialogRect = mediaDialogEl.getBoundingClientRect();
                const headerRect = mediaDialogHeaderEl.getBoundingClientRect();
                const visibleHorizontal = Math.min(120, Math.max(72, dialogRect.width * .08));
                const visibleHeader = Math.min(36, Math.max(28, headerRect.height * .6));

                return {
                    minLeft: visibleHorizontal - dialogRect.width,
                    maxLeft: window.innerWidth - visibleHorizontal,
                    minTop: visibleHeader - headerRect.height,
                    maxTop: window.innerHeight - visibleHeader,
                };
            }

            function positionMarketingMediaDialog(left, top) {
                if (!mediaDialogEl) return;
                const bounds = marketingMediaPositionBounds();
                if (!bounds) return;
                const clampedLeft = Math.min(bounds.maxLeft, Math.max(bounds.minLeft, left));
                const clampedTop = Math.min(bounds.maxTop, Math.max(bounds.minTop, top));

                mediaDialogEl.style.left = `${Math.round(clampedLeft)}px`;
                mediaDialogEl.style.top = `${Math.round(clampedTop)}px`;
            }

            function beginMarketingMediaDrag(event) {
                if (!mediaDialogEl || event.button !== 0 || event.target.closest('button, a, input, select, textarea, label')) return;
                const rect = mediaDialogEl.getBoundingClientRect();
                marketingMediaDrag = {
                    pointerId: event.pointerId,
                    handle: event.currentTarget,
                    startX: event.clientX,
                    startY: event.clientY,
                    startLeft: rect.left,
                    startTop: rect.top,
                };

                mediaDialogEl.style.position = 'fixed';
                mediaDialogEl.style.width = `${Math.round(rect.width)}px`;
                mediaDialogEl.style.maxWidth = 'none';
                mediaDialogEl.style.margin = '0';
                mediaDialogEl.style.right = 'auto';
                mediaDialogEl.style.bottom = 'auto';
                mediaDialogEl.style.transform = 'none';
                mediaDialogEl.style.transition = 'none';
                mediaDialogEl.dataset.dragPositioned = '1';
                positionMarketingMediaDialog(rect.left, rect.top);
                mediaDialogEl.classList.add('is-dragging');
                try {
                    event.currentTarget.setPointerCapture?.(event.pointerId);
                } catch (_) {}
                event.preventDefault();
            }

            function moveMarketingMediaDialog(event) {
                if (!marketingMediaDrag || event.pointerId !== marketingMediaDrag.pointerId) return;
                positionMarketingMediaDialog(
                    marketingMediaDrag.startLeft + event.clientX - marketingMediaDrag.startX,
                    marketingMediaDrag.startTop + event.clientY - marketingMediaDrag.startY,
                );
                event.preventDefault();
            }

            function endMarketingMediaDrag(event) {
                if (!marketingMediaDrag || event.pointerId !== marketingMediaDrag.pointerId) return;
                try {
                    marketingMediaDrag.handle.releasePointerCapture?.(event.pointerId);
                } catch (_) {}
                marketingMediaDrag = null;
                mediaDialogEl?.classList.remove('is-dragging');
            }

            function resetMarketingMediaDialogPosition() {
                marketingMediaDrag = null;
                if (!mediaDialogEl) return;
                mediaDialogEl.classList.remove('is-dragging');
                delete mediaDialogEl.dataset.dragPositioned;
                ['position', 'width', 'max-width', 'margin', 'left', 'right', 'top', 'bottom', 'transform', 'transition']
                    .forEach((property) => mediaDialogEl.style.removeProperty(property));
            }

            function keepMarketingMediaDialogReachable() {
                if (!mediaDialogEl || mediaDialogEl.dataset.dragPositioned !== '1') return;
                const rect = mediaDialogEl.getBoundingClientRect();
                positionMarketingMediaDialog(rect.left, rect.top);
            }

            async function openWorkorderFiles(button, linkedCategory = '') {
                const url = button.dataset.filesUrl;
                const woLabel = button.dataset.woLabel || 'WO';
                const workorderId = Number(button.dataset.workorderId || 0);
                if (!url || !workorderId) return;

                const workspace = { workorderId, filesUrl: url, uploadUrl: '', managerFiles: [], photoGroups: null };
                state.activeWorkorderFiles = workspace;
                syncMarketingFilesWindowButton();
                mediaWoNumber.textContent = woLabel;
                const categoryExists = [...marketingFileCategory.options].some(option => option.value === linkedCategory);
                marketingFileCategory.value = categoryExists ? linkedCategory : '';
                marketingFilesContent.scrollTop = 0;
                resetMarketingFileBatch();
                resetMarketingFileNotifications();
                updateMarketingFileCategoryCounts(workspace);
                applyManagerFileCategoryFilter();
                bootstrap.Modal.getOrCreateInstance(mediaModalEl).show();

                try {
                    await reloadActiveWorkorderFiles(workspace);
                    if (state.activeWorkorderFiles === workspace) uploadMarketingFiles();
                } catch (error) {
                    if (state.activeWorkorderFiles !== workspace) return;
                    workspace.error = error.message;
                    applyManagerFileCategoryFilter();
                }
            }

            async function uploadMarketingFiles() {
                const workspace = state.activeWorkorderFiles;
                const selectedCategory = marketingUploadCategory.value;
                if (!workspace?.uploadUrl || marketingFilesBusy(workspace)
                    || !selectedCategory || !marketingPendingFiles.length) return;

                const formData = new FormData(marketingFileUploadForm);
                const count = marketingPendingFiles.length;
                marketingPendingFiles.forEach(file => formData.append('files[]', file));
                workspace.saving = true;
                workspace.uploadFailed = false;
                marketingFileUploadForm.inert = true;
                marketingFileNotifyForm.inert = true;
                marketingFileInput.disabled = true;
                syncMarketingFileBatch();

                try {
                    const data = await requestFormData(workspace.uploadUrl, formData);
                    if (state.activeWorkorderFiles !== workspace) return;
                    const uploadedIds = new Set(data.uploaded_file_ids || []);
                    marketingUploadedFiles.push(...data.manager_files.filter(file => uploadedIds.has(file.id)));
                    resetMarketingFileBatch();
                    marketingFileCategory.value = selectedCategory;
                    renderFilesWorkspace(data, workspace);
                    marketingFilesContent.scrollTop = 0;
                    notify(count === 1 ? 'File uploaded' : `${count} files uploaded`);
                } catch (error) {
                    workspace.uploadFailed = true;
                    notify(error.message, 'error');
                } finally {
                    workspace.saving = false;
                    if (state.activeWorkorderFiles === workspace) {
                        marketingFileUploadForm.inert = false;
                        marketingFileNotifyForm.inert = false;
                        marketingFileInput.disabled = false;
                        syncMarketingFileBatch();
                    }
                }
            }

            async function notifyMarketingFileRecipients(event) {
                event.preventDefault();
                const workspace = state.activeWorkorderFiles;
                if (!workspace?.notifyUrl || marketingFilesBusy(workspace) || !marketingUploadedFiles.length) return;

                const formData = new FormData(marketingFileNotifyForm);
                const recipients = formData.getAll('recipient_ids[]');
                if (!recipients.length) return;
                const fileIds = marketingUploadedFiles.slice(0, 100).map(file => file.id);
                workspace.notifying = true;
                marketingFileNotifyForm.inert = true;
                marketingFileInput.disabled = true;
                marketingNotifyFiles.textContent = 'Notifying…';

                try {
                    const data = await requestJson(workspace.notifyUrl, {
                        method: 'POST',
                        body: JSON.stringify({
                            file_ids: fileIds,
                            recipient_ids: recipients,
                            send_email: formData.has('send_email'),
                        }),
                    });
                    if (state.activeWorkorderFiles !== workspace) return;
                    marketingUploadedFiles = marketingUploadedFiles.slice(fileIds.length);
                    if (!marketingUploadedFiles.length) resetMarketingFileNotifications();
                    renderFilesWorkspace(data, workspace);
                    notify('Recipients notified');
                } catch (error) {
                    notify(error.message, 'error');
                } finally {
                    workspace.notifying = false;
                    if (state.activeWorkorderFiles === workspace) {
                        marketingFileNotifyForm.inert = false;
                        marketingFileInput.disabled = false;
                        marketingNotifyFiles.textContent = 'Notify';
                    }
                }
            }

            function activeWorkordersScope() {
                if (state.activeTab === allWorkordersTab) return allWorkordersTab;
                return state.activeTab === 'workorders' ? state.selectedId : null;
            }

            function mountWorkorders(scope) {
                if (scope === null || state.workordersScope === scope) return;

                const allCompanies = scope === allWorkordersTab;
                workorderColumnsButton.hidden = !allCompanies;
                const filters = state.workordersScope === null && initialWorkorderSearch
                    ? { wo_q: initialWorkorderSearch }
                    : savedWorkorderFilters[workorderFilterView(scope)];

                disposeWorkorderTooltips(workordersRows);
                state.workordersRequestController?.abort();
                state.workordersRequestController = null;
                state.workordersScope = scope;
                state.workordersLoaded = false;
                state.workordersLoading = false;
                state.workordersHasMore = false;
                state.workordersRequestSeq += 1;
                state.workordersById.clear();
                workorderTable.removeAttribute('aria-busy');

                const head = allCompanies ? allWorkordersHead : customerWorkordersHead;
                if (workorderTable.tHead !== head) {
                    disposeWorkorderTooltips(workorderTable.tHead);
                    workorderTable.tHead.replaceWith(head);
                }
                const pane = allCompanies ? allWorkordersPane : workordersPane;
                if (workordersSection.parentElement !== pane) pane.prepend(workordersSection);
                workordersRows.innerHTML = workorderStatusRow(loadingHtml('Loading'));
                workordersTotal.hidden = true;
                workordersMore.hidden = true;
                workordersScroll.scrollLeft = 0;
                applyWorkorderFilters(filters);
                window.initProjectDatePickers?.(workordersSection);
                updateWorkorderFilterStates();
            }

            function renderActiveCustomerPane() {
                const allCompanies = state.activeTab === allWorkordersTab;
                if (!allCompanies) closeWorkorderApproval();
                detail.hidden = allCompanies;
                allWorkordersPane.hidden = !allCompanies;
                detailBody.classList.toggle('is-workorders', !allCompanies && state.customerTab === 'workorders' && !detailTabs.hidden);
                detailBody.querySelectorAll('.marketing-pane').forEach((pane) => {
                    pane.classList.toggle('is-active', !detailTabs.hidden && pane.dataset.pane === state.customerTab);
                });
                detailTabs.querySelectorAll('.marketing-tab').forEach((btn) => {
                    const active = btn.dataset.tab === state.customerTab;
                    btn.classList.toggle('is-active', active);
                    btn.setAttribute('aria-selected', String(active));
                });
                mountWorkorders(activeWorkordersScope());
                renderSalesNavigation();
            }

            function renderSalesNavigation() {
                const showNotifications = state.activeTab === notificationsTab;
                const activeButton = showNotifications ? notificationsButton
                    : state.activeTab === allWorkordersTab ? workordersButton : customersButton;
                [workordersButton, customersButton, notificationsButton].forEach((button) => {
                    const active = button === activeButton && !companyInfoOpen;
                    button.classList.toggle('is-active', active);
                    button.setAttribute('aria-pressed', String(active));
                });
                shell.hidden = showNotifications;
                notificationsPane.hidden = !showNotifications;
                const activateNotifications = showNotifications && !companyInfoOpen && notificationsPane.inert;
                notificationsPane.inert = !showNotifications || companyInfoOpen;
                if (activateNotifications) notificationsPane.dispatchEvent(new Event('sales-notifications-shown'));
            }

            function renderCustomerDetails() {
                const showCustomer = Boolean(state.selectedCustomer);
                detailTabs.hidden = !showCustomer;
                companyInfoEmpty.hidden = showCustomer;
                renderActiveCustomerPane();
            }

            function syncCustomerInteraction() {
                shell.inert = !companyInfoViewport.hidden;
                detailBody.inert = state.switchingCustomer;
            }

            function setCompanyInfoVisible(visible) {
                companyInfoOpen = visible;
                companyInfoButton.setAttribute('aria-expanded', String(visible));
                companyInfoButton.classList.toggle('is-active', visible);
                if (!visible && companyInfoPanel.contains(document.activeElement)) {
                    companyInfoButton.focus({ preventScroll: true });
                }
                if (visible) closeWorkorderApproval();
                companyInfoPanel.inert = !visible;
                companyInfoViewport.hidden = !visible;
                renderSalesNavigation();
                syncCustomerInteraction();
            }

            function loadActiveCustomerTab() {
                if (activeWorkordersScope() !== null && !state.workordersLoaded && !state.workordersLoading) {
                    return loadWorkorders(true);
                }
                if (!state.selectedCustomer) return;
                if (state.activeTab === 'sales_report' && !state.salesReportLoaded) {
                    return loadSalesReport(true);
                }
            }

            function syncSalesTabUrl(tab = state.activeTab) {
                const url = new URL(window.location.href);
                url.searchParams.set('tab', tab);
                if (tab === notificationsTab || tab === companyInfoTab) {
                    url.searchParams.delete('files');
                    url.searchParams.delete('file_category');
                }
                if (tab === notificationsTab) url.searchParams.delete('wo');
                window.history.replaceState({}, '', url.toString());
            }

            let salesTabSave = Promise.resolve();
            function saveSalesTabs(preferences) {
                salesTabSave = salesTabSave.then(() => Promise.all(Object.entries(preferences).map(([key, value]) =>
                    window.UserUiSettings?.set(scope, key, value, { keepalive: true, spinner: false })
                ))).catch(() => {});
            }

            function saveCompanyInfoSelection(visible) {
                syncSalesTabUrl(visible ? companyInfoTab : state.activeTab);
                saveSalesTabs({ [tabKey]: state.activeTab, [companyInfoOpenKey]: visible });
            }

            async function showActiveSection({ showOverview = false, persist = true } = {}) {
                if (showOverview) await switchTab(defaultTab, persist, { skipUnsavedCheck: true });
                const wasOpen = companyInfoOpen;
                setCompanyInfoVisible(false);
                if (persist && wasOpen) saveCompanyInfoSelection(false);
                await loadActiveCustomerTab();
            }

            async function switchTab(tab, persist = true, options = {}) {
                if (!allowedTabs.includes(tab)) tab = defaultTab;
                if (tab === state.activeTab) return true;
                if (!options.skipUnsavedCheck && hasUnsavedChanges()) {
                    if (!(await confirmDiscardUnsavedChanges())) return false;
                    renderDetail();
                }

                state.activeTab = tab;
                if (customerTabs.includes(tab)) state.customerTab = tab;
                renderActiveCustomerPane();

                if (persist) {
                    syncSalesTabUrl();
                    saveSalesTabs({ [tabKey]: tab, [customerTabKey]: state.customerTab });
                }

                if (!companyInfoOpen) loadActiveCustomerTab();
                return true;
            }

            async function openSalesSection(tab) {
                if (state.switchingCustomer || !await switchTab(tab)) return;
                if (companyInfoOpen) await showActiveSection();
            }

            function closeCompanyInfo() {
                if (state.switchingCustomer || !companyInfoOpen) return false;
                showActiveSection();
                return true;
            }

            setupEstimateEmailSettings();
            workordersButton.addEventListener('click', () => openSalesSection(allWorkordersTab));
            customersButton.addEventListener('click', () => openSalesSection(state.customerTab));
            notificationsButton.addEventListener('click', () => openSalesSection(notificationsTab));
            companyInfoClose.addEventListener('click', closeCompanyInfo);
            companyInfoViewport.addEventListener('click', (event) => {
                if (event.target === companyInfoViewport && closeCompanyInfo()) {
                    companyInfoButton.focus({ preventScroll: true });
                }
            });
            document.addEventListener('keydown', (event) => {
                if (event.key !== 'Escape' || event.defaultPrevented || event.repeat) return;
                if (event.target?.closest?.('.modal, .select2-dropdown') || document.querySelector('.modal.show, .select2-container--open')) return;

                if (closeCompanyInfo()) event.preventDefault();
            });
            companyInfoButton.addEventListener('click', async () => {
                if (state.switchingCustomer) return;
                if (companyInfoOpen) {
                    closeCompanyInfo();
                    return;
                }

                if (hasUnsavedChanges()) {
                    if (!(await confirmDiscardUnsavedChanges())) return;
                    renderDetail();
                }
                setCompanyInfoVisible(true);
                saveCompanyInfoSelection(true);
            });

            rowsEl.addEventListener('click', (event) => {
                const row = event.target.closest('[data-customer-id]');
                if (row) openCustomer(row.dataset.customerId, { showOverview: true });
            });

            addressCategories?.addEventListener('click', (event) => {
                const button = event.target.closest('[data-address-category]');
                if (button) selectAddressCategory(button.dataset.addressCategory);
            });

            const scheduleCompanyFilterSave = debounce(saveFilters, 260);
            initFilterClearButtons();

            Object.entries(filterEls).forEach(([key, el]) => {
                if (key === 'country_id' && window.jQuery?.fn?.select2) {
                    window.jQuery(el).on('change.marketingFilters', applyCompanyFilterChange);
                } else {
                    el.addEventListener(el.type === 'search' ? 'input' : 'change', applyCompanyFilterChange);
                }
            });

            companySearchClear.addEventListener('click', () => {
                filterEls.q.value = '';
                applyCompanyFilterChange();
                filterEls.q.focus();
            });

            document.getElementById('marketingResetFilters').addEventListener('click', () => {
                setFilters({});
                applyCompanyFilterChange();
            });

            const deferredWorkorderFilterSaves = {
                all: debounce(() => saveWorkorderFilters('all'), 260),
                customer: debounce(() => saveWorkorderFilters('customer'), 260),
            };
            const debouncedWorkorderFilterReload = debounce((scopeAtEdit) => {
                if (activeWorkordersScope() === scopeAtEdit) reloadWorkordersForFilterChange();
            }, 260);
            function queueWorkorderFilterChange() {
                const view = rememberWorkorderFilters();
                deferredWorkorderFilterSaves[view]();
                debouncedWorkorderFilterReload(state.workordersScope);
            }

            initWorkorderChoiceFilters();
            initWorkorderColumnSettings();
            initWorkorderEdgeScroll();
            let workordersOnlyActiveSave = Promise.resolve();
            function saveWorkordersOnlyActive(enabled) {
                const url = new URL(window.location.href);
                url.searchParams.set('only_active', enabled ? '1' : '0');
                window.history.replaceState({}, '', url);
                workordersOnlyActiveSave = workordersOnlyActiveSave.then(() =>
                    window.UserUiSettings?.set(scope, workordersOnlyActiveKey, enabled, { keepalive: true, spinner: false }));
            }
            workordersOnlyActive.addEventListener('change', () => {
                saveWorkordersOnlyActive(workordersOnlyActive.checked);
                reloadWorkordersForFilterChange();
            });
            workordersResetFilters.addEventListener('click', () => {
                const url = new URL(window.location.href);
                url.searchParams.delete('wo');
                url.searchParams.delete('files');
                window.history.replaceState({}, '', url);
                applyWorkorderFilters({});
                changeWorkorderFilters();
                workordersSearch.focus({ preventScroll: true });
            });
            workordersSearch?.addEventListener('input', queueWorkorderFilterChange);
            workordersSearchClear?.addEventListener('click', clearWorkorderSearch);
            workordersCustomerClear.addEventListener('click', () => {
                workordersCustomerFilter.value = '';
                changeWorkorderFilters();
                workordersCustomerFilter.focus({ preventScroll: true });
            });
            workorderFilterInputs.forEach((input) => {
                if (input instanceof HTMLSelectElement) {
                    input.addEventListener('change', changeWorkorderFilters);
                    return;
                }
                input.addEventListener('input', queueWorkorderFilterChange);
                input.addEventListener('change', queueWorkorderFilterChange);
            });

            workorderHeads.flatMap(head => [...head.querySelectorAll('[data-workorder-date-operator]')]).forEach((button) => {
                const input = button.closest('.marketing-workorder-date-filter').querySelector('input');
                button.addEventListener('click', () => {
                    const index = workorderDateComparisons.findIndex(({ key }) => key === button.dataset.workorderDateOperator);
                    const next = workorderDateComparisons[(index + 1) % workorderDateComparisons.length];
                    setWorkorderDateOperator(button, next);
                    if (input.value.trim()) {
                        changeWorkorderFilters();
                    } else {
                        saveWorkorderFilters(rememberWorkorderFilters());
                        updateWorkorderFilterSummary();
                    }
                });
            });

            workordersScroll.addEventListener('scroll', () => {
                checkApprovalAnchor();
                maybeLoadMoreWorkorders(140);
            });
            new ResizeObserver(() => {
                checkApprovalAnchor();
                maybeLoadMoreWorkorders(0);
            }).observe(workordersScroll);

            new bootstrap.Tooltip(workordersFilterSummary, {
                title: () => workordersFilterSummary.scrollWidth > workordersFilterSummary.clientWidth
                    ? workordersFilterSummary.textContent.trim()
                    : '',
                container: 'body',
                placement: 'bottom',
                customClass: 'marketing-workorders-text-tooltip',
            });

            workorderHeads.forEach(head => {
                [...head.rows[0].cells].filter(cell => !cell.firstElementChild && !cell.title).forEach(cell => {
                    cell.setAttribute('data-workorder-overflow', '');
                });
            });
            new bootstrap.Tooltip(workorderTable, {
                selector: '[data-workorder-overflow]',
                trigger: 'hover',
                title: cell => cell.scrollWidth > cell.clientWidth && getComputedStyle(cell).textOverflow === 'ellipsis'
                    ? cell.dataset.workorderOverflow || cell.textContent.trim()
                    : '',
                container: 'body',
                boundary: 'viewport',
                delay: { show: 400, hide: 0 },
                customClass: 'marketing-workorders-text-tooltip',
            });

            new bootstrap.Tooltip(workordersRows, {
                selector: '[data-approval-tooltip]',
                container: 'body',
                boundary: 'viewport',
                delay: { show: 500, hide: 0 },
            });

            document.body.append(approvalEditor);
            window.initProjectDatePickers?.(approvalEditor);
            approvalClose.addEventListener('click', () => closeWorkorderApproval(true));
            document.addEventListener('click', (event) => {
                if (!approvalTrigger || document.querySelector('.modal.show')) return;
                if (approvalEditor.contains(event.target) || approvalTrigger.closest('td')?.contains(event.target)) return;

                closeWorkorderApproval();
                consumeWorkorderRowClick(event);
            }, true);
            document.addEventListener('keydown', (event) => {
                if (event.key !== 'Escape' || !approvalTrigger || document.querySelector('.modal.show')) return;

                event.preventDefault();
                event.stopPropagation();
                closeWorkorderApproval(true);
            }, true);
            approvalForm.addEventListener('submit', (event) => {
                event.preventDefault();
                const date = approvalInput.value.trim();
                if (!date) {
                    notify('Enter an approval date.', 'error');
                    approvalInput.focus();
                    return;
                }
                saveWorkorderApproval(date);
            });
            approvalClear.addEventListener('click', () => saveWorkorderApproval(null));

            workordersRows.addEventListener('click', (event) => {
                if (event.detail === 1) workorderClickDismissedPopup = false;

                if (event.detail === 0 && event.target.closest('.marketing-approval-button')) {
                    openWorkorderApproval(event.target.closest('.marketing-approval-cell'));
                }

                const filesBtn = event.target.closest('.js-marketing-files');
                if (filesBtn) {
                    openWorkorderFiles(filesBtn);
                }
            });

            workordersRows.addEventListener('dblclick', (event) => {
                if (workorderClickDismissedPopup) return;

                const stageCell = event.target.closest('[data-workorder-stage-history]');
                if (stageCell) {
                    openWorkorderStageHistory(stageCell);
                    return;
                }

                const approvalCell = event.target.closest('.marketing-approval-cell');
                if (approvalCell) {
                    openWorkorderApproval(approvalCell);
                    return;
                }

                if (event.target.closest('a, button, input, select, textarea, label')) {
                    return;
                }

                const row = event.target.closest('tr[data-workorder-id]');
                if (row) {
                    openWorkorderSalesModal(row.dataset.workorderId);
                }
            });

            workordersRows.addEventListener('keydown', (event) => {
                const stageCell = event.target.closest('[data-workorder-stage-history]');
                if (!stageCell || !['Enter', ' '].includes(event.key) || event.repeat) return;

                event.preventDefault();
                openWorkorderStageHistory(stageCell);
            });

            salesReportRefresh?.addEventListener('click', () => loadSalesReport(true));
            salesReportPrint?.addEventListener('click', async () => {
                try {
                    await printSalesReport();
                } catch (error) {
                    notify(error.message || 'Print failed', 'error');
                }
            });

            [salesReportDateFrom, salesReportDateTo].forEach((el) => {
                el?.addEventListener('change', () => {
                    state.salesReportLoaded = false;
                    if (state.activeTab === 'sales_report') {
                        loadSalesReport(true);
                    }
                });
            });

            salesReportModeInputs.forEach((input) => {
                input.addEventListener('change', () => {
                    state.salesReportLoaded = false;
                    updateSalesReportModeUi();
                    loadSalesReport(true);
                });
            });

            salesReportAircraft?.addEventListener('change', () => {
                state.salesReportLoaded = false;
                updateSalesReportModeUi();
                if (state.activeTab === 'sales_report' && salesReportMode() === 'aircraft') {
                    loadSalesReport(true);
                }
            });

            salesReportComponent?.addEventListener('change', () => {
                state.salesReportLoaded = false;
                updateSalesReportModeUi();
                if (state.activeTab === 'sales_report' && salesReportMode() === 'component') {
                    loadSalesReport(true);
                }
            });

            if (window.jQuery && salesReportAircraft) {
                window.jQuery(salesReportAircraft)
                    .off('change.marketingSalesReport select2:select.marketingSalesReport select2:clear.marketingSalesReport')
                    .on('change.marketingSalesReport select2:select.marketingSalesReport select2:clear.marketingSalesReport', () => {
                        state.salesReportLoaded = false;
                        updateSalesReportModeUi();
                        if (state.activeTab === 'sales_report' && salesReportMode() === 'aircraft') {
                            loadSalesReport(true);
                        }
                    });
            }

            if (window.jQuery && salesReportComponent) {
                window.jQuery(salesReportComponent)
                    .off('change.marketingSalesReport select2:select.marketingSalesReport select2:clear.marketingSalesReport')
                    .on('change.marketingSalesReport select2:select.marketingSalesReport select2:clear.marketingSalesReport', () => {
                        state.salesReportLoaded = false;
                        updateSalesReportModeUi();
                        if (state.activeTab === 'sales_report' && salesReportMode() === 'component') {
                            loadSalesReport(true);
                        }
                    });
            }

            mediaBody.addEventListener('click', async (event) => {
                const deleteBtn = event.target.closest('.js-marketing-file-delete');
                if (deleteBtn) {
                    const workspace = state.activeWorkorderFiles;
                    if (!workspace || marketingFilesBusy(workspace)) return;
                    if (!await confirmMarketingAction({
                        message: `Delete ${deleteBtn.dataset.fileName || 'this file'}?`,
                        okText: 'Delete',
                        danger: true,
                    })) return;
                    if (state.activeWorkorderFiles !== workspace || marketingFilesBusy(workspace)) return;
                    workspace.deleting = true;
                    deleteBtn.disabled = true;
                    marketingFileInput.disabled = true;
                    marketingFileNotifyForm.inert = true;
                    try {
                        const data = await requestJson(deleteBtn.dataset.deleteUrl, { method: 'DELETE' });
                        renderFilesWorkspace(data, workspace);
                        notify('File deleted');
                    } catch (error) {
                        notify(error.message, 'error');
                        deleteBtn.disabled = false;
                    } finally {
                        workspace.deleting = false;
                        if (state.activeWorkorderFiles === workspace) {
                            marketingFileInput.disabled = false;
                            marketingFileNotifyForm.inert = false;
                        }
                    }
                }
            });

            document.addEventListener('pointerdown', (event) => {
                if (isMarketingAutofillScope(event.target)) unlockAutofillBlockedField(event.target);
            }, true);

            document.addEventListener('focusin', (event) => {
                if (isMarketingAutofillScope(event.target)) unlockAutofillBlockedField(event.target);
            }, true);

            document.getElementById('marketingCreateModal')?.addEventListener('shown.bs.modal', (event) => {
                disableAutocomplete(event.currentTarget);
                initMarketingCountrySelects(event.currentTarget);
                initMarketingCitySelects(event.currentTarget);
                initMarketingAircraftSelects(event.currentTarget);
            });

            workorderSalesModalEl?.addEventListener('shown.bs.modal', (event) => {
                window.initProjectDatePickers?.(event.currentTarget);
                initWorkorderSalesCalendars();
            });

            setupWorkorderSalesDialogDrag();
            workorderSalesModalEl?.addEventListener('hide.bs.modal', closeWorkorderSalesCalendars);

            workorderSalesModalEl?.addEventListener('hidden.bs.modal', () => {
                state.editingWorkorder = null;
            });

            mediaModalEl?.addEventListener('hide.bs.modal', event => {
                if (marketingFilesBusy(state.activeWorkorderFiles)) event.preventDefault();
            });

            mediaModalEl?.addEventListener('hidden.bs.modal', () => {
                state.activeWorkorderFiles = null;
                syncMarketingFilesWindowButton();
                mediaWoNumber.textContent = '';
                resetMarketingFileBatch();
                resetMarketingFileNotifications();
                clearMarketingFileDragState();
                resetMarketingMediaDialogPosition();
            });

            mediaDragHandles.forEach((handle) => {
                handle.addEventListener('pointerdown', beginMarketingMediaDrag);
                handle.addEventListener('pointermove', moveMarketingMediaDialog);
                handle.addEventListener('pointerup', endMarketingMediaDrag);
                handle.addEventListener('pointercancel', endMarketingMediaDrag);
            });
            window.addEventListener('resize', keepMarketingMediaDialogReachable);

            profileForm.addEventListener('submit', saveProfile);
            profileForm.querySelector('[data-profile-save-button]')?.addEventListener('click', saveProfile);
            profileForm.addEventListener('input', handleDirtyFieldChange);
            profileForm.addEventListener('change', handleDirtyFieldChange);
            noteForm.addEventListener('submit', addNote);
            createForm.addEventListener('submit', addCompany);
            workorderSalesForm?.addEventListener('submit', saveWorkorderSalesFields);
            workorderSalesEditors.forEach((editor, field) => {
                const input = workorderSalesForm.elements[field];
                const label = document.getElementById(editor.getAttribute('aria-labelledby'));
                label.addEventListener('click', () => editor.focus());
                editor.addEventListener('input', () => {
                    const text = editor.innerText;
                    const value = text.replace(/[\r\n]/g, '').slice(0, Number(editor.dataset.maxLength));
                    if (text !== value || editor.firstElementChild) {
                        editor.textContent = value;
                        window.getSelection()?.collapse(editor, editor.childNodes.length);
                    }
                    input.value = value;
                });
                if (input.hasAttribute('data-project-date')) {
                    editor.addEventListener('blur', () => normalizeWorkorderSalesDate(input));
                }
                editor.addEventListener('beforeinput', event => {
                    if (event.inputType === 'insertParagraph' || event.inputType === 'insertLineBreak') event.preventDefault();
                });
                editor.addEventListener('keydown', event => {
                    if (event.key !== 'Enter' || event.isComposing) return;
                    event.preventDefault();
                    if (!event.repeat) workorderSalesForm.requestSubmit();
                });
            });
            marketingFileUploadForm.addEventListener('submit', event => event.preventDefault());
            marketingFileNotifyForm.addEventListener('submit', notifyMarketingFileRecipients);
            marketingFileCategory.addEventListener('change', () => {
                marketingFilesContent.scrollTop = 0;
                applyManagerFileCategoryFilter();
                if (marketingPendingFiles.length && marketingFileCategory.value !== 'main_photos') {
                    marketingUploadCategory.value = marketingFileCategory.value;
                    uploadMarketingFiles();
                }
            });
            marketingUploadCategory.addEventListener('change', uploadMarketingFiles);
            marketingFileRecipientSearch.addEventListener('input', refreshMarketingFileRecipients);
            marketingFileRecipients.addEventListener('change', refreshMarketingFileRecipients);
            marketingCancelFileBatch.addEventListener('click', () => {
                resetMarketingFileBatch();
                marketingFileInput.focus({ preventScroll: true });
            });
            marketingRetryFileBatch.addEventListener('click', uploadMarketingFiles);
            marketingSkipFileNotify.addEventListener('click', resetMarketingFileNotifications);
            marketingFileInput.addEventListener('change', () => {
                stageMarketingFiles(marketingFileInput.files);
                marketingFileInput.value = '';
            });
            marketingFilePreviewSize.addEventListener('input', () => {
                marketingPreviewSizeChanged = true;
                applyMarketingFilePreviewSize(marketingFilePreviewSteps[Number(marketingFilePreviewSize.value)]);
            });
            marketingFilePreviewSize.addEventListener('change', () => {
                window.UserUiSettings?.set('mains.photos', 'preview_size', marketingFilePreviewSteps[Number(marketingFilePreviewSize.value)]);
            });
            window.UserUiSettings?.get('mains.photos', 'preview_size', 128).then(size => {
                if (!marketingPreviewSizeChanged) applyMarketingFilePreviewSize(size);
            });
            marketingFileDropzone?.addEventListener('dragenter', (event) => {
                if (!isMarketingFileDrag(event)) return;
                event.preventDefault();
                marketingFileDragDepth++;
                marketingFileDropzone.classList.add('is-dragover');
            });
            marketingFileDropzone?.addEventListener('dragover', (event) => {
                if (!isMarketingFileDrag(event)) return;
                event.preventDefault();
                event.dataTransfer.dropEffect = marketingFilesBusy(state.activeWorkorderFiles) ? 'none' : 'copy';
            });
            marketingFileDropzone?.addEventListener('dragleave', () => {
                marketingFileDragDepth = Math.max(0, marketingFileDragDepth - 1);
                if (marketingFileDragDepth === 0) marketingFileDropzone.classList.remove('is-dragover');
            });
            marketingFileDropzone?.addEventListener('drop', (event) => {
                if (!isMarketingFileDrag(event)) return;
                event.preventDefault();
                clearMarketingFileDragState();
                stageMarketingFiles(event.dataTransfer.files);
            });

            contactsList.addEventListener('input', handleDirtyFieldChange);
            contactsList.addEventListener('change', handleDirtyFieldChange);

            contactsList.addEventListener('click', (event) => {
                const sortBtn = event.target.closest('[data-contact-sort="type"]');
                if (sortBtn) {
                    renderContacts(state.selectedCustomer?.contacts || []);
                    return;
                }

                const editBtn = event.target.closest('.marketing-contact-edit');
                if (editBtn) {
                    const form = editBtn.closest('.js-contact-row');
                    setContactFormEditing(form, true);
                    form?.querySelector('input[name="first_name"]')?.focus();
                    return;
                }

                const saveBtn = event.target.closest('.marketing-contact-save');
                if (saveBtn) {
                    const form = saveBtn.closest('.js-contact-row');
                    if (!form || !form.classList.contains('is-editing')) return;
                    if (form.classList.contains('is-new')) {
                        addContact(form);
                    } else {
                        saveContact(form);
                    }
                    return;
                }

                const cancelBtn = event.target.closest('.marketing-contact-cancel');
                if (cancelBtn) {
                    const form = cancelBtn.closest('.js-contact-row');
                    if (form?.classList.contains('is-new')) {
                        setNewContactFormVisible(false);
                        return;
                    }
                    renderContacts(state.selectedCustomer?.contacts || []);
                    return;
                }

                const deleteBtn = event.target.closest('.js-contact-delete');
                if (deleteBtn) deleteContact(deleteBtn);
            });

            document.querySelectorAll('[data-contact-copy]').forEach((button) => {
                button.addEventListener('click', () => copyMarketingContacts(button.dataset.contactCopy || 'all'));
            });

            contactNewToggle?.addEventListener('click', () => {
                setNewContactFormVisible(!state.contactDraftOpen);
            });

            notesList.addEventListener('click', (event) => {
                const doneBtn = event.target.closest('.js-note-done');
                const cancelBtn = event.target.closest('.js-note-cancel');
                const deleteBtn = event.target.closest('.js-note-delete');
                if (doneBtn) updateNoteStatus(doneBtn, 'done');
                if (cancelBtn) updateNoteStatus(cancelBtn, 'cancelled');
                if (deleteBtn) deleteNote(deleteBtn);
            });

            detailTabs.querySelectorAll('.marketing-tab').forEach((btn) => {
                btn.addEventListener('click', () => switchTab(btn.dataset.tab));
            });

            document.addEventListener('click', (event) => {
                if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;

                const link = event.target.closest('a[href]');
                if (!link || !document.contains(link)) return;
                if (link.target && link.target !== '_self') return;

                const href = link.getAttribute('href') || '';
                if (!href || href.startsWith('#') || href.toLowerCase().startsWith('javascript:')) return;

                const url = new URL(link.href, window.location.href);
                if (url.href === window.location.href || !hasUnsavedChanges()) return;

                event.preventDefault();
                event.stopImmediatePropagation();
                confirmDiscardUnsavedChanges().then((confirmed) => {
                    if (confirmed) window.location.href = url.href;
                });
            }, true);

            (async function init() {
                disableAutocomplete(marketingPage);
                disableAutocomplete(document.getElementById('marketingCreateModal') || document.createElement('div'));
                initMarketingCountrySelects(document);
                initMarketingCitySelects(document);
                initMarketingAircraftSelects(document);
                initMarketingReportAircraftSelects(document);
                updateSalesReportModeUi();
                updateWorkorderFilterStates();

                let restoreCompanyInfo = null;
                try {
                    const columnSettings = await window.UserUiSettings?.get(scope, workorderColumnOrderKey);
                    applyWorkorderColumnSettings(columnSettings);
                    restoreCompanyInfo = await restoreActiveTab();
                    await restoreOverviewTextareaHeights();
                    initOverviewTextareaResizePersistence();
                    const saved = await window.UserUiSettings?.get(scope, filtersKey, {});
                    setFilters(saved || {});
                } catch (_) {}
                const keepCompanyInfo = restoreCompanyInfo === true;
                const startWithAllWorkorders = state.activeTab === allWorkordersTab && !keepCompanyInfo;
                const startWithNotifications = state.activeTab === notificationsTab && !keepCompanyInfo;
                const startWithSection = startWithAllWorkorders || startWithNotifications;
                const firstSection = startWithSection ? showActiveSection({ persist: false }) : Promise.resolve();
                if (startWithSection) {
                    if (startWithNotifications) syncSalesTabUrl();
                    marketingPage.classList.add('is-layout-ready');
                }

                const loadingCompanies = firstSection.then(loadCustomers);
                initCustomerPicker(loadingCompanies);

                await firstSection;
                const initialCustomerId = await restoreSelectedCustomerId();
                if (initialCustomerId) {
                    await openCustomer(initialCustomerId, { keepCompanyInfo: keepCompanyInfo || startWithSection, persist: false });
                } else if (!startWithSection) {
                    renderCustomerDetails();
                    if (restoreCompanyInfo === false) {
                        await showActiveSection({ persist: false });
                    }
                }
                marketingPage.classList.add('is-layout-ready');
                if (state.activeTab === allWorkordersTab && initialFilesWorkorderNumber) {
                    const workorder = [...state.workordersById.values()]
                        .find(item => String(item.number) === initialFilesWorkorderNumber);
                    const button = workorder && workordersRows.querySelector(`.js-marketing-files[data-workorder-id="${Number(workorder.id)}"]`);
                    if (button) openWorkorderFiles(button, initialParams.get('file_category') || '');
                }
                await loadingCompanies;
            })();
        })();
    </script>
@endsection
