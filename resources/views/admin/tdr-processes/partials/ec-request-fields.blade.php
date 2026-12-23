@if(isset($machiningEcRequests))
    <div data-ec-repair-fields hidden></div>
    @if($draft = app(\App\Services\MachiningEcRequests::class)->confirmationCard($current_tdr_processes, $current_tdr, auth()->user()))
        <label class="form-check mb-2">
            <input class="form-check-input" type="checkbox" name="ec_append_confirmation" value="{{ $draft->id }}:{{ $draft->version }}">
            Confirm adding newly selected repairs to the existing EC draft (Sec {{ $draft->form_line }})
        </label>
    @endif
@endif
