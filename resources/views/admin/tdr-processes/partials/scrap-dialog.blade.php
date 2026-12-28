@php
    $editing = isset($editRecord);
    $hasOrder = $editing && $current_tdr->replaced_by_tdr_id;
    $allowDecision = !$editing || ($undo && !$undo['ec']);
    $linkedOrder = $hasOrder && $allowDecision ? $undo['order'] : null;
    $release = $linkedOrder && in_array($scrap->replacement_origin, ['existing', 'restored'], true);
    $protected = $linkedOrder && !$release && $undo['protection'];
    $title = $editing ? 'Edit Scrap' : 'Scrap Part';
    $selected = $editRecord['basis'] ?? '';
    $steps = $tdrScopeProcesses->loadMissing(['processName', 'machiningWorkSteps'])
        ->reject(fn ($step) => $step->processName?->hasIdentity('EC'));
@endphp
<dialog data-scrap-dialog aria-label="{{ $title }}" class="bg-body text-body border rounded-3 shadow p-3" style="width:min(510px,95vw);max-height:92dvh;overflow:auto">
    <form action="{{ route($editing ? 'tdrs.edit-scrap' : 'tdrs.scrap', $current_tdr) }}" method="POST">
        @csrf
        @method('PATCH')
        <h5>{{ $title }}</h5>
        <div class="fw-semibold">{{ $comp->name ?? '' }} · {{ $comp->part_number ?? '' }}</div>
        <div class="small mb-2">S/N {{ $current_tdr->serial_number ?: '—' }} · Qty {{ max(1, (int) $current_tdr->qty) }}</div>
        @if($editing)
        <input type="hidden" name="scrap_id" value="{{ $scrap->id }}">
        <input type="hidden" name="version" value="{{ count($history) }}">
        @endif
        @if($allowDecision)
            @php $assemblies = $hasOrder ? [] : \App\Services\TdrScrap::assemblies($current_tdr); @endphp
            <fieldset class="border-top py-2">
                <legend class="float-none w-auto fs-6 mb-1">Decision</legend>
                <div class="d-flex flex-wrap gap-3">
                    <label><input type="radio" name="decision" value="scrap_only" required
                                  @checked($editing && !$hasOrder) @disabled($protected)> {{ __('Scrap only') }}</label>
                    <label><input type="radio" name="decision" value="order_new"
                                  @checked($hasOrder) @disabled(!$hasOrder && $comp?->np && !$assemblies)> {{ __('Scrap & Order New') }}</label>
                </div>
                @if($linkedOrder)
                    <div class="small mt-2">Replacement #{{ $linkedOrder->id }} · {{ $linkedOrder->orderComponent?->part_number }} · Qty {{ $current_tdr->qty }}</div>
                    @if($protected)
                        <div class="small text-warning-emphasis mt-1">{{ $undo['protection'] }}</div>
                    @else
                        <label class="small border border-warning rounded p-2 mt-2" data-scrap-order-confirm hidden>
                            <input type="checkbox" name="{{ $release ? 'release_order_id' : 'remove_order_id' }}"
                                   value="{{ $linkedOrder->id }}" disabled required>
                            {{ $release ? 'Unlink this replacement and keep the existing order in Parts List.' : 'Remove this unused replacement from Parts List.' }}
                        </label>
                    @endif
                @elseif($comp?->np && !$assemblies)
                    <div class="small text-body-secondary mt-2">No orderable ASSY is configured for this NP part.</div>
                @elseif($editing)
                    <div class="small text-body-secondary mt-2" data-scrap-order-note hidden>Saving will add or link the replacement in Parts List. No PO will be sent.</div>
                @endif
            </fieldset>
            @unless($hasOrder)
                @include('admin.tdr-processes.partials.scrap-assembly', ['assemblies' => $assemblies])
            @endunless
        @else
            <div class="border-top py-2 fw-semibold">{{ $hasOrder ? 'Scrap & Order New' : 'Scrap only' }}</div>
        @endif
        <div class="row g-2 mb-2">
            <label class="col-sm-7">Scrap based on
                @if($selected === 'ec')
                    <input class="form-control form-control-sm" value="Form 120" readonly>
                @else
                    <select name="basis" class="form-select form-select-sm" required>
                        <option value="">Select basis</option>
                        @foreach(\App\Services\TdrScrapDetails::BASES as $key => $label)
                            <option value="{{ $key }}" @selected($selected === $key)>{{ $label }}</option>
                        @endforeach
                        <option value="other" @selected($selected === 'other')>Other…</option>
                        @if($steps->isNotEmpty())
                            <optgroup label="Part processes">
                                @foreach($steps as $step)
                                    @php $available = \App\Services\TdrScrapDetails::eligible($step); @endphp
                                    <option value="process" data-step="{{ $step->id }}" @selected(($editRecord['process_id'] ?? null) == $step->id) @disabled(!$available)>
                                        #{{ $step->sort_order ?: $step->id }} · {{ \App\Services\TdrScrapDetails::processLabel($step, $current_tdr) }}
                                        @unless($available) (not started) @endunless
                                    </option>
                                @endforeach
                            </optgroup>
                        @endif
                    </select>
                    <input type="hidden" name="process_id" disabled>
                @endif
            </label>
            <div class="col-sm-5">Scrap date
                <div class="fw-semibold mt-1">{{ format_project_date($editRecord['scrapped_on'] ?? today()) }}</div>
            </div>
        </div>
        <label class="w-100 mb-2" data-other-basis hidden>Other basis
            <input class="form-control form-control-sm" name="basis_detail" maxlength="120" required disabled
                   value="{{ $selected === 'other' ? $editRecord['basis_label'] : '' }}">
        </label>
        @foreach($steps as $row)
            @php $operations = \App\Services\TdrScrapDetails::machiningSpecs($row); @endphp
            @continue(!$operations)
            @php
                $ecOperations = $tdrScopeProcesses->where('ec_source_machining_id', $row->id)->flatMap(fn ($ec) => $ec->ecRepairIds());
                $flags = $states['performed'][$row->id] ?? [];
            @endphp
            <details class="border rounded px-2 mb-2" data-performed-row="{{ $row->id }}">
                <summary class="py-1 fw-semibold">
                    <span class="float-end small mt-1" data-performed-count aria-live="polite">Performed</span>
                    Machining #{{ $row->sort_order ?: $row->id }}
                </summary>
                <div class="small text-body-secondary mb-1">Check only the operations completed before scrap.</div>
                @foreach($operations as $spec)
                    <label class="d-flex gap-2 align-items-start py-1">
                        <input type="hidden" name="performed[{{ $row->id }}][{{ $spec }}]" value="0">
                        <input type="checkbox" class="form-check-input flex-shrink-0" name="performed[{{ $row->id }}][{{ $spec }}]" value="1"
                               @checked($flags[$spec] ?? (bool) $row->date_finish)>
                        <span class="text-break">{{ $proces->firstWhere('id', $spec)?->process ?? $spec }}@if($ecOperations->contains($spec)) (EC)@endif</span>
                    </label>
                @endforeach
            </details>
        @endforeach
        @foreach(\App\Services\TdrScrapDetails::travelerGroups($steps) as $number => $group)
            @php $flags = $states['traveler_performed'][$number] ?? []; @endphp
            <details class="border rounded px-2 mb-2" data-traveler-group="{{ $number }}" @if($flags) data-recorded @endif>
                <summary class="py-1 fw-semibold">
                    <span class="float-end small mt-1" data-performed-count aria-live="polite">Performed</span>
                    Traveler #{{ $number }}
                </summary>
                <div class="small text-body-secondary mb-1">Check only the work performed. The return date applies to the entire Traveler.</div>
                @foreach($group as $operation)
                    <label class="d-flex gap-2 align-items-start py-1">
                        <input type="hidden" name="traveler_performed[{{ $number }}][{{ $operation->id }}]" value="0" disabled>
                        <input type="checkbox" class="form-check-input flex-shrink-0" data-operation="{{ $operation->id }}"
                               name="traveler_performed[{{ $number }}][{{ $operation->id }}]" value="1"
                               @checked($flags[$operation->id] ?? false)>
                        <span class="text-break">#{{ $operation->sort_order ?: $operation->id }} · {{ \App\Services\TdrScrapDetails::processLabel($operation, $current_tdr) }}</span>
                    </label>
                @endforeach
            </details>
        @endforeach
        @include('admin.tdr-processes.partials.scrap-reason', ['reasonValue' => $editRecord['reason'] ?? ''])
        <label class="w-100 mt-2">Description
            <textarea name="description" class="form-control form-control-sm" maxlength="1000" rows="3" placeholder="Describe the finding">{{ $editRecord['description'] ?? '' }}</textarea>
        </label>
        <p class="small text-body-secondary my-2">
            @if($editing)
                Changes are logged. The part stays scrapped. EC decisions and documents stay unchanged.
            @else
                This stops work on the entire part. Process history and documents are kept.
                @if($tdrScopeProcesses->contains(fn ($step) => $step->processName?->hasIdentity('EC')))
                    Unsent EC drafts will show “Cancelled — Part Scrapped”. Sent requests and decisions retain their status.
                @endif
            @endif
        </p>
        <div role="alert" class="text-danger small mb-2"></div>
        <div class="d-flex justify-content-end gap-2">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-scrap-cancel>{{ __('Cancel') }}</button>
            <button type="submit" class="btn btn-sm {{ $editing ? 'btn-primary' : 'btn-danger' }}">{{ $editing ? 'Save changes' : 'Confirm scrap' }}</button>
        </div>
    </form>
</dialog>
