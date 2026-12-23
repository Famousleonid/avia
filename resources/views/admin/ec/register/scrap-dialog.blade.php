<dialog class="ec-scrap-dialog bg-body text-body border rounded-3 shadow" aria-labelledby="ec-scrap-title"
        data-ec-scrap-dialog data-auto="{{ session('ec_scrap_prompt') && !$errors->any() ? 1 : 0 }}">
    <form method="post" class="d-grid gap-3">
        @csrf
        <input type="hidden" name="confirmed" value="1">
        <input type="hidden" name="revision_id">
        <input type="hidden" name="token">
        <div>
            <h2 class="h5 mb-1" id="ec-scrap-title">Scrap Part</h2>
            <div class="small text-body-secondary" data-reference></div>
            <strong data-part></strong>
        </div>
        <div role="status" data-outcome></div>
        <fieldset class="d-grid gap-2">
            <legend class="visually-hidden">Replacement</legend>
            <label><input type="radio" name="decision" value="scrap_only" required> Scrap only</label>
            <label><input type="radio" name="decision" value="order_new" required> Scrap &amp; Order New</label>
            @include('admin.tdr-processes.partials.scrap-assembly', ['assemblies' => []])
            <div class="small text-body-secondary" data-effect></div>
            <label>Scrap date
                <input type="date" class="form-control form-control-sm" name="scrapped_on" required
                       max="{{ today()->toDateString() }}" value="{{ today()->toDateString() }}">
            </label>
            @include('admin.tdr-processes.partials.scrap-reason')
            <div class="small" data-technician></div>
        </fieldset>
        <div role="alert" class="text-danger small" hidden></div>
        <div class="d-flex justify-content-end gap-2">
            <button type="button" class="btn btn-outline-secondary btn-sm" data-cancel autofocus>Cancel</button>
            <button type="submit" class="btn btn-danger btn-sm">Confirm scrap</button>
        </div>
    </form>
</dialog>
