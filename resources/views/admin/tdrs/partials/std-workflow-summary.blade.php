<div data-std-workflow-summary data-can-apply="{{ $existingHistory ? '0' : '1' }}">
    <p class="small text-body-secondary mb-3">{{ $workorder->instruction?->name }} · Complete Unit</p>

    @if($existingHistory)
        <div class="alert alert-warning" role="status">
            This work order has an existing STD repair order or process dates. Review that history before changing its STD workflow.
        </div>
    @endif

    <div class="row g-4">
        <section class="col-md-5">
            <h3 class="h6">Printed parts lists</h3>
            <dl class="row small mb-0">
                <dt class="col-10 fw-normal">Current PRL</dt><dd class="col-2 text-end">{{ $prl['current'] }}</dd>
                <dt class="col-10 fw-normal">PRL after applying</dt><dd class="col-2 text-end">{{ $prl['ordinary'] }}</dd>
                <dt class="col-10 fw-normal">PRL Review after applying</dt><dd class="col-2 text-end">{{ $prl['review'] }}</dd>
            </dl>
        </section>
        <section class="col-md-7">
            <h3 class="h6">Standard processes after applying</h3>
            <table class="table table-sm small align-middle mb-0">
                <thead><tr><th scope="col">Process</th><th scope="col" class="text-end">Qty</th><th scope="col" class="text-end">Vendor queue rows</th></tr></thead>
                <tbody>
                @foreach($processQty as $type => $quantity)
                    <tr><th scope="row">{{ strtoupper($type) }}</th><td class="text-end">{{ $quantity }}</td><td class="text-end">{{ $queueRows['STD '.strtoupper($type)] ?? 0 }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </section>
    </div>

    @if($orders->isNotEmpty())
        <section class="mt-4">
            <h3 class="h6">TDR orders moving to PRL Review</h3>
            <div class="table-responsive">
                <table class="table table-sm small align-middle mb-0">
                    <thead><tr><th scope="col">IPL</th><th scope="col">Part number</th><th scope="col" class="text-end">Qty</th><th scope="col">Code</th></tr></thead>
                    <tbody>
                    @foreach($orders as $order)
                        <tr>
                            <td>{{ $order['component']['ipl_num'] }}</td>
                            <td>{{ $order['component']['part_number'] }}</td>
                            <td class="text-end">{{ $order['qty'] }}</td>
                            <td>{{ $order['codes']['code'] }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
