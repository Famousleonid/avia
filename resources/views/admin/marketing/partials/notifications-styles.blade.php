    <style>
        html:has(#salesNotifications:not([hidden])) {
            overflow: hidden;
        }

        .sales-notice {
            grid-area: 2 / 1;
            display: flex;
            flex-direction: column;
            min-width: 0;
            min-height: 0;
            overflow-y: auto;
            padding: clamp(12px, 2vw, 24px);
            background: var(--bs-tertiary-bg);
        }

        .sales-notice[hidden] { display: none; }

        .sales-notice__inner {
            display: flex;
            flex-direction: column;
            flex: 1 1 0;
            width: 100%;
            max-width: 1240px;
            min-height: 0;
            margin-inline: auto;
        }

        .sales-notice__heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 12px;
        }

        .sales-notice__heading h2 { margin: 0; font-size: clamp(1.3rem, 1.8vw, 1.65rem); font-weight: 700; }
        .sales-notice__actions { display: flex; gap: 8px; flex-wrap: wrap; }

        .sales-notice__grid {
            display: grid;
            flex: 1 1 0;
            min-height: 15rem;
            grid-template: repeat(2, minmax(0, 1fr)) / repeat(2, minmax(0, 1fr));
            gap: 14px;
        }

        .sales-notice-panel {
            --notice-accent: var(--bs-info-text-emphasis);
            --notice-tint: var(--bs-info-bg-subtle);
            min-width: 0;
            display: grid;
            grid-template-rows: auto minmax(0, 1fr);
            overflow: hidden;
            border: 1px solid var(--bs-border-color);
            border-radius: 10px;
            background: var(--bs-body-bg);
        }

        .sales-notice-panel[data-category="invoices"] { --notice-accent: var(--bs-success-text-emphasis); --notice-tint: var(--bs-success-bg-subtle); }
        .sales-notice-panel[data-category="follow-up"] { --notice-accent: var(--bs-warning-text-emphasis); --notice-tint: var(--bs-warning-bg-subtle); }
        .sales-notice-panel[data-category="urgent"] { --notice-accent: var(--bs-danger-text-emphasis); --notice-tint: var(--bs-danger-bg-subtle); }

        .sales-notice-panel__header {
            display: grid;
            grid-template-columns: auto minmax(0, 1fr) auto;
            align-items: center;
            gap: 10px;
            padding: 7px 12px;
            border-bottom: 1px solid var(--bs-border-color);
            background: var(--notice-tint);
        }

        .sales-notice-panel__icon {
            display: grid;
            place-items: center;
            width: 28px;
            height: 28px;
            padding: 0;
            border: 1px solid transparent;
            border-radius: 8px;
            color: var(--notice-accent);
            background: var(--bs-body-bg);
        }

        .sales-notice-panel__icon:hover,
        .sales-notice-panel__icon[aria-expanded="true"] {
            border-color: currentColor;
        }

        .sales-notice-help {
            --sales-notice-help-start: -8px;
            position: fixed;
            z-index: 1060;
            width: min(21rem, calc(100vw - 20px));
        }

        .sales-notice-help:not([data-popper-placement]),
        .sales-notice-help[data-popper-reference-hidden] { visibility: hidden; }
        .sales-notice-help[data-popper-placement^="top"] { --sales-notice-help-start: 8px; }
        .sales-notice-help:focus { outline: none; }

        .sales-notice-help__content {
            padding: 12px;
            border: 1px solid var(--bs-border-color);
            border-radius: 8px;
            background: var(--bs-body-bg);
            color: var(--bs-body-color);
            box-shadow: var(--bs-box-shadow);
            transform-origin: top left;
            animation: sales-notice-help-in 160ms ease-out both;
        }

        .sales-notice-help[data-popper-placement^="top"] .sales-notice-help__content {
            transform-origin: bottom left;
        }

        .sales-notice-help__header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-bottom: 6px;
        }

        .sales-notice-help__header h4 { margin: 0; font-size: .95rem; font-weight: 700; }
        .sales-notice-help__header .btn-close { font-size: .68rem; }
        .sales-notice-help p { margin: 0; font-size: .86rem; line-height: 1.4; }

        @keyframes sales-notice-help-in {
            from { opacity: 0; transform: translateY(var(--sales-notice-help-start)) scale(.96); }
            to { opacity: 1; transform: none; }
        }

        @media (prefers-reduced-motion: reduce) {
            .sales-notice-help__content { animation: none; }
        }

        .sales-notice-panel__heading {
            display: flex;
            align-items: baseline;
            flex-wrap: wrap;
            gap: 2px 8px;
            min-width: 0;
        }
        .sales-notice-panel__heading h3 { margin: 0; color: var(--notice-accent); font-size: .95rem; font-weight: 700; }
        .sales-notice-panel__description, .sales-notice-panel__empty { margin: 0; color: var(--bs-secondary-color); font-size: .8rem; }
        .sales-notice-panel__count { margin-inline-start: 4px; font-size: .83rem; font-weight: 500; }
        .sales-notice-panel__empty { padding: 18px 15px; }
        .sales-notice-panel__list {
            position: relative;
            min-height: 0;
            overflow-y: auto;
            scrollbar-gutter: stable;
        }
        .sales-notice-panel__loading {
            padding: 8px 15px;
            color: var(--bs-secondary-color);
            font-size: .82rem;
        }
        .sales-notice .btn-outline-secondary { --bs-btn-color: var(--bs-secondary-color); }
        .sales-notice .btn-outline-danger { --bs-btn-color: var(--bs-danger-text-emphasis); }

        .sales-notice-row {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            align-items: start;
            gap: 8px;
            padding: 11px 15px;
        }

        .sales-notice-row + .sales-notice-row { border-top: 1px solid var(--bs-border-color); }
        .sales-notice-row summary {
            display: grid;
            grid-template-columns: 8px minmax(0, 1fr) auto;
            align-items: baseline;
            gap: 8px;
            cursor: pointer;
            overflow-wrap: anywhere;
            list-style: none;
        }
        .sales-notice-row summary::-webkit-details-marker { display: none; }
        .sales-notice-row summary > .bi { align-self: center; color: var(--bs-secondary-color); font-size: .72rem; }
        .sales-notice-row details[open] summary > .bi { transform: rotate(180deg); }
        .sales-notice-row summary::before {
            content: "";
            width: 6px;
            height: 6px;
            align-self: start;
            margin-top: .55rem;
            border-radius: 50%;
            background: var(--notice-accent);
        }
        .sales-notice-row.is-viewed summary::before { background: transparent; border: 1px solid var(--bs-secondary-color); }
        .sales-notice-row__title { display: block; font-size: .88rem; font-weight: 650; }
        .sales-notice-row__meta { display: block; margin-top: 2px; color: var(--bs-secondary-color); font-size: .78rem; }
        .sales-notice-row__message { margin: 10px 0 2px 16px; font-size: .86rem; white-space: pre-wrap; overflow-wrap: anywhere; }
        .sales-notice-row__link { display: inline-block; margin: 6px 0 0 16px; font-size: .82rem; }
        .sales-notice-row__remove { padding: 2px 6px; color: var(--bs-secondary-color); }

        @media (max-width: 900px) {
            .sales-notice__grid {
                min-height: 50rem;
                grid-template: repeat(4, minmax(0, 1fr)) / minmax(0, 1fr);
            }
        }

        @media (max-width: 575px) {
            .sales-notice-panel__header, .sales-notice-row { padding-inline: 10px; }
        }
    </style>
