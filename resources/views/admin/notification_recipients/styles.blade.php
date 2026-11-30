<style>
        .notification-recipient-page .recipient-picker {
            position: fixed;
            inset: 0;
            width: max-content;
            min-width: min(20rem, calc(100% - 2rem));
            max-width: min(32rem, calc(100% - 2rem));
            max-height: calc(100% - 2rem);
            max-height: min(40rem, calc(100dvh - 2rem));
            margin: auto;
            overflow: hidden;
            transform-origin: top left;
        }

        .notification-recipient-page .recipient-picker[open] {
            display: flex;
            flex-direction: column;
        }

        html[data-bs-theme="light"] .notification-recipient-page [data-open-recipients] {
            --bs-btn-color: var(--bs-info-text-emphasis);
            --bs-btn-border-color: var(--bs-info-text-emphasis);
        }

        html[data-bs-theme="light"] .notification-recipient-page .btn-outline-primary[data-notification-save] {
            --bs-btn-color: var(--bs-primary-text-emphasis);
            --bs-btn-border-color: var(--bs-primary-text-emphasis);
        }

        .notification-recipient-page .recipient-picker::backdrop {
            background: transparent;
        }

        .notification-recipient-page .recipient-options,
        .notification-recipient-page .selected-recipients {
            overflow-y: auto;
            overflow-wrap: anywhere;
            overscroll-behavior: contain;
        }

        .notification-recipient-page .recipient-options {
            flex: 1 1 auto;
            min-height: 0;
        }

        .notification-recipient-page .recipient-summary-panel {
            min-height: 6rem;
        }

        .notification-recipient-page .selected-recipients:not([hidden]) {
            --recipient-line-height: 1.5rem;
            --recipient-row-gap: .25rem;
            display: flex;
            flex-wrap: wrap;
            align-content: flex-start;
            gap: var(--recipient-row-gap) .375rem;
            max-height: calc(2 * var(--recipient-line-height) + var(--recipient-row-gap));
        }

        .notification-recipient-page .selected-recipients li {
            max-width: 100%;
            padding-inline: .5rem;
            border-radius: .25rem;
            background-color: var(--bs-tertiary-bg);
            font-size: .875rem;
            line-height: var(--recipient-line-height);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .notification-recipient-page .recipient-option {
            display: flex;
            align-items: baseline;
            gap: .5rem;
            padding: .25rem .5rem;
            cursor: pointer;
        }

        .notification-recipient-page .recipient-option:hover,
        .notification-recipient-page .recipient-option:focus-within {
            background-color: var(--bs-tertiary-bg, var(--bs-light));
        }

        .notification-recipient-page .recipient-option .form-check-input {
            flex-shrink: 0;
        }

        .notification-recipient-page .recipient-option[hidden] {
            display: none;
        }

</style>
