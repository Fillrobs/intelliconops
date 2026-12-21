@php
    $deploymentAppearance = \App\Support\DeploymentAppearance::forHost(request()->getHost());
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'IntelliconOps') · IntelliconOps</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset($deploymentAppearance['favicon']) }}?v=20260814-environment-v2">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="{{ asset('css/intelliconops.css') }}?v=20261208-ai-provenance" rel="stylesheet">
    @stack('styles')
</head>
<body>
<div class="app-layout">
    {{-- Sidebar --}}
    <aside class="app-sidebar app-sidebar--{{ $deploymentAppearance['environment'] }}" id="appSidebar" data-deployment-environment="{{ $deploymentAppearance['environment'] }}">
        <div class="sidebar-brand">
            <a href="{{ route('dashboard') }}" class="text-decoration-none">
                <span class="brand-mark brand-mark-lg"><i class="bi bi-cloud"></i></span>
                <div class="mt-1">
                    <span class="brand-muted">Intell</span><span class="brand-accent">iconOps</span>
                </div>
            </a>
        </div>

        <nav class="sidebar-nav">
            @auth
            @php
                $user = auth()->user();
                $isAdmin = $user->hasPermission('*');
                $unreadCount = $user->unreadNotifications()->count();

                // Determine which section is active for accordion open/close
                $route = request()->route()->getName();
                $opsActive = str_starts_with($route, 'jobs.') || str_starts_with($route, 'blueprints.') || str_starts_with($route, 'catalogue.admin') || str_starts_with($route, 'workflows.') || str_starts_with($route, 'opentofu.') || str_starts_with($route, 'discovery.') || str_starts_with($route, 'orphans.');
                $adminActive = str_starts_with($route, 'cloud-accounts.') || str_starts_with($route, 'cloud-targets.') || str_starts_with($route, 'health.') || str_starts_with($route, 'webhooks.') || str_starts_with($route, 'automation-knowledge.') || str_starts_with($route, 'workflow-secrets.') || str_starts_with($route, 'search-context.');
                $accessActive = str_starts_with($route, 'roles.') || str_starts_with($route, 'rbac-groups.') || str_starts_with($route, 'users.');
                $devActive = str_starts_with($route, 'api-tokens.');
                $financeActive = str_starts_with($route, 'costs.');
            @endphp

            {{-- Main — always visible --}}
            <div class="sidebar-section">
                <div class="sidebar-heading">Main</div>
                <a href="{{ route('dashboard') }}" class="sidebar-link {{ request()->routeIs('dashboard') ? 'active' : '' }}">
                    <i class="bi bi-speedometer2"></i> Overview
                </a>
                <a href="{{ route('catalogue.index') }}" class="sidebar-link {{ request()->routeIs('catalogue.index') ? 'active' : '' }}">
                    <i class="bi bi-grid"></i> Catalogue
                </a>
                <a href="{{ route('virtual-machines.index') }}" class="sidebar-link {{ request()->routeIs('virtual-machines.*') ? 'active' : '' }}">
                    <i class="bi bi-server"></i> Virtual machines
                </a>
                <a href="{{ route('groups.index') }}" class="sidebar-link {{ request()->routeIs('groups.*') ? 'active' : '' }}">
                    <i class="bi bi-people"></i> VM Groups
                </a>
                <a href="{{ route('elevations.index') }}" class="sidebar-link {{ request()->routeIs('elevations.*') ? 'active' : '' }}">
                    <i class="bi bi-shield-up"></i> Access requests
                </a>
            </div>

            {{-- Operations — collapsible --}}
            <div class="sidebar-section">
                <button class="sidebar-heading sidebar-toggle" data-bs-toggle="collapse" data-bs-target="#opsSection" aria-expanded="{{ $opsActive ? 'true' : 'false' }}">
                    Operations <i class="bi bi-chevron-{{ $opsActive ? 'down' : 'left' }} ms-auto small"></i>
                </button>
                <div class="collapse {{ $opsActive ? 'show' : '' }}" id="opsSection">
                    <a href="{{ route('jobs.index') }}" class="sidebar-link {{ request()->routeIs('jobs.*') ? 'active' : '' }}">
                        <i class="bi bi-list-check"></i> Jobs
                    </a>
                    <a href="{{ route('blueprints.index') }}" class="sidebar-link {{ request()->routeIs('blueprints.*') ? 'active' : '' }}">
                        <i class="bi bi-puzzle"></i> Blueprint Studio
                    </a>
                    @if($user->hasPermission('blueprints.publish'))
                    <a href="{{ route('catalogue.admin') }}" class="sidebar-link {{ request()->routeIs('catalogue.admin*') ? 'active' : '' }}">
                        <i class="bi bi-grid-3x3-gap"></i> Catalogue Admin
                    </a>
                    @endif
                    <a href="{{ route('workflows.index') }}" class="sidebar-link {{ request()->routeIs('workflows.*') ? 'active' : '' }}">
                        <i class="bi bi-diagram-3"></i> Workflows
                    </a>
                    @if($user->hasPermission('iac.view') || $user->hasPermission('iac.plan'))
                    <a href="{{ route('opentofu.index') }}" class="sidebar-link {{ request()->routeIs('opentofu.*') ? 'active' : '' }}">
                        <i class="bi bi-boxes"></i> OpenTofu
                    </a>
                    @endif
                    @if($user->hasPermission('discovery.view'))
                    <a href="{{ route('discovery.index') }}" class="sidebar-link {{ request()->routeIs('discovery.*') ? 'active' : '' }}">
                        <i class="bi bi-binoculars"></i> Discovery
                    </a>
                    @endif
                    @if($user->hasPermission('orphans.view'))
                    <a href="{{ route('orphans.index') }}" class="sidebar-link {{ request()->routeIs('orphans.*') ? 'active' : '' }}">
                        <i class="bi bi-exclamation-diamond"></i> Orphans
                        @if(($orphanCount ?? 0) > 0)<span class="badge bg-warning ms-auto">{{ $orphanCount }}</span>@endif
                    </a>
                    @endif
                </div>
            </div>

            {{-- Finance — collapsible if visible --}}
            @if($user->hasAnyPermission(['*', 'costs.view']))
            <div class="sidebar-section">
                <button class="sidebar-heading sidebar-toggle" data-bs-toggle="collapse" data-bs-target="#finSection" aria-expanded="{{ $financeActive ? 'true' : 'false' }}">
                    Finance <i class="bi bi-chevron-{{ $financeActive ? 'down' : 'left' }} ms-auto small"></i>
                </button>
                <div class="collapse {{ $financeActive ? 'show' : '' }}" id="finSection">
                    <a href="{{ route('costs.index') }}" class="sidebar-link {{ request()->routeIs('costs.*') ? 'active' : '' }}">
                        <i class="bi bi-currency-dollar"></i> Cost dashboard
                    </a>
                </div>
            </div>
            @endif

            {{-- Administration — collapsible --}}
            @if($user->hasAnyPermission(['cloud_accounts.view_any', 'health.view']) || $isAdmin)
            <div class="sidebar-section">
                <button class="sidebar-heading sidebar-toggle" data-bs-toggle="collapse" data-bs-target="#adminSection" aria-expanded="{{ $adminActive || $accessActive ? 'true' : 'false' }}">
                    Administration <i class="bi bi-chevron-{{ $adminActive || $accessActive ? 'down' : 'left' }} ms-auto small"></i>
                </button>
                <div class="collapse {{ $adminActive || $accessActive ? 'show' : '' }}" id="adminSection">
                    @if($user->hasPermission('cloud_accounts.view_any'))
                    <a href="{{ route('cloud-targets.index') }}" class="sidebar-link {{ request()->routeIs('cloud-targets.*') ? 'active' : '' }}">
                        <i class="bi bi-diagram-3"></i> Infrastructure targets
                    </a>
                    <a href="{{ route('cloud-accounts.index') }}" class="sidebar-link {{ request()->routeIs('cloud-accounts.*') ? 'active' : '' }}">
                        <i class="bi bi-cloud-arrow-up"></i> Cloud accounts
                    </a>
                    @endif
                    @if($user->hasPermission('health.view'))
                    <a href="{{ route('health.index') }}" class="sidebar-link {{ request()->routeIs('health.*') ? 'active' : '' }}">
                        <i class="bi bi-heart-pulse"></i> Health
                    </a>
                    @endif
                    @if($isAdmin && app()->environment('local'))
                    <div class="sidebar-subheading">Search Context</div>
                    <a href="{{ route('search-context.index') }}" class="sidebar-link {{ request()->routeIs('search-context.*') ? 'active' : '' }}">
                        <i class="bi bi-search"></i> Local retrieval switch
                    </a>
                    @endif
                    @if($isAdmin)
                    <a href="{{ route('webhooks.index') }}" class="sidebar-link {{ request()->routeIs('webhooks.*') ? 'active' : '' }}">
                        <i class="bi bi-send"></i> Webhooks
                    </a>
                    @endif
                    @if($isAdmin)
                    <a href="{{ route('workflow-secrets.index') }}" class="sidebar-link {{ request()->routeIs('workflow-secrets.*') ? 'active' : '' }}">
                        <i class="bi bi-safe2"></i> Secrets vault
                    </a>
                    <div class="sidebar-subheading">Access control</div>
                    <a href="{{ route('users.index') }}" class="sidebar-link {{ request()->routeIs('users.*') ? 'active' : '' }}">
                        <i class="bi bi-person-gear"></i> Users
                    </a>
                    <a href="{{ route('roles.index') }}" class="sidebar-link {{ request()->routeIs('roles.*') ? 'active' : '' }}">
                        <i class="bi bi-shield-lock"></i> Roles
                    </a>
                    <a href="{{ route('rbac-groups.index') }}" class="sidebar-link {{ request()->routeIs('rbac-groups.*') ? 'active' : '' }}">
                        <i class="bi bi-people-fill"></i> RBAC groups
                    </a>
                    @endif
                </div>
            </div>
            @endif

            @if($user->hasAnyPermission(['knowledge.manage', 'knowledge.approve', 'knowledge.ontology.manage', 'knowledge.read', 'knowledge.evaluate']))
            <div class="sidebar-section">
                <a href="{{ $user->hasAnyPermission(['knowledge.manage', 'knowledge.approve']) ? route('automation-knowledge.index') : ($user->hasPermission('knowledge.evaluate') ? route('automation-knowledge.evaluations.index') : ($user->hasPermission('knowledge.read') ? route('automation-knowledge.retrievals.index') : route('automation-knowledge.review'))) }}" class="sidebar-link {{ request()->routeIs('automation-knowledge.*') ? 'active' : '' }}">
                    <i class="bi bi-database-check"></i> Automation knowledge
                </a>
            </div>
            @endif

            {{-- Developer — collapsible --}}
            <div class="sidebar-section">
                <button class="sidebar-heading sidebar-toggle" data-bs-toggle="collapse" data-bs-target="#devSection" aria-expanded="{{ $devActive ? 'true' : 'false' }}">
                    Developer <i class="bi bi-chevron-{{ $devActive ? 'down' : 'left' }} ms-auto small"></i>
                </button>
                <div class="collapse {{ $devActive ? 'show' : '' }}" id="devSection">
                    <a href="{{ route('api-tokens.index') }}" class="sidebar-link {{ request()->routeIs('api-tokens.*') ? 'active' : '' }}">
                        <i class="bi bi-key"></i> API tokens
                    </a>
                    <a href="{{ route('api.docs') }}" target="_blank" class="sidebar-link">
                        <i class="bi bi-file-code"></i> API docs <i class="bi bi-box-arrow-up-right ms-auto small"></i>
                    </a>
                </div>
            </div>
            @endauth
        </nav>
    </aside>

    {{-- Mobile backdrop --}}
    <div class="sidebar-backdrop d-lg-none" onclick="document.getElementById('appSidebar').classList.remove('open')"></div>

    {{-- Main content area --}}
    <div class="app-main">
        {{-- Top bar --}}
        <nav class="app-topbar">
            <button class="btn btn-sm btn-outline-secondary sidebar-toggle d-lg-none me-2" onclick="document.getElementById('appSidebar').classList.toggle('open')">
                <i class="bi bi-list"></i>
            </button>
            <div class="flex-grow-1"></div>
            @auth
            <div class="d-flex align-items-center gap-3">
                {{-- Notifications --}}
                <div class="dropdown">
                    <button class="btn btn-sm btn-link text-dark position-relative" data-bs-toggle="dropdown" aria-label="Notifications">
                        <i class="bi bi-bell fs-5"></i>
                        @if($unreadCount > 0)
                        <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:0.6rem;">
                            {{ $unreadCount > 99 ? '99+' : $unreadCount }}
                        </span>
                        @endif
                    </button>
                    <div class="dropdown-menu dropdown-menu-end shadow" style="min-width:320px;max-height:400px;overflow-y:auto;">
                        <div class="px-3 py-2 d-flex justify-content-between align-items-center border-bottom">
                            <span class="fw-semibold small">Notifications</span>
                            @if($unreadCount > 0)
                            <form method="post" action="{{ route('notifications.mark-all-read') }}" class="d-inline">
                                @csrf
                                <button class="btn btn-link btn-sm p-0 text-decoration-none small">Mark all read</button>
                            </form>
                            @endif
                        </div>
                        @forelse(auth()->user()->notifications()->latest()->limit(5)->get() as $n)
                        <a href="{{ $n->action_url ? route('notifications.go', $n) : '#' }}"
                           class="dropdown-item {{ $n->read_at ? '' : 'fw-semibold bg-light' }}"
                           style="font-size:0.85rem;">
                            <div class="d-flex gap-2">
                                <span class="text-{{ $n->level === 'error' ? 'danger' : ($n->level === 'warning' ? 'warning' : ($n->level === 'success' ? 'success' : 'secondary')) }}">
                                    <i class="bi bi-{{ $n->level === 'error' ? 'exclamation-triangle' : ($n->level === 'warning' ? 'clock' : ($n->level === 'success' ? 'check-circle' : 'info-circle')) }}"></i>
                                </span>
                                <div>
                                    <div>{{ $n->subject }}</div>
                                    <div class="text-secondary small">{{ $n->created_at->diffForHumans() }}</div>
                                </div>
                            </div>
                        </a>
                        @empty
                        <div class="dropdown-item text-secondary small">No notifications yet.</div>
                        @endforelse
                        <div class="border-top text-center py-2">
                            <a href="{{ route('notifications.index') }}" class="small text-decoration-none">View all</a>
                        </div>
                    </div>
                </div>

                {{-- User --}}
                <div class="d-none d-md-block text-end lh-sm">
                    <div class="small fw-semibold text-dark">{{ auth()->user()->name }}</div>
                    <div class="text-secondary" style="font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;">{{ auth()->user()->role?->label }}</div>
                </div>
                <form method="post" action="{{ route('logout') }}">@csrf<button class="btn btn-sm btn-outline-secondary">Sign out</button></form>
            </div>
            @endauth
        </nav>

        {{-- Page content --}}
        <main class="app-content">
            @if(session('success'))<div class="alert alert-success alert-dismissible fade show">{{ session('success') }}<button class="btn-close" data-bs-dismiss="alert"></button></div>@endif
            @if(session('warning'))<div class="alert alert-warning alert-dismissible fade show">{{ session('warning') }}<button class="btn-close" data-bs-dismiss="alert"></button></div>@endif
            @if(session('error'))<div class="alert alert-danger alert-dismissible fade show"><div class="fw-semibold">The action could not be completed.</div><div>{{ session('error') }}</div><button class="btn-close" data-bs-dismiss="alert"></button></div>@endif
            @if($errors->any())
                <div class="alert alert-danger"><div class="fw-semibold mb-1">Please check the form.</div><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            @endif
            @yield('content')

            <footer class="mt-4 pb-3 text-secondary small d-flex justify-content-between align-items-center border-top pt-3">
                <span>IntelliconOps</span>
                <span>release {{ substr((string) config('app.release_sha', 'dev'), 0, 8) }} &middot; {{ config('app.env') }}</span>
            </footer>
        </main>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    document.addEventListener('submit', (e) => {
        const form = e.target.closest('form');
        if (!form || form.dataset.noProcessing === 'true') return;
        const buttons = form.querySelectorAll('button[type="submit"], input[type="submit"]');
        buttons.forEach((btn) => {
            if (btn.dataset.processingActive === 'true') return;
            const label = btn.dataset.processingLabel || 'Processing…';
            const original = { html: btn.innerHTML, disabled: btn.disabled };
            btn.dataset.processingActive = 'true';
            btn.dataset.originalHtml = original.html;
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>' + label;
        });
    });
});
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.bundle.min.js"></script>
<script>document.addEventListener('DOMContentLoaded',()=>{const t=[].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));t.forEach(el=>new bootstrap.Tooltip(el));});</script>
@stack('vendor-scripts')
@stack('scripts')
</body>
</html>
