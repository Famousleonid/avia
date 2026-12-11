@extends('admin.master')

@section('style')
    <link rel="stylesheet" href="{{ asset('css/ec-register.css') }}?v={{ filemtime(public_path('css/ec-register.css')) }}">
@endsection

@section('content')
    @php
        $workorderNumber = old('workorder_number', $entry->workorder_number);
        $formatActivityValue = static fn (mixed $value) => is_array($value)
            ? json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
            : ($value ?? '—');
    @endphp
    <section class="ec-register" aria-labelledby="ec-title" data-ec-editor
             data-workorders-url="{{ route('ec.register.workorders') }}">
        <a class="ec-back" href="{{ $worksheetUrl ?? route('ec.register.index') }}"><i class="bi bi-arrow-left me-2"></i>EC register</a>
        <header class="ec-header">
            <div>
                <h1 id="ec-title">{{ $entry->exists ? $entry->description : 'New EC' }}</h1>
                @if($workorderNumber)
                    <div class="text-body-secondary">Work Order {{ $workorderNumber }}</div>
                @endif
            </div>
            <button type="submit" form="ec-editor-form" class="btn btn-primary">Save record</button>
        </header>
        @if(session('ec_notice'))
            <div role="status" class="alert alert-success">{{ session('ec_notice') }}</div>
        @endif
        <div class="alert alert-danger" role="alert" data-ec-navigation-error hidden>
            Unable to confirm navigation. Save your changes before leaving.
        </div>
        @if($errors->any())
            <div class="alert alert-danger" role="alert">
                @foreach($errors->all() as $message)
                    <div>{{ $message }}</div>
                @endforeach
            </div>
        @endif

        <div class="ec-editor-grid">
            <form method="POST" id="ec-editor-form" class="ec-panel ec-editor-card"
                  action="{{ $entry->exists ? route('ec.register.update', $entry) : route('ec.register.store') }}">
                @csrf
                @if($entry->exists)
                    @method('PATCH')
                    <input type="hidden" name="version" value="{{ old('version', $entry->version) }}">
                    @if(isset($worksheetUrl))
                        <input type="hidden" name="worksheet_query" value="{{ request()->query('worksheet_query') }}">
                    @endif
                @elseif(isset($source))
                    <input type="hidden" name="source" value="{{ $source->id }}">
                @endif
                <h2>Case details</h2>
                <div class="ec-field-grid">
                    <label>Work Order
                        <input name="workorder_number" class="form-control" list="ec-workorders" data-wo-search
                               maxlength="100" value="{{ $workorderNumber }}" autocomplete="off">
                        <datalist id="ec-workorders"></datalist>
                    </label>
                    <label>Type
                        <select class="form-select" name="type" required>
                            @foreach(['CONC', 'RDA'] as $type)
                                <option @selected(old('type', $entry->type) === $type)>{{ $type }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="ec-field-wide">Repair / Modification Part Description
                        <input name="description" class="form-control" maxlength="500" required value="{{ old('description', $entry->description) }}">
                    </label>
                    @foreach(['assembly_part_number' => 'End Assy / Part No.', 'affected_part_number' => 'Affected Part No.', 'applicability' => 'Applicability', 'applicability_variant' => 'Applicability variant'] as $column => $label)
                        <label>{{ $label }}
                            <input class="form-control" name="{{ $column }}" maxlength="150" value="{{ old($column, $entry->$column) }}">
                        </label>
                    @endforeach
                </div>
                <h2 class="ec-editor-section">Submission and result</h2>
                <div class="ec-field-grid">
                    <label>Status
                        <select class="form-select" name="status">
                            @foreach(\App\Models\EcRegisterEntry::STATUSES as $value => $text)
                                <option value="{{ $value }}" @selected(old('status', $entry->status) === $value)>{{ $text }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Sent on
                        <input name="sent_on" class="form-control" placeholder="dd/Mmm/yyyy" value="{{ old('sent_on', format_project_date($entry->sent_on)) }}">
                    </label>
                    <label>Approval / EC No.
                        <input name="approval_number" class="form-control" maxlength="100" value="{{ old('approval_number', $entry->approval_number) }}">
                    </label>
                    <label>Issue Date
                        <input name="issue_date" class="form-control" placeholder="dd/Mmm/yyyy" value="{{ old('issue_date', format_project_date($entry->issue_date)) }}">
                    </label>
                    <label class="ec-field-wide">Notes
                        <textarea name="notes" class="form-control" maxlength="4000" rows="3">{{ old('notes', $entry->notes) }}</textarea>
                    </label>
                </div>
            </form>
            <aside class="ec-editor-sidebar">
                <section class="ec-panel ec-editor-card">
                    <h2>EC documents</h2>
                    @if($entry->exists && $entry->workorder)
                        <p class="text-body-secondary">Work Order {{ $entry->workorder->number }} · Documents → EC</p>
                        <form data-ec-upload method="POST" action="{{ route('ec.register.upload', $entry) }}" enctype="multipart/form-data">
                            @csrf
                            <label class="ec-upload-direction">Document type
                                <select class="form-select" name="direction">
                                    <option value="send">Send</option>
                                    <option value="received">Received · EC number</option>
                                </select>
                            </label>
                            <input id="ec-pdf-file" class="visually-hidden" type="file" name="pdf" accept="application/pdf,.pdf" multiple>
                            <label class="ec-dropzone" for="ec-pdf-file" data-ec-dropzone>
                                <i class="bi bi-cloud-arrow-up"></i>
                                <strong>Drop PDF attachments</strong>
                                <span>or browse files</span>
                            </label>
                            <p class="ec-upload-message text-body-secondary mb-0" data-ec-upload-message role="status"></p>
                        </form>
                        <ul class="ec-documents">
                            @foreach($documents as $document)
                                <li data-media-id="{{ $document->id }}"><i class="bi bi-file-earmark-pdf"></i>
                                    <a href="{{ route('workorders.pdf.show', ['workorderId' => $entry->workorder_id, 'mediaId' => $document->id]) }}" target="_blank" rel="noopener">
                                        {{ $document->name }}
                                    </a>
                                    <small>{{ format_project_date($document->created_at) }}</small>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="text-body-secondary mb-0">Link a Work Order and save the record to attach PDFs.</p>
                    @endif
                </section>
                @if(isset($history))
                    <section class="ec-panel ec-editor-card">
                        <h2>Activity</h2>
                        <ol class="ec-history">
                            @foreach($history as $event)
                                <li>
                                    <details>
                                        <summary><strong>{{ $event->action }}</strong> · {{ $event->actor }}
                                            <small>{{ format_project_date($event->created_at) }} {{ $event->created_at->format('H:i') }}</small>
                                        </summary>
                                        @php
                                            $details = $event->details['after'] ?? $event->details;
                                            $before = $event->details['before'] ?? [];
                                        @endphp
                                        <dl>
                                            @foreach(\Illuminate\Support\Arr::except($details, ['sample_key', 'draft_token', 'workorder_id', 'tdr_process_id', 'updated_at', 'created_at', 'id']) as $field => $value)
                                                @php
                                                    $previous = array_key_exists($field, $before)
                                                        ? $formatActivityValue($before[$field]).' → '
                                                        : '';
                                                @endphp
                                                <dt>{{ Str::of($field)->replace('_', ' ')->ucfirst() }}</dt>
                                                <dd>{{ $previous }}{{ $formatActivityValue($value) }}</dd>
                                            @endforeach
                                        </dl>
                                    </details>
                                </li>
                            @endforeach
                        </ol>
                        {{ $history->onEachSide(0)->links() }}
                    </section>
                @endif
            </aside>
        </div>
    </section>
@endsection

@section('scripts')
    <script src="{{ asset('js/ec-register.js') }}?v={{ filemtime(public_path('js/ec-register.js')) }}" defer></script>
@endsection
