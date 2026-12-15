@php
    $stdFormsEnabled = $current_wo->usesStdProcesses();
    $canPreviewStd = $current_wo->canApplyStdReview(auth()->user());
    $paperCountBadgeStyle = 'position: absolute; top: -5px; left: 2px; min-width: 20px; height: 20px; display: flex; align-items: center; justify-content: center; font-size: .7rem; padding: 0 5px;';
@endphp
<div class="tdr-show-paper-std ms-2 {{ !$stdFormsEnabled && !$canPreviewStd ? 'is-unavailable' : '' }}" id="tdr-std-paper-group"
     @if(!$stdFormsEnabled && !$canPreviewStd) title="STD Processes are disabled for this work order" @endif>
    @if($canPreviewStd)
        <x-paper-button text="STD Preview" aria-label="Preview STD Review" aria-haspopup="dialog" width="52"
                        href="{{ route('workorders.std-workflow.preview', $current_wo) }}"
                        data-std-workflow-preview color="outline-primary"/>
    @else
        @foreach(['ndt' => 'NDT', 'cad' => 'CAD', 'stress' => 'Stress', 'paint' => 'Paint'] as $type => $label)
            <span class="tdr-std-paper-{{ $type }}-wrap d-inline-block position-relative">
                <x-paper-button text="{{ $label }} STD"
                                :href="$stdFormsEnabled ? route('tdrs.'.$type.'Std', ['workorder_id' => $current_wo->id]) : null"
                                :disabled="!$stdFormsEnabled" type="button" target="_blank" color="outline-success"
                                :custom-colors="['fold' => '#2fbf78', 'stroke' => '#2fbf78', 'text' => '#146c43', 'paper' => '#d5d5d5']"/>
                @if(($stdFormCounts[$type] ?? 0) > 0)
                    <span class="badge bg-success rounded-pill" style="{{ $paperCountBadgeStyle }}">{{ $stdFormCounts[$type] }}</span>
                @endif
            </span>
        @endforeach
    @endif
</div>
