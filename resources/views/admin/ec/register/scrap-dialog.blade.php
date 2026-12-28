<dialog class="ec-scrap-dialog bg-body text-body border rounded-3 shadow" aria-labelledby="ec-scrap-title"
        data-ec-scrap-dialog>
    <form method="post" data-no-spinner>
        @csrf
        <input type="hidden" name="confirmed" value="1">
        <input type="hidden" name="revision_id">
        <input type="hidden" name="token">
        <div class="ec-scrap-header border-bottom">
            <div class="d-flex align-items-center flex-wrap gap-2 justify-content-between">
                <h2 class="h5 fw-semibold mb-0" id="ec-scrap-title">Scrap Part</h2>
                <span class="text-body-secondary" data-reference></span>
            </div>
            <div class="fw-semibold mt-1" data-part></div>
        </div>
        <div class="ec-scrap-body">
            <div role="status" data-outcome></div>
            <fieldset>
                <legend class="visually-hidden">Scrap details</legend>
                <div class="ec-scrap-decision">
                    <div>
                        <div class="fw-semibold mb-1" id="ec-scrap-decision-label">Decision</div>
                        <div class="ec-scrap-options" role="radiogroup" aria-labelledby="ec-scrap-decision-label">
                            <label><input type="radio" class="form-check-input" name="decision" value="scrap_only" required> Scrap only</label>
                            <label><input type="radio" class="form-check-input" name="decision" value="order_new" required> Scrap &amp; Order New</label>
                        </div>
                    </div>
                    <label>Scrap date
                        <input type="date" class="form-control form-control-sm mt-1" name="scrapped_on" required
                               max="{{ today()->toDateString() }}" value="{{ today()->toDateString() }}">
                    </label>
                </div>
                <div>
                    @include('admin.tdr-processes.partials.scrap-assembly', ['assemblies' => []])
                    <div class="text-body-secondary" data-effect></div>
                </div>
                <div data-ec-work></div>
                <div class="ec-scrap-notes">
                    @include('admin.tdr-processes.partials.scrap-reason')
                    <label>Description
                        <textarea class="form-control form-control-sm mt-1" rows="2" maxlength="1000" name="description"></textarea>
                    </label>
                </div>
                <div class="text-body-secondary">
                    <i class="bi bi-bell me-1" aria-hidden="true"></i><span data-technician></span>
                </div>
            </fieldset>
        </div>
        <div class="ec-scrap-footer border-top bg-body-tertiary">
            <div role="alert" class="text-danger fw-semibold mb-2" hidden></div>
            <div class="d-flex justify-content-end gap-2">
                <button type="button" class="btn btn-outline-secondary btn-sm px-3" data-cancel autofocus>Cancel</button>
                <button type="submit" class="btn btn-danger btn-sm px-3">Confirm scrap</button>
            </div>
        </div>
    </form>
</dialog>
