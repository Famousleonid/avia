@php
    $woNumber = $card ? ($card->workorder?->number ?? preg_replace('/^WO?\s*/i', '', trim((string) $card->workorder_number))) : $part->workorder->number;
    $context = $woNumber ? 'WO '.$woNumber : '';
    if ($card) $context .= ($context ? ' · ' : '').'Sec '.($card->form_line ?: '—');
@endphp
<div class="ec-route-summary" data-route-context="{{ $context }}">
    @if($problem)
        <div class="ec-route-identity">
            <strong>{{ $card->description ?: 'Concession' }}</strong>
            @if(filled($card->affected_part_number))<span>P/N {{ $card->affected_part_number }}</span>@endif
            @if(filled($card->affected_serial_number))<span>S/N {{ $card->affected_serial_number }}</span>@endif
        </div>
        <div class="ec-route-notice" role="status">
            <strong>{{ $problem }}</strong>
            <div>Process history is unavailable until the work order and part link are verified.</div>
        </div>
    @else
    <div class="ec-route-identity">
        <strong>{{ $part->component?->name ?: 'Part' }}</strong>
        <span>P/N {{ $part->component?->part_number ?: '—' }}</span>
        <span>S/N {{ $part->serial_number ?: '—' }}</span>
    </div>
    @if($part->isScrapped())
        <div class="ec-route-stop">
            <strong>Scrapped</strong>
            @if($scrap)
                · {{ $scrap->replacement_id ? 'Scrap & Order New' : 'Scrap only' }} · {{ format_project_date($scrap->scrapped_on) }}
                · {{ $scrap->reason }}
                @if(!$card && filled($scrap->basis_label))
                    <div>Based on <strong>{{ \App\Services\TdrScrapDetails::viaEc($scrap) ? 'Concession' : $scrap->basis_label }}</strong></div>
                @endif
                @if($scrap->description)<div>{{ $scrap->description }}</div>@endif
                @if(filled($replacementNumber ?? null))<div>Replacement P/N <strong>{{ $replacementNumber }}</strong></div>@endif
                @include('admin.tdr-processes.partials.ec-parts-list', ['wo' => $part->workorder, 'readOnly' => true])
            @endif
        </div>
    @elseif($hold)
        <div class="ec-route-stop"><strong>{{ $hold['label'] }}</strong> · {{ $hold['reason'] }} · {{ $hold['reference'] }}</div>
    @endif
    @foreach($open as $current)
        <div class="ec-route-open">
            <strong>{{ $current['name'] }}</strong>
            @if($current['status'] === 'Sent')
                · Sent {{ format_project_date($current['start']) }}
                @if($current['vendor']) to {{ $current['vendor'] }} @endif
                @if($current['ro']) · RO {{ $current['ro'] }} @endif
                · No return recorded
            @else
                · Started @if($current['start']){{ format_project_date($current['start']) }}@endif · No finish recorded
            @endif
        </div>
    @endforeach
    @endif
</div>
@unless($problem)
@if(empty($rows))
    <div class="ec-route-notice" role="status">No repair processes recorded for this part.</div>
@else
<div class="ec-route-scroll" tabindex="0">
    <table aria-label="Part process history">
        <thead>
            <tr>
                <th scope="col">Process / Repair</th>
                <th scope="col">RO / Vendor</th>
                <th scope="col">Sent / Started</th>
                <th scope="col">Returned / Finished</th>
                <th scope="col">Status</th>
            </tr>
        </thead>
        <tbody>
            @foreach($rows as $row)
                @php
                    $state = $row['status'];
                    $tone = match ($state) {
                        'Returned', 'Completed', 'Approved' => 'success',
                        'Partially completed', 'Interrupted', 'Check dates / RO', 'No sent date' => 'warning',
                        'Sent', 'In progress', 'Submitted' => 'primary',
                        'Declined by customer', 'Denied by OEM', 'Rejected' => 'danger',
                        default => 'secondary',
                    };
                    $member = $row['type'] === 'member';
                @endphp
                <tr class="ec-route-{{ $row['type'] }}" @if($row['current'] ?? false) data-current-ec @endif
                    @if($member && $row['trigger']) data-traveler-basis @endif
                    @if($member) data-traveler-member="{{ $row['traveler'] }}" hidden @endif>
                    <td>
                        @if(isset($row['ordinal']) || filled($row['approval'] ?? null))
                            <div class="ec-route-ordinal">
                                Concession{{ isset($row['ordinal']) ? ' #'.$row['ordinal'] : '' }}{{ $row['current'] && isset($row['ordinal']) ? ' · Selected' : '' }}
                                @if(filled($row['approval'])) · <strong>{{ $row['approval'] }}</strong>@endif
                            </div>
                        @endif
                        @if($row['type'] === 'traveler')
                            <button type="button" class="ec-route-toggle" aria-expanded="false" data-traveler-toggle="{{ $row['traveler'] }}">
                                {{ $row['name'] }} <span class="ec-route-count">{{ $row['count'] }}</span>
                                @if($row['scrapOperation'])
                                    <span class="ec-route-state" data-tone="danger">Scrap basis · {{ $row['scrapOperation'] }}</span>
                                @endif
                            </button>
                        @elseif($row['specs'] || filled($row['work'] ?? null))
                            <details>
                                <summary>{{ $row['name'] }}</summary>
                                @foreach($row['specs'] as $line)
                                    <div class="ec-route-spec">
                                        @if($line['performed'] !== null)
                                            <span class="ec-route-state" data-tone="{{ $line['performed'] ? 'success' : 'secondary' }}">{{ $line['performed'] ? 'Performed' : 'Cancelled' }}</span>
                                        @endif
                                        <span>{{ $line['text'] }}</span>
                                    </div>
                                @endforeach
                                @foreach($row['work'] ?? [] as $work)
                                    <div class="ec-route-spec">Step {{ $work->step_index }} · {{ $work->description }}
                                        {{ $work->date_start?->format('d/M/Y') ?? '—' }} → {{ $work->date_finish?->format('d/M/Y') ?? '—' }}
                                    </div>
                                @endforeach
                            </details>
                        @else
                            <span class="fw-semibold">{{ $row['name'] }}</span>
                        @endif
                        @if(!empty($row['issued']))<small>OEM issue date · {{ $row['issued'] }}</small>@endif
                        @if($row['trigger'] ?? false)<span class="ec-route-state" data-tone="danger">Scrap basis</span>@endif
                    </td>
                    @if($member && !$state)
                        <td colspan="3"></td>
                    @else
                        <td data-label="RO / Vendor">{{ $row['ro'] ?: '—' }} @if($row['vendor'])<small>{{ $row['vendor'] }}</small>@endif</td>
                        <td data-label="Sent / Started">{{ $row['start']?->format('d/M/Y') ?? '—' }}</td>
                        <td data-label="Returned / Finished">{{ $row['finish']?->format('d/M/Y') ?? '—' }}</td>
                    @endif
                    <td>
                        @if($state)<span class="ec-route-state" data-tone="{{ $tone }}">{{ $state }}</span>@endif
                        @if(isset($row['performed']))
                            <span class="ec-route-state" data-tone="{{ $row['performed'] ? 'success' : 'secondary' }}">{{ $row['performed'] ? 'Performed' : 'Not performed' }}</span>
                        @elseif($row['showPerformance'] ?? false)
                            <span class="ec-route-state" data-tone="secondary">Performance not recorded</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endif
@endunless
