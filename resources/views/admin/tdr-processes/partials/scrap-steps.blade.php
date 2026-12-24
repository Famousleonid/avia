<div class="table-responsive">
    <table class="table table-sm table-bordered align-middle">
        <thead><tr>
            <th>Process</th><th>Repair / Description</th><th>RO</th><th>Started</th><th>Finished</th><th>Action</th>
        </tr></thead>
        <tbody>
        @php $shownTravelers = []; @endphp
        @foreach($tdrScopeProcesses as $step)
            @php
                $performed = $states['performed'][$step->id] ?? [];
                $state = $step->date_finish && !$performed ? 'Completed' : ($states[$step->id] ?? '—');
                $number = (int) ($step->traveler_group ?: 1);
                $flags = $states['traveler_performed'][$number] ?? [];
                $inTraveler = isset($flags[$step->id]);
                $ecRepairs = $tdrScopeProcesses->where('ec_source_machining_id', $step->id)->flatMap(fn ($ec) => $ec->ecRepairIds());
                $specs = \App\Models\TdrProcess::normalizeStoredProcessIds($step->processes);
            @endphp
            @if($inTraveler)
                @if(!isset($shownTravelers[$number]))
                    @php $shownTravelers[$number] = true; @endphp
                    <tr class="table-active fw-semibold">
                        <td colspan="2">Traveler #{{ $number }} · {{ count(array_filter($flags)) }}/{{ count($flags) }} performed</td>
                        <td>{{ $step->repair_order }}</td>
                        <td>{{ $step->date_start?->format('d/M/Y') }}</td>
                        <td>{{ $step->date_finish?->format('d/M/Y') }}</td>
                        <td>{{ $state }}</td>
                    </tr>
                @endif
                @php $state = $flags[$step->id] ? 'Performed' : 'Not performed'; @endphp
            @endif
            <tr @class(['opacity-75' => $state === 'Cancelled'])>
                <td>{{ $step->processName?->labelForPart($current_tdr) ?? '—' }}</td>
                <td>
                    @foreach($specs as $spec)
                        <div>
                            @if(isset($performed[$spec]))
                                <span @class(['badge me-1', 'text-bg-success' => $performed[$spec], 'text-bg-secondary' => !$performed[$spec]])>{{ $performed[$spec] ? 'Performed' : 'Cancelled' }}</span>
                            @else
                                •
                            @endif
                            {{ $proces->firstWhere('id', $spec)?->process ?? $spec }}@if($ecRepairs->contains($spec)) (EC)@endif
                            @if(\App\Models\ProcessName::isMachiningPrintedForm($step->processName)){{ $step->descriptionForSpecification((int) $spec) }}@endif</div>
                    @endforeach
                    @if(!$specs || !\App\Models\ProcessName::isMachiningPrintedForm($step->processName))
                        {{ $step->description }}
                    @endif
                </td>
                @if($inTraveler)
                    <td colspan="3" class="small text-body-secondary">Traveler #{{ $number }}</td>
                @else
                    <td>{{ $step->repair_order }}</td>
                    <td>{{ $step->date_start?->format('d/M/Y') }}</td>
                    <td>{{ $step->date_finish?->format('d/M/Y') }}</td>
                @endif
                <td>
                    @forelse($cards->get($step->id, []) as $card)
                        <div>EC · Sec {{ $card->form_line }} · {{ $card->isUnsentDraft() ? 'Cancelled — Part Scrapped' : $state }}</div>
                    @empty
                        {{ $state }}
                    @endforelse
                    @if($scrap?->process_id == $step->id)<span class="badge text-bg-danger ms-1">SCRAP</span>@endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
