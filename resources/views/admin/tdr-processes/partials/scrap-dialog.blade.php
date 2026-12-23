<dialog data-scrap-dialog class="bg-body text-body border rounded-3 shadow p-3" style="width:min(430px,95vw)">
    <form action="{{ route('tdrs.scrap', $current_tdr) }}" method="POST">
        @csrf
        @method('PATCH')
        <input type="hidden" name="process_id">
        <h5>{{ __('Scrap Part') }}</h5>
        <div class="fw-semibold">{{ $comp->name ?? '' }} · {{ $comp->part_number ?? '' }}</div>
        <div class="small mb-2">S/N {{ $current_tdr->serial_number ?: '—' }} · Qty {{ max(1, (int) $current_tdr->qty) }} · <span data-scrap-name></span></div>
        <div class="border-top py-2 d-flex flex-wrap gap-3">
            <label><input type="radio" name="decision" value="scrap_only" required> {{ __('Scrap only') }}</label>
            @php $assemblies = \App\Services\TdrScrap::assemblies($current_tdr); @endphp
            <label><input type="radio" name="decision" value="order_new" @disabled($comp?->np && !$assemblies)> {{ __('Scrap & Order New') }}</label>
        </div>
        @if($comp?->np && !$assemblies)
            <div class="small text-body-secondary mb-2">No orderable ASSY is configured for this NP part.</div>
        @endif
        @include('admin.tdr-processes.partials.scrap-assembly', ['assemblies' => $assemblies])
        <label class="w-100 mb-2">{{ __('Scrap date') }}
            <input type="date" name="scrapped_on" class="form-control form-control-sm" required value="{{ today()->toDateString() }}" max="{{ today()->toDateString() }}">
        </label>
        @include('admin.tdr-processes.partials.scrap-reason')
        <p class="small text-body-secondary my-2">{{ __('This stops further work on the entire TDR row. The process history and EC documents will be kept.') }}</p>
        <div role="alert" class="text-danger small mb-2"></div>
        <div class="d-flex justify-content-end gap-2">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-scrap-cancel>{{ __('Cancel') }}</button>
            <button type="submit" class="btn btn-sm btn-danger">{{ __('Confirm scrap') }}</button>
        </div>
    </form>
</dialog>
