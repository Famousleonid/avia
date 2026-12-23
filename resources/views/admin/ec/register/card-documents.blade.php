<section class="ec-panel ec-editor-card">
    <div class="ec-card-section-heading">
        <h2>EC documents</h2><span>{{ $correspondence }}</span>
    </div>
    @if($entry->exists && $entry->workorder && ($original || $revision))
        @php
            $groups = \App\Models\EcRegisterEntry::DOCUMENT_GROUPS;
            $files = $documents->groupBy(fn ($file) => $file->getCustomProperty('direction', 'legacy'));
            if ($files->has('legacy')) $groups['legacy'] = 'Uncategorized PDFs';
        @endphp
        <form data-ec-upload method="POST" enctype="multipart/form-data"
              action="{{ $revision ? route('ec.register.revisions.update', [$entry, $revision]) : route('ec.register.upload', $entry) }}"
              data-ec-library-url="{{ route('ec.register.library', $entry) }}" data-ec-workorder="{{ $entry->workorder_id }}"
              @if($revision)
                  data-ec-revision-version="{{ $revision->version }}"
                  data-ec-revision-delete-pdf="{{ route('ec.register.revisions.documents.destroy', [$entry, $revision, '__document__']) }}"
              @endif>
            @csrf
            <div class="ec-card-file-controls">
                <label class="ec-upload-direction">
                    <span @class(['visually-hidden' => $embedded ?? false])>Document type</span>
                    <select class="form-select form-select-sm" name="direction">
                        @foreach(\App\Models\EcRegisterEntry::DOCUMENT_GROUPS as $key => $label)
                            <option value="{{ $key }}" @selected($key === 'send')>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <div class="ec-card-file-buttons">
                    <input id="ec-pdf-file" class="visually-hidden" type="file" name="pdf" accept="application/pdf,.pdf" multiple>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-ec-browse-card-pdf>{{ ($embedded ?? false) ? 'Upload PDF' : 'Choose PDFs' }}</button>
                    <button type="button" class="btn btn-outline-primary btn-sm" data-ec-browse-library
                            aria-label="Choose from WO Documents" title="Choose from WO Documents">{{ ($embedded ?? false) ? 'From WO' : 'Choose from WO Documents' }}</button>
                </div>
            </div>
            <div class="ec-card-dropzone" data-ec-dropzone>Drop PDFs here</div>
            <p class="ec-upload-message text-body-secondary mb-0" data-ec-upload-message role="status"></p>
        </form>
        <div class="ec-card-document-groups">
            @foreach($groups as $key => $label)
                @php($items = $files->get($key, collect()))
                <section data-ec-doc-group="{{ $key }}">
                    <h3>{{ $label }} <span data-ec-doc-count>{{ $items->count() }}</span></h3>
                    <p data-ec-doc-empty @if($items->isNotEmpty()) hidden @endif>No PDFs attached.</p>
                    <ul class="ec-documents">
                        @foreach($items as $document)
                            @php($file = \App\Models\EcRegisterEntry::worksheetDocumentLink($document))
                            <li data-media-id="{{ $document->id }}">
                                <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>
                                <a href="{{ $file['url'] }}" target="_blank" rel="noopener"
                                   data-ec-card-pdf="{{ $file['downloadUrl'] }}">{{ $file['originalName'] ?: $file['name'] }}</a>
                                <small>{{ $file['date'] }}</small>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>
        @if($revision)
            <div class="ec-panel ec-row-menu" data-ec-card-pdf-menu role="menu" aria-label="Revision PDF actions" hidden>
                <button type="button" class="dropdown-item text-danger" role="menuitem">
                    <i class="bi bi-trash" aria-hidden="true"></i> Delete PDF
                </button>
            </div>
        @endif
        @include('admin.ec.register.pdf-preview')
        <dialog class="ec-panel ec-card-library-dialog" aria-labelledby="ec-card-library-title" data-ec-card-library>
            <form method="dialog" data-ec-card-library-form>
                <h2 id="ec-card-library-title">WO Documents</h2>
                <p class="text-body-secondary">WO {{ $entry->workorder->number }} · Sec {{ $entry->form_line }} · {{ $correspondence }}</p>
                <p data-ec-library-status role="status"></p>
                <div class="ec-card-library-files" data-ec-library-files></div>
                <div class="ec-card-library-actions">
                    <button type="button" class="btn btn-outline-secondary" data-ec-library-cancel>Cancel</button>
                    <button type="submit" class="btn btn-primary" data-ec-library-attach disabled>Attach selected PDFs</button>
                </div>
            </form>
        </dialog>
    @else
        <p class="text-body-secondary mb-0">{{ $original ? 'Link a Work Order and save the record to attach PDFs.' : 'Save the revision to attach PDFs.' }}</p>
    @endif
</section>
