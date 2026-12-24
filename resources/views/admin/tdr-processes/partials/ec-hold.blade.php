@php $manual = $current_tdr->component?->manual ?? $current_tdr->workorder?->unit?->manuals; @endphp
<div class="processes-modal-body scrap-history-body" data-tdr-id="{{ $current_tdr->id }}"
     data-manual-number="{{ $manual?->number }}" data-manual-lib="{{ $manual?->lib }}" data-component-ipl="{{ $current_tdr->component?->ipl_num }}"
     data-wo-number="{{ $current_tdr->workorder?->number }}" data-component-name="{{ $current_tdr->component?->name }}"
     data-component-pn="{{ $current_tdr->component?->part_number }}" data-serial-number="{{ $current_tdr->serial_number }}">
    <strong class="badge text-bg-danger" data-ec-hold>{{ $hold['label'] }}</strong>
    @include('admin.tdr-processes.partials.ec-hold-message')
    <div class="table-responsive mt-2">
        <table class="table table-sm table-bordered">
            <thead><tr><th>Process</th><th>RO</th><th>Started / Sent</th><th>Finished / Returned</th></tr></thead>
            <tbody>
            @foreach($steps as $step)
                <tr><td>{{ \App\Services\TdrScrapDetails::processLabel($step, $current_tdr) }}</td>
                    <td>{{ $step->repair_order }}</td><td>{{ format_project_date($step->date_start) }}</td>
                    <td>{{ format_project_date($step->date_finish) }}</td></tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
