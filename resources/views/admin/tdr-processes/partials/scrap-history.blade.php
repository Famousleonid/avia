@php
    $comp = $current_tdr->component;
    $manual = $comp?->manual ?? $current_tdr->workorder?->unit?->manuals;
@endphp
<div class="processes-modal-body" data-tdr-id="{{ $current_tdr->id }}"
     data-manual-number="{{ $manual?->number }}" data-manual-lib="{{ $manual?->lib }}"
     data-wo-number="{{ $current_tdr->workorder?->number }}" data-component-name="{{ $comp?->name }}"
     data-component-ipl="{{ $comp?->ipl_num }}" data-component-pn="{{ $comp?->part_number }}"
     data-serial-number="{{ $current_tdr->serial_number }}">
    <div data-scrap-history class="d-flex align-items-center flex-wrap gap-2 mb-2">
        <strong class="badge text-bg-danger">SCRAP</strong>
        <strong>{{ $current_tdr->replaced_by_tdr_id ? 'Scrap & Order New' : 'Scrap only' }}</strong>
        <span>{{ $scrap?->scrapped_on }}</span>
        <span class="text-break">{{ $current_tdr->scrap_reason }}</span>
        @if($undo)
            <button type="button" class="btn btn-sm btn-outline-primary ms-auto" data-undo-scrap>Undo Scrap</button>
        @endif
    </div>
    @if($undo)
        @include('admin.tdr-processes.partials.undo-scrap')
    @endif
    <div class="table-responsive">
        <table class="table table-sm table-bordered align-middle">
            <thead><tr>
                <th>Process</th><th>Repair / Description</th><th>RO</th><th>Started</th><th>Finished</th><th>Action</th>
            </tr></thead>
            <tbody>
            @foreach($tdrScopeProcesses as $step)
                @php
                    $state = $step->date_finish ? 'Completed' : ($states[$step->id] ?? '—');
                    $ecRepairs = $tdrScopeProcesses->where('ec_source_machining_id', $step->id)->flatMap(fn ($ec) => $ec->ecRepairIds());
                    $specs = \App\Models\TdrProcess::normalizeStoredProcessIds($step->processes);
                @endphp
                <tr @class(['opacity-75' => $state === 'Cancelled'])>
                    <td>{{ $step->processName?->labelForPart($current_tdr) ?? '—' }}</td>
                    <td>
                        @foreach($specs as $spec)
                            <div>• {{ $proces->firstWhere('id', $spec)?->process ?? $spec }}@if($ecRepairs->contains($spec)) (EC)@endif
                                @if(\App\Models\ProcessName::isMachiningPrintedForm($step->processName)){{ $step->descriptionForSpecification((int) $spec) }}@endif</div>
                        @endforeach
                        @if(!$specs || !\App\Models\ProcessName::isMachiningPrintedForm($step->processName))
                            {{ $step->description }}
                        @endif
                    </td>
                    <td>{{ $step->repair_order }}</td>
                    <td>{{ $step->date_start?->format('d/M/Y') }}</td>
                    <td>{{ $step->date_finish?->format('d/M/Y') }}</td>
                    <td>
                        @if($scrap?->process_id == $step->id)<span class="badge text-bg-danger">SCRAP</span>@endif
                        {{ $state }}
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
