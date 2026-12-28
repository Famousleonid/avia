<dialog class="ec-scrap-dialog bg-body text-body border rounded-3 shadow" data-oem-dialog aria-labelledby="oem-title">
    <form method="post" action="{{ route('ec.register.correct-oem', $entry) }}" data-no-spinner>
        @csrf
        <input type="hidden" name="revision_id" value="{{ $revision?->id }}">
        <input type="hidden" name="entry_version" value="{{ $entry->version }}">
        <div class="ec-scrap-header border-bottom">
            <h2 class="h5 fw-semibold mb-1" id="oem-title">Correct OEM Decision</h2>
            <div class="fw-semibold" data-value="reference">WO {{ $entry->workorder->number }} · Sec {{ $entry->form_line }} · {{ $correspondence }}</div>
            <div data-value="part">P/N {{ $linkedPart->component->part_number }} · S/N {{ $linkedPart->serial_number ?: '—' }}</div>
        </div>
        <div class="ec-scrap-body">
            <div data-outcome>
                <strong>Denied by OEM</strong> · Only correct a recording error. A valid OEM refusal must remain in force.
            </div>
            <fieldset data-edit>
                <legend class="visually-hidden">Correction details</legend>
                <label>Corrected decision
                    <select name="result" class="form-select mt-1" required>
                        <option value="">Select an action</option>
                        <option value="withdraw">Withdraw the incorrect refusal</option>
                        <option value="customer">Declined by customer</option>
                    </select>
                </label>
                <label>Reason for correction
                    <textarea name="reason" class="form-control mt-1" rows="3" required minlength="5" maxlength="1000"
                              placeholder="Explain the error and identify the correct WO or document."></textarea>
                </label>
                <div>
                    <label for="oem-pdf">Supporting PDF · {{ $correspondence }}</label>
                    <select id="oem-pdf" class="form-select mt-1" name="media_id" required></select>
                    <div class="mt-1 text-body-secondary" data-pdf-hint></div>
                </div>
            </fieldset>
            <div data-review hidden>
                <dl class="mt-3 text-break">
                    <dt>Correction</dt>
                    <dd>Denied by OEM → <strong data-value="result"></strong></dd>
                    <dt>Reason</dt><dd data-value="reason"></dd>
                    <dt>Supporting PDF</dt><dd data-value="document"></dd>
                </dl>
                <div class="alert alert-warning py-2 mb-2 fw-semibold">
                    <span data-value="effect"></span>
                    <a data-other-hold class="alert-link" target="_blank" rel="noopener" hidden>View decision ↗</a>
                </div>
            </div>
            <a class="d-inline-block mt-2" data-evidence target="_blank" rel="noopener" hidden>Open supporting PDF</a>
            <label class="d-flex gap-2 mt-3" data-ack hidden>
                <input type="checkbox" class="form-check-input flex-shrink-0" name="confirmed" value="1" required disabled>
                I checked the WO, part and PDF. I confirm this entry was incorrect and authorize the change shown above.
            </label>
        </div>
        <div class="ec-scrap-footer border-top">
            <div role="alert" class="text-danger mb-2" hidden></div>
            <div class="d-flex flex-wrap gap-2 justify-content-end">
                <button type="button" class="btn btn-outline-secondary me-auto" data-cancel>Cancel</button>
                <button type="button" class="btn btn-outline-secondary" data-back hidden>Back</button>
                <button type="submit" class="btn btn-primary" data-next>Review correction</button>
                <button type="submit" class="btn btn-danger" data-confirm hidden disabled>Confirm correction</button>
            </div>
        </div>
    </form>
</dialog>
