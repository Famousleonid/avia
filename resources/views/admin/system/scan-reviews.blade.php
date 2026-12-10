@extends('admin.master')

@section('style')
    <style>
        .scan-review-page { min-width: 0; min-height: 0; overflow-y: auto; }
        #scanCountdown { font-variant-numeric: tabular-nums; }
        .scan-review-name { overflow-wrap: anywhere; }
        .scan-review-table th, .scan-review-table td { white-space: nowrap; }
        .scan-review-table .scan-review-file, .scan-review-table .scan-review-date, .scan-review-table .scan-review-actions { width: 1%; }
        .scan-review-table .scan-review-file-name { display: block; max-width: 20rem; overflow: hidden; text-overflow: ellipsis; }
        #scanReviewEmpty[hidden], #scanAssignError[hidden] { display: none !important; }
    </style>
@endsection

@section('content')
    <section class="container-fluid scan-review-page py-3" aria-labelledby="scanReviewHeading">
        <h4 id="scanReviewHeading" class="mb-3">Scans for Review</h4>

        <dl class="d-flex flex-wrap column-gap-4 row-gap-2 border-bottom pb-3 mb-0">
            <div>
                <dt class="small text-body-secondary">Total PDFs uploaded to Work Orders</dt>
                <dd id="scanUploadedCount" class="fs-5 fw-semibold mb-0">{{ number_format($scanStatus['uploaded_count']) }}</dd>
            </div>
            <div>
                <dt class="small text-body-secondary">Next ScanFolder check</dt>
                <dd class="mb-0">
                    <span id="scanCountdown" class="fs-5 fw-semibold">10:00</span>
                    <span id="scanCountdownEstimate" class="small text-body-secondary ms-1">Estimated</span>
                </dd>
            </div>
        </dl>

        <div class="table-responsive mb-3" tabindex="0" role="region" aria-label="Unattached scans">
            <table class="table table-sm align-middle mb-0 scan-review-table">
                <thead>
                    <tr>
                        <th scope="col" class="scan-review-file">File</th>
                        <th scope="col">Reason</th>
                        <th scope="col" class="scan-review-date">Received</th>
                        <th scope="col" class="scan-review-actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($reviews as $review)
                        <tr data-scan-review>
                            <th scope="row" class="fw-semibold">
                                <span class="scan-review-file-name" title="{{ $review->original_name }}">{{ $review->original_name }}</span>
                            </th>
                            <td>{{ \App\Models\WorkorderScanReview::REASONS[$review->reason] ?? \App\Models\WorkorderScanReview::REASONS['review_required'] }}</td>
                            <td>
                                <time datetime="{{ $review->created_at->toIso8601String() }}">{{ $review->created_at->format('d/M/Y H:i') }}</time>
                            </td>
                            <td>
                                @if ($review->file_sha256)
                                    <div class="d-inline-flex gap-2">
                                        <a class="btn btn-sm btn-info" href="{{ route('admin.scan-reviews.show', $review) }}"
                                           target="_blank" rel="noopener" aria-label="Open PDF {{ $review->original_name }}">
                                            <i class="bi bi-eye me-1" aria-hidden="true"></i>Open PDF
                                        </a>
                                        <button type="button" class="btn btn-sm btn-outline-primary"
                                                data-bs-toggle="modal" data-bs-target="#scanAssignModal"
                                                data-assign-url="{{ route('admin.scan-reviews.assign', $review) }}"
                                                data-scan-name="{{ $review->original_name }}">
                                            Assign to Work Order
                                        </button>
                                    </div>
                                @else
                                    <span class="small text-body-secondary">PDF unavailable in AVIA</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    <tr id="scanReviewEmpty" @if($reviews->count()) hidden @endif>
                        <td colspan="4">{{ $reviews->total() > $reviews->count() ? 'No more scans on this page.' : 'No scans need review.' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        {{ $reviews->links() }}
    </section>

    <div class="modal fade" id="scanAssignModal" tabindex="-1" aria-labelledby="scanAssignHeading" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form id="scanAssignForm" class="modal-content" method="post" novalidate data-no-spinner>
                @csrf
                <div class="modal-header">
                    <h2 id="scanAssignHeading" class="modal-title fs-5">Assign PDF to a Work Order</h2>
                    <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p id="scanAssignName" class="scan-review-name fw-semibold"></p>
                    <div id="scanAssignError" class="alert alert-danger" role="alert" hidden></div>
                    <div class="mb-3">
                        <label for="scanAssignWo" class="form-label">Work order number</label>
                        <input id="scanAssignWo" name="workorder_number" class="form-control" placeholder="W108056"
                               required maxlength="11" autocomplete="off">
                    </div>
                    <div>
                        <label for="scanAssignProcess" class="form-label">Process</label>
                        <input id="scanAssignProcess" name="process_name" class="form-control" placeholder="MACHINING"
                               required maxlength="160" autocomplete="off">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Attach PDF</button>
                </div>
            </form>
        </div>
    </div>
@endsection

@section('scripts')
    <script>
        (() => {
            const countdown = document.getElementById('scanCountdown');
            const estimate = document.getElementById('scanCountdownEstimate');
            const uploadedCount = document.getElementById('scanUploadedCount');
            const statusUrl = @json(route('admin.scan-reviews.status'));
            const countFormat = new Intl.NumberFormat(document.documentElement.lang || 'en');
            const interval = 10 * 60 * 1000;
            let status = @json($scanStatus);
            let syncedAt = performance.now();
            let refreshing = false;

            function renderCountdown() {
                const now = status.server_time + performance.now() - syncedAt;
                const scheduled = status.next_run_at * 1000;
                const exact = scheduled > now;
                // Keep the last known bridge cadence, or use clock-aligned ten-minute slots.
                const remaining = exact ? scheduled - now : interval - (now - scheduled) % interval;
                const seconds = Math.ceil(remaining / 1000);
                const display = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
                estimate.hidden = exact;
                if (countdown.textContent !== display) {
                    countdown.textContent = display;
                }
            }

            async function refreshStatus() {
                if (document.hidden || refreshing) return;
                refreshing = true;
                try {
                    const response = await fetch(statusUrl, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                    if (!response.ok) return;
                    status = await response.json();
                    syncedAt = performance.now();
                    uploadedCount.textContent = countFormat.format(status.uploaded_count);
                    renderCountdown();
                } catch {
                    // Retain the last confirmed count and continue the estimated countdown.
                } finally {
                    refreshing = false;
                }
            }

            renderCountdown();
            refreshStatus();
            window.setInterval(renderCountdown, 1000);
            window.setInterval(refreshStatus, 15000);
            document.addEventListener('visibilitychange', refreshStatus);

            const modal = document.getElementById('scanAssignModal');
            const form = document.getElementById('scanAssignForm');
            const error = document.getElementById('scanAssignError');
            const submit = form.querySelector('[type="submit"]');
            let selectedRow = null;

            modal.addEventListener('show.bs.modal', event => {
                const trigger = event.relatedTarget;
                if (!trigger?.dataset.assignUrl) {
                    event.preventDefault();
                    return;
                }
                form.reset();
                form.action = trigger.dataset.assignUrl;
                document.getElementById('scanAssignName').textContent = trigger.dataset.scanName;
                error.hidden = true;
                selectedRow = trigger.closest('[data-scan-review]');
            });
            modal.addEventListener('shown.bs.modal', () => form.elements.workorder_number.focus());
            modal.addEventListener('hide.bs.modal', event => {
                if (submit.disabled) event.preventDefault();
            });
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (!selectedRow || submit.disabled) return;
                submit.disabled = true;
                error.hidden = true;
                try {
                    const response = await fetch(form.action, {
                        method: 'POST',
                        body: new FormData(form),
                        headers: { Accept: 'application/json' },
                    });
                    const result = await response.json().catch(() => ({}));
                    if (!response.ok) throw new Error(result.message || 'The PDF could not be attached.');

                    submit.disabled = false;
                    bootstrap.Modal.getInstance(modal).hide();
                    selectedRow.remove();
                    selectedRow = null;
                    document.getElementById('scanReviewEmpty').hidden = Boolean(document.querySelector('[data-scan-review]'));
                    window.showNotification?.(result.message, 'success');
                    refreshStatus();
                } catch (failure) {
                    error.textContent = failure.message;
                    error.hidden = false;
                } finally {
                    submit.disabled = false;
                }
            });
        })();
    </script>
@endsection
