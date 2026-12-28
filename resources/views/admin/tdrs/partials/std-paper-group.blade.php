@php
    $stdFormsEnabled = $current_wo->usesStdProcesses();
    $assemblyOverhaul = $current_wo->usesAssemblyOverhaulStd();
    $canPreviewStd = $current_wo->canApplyStdReview(auth()->user());
    $optionalRepairStd = $current_wo->isRepair();
    $paperCountBadgeStyle = 'position: absolute; top: -5px; left: 2px; min-width: 20px; height: 20px; display: flex; align-items: center; justify-content: center; font-size: .7rem; padding: 0 5px;';
@endphp
<div class="tdr-show-paper-std ms-2 {{ !$stdFormsEnabled && !$canPreviewStd ? 'is-unavailable' : '' }}" id="tdr-std-paper-group"
     @if($current_wo->usesStdReview()) data-std-papers-url="{{ route('tdrs.show.fragments', ['id' => $current_wo->id, 'std_workflow_papers' => 1]) }}" @endif
     @if(!$stdFormsEnabled && !$canPreviewStd) title="STD Processes are disabled for this work order" @endif>
    @if($canPreviewStd)
        <x-paper-button :text="$optionalRepairStd ? __('STD Optional') : __('STD Preview')" aria-label="Preview STD Review" aria-haspopup="dialog" width="52"
                        href="{{ route('workorders.std-workflow.preview', $current_wo) }}"
                        data-std-workflow-preview color="outline-primary"/>
    @else
        @foreach(['ndt' => 'NDT', 'cad' => 'CAD', 'stress' => 'Stress', 'paint' => 'Paint'] as $type => $label)
            @php($count = $stdFormCounts[$type] ?? 0)
            <span class="tdr-std-paper-{{ $type }}-wrap d-inline-block position-relative" data-std-paper="{{ $type }}">
                <x-paper-button text="{{ $label }} STD"
                                :href="$stdFormsEnabled ? route('tdrs.'.$type.'Std', ['workorder_id' => $current_wo->id]) : null"
                                :disabled="!$stdFormsEnabled" type="button" target="_blank" color="outline-success"
                                :title="$optionalRepairStd ? __('Optional for Repair') : ($assemblyOverhaul && !$count ? __('No standard :process positions in this assembly', ['process' => $label]) : null)"
                                :custom-colors="['fold' => '#2fbf78', 'stroke' => '#2fbf78', 'text' => '#146c43', 'paper' => '#d5d5d5']"/>
                @if($count > 0 || $assemblyOverhaul)
                    <span class="badge {{ $count > 0 ? 'bg-success' : 'bg-secondary' }} rounded-pill" style="{{ $paperCountBadgeStyle }}">{{ $count }}</span>
                @endif
            </span>
        @endforeach
    @endif
</div>
