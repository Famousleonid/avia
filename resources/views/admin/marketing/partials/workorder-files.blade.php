<div class="modal fade" id="marketingMediaModal" tabindex="-1" aria-hidden="true" aria-labelledby="marketingFilesTitle">
    <div class="modal-dialog modal-xl">
        <div class="modal-content">
            <div class="modal-header" data-marketing-media-drag-handle>
                <h5 class="modal-title" id="marketingFilesTitle"><span class="text-info" id="marketingMediaWoNumber"></span> Files</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body marketing-files-shell" id="marketingMediaBody">
                <div class="marketing-files-toolbar">
                    <div>
                        <label class="form-label small mb-1" for="marketingFileCategory">Category</label>
                        <select class="form-select form-select-sm" id="marketingFileCategory">
                            <option value="">Choose a category</option>
                            @foreach(\App\Models\MarketingWoFile::CATEGORIES as $key => $label)
                                <option value="{{ $key }}" data-file-category-label="{{ $label }}">{{ $label }}</option>
                            @endforeach
                            <option value="main_photos" data-file-category-label="Main photos">Main photos</option>
                        </select>
                    </div>
                    <div class="marketing-files-preview-control">
                        <label class="small mb-0" for="marketingFilePreviewSize">Preview size</label>
                        <input class="form-range" id="marketingFilePreviewSize" type="range" min="0" max="4" step="1" value="1" aria-valuetext="128 px">
                        <output class="small" id="marketingFilePreviewSizeValue" for="marketingFilePreviewSize">128 px</output>
                    </div>
                </div>

                <input class="visually-hidden" id="marketingFileInput" type="file" multiple
                       accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.csv,.txt" aria-describedby="marketingFileDropzoneStatus">
                <label class="marketing-file-dropzone" id="marketingFileDropzone" for="marketingFileInput">
                    <i class="bi bi-cloud-arrow-up marketing-file-dropzone-icon" aria-hidden="true"></i>
                    <span class="marketing-file-dropzone-copy">
                        <span class="marketing-file-dropzone-title">Drag &amp; drop files here, or click to choose</span>
                        <span class="marketing-file-dropzone-status" id="marketingFileDropzoneStatus" aria-live="polite">Up to 10 files, 10 MB each. PDF, images, Word, Excel, CSV or TXT.</span>
                    </span>
                </label>

                <div class="marketing-files-content" id="marketingFilesContent">
                    <form id="marketingFileUploadForm" data-no-spinner autocomplete="off">
                        <div id="marketingFileCategoryPrompt" class="marketing-files-panel mb-2" hidden>
                            <h6 class="marketing-files-panel-title">Files to upload <span class="badge bg-secondary" id="marketingPendingFileCount">0</span></h6>
                            <ul class="marketing-pending-file-names list-unstyled small mb-2" id="marketingPendingFileNames"></ul>
                            <div class="d-flex flex-wrap gap-2 align-items-end">
                                <div class="flex-grow-1">
                                    <label class="form-label small mb-1" for="marketingUploadCategory">Add to category</label>
                                    <select class="form-select form-select-sm" id="marketingUploadCategory" name="category">
                                        <option value="">Choose a category</option>
                                        @foreach(\App\Models\MarketingWoFile::CATEGORIES as $key => $label)
                                            <option value="{{ $key }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <button class="btn btn-sm btn-outline-info" id="marketingRetryFileBatch" type="button" hidden>Retry</button>
                                <button class="btn btn-sm btn-outline-info" id="marketingCancelFileBatch" type="button">Cancel</button>
                            </div>
                        </div>
                        <details class="marketing-file-details">
                            <summary class="small">File details</summary>
                            <label class="form-label small mb-1 mt-2" for="marketingFileDisplayName">Display name</label>
                            <input class="form-control form-control-sm" id="marketingFileDisplayName" name="display_name" type="text"
                                   maxlength="255" placeholder="Optional for one file">
                            <label class="form-label small mb-1 mt-2" for="marketingFileComment">Comment</label>
                            <textarea class="form-control form-control-sm" id="marketingFileComment" name="comment" rows="2" maxlength="2000"></textarea>
                        </details>
                    </form>
                    <form id="marketingFileNotifyForm" class="marketing-files-panel" data-no-spinner autocomplete="off" hidden>
                        <h6 class="marketing-files-panel-title">Files uploaded <span class="badge bg-secondary" id="marketingUploadedFileCount"></span></h6>
                        <ul class="marketing-pending-file-names list-unstyled small mb-3" id="marketingUploadedFileNames"></ul>
                        <fieldset>
                            <legend class="form-label small mb-1">Notify recipients <span id="marketingFileRecipientCount" class="text-info"></span></legend>
                            <input class="form-control form-control-sm mb-2" id="marketingFileRecipientSearch" type="search" placeholder="Name or email" aria-label="Find recipients by name or email">
                            <div class="marketing-file-recipient-list border rounded" id="marketingFileRecipients">
                                @foreach($marketingFileRecipients as $recipient)
                                    @if((int) $recipient->id !== (int) auth()->id())
                                        <label class="marketing-file-recipient">
                                            <input class="form-check-input flex-shrink-0 mt-0" type="checkbox" name="recipient_ids[]" value="{{ $recipient->id }}">
                                            <span>{{ $recipient->selection_name }} <span class="text-muted">{{ $recipient->email }}</span></span>
                                        </label>
                                    @endif
                                @endforeach
                                <div class="small text-muted p-2" id="marketingFileNoRecipients" hidden>No matching recipients</div>
                            </div>
                            <label class="form-check d-flex align-items-center gap-2 mt-2 mb-0" for="marketingFileSendEmail">
                                <input class="form-check-input mt-0" id="marketingFileSendEmail" name="send_email" type="checkbox" value="1" aria-describedby="marketingFileSendEmailHelp" disabled>
                                <span>Send email notification</span>
                            </label>
                            <div class="form-text" id="marketingFileSendEmailHelp">The email includes a link to the file in AVIA.</div>
                        </fieldset>
                        <div class="d-flex justify-content-end gap-2 mt-3">
                            <button class="btn btn-sm btn-outline-info" id="marketingSkipFileNotify" type="button">Skip notifications</button>
                            <button class="btn btn-sm btn-primary" type="submit" id="marketingNotifyFiles" disabled>Notify</button>
                        </div>
                    </form>
                    <div id="marketingManagerFilesList" aria-live="polite">
                        <div class="marketing-empty">Choose a category to view files.</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
