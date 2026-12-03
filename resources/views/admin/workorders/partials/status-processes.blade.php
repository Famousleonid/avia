@if($rows->isEmpty())
    <div class="ws-empty">No processes recorded.</div>
@else
<table class="dir-table ws-table ws-process-table" style="--ws-ipl-width: {{ max(5, $rows->max(fn ($part) => mb_strlen((string) $part['ipl'])) + 2) }}ch">
    <colgroup><col style="width:27%"><col style="width:16%"><col style="width:7%"><col style="width:42%"><col style="width:8%"></colgroup>
    <thead><tr><th>(IPL) Part number</th><th>Description</th><th class="num">Qty</th><th>Process route</th><th class="num" title="Unfinished processes after the current process">Next</th></tr></thead>
    <tbody>
    @foreach($rows as $part)
        @php
            $remainingId = 'ws-'.$card['workorder']->id.'-remaining-'.$loop->index;
        @endphp
        <tr>
            <td title="{{ $part['ipl'] }} · {{ $part['pn'] }} · {{ $part['kind'] }}"><span class="ws-part-reference"><span class="ws-part-ipl">({{ $part['ipl'] ?: '—' }})</span><span class="ws-part-pn">{{ $part['pn'] ?: '—' }}</span></span></td>
            <td title="{{ $part['name'] }}">{{ $part['name'] }}</td><td class="num">{{ $part['qty'] }}</td>
            <td>
                <ul class="ws-route-steps">
                    @foreach($part['operations'] as $index => $operation)
                        @php
                            $isCurrent = $index === $part['current_index'];
                        @endphp
                        <li class="ws-route-step" title="{{ $operation['name'] }} · {{ $operation['vendor'] ?: 'Vendor not specified' }} · RO {{ $operation['ro'] ?: '—' }}@if($operation['since']) · Started @projectDate($operation['since'])@endif">
                            <strong>{{ $operation['name'] }}</strong>
                            @if($operation['finish'])
                                <span class="ws-route-state ws-active">Completed · @projectDate($operation['finish'])</span>
                            @else
                                <span @class(['ws-route-state', 'ws-sent' => $isCurrent, 'ws-secondary-data' => !$isCurrent])>{{ $operation['sent'] ? ($isCurrent ? 'Current · In progress' : 'In progress') : ($isCurrent ? 'Current' : '—') }}</span>
                                @if($operation['remaining_days'] !== null)
                                    <span @class(['ws-process-remaining', 'ws-process-overdue' => $operation['remaining_days'] < 0]) title="Started @projectDate($operation['since']) · {{ $operation['days'] }} calendar days · Due @projectDate($operation['due'])">{{ $operation['remaining_days'] }} days left</span>
                                @endif
                            @endif
                        </li>
                    @endforeach
                </ul>
            </td>
            <td class="num" title="{{ $part['ahead'] }} processes ahead{{ $part['earlier_pending'] ? '; '.$part['earlier_pending'].' earlier operations also unfinished' : '' }}">
                @if($part['pending']->isEmpty())
                    0
                @else
                    <button type="button" class="ws-remaining-toggle" data-ws-remaining="{{ $remainingId }}" aria-haspopup="dialog" aria-expanded="false" aria-controls="{{ $remainingId }}" aria-label="Show remaining processes for {{ $part['pn'] }}">{{ $part['ahead'] }}{{ $part['earlier_pending'] ? '*' : '' }}</button>
                    <template id="{{ $remainingId }}-template">
                        <div class="ws-remaining-heading"><span>Remaining processes · {{ $part['pn'] }} · {{ $part['kind'] }}</span><button type="button" data-ws-remaining-close aria-label="Close remaining processes">×</button></div>
                        <table class="ws-remaining-table"><colgroup><col style="width:8%"><col style="width:44%"><col style="width:34%"><col style="width:14%"></colgroup>
                            <thead><tr><th>#</th><th>Process</th><th>Status</th><th>Days left / std</th></tr></thead>
                            <tbody>@foreach($part['pending'] as $pendingProcess)
                                @php
                                    $position = match (true) {
                                        $loop->index === $part['earlier_pending'] => 'Current',
                                        $loop->index < $part['earlier_pending'] => 'Earlier',
                                        default => null,
                                    };
                                @endphp
                                <tr><td>{{ $loop->iteration }}</td><td>{{ $pendingProcess['name'] }}</td><td>{{ $pendingProcess['sent'] ? ($position ? $position.' · In progress' : 'In progress') : ($position ?? '—') }}</td><td @class(['ws-process-overdue' => $pendingProcess['remaining_days'] !== null && $pendingProcess['remaining_days'] < 0]) title="{{ $pendingProcess['remaining_days'] !== null ? 'Remaining calendar days from start date' : 'Standard days' }}">{{ $pendingProcess['remaining_days'] ?? ($pendingProcess['days'] ?: '—') }}</td></tr>
                            @endforeach</tbody>
                        </table>
                    </template>
                @endif
            </td>
        </tr>
    @endforeach
    </tbody>
</table>
@endif
