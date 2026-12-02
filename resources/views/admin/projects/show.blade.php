@extends('admin.layouts.app')

@section('content')
    <div class="px-4 sm:px-0">
        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div class="flex items-start gap-3">
                <a href="{{ route('admin.projects.index') }}" aria-label="{{ __('admin.common.back') }}" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-white text-gray-500 shadow ring-1 ring-gray-200 hover:bg-gray-50 hover:text-gray-800">
                    <i data-lucide="arrow-left" class="h-5 w-5"></i>
                </a>
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-2xl font-bold text-gray-900">{{ $project->name }}</h1>
                        @if ($project->is_default)
                            <span class="inline-flex rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-medium text-blue-800">{{ __('admin.projects.default_badge') }}</span>
                        @endif
                        <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium {{ $project->status === 'active' ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-700' }}">
                            {{ $project->status === 'active' ? __('admin.projects.status_active') : __('admin.projects.status_archived') }}
                        </span>
                    </div>
                    @if (! empty($project->client_name))
                        <p class="mt-1 text-sm text-gray-600">{{ __('admin.projects.client_label', ['name' => $project->client_name]) }}</p>
                    @endif
                    @if (! empty($project->description))
                        <p class="mt-1 text-sm text-gray-500">{{ $project->description }}</p>
                    @endif
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ route('admin.analytics', ['project_id' => $project->id]) }}" class="inline-flex min-h-10 items-center rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-blue-700">
                    <i data-lucide="chart-no-axes-combined" class="mr-2 h-4 w-4"></i>
                    {{ __('admin.projects.open_data_center') }}
                </a>
                <a href="{{ route('admin.articles.index', ['project_id' => $project->id]) }}" class="inline-flex min-h-10 items-center rounded-lg border border-gray-300 bg-white px-3.5 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    {{ __('admin.projects.open_articles') }}
                </a>
                <a href="{{ route('admin.leads.index', ['project_id' => $project->id]) }}" class="inline-flex min-h-10 items-center rounded-lg border border-gray-300 bg-white px-3.5 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    {{ __('admin.projects.open_leads') }}
                </a>
                @if ($canManageProject)
                    <a href="{{ route('admin.projects.edit', ['project' => $project->id]) }}" class="inline-flex min-h-10 items-center rounded-lg border border-gray-300 bg-white px-3.5 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                        <i data-lucide="settings-2" class="mr-1.5 h-4 w-4"></i>
                        {{ __('admin.button.edit') }}
                    </a>
                    @unless ($project->is_default)
                        <form method="POST" action="{{ route('admin.projects.toggle-status', ['project' => $project->id]) }}" class="inline">
                            @csrf
                            <input type="hidden" name="next_status" value="{{ $project->status === 'active' ? 'archived' : 'active' }}">
                            <button type="submit" class="inline-flex min-h-10 items-center rounded-lg border border-gray-300 bg-white px-3.5 py-2 text-sm font-medium {{ $project->status === 'active' ? 'text-amber-700 hover:bg-amber-50' : 'text-green-700 hover:bg-green-50' }}">
                                {{ $project->status === 'active' ? __('admin.projects.action_archive') : __('admin.projects.action_restore') }}
                            </button>
                        </form>
                    @endunless
                @endif
            </div>
        </div>

        @if (session('message'))
            <div class="mb-6 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
                {{ session('message') }}
            </div>
        @endif

        <div class="mb-6 grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
            <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-200/80">
                <dt class="text-xs font-medium text-gray-500">{{ __('admin.projects.kpi_published') }}</dt>
                <dd class="mt-1 text-2xl font-semibold text-gray-900">{{ $snapshot['published_articles'] }}</dd>
            </div>
            <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-200/80">
                <dt class="text-xs font-medium text-gray-500">{{ __('admin.projects.kpi_today_views') }}</dt>
                <dd class="mt-1 text-2xl font-semibold text-gray-900">{{ $snapshot['today_views'] }}</dd>
            </div>
            <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-200/80">
                <dt class="text-xs font-medium text-gray-500">{{ __('admin.projects.kpi_pending_leads') }}</dt>
                <dd class="mt-1 text-2xl font-semibold text-gray-900">{{ $snapshot['pending_leads'] }} <span class="text-sm font-normal text-gray-400">/ {{ $snapshot['total_leads'] }}</span></dd>
            </div>
            <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-200/80">
                <dt class="text-xs font-medium text-gray-500">{{ __('admin.projects.kpi_members') }}</dt>
                <dd class="mt-1 text-2xl font-semibold text-gray-900">{{ $snapshot['member_count'] }}</dd>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <section class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-200/80">
                <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                    <h2 class="text-base font-semibold text-gray-900">{{ __('admin.projects.bound_sites_title') }}</h2>
                    @if ($canManageProject)
                        <a href="{{ route('admin.projects.edit', ['project' => $project->id]) }}" class="text-xs font-medium text-blue-600 hover:underline">{{ __('admin.projects.manage_bindings') }}</a>
                    @endif
                </div>
                <ul class="mt-4 divide-y divide-gray-100">
                    @forelse ($project->siteBindings as $binding)
                        <li class="flex items-center justify-between gap-3 py-3">
                            <div class="min-w-0">
                                @if ($binding->binding_type === 'primary')
                                    <div class="text-sm font-medium text-gray-900">{{ __('admin.projects.binding_primary_site') }}</div>
                                    <div class="text-xs text-gray-500">{{ config('geoflow.site_url', config('app.url')) }}</div>
                                @elseif ($binding->binding_type === 'hosted_site')
                                    <div class="text-sm font-medium text-gray-900">{{ $binding->channel?->name ?? __('admin.projects.binding_hosted_site') }}</div>
                                    <div class="text-xs text-gray-500">{{ $binding->hostedSiteProfile?->hostname ?: $binding->channel?->domain }}</div>
                                @else
                                    <div class="text-sm font-medium text-gray-900">{{ $binding->channel?->name ?? __('admin.projects.binding_channel') }}</div>
                                    <div class="text-xs text-gray-500">{{ $binding->channel?->domain ?: $binding->channel?->endpoint_url }}</div>
                                @endif
                            </div>
                            <span class="shrink-0 rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-700">
                                {{ __('admin.projects.binding_type_'.$binding->binding_type) }}
                            </span>
                        </li>
                    @empty
                        <li class="py-6 text-center text-sm text-gray-500">{{ __('admin.projects.binding_unbound') }}</li>
                    @endforelse
                </ul>
            </section>

            <section class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-200/80">
                <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                    <h2 class="text-base font-semibold text-gray-900">{{ __('admin.projects.members_title') }}</h2>
                    <span class="text-xs text-gray-500">{{ __('admin.projects.members_count_label', ['count' => $project->members->count()]) }}</span>
                </div>

                <ul class="mt-4 divide-y divide-gray-100">
                    @forelse ($project->members as $member)
                        @php($memberAdmin = $member->admin)
                        <li class="flex flex-wrap items-center justify-between gap-3 py-3">
                            <div class="min-w-0">
                                <div class="flex items-center gap-2">
                                    <span class="text-sm font-medium text-gray-900">{{ $memberAdmin?->name ?? '#'.$member->admin_id }}</span>
                                    @if ($memberAdmin)
                                        <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium {{ $memberAdmin->adminRole()->badgeClasses() }}">{{ $memberAdmin->roleLabel() }}</span>
                                    @endif
                                </div>
                                <div class="text-xs text-gray-500">{{ $memberAdmin?->username }} · {{ $member->can_export_leads ? __('admin.projects.can_export_leads_on') : __('admin.projects.can_export_leads_off') }}</div>
                            </div>
                            @if ($canManageMembers)
                                <div class="flex items-center gap-2">
                                    <form method="POST" action="{{ route('admin.projects.members.update', ['project' => $project->id, 'member' => $member->id]) }}">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="can_export_leads" value="{{ $member->can_export_leads ? '0' : '1' }}">
                                        <button type="submit" class="rounded-md border border-gray-200 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50">
                                            {{ $member->can_export_leads ? __('admin.projects.disable_lead_export') : __('admin.projects.enable_lead_export') }}
                                        </button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.projects.members.destroy', ['project' => $project->id, 'member' => $member->id]) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="rounded-md border border-red-200 px-2.5 py-1 text-xs font-medium text-red-600 hover:bg-red-50">
                                            {{ __('admin.projects.remove_member') }}
                                        </button>
                                    </form>
                                </div>
                            @endif
                        </li>
                    @empty
                        <li class="py-5 text-center text-sm text-gray-500">{{ __('admin.projects.no_members_yet') }}</li>
                    @endforelse
                </ul>

                @if ($canManageMembers)
                    @if ($candidateMembers->isNotEmpty())
                        <form method="POST" action="{{ route('admin.projects.members.store', ['project' => $project->id]) }}" class="mt-4 flex flex-wrap items-center gap-2 border-t border-gray-100 pt-4">
                            @csrf
                            <select name="admin_id" required class="min-w-0 flex-1 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                                <option value="">{{ __('admin.projects.select_member_placeholder') }}</option>
                                @foreach ($candidateMembers as $candidate)
                                    <option value="{{ $candidate->id }}">{{ $candidate->name }} ({{ $candidate->username }} · {{ $candidate->roleLabel() }})</option>
                                @endforeach
                            </select>
                            <input type="hidden" name="can_export_leads" value="0">
                            <label class="inline-flex items-center gap-1.5 text-xs text-gray-600">
                                <input type="checkbox" name="can_export_leads" value="1" checked class="h-4 w-4 rounded border border-gray-300 text-blue-600">
                                {{ __('admin.projects.allow_lead_export') }}
                            </label>
                            <button type="submit" class="inline-flex min-h-9 items-center rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-blue-700">
                                {{ __('admin.projects.add_member_submit') }}
                            </button>
                        </form>
                    @endif

                    <details class="mt-4 rounded-lg border border-gray-200 bg-gray-50/70 p-3.5">
                        <summary class="gf-disclosure cursor-pointer text-xs font-semibold text-gray-800">
                            {{ __('admin.projects.quick_client_title') }}
                        </summary>
                        <p class="mt-1.5 text-xs text-gray-500">{{ __('admin.projects.quick_client_help') }}</p>
                        <form method="POST" action="{{ route('admin.projects.members.quick-client', ['project' => $project->id]) }}" class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                            @csrf
                            <input type="text" name="username" required placeholder="{{ __('admin.admin_users.field_username') }}" class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm">
                            <input type="text" name="display_name" placeholder="{{ __('admin.admin_users.field_display_name') }}" class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm">
                            <input type="email" name="email" placeholder="{{ __('admin.admin_users.field_email') }}" class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm sm:col-span-2">
                            <input type="password" name="password" required minlength="8" placeholder="{{ __('admin.admin_users.field_password') }}" class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm">
                            <input type="password" name="confirm_password" required minlength="8" placeholder="{{ __('admin.admin_users.field_confirm_password') }}" class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm">
                            <div class="flex items-center justify-between sm:col-span-2">
                                <input type="hidden" name="can_export_leads" value="0">
                                <label class="inline-flex items-center gap-1.5 text-xs text-gray-600">
                                    <input type="checkbox" name="can_export_leads" value="1" checked class="h-4 w-4 rounded border border-gray-300 text-blue-600">
                                    {{ __('admin.projects.allow_lead_export') }}
                                </label>
                                <button type="submit" class="inline-flex min-h-9 items-center rounded-lg bg-gray-900 px-3.5 py-1.5 text-xs font-medium text-white hover:bg-gray-800">
                                    {{ __('admin.projects.quick_client_submit') }}
                                </button>
                            </div>
                        </form>
                    </details>
                @endif
            </section>
        </div>

        <div class="mt-6 grid grid-cols-1 gap-6 lg:grid-cols-2">
            <section class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-200/80">
                <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                    <h2 class="text-base font-semibold text-gray-900">{{ __('admin.projects.recent_articles_title') }}</h2>
                    <a href="{{ route('admin.articles.index', ['project_id' => $project->id]) }}" class="text-xs font-medium text-blue-600 hover:underline">{{ __('admin.projects.view_all') }}</a>
                </div>
                <ul class="mt-3 divide-y divide-gray-100">
                    @forelse ($recentArticles as $article)
                        <li class="flex items-center justify-between gap-3 py-2.5 text-sm">
                            <span class="truncate text-gray-900">{{ $article->title }}</span>
                            <span class="shrink-0 text-xs text-gray-400">{{ ($article->published_at ?? $article->created_at)?->format('Y-m-d') }}</span>
                        </li>
                    @empty
                        <li class="py-5 text-center text-sm text-gray-500">{{ __('admin.projects.no_recent_articles') }}</li>
                    @endforelse
                </ul>
            </section>

            <section class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-gray-200/80">
                <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                    <h2 class="text-base font-semibold text-gray-900">{{ __('admin.projects.recent_leads_title') }}</h2>
                    <a href="{{ route('admin.leads.index', ['project_id' => $project->id]) }}" class="text-xs font-medium text-blue-600 hover:underline">{{ __('admin.projects.view_all') }}</a>
                </div>
                <ul class="mt-3 divide-y divide-gray-100">
                    @forelse ($recentLeads as $lead)
                        <li class="flex items-center justify-between gap-3 py-2.5 text-sm">
                            <a href="{{ route('admin.leads.show', ['submissionId' => $lead->id]) }}" class="truncate text-gray-900 hover:text-blue-600">
                                #{{ $lead->id }} · {{ $lead->form?->name ?? __('admin.leads.deleted_form') }}
                            </a>
                            <span class="shrink-0 text-xs text-gray-400">{{ $lead->created_at?->format('Y-m-d H:i') }}</span>
                        </li>
                    @empty
                        <li class="py-5 text-center text-sm text-gray-500">{{ __('admin.projects.no_recent_leads') }}</li>
                    @endforelse
                </ul>
            </section>
        </div>
    </div>
@endsection
