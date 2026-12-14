@php
    $adminBrandName = \App\Support\AdminWeb::siteName();
    $adminUiV3Enabled = (bool) config('geoflow.admin_ui_v3_enabled', false);
    $currentAdmin = auth('admin')->user();
    $uiV3 = is_array($adminUiV3 ?? null) ? $adminUiV3 : [];
    $pageIdentity = is_array($uiV3['page_identity'] ?? null) ? $uiV3['page_identity'] : [];
    $bodyHeadingMode = trim($__env->yieldContent('body-heading')) ?: ($pageIdentity['body_heading'] ?? 'content');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <x-pwa-head />
    @if (is_array($anonymousUsageTelemetryPayload ?? null))
        <meta name="geoflow-telemetry-endpoint" content="{{ $anonymousUsageTelemetryPayload['endpoint'] }}">
        <meta name="geoflow-telemetry-event" content="{{ $anonymousUsageTelemetryPayload['event'] }}">
        <meta name="geoflow-telemetry-instance" content="{{ $anonymousUsageTelemetryPayload['instance_id'] }}">
        <meta name="geoflow-telemetry-user" content="{{ $anonymousUsageTelemetryPayload['user_hash'] }}">
        <meta name="geoflow-telemetry-version" content="{{ $anonymousUsageTelemetryPayload['version'] }}">
        <meta name="geoflow-telemetry-interval" content="{{ $anonymousUsageTelemetryPayload['interval_seconds'] }}">
    @endif
    <title>@isset($pageTitle){{ $pageTitle }} · @endisset{{ $adminBrandName }}</title>
    @if ($adminUiV3Enabled)
        <script data-gf-sidebar-bootstrap>
            (() => {
                const root = document.documentElement;
                root.setAttribute('data-gf-ui-booting', '');
                let sidebarState = 'expanded';
                let sidebarWidth = 256;
                try {
                    sidebarState = window.localStorage.getItem('geoflow.admin.ui-v3.sidebar-collapsed') === '1'
                        ? 'collapsed'
                        : 'expanded';
                    const storedWidth = Number.parseFloat(window.localStorage.getItem('geoflow.admin.ui-v3.sidebar-width'));
                    if (Number.isFinite(storedWidth)) sidebarWidth = Math.round(Math.min(384, Math.max(224, storedWidth)));
                } catch {
                    sidebarState = 'expanded';
                    sidebarWidth = 256;
                }
                root.setAttribute('data-gf-sidebar-state', sidebarState);
                root.style.setProperty('--gf-sidebar-width-value', `${sidebarWidth}px`);
            })();
        </script>
        @include('admin.partials.v3-runtime-config')
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @else
        <script src="{{ asset('js/tailwindcss.play-cdn.js') }}"></script>
    @endif
    <script src="{{ asset('js/lucide.min.js') }}" data-lucide-runtime defer></script>
    @stack('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/admin-controls.css') }}?v=20261111-1">
</head>
@if ($adminUiV3Enabled && $currentAdmin instanceof \App\Models\Admin)
    <body class="gf-admin-v3 gf-admin-controls @if(request()->routeIs('admin.ai-workspace')) gf-page--ai @endif">
        <a class="gf-skip-link" href="#main-content">{{ __('admin.ui_v3.skip_to_content') }}</a>
        <div class="gf-shell" data-gf-shell>
            <button class="gf-sidebar-overlay" type="button" aria-label="{{ __('admin.ui_v3.close_sidebar') }}" data-sidebar-close></button>
            <x-admin.v3.sidebar
                :admin="$currentAdmin"
                :navigation="$uiV3['navigation'] ?? []"
                :current="$uiV3['current'] ?? []"
            >
                @hasSection('sidebar-recent-action')
                    <x-slot:recentAction>@yield('sidebar-recent-action')</x-slot>
                @endif
            </x-admin.v3.sidebar>
            <div class="gf-shell__body">
                <x-admin.v3.topbar
                    :admin="$currentAdmin"
                    :update-notification="$adminUpdateNotificationPayload ?? []"
                    :page-title="trim($__env->yieldContent('topbar-title')) ?: ($pageIdentity['title'] ?? null)"
                    :page-icon="trim($__env->yieldContent('topbar-icon')) ?: ($pageIdentity['icon'] ?? null)"
                    :project-scope="$projectScope ?? null"
                />
                <main class="gf-main" id="main-content">
                    @if (!empty($uiV3['show_settings_navigation']))
                        <x-admin.v3.settings-subnav :items="$uiV3['settings_navigation'] ?? []" />
                    @endif
                    @if (!empty($uiV3['show_ai_configurator_navigation']))
                        <x-admin.v3.ai-configurator-subnav :items="$uiV3['ai_configurator_navigation'] ?? []" />
                    @endif
                    <div class="gf-content" data-gf-page-heading="{{ $bodyHeadingMode }}">
                        @if ($errors->any())
                            <div class="gf-flash gf-flash--danger admin-flash-alert" role="alert" data-admin-errors>
                                <i data-lucide="circle-alert"></i>
                                <div>@foreach ($errors->all() as $err)<div>{{ $err }}</div>@endforeach</div>
                            </div>
                        @endif
                        @if (($projectScope ?? null) instanceof \App\Data\Admin\ProjectScope && $projectScope->isEmpty)
                            <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-project-scope-empty>
                                {{ __('admin.projects.empty_scope_banner') }}
                            </div>
                        @endif
                        @yield('content')
                    </div>
                    @include('admin.partials.footer')
                </main>
            </div>
        </div>
        <x-admin.v3.dialogs :admin="$currentAdmin" :site-url="$uiV3['site_url'] ?? config('app.url')" />
        <x-admin.action-dialog />
        @include('admin.partials.welcome-modal')
        @include('admin.partials.ai-butler-drawer')
        @if (is_array($anonymousUsageTelemetryPayload ?? null))
            <script src="{{ asset('js/geoflow-pulse.js') }}" defer></script>
        @endif
        @stack('scripts')
    </body>
@else
    <body class="gf-admin-controls flex min-h-screen flex-col bg-gray-50">
        @include('admin.partials.header', [
            'adminBrandName' => $adminBrandName,
            'adminSiteName' => $adminSiteName ?? $adminBrandName,
            'pageTitle' => $pageTitle ?? '',
            'activeMenu' => $activeMenu ?? '',
            'projectScope' => $projectScope ?? null,
        ])
        <main class="mx-auto w-full max-w-7xl flex-1 py-6 sm:px-6 lg:px-8">
            @if ($errors->any())
                <div class="admin-flash-alert mb-4 bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative">
                    @foreach ($errors->all() as $err)<div>{{ $err }}</div>@endforeach
                </div>
            @endif
            @if (($projectScope ?? null) instanceof \App\Data\Admin\ProjectScope && $projectScope->isEmpty)
                <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-project-scope-empty>
                    {{ __('admin.projects.empty_scope_banner') }}
                </div>
            @endif
            @yield('content')
        </main>
        @include('admin.partials.footer')
        @include('admin.partials.legacy-runtime-config')
        <x-admin.action-dialog />
        @include('admin.partials.welcome-modal')
        @include('admin.partials.ai-butler-drawer')
        @vite('resources/js/app.js')
        @if (is_array($anonymousUsageTelemetryPayload ?? null))
            <script src="{{ asset('js/geoflow-pulse.js') }}" defer></script>
        @endif
        @stack('scripts')
    </body>
@endif
</html>
