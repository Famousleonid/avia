<dialog data-undo-dialog class="bg-body text-body border rounded-3 shadow p-3" style="width:min(460px,95vw)" aria-labelledby="undo-scrap-{{ $scrap->id }}">
    <form method="post" action="{{ route('tdrs.undo-scrap', $current_tdr) }}">
        @csrf
        <input type="hidden" name="version" value="{{ count($history) }}">
        @method('PATCH')
        <input type="hidden" name="scrap_id" value="{{ $scrap->id }}">
        <h5 id="undo-scrap-{{ $scrap->id }}">Undo Scrap</h5>
        <strong>{{ $comp?->name }} · P/N {{ $comp?->part_number }}</strong>
        <div class="small">S/N {{ $current_tdr->serial_number ?: '—' }} · Qty {{ $current_tdr->qty }}</div>
        <div class="small text-break mb-2">Scrapped {{ $scrap->scrapped_on }} · {{ $scrap->reason }}</div>
        <div class="border rounded p-2 mb-2">
            @if($order = $undo['order'])
                <div class="fw-semibold text-break">Order #{{ $order->id }} · {{ $order->orderComponentAssembly?->assy_part_number ?: $order->orderComponent?->part_number }} · Qty {{ $order->qty }}</div>
                @if($undo['protection'])
                    <div class="small">{{ $undo['protection'] }}</div>
                @else
                    <fieldset>
                        <legend class="small mb-1">Created during Scrap. No PO or receipt recorded.</legend>
                        <label class="d-block"><input type="radio" name="order_action" value="keep" required> Keep in Parts List</label>
                        <label class="d-block"><input type="radio" name="order_action" value="remove" required> Remove from Parts List</label>
                        <div class="small text-body-secondary mt-1">Check purchasing records before removal. This does not cancel an external purchase.</div>
                    </fieldset>
                @endif
            @else
                No replacement was requested.
            @endif
        </div>
        @if($undo['ec'])
            <div class="small text-warning-emphasis mb-2">The EC decision remains in effect. Undo does not authorize repair.</div>
        @endif
        <label class="w-100">Reason for undo
            <textarea name="undo_reason" rows="2" class="form-control form-control-sm" maxlength="1000" required></textarea>
        </label>
        <div role="alert" class="text-danger small mt-2"></div>
        <div class="d-flex justify-content-end gap-2 mt-2">
            <button type="button" class="btn btn-outline-secondary btn-sm" data-undo-cancel autofocus>Cancel</button>
            <button type="submit" class="btn btn-primary btn-sm">Confirm Undo</button>
        </div>
    </form>
</dialog>
