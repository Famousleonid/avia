@php
    $formatQty = fn ($qty) => rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');
    $prlRows = $rows->where('kit', false);
    $kitRows = $rows->where('kit', true);
@endphp

<section aria-label="PRL">
    <div class="ws-prl-heading">
        <div class="ws-prl-summary">
            <h3 class="ws-parts-section-title">PRL</h3>
            @if($prlRows->isNotEmpty())
                @include('admin.workorders.partials.status-quantity-progress', $prlProgress + ['label' => 'Ordered / quantity covered by Quantum reserve (PRL)'])
            @endif
        </div>
        @if($prlRows->isNotEmpty())
            <input type="search" class="form-control form-control-sm ws-prl-search" data-ws-prl-search
                   aria-label="Search PRL by IPL, part number or description" placeholder="Search IPL / P/N / Description" autocomplete="off">
        @endif
    </div>
    @if($prlRows->isNotEmpty())
        @include('admin.workorders.partials.status-replacement-quantities', ['partRows' => $prlRows, 'tableLabel' => 'PRL parts'])
        <p class="ws-empty mb-0" data-ws-prl-no-matches role="status" hidden>No matching PRL parts.</p>
    @else
        <div class="ws-empty">No PRL parts recorded.</div>
    @endif
</section>

@if($kitRows->isNotEmpty())
    <details class="ws-parts-disclosure ws-kit-details">
        <summary class="ws-parts-section-title">
            KIT
            @include('admin.workorders.partials.status-quantity-progress', $kitProgress + ['label' => 'Ordered / quantity covered by Quantum reserve (KIT)'])
        </summary>
        @include('admin.workorders.partials.status-replacement-quantities', ['partRows' => $kitRows, 'tableLabel' => 'KIT replacement quantities'])
    </details>
@endif

@if(!empty($purchaseOrders))
    <details class="ws-parts-disclosure ws-purchase-orders">
        <summary class="ws-parts-section-title">Purchase orders · {{ count($purchaseOrders) }}</summary>
        <table class="dir-table ws-table" aria-label="Quantum purchase orders for this workorder">
            <colgroup><col style="width:27%"><col style="width:17%"><col style="width:16%"><col style="width:17%"><col style="width:23%"></colgroup>
            <thead><tr><th>Part number</th><th>PO number</th><th class="num" title="Quantity ordered for this WO">PO Ordered</th><th class="num" title="Quantity received against this WO's PO allocation">PO Received</th><th class="num" title="Next Delivery on the Quantum purchase-order line">Next Delivery</th></tr></thead>
            <tbody>
                @foreach($purchaseOrders as [$pn, $po, $ordered, $received, $delivery])
                    <tr>
                        <td title="{{ $pn }}">{{ $pn }}</td>
                        <td title="{{ $po }}">{{ $po }}</td>
                        <td class="num">{{ $formatQty($ordered) }}</td>
                        <td class="num">{{ $formatQty($received) }}</td>
                        <td class="num">{{ $delivery ? format_project_date($delivery) : '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </details>
@elseif(isset($purchaseOrders))
    <div class="ws-kit-summary"><span>No linked purchase orders</span></div>
@else
    <div class="ws-kit-summary"><span>Quantum purchase orders unavailable</span></div>
@endif

@if($reserveExportedAt ?? null)
    <div class="ws-kit-summary"><span>Quantum snapshot {{ \Illuminate\Support\Carbon::parse($reserveExportedAt)->tz(config('app.timezone'))->format('d/M/Y H:i') }}</span></div>
@endif
