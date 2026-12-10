<table class="dir-table ws-table ws-replacement-table" aria-label="{{ $tableLabel }}">
    <colgroup><col style="width:12%"><col style="width:26%"><col style="width:32%"><col style="width:14%"><col style="width:16%"></colgroup>
    <thead><tr><th>IPL</th><th>Part number</th><th>Description</th><th class="num">Ordered</th><th class="num" title="Quantity reserved on this WO in Quantum"><span class="ws-reserve-box" aria-hidden="true"></span> Qty Res</th></tr></thead>
    <tbody>
        @foreach($partRows as $part)
            @php($reserve = $part['reserve'] ?? null)
            <tr>
                <td title="{{ $part['ipl'] }}">{{ $part['ipl'] }}</td>
                <td title="{{ $part['pn'] }}">{{ $part['pn'] ?: '—' }}
                    @if($reserve && strcasecmp($reserve['pn'], trim((string) $part['pn'])) !== 0)
                        <small class="d-block ws-secondary-data" title="Matched Quantum P/N">{{ $reserve['pn'] }}</small>
                    @endif
                </td>
                <td title="{{ $part['name'] }}">{{ $part['name'] }}</td>
                <td class="num">{{ $part['ordered'] }}</td>
                <td class="num">{{ $reserve ? $formatQty($reserve['qty']) : '—' }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
