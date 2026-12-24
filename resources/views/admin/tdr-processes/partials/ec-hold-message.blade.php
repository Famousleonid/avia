<div class="small">
    {{ $hold['reason'] }} ·
    @can('ec.access')
        <a href="{{ route('ec.register.edit', ['entry' => $hold['entry'], 'revision' => $hold['revision']]) }}">Form 120 · {{ $hold['reference'] }}</a>
    @else
        Form 120 · {{ $hold['reference'] }}
    @endcan
    · Stop work. {{ $hold['source'] === 'oem' ? 'Scrap must be recorded in Form 120.' : 'Await disposition in Form 120.' }}
</div>
