@extends('admin.layouts.app')

@section('content')
    <div class="space-y-6 px-4 sm:px-0">
        <header class="flex flex-col gap-5 lg:flex-row lg:items-center lg:justify-between">
            <div class="min-w-0 flex-1">
                <div class="sr-only">
                    <h1>{{ __('admin_pages.city_subsites') }}</h1>
                    <p>基于主站核心域名泛解析，按中国省/市/县三级行政区划自动建设与运营城市分站矩阵。</p>
                </div>
                <x-admin.v3.distribution-subnav active="city-subsites" />
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-2 lg:justify-end">
                <a href="{{ route('admin.distribution.city-subsites.settings') }}"
                   class="inline-flex min-h-10 items-center gap-2 rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50">
                    <i data-lucide="settings-2" class="h-4 w-4"></i>
                    分站规则与泛解析设置
                </a>
                <button type="button" data-city-bind-open
                        class="inline-flex min-h-10 items-center gap-2 rounded-md border border-blue-600 bg-blue-600 px-4 text-sm font-medium text-white transition hover:bg-blue-700">
                    <i data-lucide="map-pinned" class="h-4 w-4"></i>
                    勾选绑定城市
                </button>
            </div>
        </header>

        @if (session('message'))
            <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                {{ session('message') }}
            </div>
        @endif

        <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
            <div class="rounded-lg border border-gray-200 bg-white p-5 shadow-xs">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs font-medium text-gray-500">泛解析根域名</span>
                    <span @class([
                        'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium',
                        'bg-emerald-50 text-emerald-700' => $config->enabled,
                        'bg-amber-50 text-amber-700' => ! $config->enabled,
                    ])>
                        {{ $config->enabled ? '已启用' : '未启用' }}
                    </span>
                </div>
                <div class="mt-2 truncate text-lg font-semibold text-gray-900">*.{{ $config->root_domain }}</div>
                <div class="mt-1 text-xs text-gray-500">
                    模板：{{ $config->theme_mode === 'custom' && $config->template_key ? $config->template_key : '跟随主站当前模板' }}
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-5 shadow-xs">
                <div class="text-xs font-medium text-gray-500">城市分站规模</div>
                <div class="mt-2 flex items-baseline gap-2">
                    <span class="text-2xl font-semibold tabular-nums text-emerald-700">{{ $stats['online'] }}</span>
                    <span class="text-xs text-gray-500">已上线 / 共绑定 {{ $stats['total'] }} 站</span>
                </div>
                <div class="mt-1 text-xs text-gray-500 tabular-nums">
                    待上线 {{ $stats['planned'] }} · 预热 {{ $stats['warming'] }} · 暂停 {{ $stats['paused'] }} · 下线 {{ $stats['offline'] }}
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-5 shadow-xs">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs font-medium text-gray-500">自动上线节奏</span>
                    <form method="POST" action="{{ route('admin.distribution.city-subsites.rollout.run') }}">
                        @csrf
                        <input type="hidden" name="action" value="toggle_pause">
                        <button type="submit" class="text-xs font-medium text-blue-600 hover:text-blue-800">
                            {{ $config->rollout_paused ? '恢复调度' : '暂停调度' }}
                        </button>
                    </form>
                </div>
                <div class="mt-2 text-lg font-semibold text-gray-900">
                    @if ($config->rollout_mode === 'immediate')
                        一次性全部上线
                    @elseif ($config->rollout_mode === 'daily_batch')
                        每日 {{ $config->daily_rollout_limit }} 个城市
                    @else
                        仅手动控制
                    @endif
                </div>
                <div class="mt-1 text-xs text-gray-500">
                    @if ($config->rollout_paused)
                        <span class="text-amber-700">自动上线已暂停</span>
                    @elseif ($estimatedRemainingDays > 0)
                        待上线 {{ $stats['planned'] }} 站 · 预计还需 {{ $estimatedRemainingDays }} 天
                    @else
                        暂无待上线排期
                    @endif
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-5 shadow-xs">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs font-medium text-gray-500">分站内容资产</span>
                    <a href="{{ route('admin.subsite-contents.index') }}" class="text-xs font-medium text-blue-600 hover:text-blue-800">管理内容</a>
                </div>
                <div class="mt-2 flex items-baseline gap-3 tabular-nums">
                    <span class="text-2xl font-semibold text-gray-900">{{ $stats['articles'] }}</span>
                    <span class="text-xs text-gray-500">分站文章 · {{ $stats['topics'] }} 分站专题</span>
                </div>
                @if ($stats['planned'] > 0)
                    <form method="POST" action="{{ route('admin.distribution.city-subsites.rollout.run') }}" class="mt-2">
                        @csrf
                        <input type="hidden" name="action" value="launch_batch">
                        <button type="submit" class="inline-flex items-center gap-1 text-xs font-semibold text-blue-600 hover:text-blue-800">
                            <i data-lucide="play" class="h-3.5 w-3.5"></i>
                            立即上线一批（最多 {{ $config->daily_rollout_limit }} 站）
                        </button>
                    </form>
                @else
                    <div class="mt-1 text-xs text-gray-500">内置中国库：{{ $regionSummary['prefecture_mainland'] }} 地级市 / {{ $regionSummary['total_selectable'] }} 市县区</div>
                @endif
            </div>
        </div>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-xs">
            <form method="GET" class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-6">
                <div>
                    <label for="filter-province" class="block text-xs font-medium text-gray-600">省份</label>
                    <select id="filter-province" name="province" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                        <option value="">全部省份</option>
                        @foreach ($provinces as $prov)
                            <option value="{{ $prov->adcode }}" @selected($filters['province'] === $prov->adcode)>
                                {{ $prov->name }}{{ $prov->is_hk_mo_tw ? ' (港澳台)' : '' }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="filter-city" class="block text-xs font-medium text-gray-600">地级市</label>
                    <select id="filter-city" name="city" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                        <option value="">全部地级市</option>
                        @foreach ($filterCities as $c)
                            <option value="{{ $c->adcode }}" @selected($filters['city'] === $c->adcode)>{{ $c->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="filter-level" class="block text-xs font-medium text-gray-600">行政级别</label>
                    <select id="filter-level" name="level" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                        <option value="">全部级别</option>
                        <option value="2" @selected($filters['level'] === '2')>地级市 / 直辖市</option>
                        <option value="3" @selected($filters['level'] === '3')>县级市 / 县 / 市辖区</option>
                    </select>
                </div>
                <div>
                    <label for="filter-status" class="block text-xs font-medium text-gray-600">上线状态</label>
                    <select id="filter-status" name="status" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                        <option value="">全部状态</option>
                        <option value="online" @selected($filters['status'] === 'online')>已上线</option>
                        <option value="warming" @selected($filters['status'] === 'warming')>预热中</option>
                        <option value="planned" @selected($filters['status'] === 'planned')>待上线</option>
                        <option value="paused" @selected($filters['status'] === 'paused')>暂停更新</option>
                        <option value="offline" @selected($filters['status'] === 'offline')>已下线</option>
                    </select>
                </div>
                <div>
                    <label for="filter-search" class="block text-xs font-medium text-gray-600">关键词 / 拼音 / 域名</label>
                    <input id="filter-search" name="search" value="{{ $filters['search'] }}" placeholder="如 苏州 / kunshan" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                </div>
                <div class="flex items-end gap-2">
                    <button type="submit" class="inline-flex min-h-10 flex-1 items-center justify-center rounded-md bg-blue-600 px-4 text-sm font-medium text-white hover:bg-blue-700">筛选</button>
                    <a href="{{ route('admin.distribution.city-subsites.index') }}" class="inline-flex min-h-10 items-center justify-center rounded-md border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 hover:bg-gray-50">重置</a>
                </div>
            </form>
        </section>

        @if ($subsites->isEmpty())
            <div class="rounded-xl border border-dashed border-gray-300 bg-white px-6 py-16 text-center">
                <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-blue-50 text-blue-600">
                    <i data-lucide="map-pinned" class="h-6 w-6"></i>
                </div>
                <h2 class="mt-4 text-base font-semibold text-gray-900">尚未绑定城市分站</h2>
                <p class="mt-1 text-sm text-gray-600">先一键绑定全国地级市或按省/市/县自由勾选，再开启泛解析和上线节奏即可自动建站。</p>
                <div class="mt-6 flex flex-wrap items-center justify-center gap-3">
                    <form method="POST" action="{{ route('admin.distribution.city-subsites.bind') }}">
                        @csrf
                        <input type="hidden" name="preset" value="all_prefecture_cities">
                        <button type="submit" class="inline-flex min-h-10 items-center gap-2 rounded-md bg-blue-600 px-4 text-sm font-medium text-white hover:bg-blue-700">
                            <i data-lucide="sparkles" class="h-4 w-4"></i>
                            一键绑定全国地级市（{{ $regionSummary['prefecture_mainland'] }} 个）
                        </button>
                    </form>
                    <button type="button" data-city-bind-open class="inline-flex min-h-10 items-center gap-2 rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50">
                        按省 / 市 / 县自定义勾选
                    </button>
                </div>
            </div>
        @else
            <form method="POST" action="{{ route('admin.distribution.city-subsites.batch') }}" data-city-batch-form class="space-y-3">
                @csrf
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 bg-white px-4 py-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <select name="action" aria-label="批量操作" class="rounded-md border-gray-300 pl-3 py-1.5 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                            <option value="launch">批量立即上线</option>
                            <option value="pause">批量暂停更新</option>
                            <option value="offline">批量下线维护</option>
                            <option value="index">批量允许索引</option>
                            <option value="noindex">批量禁止索引</option>
                            <option value="remove">批量移除分站</option>
                        </select>
                        <button type="submit" data-city-batch-submit disabled class="inline-flex min-h-9 items-center rounded-md border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50">
                            执行所选
                        </button>
                        <span data-city-batch-count class="text-xs text-gray-500 tabular-nums">已选 0 个分站</span>
                    </div>
                    <div class="text-xs text-gray-500">共 {{ $subsites->total() }} 条匹配记录</div>
                </div>

                <div class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-xs">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wide text-gray-500">
                                <tr>
                                    <th class="w-10 px-4 py-3"><input type="checkbox" data-city-batch-all aria-label="全选当前页" class="h-4 w-4 rounded border-gray-300 text-blue-600"></th>
                                    <th class="px-4 py-3">城市与层级</th>
                                    <th class="px-4 py-3">泛解析域名</th>
                                    <th class="px-4 py-3">模板</th>
                                    <th class="px-4 py-3">状态与排期</th>
                                    <th class="px-4 py-3 text-right">内容资产</th>
                                    <th class="px-4 py-3 text-right">操作</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach ($subsites as $subsite)
                                    <tr class="hover:bg-gray-50/70">
                                        <td class="px-4 py-3">
                                            <input type="checkbox" name="subsite_ids[]" value="{{ $subsite->id }}" data-city-batch-item class="h-4 w-4 rounded border-gray-300 text-blue-600">
                                        </td>
                                        <td class="px-4 py-3">
                                            <div class="font-semibold text-gray-900">{{ $subsite->region?->name ?? $subsite->slug }}</div>
                                            <div class="mt-0.5 text-xs text-gray-500">
                                                {{ $subsite->region?->province_short_name }} · {{ $subsite->region?->kindLabel() }} · {{ $subsite->region_adcode }}
                                            </div>
                                        </td>
                                        <td class="px-4 py-3">
                                            <a href="{{ $subsite->baseUrl() }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 font-mono text-xs text-blue-600 hover:text-blue-800">
                                                <span>{{ $subsite->hostname }}</span>
                                                <i data-lucide="external-link" class="h-3 w-3"></i>
                                            </a>
                                        </td>
                                        <td class="px-4 py-3 text-xs text-gray-600">
                                            {{ $subsite->custom_theme_key ?: ($config->theme_mode === 'custom' && $config->template_key ? $config->template_key.' (统一)' : '跟随主站') }}
                                        </td>
                                        <td class="px-4 py-3">
                                            <span @class([
                                                'inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium',
                                                'bg-emerald-50 text-emerald-700' => $subsite->status === 'online',
                                                'bg-blue-50 text-blue-700' => $subsite->status === 'warming',
                                                'bg-amber-50 text-amber-700' => $subsite->status === 'planned',
                                                'bg-gray-100 text-gray-700' => in_array($subsite->status, ['paused', 'offline', 'archived'], true),
                                            ])>{{ $subsite->statusLabel() }}</span>
                                            <span class="ml-1 text-[11px] text-gray-400">{{ $subsite->indexing_status }}</span>
                                            <div class="mt-1 text-xs text-gray-500 tabular-nums">
                                                @if ($subsite->launched_at)
                                                    上线于 {{ $subsite->launched_at->format('Y-m-d') }}
                                                @elseif ($subsite->scheduled_launch_date)
                                                    排期 {{ $subsite->scheduled_launch_date->format('Y-m-d') }}
                                                @else
                                                    待手动上线
                                                @endif
                                            </div>
                                        </td>
                                        <td class="px-4 py-3 text-right text-xs text-gray-700 tabular-nums">
                                            <div>{{ (int) $subsite->article_count }} 篇文章</div>
                                            <div class="mt-0.5 text-gray-500">{{ (int) $subsite->topic_count }} 个专题 · {{ $subsite->intro_source === 'template' ? '默认介绍' : '已自定义介绍' }}</div>
                                        </td>
                                        <td class="px-4 py-3 text-right">
                                            <div class="inline-flex items-center gap-3 text-xs font-medium">
                                                <a href="{{ route('admin.distribution.city-subsites.show', $subsite) }}" class="text-blue-600 hover:text-blue-800">管理</a>
                                                <a href="{{ route('admin.subsite-contents.index', ['subsite_id' => $subsite->id]) }}" class="text-gray-600 hover:text-gray-900">内容</a>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                {{ $subsites->links() }}
            </form>
        @endif

        @if ($rolloutLogs->isNotEmpty())
            <details class="rounded-lg border border-gray-200 bg-white shadow-xs">
                <summary class="gf-disclosure cursor-pointer py-3.5 text-sm font-semibold text-gray-900">最近上线调度记录（{{ $rolloutLogs->count() }} 条）</summary>
                <div class="divide-y divide-gray-100 border-t border-gray-200 text-sm">
                    @foreach ($rolloutLogs as $log)
                        <div class="flex flex-wrap items-center justify-between gap-2 px-5 py-3">
                            <div>
                                <span class="font-medium text-gray-900">{{ $log->message }}</span>
                                <span class="ml-2 rounded bg-gray-100 px-2 py-0.5 text-xs text-gray-600">{{ $log->trigger }}</span>
                            </div>
                            <span class="text-xs text-gray-500 tabular-nums">{{ $log->created_at?->format('Y-m-d H:i') }}</span>
                        </div>
                    @endforeach
                </div>
            </details>
        @endif
    </div>

    {{-- 绑定城市弹窗 --}}
    <div data-city-bind-modal class="fixed inset-0 z-50 hidden items-center justify-center overflow-y-auto px-4 py-6" role="dialog" aria-modal="true" aria-labelledby="city-bind-title">
        <div class="fixed inset-0 bg-[rgba(15,23,42,0.5)]" data-city-bind-close></div>
        <div class="relative mx-auto flex max-h-[calc(100dvh-3rem)] w-full max-w-5xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
            <div class="flex items-start justify-between gap-4 border-b border-gray-200 px-6 py-4">
                <div>
                    <h2 id="city-bind-title" class="text-lg font-semibold text-gray-900">勾选绑定中国城市分站</h2>
                    <p class="mt-1 text-sm text-gray-600">可一键勾选全部地级市，或按 省 → 地级市 → 县级市/县/区 三级展开精准多选（内置港澳台，默认不自动全选）。</p>
                </div>
                <button type="button" data-city-bind-close class="rounded-md p-2 text-gray-400 hover:bg-gray-100 hover:text-gray-600" aria-label="关闭">
                    <i data-lucide="x" class="h-5 w-5"></i>
                </button>
            </div>

            <div class="min-h-0 flex-1 space-y-5 overflow-y-auto px-6 py-5">
                <div class="flex flex-wrap items-center gap-2 rounded-lg border border-blue-100 bg-blue-50/70 p-3.5">
                    <span class="text-xs font-semibold text-blue-900">快捷预设一键绑定：</span>
                    <form method="POST" action="{{ route('admin.distribution.city-subsites.bind') }}" class="inline">
                        @csrf
                        <input type="hidden" name="preset" value="all_prefecture_cities">
                        <button type="submit" class="inline-flex min-h-8 items-center rounded-md bg-blue-600 px-3 text-xs font-medium text-white hover:bg-blue-700">
                            全国地级市（含 4 直辖市，约 {{ $regionSummary['prefecture_mainland'] }} 个）
                        </button>
                    </form>
                    <form method="POST" action="{{ route('admin.distribution.city-subsites.bind') }}" class="inline">
                        @csrf
                        <input type="hidden" name="preset" value="tier1_and_capitals">
                        <button type="submit" class="inline-flex min-h-8 items-center rounded-md border border-blue-300 bg-white px-3 text-xs font-medium text-blue-700 hover:bg-blue-50">
                            一线及重点核心城市（约 53 个）
                        </button>
                    </form>
                    <form method="POST" action="{{ route('admin.distribution.city-subsites.bind') }}" class="inline">
                        @csrf
                        <input type="hidden" name="preset" value="all_mainland_cities_and_counties">
                        <button type="submit" class="inline-flex min-h-8 items-center rounded-md border border-gray-300 bg-white px-3 text-xs font-medium text-gray-700 hover:bg-gray-50">
                            全国地级市 + 县区全覆盖（{{ $regionSummary['total_selectable'] }} 个）
                        </button>
                    </form>
                </div>

                <form id="city-bind-custom-form" method="POST" action="{{ route('admin.distribution.city-subsites.bind') }}">
                    @csrf
                    <x-admin.city-region-picker
                        id="bind-city-picker"
                        input-name="adcodes[]"
                        :show-include-districts-toggle="true"
                    />
                </form>
            </div>

            <div class="flex items-center justify-end gap-3 border-t border-gray-200 px-6 py-4">
                <button type="button" data-city-bind-close class="inline-flex min-h-10 items-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50">取消</button>
                <button type="submit" form="city-bind-custom-form" class="inline-flex min-h-10 items-center rounded-md bg-blue-600 px-5 text-sm font-medium text-white hover:bg-blue-700">确认绑定所选城市</button>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const modal = document.querySelector('[data-city-bind-modal]');
            const openers = document.querySelectorAll('[data-city-bind-open]');
            const closers = document.querySelectorAll('[data-city-bind-close]');
            const openModal = () => { modal?.classList.remove('hidden'); modal?.classList.add('flex'); };
            const closeModal = () => { modal?.classList.add('hidden'); modal?.classList.remove('flex'); };
            openers.forEach((b) => b.addEventListener('click', openModal));
            closers.forEach((b) => b.addEventListener('click', closeModal));
            document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeModal(); });

            const batchForm = document.querySelector('[data-city-batch-form]');
            if (batchForm) {
                const all = batchForm.querySelector('[data-city-batch-all]');
                const items = Array.from(batchForm.querySelectorAll('[data-city-batch-item]'));
                const countEl = batchForm.querySelector('[data-city-batch-count]');
                const submitBtn = batchForm.querySelector('[data-city-batch-submit]');
                const sync = () => {
                    const checked = items.filter((i) => i.checked).length;
                    if (countEl) countEl.textContent = `已选 ${checked} 个分站`;
                    if (submitBtn) submitBtn.disabled = checked === 0;
                    if (all) {
                        all.checked = items.length > 0 && checked === items.length;
                        all.indeterminate = checked > 0 && checked < items.length;
                    }
                };
                all?.addEventListener('change', () => { items.forEach((i) => { i.checked = all.checked; }); sync(); });
                items.forEach((i) => i.addEventListener('change', sync));
                sync();
            }
        });
    </script>
@endsection
