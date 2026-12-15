<table class="table table-sm table-bordered align-middle small mb-0">
    <thead class="table-active">
        <tr><th scope="col">WO / Sec</th><th scope="col">Field</th><th scope="col">Form #120</th><th scope="col">Excel</th><th scope="col">Decision</th></tr>
    </thead>
    <tbody>
        @forelse($rows as $row)
            @php($label = 'W '.$row['wo'].' · Sec '.($row['sec'] ?: '—').' · '.$row['field'])
            <tr data-ec-row="{{ $row['status'] }}" data-ec-label="{{ $label }}">
                <td>
                    <span class="text-nowrap">{{ $row['wo'] ? 'W '.$row['wo'] : 'WO unspecified' }}</span>
                    <div class="text-body-secondary">Sec {{ $row['sec'] ?: '—' }} · {{ $row['part'] ?: 'Part unspecified' }}</div>
                </td>
                <td>
                    {{ $row['field'] }}
                    <div><span class="badge {{ $row['status'] === 'Review match' ? 'text-bg-warning' : 'text-bg-secondary' }}">{{ $row['status'] }}</span></div>
                </td>
                <td>
                    {{ $row['current'] ?? '—' }}
                    @if($row['entry'])
                        <div><a href="{{ route('ec.register.edit', $row['entry']) }}">Open Form</a></div>
                    @endif
                </td>
                <td>{{ $row['incoming'] ?? '—' }} <div class="text-body-secondary">Row {{ $row['line'] }}</div></td>
                <td>
                    @if($row['status'] === 'Review match')
                        Confirm the record before choosing a value
                    @else
                        <label class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" data-ec-action
                                   value="{{ $row['status'] === 'New row' ? 'Add record' : 'Use Excel value' }}">
                            {{ $row['status'] === 'New row' ? 'Add record' : 'Use Excel value' }}
                            <span class="visually-hidden">for {{ $label }}</span>
                        </label>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="5" class="text-body-secondary p-3">No differences found in the workbook rows.</td></tr>
        @endforelse
    </tbody>
</table>
