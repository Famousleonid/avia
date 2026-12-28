<table class="table table-sm table-bordered align-top small mb-0 ec-check-tdr">
    <colgroup>
        <col class="ec-check-tdr-part">
        <col class="ec-check-tdr-status">
        <col class="ec-check-tdr-explanation">
        <col class="ec-check-tdr-decision">
    </colgroup>
    <thead class="table-active">
        <tr><th scope="col">WO / Part</th><th scope="col">Form #120</th><th scope="col">What to check</th><th scope="col">Decision</th></tr>
    </thead>
    <tbody>
        @forelse($rows as $row)
            @php
                $archive = $row['archive'];
                $snapshot = $archive?->latestDeletion?->details['process_snapshot'] ?? null;
                $canRestoreProcess = auth()->user()?->roleIs(['Admin', 'Manager']) ?? false;
                $exact = $row['exact_match'];
                $serial = $row['serial_number'];
                $label = ($row['number'] ?: 'WO unspecified').' · '.($row['part_number'] ?: 'Part unspecified')
                    .($serial !== null ? ' · S/N '.$serial : '')
                    .' · '.($archive ? 'Sec '.($archive->form_line ?? '—') : $row['process']);
                $rowKey = $archive ? 'record-'.$archive->id : 'process-'.$row['candidate_id'];
                $guidanceId = 'ec-check-guidance-'.$rowKey;
                $decisionName = 'ec-check-decision-'.$rowKey;
                $decisions = ['' => 'Skip'];
                if ($archive) {
                    if (!$snapshot || $canRestoreProcess) {
                        $decisions['restore'] = $snapshot ? 'Restore EC and TDR process' : 'Restore record';
                    }
                } else {
                    if ($row['linkable']->isNotEmpty()) {
                        $decisions['link'] = $exact ? 'Link existing · Sec '.($exact->form_line ?? '—') : 'Link existing';
                    }
                    if ($row['can_create']) {
                        if ($row['status'] === 'Missing') {
                            $decisions['create'] = 'Create Draft';
                        } else {
                            $decisions['create_another'] = 'Create another Draft';
                        }
                    }
                }
                $reason = $row['review_reason'] ?? null;
                $explanation = match ($row['status']) {
                    'Linked' => 'The listed EC card is linked to this TDR operation.',
                    'Missing' => 'No active concession card was found for this work order.',
                    'Previously removed' => !$snapshot ? 'This EC card was removed from Form #120 and can be restored.'
                        : ($canRestoreProcess ? 'Restore the Form #120 card together with its EC process.'
                            : 'To restore this EC, contact a manager or administrator.'),
                    'Review link' => match ($reason) {
                        'multiple_links' => 'More than one EC card is linked to this TDR operation.',
                        'linkable' => $exact ? 'One card matches this WO, P/N and S/N.'
                            : 'Check the S/N and concession documents to confirm which card belongs to this operation.',
                        'assigned_elsewhere' => 'The existing EC for this part is linked to a different TDR operation.',
                        'serial_mismatch' => 'The cards with this P/N have a different S/N.',
                        default => 'This work order has an EC card. No active card matches this affected part number.',
                    },
                };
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
                        <div>S/N {{ $serial ?? '—' }}</div>
                        @unless($archive)
                            <div>({{ $row['process'] }})</div>
                        @endunless
                    </div>
                </td>
                <td>
                    <span class="badge rounded-pill {{ match($row['status']) {
                        'Linked' => 'bg-success-subtle text-success-emphasis',
                        'Previously removed' => 'bg-secondary-subtle text-secondary-emphasis',
                        'Review link' => 'bg-info-subtle text-info-emphasis',
                        'Missing' => 'bg-warning-subtle text-warning-emphasis',
                    } }}">{{ $row['status'] }}</span>
                    @foreach($row['records'] as $entry)
                        <div class="mt-1">
                            @if($entry->trashed())
                                Sec {{ $entry->form_line ?? '—' }} · {{ ucfirst($entry->status) }}
                            @else
                                <a href="{{ route('ec.register.edit', $entry) }}">Sec {{ $entry->form_line ?? '—' }}</a>
                                · {{ ucfirst($entry->status) }}
                            @endif
                            · S/N {{ \App\Models\EcRegisterEntry::knownSerial($entry->affected_serial_number) ?? '—' }}
                        </div>
                    @endforeach
                </td>
                <td class="ec-check-guidance" id="{{ $guidanceId }}">
                    <div>{{ $explanation }}</div>
                    @if($archive)
                        <details class="mt-1">
                            <summary class="text-body-secondary">Removed record details</summary>
                            <div>{{ $archive->type }} · {{ ucfirst($archive->status) }}</div>
                            @if(!empty($snapshot['repair']))<div>Machining repair · {{ $snapshot['repair'] }}</div>@endif
                            <div>Sent Date · {{ format_project_date($archive->sent_on) ?? '—' }}</div>
                            <div>Approval No. · {{ $archive->approval_number ?: '—' }}</div>
                            <div>Issue Date · {{ format_project_date($archive->issue_date) ?? $archive->issue_date_text ?? '—' }}</div>
                            <div>Removed · {{ format_project_date($archive->deleted_at) }} {{ $archive->latestDeletion?->actor }}</div>
                        </details>
                    @elseif($row['status'] === 'Missing')
                        <div class="mt-1 text-body-secondary">Choose <strong>Create Draft</strong> if the operation needs a concession.</div>
                    @elseif($reason === 'linkable')
                        <div class="mt-1 text-body-secondary">Choose <strong>Link existing</strong> if the card belongs to this operation.</div>
                    @elseif($reason === 'multiple_links')
                        <div class="mt-1 text-body-secondary">Open the listed cards to review their TDR links.</div>
                    @elseif($reason && $row['has_removed_match'])
                        <div class="mt-1 text-body-secondary">Check the matching card under <strong>Previously removed</strong>.</div>
                    @elseif($row['can_create'])
                        <div class="mt-1 text-body-secondary">Choose <strong>Create another Draft</strong> if this operation needs a separate concession.</div>
                    @endif
                </td>
                <td>
                    @if(count($decisions) > 1)
                        <fieldset class="ec-check-decision" aria-describedby="{{ $guidanceId }}">
                            <legend class="visually-hidden">Decision for {{ $label }}</legend>
                            @foreach($decisions as $action => $caption)
                                @php($inputId = $decisionName.'-'.($action ?: 'skip'))
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="{{ $decisionName }}" id="{{ $inputId }}"
                                           value="{{ $action }}" data-ec-action @checked($action === '')
                                           @if($action === 'link' && $exact)
                                               data-ec-entry="{{ $exact->id }}" data-ec-version="{{ $exact->version }}"
                                           @elseif($action === 'link')
                                               aria-controls="{{ $decisionName }}-target"
                                           @endif>
                                    <label class="form-check-label" for="{{ $inputId }}">{{ $caption }}</label>
                                </div>
                                @if($action === 'link' && !$exact)
                                    <select class="form-select form-select-sm" id="{{ $decisionName }}-target" data-ec-target
                                            aria-label="EC record for {{ $label }}" hidden disabled>
                                        <option value="">Choose a Sec</option>
                                        @foreach($row['linkable'] as $entry)
                                            <option value="{{ $entry->id }}" data-ec-version="{{ $entry->version }}">Sec {{ $entry->form_line ?? '—' }} · {{ ucfirst($entry->status) }} · S/N {{ \App\Models\EcRegisterEntry::knownSerial($entry->affected_serial_number) ?? '—' }}</option>
                                        @endforeach
                                    </select>
                                @endif
                            @endforeach
                        </fieldset>
                    @else
                        —
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="4" class="text-body-secondary p-3">No matching EC processes or removed cards.</td></tr>
        @endforelse
        @if($rows->isNotEmpty())
            <tr data-ec-empty @if($rows->contains(fn ($row) => $row['status'] !== 'Linked')) hidden @endif>
                <td colspan="4" class="text-body-secondary p-3">No records need review.</td>
            </tr>
        @endif
    </tbody>
</table>
