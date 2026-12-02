@props(['projectScope' => null])
@php
    $currentAdmin = auth('admin')->user();
    $scope = $projectScope instanceof \App\Data\Admin\ProjectScope ? $projectScope : null;
    $availableProjects = $scope?->availableProjects ?? collect();
    $selectedValue = $scope?->queryParamValue() ?? 'all';
    $baseQuery = collect(request()->query())->except(['project_id', 'page'])->all();
    $currentUrl = url()->current();
@endphp

@if ($scope !== null)
    @if ($scope->isEmpty)
        <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-project-scope-empty>
            {{ __('admin.projects.empty_scope_banner') }}
        </div>
    @else
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-white px-4 py-2.5 shadow-sm ring-1 ring-gray-200/80" data-project-switcher>
            <div class="flex flex-wrap items-center gap-2.5">
                <span class="inline-flex items-center gap-1.5 text-xs font-semibold text-gray-600">
                    <i data-lucide="folder-kanban" class="h-4 w-4 text-blue-600"></i>
                    {{ __('admin.projects.switcher_label') }}
                </span>
                <select
                    aria-label="{{ __('admin.projects.switcher_label') }}"
                    class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-900 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                    onchange="if (this.value) window.location.href = this.value"
                >
                    @if ($scope->canSelectAllOption)
                        <option value="{{ $currentUrl.'?'.http_build_query($baseQuery + ['project_id' => 'all']) }}" @selected($selectedValue === 'all')>
                            {{ __('admin.projects.switcher_all') }}
                        </option>
                    @elseif ($availableProjects->count() > 1)
                        <option value="{{ $currentUrl.'?'.http_build_query($baseQuery + ['project_id' => 'all']) }}" @selected($selectedValue === 'all')>
                            {{ __('admin.projects.switcher_my_all') }}
                        </option>
                    @endif
                    @foreach ($availableProjects as $projectOption)
                        <option value="{{ $currentUrl.'?'.http_build_query($baseQuery + ['project_id' => $projectOption->id]) }}" @selected($selectedValue === (string) $projectOption->id)>
                            {{ $projectOption->name }}@if(! empty($projectOption->client_name)) · {{ $projectOption->client_name }}@endif
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="flex items-center gap-3 text-xs text-gray-500">
                @if ($currentAdmin instanceof \App\Models\Admin && $currentAdmin->isClient())
                    <span class="inline-flex items-center rounded-full bg-violet-50 px-2.5 py-0.5 font-medium text-violet-700">
                        {{ __('admin.projects.client_readonly_notice') }}
                    </span>
                @endif
                @if ($scope->selectedProject instanceof \App\Models\Project)
                    <a href="{{ route('admin.projects.show', ['project' => $scope->selectedProject->id]) }}" class="font-medium text-blue-600 hover:underline">
                        {{ __('admin.projects.open_detail') }}
                    </a>
                @endif
            </div>
        </div>
    @endif
@endif
