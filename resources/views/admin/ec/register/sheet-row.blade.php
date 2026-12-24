@php
    $colors = $entry?->cell_colors ?? [];
    $customer = $entry?->workorder?->customer?->name;
    $approvalLabel = $entry?->approvalLabel();
@endphp
<tr class="ec-sheet-record" @if($entry)
        data-ec-entry="{{ $entry->id }}" data-ec-version="{{ $entry->version }}" data-ec-status="{{ $entry->status }}"
        data-ec-added-at="{{ $entry->getRawOriginal('created_at') }}"
        data-ec-correspondence="{{ $entry->correspondence }}"
        data-ec-order-new="{{ (int) $entry->order_new_event_exists }}"
        data-ec-scrapped="{{ (int) $entry->part_scrapped }}"
        data-ec-unsent-draft="{{ (int) $entry->isUnsentDraft() }}"
        data-ec-removes-standalone-process="{{ (int) ($entry->standalone_managed && $entry->tdr_process_id !== null) }}"
        data-ec-revision-count="{{ $entry->revisions_count ?? 0 }}" data-ec-revision-waiting="{{ (int) $entry->revision_waiting }}"
        data-ec-source-row="{{ $entry->formSourceRow() }}"
        data-ec-update="{{ route('ec.register.update', $entry) }}"
        data-ec-customer-id="{{ $entry->workorder?->customer_id }}"
        data-ec-issue-date="{{ $entry->issue_date?->toDateString() }}" data-ec-sent-on="{{ $entry->sent_on?->toDateString() }}"
        data-ec-issue-date-text="{{ $entry->issue_date_text }}" data-ec-approval-label="{{ $approvalLabel }}"
        data-ec-filter-ids='@json($entry->worksheetFilterIds($customer))'
        data-ec-documents='@json($entry->worksheetDocuments())'
    @else data-ec-draft @endif
    data-ec-colors="{{ json_encode($colors) }}">
    @foreach(\App\Models\EcRegisterEntry::REGISTER_COLUMNS as $column => $field)
        @php
            $value = match ($field) {
                'issue_date', 'sent_on' => format_project_date($entry?->$field),
                'customer' => $customer,
                default => $entry?->$field,
            };
            $display = $field === 'issue_date' ? $value ?? $entry?->issue_date_text : $value;
            $cellColors = $colors[$field] ?? [];
        @endphp
        <td @class(['ec-sheet-description' => $field === 'description', $format[$column] ?? ''])
            tabindex="-1" data-ec-field="{{ $field }}" data-ec-value="{{ $value }}"
            @unless($entry) data-ec-sheet-column="{{ $column }}" @endunless
            @if(in_array($field, \App\Models\EcRegisterEntry::INLINE_FIELDS, true)) data-ec-editable @endif
            @if($field === 'workorder_number' && $entry?->workorder)
                data-ec-upload-url="{{ route('ec.register.upload', $entry) }}"
                data-ec-upload-wo="{{ $entry->workorder->id }}"
                data-ec-upload-number="{{ $entry->workorder->number }}"
                data-ec-saved-value="{{ $value }}"
            @endif
            aria-label="{{ \App\Models\EcRegisterEntry::REGISTER_LABELS[$field] }}{{ $display !== null ? ' '.$display : '' }}{{ $field === 'approval_number' && $approvalLabel ? ' '.$approvalLabel : '' }}"
            @style([
                'background-color: '.($cellColors['background'] ?? '') => isset($cellColors['background']),
                'color: '.($cellColors['text'] ?? '') => isset($cellColors['text']),
                'font-weight: '.(!empty($cellColors['bold']) ? '700' : '400') => isset($cellColors['bold']),
            ])>
            @if($field === 'approval_number')
                <span class="ec-approval-cell-content">
                    <span data-ec-cell-value>{{ $display }}</span>
                    <span class="ec-approval-label" data-ec-approval-label title="{{ $approvalLabel }}" @if(!$approvalLabel) hidden @endif>{{ $approvalLabel }}</span>
                </span>
            @else
                <span data-ec-cell-value @if($field === 'form_line' && $entry && filled($display)) data-ec-open-card title="{{ $entry->order_new_event_exists ? 'Repair closed · Order New. Double-click to open EC form' : 'Double-click to open EC form' }}" @endif>@if($field === 'workorder_number' && $entry?->workorder && filled($display))<a data-ec-workorder-link href="{{ route('mains.show', $entry->workorder) }}">{{ $display }}</a>@else{{ $display }}@endif</span>
            @endif
        </td>
        @if($field === 'workorder_number')
            <td class="ec-sheet-attachments" data-ec-attachments></td>
        @endif
    @endforeach
</tr>
