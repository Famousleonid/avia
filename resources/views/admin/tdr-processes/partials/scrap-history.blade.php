@php
    $comp = $current_tdr->component;
    $manual = $comp?->manual ?? $current_tdr->workorder?->unit?->manuals;
@endphp
<div class="processes-modal-body scrap-history-body" data-tdr-id="{{ $current_tdr->id }}"
     data-manual-number="{{ $manual?->number }}" data-manual-lib="{{ $manual?->lib }}"
     data-wo-number="{{ $current_tdr->workorder?->number }}" data-component-name="{{ $comp?->name }}"
     data-component-ipl="{{ $comp?->ipl_num }}" data-component-pn="{{ $comp?->part_number }}"
     data-serial-number="{{ $current_tdr->serial_number }}">
    <div data-scrap-history class="d-flex align-items-center flex-wrap gap-2 mb-2">
        <strong class="badge text-bg-danger">SCRAP</strong>
        <strong>{{ $current_tdr->replaced_by_tdr_id ? 'Scrap & Order New' : 'Scrap only' }}</strong>
        <span>{{ format_project_date($scrap?->scrapped_on) }}</span>
        <span class="flex-grow-1"></span>
        @if($canEdit)
            <button type="button" class="btn btn-sm btn-outline-info" data-edit-scrap>Edit Scrap</button>
        @endif
        @if($undo)
            <button type="button" class="btn btn-sm btn-outline-primary" data-undo-scrap>Undo Scrap</button>
        @endif
    </div>
    @if($canEdit)
        @include('admin.tdr-processes.partials.scrap-dialog', ['editRecord' => $record])
    @endif
    <div class="text-break mb-2">
        <strong>Based on</strong> {{ $record['basis_label'] ?? '—' }}
        <strong class="ms-2">Reason</strong> {{ $current_tdr->scrap_reason }}
        @if($scrap?->description)
            <div style="white-space:pre-wrap"><strong>Description</strong> {{ $scrap->description }}</div>
        @endif
    </div>
    @include('admin.tdr-processes.partials.ec-parts-list', ['wo' => $current_tdr->workorder])
    @if($record)
        <details class="small mb-2 text-break">
            <summary>Scrap history ({{ count($history) + 1 }})</summary>
            @foreach(array_reverse($history) as $edit)
                <div class="border-start ps-2 my-2">
                    <strong>{{ $edit['actor'] }}</strong> · {{ \Illuminate\Support\Carbon::parse($edit['at'])->format('d/M/Y H:i') }}
                    @if(isset($edit['decision']))
                        @php $change = $edit['decision']; @endphp
                        <div>Decision · {{ $change['after'] === 'order_new' ? 'Scrap only → Scrap & Order New' : 'Scrap & Order New → Scrap only' }}</div>
                        <div>Replacement #{{ $change['order_id'] }} · {{ $change['part_number'] }} · Qty {{ $change['qty'] }} ·
                            {{ ['created' => 'Added to Parts List', 'existing' => 'Existing order linked', 'restored' => 'Order restored', 'removed' => 'Removed from Parts List', 'released' => 'Unlinked, order kept'][$change['action']] }}
                        </div>
                    @endif
                    @foreach($edit['performed']['after'] ?? [] as $rowId => $flags)
                        @foreach($flags as $spec => $performed)
                            @if(($edit['performed']['before'][$rowId][$spec] ?? null) !== $performed)
                                <div>{{ $proces->firstWhere('id', $spec)?->process ?? $spec }} · {{ $performed ? 'Performed' : 'Not performed' }}</div>
                            @endif
                        @endforeach
                    @endforeach
                    @foreach($edit['traveler_performed']['after'] ?? [] as $number => $flags)
                        @foreach($flags as $stepId => $performed)
                            @php $previous = $edit['traveler_performed']['before'][$number][$stepId] ?? null; @endphp
                            @if($previous !== $performed)
                                <div>Traveler #{{ $number }} · {{ $tdrScopeProcesses->firstWhere('id', $stepId)?->processName?->name ?? $stepId }}
                                    · {{ is_null($previous) ? 'Unrecorded' : ($previous ? 'Performed' : 'Not performed') }}
                                    → {{ $performed ? 'Performed' : 'Not performed' }}</div>
                            @endif
                        @endforeach
                    @endforeach
                    @if(isset($edit['machining']))
                        @foreach(['started' => 'Machining started', 'finished' => 'Machining finished'] as $key => $label)
                            @if($edit['machining']['before'][$key] !== $edit['machining']['after'][$key])
                                <div>{{ $label }} · {{ format_project_date($edit['machining']['after'][$key]) }}</div>
                            @endif
                        @endforeach
                    @endif
                    @foreach(['basis_label' => 'Based on', 'reason' => 'Reason', 'description' => 'Description', 'scrapped_on' => 'Scrap date'] as $key => $label)
                        @if($edit['before'][$key] !== $edit['after'][$key] || ($key === 'basis_label' && $edit['before']['process_id'] !== $edit['after']['process_id']))
                            <div>{{ $label }} ·
                                @foreach(['before', 'after'] as $side)
                                    @if($loop->last) → @endif
                                    {{ $key === 'scrapped_on' ? format_project_date($edit[$side][$key]) : ($edit[$side][$key] ?? '—') }}
                                    @if($key === 'basis_label' && $edit[$side]['process_id']) (#{{ $edit[$side]['process_id'] }}) @endif
                                @endforeach
                            </div>
                        @endif
                    @endforeach
                </div>
            @endforeach
            @php $initial = $history[0]['before'] ?? $record; @endphp
            <div class="border-start ps-2 my-2">
                <strong>Created by {{ $creator ?? '—' }}</strong> · {{ \Illuminate\Support\Carbon::parse($scrap->created_at)->format('d/M/Y H:i') }}
                <div>{{ format_project_date($initial['scrapped_on']) }} · {{ $initial['basis_label'] }} · {{ $initial['reason'] }}</div>
                <div>{{ $initial['description'] }}</div>
            </div>
        </details>
    @endif
    @if($undo)
        @include('admin.tdr-processes.partials.undo-scrap')
    @endif
    @include('admin.tdr-processes.partials.scrap-steps')
</div>
