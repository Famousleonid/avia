<div class="ec-panel ec-row-menu ec-pdf-actions" data-ec-pdf-menu role="menu" aria-label="PDF actions" hidden>
    <button class="dropdown-item" type="button" role="menuitem" data-action="open">
        <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Open PDF
    </button>
    <button class="dropdown-item" type="button" role="menuitem" data-action="download">
        <i class="bi bi-download" aria-hidden="true"></i> Download PDF
    </button>
    <button class="dropdown-item" type="button" role="menuitem" data-action="rename">
        <i class="bi bi-pencil" aria-hidden="true"></i> Rename PDF
    </button>
    <hr class="dropdown-divider">
    @foreach(\App\Models\EcRegisterEntry::DOCUMENT_GROUPS as $key => $label)
        <button class="dropdown-item" type="button" role="menuitem" data-action="move" data-folder="{{ $key }}">
            <i class="bi bi-folder2" aria-hidden="true"></i> Move to {{ $label }}
        </button>
    @endforeach
    <hr class="dropdown-divider">
    <button class="dropdown-item text-danger" type="button" role="menuitem" data-action="delete">
        <i class="bi bi-trash" aria-hidden="true"></i> Delete PDF
    </button>
</div>
<dialog class="ec-panel ec-card-library-dialog" data-ec-rename-dialog aria-labelledby="ec-rename-title">
    <form method="dialog" data-no-spinner>
        <h2 id="ec-rename-title">Rename PDF</h2>
        <label class="d-block">Name in EC
            <input type="text" name="title" class="form-control mt-1" required maxlength="255" pattern=".*\S.*" autofocus>
        </label>
        <div class="ec-card-library-actions">
            <button type="button" class="btn btn-outline-secondary" data-cancel>Cancel</button>
            <button type="submit" class="btn btn-primary" value="rename">Rename</button>
        </div>
    </form>
</dialog>
<script src="{{ asset('js/ec-pdf-actions.js') }}?v={{ hash_file('sha256', public_path('js/ec-pdf-actions.js')) }}" defer></script>
