@extends('admin.layouts.app')

@section('content')
    <div class="px-4 sm:px-0">
        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0">
                <h1 class="text-2xl font-bold text-gray-900">{{ __('admin.projects.page_title') }}</h1>
                <p class="mt-1 text-sm text-gray-600">{{ __('admin.projects.page_subtitle') }}</p>
            </div>
            @if ($canCreateProjects ?? $canManageProjects)
                <div class="flex flex-wrap items-center gap-3">
                    <a href="{{ route('admin.projects.create') }}" class="inline-flex min-h-10 items-center rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-blue-700">
                        <i data-lucide="folder-plus" class="mr-2 h-4 w-4"></i>
                        {{ __('admin.projects.create_action') }}
                    </a>
                </div>
            @endif
        </div>

        @if (session('message'))
            <div class="mb-6 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
                {{ session('message') }}
            </div>
        @endif

        <div class="mb-6 grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
            <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-200/80">
                <div class="flex items-center gap-3">
                    <span class="inline-flex h-10 w-10 items-center justify-center rounded-lg bg-blue-50 text-blue-600">
                        <i data-lucide="folder-kanban" class="h-5 w-5"></i>
                    </span>
                    <div>
                        <dt class="text-xs font-medium text-gray-500">{{ __('admin.projects.stats.total') }}</dt>
                        <dd class="text-xl font-semibold text-gray-900">{{ $stats['total_projects'] }}</dd>
                    </div>
                </div>
            </div>
            <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-200/80">
                <div class="flex items-center gap-3">
                    <span class="inline-flex h-10 w-10 items-center justify-center rounded-lg bg-emerald-50 text-emerald-600">
                        <i data-lucide="check-circle-2" class="h-5 w-5"></i>
                    </span>
                    <div>
                        <dt class="text-xs font-medium text-gray-500">{{ __('admin.projects.stats.active') }}</dt>
                        <dd class="text-xl font-semibold text-gray-900">{{ $stats['active_projects'] }}</dd>
                    </div>
                </div>
            </div>
            <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-200/80">
                <div class="flex items-center gap-3">
                    <span class="inline-flex h-10 w-10 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600">
                        <i data-lucide="globe" class="h-5 w-5"></i>
                    </span>
                    <div>
                        <dt class="text-xs font-medium text-gray-500">{{ __('admin.projects.stats.bound_sites') }}</dt>
                        <dd class="text-xl font-semibold text-gray-900">{{ $stats['bound_sites'] }}</dd>
                    </div>
                </div>
            </div>
            <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-200/80">
                <div class="flex items-center gap-3">
                    <span class="inline-flex h-10 w-10 items-center justify-center rounded-lg bg-violet-50 text-violet-600">
                        <i data-lucide="users" class="h-5 w-5"></i>
                    </span>
                    <div>
                        <dt class="text-xs font-medium text-gray-500">{{ __('admin.projects.stats.members') }}</dt>
                        <dd class="text-xl font-semibold text-gray-900">{{ $stats['assigned_members'] }}</dd>
                    </div>
                </div>
            </div>
        </div>

        <form method="GET" action="{{ route('admin.projects.index') }}" class="mb-6 flex flex-col gap-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-200/80 sm:flex-row sm:items-center">
            <div class="relative flex-1">
                <input
                    type="text"
                    name="search"
                    value="{{ $filters['search'] }}"
                    placeholder="{{ __('admin.projects.search_placeholder') }}"
                    class="block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500"
                >
            </div>
            <div class="w-full sm:w-44">
                <select name="status" class="block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                    <option value="all" @selected($filters['status'] === 'all')>{{ __('admin.projects.filter_status_all') }}</option>
                    <option value="active" @selected($filters['status'] === 'active')>{{ __('admin.projects.status_active') }}</option>
                    <option value="archived" @selected($filters['status'] === 'archived')>{{ __('admin.projects.status_archived') }}</option>
                </select>
            </div>
            <button type="submit" class="inline-flex min-h-10 items-center justify-center rounded-lg bg-gray-900 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800">
                {{ __('admin.button.search') }}
            </button>
        </form>

        @if ($projects->isEmpty())
            <div class="rounded-xl border border-dashed border-gray-300 bg-white px-6 py-12 text-center">
                <i data-lucide="folder-open" class="mx-auto h-10 w-10 text-gray-400"></i>
                <h2 class="mt-3 text-base font-semibold text-gray-900">{{ __('admin.projects.empty_title') }}</h2>
                <p class="mt-1 text-sm text-gray-500">
                    {{ ($canCreateProjects ?? $canManageProjects) ? __('admin.projects.empty_manage_hint') : __('admin.projects.empty_assigned_hint') }}
                </p>
                @if ($canCreateProjects ?? $canManageProjects)
                    <a href="{{ route('admin.projects.create') }}" class="mt-4 inline-flex min-h-10 items-center rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">
                        <i data-lucide="folder-plus" class="mr-2 h-4 w-4"></i>
                        {{ __('admin.projects.create_action') }}
                    </a>
                @endif
            </div>
        @else
            <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
                @foreach ($projects as $project)
                    @php
                        $summary = $project->primarySiteSummary();
                        $snap = $snapshots[$project->id] ?? [
                            'published_articles' => 0,
                            'today_views' => 0,
                            'pending_leads' => 0,
                            'total_leads' => 0,
                            'member_count' => 0,
                            'binding_count' => 0,
                        ];
                    @endphp
                    <article class="flex flex-col justify-between rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-200/80 transition hover:ring-blue-300">
                        <div>
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <a href="{{ route('admin.projects.show', ['project' => $project->id]) }}" class="truncate text-lg font-semibold text-gray-900 hover:text-blue-600">
                                            {{ $project->name }}
                                        </a>
                                        @if ($project->is_default)
                                            <span class="inline-flex rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-medium text-blue-800">{{ __('admin.projects.default_badge') }}</span>
                                        @endif
                                        @if ($project->status === 'active')
                                            <span class="inline-flex rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-medium text-green-800">{{ __('admin.projects.status_active') }}</span>
                                        @else
                                            <span class="inline-flex rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-700">{{ __('admin.projects.status_archived') }}</span>
                                        @endif
                                    </div>
                                    @if (! empty($project->client_name))
                                        <p class="mt-1 text-sm text-gray-600">{{ __('admin.projects.client_label', ['name' => $project->client_name]) }}</p>
                                    @endif
                                </div>
                                <span class="shrink-0 rounded-lg bg-gray-50 px-2.5 py-1 text-xs font-medium text-gray-600 ring-1 ring-inset ring-gray-200">
                                    {{ __('admin.projects.binding_count', ['count' => $snap['binding_count']]) }}
                                </span>
                            </div>

                            <div class="mt-3 flex flex-wrap items-center gap-2 text-xs text-gray-500">
                                <span class="inline-flex items-center gap-1 rounded-md bg-slate-50 px-2 py-1 text-slate-700 ring-1 ring-inset ring-slate-200/80">
                                    <i data-lucide="globe" class="h-3.5 w-3.5"></i>
                                    {{ $summary['label'] }}
                                </span>
                                @if (! empty($summary['url']))
                                    <a href="{{ $summary['url'] }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 text-blue-600 hover:underline">
                                        {{ __('admin.projects.visit_site') }}
                                        <i data-lucide="external-link" class="h-3 w-3"></i>
                                    </a>
                                @endif
                            </div>

                            @if (! empty($project->description))
                                <p class="mt-3 line-clamp-2 text-sm text-gray-600">{{ $project->description }}</p>
                            @endif

                            <dl class="mt-4 grid grid-cols-4 gap-2 rounded-lg bg-gray-50 p-3 text-center">
                                <div>
                                    <dt class="text-[11px] text-gray-500">{{ __('admin.projects.kpi_published') }}</dt>
                                    <dd class="mt-0.5 text-base font-semibold text-gray-900">{{ $snap['published_articles'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-[11px] text-gray-500">{{ __('admin.projects.kpi_today_views') }}</dt>
                                    <dd class="mt-0.5 text-base font-semibold text-gray-900">{{ $snap['today_views'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-[11px] text-gray-500">{{ __('admin.projects.kpi_leads') }}</dt>
                                    <dd class="mt-0.5 text-base font-semibold text-gray-900">{{ $snap['total_leads'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-[11px] text-gray-500">{{ __('admin.projects.kpi_members') }}</dt>
                                    <dd class="mt-0.5 text-base font-semibold text-gray-900">{{ $snap['member_count'] }}</dd>
                                </div>
                            </dl>
                        </div>

                        <div class="mt-4 flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 pt-4">
                            <div class="flex flex-wrap items-center gap-2">
                                <a href="{{ route('admin.analytics', ['project_id' => $project->id]) }}" class="inline-flex min-h-9 items-center rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-blue-700">
                                    <i data-lucide="chart-no-axes-combined" class="mr-1.5 h-3.5 w-3.5"></i>
                                    {{ __('admin.projects.open_data_center') }}
                                </a>
                                <a href="{{ route('admin.projects.show', ['project' => $project->id]) }}" class="inline-flex min-h-9 items-center rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50">
                                    {{ __('admin.projects.open_detail') }}
                                </a>
                            </div>
                            @if ($canManageProjects)
                                <a href="{{ route('admin.projects.edit', ['project' => $project->id]) }}" class="inline-flex min-h-9 items-center text-xs font-medium text-gray-600 hover:text-blue-600">
                                    <i data-lucide="settings-2" class="mr-1 h-3.5 w-3.5"></i>
                                    {{ __('admin.button.edit') }}
                                </a>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </div>
@endsection
