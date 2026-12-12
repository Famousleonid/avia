@php
    $inEcSection = request()->routeIs('ec.*');
    $onEcCheck = request()->routeIs('ec.check.*');
    $checkIsIdle = $inEcSection && !$onEcCheck && !app(\App\Services\EcTdrReconciliation::class)->hasReviewRows();
@endphp
<li class="nav-item {{ $inEcSection ? 'ec-menu-split' : '' }}">
    <a href="{{ route('ec.register.index') }}" @class([
        'nav-link press-spinner',
        'active' => $inEcSection && !$onEcCheck,
        'ec-menu-idle' => $onEcCheck,
    ])
       aria-label="EC — Form #120" title="Form #120"
       @if(request()->routeIs('ec.register.index')) aria-current="page" @endif>
        <i class="bi bi-clipboard-data me-2" aria-hidden="true"></i> <span>EC</span>
    </a>
    @if($inEcSection)
        <a href="{{ route('ec.check.index') }}" @class([
            'nav-link press-spinner ec-menu-check',
            'active' => $onEcCheck,
            'ec-menu-idle' => $checkIsIdle,
        ])
           aria-label="Check EC" title="Check EC"
           @if($onEcCheck) aria-current="page" @endif>
            <span>Check EC</span>
        </a>
    @endif
</li>
