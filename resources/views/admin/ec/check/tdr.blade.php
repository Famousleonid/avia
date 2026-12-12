<table class="table table-sm table-bordered align-middle small mb-0">
    <thead class="table-active">
        <tr><th scope="col">WO / Part</th><th scope="col">Form #120</th><th scope="col">Decision</th></tr>
    </thead>
    <tbody>
        @forelse($rows as $row)
            @php
                $archive = $row['archive'];
                $label = ($row['number'] ?: 'WO unspecified').' · '.($row['part_number'] ?: 'Part unspecified')
                    .' · '.($archive ? 'Sec '.($archive->form_line ?? '—') : $row['process']);
            @endphp
            <tr data-ec-row="{{ $row['status'] }}" data-ec-label="{{ $label }}" @if($row['status'] === 'Linked') hidden @endif
                data-ec-process="{{ $row['candidate_id'] }}" @if($archive) data-ec-entry="{{ $archive->id }}" data-ec-version="{{ $archive->version }}" @endif>
                <td>
                    @if($row['wo'])
                        <a class="text-nowrap" href="{{ route('mains.show', $row['wo']) }}">{{ $row['number'] }}</a>
                    @else
                        {{ $row['number'] ?: 'WO unspecified' }}
                    @endif
                    <div class="text-body-secondary">
                        {{ $row['part_number'] }} {{ $row['description'] }}
                        @unless($archive)
                            <span class="text-nowrap">({{ $row['process'] }})</span>
                        @endunless
                    </div>
                </td>
                <td>
                    <span class="badge {{ match($row['status']) {
                        'Linked' => 'text-bg-success',
                        'Previously removed' => 'text-bg-secondary',
                        default => 'text-bg-warning',
                    } }}">{{ $row['status'] }}</span>
                    @foreach($row['records'] as $entry)
                        <div>
                            @if($entry->trashed())
                                Sec {{ $entry->form_line ?? '—' }} · Removed
                                <details>
                                    <summary>Removed record details</summary>
                                    <div>{{ $entry->type }} · {{ ucfirst($entry->status) }}</div>
                                    <div>Sent Date · {{ format_project_date($entry->sent_on) ?? '—' }}</div>
                                    <div>Approval No. · {{ $entry->approval_number ?: '—' }}</div>
                                    <div>Issue Date · {{ format_project_date($entry->issue_date) ?? $entry->issue_date_text ?? '—' }}</div>
                                    <div>Removed · {{ format_project_date($entry->deleted_at) }} {{ $entry->latestDeletion?->actor }}</div>
                                </details>
                            @else
                                <a href="{{ route('ec.register.edit', $entry) }}">Sec {{ $entry->form_line ?? '—' }}</a>
                                · {{ ucfirst($entry->status) }}
                            @endif
                        </div>
                    @endforeach
                </td>
                <td>
                    @if($archive)
                        <select class="form-select form-select-sm w-auto" data-ec-action aria-label="Decision for {{ $label }}">
                            <option value="">Skip</option>
                            <option value="restore">Restore record</option>
                        </select>
                    @elseif($row['can_create'] || $row['linkable']->isNotEmpty())
                        <select class="form-select form-select-sm w-auto" data-ec-action aria-label="Decision for {{ $label }}">
                            <option value="">Skip</option>
                            @if($row['can_create'])
                                @if($row['status'] === 'Missing')
                                    <option value="create">Create Draft</option>
                                @else
                                    <option value="create_another">Create another Draft</option>
                                @endif
                            @endif
                            @if($row['linkable']->isNotEmpty())
                                <option value="link">Link existing</option>
                            @endif
                        </select>
                        @if($row['linkable']->isNotEmpty())
                            <select class="form-select form-select-sm w-auto mt-1" data-ec-target aria-label="EC record for {{ $label }}" hidden>
                                <option value="">Choose a record</option>
                                @foreach($row['linkable'] as $entry)
                                    <option value="{{ $entry->id }}" data-ec-version="{{ $entry->version }}">Sec {{ $entry->form_line ?? '—' }} · {{ ucfirst($entry->status) }}</option>
                                @endforeach
                            </select>
                        @endif
                    @else
                        —
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="3" class="text-body-secondary p-3">No matching EC processes or removed cards.</td></tr>
        @endforelse
        @if($rows->isNotEmpty())
            <tr data-ec-empty @if($rows->contains(fn ($row) => $row['status'] !== 'Linked')) hidden @endif>
                <td colspan="3" class="text-body-secondary p-3">No records need review.</td>
            </tr>
        @endif
    </tbody>
</table>
