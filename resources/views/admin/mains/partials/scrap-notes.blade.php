<section class="wo-scrap-notes mb-1" aria-label="Scrapped parts">
    @foreach($scrapNotes as $notice)
        <article class="border-start border-3 border-danger ps-2 py-1" data-scrap-note="{{ $notice->tdr_id }}">
            <div class="d-flex flex-wrap align-items-center gap-1">
                <span class="badge text-bg-danger">SCRAP</span>
                <strong>{{ $notice->name }} · P/N {{ $notice->part_number ?: '—' }}</strong>
                <span>· S/N {{ $notice->serial_number ?: '—' }} · Qty {{ max(1, (int) $notice->qty) }}</span>
            </div>
            <div>
                <strong>{{ $notice->replaced_by_tdr_id ? 'Scrap & Order New' : 'Scrap only' }}</strong>
                · {{ format_project_date($notice->scrapped_on) }}
                @if($notice->author) · {{ $notice->author }} @endif
            </div>
            @php
                $viaEc = \App\Services\TdrScrapDetails::viaEc($notice);
                $basis = $viaEc ? 'Concession'.(filled($notice->repair ?? null) ? ' — '.$notice->repair : '')
                    : ($notice->basis_label ?: ($notice->operation ?: '—'));
            @endphp
            <dl class="wo-scrap-details mb-0 mt-1">
                <dt>Based on</dt><dd>{{ $basis }}</dd>
                <dt>Reason</dt>
                <dd>
                    {{ $notice->reason }}
                    @if($notice->decision_source === 'customer' && !str_contains(strtolower($notice->reason), 'customer')) · Declined by customer
                    @elseif($notice->decision_source === 'oem' && !str_contains(strtolower($notice->reason), 'oem')) · Denied by OEM
                    @endif
                </dd>
                <dt>Reference</dt>
                <dd class="d-flex flex-wrap align-items-baseline gap-2">
                    @if($viaEc && auth()->user()->can('ec.access'))
                        @if(!isset($notice->ec_reference))
                            EC reference unavailable
                        @else
                            <a href="{{ route('ec.register.edit', ['entry' => $notice->ec_register_entry_id, 'revision' => $notice->ec_register_revision_id]) }}"
                               target="_blank" rel="noopener">{{ $notice->ec_reference }} <span aria-hidden="true">↗</span></a>
                        @endif
                        <span class="text-muted" aria-hidden="true">·</span>
                    @endif
                    <button type="button" class="btn btn-link p-0 border-0" aria-haspopup="dialog"
                            data-part-processes="{{ route('mains.scrap-processes', [$current_workorder, $notice->id]) }}">Part Processes</button>
                </dd>
            </dl>
            @if(filled($notice->description))
                <div class="wo-scrap-description"><strong>Description</strong> {{ $notice->description }}</div>
            @endif
            @include('admin.tdr-processes.partials.ec-parts-list', ['scrap' => $notice, 'wo' => $current_workorder])
        </article>
    @endforeach
</section>
