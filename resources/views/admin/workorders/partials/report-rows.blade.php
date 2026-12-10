@foreach($showSelectedRow ? collect([$selected])->concat($workorders) : $workorders as $wo)
    <tr data-wo="{{ $wo->id }}" @class(['wo-report-selected' => $selected?->id === $wo->id])>
        <td><a href="{{ route('mains.show', $wo) }}">W{{ $wo->number }}</a></td>
        <td>{{ $wo->customer?->name ?: '—' }}</td>
        <td>{{ $wo->unit?->part_number ?: '—' }}</td>
        <td>{{ $wo->serial_number ?: '—' }}</td>
        <td><div class="wo-reports-actions">
            @if($kind === 'estimate' && auth()->user()?->can('workorders.estimate', $wo))
                <a class="btn btn-sm btn-outline-info" href="{{ route('tdrs.work-estimate.edit', $wo) }}">Estimate</a>
            @endif
            @if($kind === 'disposition' && auth()->user()?->can('workorders.view', $wo))
                @if($wo->disposition_revision)
                    <span class="text-success">Report saved</span>
                @else
                    <span class="text-muted">No report</span>
                @endif
                <a class="btn btn-sm btn-outline-info" href="{{ route('disposition-report.show', $wo) }}">{{ $wo->disposition_revision ? 'Open report' : 'Create report' }}</a>
                @unless($selected)
                    <a class="btn btn-sm btn-outline-secondary" aria-label="Select W{{ $wo->number }}"
                       href="{{ route($listRoute, ['workorder' => $wo->id]) }}">Select WO</a>
                @endunless
            @endif
        </div></td>
    </tr>
@endforeach
