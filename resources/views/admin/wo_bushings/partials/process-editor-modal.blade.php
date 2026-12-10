<div class="modal fade" id="addProcessesModal" tabindex="-1" aria-labelledby="addProcessesModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 760px; width: 96%; height: min(720px, 90vh);">
        <div class="modal-content bg-gradient" style="height: 100%; max-height: 720px;">
            <div class="modal-header">
                <h6 class="modal-title text-info" id="addProcessesModalLabel">{{ __('Add Processes') }}</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
            </div>
            <div class="modal-body p-0 overflow-hidden flex-grow-1" style="min-height: 0;">
                <iframe id="addProcessesIframe" src="about:blank" title="{{ __('Add Processes') }}"
                        style="width: 100%; height: 100%; border: none;"></iframe>
            </div>
        </div>
    </div>
</div>
