@php
    $percent = $total > 0 && $covered !== null ? $covered / $total * 100 : null;
    $format = fn ($qty) => rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');
@endphp
<span class="ws-quantity-progress" title="{{ $label }}">
    <strong>{{ $total }} / {{ $covered === null ? '—' : $format($covered) }}</strong>
    @if($percent !== null)
        <strong class="ws-progress-percent" data-tone="{{ $percent >= 100 ? 'complete' : ($percent >= 50 ? 'partial' : 'low') }}">{{ $format(floor($percent * 10) / 10) }}%</strong>
    @endif
</span>
