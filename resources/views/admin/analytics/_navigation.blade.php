@php
    $currentAdmin = auth('admin')->user();
    $analyticsNavigation = [
        ['key' => 'overview', 'route' => 'admin.analytics', 'tone' => 'bg-blue-600'],
    ];
    if ($currentAdmin instanceof \App\Models\Admin && $currentAdmin->hasPermission('dashboard.view')) {
        $analyticsNavigation[] = ['key' => 'operations', 'route' => 'admin.dashboard', 'tone' => 'bg-slate-600'];
    }
    $analyticsNavigation[] = ['key' => 'content', 'route' => 'admin.analytics.content', 'tone' => 'bg-emerald-500'];
    $analyticsNavigation[] = ['key' => 'traffic', 'route' => 'admin.analytics.traffic', 'tone' => 'bg-cyan-500'];
    $analyticsNavigation[] = ['key' => 'ai_visibility', 'route' => 'admin.analytics.ai-visibility', 'tone' => 'bg-violet-500'];
    $analyticsNavigation[] = ['key' => 'leads', 'route' => 'admin.analytics.leads', 'tone' => 'bg-amber-500'];
    if ($currentAdmin instanceof \App\Models\Admin && $currentAdmin->canManageProtectedWorkflows()) {
        $analyticsNavigation[] = ['key' => 'distribution', 'route' => 'admin.analytics.distribution', 'tone' => 'bg-slate-600'];
    }
    $projectQuery = isset($projectScope) && $projectScope instanceof \App\Data\Admin\ProjectScope && $projectScope->selectedProjectId() !== null
        ? ['project_id' => $projectScope->selectedProjectId()]
        : [];
@endphp

@if (isset($projectScope) && $projectScope instanceof \App\Data\Admin\ProjectScope)
    <div class="mt-4">
        <x-admin.project-switcher :project-scope="$projectScope" />
    </div>
@endif

<nav data-analytics-navigation class="{{ $analyticsNavigationClass ?? 'mt-6' }} overflow-x-auto" aria-label="{{ __('admin.analytics.navigation.label') }}">
    <div class="flex min-w-max gap-6">
        @foreach ($analyticsNavigation as $item)
            @php $isCurrent = ($analyticsPage ?? 'overview') === $item['key'] || (($analyticsPage ?? '') === 'ai-visibility' && $item['key'] === 'ai_visibility'); @endphp
            <a href="{{ route($item['route'], $projectQuery) }}" @if ($isCurrent) aria-current="page" @endif class="relative inline-flex min-h-10 items-center gap-2 border-b-2 px-0.5 pb-2 text-sm font-semibold transition duration-[120ms] motion-reduce:transition-none {{ $isCurrent ? 'border-blue-600 text-gray-950' : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-800' }}">
                <span class="h-2 w-2 rounded-full {{ $item['tone'] }}"></span>
                {{ __('admin.analytics.navigation.'.$item['key']) }}
            </a>
        @endforeach
    </div>
</nav>
