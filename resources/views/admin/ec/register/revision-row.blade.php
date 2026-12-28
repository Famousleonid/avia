@php
    $editable = $entry->workorder_id !== null;
    $formId = 'ec-revision-form-'.$entry->id.'-'.($revision?->id ?? 'new');
    $files = $revision ? ($documents?->get($revision->id) ?? collect()) : collect();
    $fileLinks = $files->map(fn ($media) => \App\Models\EcRegisterEntry::worksheetDocumentLink($media) + [
        'category' => \App\Models\EcRegisterEntry::DOCUMENT_GROUPS[$media->getCustomProperty('direction')] ?? 'PDF',
        'deleteUrl' => route('ec.register.revisions.documents.destroy', [$entry, $revision, $media->id]),
    ])->values();
    $label = 'Rev. '.$number;
@endphp
<tr class="ec-revision-row" @if($revision)
    data-ec-revision-id="{{ $revision->id }}" data-ec-revision-entry="{{ $entry->id }}" data-ec-revision-number="{{ $number }}" tabindex="0"
    @else data-ec-revision-draft hidden @endif>
    <td></td>
    <td colspan="7" class="ec-revision-info">
        <span title="{{ $revision?->correspondenceLabel() ?? 'Draft' }}">{{ $label }}</span>
        @if($editable)
            <form method="post" enctype="multipart/form-data" id="{{ $formId }}" data-ec-revision-form data-no-spinner
                  action="{{ $revision ? route('ec.register.revisions.update', [$entry, $revision]) : route('ec.register.revisions.store', $entry) }}">
                @csrf
                @if($revision)
                    @method('PATCH')
                    <input type="hidden" name="version" value="{{ $revision->version }}">
                @else
                    <input type="hidden" name="creation_token" value="{{ Str::uuid() }}">
                @endif
                <input type="hidden" name="approval_choice">
                <input type="hidden" name="approval_choices_revision">
                <input type="hidden" name="clear_approval_choice">
                <button type="submit" class="ec-revision-control ec-revision-save" aria-label="Save {{ $label }}" @if($revision) hidden @endif>Save</button>
                <span class="ec-revision-saved" title="Saved" data-ec-revision-saved @unless($revision) hidden @endunless>
                    <i class="bi bi-check-lg" aria-hidden="true"></i><span class="visually-hidden">{{ $label }} saved</span>
                </span>
                @if($revision)
                    <button type="submit" formnovalidate class="ec-revision-control text-danger"
                            data-ec-revision-delete="{{ route('ec.register.revisions.destroy', [$entry, $revision]) }}"
                            data-ec-revision-pdf-count="{{ $files->count() }}"
                            data-ec-revision-label="WO {{ $entry->workorder?->number ?? $entry->workorder_id }} · Sec {{ $entry->form_line }} · {{ $label }}"
                            title="Delete {{ $label }}" aria-label="Delete {{ $label }}">
                        <i class="bi bi-trash" aria-hidden="true"></i>
                    </button>
                @endif
                <span class="ec-revision-error text-danger" role="alert" data-ec-revision-error></span>
            </form>
        @endif
    </td>
    <td>
        <input class="ec-revision-input" form="{{ $formId }}" type="date" name="sent_on" aria-label="{{ $label }} Sent Date"
               value="{{ $revision?->sent_on?->toDateString() }}" @disabled(!$editable)>
    </td>
    <td class="ec-revision-approval @if($editable) ec-approval-editing @endif"
        data-ec-approval-label="{{ $revision?->approval_choice['label'] ?? '' }}"
        data-ec-status="{{ $revision?->approval_choice['action'] ?? '' }}">
        <div class="ec-approval-cell-content">
            <input class="ec-revision-input" form="{{ $formId }}" name="approval_number" aria-label="{{ $label }} Approval No."
                   maxlength="100" value="{{ $revision?->approval_number }}" @disabled(!$editable)>
            <span class="ec-approval-label" data-ec-revision-approval-label title="{{ $revision?->approval_choice['label'] ?? '' }}"
                  @if(empty($revision?->approval_choice['label'])) hidden @endif>{{ $revision?->approval_choice['label'] ?? '' }}</span>
        </div>
        @if($editable)
            <button type="button" class="ec-approval-picker" data-ec-revision-approval-picker
                    aria-label="{{ $label }} Approval choices" aria-controls="ec-approval-menu" aria-expanded="false">
                <i class="bi bi-chevron-down" aria-hidden="true"></i>
            </button>
        @endif
    </td>
    <td>
        <input class="ec-revision-input" form="{{ $formId }}" type="date" name="received_on" aria-label="{{ $label }} Received Date"
               value="{{ $revision?->received_on?->toDateString() }}" @disabled(!$editable)>
    </td>
    <td></td>
    <td class="ec-revision-files" data-ec-entry-id="{{ $entry->id }}" data-ec-revision-documents="{{ $fileLinks->toJson() }}" @if($editable)
        data-ec-revision-pdf="WO {{ $entry->workorder?->number ?? $entry->workorder_id }} · Sec {{ $entry->form_line }} · {{ $label }}"
        title="Double-click to add PDF files" @endif>
        @if($editable)
            @foreach(array_keys(\App\Models\EcRegisterEntry::DOCUMENT_DIRECTIONS) as $direction)
                <input form="{{ $formId }}" type="file" name="{{ $direction }}[]" accept="application/pdf" multiple hidden>
            @endforeach
        @endif
    </td>
    <td>
        <input class="ec-revision-input" form="{{ $formId }}" name="notes" aria-label="{{ $label }} Notes" maxlength="4000"
               value="{{ $revision?->notes }}" @disabled(!$editable)>
    </td>
</tr>
