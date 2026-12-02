@php
    $policy = is_array($policyData ?? null) ? $policyData : [];
    $alwaysEnabled = (bool) ($alwaysEnabled ?? false);
    $cityEnabled = $alwaysEnabled || (bool) old('city_subsite_enabled', $policy['enabled'] ?? false);
    $scopeMode = (string) old('city_scope_mode', $policy['scope_mode'] ?? 'all_online');
    $allowedLevels = array_map('intval', (array) old('city_allowed_levels', $policy['allowed_levels'] ?? [2]));
    $routingStrategy = (string) old('city_routing_strategy', $policy['routing_strategy'] ?? 'random_balanced');
    $targetsPerArticle = (int) old('city_targets_per_article', $policy['targets_per_article'] ?? 1);
    $localizationMode = (string) old('city_localization_mode', $policy['localization_mode'] ?? 'as_is');
    $titleTemplate = (string) old('city_title_template', $policy['title_template'] ?? '{city_short}{title}');
    $dailyLimit = old('city_daily_limit_per_subsite', $policy['daily_limit_per_subsite'] ?? '');
    $selectedAdcodes = (array) old('city_region_adcodes', $policy['region_adcodes'] ?? []);
    $selectedLabels = (array) ($policy['region_labels'] ?? []);
    $broadcastWarnThreshold = (int) config('geoflow.city_subsites.broadcast_warning_threshold', 50);
    $onlineCount = (int) ($onlineCitySubsitesCount ?? 0);
@endphp

<div class="mt-6 rounded-xl border border-blue-100 bg-blue-50/30 p-5" data-city-task-policy data-broadcast-threshold="{{ $broadcastWarnThreshold }}" data-online-count="{{ $onlineCount }}">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <h4 class="text-sm font-semibold text-gray-900">城市分站分发与同步策略</h4>
                <span class="rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-medium text-blue-700 tabular-nums">
                    当前活跃分站 {{ $onlineCount }} 个
                </span>
            </div>
            <p class="mt-1 text-xs text-gray-600">
                勾选后，任务内容将按所选省/市/县范围与路由策略自动更新到城市分站；按省份勾选时，后续每日新上线的分站会自动纳入范围。
            </p>
        </div>
        @if (! $alwaysEnabled)
            <label class="inline-flex cursor-pointer items-center gap-2.5 rounded-lg border border-blue-200 bg-white px-3 py-2 text-sm font-medium text-gray-800">
                <input type="checkbox" name="city_subsite_enabled" value="1" @checked($cityEnabled) data-city-policy-toggle class="h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                <span>启用城市分站分发</span>
            </label>
        @else
            <input type="hidden" name="city_subsite_enabled" value="1">
        @endif
    </div>

    <div @class(['mt-5 space-y-5', 'hidden' => ! $cityEnabled]) data-city-policy-body>
        {{-- 目标范围 --}}
        <fieldset>
            <legend class="text-xs font-semibold uppercase tracking-wide text-gray-600">目标城市分站范围</legend>
            <div class="mt-2.5 grid grid-cols-1 gap-3 md:grid-cols-3">
                <label class="flex cursor-pointer gap-2.5 rounded-lg border border-gray-200 bg-white p-3 text-sm has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/50">
                    <input type="radio" name="city_scope_mode" value="all_online" @checked($scopeMode === 'all_online') data-city-scope-radio class="mt-0.5 h-4 w-4 border-gray-300 text-blue-600">
                    <span>
                        <span class="block font-medium text-gray-900">全部已上线城市分站</span>
                        <span class="block text-xs text-gray-500">动态覆盖所有在线与预热分站</span>
                    </span>
                </label>
                <label class="flex cursor-pointer gap-2.5 rounded-lg border border-gray-200 bg-white p-3 text-sm has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/50">
                    <input type="radio" name="city_scope_mode" value="by_level" @checked($scopeMode === 'by_level') data-city-scope-radio class="mt-0.5 h-4 w-4 border-gray-300 text-blue-600">
                    <span>
                        <span class="block font-medium text-gray-900">按行政级别筛选</span>
                        <span class="block text-xs text-gray-500">仅地级市，或含县级市/区县</span>
                    </span>
                </label>
                <label class="flex cursor-pointer gap-2.5 rounded-lg border border-gray-200 bg-white p-3 text-sm has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/50">
                    <input type="radio" name="city_scope_mode" value="selected_regions" @checked($scopeMode === 'selected_regions') data-city-scope-radio class="mt-0.5 h-4 w-4 border-gray-300 text-blue-600">
                    <span>
                        <span class="block font-medium text-gray-900">按省 / 市 / 县自由勾选</span>
                        <span class="block text-xs text-gray-500">支持单选或多选任意省市县组合</span>
                    </span>
                </label>
            </div>
        </fieldset>

        {{-- 按级别选项 --}}
        <div @class(['flex flex-wrap gap-4 rounded-lg border border-gray-200 bg-white p-3.5 text-sm', 'hidden' => $scopeMode !== 'by_level']) data-city-scope-panel="by_level">
            <label class="inline-flex cursor-pointer items-center gap-2">
                <input type="checkbox" name="city_allowed_levels[]" value="2" @checked(in_array(2, $allowedLevels, true)) class="h-4 w-4 rounded border-gray-300 text-blue-600">
                <span>地级市 / 直辖市</span>
            </label>
            <label class="inline-flex cursor-pointer items-center gap-2">
                <input type="checkbox" name="city_allowed_levels[]" value="3" @checked(in_array(3, $allowedLevels, true)) class="h-4 w-4 rounded border-gray-300 text-blue-600">
                <span>县级市 / 县 / 市辖区</span>
            </label>
        </div>

        {{-- 按省市县级联多选 --}}
        <div @class(['space-y-2', 'hidden' => $scopeMode !== 'selected_regions']) data-city-scope-panel="selected_regions">
            <x-admin.city-region-picker
                id="task-city-region-picker"
                input-name="city_region_adcodes[]"
                :selected-adcodes="$selectedAdcodes"
                :selected-labels="$selectedLabels"
                :only-active-subsites="false"
            />
            @error('city_region_adcodes')
                <p class="text-xs text-red-600">{{ $message }}</p>
            @enderror
        </div>

        {{-- 更新路由模式 --}}
        <fieldset>
            <legend class="text-xs font-semibold uppercase tracking-wide text-gray-600">分站内容更新模式</legend>
            <div class="mt-2.5 grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-5">
                @foreach ([
                    'random_balanced' => ['title' => '随机均衡（推荐）', 'desc' => '优先随机分配给文章最少的分站'],
                    'random' => ['title' => '随机更新', 'desc' => '从目标城市中纯随机抽取更新'],
                    'round_robin' => ['title' => '顺序轮询', 'desc' => '按省市县顺序依次轮流更新'],
                    'city_matched' => ['title' => '地名智能匹配', 'desc' => '按标题/关键词识别城市精准投放'],
                    'broadcast_selected' => ['title' => '广播到所选全部', 'desc' => '同时同步到目标范围内所有分站'],
                ] as $sKey => $sInfo)
                    <label class="flex cursor-pointer gap-2 rounded-lg border border-gray-200 bg-white p-3 text-xs has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/50">
                        <input type="radio" name="city_routing_strategy" value="{{ $sKey }}" @checked($routingStrategy === $sKey) data-city-routing-radio class="mt-0.5 h-3.5 w-3.5 border-gray-300 text-blue-600">
                        <span>
                            <span class="block text-sm font-medium text-gray-900">{{ $sInfo['title'] }}</span>
                            <span class="mt-0.5 block text-gray-500">{{ $sInfo['desc'] }}</span>
                        </span>
                    </label>
                @endforeach
            </div>
        </fieldset>

        {{-- 广播 > 50 站 SEO 风险提示 --}}
        <div data-city-broadcast-warning class="hidden rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-xs text-amber-900">
            <strong>SEO 重复内容风险提示：</strong>当前选择「广播到所选全部城市分站」，当覆盖城市超过 {{ $broadcastWarnThreshold }} 个时，多站发布完全相同的原文可能触发搜索引擎重复内容降权。建议开启下方「标题城市变量模板」，或改用「随机均衡 / 顺序轮询」模式（仍允许保存执行）。
        </div>

        {{-- 配额与本地化选项 --}}
        <div class="grid grid-cols-1 gap-4 md:grid-cols-4">
            <div>
                <label class="block text-xs font-medium text-gray-700">每篇文章投放分站数</label>
                <input type="number" name="city_targets_per_article" min="1" max="50" value="{{ $targetsPerArticle }}" class="mt-1 block w-full rounded-md border-gray-300 bg-white px-3 py-2 text-sm shadow-sm">
                <p class="mt-1 text-[11px] text-gray-500">广播模式下自动忽略此项</p>
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-700">单分站每日更新上限（可选）</label>
                <input type="number" name="city_daily_limit_per_subsite" min="1" max="1000" value="{{ $dailyLimit }}" placeholder="不限" class="mt-1 block w-full rounded-md border-gray-300 bg-white px-3 py-2 text-sm shadow-sm">
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-700">分站标题本地化策略</label>
                <select name="city_localization_mode" class="mt-1 block w-full rounded-md border-gray-300 bg-white pl-3 py-2 text-sm shadow-sm">
                    <option value="as_is" @selected($localizationMode === 'as_is')>保持原文标题</option>
                    <option value="title_template" @selected($localizationMode === 'title_template')>自动套用城市标题模板</option>
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-700">分站标题模板</label>
                <input name="city_title_template" value="{{ $titleTemplate }}" placeholder="{city_short}{title}" class="mt-1 block w-full rounded-md border-gray-300 bg-white px-3 py-2 text-sm shadow-sm">
            </div>
        </div>
    </div>
</div>

@once
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-city-task-policy]').forEach((box) => {
        const toggle = box.querySelector('[data-city-policy-toggle]');
        const body = box.querySelector('[data-city-policy-body]');
        const scopeRadios = box.querySelectorAll('[data-city-scope-radio]');
        const routingRadios = box.querySelectorAll('[data-city-routing-radio]');
        const warning = box.querySelector('[data-city-broadcast-warning]');
        const threshold = Number(box.dataset.broadcastThreshold || 50);
        const onlineCount = Number(box.dataset.onlineCount || 0);

        const syncVisibility = () => {
            if (toggle && body) {
                body.classList.toggle('hidden', !toggle.checked);
            }
            const activeScope = box.querySelector('[data-city-scope-radio]:checked')?.value || 'all_online';
            box.querySelectorAll('[data-city-scope-panel]').forEach((panel) => {
                panel.classList.toggle('hidden', panel.dataset.cityScopePanel !== activeScope);
            });
            const activeRouting = box.querySelector('[data-city-routing-radio]:checked')?.value || 'random_balanced';
            const pickerCount = box.querySelectorAll('input[name="city_region_adcodes[]"]').length;
            const likelyMany = activeScope === 'all_online' ? onlineCount > threshold : (activeScope === 'by_level' ? onlineCount > threshold : pickerCount > threshold);
            if (warning) {
                warning.classList.toggle('hidden', !(activeRouting === 'broadcast_selected' && (likelyMany || onlineCount === 0)));
            }
        };

        toggle?.addEventListener('change', syncVisibility);
        scopeRadios.forEach((r) => r.addEventListener('change', syncVisibility));
        routingRadios.forEach((r) => r.addEventListener('change', syncVisibility));
        box.addEventListener('city-picker:change', syncVisibility);
        syncVisibility();
    });
});
</script>
@endpush
@endonce
