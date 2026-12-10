@extends('admin.master')

@section('style')
    <link rel="stylesheet" href="{{ asset('css/disposition-report.css') }}?v={{ filemtime(public_path('css/disposition-report.css')) }}">
@endsection

@section('content')
    <div class="disposition-page" id="dispositionReport">
        @include('admin.workorders.partials.status-tabs')
        <header class="disposition-toolbar">
            <div class="disposition-heading">
                <a href="{{ route('workorders.status.disposition', ['number' => $workorder->number]) }}" data-disposition-back class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-arrow-left" aria-hidden="true"></i> WO Status · W{{ $workorder->number }}
                </a>
                <h1>Disposition Report</h1>
            </div>
            <div class="disposition-actions">
                <span id="dispositionStatus" role="status" class="disposition-status">{{ $revision ? 'Report saved' : '' }}</span>
                <output id="dispositionLayoutStatus" class="disposition-status" aria-live="polite"></output>
                <button type="button" class="btn btn-sm btn-outline-info" id="dispositionTogglePreview" aria-pressed="false" aria-controls="dispositionReportEditor dispositionPagePreview">Preview pages</button>
                <button type="button" class="btn btn-sm btn-outline-info" id="dispositionSave">Save Report</button>
                <button type="button" class="btn btn-sm btn-primary" id="dispositionPublish">Save PDF</button>
                <button type="button" class="btn btn-sm btn-outline-info" id="dispositionPublishXls">Save XLS</button>
            </div>
        </header>

        <div class="disposition-workspace" id="dispositionWorkspace">
            <div class="disposition-paper-scroll" id="dispositionReportScroll" tabindex="0" aria-label="Disposition Report sheet">
                <div class="disposition-editor" id="dispositionReportEditor" aria-label="Report editor">
                  <div class="disposition-page-group">
                  <article class="disposition-paper" data-editor-page="1" aria-label="Report page 1">
                    <div class="disposition-paper-content">
                    <header class="disposition-paper-header">
                        <img src="{{ asset('img/icons/AT_logo-rb.svg') }}" alt="Aviatechnik Corporation" width="179" height="41">
                        <label class="disposition-component"><span>Disposition of the</span>
                            <input data-draft-field="component" maxlength="160" placeholder="Component name" aria-label="Component name">
                        </label>
                        <div class="disposition-identification">
                            <label>P/N <input data-draft-field="part_number" maxlength="100" aria-label="Part number"></label>
                            <label>S/N <input data-draft-field="serial_number" maxlength="100" aria-label="Serial number"></label>
                        </div>
                    </header>

                    @foreach($sections as $key => $label)
                        <section class="disposition-section" data-section="{{ $key }}" aria-labelledby="disposition-{{ $key }}">
                            <div class="disposition-section-heading">
                                <h2 id="disposition-{{ $key }}">{{ $loop->iteration }}. {{ $label }}</h2>
                            </div>
                            @unless($key === 'introduction')
                                <button type="button" class="disposition-text-button disposition-add-finding" data-add-finding aria-label="Add finding to {{ $label }}">
                                    <i class="bi bi-plus-lg" aria-hidden="true"></i> Add finding to {{ $loop->iteration }}. {{ $label }}
                                </button>
                            @endunless
                            <div class="disposition-text-field">
                                <textarea class="disposition-text" data-section-text rows="{{ $key === 'introduction' ? 4 : 2 }}" maxlength="{{ \App\Models\WorkorderDispositionReport::MAX_TEXT_LENGTH }}" aria-label="{{ $label }} notes"
                                          placeholder="{{ $key === 'introduction' ? 'Component information' : 'Add notes' }}"></textarea>
                                <button type="button" class="disposition-resize" aria-label="Resize {{ $label }} notes" title="Drag to resize. Double-click to reset."></button>
                            </div>
                        </section>
                    @endforeach

                    <footer class="disposition-signature">
                        <strong>Director of Maintenance</strong>
                        <label><span class="visually-hidden">Name of Director of Maintenance</span>
                            <input data-draft-field="signer" maxlength="120" placeholder="Name">
                        </label>
                        <label>Date <input type="date" data-draft-field="report_date" aria-label="Report date"></label>
                    </footer>
                    </div>
                  </article>
                  </div>
                </div>
                <section class="disposition-page-preview" id="dispositionPagePreview" aria-label="PDF pages" hidden>
                    <output class="disposition-preview-status" id="dispositionPreviewStatus" role="status"></output>
                    <div id="dispositionPreviewSheet"></div>
                </section>
            </div>

            <aside class="disposition-pictures" aria-label="Workorder Pictures">
                <header class="disposition-pictures-header">
                    <div class="disposition-pictures-title">
                        <h2><i class="bi bi-images" aria-hidden="true"></i> Pictures</h2>
                        <output id="dispositionPhotoCount"></output>
                    </div>
                    <label for="dispositionPhotoGroup" class="visually-hidden">Picture group</label>
                    <select class="form-select form-select-sm" id="dispositionPhotoGroup">
                        <option value="">All groups</option>
                    </select>
                </header>
                <div class="disposition-gallery" id="dispositionGallery" aria-busy="true">
                    <p class="disposition-instruction">Loading pictures…</p>
                </div>
            </aside>
        </div>

        <template id="dispositionFindingTemplate">
            <div class="disposition-finding">
                <div class="disposition-finding-head">
                    <div class="disposition-text-field">
                        <textarea class="disposition-text" data-finding-text rows="2" maxlength="750" aria-label="Finding text"
                                  placeholder="Part name, P/N, defect and disposition"></textarea>
                        <button type="button" class="disposition-resize" aria-label="Resize finding text" title="Drag to resize. Double-click to reset."></button>
                    </div>
                    <div class="disposition-finding-actions">
                        <button type="button" class="disposition-icon-button" data-move="-1" title="Move finding up" aria-label="Move finding up"><i class="bi bi-arrow-up" aria-hidden="true"></i></button>
                        <button type="button" class="disposition-icon-button" data-move="1" title="Move finding down" aria-label="Move finding down"><i class="bi bi-arrow-down" aria-hidden="true"></i></button>
                        <button type="button" class="disposition-icon-button" data-remove-finding title="Remove finding" aria-label="Remove finding"><i class="bi bi-trash" aria-hidden="true"></i></button>
                    </div>
                </div>
                <div class="disposition-finding-photos" data-finding-photos>
                    <output class="disposition-reference" data-photo-reference></output>
                    <div class="disposition-slots" data-slots></div>
                </div>
            </div>
        </template>
    </div>
@endsection

@section('scripts')
    <script>
        window.dispositionReport = {{ \Illuminate\Support\Js::from([
            'draft' => $draft,
            'revision' => $revision,
            'photosUrl' => route('workorders.photos', ['id' => $workorder->id, 'check_source' => 1]),
            'saveUrl' => route('disposition-report.save', $workorder),
            'exportUrls' => ['PDF' => route('disposition-report.pdf', $workorder), 'XLS' => route('disposition-report.xls', $workorder)],
            'exportNames' => [
                'PDF' => \App\Models\WorkorderDispositionReport::fileName($workorder, 'pdf'),
                'XLS' => \App\Models\WorkorderDispositionReport::fileName($workorder, 'xls'),
            ],
            'previewUrl' => route('disposition-report.preview', $workorder),
            'layoutUrl' => route('disposition-report.layout', $workorder),
            'pdfJsUrl' => asset('assets/pdfjs/pdf.min.js'),
            'pdfWorkerUrl' => asset('assets/pdfjs/pdf.worker.min.js'),
            'maxTextHeight' => \App\Models\WorkorderDispositionReport::MAX_TEXT_HEIGHT,
        ]) }};
    </script>
    <script src="{{ asset('js/disposition-report.js') }}?v={{ filemtime(public_path('js/disposition-report.js')) }}" defer></script>
@endsection
