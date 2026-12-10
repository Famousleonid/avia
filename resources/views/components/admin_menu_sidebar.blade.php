<style>
    .nav-link.flex-nowrap {
        white-space: nowrap;
    }
    button[aria-expanded="true"] .lib-chevron {
        transform: rotate(180deg);
    }

    .lib-chevron {
        transition: transform .2s ease;
    }
    #menu-lib .nav-link{
        display: flex;
        align-items: center;
        flex-wrap: nowrap;
        white-space: nowrap;
        overflow: hidden;
    }

    #menu-lib .nav-link span{
        min-width: 0;
        flex: 1 1 auto;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    #menu-lib .nav-link{
        display: flex;
        align-items: center;
        padding: .35rem .75rem;
    }
    .sidebar .nav-item{
        display: block;
    }
</style>


<ul class="nav flex-column" data-accordion="false">
@php
    $sidebarUser = auth()->user();
    $minimalShopSidebar = $sidebarUser
        && $sidebarUser->roleIs(['Paint', 'Machining'])
        && ! $sidebarUser->roleIs(['Admin', 'Manager']);
    $showManualsMenu = $sidebarUser
        && (
            $sidebarUser->roleIs('Admin')
            || $sidebarUser->hasFullManualsAccess()
            || $sidebarUser->permittedManuals()->exists()
        );
    $showQualityAssuranceMenu = $sidebarUser
        && $sidebarUser->can('manager.qa');
    $showEcMenu = $sidebarUser
        && $sidebarUser->can('ec.access');
    $canManageLibraryCountries = $sidebarUser
        && $sidebarUser->can('feature.library.countries');
    $canManageLibraryBusinessTypes = $sidebarUser
        && $sidebarUser->can('feature.library.type_of_business');
    $canManageWorkStages = $sidebarUser && $sidebarUser->can('feature.library.work_stages');
    $canSeeLegacyLibraryMenu = $sidebarUser
        && $sidebarUser->roleIs(['Admin', 'Manager']);
    $canManageTravelerNotes = $sidebarUser
        && $sidebarUser->can('feature.library.traveler_notes');
    $canManageDocumentCategories = $sidebarUser && $sidebarUser->isSystemAdmin();
    $onDocumentCategories = $canManageDocumentCategories && request()->routeIs('document_categories.*');
    $showLibraryMenu = $canSeeLegacyLibraryMenu
        || $canManageTravelerNotes
        || $canManageWorkStages
        || $canManageLibraryCountries
        || $canManageLibraryBusinessTypes;
@endphp
@if($minimalShopSidebar)
    <li class="nav-item">
        <a class="nav-link press-spinner" href="{{ route('users.index') }}">
            <i class="bi bi-person-arms-up me-2"></i> <span>Techniks</span>
        </a>
    </li>
    @can('feature.paint')
        @if($sidebarUser->roleIs('Paint'))
            <li class="nav-item">
                <a class="nav-link press-spinner" href="{{ route('paint.index') }}">
                    <i class="bi bi-palette me-2"></i> <span>Paint</span>
                </a>
            </li>
        @endif
    @endcan
    @can('feature.machining')
        @if($sidebarUser->roleIs('Machining'))
            <li class="nav-item">
                <a class="nav-link press-spinner" href="{{ route('machining.index') }}">
                    <i class="bi bi-hammer me-2"></i> <span>Machining</span>
                </a>
            </li>
        @endif
    @endcan
    @if($showManualsMenu)
        <li class="nav-item">
            <a class="nav-link press-spinner" href="{{ route('manuals.index') }}">
                <i class="bi bi-book-half me-2"></i> <span>Manuals</span>
            </a>
        </li>
    @endif
    @if($showEcMenu)
        <li class="nav-item">
            <a class="nav-link press-spinner {{ request()->routeIs('ec.*') ? 'active' : '' }}" href="{{ route('ec.register.index') }}">
                <i class="bi bi-clipboard-data me-2"></i> <span>EC</span>
            </a>
        </li>
    @endif
    @if($canManageWorkStages)
        @include('components.work-stages-menu-link')
    @endif
@else
    <li class="nav-item">
        <a class="nav-link press-spinner" href="{{route('workorders.index')}}">
            <i class="bi bi-file-earmark-word fs-6 me-2 "></i> <span>Workorder</span>
        </a>
    </li>

    @php
        $canWoReports = $sidebarUser?->can('workorders.view') && ($sidebarUser?->can('workorders.estimate') || $sidebarUser?->can('feature.disposition_report'));
    @endphp
    @if($sidebarUser?->roleIs(['Admin', 'Manager']) || $sidebarUser?->can('feature.wo_status.efficiency') || $canWoReports)
        <li class="nav-item">
            <a class="nav-link press-spinner {{ request()->routeIs('workorders.status', 'workorders.status.*', 'tdrs.work-estimate.*', 'disposition-report.*') ? 'active' : '' }}" href="{{ route($sidebarUser?->roleIs(['Admin', 'Manager']) ? 'workorders.status' : ($sidebarUser?->can('feature.wo_status.efficiency') ? 'workorders.status.efficiency' : 'workorders.status.reports')) }}">
                <i class="bi bi-speedometer2 me-2"></i> <span>WO Status</span>
            </a>
        </li>
    @endif

    <li class="nav-item">
        <a class="nav-link press-spinner" href="{{route('trainings.index')}}">
            <i class="bi bi-list-check me-2"></i> <span>Training</span>
        </a>
    </li>

    @can('feature.stock')
        <li class="nav-item">
            <a class="nav-link press-spinner {{ request()->routeIs('stock.*') ? 'active' : '' }}" href="{{ route('stock.index') }}">
                <i class="bi bi-box-seam me-2"></i> <span>Stock</span>
            </a>
        </li>
    @endcan

    @can('feature.marketing')
        <li class="nav-item">
            <a class="nav-link press-spinner {{ request()->routeIs('marketing.*') ? 'active' : '' }}" href="{{ route('marketing.index') }}">
                <i class="bi bi-megaphone me-2"></i> <span>Sales</span>
            </a>
        </li>
    @endcan



    {{-- Admin, Manager-с-SCA — всё; Team Leader — своя team; участники матрицы — своя колонка.
         Manager без SCA пункт не видит. --}}
    @if(auth()->user()?->canViewTrainingMatrix())
    <li class="nav-item">
        <a class="nav-link press-spinner" href="{{route('trainings.showAll')}}">
            <i class="bi bi-list-check me-2"></i> <span>Training All</span>
        </a>
    </li>
    @endif
    <li class="nav-item">
        <a class="nav-link press-spinner" href="{{route('users.index')}}">
            <i class="bi bi-person-arms-up me-2"></i> <span>Technician</span>
        </a>
    </li>
    @hasanyrole('Admin|Manager')
    <li class="nav-item">
        <a class="nav-link press-spinner {{ request()->routeIs('shipping-log-book.*') ? 'active' : '' }}" href="{{ route('shipping-log-book.index') }}">
            <i class="bi bi-journal-text me-2"></i> <span>Shipping Log Book</span>
        </a>
    </li>
    @endhasanyrole
    <li class="nav-item press-spinner">
        <a href="{{route('materials.index')}}" class="nav-link">
            <i class="bi bi-body-text me-2"></i> <span>Materials</span>
        </a>
    </li>

    {{--------------------------------------------------------------}}
    @if($showLibraryMenu)
    @php
        $libraryAdmin = $sidebarUser->roleIs('Admin');
    @endphp
    <li class="nav-item">
        <button class="nav-link w-100 d-flex align-items-center flex-nowrap text-start"
                type="button"
                data-bs-toggle="collapse"
                data-bs-target="#menu-lib"
                aria-expanded="{{ $onDocumentCategories ? 'true' : 'false' }}"
                data-persist="1"
                aria-controls="menu-lib">

            <i class="bi bi-collection me-2"></i>
            <span class="flex-grow-1 text-nowrap">Library</span>
            <i class="bi bi-chevron-down ms-auto lib-chevron"></i>
        </button>


        <ul class="list-unstyled collapse ms-4 {{ $onDocumentCategories ? 'show' : '' }}" id="menu-lib">

            @if($canManageDocumentCategories)
                <li class="nav-item press-spinner">
                    <a href="{{ route('document_categories.index') }}" class="nav-link {{ $onDocumentCategories ? 'active' : '' }}">
                        <i class="bi bi-dot"></i><span>Document Categories</span>
                    </a>
                </li>
            @endif

            @if($canManageWorkStages)
                @include('components.work-stages-menu-link')
            @endif

            @if($libraryAdmin)
            <li class="nav-item press-spinner">
                <a href="{{ route('library.units.index') }}" class="nav-link {{ request()->routeIs('library.units.*') ? 'active' : '' }}"><i class="bi bi-dot"></i><span>Units</span></a>
            </li>
            @endif

            @if($canManageTravelerNotes)
            <li class="nav-item press-spinner">
                <a href="{{ route('library.traveler-notes.index') }}" class="nav-link {{ request()->routeIs('library.traveler-notes.*') ? 'active' : '' }}"><i class="bi bi-dot"></i><span>Notes Traveler</span></a>
            </li>
            @endif

            @if($canManageLibraryCountries)
            <li class="nav-item press-spinner">
                <a href="{{ route('library.countries.index') }}" class="nav-link {{ request()->routeIs('library.countries.*') ? 'active' : '' }}"><i class="bi bi-dot"></i><span>Countries</span></a>
            </li>
            @endif

            @if($canManageLibraryBusinessTypes)
            <li class="nav-item press-spinner">
                <a href="{{ route('library.type-of-business.index') }}" class="nav-link {{ request()->routeIs('library.type-of-business.*') ? 'active' : '' }}"><i class="bi bi-dot"></i><span>Type of Business</span></a>
            </li>
            @endif

            @if($libraryAdmin)
            <li class="nav-item press-spinner">
                <a href="{{route('roles.index')}}" class="nav-link"><i class="bi bi-dot"></i><span>Roles</span></a>
            </li>
            @endif

            @if($canSeeLegacyLibraryMenu)
            <li class="nav-item press-spinner">
                <a href="{{route('teams.index')}}" class="nav-link"><i class="bi bi-dot"></i><span>Teams</span></a>
            </li>

            <li class="nav-item press-spinner">
                <a href="{{route('builders.index')}}" class="nav-link"><i class="bi bi-dot"></i> <span>{{ config('directories.builders.title') }}</span></a>
            </li>

            <li class="nav-item press-spinner">
                <a href="{{route('vendors.index')}}" class="nav-link"><i class="bi bi-dot"></i> <span>Vendors</span></a>
            </li>

            @if(auth()->user()->roleIs(['Admin', 'Manager']))
            <li class="nav-item press-spinner">
                <a href="{{route('customers.index')}}" class="nav-link"><i class="bi bi-dot"></i> <span>Customers</span></a>
            </li>
            @endif

            <li class="nav-item press-spinner">
                <a href="{{route('codes.index')}}" class="nav-link"><i class="bi bi-dot"></i> <span>Codes</span></a>
            </li>

            @if(auth()->user()->roleIs(['Admin', 'Manager']))
            <li class="nav-item press-spinner">
                <a href="{{route('process_names.index')}}" class="nav-link"><i class="bi bi-dot"></i><span>Process Names</span></a>
            </li>
            @endif
            <li class="nav-item press-spinner">
                <a href="{{route('scopes.index')}}" class="nav-link"><i class="bi bi-dot"></i><span>Scopes</span></a>
            </li>

            <li class="nav-item press-spinner">
                <a href="{{route('planes.index')}}" class="nav-link"><i class="bi bi-dot"></i><span>Planes</span></a>
            </li>
            @endif

            @if($libraryAdmin)
            <li class="nav-item press-spinner">
                <a href="{{route('instructions.index')}}" class="nav-link"><i class="bi bi-dot"></i><span>Instructions</span></a>
            </li>

            <li class="nav-item press-spinner">
                <a href="{{route('necessaries.index')}}" class="nav-link"><i class="bi bi-dot"></i><span>Necessaries</span></a>
            </li>
            @endif

        </ul>
    </li>

    {{--------------------------------------------------------------}}

    @endif

    @if ($showManualsMenu)
        <li class="nav-item">
            <a class="nav-link press-spinner" href="{{route('manuals.index')}}">
                <i class="bi bi-book-half me-2"></i> <span>Manuals</span>
            </a>
        </li>
    @endif
    @if ($showEcMenu)
        <li class="nav-item">
            <a class="nav-link press-spinner {{ request()->routeIs('ec.*') ? 'active' : '' }}" href="{{ route('ec.register.index') }}">
                <i class="bi bi-clipboard-data me-2"></i> <span>EC</span>
            </a>
        </li>
    @endif

    @if (auth()->user()->roleIs('Admin'))
        <li class="nav-item">
            <a class="nav-link press-spinner" href="{{route('components.index')}}">
                <i class="bi bi-gear me-2"></i> <span>Replaceable Parts</span>
            </a>
        </li>


    @endif

    @can('feature.paint')
        <li class="nav-item">
            <a class="nav-link press-spinner" href="{{ route('paint.index') }}">
                <i class="bi bi-palette me-2"></i> <span>Paint</span>
            </a>
        </li>
    @endcan

    @can('feature.machining')
        <li class="nav-item">
            <a class="nav-link press-spinner" href="{{ route('machining.index') }}">
                <i class="bi bi-hammer me-2"></i> <span>Machining</span>
            </a>
        </li>
    @endcan

        @if($showQualityAssuranceMenu)
            <li class="nav-item">
                <a class="nav-link press-spinner {{ request()->routeIs('quality.*') ? 'active' : '' }}" href="{{ route('quality.index') }}">
                    <i class="bi bi-shield-check me-2"></i> <span>Quality Assurance</span>
                </a>
            </li>
        @endif


    @can('feature.process_vendor')
        @if(Route::has('process-vendor.index'))
        <li class="nav-item press-spinner">
            <a href="{{ route('process-vendor.index') }}" class="nav-link {{ request()->routeIs('process-vendor.*') ? 'active' : '' }}">
                <i class="bi bi-box-seam me-2"></i> <span>Process Vendor</span>
            </a>
        </li>
        @endif
    @endcan

    @can('feature.vendor_tracking')
        <li class="nav-item press-spinner">
            <a href="{{ route('vendor-tracking.index') }}" class="nav-link">
                <i class="bi bi-truck me-2"></i> <span>Vendor tracking</span>
            </a>
        </li>
    @endcan

    @admin
        <li class="nav-item press-spinner">
            <a href="{{ route('admin.notification-rules.index') }}" class="nav-link">
                <i class="bi bi-bell me-2"></i> <span>Notification rules</span>
            </a>
        </li>
        <li class="nav-item press-spinner">
            <a href="{{ route('admin.date-notifications.index') }}" class="nav-link">
                <i class="bi bi-calendar-event me-2"></i> <span>Date notifications</span>
            </a>
        </li>

        @systemadmin
            @php
                $systemMenuOpen = request()->routeIs('admin.activity.*', 'mobile.*', 'admin.access.*', 'admin.project-settings.*', 'admin.std-process-audit.*', 'admin.scan-reviews.*');
            @endphp
            <li class="nav-item">
                <button class="nav-link w-100 d-flex align-items-center flex-nowrap text-start"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#menu-system-admin"
                        aria-expanded="{{ $systemMenuOpen ? 'true' : 'false' }}"
                        data-persist="1"
                        aria-controls="menu-system-admin">
                    <i class="bi bi-shield-lock me-2"></i>
                    <span class="flex-grow-1 text-nowrap">System</span>
                    <i class="bi bi-chevron-down ms-auto lib-chevron"></i>
                </button>

                <ul class="list-unstyled collapse ms-4 {{ $systemMenuOpen ? 'show' : '' }}" id="menu-system-admin">
                    <li class="nav-item press-spinner">
                        <a href="{{ route('admin.activity.index') }}" class="nav-link {{ request()->routeIs('admin.activity.*') ? 'active' : '' }}">
                            <i class="bi bi-stickies me-2"></i> <span>Log</span>
                        </a>
                    </li>

                    <li class="nav-item press-spinner">
                        <a href="{{ route('mobile.index') }}" class="nav-link {{ request()->routeIs('mobile.*') ? 'active' : '' }}">
                            <i class="bi bi-phone me-2"></i> <span>Mobile</span>
                        </a>
                    </li>

                    <li class="nav-item press-spinner">
                        <a href="{{ route('admin.access.index') }}" class="nav-link {{ request()->routeIs('admin.access.*') ? 'active' : '' }}">
                            <i class="bi bi-person-lock me-2"></i> <span>Access</span>
                        </a>
                    </li>

                    <li class="nav-item press-spinner">
                        <form action="{{ route('admin.database.backup') }}" method="post" class="m-0" id="admin-database-backup-form"
                              data-app-confirm="Create a full database backup now? This may take a minute.">
                            @csrf
                            <button type="submit"
                                    class="nav-link w-100 text-start border-0 bg-transparent"
                                    style="color: inherit;"
                                    title="Create full database backup (stored under storage/app/backups)">
                                <i class="bi bi-database-down me-2"></i><span>Database backup</span>
                            </button>
                        </form>
                    </li>

                    <li class="nav-item press-spinner">
                        <a href="{{ route('admin.project-settings.index') }}" class="nav-link {{ request()->routeIs('admin.project-settings.*') ? 'active' : '' }}">
                            <i class="bi bi-sliders me-2"></i> <span>Settings</span>
                        </a>
                    </li>

                    <li class="nav-item press-spinner">
                        <a href="{{ route('admin.std-process-audit.index') }}" class="nav-link {{ request()->routeIs('admin.std-process-audit.*') ? 'active' : '' }}">
                            <i class="bi bi-exclamation-triangle me-2"></i> <span>STD audit</span>
                        </a>
                    </li>
                    <li class="nav-item press-spinner">
                        <a href="{{ route('admin.scan-reviews.index') }}" class="nav-link {{ request()->routeIs('admin.scan-reviews.*') ? 'active' : '' }}">
                            <i class="bi bi-file-earmark-pdf me-2" aria-hidden="true"></i> <span>Scans for Review</span>
                        </a>
                    </li>
                </ul>
            </li>
        @endsystemadmin

    @endadmin

@endif

<li class="nav-item press-spinner">
    <a href="{{ route('admin.user-guide', ['center' => 1]) }}" class="nav-link {{ request()->routeIs('admin.user-guide') ? 'active' : '' }}">
        <i class="bi bi-journal-bookmark me-2"></i> <span>User Guide</span>
    </a>
</li>

@hasanyrole('Admin|Manager')
    <li class="nav-item border-top">
        <a class="nav-link" href="#" id="{{ $themeToggleId }}">
            <i class="bi bi-moon me-2"></i>&nbsp; <span>Thema</span>
        </a>
    </li>
@endhasanyrole

</ul>

{{-- Flash success/error: только components/status в admin.master (тёмный тост с таймером), без дубля showNotification из main.js --}}

<script>
    (function () {
        const KEY_PREFIX = 'sidebar_collapse:'; // можно поменять, если хочешь

        // находим все collapse в сайдбаре, у которых кнопка помечена data-persist="1"
        const toggles = document.querySelectorAll('[data-bs-toggle="collapse"][data-persist="1"]');

        toggles.forEach((btn) => {
            const targetSel = btn.getAttribute('data-bs-target');
            if (!targetSel) return;

            const el = document.querySelector(targetSel);
            if (!el) return;

            const key = KEY_PREFIX + el.id;

            // 1) восстановление состояния
            const saved = window.UserScopedStorage.getItem(key); // "1" | "0" | null
            if (saved === '1') {
                el.classList.add('show');
                btn.setAttribute('aria-expanded', 'true');
            } else if (saved === '0') {
                el.classList.remove('show');
                btn.setAttribute('aria-expanded', 'false');
            }

            // 2) подписываемся на события bootstrap collapse
            el.addEventListener('shown.bs.collapse', () => {
                window.UserScopedStorage.setItem(key, '1');
                btn.setAttribute('aria-expanded', 'true');
            });

            el.addEventListener('hidden.bs.collapse', () => {
                window.UserScopedStorage.setItem(key, '0');
                btn.setAttribute('aria-expanded', 'false');
            });
        });
    })();
</script>
