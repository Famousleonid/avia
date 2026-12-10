<div class="modal fade" id="paintDocumentsModal" tabindex="-1" aria-labelledby="paintDocumentsTitle" aria-hidden="true"
     data-aircraft-url="{{ route('paint.documents.aircraft') }}">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="paintDocumentsTitle">Paint documents</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="paint-document-workspace">
                    <div class="paint-document-sidebar">
                <div class="paint-doc-toolbar">
                    <label for="paintDocumentAircraft">Aircraft</label>
                    <select id="paintDocumentAircraft" class="form-select form-select-sm" aria-label="Aircraft"></select>
                    <button type="button" class="btn btn-outline-info btn-sm" id="paintAircraftAdd">Add aircraft</button>
                    <button type="button" class="btn btn-outline-info btn-sm" id="paintAircraftRename" disabled>Rename</button>
                </div>
                <form id="paintAircraftForm" data-no-spinner hidden>
                    <label class="visually-hidden" for="paintAircraftName">Aircraft name</label>
                    <input id="paintAircraftName" name="name" class="form-control form-control-sm" maxlength="120" placeholder="Aircraft name" required>
                    <button class="btn btn-info btn-sm" type="submit">Save</button>
                    <button class="btn btn-outline-secondary btn-sm" type="button" id="paintAircraftCancel">Cancel</button>
                </form>
                <div id="paintDocumentStatus" class="small" role="status" aria-live="polite"></div>
                <button type="button" id="paintDocumentDrop" class="btn btn-outline-info paint-document-drop" disabled>
                    Drop files here or click to upload
                    <small class="d-block">PDF, JPG, PNG, WebP · up to 20 MB per file · multiple files</small>
                </button>
                <input type="file" id="paintDocumentFiles" accept=".pdf,.jpg,.jpeg,.png,.webp" multiple hidden>
                    <div id="paintDocumentList" aria-label="Paint documents"></div>
                    </div>
                    <div class="paint-document-preview">
                        <div class="paint-document-preview-header">
                            <span id="paintDocumentPreviewName">Preview</span>
                            <a id="paintDocumentOpen" class="btn btn-outline-info btn-sm" target="_blank" rel="noopener" hidden>Open</a>
                        </div>
                        <div id="paintDocumentPreview"><span class="text-secondary">Select a document to preview.</span></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<style>
    #paintDocumentsModal .modal-dialog { width: calc(100% - 2rem); max-width: none; margin: 1rem auto; min-height: calc(100% - 2rem); }
    #paintDocumentsModal .modal-content { height: calc(100dvh - 2rem); min-height: 0; overflow: hidden; }
    #paintDocumentsModal .modal-header { flex: 0 0 auto; }
    #paintDocumentsModal .modal-body { display: flex; flex-direction: column; gap: .65rem; min-height: 0; overflow: hidden; }
    #paintDocumentsModal [hidden] { display: none !important; }
    .paint-doc-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; flex: 0 0 auto; }
    #paintDocumentAircraft { flex: 1 1 180px; width: auto; min-width: 0; }
    #paintAircraftForm { display: flex; gap: .5rem; flex: 0 0 auto; }
    #paintAircraftName { flex: 1; min-width: 0; }
    #paintDocumentStatus:empty { display: none; }
    #paintDocumentStatus { flex: 0 0 auto; overflow-wrap: anywhere; }
    .paint-document-drop { flex: 0 0 auto; min-height: clamp(100px, 18dvh, 180px); border-style: dashed; padding: 1rem; }
    .paint-document-drop.is-dragover { background: rgba(13,202,240,.18); }
    .paint-document-workspace { display: grid; grid-template-columns: minmax(280px, 32%) minmax(0, 1fr); flex: 1; min-height: 0; gap: .75rem; overflow: hidden; }
    .paint-document-sidebar { display: flex; flex-direction: column; gap: .65rem; min-width: 0; min-height: 0; overflow: hidden; }
    #paintDocumentList { flex: 1; min-height: 0; overflow: auto; }
    .paint-document-item { display: flex; gap: .5rem; padding: .65rem; align-items: center; border-bottom: 1px solid var(--bs-border-color, #495057); }
    .paint-document-select { min-width: 0; flex: 1; text-align: left; overflow-wrap: anywhere; white-space: normal; }
    .paint-document-select small { display: block; }
    .paint-document-preview { display: flex; flex-direction: column; min-width: 0; min-height: 0; border: 1px solid var(--bs-border-color, #495057); border-radius: .3rem; overflow: hidden; }
    .paint-document-preview-header { display: flex; gap: .5rem; align-items: center; padding: .5rem; flex: 0 0 auto; }
    #paintDocumentPreviewName { flex: 1; min-width: 0; overflow-wrap: anywhere; }
    #paintDocumentPreview { flex: 1; min-height: 0; display: grid; place-items: center; overflow: auto; }
    #paintDocumentPreview iframe { width: 100%; height: 100%; border: 0; }
    #paintDocumentPreview img { width: 100%; height: 100%; min-height: 0; object-fit: contain; }
    @media (max-width: 767px) {
        #paintDocumentsModal .modal-dialog { width: calc(100% - 1rem); margin: .5rem auto; min-height: calc(100% - 1rem); }
        #paintDocumentsModal .modal-content { height: calc(100dvh - 1rem); }
        .paint-document-drop { min-height: 110px; }
        #paintDocumentsModal .modal-body { padding: .65rem; }
        .paint-document-workspace { grid-template-columns: minmax(0, 1fr); grid-template-rows: minmax(300px, 2fr) minmax(120px, 3fr); overflow: auto; }
    }
</style>
