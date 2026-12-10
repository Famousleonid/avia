@if($rows->isEmpty())
    <div class="ws-empty">{{ $required ? 'EC record not created.' : 'EC not required.' }}</div>
@else
<table class="dir-table ws-table ws-ec-table"><colgroup><col style="width:28%"><col style="width:12%"><col style="width:30%"><col style="width:30%"></colgroup><thead><tr><th>Part</th><th>EC</th><th>Sent</th><th>Received</th></tr></thead><tbody>
@foreach($rows as $ec)
    <tr><td title="{{ $ec->description }}">{{ $ec->affected_part_number ?: $ec->assembly_part_number ?: '—' }}</td><td class="num" title="{{ $ec->issue_date ? 'EC received' : ($ec->sent_on ? 'EC sent' : 'EC open') }}{{ $ec->approval_number ? ' · '.$ec->approval_number : '' }}">
        @if($ec->issue_date)
            <i class="bi bi-box-arrow-in-left ws-ec-returned" role="img" aria-label="EC received"></i>
        @elseif($ec->sent_on)
            <i class="bi bi-arrow-right ws-ec-sent" role="img" aria-label="EC sent"></i>
        @else
            <span class="ws-ec-open" aria-label="EC open">EC</span>
        @endif
    </td><td>{{ format_project_date($ec->sent_on) ?: '—' }}</td><td>{{ format_project_date($ec->issue_date) ?: $ec->issue_date_text ?: '—' }}</td></tr>
@endforeach
</tbody></table>
@endif
