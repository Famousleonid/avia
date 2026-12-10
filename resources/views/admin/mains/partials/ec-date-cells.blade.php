@foreach(['sent_on', 'issue_date'] as $field)
    @php
        $display = format_project_date($entry?->$field);
        if ($field === 'issue_date') {
            $display ??= $entry?->issue_date_text;
        }
    @endphp
    <td class="main-date-cell" data-main-ec-date="{{ $field }}">
        <span class="main-readonly-date {{ filled($display) ? 'has-value' : 'is-empty' }}"
              @if($title = $entry?->dateAuditTitle($field)) title="{{ $title }}" @endif>{{ $display ?: '—' }}</span>
    </td>
@endforeach
