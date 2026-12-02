@props([
    'projectScope' => null,
    'variant' => 'topbar',
])
@php
    $scope = $projectScope instanceof \App\Data\Admin\ProjectScope ? $projectScope : null;
    $availableProjects = $scope?->availableProjects ?? collect();
    $selectedValue = $scope?->queryParamValue() ?? 'all';
    $baseQuery = collect(request()->query())->except(['project_id', 'page'])->all();
    $currentUrl = url()->current();
    $isLegacy = $variant === 'legacy';
@endphp

@if ($scope !== null && ! $scope->isEmpty)
    @if ($isLegacy)
        <div class="inline-flex max-w-[14rem] items-center rounded-lg border border-gray-300 bg-white px-2.5 py-1 shadow-xs transition-colors hover:border-gray-400 hover:bg-gray-50 focus-within:border-blue-500 focus-within:bg-white focus-within:ring-2 focus-within:ring-blue-500/20" data-project-switcher>
            <i data-lucide="folder-kanban" class="mr-1.5 h-4 w-4 shrink-0 text-blue-600" aria-hidden="true"></i>
            <select
                aria-label="{{ __('admin.projects.switcher_label') }}"
                title="{{ __('admin.projects.switcher_label') }}"
                class="admin-locale-select min-w-0 max-w-full cursor-pointer appearance-none bg-transparent py-0.5 text-sm font-medium text-gray-800 outline-none"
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
    @else
        <div class="gf-project-switcher" data-project-switcher>
            <span class="gf-project-switcher__icon" aria-hidden="true">
                <i data-lucide="folder-kanban"></i>
            </span>
            <select
                aria-label="{{ __('admin.projects.switcher_label') }}"
                title="{{ __('admin.projects.switcher_label') }}"
                class="gf-project-switcher__select"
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
    @endif
@endif
