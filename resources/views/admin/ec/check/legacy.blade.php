@if($errors->any())
    <div class="alert alert-danger py-2" role="alert">{{ $errors->first() }}</div>
@endif
@if(session('ec_legacy_saved'))
    <div class="alert alert-success py-2" role="status">{{ session('ec_legacy_saved') }}</div>
@endif
<div class="d-flex flex-wrap gap-2 align-items-center mb-2">
    <strong>Legacy decisions ({{ $decisions->count() }})</strong>
    <label class="ms-sm-auto small" for="ec-legacy-filter">Find a record</label>
    <input type="search" id="ec-legacy-filter" class="form-control form-control-sm w-auto" placeholder="WO, Sec, P/N or S/N">
</div>
<div class="ec-check-results border rounded" role="region" aria-label="Legacy decisions" tabindex="0" data-legacy-results>
    @foreach($decisions as $row)
        @php
            $entry = $row['entry'];
            $rev = $row['revision'];
            $wo = $row['wo'];
            $woName = $wo ? 'WO '.$wo->number : ($entry->workorder_number ?: 'WO unknown');
            $ref = 'Sec '.$entry->form_line.' · '.($rev ? 'Rev. '.$rev->number : 'Original');
            $last = $row['last'];
            $techName = $wo?->user?->name;
        @endphp
        <article class="border-bottom px-3 py-2 small" data-legacy-row data-reference="{{ $woName }} · {{ $ref }} · {{ $row['pn'] }} · {{ $row['sn'] }}">
            <div class="row gy-2 align-items-start">
                <div class="col-12 col-lg-3 text-break">
                    <strong>{{ $woName }}</strong> · <a href="{{ route('ec.register.edit', ['entry' => $entry, 'revision' => $rev?->id]) }}">{{ $ref }}</a>
                    <div>{{ $entry->description }}</div>
                    <div>P/N {{ $row['pn'] ?: '—' }} · S/N {{ $row['sn'] ?: '—' }}</div>
                </div>
                <div class="col-12 col-lg-3">
                    <div class="mb-1">Previous decision · <strong>{{ $row['original'] }}</strong></div>
                    <span @class(['badge', 'text-bg-warning' => $row['priority'] < 2, 'text-bg-secondary' => $row['priority'] >= 2])>{{ $row['status'] }}</span>
                    <div class="mt-1">{{ $row['message'] }}</div>
                </div>
                <div class="col-12 col-lg-4">
                    @if($row['orders'])
                        <strong>Replacement options</strong>
                        @foreach($row['orders'] as $option)
                            <div>{{ $option['label'] }}</div>
                            @if($reuse = $option['reuse'])
                                <div class="text-warning-emphasis fw-semibold">{{ $reuse['archived'] ? 'Archived order' : 'Existing order' }} #{{ $reuse['id'] }} · {{ $reuse['available'] }} available. Verify before reuse.</div>
                            @elseif($option['existing'])
                                <div>Existing order · check available quantity.</div>
                            @endif
                        @endforeach
                        @unless(collect($row['orders'])->contains('existing', true))
                            <div class="text-body-secondary">No matching assembly order found.</div>
                        @endunless
                    @elseif($row['priority'] === 0)
                        Check the existing Parts List before ordering.
                    @elseif($row['priority'] === 1 && !$row['scrapId'])
                        Verify the link in <a href="{{ route('ec.check.index') }}">Compare with TDR</a> and check the original documents.
                    @else
                        Review the history in Form 120.
                    @endif
                </div>
                <div class="col-12 col-lg-2 text-lg-end">
                    @if($row['options'])
                        <button type="button" class="btn btn-sm btn-outline-primary" data-legacy-open>Review</button>
                    @endif
                    <a class="btn btn-sm btn-link" href="{{ route('ec.register.edit', ['entry' => $entry, 'revision' => $rev?->id]) }}">Form 120</a>
                </div>
            </div>
            @if($last)
                <div class="text-break text-body-secondary mt-1">Last review · {{ $last->details['label'] }} · {{ $last->actor }} · {{ $last->created_at->format('d/M/Y H:i') }} · {{ $last->details['reference'] }}</div>
            @endif
            @if($row['options'])
                <dialog class="bg-body text-body rounded border p-3 shadow" style="inset:0;margin:auto;width:min(490px,94vw);max-height:90dvh;overflow:auto" aria-label="Review {{ $ref }}">
                    <form method="post" action="{{ route('ec.check.legacy', $entry) }}" class="d-grid gap-2">
                        @csrf
                        <input type="hidden" name="token" value="{{ $row['token'] }}">
                        <input type="hidden" name="revision_id" value="{{ $rev?->id }}">
                        <strong class="fs-6">{{ $woName }} · {{ $ref }}</strong>
                        <div class="text-break">{{ $entry->description }} · P/N {{ $row['pn'] ?: '—' }} · S/N {{ $row['sn'] ?: '—' }}</div>
                        <div>Saved decision · <strong>{{ $row['decision'] }}</strong><br>{{ $row['message'] }}</div>
                        <label>Review outcome
                            <select class="form-select form-select-sm mt-1" name="result" required>
                                <option value="">Select outcome</option>
                                @foreach($row['options'] as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Document reference or review note
                            <textarea name="reference" class="form-control form-control-sm mt-1" maxlength="500" rows="2" required></textarea>
                        </label>
                        <div class="border-start border-3 ps-2" aria-live="polite">
                            <div data-impact="oem" hidden>SCRAP REQUIRED · This locks the OEM decision and stops repairs. Undo Scrap will not release the part.</div>
                            <div data-impact="customer" hidden>REPAIR ON HOLD · Stop work pending disposition in Form 120.</div>
                            <div data-impact="notify" hidden>{{ $techName ? 'Notify '.$techName.' in AVIA.' : 'No technician assigned. No notification will be sent.' }}</div>
                            <div data-impact="note" hidden>Activity entry only. No change to the decision, repair route or notifications.</div>
                            <div>This review does not scrap the part or order a replacement.</div>
                        </div>
                        <label><input type="checkbox" name="confirmed" value="1" required> I checked the record and confirm this outcome.</label>
                        <div class="d-flex justify-content-end gap-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-legacy-cancel>Cancel</button>
                            <button type="submit" class="btn btn-sm btn-primary" disabled>Save review</button>
                        </div>
                    </form>
                </dialog>
            @endif
        </article>
    @endforeach
    <div class="p-3 small" data-legacy-empty @if($decisions->isNotEmpty()) hidden @endif>No matching legacy decisions.</div>
</div>
