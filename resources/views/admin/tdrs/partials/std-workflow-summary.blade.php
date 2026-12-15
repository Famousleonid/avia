<div data-std-workflow-summary data-can-apply="{{ $existingHistory ? '0' : '1' }}">
    <p class="small text-body-secondary mb-3">{{ $workorder->instruction?->name }} · Complete Unit</p>

    @if($existingHistory)
        <div class="alert alert-warning" role="status">
            This work order has an existing STD repair order or process dates. Review that history before changing its STD workflow.
        </div>
    @endif

    <section>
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
