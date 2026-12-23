<style>
    #editCPForm .process-specification-column { width: 100%; min-width: 0; }
    #editCPForm .process-extra-fields:not(:has(.process-notes-field:not(.d-none), #ec-checkbox-container[style*="display: block"])) { display: none; }
    #editCPForm .edit-spec-grid { display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; }
    #editCPForm .process-options:not(.show-descriptions) .edit-spec-descriptions { display: none; }
    #editCPForm .process-options.show-descriptions .edit-spec-list,
    #editCPForm .process-options.show-descriptions input[type="search"] { display: none; }
    #editCPForm .edit-spec-list, #editCPForm .edit-spec-descriptions {
        min-width: 0;
        max-height: min(420px, 50dvh);
        overflow-y: auto;
        overflow-wrap: anywhere;
        overscroll-behavior: contain;
    }
    #editCPForm .edit-spec-list .form-check { margin-bottom: 8px; }
    #editCPForm .edit-spec-description { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 12px; align-items: start; margin-bottom: 12px; }
    #editCPForm .edit-spec-description.has-ec-request { grid-template-columns: minmax(0, 1fr) 8rem minmax(0, 1fr); gap: 6px 8px; }
    #editCPForm .edit-spec-ec-request { margin-bottom: 0; }
    #editCPForm .edit-spec-ec-request .form-check-label { white-space: nowrap; }
    #editCPForm .edit-spec-description-label { display: flex; align-items: flex-start; gap: 8px; min-width: 0; }
    #editCPForm .edit-spec-description-label span { white-space: pre-line; overflow-wrap: anywhere; }
    #editCPForm .edit-spec-remove {
        flex: 0 0 auto;
        display: inline-grid;
        place-items: center;
        width: 30px;
        height: 30px;
        padding: 0;
        font-size: 1.1rem;
        line-height: 1;
    }
    #editCPForm .edit-spec-list input:not(:checked) ~ .edit-spec-remove { display: none; }
    #editCPForm .edit-spec-list .edit-spec-remove { margin-inline-start: 8px; }
    #editCPForm .edit-spec-description textarea { min-height: 0; flex: none; }
    @media (max-width: 767px) {
        #editCPForm .edit-spec-description { grid-template-columns: minmax(0, 1fr); }
        #editCPForm .edit-spec-description.has-ec-request { grid-template-columns: minmax(0, 1fr) 8rem; }
        #editCPForm .edit-spec-description.has-ec-request textarea { grid-column: 1 / -1; }
        #editCPForm .edit-spec-list, #editCPForm .edit-spec-descriptions { max-height: 240px; }
        #editCPForm .edit-spec-remove { width: 36px; height: 36px; }
    }
</style>
