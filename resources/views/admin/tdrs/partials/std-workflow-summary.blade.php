<div data-std-workflow-summary data-can-apply="{{ $existingHistory ? '0' : '1' }}">
    @php
        $scopeLabel = match ($workorder->scope_type) {
            \App\Models\Unit::SCOPE_PART_GROUP_OPTION => 'Assembly',
            \App\Models\Unit::SCOPE_COMPONENT => 'Part',
            default => 'Complete Unit',
        };
    @endphp
    <p class="small text-body-secondary mb-3">{{ $workorder->instruction?->name }} · {{ $scopeLabel }}</p>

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
