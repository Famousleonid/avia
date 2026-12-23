<div class="row g-0 fs-7 spec-process-data-row spec-process-name-row">
    <div class="col-2 border-l-b ps-1 spec-process-name-cell">
        <div class="spec-process-name-inner"><strong>EC</strong></div>
    </div>
    <div class="col-10">
        <div class="row g-0">
            @foreach($columnSlots as $slotData)
                @php
                    $tdrId = $slotData['item']?->component->id;
                    $processId = $name->standaloneEcCells[$tdrId.':'.$slotData['slot']] ?? null;
                @endphp
                <div class="col {{ $loop->last ? 'border-l-b-r' : 'border-l-b' }} text-center spec-process-row-cell"
                     data-sp-process-id="{{ $name->id }}" data-sp-slot="{{ $slotData['slot'] }}" data-sp-number-lines=""
                     @if($processId) data-sp-ec-process-id="{{ $processId }}" @endif>
                    <div class="border-r spec-process-row-inner"></div>
                    @if($processId)
                        <div class="spec-process-ro-value">EC</div>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
</div>
