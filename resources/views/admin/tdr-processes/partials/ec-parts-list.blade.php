@if($scrap?->ec_register_entry_id && $scrap->replacement_id)
    <div class="my-2 small">
        <a href="{{ route('tdrs.prlForm', $wo->id) }}" target="_blank" rel="noopener">Open Parts List ↗</a>
        @if($check = \App\Services\EcScrap::verification($scrap))
            <span class="badge text-bg-success">Parts List verified</span> {{ $check->actor }} · {{ $check->created_at->format('d/M/Y H:i') }}
        @else
            <span class="badge text-bg-warning">Parts List review pending</span> Check the replacement and print or update the existing copy.
            @if(!($readOnly ?? false) && \App\Services\EcScrap::canVerify($wo, auth()->user()))
                <form action="{{ route('tdrs.scrap-parts-list', $scrap->tdr_id) }}" method="post" class="d-flex flex-wrap gap-2 align-items-center mt-1">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="scrap_id" value="{{ $scrap->id }}">
                    <input type="hidden" name="replacement_id" value="{{ $scrap->replacement_id }}">
                    <label><input type="checkbox" name="verified" value="1" required> I verified the printed or updated Parts List</label>
                    <button type="submit" class="btn btn-sm btn-outline-success">Confirm review</button>
                </form>
            @endif
        @endif
    </div>
@endif
