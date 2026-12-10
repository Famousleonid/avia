@forelse($cards as $card)
    @php
        $wo = $card['workorder'];
        $progress = $card['process_progress'];
        $manualEcd = format_project_date($wo->expected_completion_date);
        $customer = $wo->customer?->name ?: 'No customer';
        $partNumber = $wo->unit?->part_number ?: '—';
        $serialNumber = $wo->serial_number ?: '—';
        $processesComplete = ($progress['has_tracked_processes'] ?? false) && $progress['total_remaining'] === 0;
        $detailsId = "ws-{$wo->id}-details";
        $openPanels = is_array($uiState['open'] ?? null) ? $uiState['open'] : [];
        $processesOpen = in_array("ws-{$wo->id}-processes", $openPanels, true);
        // Older saved states include EC panels that were opened automatically.
        $ecOpen = ($uiState['ecClosedByDefault'] ?? false) === true && in_array("ws-{$wo->id}-ec", $openPanels, true);
        $cardOpen = in_array($detailsId, $openPanels, true)
            || $processesOpen || $ecOpen
            || in_array("ws-{$wo->id}-parts", $openPanels, true);
    @endphp
    <section @class(['ws-card', 'ws-no-processes' => $processesComplete]) data-workorder="{{ $wo->id }}"
        data-ws-processes-url="{{ route('workorders.status.panel', [$wo, 'processes']) }}"
        data-ws-parts-url="{{ route('workorders.status.panel', [$wo, 'parts']) }}">
        <div class="ws-identity">
            <div class="ws-identity-data">
                <a class="ws-number" href="{{ route('mains.show', $wo->id) }}">w{{ $wo->number }}</a>
                <div class="ws-identity-pair">
                    <span @class(['ws-active' => !$wo->done_at && $wo->approve_at, 'ws-awaiting-approval' => !$wo->done_at && !$wo->approve_at])>{{ $wo->done_at ? 'Completed' : 'approve' }}@if(!$wo->done_at && $wo->approve_at) (@projectDate($wo->approve_at))@endif</span>
                    <span title="{{ $customer }}">{{ $customer }}</span>
                </div>
                <div class="ws-identity-pair">
                    <span title="{{ $partNumber }}">{{ $partNumber }}</span>
                    <span class="ws-secondary-data" title="S/N {{ $serialNumber }}">S/N {{ $serialNumber }}</span>
                </div>
            </div>
            <div class="ws-estimates" aria-live="polite">
                <form class="ws-ecd-form" action="{{ route('workorders.status.completion-date', $wo) }}" method="post" data-no-spinner>
                    @csrf
                    @method('PATCH')
                    <label for="ws-ecd-{{ $wo->id }}">ECD</label>
                    <input id="ws-ecd-{{ $wo->id }}" class="ws-ecd-input" name="expected_completion_date" type="text" autocomplete="off" value="{{ $manualEcd }}" data-saved="{{ $manualEcd }}" data-ecd-history="{{ $card['ecd_history'] }}" data-ecd-tone="{{ $card['ecd_tone'] }}" aria-label="ECD for w{{ $wo->number }}">
                    <button type="button" class="ws-ecd-clear" data-ws-clear-ecd aria-label="Clear ECD for w{{ $wo->number }}" title="Clear ECD" @if(!$manualEcd) hidden @endif><span aria-hidden="true">×</span></button>
                    <span class="ws-ecd-saving spinner-border" aria-hidden="true"></span>
                </form>
                <span class="ws-secondary-data" title="Total forecast days from Approval, including completed operations.">Process days: <span data-ws-days>—</span></span>
                <span><span data-ws-ecd-label>Calculated ECD:</span> <span data-ws-ecd>—</span></span>
                <div class="ws-remaining-metric">
                    @if($progress['has_processes'] ?? false)
                        Remaining processes: <strong data-ws-pending title="Parts / Bushings">{{ $progress['remaining_parts'] }}/{{ $progress['remaining_bushings'] }}</strong>
                    @else
                        <span class="ws-secondary-data">No processes created</span>
                    @endif
                </div>
                <div class="ws-estimate-actions">
                    <button type="button" class="ws-forecast-toggle" data-ws-forecast="{{ route('workorders.status.panel', [$wo, 'forecast']) }}" data-ws-remaining="ws-{{ $wo->id }}-forecast" aria-controls="ws-{{ $wo->id }}-forecast" aria-label="Calculate forecast for w{{ $wo->number }}" @disabled(!$wo->approve_at) @if(!$wo->approve_at) title="Approval is required to calculate the forecast" @endif><i class="bi bi-calculator" aria-hidden="true"></i> <span>Calculate</span></button>
                    <button type="button" class="ws-ro-toggle" data-ws-ro="{{ route('mains.quantum-ro-lines', $wo) }}" data-ws-number="w{{ $wo->number }}" aria-haspopup="dialog" aria-controls="wsRoModal" aria-label="RO Envelope for w{{ $wo->number }}">RO Envelope</button>
                </div>
            </div>
            <div class="ws-card-controls">
                <button type="button" class="ws-fullscreen-toggle" data-ws-fullscreen aria-haspopup="dialog" aria-controls="wsFullscreen" aria-label="Expand w{{ $wo->number }} to full window" title="Expand to full window"><i class="bi bi-arrows-fullscreen" aria-hidden="true"></i></button>
                <button type="button" class="ws-card-toggle" aria-controls="{{ $detailsId }}" aria-expanded="{{ $cardOpen ? 'true' : 'false' }}" aria-label="Details for w{{ $wo->number }}"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
            </div>
        </div>
        <div class="ws-halves" id="{{ $detailsId }}" @if(!$cardOpen) hidden @endif>
            <div class="ws-half">
                <button type="button" class="ws-half-toggle" data-ws-default-open data-ws-detail="ws-{{ $wo->id }}-processes" aria-controls="ws-{{ $wo->id }}-processes" aria-expanded="{{ $processesOpen ? 'true' : 'false' }}">
                    <span class="ws-half-label">Parts / Processes</span>
                    <span data-ws-panel-progress hidden></span>
                    <i class="bi bi-chevron-down"></i>
                </button>
                <div class="ws-detail" id="ws-{{ $wo->id }}-processes" data-ws-panel="processes" @if(!$processesOpen) hidden @endif>
                    <div class="ws-empty" role="status">Loading…</div>
                </div>
            </div>
            <div class="ws-half ws-ec">
                <button type="button" class="ws-half-toggle" data-ws-detail="ws-{{ $wo->id }}-ec" aria-controls="ws-{{ $wo->id }}-ec" aria-expanded="{{ $ecOpen ? 'true' : 'false' }}">
                    <span class="ws-half-label ws-ec-heading">EC <span class="ws-secondary-data" title="EC not required" data-ws-count="ec_na" hidden></span></span>
                    <strong data-ws-count="ec_label" hidden></strong><i class="bi bi-chevron-right" aria-hidden="true"></i>
                </button>
                <div class="ws-detail" id="ws-{{ $wo->id }}-ec" data-ws-panel="ec" @if(!$ecOpen) hidden @endif>
                    <div class="ws-empty" role="status">Loading…</div>
                </div>
            </div>
            <div class="ws-half">
                <button type="button" class="ws-half-toggle" data-ws-detail="ws-{{ $wo->id }}-parts" aria-controls="ws-{{ $wo->id }}-parts" aria-expanded="false">
                    <span class="ws-half-label">Replacement Parts</span>
                    <span data-ws-panel-progress hidden></span>
                    <i class="bi bi-chevron-down"></i>
                </button>
                <div class="ws-detail" id="ws-{{ $wo->id }}-parts" data-ws-panel="parts" hidden>
                    <div class="ws-empty" role="status">Loading…</div>
                </div>
            </div>
        </div>
    </section>
@empty
    <div class="ws-empty">No workorders match these filters.</div>
@endforelse
