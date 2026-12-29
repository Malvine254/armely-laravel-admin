<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <meta http-equiv="x-ua-compatible" content="ie=edge">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Admin Dashboard') - Armely</title>
    
    <!-- Admin CSS from admin1 -->
    <link rel="stylesheet" type="text/css" href="{{ asset('admin/css/style.css') }}">
    <link rel="icon" href="{{ asset('images/logo/logo1.png') }}" type="image/x-icon">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" integrity="sha384-3B6NwesSXE7YJlcLI9RpRqGf2p/EgVH8BgoKTaUrmKNDkHPStTQ3EyoYjCGXaOTS" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" integrity="sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM" crossorigin="anonymous">
    <!-- MDB removed - conflicts with Bootstrap 5 modals -->
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
    <script src="{{ asset('ckeditor/ckeditor.js') }}"></script>
    
    <link rel="stylesheet" href="{{ asset('admin/css/sidebar.css') }}">

    @stack('styles')

    <style>
    /* Modern, consistent pagination styles across admin */
    /* DataTables pagination */
    .dataTables_wrapper .dataTables_paginate {
        display: flex;
        justify-content: center;
        align-items: center;
        gap: 6px;
        padding: 0.75rem 0;
    }
    .dataTables_wrapper .dataTables_paginate .paginate_button {
        border: none !important;
        border-radius: 999px !important;
        background: #f2f4f7 !important;
        color: #344054 !important;
        padding: 0.4rem 0.75rem !important;
        font-weight: 500;
        transition: all 0.2s ease;
    }
    .dataTables_wrapper .dataTables_paginate .paginate_button:hover {
        background: #eef4ff !important;
        color: #2f5597 !important;
    }
    .dataTables_wrapper .dataTables_paginate .paginate_button.current,
    .dataTables_wrapper .dataTables_paginate .paginate_button.current:hover {
        background: linear-gradient(135deg, #2f5597, #1e3a6d) !important;
        color: #fff !important;
        box-shadow: 0 8px 16px rgba(47, 85, 151, 0.25);
    }
    .dataTables_wrapper .dataTables_paginate .paginate_button.disabled {
        opacity: 0.45;
        cursor: not-allowed;
        background: #f9fafb !important;
        color: #98a2b3 !important;
    }
    .content-area .pagination .page-link {
        color: #2f5597;
        border-color: #d8e2f2;
    }
    .content-area .pagination .page-link:hover {
        color: #1e3a6d;
        background: #eef4ff;
        border-color: #c5d5ed;
    }
    .content-area .pagination .page-item.active .page-link {
        color: #fff;
        background: #2f5597;
        border-color: #2f5597;
        box-shadow: 0 5px 12px rgba(47, 85, 151, 0.22);
    }

    /* DataTables top controls toolbar */
    .dataTables_wrapper .row:first-child {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        margin-bottom: 0.75rem;
        padding: 0.5rem 0.75rem;
        background: #f9fafb;
        border: 1px solid #e5e7eb;
        border-radius: 12px;
    }
    .dataTables_wrapper .dataTables_length,
    .dataTables_wrapper .dataTables_filter {
        float: none;
        display: flex;
        align-items: center;
        gap: 10px;
        margin-bottom: 0;
    }
    .dataTables_wrapper .dataTables_length { flex: 0 0 auto; }
    .dataTables_wrapper .dataTables_filter { flex: 1 1 auto; justify-content: flex-end; }
    .dataTables_wrapper .dataTables_length label,
    .dataTables_wrapper .dataTables_filter label {
        margin-bottom: 0;
        color: #6b7280;
        font-weight: 500;
        font-size: 0.925rem;
    }
    .dataTables_wrapper .dataTables_length select,
    .dataTables_wrapper .dataTables_filter input {
        border: 1px solid #e5e7eb;
        border-radius: 10px;
        padding: 0.45rem 0.65rem;
        background: #fff;
        color: #111827;
        transition: box-shadow 0.2s ease, border-color 0.2s ease, background 0.2s ease;
    }
    .dataTables_wrapper .dataTables_length select {
        min-width: 84px;
    }
    .dataTables_wrapper .dataTables_filter input {
        min-width: 280px;
        max-width: 420px;
        width: 100%;
        padding-left: 2rem;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%23344054' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Ccircle cx='11' cy='11' r='8'%3E%3C/circle%3E%3Cline x1='21' y1='21' x2='16.65' y2='16.65'%3E%3C/line%3E%3C/svg%3E");
        background-repeat: no-repeat;
        background-position: 0.6rem center;
        background-size: 16px 16px;
    }
    .dataTables_wrapper .dataTables_filter input:focus,
    .dataTables_wrapper .dataTables_length select:focus {
        outline: none;
        box-shadow: 0 0 0 4px rgba(99, 102, 241, 0.2);
        border-color: #6366f1;
        background: #fff;
    }
    /* Stack nicely on small screens */
    @media (max-width: 576px) {
        .dataTables_wrapper .row:first-child {
            flex-wrap: wrap;
        }
        .dataTables_wrapper .dataTables_length,
        .dataTables_wrapper .dataTables_filter {
            justify-content: center;
            text-align: center;
            width: 100%;
            gap: 8px;
        }
        .dataTables_wrapper .dataTables_filter input {
            max-width: 100%;
        }
    }
    .dataTables_wrapper .dataTables_info {
        color: #6b7280;
        padding: 0.5rem 0;
        text-align: center;
        float: none !important;
        width: 100%;
    }

    .dataTables_wrapper .dataTables_scrollBody {
        max-height: none !important;
        overflow-y: visible !important;
    }

    /* Keep tab controls available while the page content scrolls beneath them. */
    .content-area .nav-tabs,
    .content-area .nav-pills {
        position: sticky;
        top: 72px;
        z-index: 25;
        background: #fff;
    }
    .content-area .tab-pane .nav-tabs,
    .content-area .tab-pane .nav-pills {
        top: 132px;
        z-index: 24;
    }

    .dataTables_wrapper table.dataTable {
        margin-bottom: 0.75rem !important;
    }

    /* Make the bottom info + pagination row stack nicely and center */
    .dataTables_wrapper .row:last-child {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: center;
        gap: 8px;
    }
    .dataTables_wrapper .row:last-child > div {
        flex: 0 0 100%;
        max-width: 100%;
    }
    .dataTables_wrapper .dataTables_paginate {
        justify-content: center;
    }

    /* On wider screens, align info left and pagination right */
    @media (min-width: 992px) {
        .dataTables_wrapper .row:last-child {
            justify-content: space-between;
        }
        .dataTables_wrapper .row:last-child > div {
            flex: 0 0 auto;
            max-width: none;
        }
        .dataTables_wrapper .dataTables_info {
            text-align: left;
            width: auto;
        }
        .dataTables_wrapper .dataTables_paginate {
            justify-content: flex-end;
        }
    }

    /* Bootstrap/Laravel paginator */
    .pagination {
        justify-content: center;
        gap: 6px;
        padding: 0.75rem 0;
    }
    .page-item .page-link {
        border: none;
        border-radius: 999px;
        background: #f2f4f7;
        color: #344054;
        padding: 0.4rem 0.75rem;
        font-weight: 500;
        transition: all 0.2s ease;
    }
    .page-item .page-link:hover {
        background: #e4e7ec;
        color: #1f2937;
    }
    .page-item.active .page-link {
        background: linear-gradient(135deg, #6366f1, #8b5cf6);
        color: #fff;
        box-shadow: 0 8px 16px rgba(99, 102, 241, 0.25);
    }
    .page-item.disabled .page-link {
        opacity: 0.45;
        cursor: not-allowed;
        background: #f9fafb;
        color: #98a2b3;
    }
    .page-link:focus {
        outline: none;
        box-shadow: 0 0 0 4px rgba(99, 102, 241, 0.2);
    }

    /* Sidebar account legibility */
    .admin-sidebar .sidebar-user strong {
        color: #1f3f7f;
        font-weight: 700;
    }

    .admin-sidebar .sidebar-user small {
        color: #334155;
        font-weight: 600;
    }

    .admin-sidebar .sidebar-user .sidebar-logout-link {
        color: #1f3f7f !important;
        font-weight: 700;
        text-decoration: none;
    }

    .admin-sidebar .sidebar-user .sidebar-logout-link:hover {
        color: #142b57 !important;
        text-decoration: underline;
    }
    </style>
</head>
<body class="admin-body">

<!-- Top Navigation Bar -->
<nav class="navbar navbar-expand-lg admin-topbar py-3">
    <div class="container-fluid">
        <div class="d-flex align-items-center gap-2">
            <button class="btn btn-link text-white d-lg-none px-2" type="button" data-sidebar-toggle aria-label="Toggle sidebar" aria-controls="sidebarMenu" aria-expanded="false">
                <i class="fas fa-bars"></i>
            </button>
        </div>
        <div class="d-flex align-items-center gap-3">
            @php
                $adminDisplayName = trim((string) (auth('admin')->user()->name ?? 'Admin'));
                $adminFirstName = preg_split('/\s+/', $adminDisplayName)[0] ?? 'Admin';
            @endphp
            <span class="text-white-50 small">Hi, {{ $adminFirstName }} &#128075;</span>
            <div class="dropdown">
                <a class="dropdown-toggle d-flex align-items-center gap-2 text-white" href="#" id="navbarDropdownMenuAvatar" role="button" aria-expanded="false" data-bs-toggle="dropdown">
                    <img src="{{ auth('admin')->user()?->profile_photo_path ? route('admin.profile.photo') : 'https://www.svgrepo.com/show/422421/account-avatar-multimedia.svg' }}" class="rounded-circle" width="32" height="32" style="object-fit: cover;" alt="User avatar" loading="lazy">
                </a>
                <ul class="dropdown-menu dropdown-menu-end dropdown-menu-right" aria-labelledby="navbarDropdownMenuAvatar">
                    <li>
                        <a class="dropdown-item" href="{{ route('admin.profile') }}">
                            <i class="fas fa-user-circle me-2 text-primary"></i>
                            My profile
                        </a>
                    </li>
                    <li>
                        <a class="dropdown-item" href="{{ route('admin.profile') }}#settings">
                            <i class="fas fa-gear me-2 text-primary"></i>
                            Settings
                        </a>
                    </li>
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <a class="dropdown-item" href="{{ route('admin.logout.get') }}" 
                           onclick="event.preventDefault(); document.getElementById('logout-form').submit();">
                            <i class="fas fa-right-from-bracket me-2 text-danger"></i>
                            Logout
                        </a>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</nav>

<!-- Sidebar -->
<aside id="sidebarMenu" class="admin-sidebar" aria-label="Admin sidebar">
    <a class="sidebar-brand" href="{{ route('admin.dashboard') }}" aria-label="Armely admin dashboard">
        <img src="{{ asset('images/logo/admin-wordmark.svg') }}" alt="Armely" width="124" height="30">
        <span class="sidebar-brand-badge">ADMIN</span>
    </a>
    <nav class="sidebar-navigation" aria-label="Administration">
    <p class="sidebar-section-label">Workspace</p>
    <ul class="admin-nav">
        <li>
            <a href="{{ route('admin.dashboard') }}" class="nav-link {{ request()->routeIs('admin.dashboard') ? 'active' : '' }}">
                <i class="fas fa-tachometer-alt"></i>
                <span>Dashboard</span>
            </a>
        </li>
        <li>
            <a href="{{ route('admin.tables') }}" class="nav-link {{ request()->routeIs('admin.tables*') ? 'active' : '' }}">
                <i class="fas fa-table"></i>
                <span>Manage User Page</span>
            </a>
        </li>
        <li>
            <a href="{{ route('admin.resources.index') }}" class="nav-link {{ request()->routeIs('admin.resources*') ? 'active' : '' }}">
                <i class="fas fa-folder-open"></i>
                <span>Resources</span>
            </a>
        </li>
        <li>
            <a href="{{ route('admin.mela.knowledge.manage') }}" class="nav-link {{ request()->routeIs('admin.mela.knowledge*') ? 'active' : '' }}">
                <i class="fas fa-brain"></i>
                <span>Mela AI</span>
            </a>
        </li>
        @if(auth('admin')->user()->isSuperAdmin())
        <li>
            <a href="{{ route('admin.security.index') }}" class="nav-link {{ request()->routeIs('admin.security*') ? 'active' : '' }}">
                <i class="fas fa-shield-halved"></i>
                <span>Security Center</span>
            </a>
        </li>
        <li>
            <a href="{{ route('admin.admins') }}" class="nav-link {{ request()->routeIs('admin.admins*') ? 'active' : '' }}">
                <i class="fas fa-user-shield"></i>
                <span>Manage Admins</span>
            </a>
        </li>
        @endif
        <li>
            <a href="{{ route('admin.profile') }}" class="nav-link {{ request()->routeIs('admin.profile') ? 'active' : '' }}">
                <i class="fas fa-user"></i>
                <span>Profile & Settings</span>
            </a>
        </li>
        <li>
            <a href="{{ route('admin.reports') }}" class="nav-link {{ request()->routeIs('admin.reports*') ? 'active' : '' }}">
                <i class="fas fa-chart-line"></i>
                <span>Generate Reports</span>
            </a>
        </li>
        <li>
            <a href="{{ route('admin.analytics') }}" class="nav-link {{ request()->routeIs('admin.analytics*') ? 'active' : '' }}">
                <i class="fas fa-bar-chart"></i>
                <span>Analytics</span>
            </a>
        </li>
        <li>
            <a href="{{ route('admin.company-content') }}" class="nav-link {{ request()->routeIs('admin.company-content*') ? 'active' : '' }}">
                <i class="fas fa-layer-group"></i>
                <span>Company Content</span>
            </a>
        </li>
    </ul>
    </nav>
    <div class="sidebar-user">
        <div class="sidebar-account">
        <span class="sidebar-avatar" aria-hidden="true">{{ mb_substr(auth('admin')->user()->name ?? 'Admin', 0, 1) }}</span>
        <div class="sidebar-account-details">
        <strong>{{ auth('admin')->user()->name ?? 'Admin' }}</strong>
        <small>Administrator</small>
        </div>
        </div>
        <div class="sidebar-logout">
                <a class="small sidebar-logout-link" href="{{ route('admin.logout.get') }}" 
               onclick="event.preventDefault(); document.getElementById('logout-form').submit();">
                <i class="fas fa-sign-out-alt me-2"></i>Logout
            </a>
        </div>
    </div>
</aside>

<form id="logout-form" action="{{ route('admin.logout') }}" method="POST" style="display: none;">
    @csrf
</form>

<!-- Main Content Area -->
<div class="content-area">
    @if(session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="fas fa-check-circle me-2"></i>{{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif
    
    @if(session('error'))
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="fas fa-exclamation-circle me-2"></i>{{ session('error') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif
    
    @yield('content')
</div>

<!-- Modals get rendered here, outside content-area for proper z-index stacking -->
@stack('modals')

<!-- Scripts -->
<script src="https://code.jquery.com/jquery-3.6.4.min.js" integrity="sha384-UG8ao2jwOWB7/oDdObZc6ItJmwUkR/PfMyt9Qs5AwX7PsnYn1CRKCTWyncPTWvaS" crossorigin="anonymous"></script>
<!-- Bootstrap bundle includes Popper -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js" integrity="sha384-geWF76RCwLtnZ8qwWowPQNguL3RmwHVBC9FhGdlKrxdiJJigb/j/68SIy3Te4Bkz" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11.1.4/dist/sweetalert2.all.min.js" integrity="sha384-b6c4uUbNdZMyaIj7NBFb/VbMINhwXEsc58mJj3uSWsn3Wg9JV/cgBVQFaaZuRqnK" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js" integrity="sha384-e6nUZLBkQ86NJ6TVVKAeSaK8jWa3NhkYWZFomE39AvDbQWeie9PlQqM3pmYW5d1g" crossorigin="anonymous"></script>
<!-- MDB JS removed - conflicts with Bootstrap 5 modals -->

<script>
document.addEventListener('DOMContentLoaded', function () {
    const toggle = document.querySelector('[data-sidebar-toggle]');
    const sidebar = document.getElementById('sidebarMenu');
    if (toggle && sidebar) {
        const mobile = window.matchMedia('(max-width: 991.98px)');
        function setSidebarOpen(open) {
            sidebar.classList.toggle('is-open', open);
            toggle.setAttribute('aria-expanded', String(open));
            sidebar.inert = mobile.matches && !open;
        }
        setSidebarOpen(false);
        mobile.addEventListener('change', () => setSidebarOpen(false));
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && sidebar.classList.contains('is-open')) {
                setSidebarOpen(false);
                toggle.focus();
            }
        });
        document.addEventListener('click', function (event) {
            if (mobile.matches && !sidebar.contains(event.target) && !toggle.contains(event.target)) {
                setSidebarOpen(false);
            }
        });
        toggle.addEventListener('click', function () {
            setSidebarOpen(!sidebar.classList.contains('is-open'));
        });
    }

    sidebar?.querySelector('.nav-link.active')?.setAttribute('aria-current', 'page');

    // Bootstrap handles dropdowns via data-bs-toggle; no custom handler needed

    // Preserve active tabs per admin page without changing the URL.
    const tabControls = Array.from(document.querySelectorAll(
        '[data-bs-toggle="tab"], [data-bs-toggle="pill"]'
    )).filter(control => control.getAttribute('data-bs-target') || control.getAttribute('href')?.startsWith('#'));
    const storagePrefix = 'armely-admin-tab:' + window.location.pathname + ':';

    function tabStorageKey(control) {
        const tabList = control.closest('[role="tablist"]');
        return storagePrefix + (tabList?.id || control.parentElement?.parentElement?.id || 'tabs');
    }
    function tabTarget(control) {
        return control.getAttribute('data-bs-target') || control.getAttribute('href');
    }

    tabControls.forEach(function (control) {
        control.addEventListener('shown.bs.tab', function () {
            window.sessionStorage.setItem(tabStorageKey(control), tabTarget(control));
        });
    });

    // Restore parent tabs before nested tabs.
    tabControls
        .sort((a, b) => a.closest('.tab-pane') ? 1 : (b.closest('.tab-pane') ? -1 : 0))
        .forEach(function (control) {
            const savedTarget = window.sessionStorage.getItem(tabStorageKey(control));
            if (savedTarget && tabTarget(control) === savedTarget) {
                bootstrap.Tab.getOrCreateInstance(control).show();
            }
        });
});
</script>

@stack('scripts')

</body>
</html>
