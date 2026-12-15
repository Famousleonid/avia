@php
    $stdReviewEditable = $current_wo->canEditStdReview(auth()->user());
    $stdReviewField = $stdReviewField ?? 'ipl';
    $stdReviewValue = match ($stdReviewField) {
        'part_number' => $component->part_number,
        'description' => $component->name,
        default => $component->ipl_num,
    };
    $stdReviewTextClass = $stdReviewTextClass ?? '';
@endphp
<span class="std-cell--multiline {{ $stdReviewTextClass }} {{ $stdReviewEditable ? 'd-print-block d-none' : '' }}">{{ $stdReviewValue }}</span>
@if($stdReviewEditable)
    <div class="no-print std-review-options {{ $stdReviewTextClass }}">
        @foreach($component->review_positions ?? [] as $position)
            @php($positionText = $position[$stdReviewField] ?? '')
            @if($position['editable'] && $position['id'] && trim($positionText) !== '')
                <button type="button" class="std-review-crossout"
                        data-std-review-field="{{ $stdReviewField }}"
                        data-component="{{ $position['id'] }}" aria-pressed="{{ $position['crossed_out'] ? 'true' : 'false' }}"
                        aria-label="{{ $position['crossed_out'] ? 'Restore' : 'Cross out' }} {{ $position['ipl'] }} · {{ $position['part_number'] }}"
                        title="{{ $position['crossed_out'] ? 'Restore this position' : 'Cross out this position' }}">{{ $positionText }}</button>
            @else
                <span>{{ $positionText }}</span>
            @endif
        @endforeach
    </div>
@endif
