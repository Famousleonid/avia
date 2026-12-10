<div class="modal fade" id="mobilePaintDocumentsModal" tabindex="-1" aria-labelledby="mobilePaintDocumentsTitle"
     data-aircraft-url="{{ route('paint.documents.aircraft') }}" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="mobilePaintDocumentsTitle">Paint documents</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label for="mobilePaintAircraft" class="form-label mb-0">Aircraft</label>
                <select id="mobilePaintAircraft" class="form-select form-select-sm" disabled></select>
                <div class="d-flex gap-2 flex-shrink-0">
                    <button type="button" id="mobilePaintTakePhoto" class="btn btn-outline-info btn-sm" disabled>Take photo</button>
                    <button type="button" id="mobilePaintAddFiles" class="btn btn-outline-info btn-sm" disabled>Add photos / files</button>
                </div>
                <input type="file" id="mobilePaintCamera" accept="image/jpeg,image/png,image/webp" capture="environment" data-allow-portrait hidden>
                <input type="file" id="mobilePaintFiles" accept=".pdf,image/jpeg,image/png,image/webp" data-allow-portrait multiple hidden>
                <div id="mobilePaintDocumentStatus" class="small" role="status" aria-live="polite"></div>
                <div id="mobilePaintDocumentList" aria-label="Documents"></div>
                <div class="mobile-paint-preview-header">
                    <span id="mobilePaintDocumentName" class="small">Preview</span>
                    <a id="mobilePaintDocumentOpen" class="btn btn-outline-info btn-sm" target="_blank" rel="noopener" hidden>Open</a>
                </div>
                <div id="mobilePaintDocumentPreview">Select a document to preview.</div>
            </div>
        </div>
    </div>
</div>

@if($canManageMobilePaintQueue ?? false)
<div class="modal fade" id="mobilePaintQueueModal" tabindex="-1" aria-labelledby="mobilePaintQueueTitle"
     data-position-url="{{ route('mobile.paint.position') }}" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="mobilePaintQueueForm" data-no-spinner>
                <div class="modal-header">
                    <h5 class="modal-title" id="mobilePaintQueueTitle">Queue priority</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p id="mobilePaintQueueWo" class="fw-semibold"></p>
                    <label class="form-label" for="mobilePaintQueuePosition">Position (1 = first)</label>
                    <input type="number" inputmode="numeric" min="1" max="100000" step="1" required
                           class="form-control" id="mobilePaintQueuePosition">
                    <p class="small text-secondary mt-2 mb-0">The position applies to the entire workorder and is shared with desktop Paint.</p>
                    <div id="mobilePaintQueueError" class="small text-danger mt-2" role="alert"></div>
                </div>
                <div class="modal-footer flex-wrap">
                    <button type="button" class="btn btn-outline-danger btn-sm me-auto" id="mobilePaintQueueRemove">Remove</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-info btn-sm">Save</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif
<style>
    #mobilePaintDocumentsModal .modal-dialog { width: calc(100% - 1rem); max-width: 900px; margin: .5rem auto; min-height: calc(100% - 1rem); }
    #mobilePaintDocumentsModal .modal-content { height: calc(100dvh - 1rem); min-height: 0; overflow: hidden; }
    #mobilePaintDocumentsModal .modal-header { flex: 0 0 auto; }
    #mobilePaintDocumentsModal .modal-body { display: flex; flex-direction: column; min-height: 0; overflow: hidden; gap: .5rem; padding: .75rem; }
    #mobilePaintDocumentsModal [hidden] { display: none !important; }
    #mobilePaintDocumentsModal :is(label, select, #mobilePaintDocumentStatus, .mobile-paint-preview-header) { flex: 0 0 auto; }
    #mobilePaintDocumentStatus:empty { display: none; }
    #mobilePaintDocumentList { flex: 0 1 auto; max-height: 25dvh; min-height: 0; overflow: auto; display: flex; flex-direction: column; gap: .4rem; }
    #mobilePaintDocumentList button { flex-shrink: 0; text-align: left; overflow-wrap: anywhere; }
    #mobilePaintDocumentList small { display: block; }
    #mobilePaintDocumentList button:hover small { color: inherit !important; }
    .mobile-paint-preview-header { display: flex; align-items: center; gap: .5rem; }
    #mobilePaintDocumentName { flex: 1; min-width: 0; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
    #mobilePaintDocumentPreview { flex: 1 1 0; min-height: 0; overflow: auto; display: grid; place-items: center; border: 1px solid var(--bs-border-color); border-radius: .3rem; }
    #mobilePaintDocumentPreview :is(img, iframe) { width: 100%; height: 100%; min-height: 0; object-fit: contain; border: 0; }
    .mobile-paint-priority-button { padding: .15rem; width: 100%; min-height: 32px; font-size: .78rem; }
    html[data-bs-theme="light"] .paint-mobile-page .btn-outline-info { --bs-btn-color: #08758b; --bs-btn-border-color: #08758b; --bs-btn-hover-color: #fff; --bs-btn-hover-bg: #08758b; }
</style>
