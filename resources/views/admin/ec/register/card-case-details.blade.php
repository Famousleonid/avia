@php
    $partFields = [
        'assembly' => ['End Assy P/N', 'assembly_part_number'],
        'affected' => ['Affected P/N', 'affected_part_number'],
        'serial' => ['Serial No.', 'affected_serial_number'],
        'applicability' => ['Applicability', 'applicability'],
        'variant' => ['Applicability variant', 'applicability_variant'],
    ];
    $serialNumber = \App\Models\EcRegisterEntry::knownSerial($entry->affected_serial_number)
        ?? \App\Models\EcRegisterEntry::knownSerial($entry->tdrProcess?->tdr?->serial_number);
@endphp
@if($original)
    <div class="ec-card-case-fields">
        <label class="ec-case-wo">Work Order
            <input name="workorder_number" form="ec-editor-form" class="form-control" list="ec-workorders" data-wo-search
                   maxlength="100" value="{{ $workorderNumber }}" autocomplete="off">
            <datalist id="ec-workorders"></datalist>
        </label>
        <label class="ec-case-type">Type
            <select class="form-select" name="type" form="ec-editor-form" required>
                @foreach(['CONC', 'RDA'] as $type)
                    <option @selected(old('type', $entry->type) === $type)>{{ $type }}</option>
                @endforeach
            </select>
        </label>
        <label class="ec-case-description">Repair / Part Description
            <input name="description" form="ec-editor-form" class="form-control" maxlength="500" required value="{{ old('description', $entry->description) }}">
        </label>
        @foreach($partFields as $area => [$label, $column])
            <label class="ec-case-{{ $area }}">{{ $label }}
                @if($area === 'serial' && ($entry->tdr_process_id || $entry->orderNewEvent))
                    <input class="form-control" readonly value="{{ $serialNumber ?? '—' }}">
                @else
                    <input name="{{ $column }}" form="ec-editor-form" class="form-control" maxlength="{{ $area === 'serial' ? 255 : 150 }}"
                           value="{{ old($column, $entry->$column) }}">
                @endif
            </label>
        @endforeach
    </div>
@else
    <dl class="ec-card-case-fields mb-0">
        <div class="ec-case-wo"><dt>Work Order</dt><dd>{{ $workorderNumber ?: '—' }}</dd></div>
        <div class="ec-case-type"><dt>Type</dt><dd>{{ $entry->type }}</dd></div>
        <div class="ec-case-description"><dt>Repair / Part Description</dt><dd>{{ $entry->description }}</dd></div>
        @foreach($partFields as $area => [$label, $column])
            <div class="ec-case-{{ $area }}">
                <dt>{{ $label }}</dt>
            <dd>{{ $area === 'serial' ? ($serialNumber ?? '—') : ($entry->$column ?: '—') }}</dd>
            </div>
        @endforeach
    </dl>
@endif
@php
    $closure = $entry->orderNewEvent;
    $repairLines = $closure ? ($closure->details['repair_lines'] ?? []) : ($entry->tdrProcess?->ecRepairLines() ?? []);
    $repair = $entry->tdrProcess?->ecSourceSpecification;
    $repairName = $closure
        ? ($closure->details['repair'] ?? $closure->details['description'] ?? null)
        : ($repair?->process ?? $entry->tdrProcess?->description);
    $repairDescription = $closure
        ? ($closure->details['repair_description'] ?? null)
        : ($repair ? $entry->tdrProcess->ecSourceMachining?->descriptionForSpecification($repair->id) : null);
    $relatedProcess = collect([$repairName, $repairDescription])->filter(fn ($value) => filled($value))->implode(' · ');
    $totalCents = $entry->totalEcFeeCents();
    $otherFeeCount = $entry->revisions->whereNotNull('ec_fee')->count() + (int) ($entry->ec_fee !== null) - (int) ($currentFee !== null);
@endphp
<div class="ec-card-case-fields ec-case-summary">
    <div class="ec-case-repair">
        <span id="ec-related-label">Related Repair / Process</span>
        <div class="form-control" aria-labelledby="ec-related-label">
            @forelse($repairLines as $line)
                <div>{{ $line }}</div>
            @empty
                {{ $relatedProcess ?: '—' }}
            @endforelse
        </div>
    </div>
    <div class="ec-case-total">
        <label for="ec-total-fee">Total EC Fee (USD)</label>
        <output id="ec-total-fee" class="form-control"
                data-other-cents="{{ $otherFeeCount ? $totalCents - (int) str_replace('.', '', $currentFee ?? '0') : '' }}">{{ $totalCents === null ? '—' : '$'.number_format($totalCents / 100, 2, '.', ',') }}</output>
    </div>
</div>
@if($closure)
    <p class="small mt-2 mb-0">
        <strong>Repair closed · Order New</strong> · {{ format_project_date($closure->created_at) }}
    </p>
@endif
