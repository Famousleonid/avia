<nav class="nav nav-tabs flex-shrink-0" aria-label="WO Status tabs">
    @if(auth()->user()?->roleIs(['Admin', 'Manager']))
        <a class="nav-link {{ request()->routeIs('workorders.status') ? 'active' : '' }}" href="{{ route('workorders.status') }}" @if(request()->routeIs('workorders.status')) aria-current="page" @endif>WO Status</a>
    @endif
    @can('feature.wo_status.efficiency')
        <a class="nav-link {{ request()->routeIs('workorders.status.efficiency') ? 'active' : '' }}" href="{{ route('workorders.status.efficiency') }}" @if(request()->routeIs('workorders.status.efficiency')) aria-current="page" @endif>Efficiency</a>
    @endcan
    @if(auth()->user()?->roleIs(['Admin', 'Manager']))
        <a class="nav-link {{ request()->routeIs('workorders.status.unit-history') ? 'active' : '' }}" href="{{ route('workorders.status.unit-history') }}" @if(request()->routeIs('workorders.status.unit-history')) aria-current="page" @endif>Unit History</a>
    @endif
    @if(auth()->user()?->can('workorders.view'))
        @can('workorders.estimate')
            <a class="nav-link {{ request()->routeIs('workorders.status.estimates', 'tdrs.work-estimate.*') ? 'active' : '' }}" href="{{ route('workorders.status.estimates') }}" @if(request()->routeIs('workorders.status.estimates', 'tdrs.work-estimate.*')) aria-current="page" @endif>Estimate</a>
        @endcan
        @can('feature.disposition_report')
            <a class="nav-link {{ request()->routeIs('workorders.status.disposition', 'disposition-report.*') ? 'active' : '' }}" href="{{ route('workorders.status.disposition') }}" @if(request()->routeIs('workorders.status.disposition', 'disposition-report.*')) aria-current="page" @endif>Disposition</a>
        @endcan
    @endif
</nav>
