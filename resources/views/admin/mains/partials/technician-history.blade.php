@php
    $technicianHistoryService = app(\App\Services\Workorders\TechnicianHistory::class);
    $technicianChain = $technicianChain ?? $technicianHistoryService->chain($workorder);
@endphp
@if($technicianChain->isNotEmpty())
<div class="modal fade" id="technicianHistoryModal" tabindex="-1" aria-labelledby="technicianHistoryTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="technicianHistoryTitle">Technician history · w {{ $workorder->number }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                @if($technicianHistoryService->isParticipant($workorder->user))
                    <p>Current technician: <span class="text-info">{{ $workorder->user->selection_name }}</span></p>
                @else
                    <p>Last technician: <span class="text-info">{{ $technicianChain->last()->to_name }}</span></p>
                @endif
                @foreach($technicianChain as $transfer)
                    <div class="border rounded p-3 mb-2">
                        <div class="d-flex flex-wrap justify-content-between gap-2">
                            <strong>{{ $transfer->from_name ?? '—' }} → {{ $transfer->to_name ?? 'Unassigned' }}</strong>
                            <span class="text-info">{{ format_project_date($transfer->transferred_at) }} {{ $transfer->transferred_at->format('H:i') }}</span>
                        </div>
                        <div class="small text-muted">Changed by: {{ $transfer->changed_by_name ?? 'Unknown' }}</div>
                        @if($transfer->stage_name)<div class="small">Stage: {{ $transfer->stage_name }}</div>@endif
                        @if($transfer->note)<div class="mt-1" style="white-space: pre-wrap; overflow-wrap: anywhere;">{{ $transfer->note }}</div>@endif
                    </div>
                @endforeach
                <div class="small text-muted">Earlier assignments are shown only when recorded in the log.</div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div>
        </div>
    </div>
</div>
@endif
