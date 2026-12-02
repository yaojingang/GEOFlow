@props([
    'id' => 'city-region-picker',
    'inputName' => 'adcodes[]',
    'selectedAdcodes' => [],
    'selectedLabels' => [],
    'onlyActiveSubsites' => false,
    'singleSelect' => false,
    'showIncludeDistrictsToggle' => false,
    'includeDistrictsName' => 'include_districts',
    'apiUrl' => null,
])

@php
    $resolvedApiUrl = $apiUrl ?: route('admin.city-regions.index');
    $initialCodes = array_values(array_unique(array_filter(array_map('strval', (array) $selectedAdcodes))));
    $initialLabels = is_array($selectedLabels) ? $selectedLabels : [];
@endphp

<div
    id="{{ $id }}"
    data-city-region-picker
    data-api-url="{{ $resolvedApiUrl }}"
    data-input-name="{{ $inputName }}"
    data-only-active="{{ $onlyActiveSubsites ? '1' : '0' }}"
    data-single-select="{{ $singleSelect ? '1' : '0' }}"
    data-initial-codes='@json($initialCodes)'
    data-initial-labels='@json($initialLabels)'
    class="rounded-xl border border-gray-200 bg-white"
>
    <div class="flex flex-col gap-3 border-b border-gray-200 bg-gray-50/70 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="relative min-w-0 flex-1">
            <input
                type="search"
                data-picker-search
                placeholder="搜索省 / 市 / 县 / 拼音 / 简称（如 苏州、kunshan、朝阳）..."
                class="block w-full rounded-md border-gray-300 bg-white pl-3 pr-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500"
            >
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if ($showIncludeDistrictsToggle)
                <label class="inline-flex cursor-pointer items-center gap-2 rounded-md border border-gray-200 bg-white px-3 py-1.5 text-xs font-medium text-gray-700">
                    <input type="checkbox" name="{{ $includeDistrictsName }}" value="1" class="h-3.5 w-3.5 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                    <span>勾选省时含下辖区县</span>
                </label>
            @endif
            <span data-picker-count class="inline-flex items-center rounded-full bg-blue-50 px-3 py-1 text-xs font-semibold text-blue-700 tabular-nums">
                已选 {{ count($initialCodes) }} 项
            </span>
            <button type="button" data-picker-clear class="inline-flex min-h-8 items-center rounded-md border border-gray-300 bg-white px-2.5 text-xs font-medium text-gray-700 hover:bg-gray-50">
                清空
            </button>
        </div>
    </div>

    <div data-picker-search-results class="hidden max-h-64 overflow-y-auto border-b border-gray-200 bg-blue-50/30 p-3"></div>

    <div class="grid grid-cols-1 divide-y divide-gray-200 md:grid-cols-3 md:divide-x md:divide-y-0">
        <div class="flex flex-col">
            <div class="flex items-center justify-between border-b border-gray-100 bg-gray-50/50 px-3.5 py-2 text-xs font-semibold text-gray-600">
                <span>1. 省 / 直辖市 / 自治区</span>
                <span class="text-[11px] font-normal text-gray-400">可整省勾选</span>
            </div>
            <div data-picker-provinces class="h-64 overflow-y-auto divide-y divide-gray-100 p-1.5 text-sm">
                <div class="px-3 py-8 text-center text-xs text-gray-400">正在加载中国行政区划库...</div>
            </div>
        </div>
        <div class="flex flex-col">
            <div class="flex items-center justify-between border-b border-gray-100 bg-gray-50/50 px-3.5 py-2 text-xs font-semibold text-gray-600">
                <span>2. 地级市 / 直辖市</span>
                <button type="button" data-picker-select-visible-cities class="text-[11px] font-medium text-blue-600 hover:text-blue-800">全选当前市</button>
            </div>
            <div data-picker-cities class="h-64 overflow-y-auto divide-y divide-gray-100 p-1.5 text-sm">
                <div class="px-3 py-8 text-center text-xs text-gray-400">请先点击左侧省份</div>
            </div>
        </div>
        <div class="flex flex-col">
            <div class="flex items-center justify-between border-b border-gray-100 bg-gray-50/50 px-3.5 py-2 text-xs font-semibold text-gray-600">
                <span>3. 县级市 / 县 / 市辖区</span>
                <button type="button" data-picker-select-visible-districts class="text-[11px] font-medium text-blue-600 hover:text-blue-800">全选当前区县</button>
            </div>
            <div data-picker-districts class="h-64 overflow-y-auto divide-y divide-gray-100 p-1.5 text-sm">
                <div class="px-3 py-8 text-center text-xs text-gray-400">点击中间地级市展开下辖区县</div>
            </div>
        </div>
    </div>

    <div class="border-t border-gray-200 bg-gray-50/50 px-4 py-3">
        <div class="text-xs font-medium text-gray-500">已勾选区域（提交后自动保存）：</div>
        <div data-picker-tags class="mt-2 flex flex-wrap gap-1.5">
            <span class="text-xs text-gray-400">暂未选择</span>
        </div>
        <div data-picker-hidden-inputs></div>
    </div>
</div>

@once
@push('scripts')
<script>
(() => {
    const initPicker = (root) => {
        if (!root || root.dataset.pickerBound === '1') return;
        root.dataset.pickerBound = '1';

        const apiUrl = root.dataset.apiUrl;
        const inputName = root.dataset.inputName || 'adcodes[]';
        const onlyActive = root.dataset.onlyActive === '1';
        const singleSelect = root.dataset.singleSelect === '1';

        const selected = new Map();
        try {
            const initCodes = JSON.parse(root.dataset.initialCodes || '[]');
            const initLabels = JSON.parse(root.dataset.initialLabels || '{}');
            initCodes.forEach((code) => {
                selected.set(String(code), initLabels[code] || String(code));
            });
        } catch {}

        const cache = { provinces: null, cities: new Map(), districts: new Map() };
        let activeProvince = null;
        let activeCity = null;
        let visibleCities = [];
        let visibleDistricts = [];

        const provincesEl = root.querySelector('[data-picker-provinces]');
        const citiesEl = root.querySelector('[data-picker-cities]');
        const districtsEl = root.querySelector('[data-picker-districts]');
        const tagsEl = root.querySelector('[data-picker-tags]');
        const inputsEl = root.querySelector('[data-picker-hidden-inputs]');
        const countEl = root.querySelector('[data-picker-count]');
        const searchInput = root.querySelector('[data-picker-search]');
        const searchResultsEl = root.querySelector('[data-picker-search-results]');

        const fetchJson = async (params) => {
            const url = new URL(apiUrl, window.location.origin);
            Object.entries(params).forEach(([k, v]) => {
                if (v !== null && v !== undefined && v !== '') url.searchParams.set(k, String(v));
            });
            if (onlyActive) url.searchParams.set('only_active_subsites', '1');
            const res = await fetch(url.toString(), { headers: { Accept: 'application/json' } });
            if (!res.ok) throw new Error('Request failed');
            return res.json();
        };

        const syncOutputs = () => {
            if (countEl) countEl.textContent = `已选 ${selected.size} 项`;
            inputsEl.innerHTML = '';
            tagsEl.innerHTML = '';

            if (selected.size === 0) {
                tagsEl.innerHTML = '<span class="text-xs text-gray-400">暂未选择</span>';
            } else {
                selected.forEach((label, code) => {
                    const hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = inputName;
                    hidden.value = code;
                    inputsEl.appendChild(hidden);

                    const tag = document.createElement('span');
                    tag.className = 'inline-flex items-center gap-1.5 rounded-full border border-blue-200 bg-blue-50 px-2.5 py-0.5 text-xs font-medium text-blue-700';
                    tag.innerHTML = `<span>${escapeHtml(label)}</span><button type="button" class="text-blue-500 hover:text-blue-900" aria-label="移除">&times;</button>`;
                    tag.querySelector('button').addEventListener('click', () => {
                        selected.delete(code);
                        syncOutputs();
                        rerenderCheckStates();
                    });
                    tagsEl.appendChild(tag);
                });
            }
            root.dispatchEvent(new CustomEvent('city-picker:change', {
                bubbles: true,
                detail: { count: selected.size, codes: Array.from(selected.keys()) },
            }));
        };

        const toggleSelection = (code, label, checked) => {
            if (singleSelect && checked) {
                selected.clear();
            }
            if (checked) {
                selected.set(String(code), label);
            } else {
                selected.delete(String(code));
            }
            syncOutputs();
            rerenderCheckStates();
        };

        const rerenderCheckStates = () => {
            root.querySelectorAll('input[data-region-code]').forEach((cb) => {
                cb.checked = selected.has(cb.dataset.regionCode);
            });
        };

        const escapeHtml = (str) => String(str ?? '')
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

        const renderProvinces = (items) => {
            if (!items.length) {
                provincesEl.innerHTML = '<div class="px-3 py-8 text-center text-xs text-gray-400">暂无可选省份</div>';
                return;
            }
            provincesEl.innerHTML = '';
            items.forEach((p) => {
                const row = document.createElement('div');
                row.className = `flex items-center justify-between gap-2 rounded-md px-2.5 py-1.5 cursor-pointer hover:bg-gray-50 ${activeProvince === p.adcode ? 'bg-blue-50 text-blue-800' : 'text-gray-700'}`;
                const badge = p.bound_count > 0 ? `<span class="text-[11px] text-emerald-600 tabular-nums">${p.bound_count}站</span>` : `<span class="text-[11px] text-gray-400 tabular-nums">${p.city_count}市</span>`;
                row.innerHTML = `
                    <div class="flex min-w-0 flex-1 items-center gap-2">
                        <input type="checkbox" data-region-code="${p.adcode}" aria-label="选择${escapeHtml(p.name)}（全省）" ${selected.has(p.adcode) ? 'checked' : ''} class="h-3.5 w-3.5 shrink-0 cursor-pointer rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                        <button type="button" data-open-province class="flex min-w-0 flex-1 items-center gap-1.5 text-left">
                            <span class="truncate font-medium">${escapeHtml(p.name)}</span>
                            ${p.is_hk_mo_tw ? '<span class="rounded bg-gray-100 px-1 text-[10px] text-gray-500">港澳台</span>' : ''}
                        </button>
                    </div>
                    <button type="button" data-open-province class="inline-flex shrink-0 items-center gap-1 rounded px-1.5 py-0.5 text-xs text-gray-500 hover:bg-white">
                        ${badge}
                        <span>&rsaquo;</span>
                    </button>
                `;
                row.querySelector('input').addEventListener('change', (e) => {
                    toggleSelection(p.adcode, `${p.name}（全省）`, e.target.checked);
                });
                const openFn = () => loadCities(p.adcode);
                row.querySelectorAll('[data-open-province]').forEach((btn) => btn.addEventListener('click', openFn));
                provincesEl.appendChild(row);
            });
        };

        const loadCities = async (provinceCode) => {
            activeProvince = provinceCode;
            activeCity = null;
            if (cache.provinces) renderProvinces(cache.provinces);
            citiesEl.innerHTML = '<div class="px-3 py-8 text-center text-xs text-gray-400">加载中...</div>';
            districtsEl.innerHTML = '<div class="px-3 py-8 text-center text-xs text-gray-400">点击中间地级市展开下辖区县</div>';
            try {
                let items = cache.cities.get(provinceCode);
                if (!items) {
                    const data = await fetchJson({ province: provinceCode });
                    items = data.items || [];
                    cache.cities.set(provinceCode, items);
                }
                visibleCities = items;
                renderCities(items);
            } catch {
                citiesEl.innerHTML = '<div class="px-3 py-8 text-center text-xs text-red-500">加载失败</div>';
            }
        };

        const renderCities = (items) => {
            if (!items.length) {
                citiesEl.innerHTML = '<div class="px-3 py-8 text-center text-xs text-gray-400">该省暂无可选城市</div>';
                return;
            }
            citiesEl.innerHTML = '';
            items.forEach((c) => {
                const row = document.createElement('div');
                row.className = `flex items-center justify-between gap-2 rounded-md px-2.5 py-1.5 cursor-pointer hover:bg-gray-50 ${activeCity === c.adcode ? 'bg-blue-50 text-blue-800' : 'text-gray-700'}`;
                const statusTag = c.bound_status ? `<span class="rounded bg-emerald-50 px-1.5 py-0.5 text-[10px] font-medium text-emerald-700">${escapeHtml(c.bound_status)}</span>` : '';
                row.innerHTML = `
                    <div class="flex min-w-0 flex-1 items-center gap-2">
                        <input type="checkbox" data-region-code="${c.adcode}" aria-label="选择${escapeHtml(c.name)}" ${selected.has(c.adcode) ? 'checked' : ''} class="h-3.5 w-3.5 shrink-0 cursor-pointer rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                        <button type="button" data-open-city class="min-w-0 flex-1 truncate text-left ${c.district_count > 0 ? 'cursor-pointer' : 'cursor-default'}">
                            <span class="font-medium">${escapeHtml(c.name)}</span>
                            <span class="ml-1 text-[11px] text-gray-400">${escapeHtml(c.default_slug)}</span>
                        </button>
                    </div>
                    <span class="flex shrink-0 items-center gap-1">
                        ${statusTag}
                        ${c.district_count > 0 ? `<button type="button" data-open-city class="rounded px-1.5 py-0.5 text-[11px] text-gray-500 hover:bg-white">${c.district_count}区县 &rsaquo;</button>` : ''}
                    </span>
                `;
                row.querySelector('input').addEventListener('change', (e) => {
                    toggleSelection(c.adcode, `${c.province_short_name} · ${c.name}`, e.target.checked);
                });
                if (c.district_count > 0) {
                    row.querySelectorAll('[data-open-city]').forEach((btn) => {
                        btn.addEventListener('click', () => loadDistricts(c.adcode));
                    });
                }
                citiesEl.appendChild(row);
            });
        };

        const loadDistricts = async (cityCode) => {
            activeCity = cityCode;
            if (activeProvince && cache.cities.has(activeProvince)) renderCities(cache.cities.get(activeProvince));
            districtsEl.innerHTML = '<div class="px-3 py-8 text-center text-xs text-gray-400">加载中...</div>';
            try {
                let items = cache.districts.get(cityCode);
                if (!items) {
                    const data = await fetchJson({ city: cityCode });
                    items = data.items || [];
                    cache.districts.set(cityCode, items);
                }
                visibleDistricts = items;
                renderDistricts(items);
            } catch {
                districtsEl.innerHTML = '<div class="px-3 py-8 text-center text-xs text-red-500">加载失败</div>';
            }
        };

        const renderDistricts = (items) => {
            if (!items.length) {
                districtsEl.innerHTML = '<div class="px-3 py-8 text-center text-xs text-gray-400">无下辖区县</div>';
                return;
            }
            districtsEl.innerHTML = '';
            items.forEach((d) => {
                const row = document.createElement('label');
                row.className = 'flex cursor-pointer items-center justify-between gap-2 rounded-md px-2.5 py-1.5 hover:bg-gray-50 text-gray-700';
                row.innerHTML = `
                    <span class="flex min-w-0 items-center gap-2">
                        <input type="checkbox" data-region-code="${d.adcode}" ${selected.has(d.adcode) ? 'checked' : ''} class="h-3.5 w-3.5 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                        <span class="truncate font-medium">${escapeHtml(d.name)}</span>
                        <span class="text-[11px] text-gray-400">${escapeHtml(d.default_slug)}</span>
                    </span>
                    <span class="shrink-0 rounded bg-gray-100 px-1.5 py-0.5 text-[10px] text-gray-600">${escapeHtml(d.kind)}</span>
                `;
                row.querySelector('input').addEventListener('change', (e) => {
                    toggleSelection(d.adcode, `${d.province_short_name} · ${d.name}`, e.target.checked);
                });
                districtsEl.appendChild(row);
            });
        };

        root.querySelector('[data-picker-clear]')?.addEventListener('click', () => {
            selected.clear();
            syncOutputs();
            rerenderCheckStates();
        });

        root.querySelector('[data-picker-select-visible-cities]')?.addEventListener('click', () => {
            if (singleSelect) return;
            visibleCities.forEach((c) => selected.set(String(c.adcode), `${c.province_short_name} · ${c.name}`));
            syncOutputs();
            rerenderCheckStates();
        });

        root.querySelector('[data-picker-select-visible-districts]')?.addEventListener('click', () => {
            if (singleSelect) return;
            visibleDistricts.forEach((d) => selected.set(String(d.adcode), `${d.province_short_name} · ${d.name}`));
            syncOutputs();
            rerenderCheckStates();
        });

        let searchTimer = null;
        searchInput?.addEventListener('input', () => {
            clearTimeout(searchTimer);
            const term = searchInput.value.trim();
            if (!term) {
                searchResultsEl.classList.add('hidden');
                searchResultsEl.innerHTML = '';
                return;
            }
            searchTimer = setTimeout(async () => {
                try {
                    const data = await fetchJson({ search: term });
                    const items = data.items || [];
                    searchResultsEl.classList.remove('hidden');
                    if (!items.length) {
                        searchResultsEl.innerHTML = '<div class="text-xs text-gray-500">未找到匹配的城市或区县。</div>';
                        return;
                    }
                    searchResultsEl.innerHTML = '<div class="grid grid-cols-1 gap-1.5 sm:grid-cols-2 lg:grid-cols-3"></div>';
                    const grid = searchResultsEl.firstElementChild;
                    items.forEach((item) => {
                        const label = document.createElement('label');
                        label.className = 'flex cursor-pointer items-center justify-between gap-2 rounded-md border border-gray-200 bg-white px-2.5 py-1.5 text-xs hover:border-blue-300';
                        label.innerHTML = `
                            <span class="flex min-w-0 items-center gap-2">
                                <input type="checkbox" data-region-code="${item.adcode}" ${selected.has(item.adcode) ? 'checked' : ''} class="h-3.5 w-3.5 rounded border-gray-300 text-blue-600">
                                <span class="truncate font-medium text-gray-900">${escapeHtml(item.province_short_name)} · ${escapeHtml(item.name)}</span>
                            </span>
                            <span class="shrink-0 text-[10px] text-gray-400">${escapeHtml(item.default_slug)}</span>
                        `;
                        label.querySelector('input').addEventListener('change', (e) => {
                            toggleSelection(item.adcode, `${item.province_short_name} · ${item.name}`, e.target.checked);
                        });
                        grid.appendChild(label);
                    });
                } catch {
                    searchResultsEl.innerHTML = '<div class="text-xs text-red-500">搜索失败</div>';
                }
            }, 220);
        });

        syncOutputs();
        fetchJson({}).then((data) => {
            cache.provinces = data.items || [];
            renderProvinces(cache.provinces);
        }).catch(() => {
            provincesEl.innerHTML = '<div class="px-3 py-8 text-center text-xs text-red-500">区划库加载失败</div>';
        });
    };

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('[data-city-region-picker]').forEach(initPicker);
    });
    window.initCityRegionPicker = initPicker;
})();
</script>
@endpush
@endonce
