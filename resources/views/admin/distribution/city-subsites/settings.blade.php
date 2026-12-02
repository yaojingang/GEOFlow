@extends('admin.layouts.app')

@section('content')
    <div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-0">
        <header class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <a href="{{ route('admin.distribution.city-subsites.index') }}" class="inline-flex min-h-9 items-center gap-1 text-sm font-medium text-gray-500 hover:text-gray-900">
                    <i data-lucide="arrow-left" class="h-4 w-4"></i>
                    返回城市分站总览
                </a>
                <h1 class="mt-1 text-2xl font-bold text-gray-900">城市分站泛解析与规则设置</h1>
                <p class="mt-1 text-sm text-gray-600">统一管理泛解析域名、上线节奏、分站模板、页面标题（TDK）、URL 规则、城市矩阵内链与默认城市介绍模板。</p>
            </div>
        </header>

        @if (session('message'))
            <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('message') }}</div>
        @endif

        <form method="POST" action="{{ route('admin.distribution.city-subsites.settings.update') }}" class="space-y-6">
            @csrf
            @method('PUT')

            {{-- 1. 泛解析与目标站点 --}}
            <section class="rounded-xl border border-gray-200 bg-white p-6 shadow-xs">
                <div class="flex flex-wrap items-center justify-between gap-4 border-b border-gray-100 pb-4">
                    <div>
                        <h2 class="text-base font-semibold text-gray-900">1. 泛解析与核心域名绑定</h2>
                        <p class="mt-1 text-xs text-gray-500">基于核心域名开启泛解析（如 *.example.com），所有已上线城市将自动通过 {city_slug}.root_domain 访问。</p>
                    </div>
                    <label class="inline-flex cursor-pointer items-center gap-3">
                        <span class="text-sm font-medium text-gray-700">启用城市分站</span>
                        <input type="checkbox" name="enabled" value="1" @checked(old('enabled', $config->enabled)) class="h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                    </label>
                </div>

                <div class="mt-5 grid grid-cols-1 gap-5 md:grid-cols-3">
                    <div>
                        <label for="root_domain" class="block text-sm font-medium text-gray-700">核心泛解析根域名</label>
                        <input id="root_domain" name="root_domain" required value="{{ old('root_domain', $config->root_domain) }}" placeholder="example.com" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                        <p class="mt-1 text-xs text-gray-500">仅填写根域名，系统自动匹配 *.根域名（如 suzhou.example.com）。</p>
                    </div>
                    <div>
                        <label for="scheme" class="block text-sm font-medium text-gray-700">访问协议</label>
                        <select id="scheme" name="scheme" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                            <option value="https" @selected(old('scheme', $config->scheme) === 'https')>HTTPS（推荐，需泛域名证书）</option>
                            <option value="http" @selected(old('scheme', $config->scheme) === 'http')>HTTP</option>
                        </select>
                    </div>
                    <div>
                        <label for="reserved_subdomains" class="block text-sm font-medium text-gray-700">额外保留子域（逗号分隔）</label>
                        <input id="reserved_subdomains" name="reserved_subdomains" value="{{ old('reserved_subdomains', implode(', ', $config->resolvedReservedSubdomains())) }}" placeholder="www, admin, api, m, cdn" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                    </div>
                </div>

                <div class="mt-4 flex flex-wrap items-center gap-3 rounded-lg border border-gray-200 bg-gray-50 p-4">
                    <button type="button" data-wildcard-check-btn data-check-url="{{ route('admin.distribution.city-subsites.wildcard.check') }}" class="inline-flex min-h-9 items-center gap-2 rounded-md border border-blue-600 bg-white px-3.5 text-sm font-medium text-blue-700 hover:bg-blue-50">
                        <i data-lucide="radar" class="h-4 w-4"></i>
                        一键检测泛解析 DNS
                    </button>
                    <div data-wildcard-check-result class="text-xs text-gray-600">
                        @if (is_array($config->wildcard_check_result))
                            {{ $config->wildcard_check_result['message'] ?? '' }}
                        @else
                            点击检测当前根域名的 * 泛解析 A / CNAME 生效情况。
                        @endif
                    </div>
                </div>

                <details class="mt-4 rounded-lg border border-gray-200">
                    <summary class="gf-disclosure cursor-pointer py-3 text-sm font-medium text-gray-700">查看 DNS 与 Nginx 泛解析配置指引</summary>
                    <div class="space-y-2 border-t border-gray-200 bg-gray-50 p-4 text-xs text-gray-700">
                        <p><strong>1. DNS 解析：</strong>在域名解析商添加一条主机记录为 <code>*</code>、记录类型为 <code>A</code>（指向服务器 IP）或 <code>CNAME</code> 的泛解析记录。</p>
                        <p><strong>2. Nginx / 环境变量：</strong>在 <code>.env</code> 中配置 <code>GEOFLOW_NGINX_CITY_SUBSITE_WILDCARDS=*.{{ $config->root_domain }}</code>（或在反代中将 <code>*.{{ $config->root_domain }}</code> 转发到 GEOFlow 并保持 <code>Host</code> 头透传），同时建议配置泛域名 SSL 证书。</p>
                    </div>
                </details>
            </section>

            {{-- 2. 上线节奏与预热规则 --}}
            <section class="rounded-xl border border-gray-200 bg-white p-6 shadow-xs">
                <h2 class="text-base font-semibold text-gray-900">2. 分批上线节奏与索引护栏</h2>
                <p class="mt-1 text-xs text-gray-500">支持一次性全部上线、按天定量上线（如每日 10 个或 100 个）或手动灰度上线。</p>

                <div class="mt-5 grid grid-cols-1 gap-3 md:grid-cols-3">
                    @foreach ([
                        'daily_batch' => ['label' => '按天分批上线（推荐）', 'desc' => '每日按固定配额自动上线待发布城市，平滑建立收录节奏'],
                        'immediate' => ['label' => '一次性全部上线', 'desc' => '绑定后立即全部上线并对外开放访问'],
                        'manual' => ['label' => '仅手动控制', 'desc' => '不自动调度，由管理员在列表手工批量上线'],
                    ] as $modeKey => $modeInfo)
                        <label class="flex cursor-pointer gap-3 rounded-lg border border-gray-200 p-3.5 hover:border-blue-300 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/50">
                            <input type="radio" name="rollout_mode" value="{{ $modeKey }}" @checked(old('rollout_mode', $config->rollout_mode) === $modeKey) class="mt-1 h-4 w-4 border-gray-300 text-blue-600">
                            <span>
                                <span class="block text-sm font-semibold text-gray-900">{{ $modeInfo['label'] }}</span>
                                <span class="mt-0.5 block text-xs text-gray-500">{{ $modeInfo['desc'] }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>

                <div class="mt-5 grid grid-cols-1 gap-5 md:grid-cols-4">
                    <div>
                        <label for="daily_rollout_limit" class="block text-sm font-medium text-gray-700">每日上线城市数</label>
                        <input id="daily_rollout_limit" name="daily_rollout_limit" type="number" min="1" max="5000" required value="{{ old('daily_rollout_limit', $config->daily_rollout_limit) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                        <div class="mt-1.5 flex flex-wrap gap-1.5">
                            @foreach ([10, 30, 50, 100] as $presetNum)
                                <button type="button" data-fill-daily="{{ $presetNum }}" class="rounded border border-gray-200 bg-gray-50 px-2 py-0.5 text-xs text-gray-600 hover:border-blue-300 hover:text-blue-700">{{ $presetNum }}/天</button>
                            @endforeach
                        </div>
                    </div>
                    <div>
                        <label for="rollout_order" class="block text-sm font-medium text-gray-700">分批上线顺序</label>
                        <select id="rollout_order" name="rollout_order" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                            <option value="tier_first" @selected(old('rollout_order', $config->rollout_order) === 'tier_first')>城市等级优先（一线→省会→地级市→县区）</option>
                            <option value="pinyin_asc" @selected(old('rollout_order', $config->rollout_order) === 'pinyin_asc')>按拼音字母顺序</option>
                            <option value="adcode_asc" @selected(old('rollout_order', $config->rollout_order) === 'adcode_asc')>按行政区划编码顺序</option>
                            <option value="random" @selected(old('rollout_order', $config->rollout_order) === 'random')>随机顺序</option>
                        </select>
                    </div>
                    <div>
                        <label for="rollout_time_window" class="block text-sm font-medium text-gray-700">每日执行时间窗</label>
                        <input id="rollout_time_window" name="rollout_time_window" value="{{ old('rollout_time_window', $config->rollout_time_window) }}" placeholder="09:00-22:00" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                    </div>
                    <div>
                        <label for="min_articles_before_index" class="block text-sm font-medium text-gray-700">预热放开索引文章数</label>
                        <input id="min_articles_before_index" name="min_articles_before_index" type="number" min="1" max="500" value="{{ old('min_articles_before_index', $config->min_articles_before_index) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                        <label class="mt-2 inline-flex items-center gap-2 text-xs text-gray-600">
                            <input type="checkbox" name="indexing_gate_enabled" value="1" @checked(old('indexing_gate_enabled', $config->indexing_gate_enabled)) class="h-3.5 w-3.5 rounded border-gray-300 text-blue-600">
                            开启预热期 noindex 保护
                        </label>
                    </div>
                </div>
            </section>

            {{-- 3. 城市分站模板设置 --}}
            <section class="rounded-xl border border-gray-200 bg-white p-6 shadow-xs">
                <h2 class="text-base font-semibold text-gray-900">3. 城市分站模板设置</h2>
                <p class="mt-1 text-xs text-gray-500">分站可以与主站使用同一套模板，也可以单独指定独立模板；单个城市还可在详情页单独覆写。</p>

                <div class="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2">
                    <label class="flex cursor-pointer gap-3 rounded-lg border border-gray-200 p-4 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/50">
                        <input type="radio" name="theme_mode" value="inherit_primary" @checked(old('theme_mode', $config->theme_mode) === 'inherit_primary') class="mt-1 h-4 w-4 border-gray-300 text-blue-600">
                        <span>
                            <span class="block text-sm font-semibold text-gray-900">与主站保持一致</span>
                            <span class="mt-0.5 block text-xs text-gray-500">自动跟随主站当前激活主题，主站切换模板时分站同步生效。</span>
                        </span>
                    </label>
                    <label class="flex cursor-pointer gap-3 rounded-lg border border-gray-200 p-4 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/50">
                        <input type="radio" name="theme_mode" value="custom" @checked(old('theme_mode', $config->theme_mode) === 'custom') class="mt-1 h-4 w-4 border-gray-300 text-blue-600">
                        <span>
                            <span class="block text-sm font-semibold text-gray-900">指定分站独立模板</span>
                            <span class="mt-0.5 block text-xs text-gray-500">为所有城市分站启用独立的一套主题模板，与主站风格区分。</span>
                        </span>
                    </label>
                </div>

                <div class="mt-4 max-w-md">
                    <label for="template_key" class="block text-sm font-medium text-gray-700">独立分站模板</label>
                    <select id="template_key" name="template_key" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                        <option value="">默认系统模板</option>
                        @foreach ($availableThemes as $theme)
                            <option value="{{ $theme['id'] }}" @selected(old('template_key', $config->template_key) === $theme['id'])>
                                {{ $theme['name'] }} ({{ $theme['id'] }})
                            </option>
                        @endforeach
                    </select>
                </div>
            </section>

            {{-- 4. 页面标题（TDK）与 URL 规则 --}}
            <section class="rounded-xl border border-gray-200 bg-white p-6 shadow-xs">
                <h2 class="text-base font-semibold text-gray-900">4. 页面标题（TDK）与 URL 规则</h2>
                <p class="mt-1 text-xs text-gray-500">可用变量：<code>{city}</code>（苏州市）、<code>{city_short}</code>（苏州）、<code>{province}</code>（江苏省）、<code>{province_city}</code>（江苏省苏州市，直辖市自动去重）、<code>{site_name}</code>、<code>{title}</code>、<code>{category}</code>、<code>{topic}</code>。</p>

                <div class="mt-5 grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div>
                        <label class="block text-sm font-medium text-gray-700">分站名称模板</label>
                        <input name="seo_rules[site_name_template]" data-tdk-input="site_name" value="{{ old('seo_rules.site_name_template', $seoRules['site_name_template']) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">分站首页标题模板</label>
                        <input name="seo_rules[home_title_template]" data-tdk-input="home_title" value="{{ old('seo_rules.home_title_template', $seoRules['home_title_template']) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">分类列表页标题模板</label>
                        <input name="seo_rules[category_title_template]" data-tdk-input="category_title" value="{{ old('seo_rules.category_title_template', $seoRules['category_title_template']) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">文章详情页标题模板</label>
                        <input name="seo_rules[article_title_template]" data-tdk-input="article_title" value="{{ old('seo_rules.article_title_template', $seoRules['article_title_template']) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">专题页标题模板</label>
                        <input name="seo_rules[topic_title_template]" value="{{ old('seo_rules.topic_title_template', $seoRules['topic_title_template']) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">分站关键词模板</label>
                        <input name="seo_rules[home_keywords_template]" value="{{ old('seo_rules.home_keywords_template', $seoRules['home_keywords_template']) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                    </div>
                    <div class="md:col-span-2">
                        <label class="block text-sm font-medium text-gray-700">分站描述模板（Meta Description）</label>
                        <textarea name="seo_rules[home_description_template]" rows="2" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">{{ old('seo_rules.home_description_template', $seoRules['home_description_template']) }}</textarea>
                    </div>
                </div>

                <div class="mt-4 rounded-lg border border-blue-100 bg-blue-50/50 p-4 text-xs text-gray-700" data-tdk-preview data-site-name="{{ $primarySiteName }}" data-site-subtitle="{{ $primarySiteSubtitle }}">
                    <div class="font-semibold text-blue-900">实时渲染预览（示例：昆山市分站）</div>
                    <div class="mt-2 space-y-1">
                        <div>首页标题：<strong data-preview-home class="text-gray-900"></strong></div>
                        <div>列表标题：<strong data-preview-category class="text-gray-900"></strong></div>
                        <div>文章标题：<strong data-preview-article class="text-gray-900"></strong></div>
                    </div>
                </div>

                <div class="mt-6 grid grid-cols-1 gap-5 border-t border-gray-100 pt-5 md:grid-cols-3">
                    <div>
                        <label class="block text-sm font-medium text-gray-700">文章 URL 规则模式</label>
                        <select name="url_rules[permalink_mode]" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                            <option value="inherit_primary" @selected(old('url_rules.permalink_mode', $urlRules['permalink_mode']) === 'inherit_primary')>跟随主站文章 URL 规则</option>
                            <option value="custom" @selected(old('url_rules.permalink_mode', $urlRules['permalink_mode']) === 'custom')>分站独立文章 URL 规则</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">分站独立 URL 模板</label>
                        @php($currentCityPattern = $urlRules['article_permalink_policy']['current_pattern'] ?? '/article/{slug}')
                        <select name="url_rules[permalink_pattern]" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                            @foreach ($permalinkPresets as $preset)
                                <option value="{{ $preset['pattern'] }}" @selected(old('url_rules.permalink_pattern', $currentCityPattern) === $preset['pattern'])>
                                    {{ __($preset['name']) }}（{{ $preset['pattern'] }}）
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">Canonical 规范链接策略</label>
                        <select name="seo_rules[canonical_mode]" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                            <option value="self" @selected(old('seo_rules.canonical_mode', $seoRules['canonical_mode'] ?? 'self') === 'self')>指向分站自身 URL（默认）</option>
                            <option value="primary" @selected(old('seo_rules.canonical_mode', $seoRules['canonical_mode'] ?? 'self') === 'primary')>原文未改写时指向主站（防重复收录）</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">分站专题频道名称</label>
                        <input name="url_rules[topic_channel_name]" value="{{ old('url_rules.topic_channel_name', $urlRules['topic_channel_name']) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                    </div>
                    <div class="flex items-end pb-2">
                        <label class="inline-flex cursor-pointer items-center gap-2 text-sm text-gray-700">
                            <input type="checkbox" name="url_rules[topics_enabled]" value="1" @checked(old('url_rules.topics_enabled', $urlRules['topics_enabled'])) class="h-4 w-4 rounded border-gray-300 text-blue-600">
                            启用分站专题频道（/topics）
                        </label>
                    </div>
                </div>
            </section>

            {{-- 5. 内链规则 --}}
            <section class="rounded-xl border border-gray-200 bg-white p-6 shadow-xs">
                <h2 class="text-base font-semibold text-gray-900">5. 分站内链与城市矩阵规则</h2>
                <p class="mt-1 text-xs text-gray-500">控制分站页脚城市互链、主站与分站回链以及文章详情页内链池联动。</p>

                <div class="mt-5 grid grid-cols-1 gap-5 md:grid-cols-3">
                    <div>
                        <label class="block text-sm font-medium text-gray-700">城市矩阵互链策略</label>
                        <select name="interlink_rules[matrix_strategy]" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                            <option value="mixed" @selected(old('interlink_rules.matrix_strategy', $interlinkRules['matrix_strategy']) === 'mixed')>智能混合（下辖区县 + 同省 + 热门城市）</option>
                            <option value="same_province" @selected(old('interlink_rules.matrix_strategy', $interlinkRules['matrix_strategy']) === 'same_province')>同省兄弟城市优先</option>
                            <option value="parent_and_children" @selected(old('interlink_rules.matrix_strategy', $interlinkRules['matrix_strategy']) === 'parent_and_children')>上下级省市县层级优先</option>
                            <option value="hot_cities" @selected(old('interlink_rules.matrix_strategy', $interlinkRules['matrix_strategy']) === 'hot_cities')>全国重点热门城市优先</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">单页互链数量上限</label>
                        <input name="interlink_rules[matrix_max_links]" type="number" min="0" max="30" value="{{ old('interlink_rules.matrix_max_links', $interlinkRules['matrix_max_links']) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">文章推荐内链池范围</label>
                        <select name="interlink_rules[article_link_pool_scope]" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                            <option value="current_subsite" @selected(old('interlink_rules.article_link_pool_scope', $interlinkRules['article_link_pool_scope']) === 'current_subsite')>仅当前分站文章</option>
                            <option value="same_province" @selected(old('interlink_rules.article_link_pool_scope', $interlinkRules['article_link_pool_scope']) === 'same_province')>同省分站池</option>
                            <option value="global_pool" @selected(old('interlink_rules.article_link_pool_scope', $interlinkRules['article_link_pool_scope']) === 'global_pool')>接入全局内链池</option>
                            <option value="disabled" @selected(old('interlink_rules.article_link_pool_scope', $interlinkRules['article_link_pool_scope']) === 'disabled')>关闭文章内链池</option>
                        </select>
                    </div>
                </div>

                <div class="mt-4 flex flex-wrap gap-6">
                    <label class="inline-flex cursor-pointer items-center gap-2 text-sm text-gray-700">
                        <input type="checkbox" name="interlink_rules[enable_city_matrix]" value="1" @checked(old('interlink_rules.enable_city_matrix', $interlinkRules['enable_city_matrix'])) class="h-4 w-4 rounded border-gray-300 text-blue-600">
                        开启分站页脚城市矩阵互链
                    </label>
                    <label class="inline-flex cursor-pointer items-center gap-2 text-sm text-gray-700">
                        <input type="checkbox" name="interlink_rules[link_back_to_primary]" value="1" @checked(old('interlink_rules.link_back_to_primary', $interlinkRules['link_back_to_primary'])) class="h-4 w-4 rounded border-gray-300 text-blue-600">
                        分站显示返回主站链接
                    </label>
                    <label class="inline-flex cursor-pointer items-center gap-2 text-sm text-gray-700">
                        <input type="checkbox" name="interlink_rules[primary_city_directory_enabled]" value="1" @checked(old('interlink_rules.primary_city_directory_enabled', $interlinkRules['primary_city_directory_enabled'])) class="h-4 w-4 rounded border-gray-300 text-blue-600">
                        主站开放全国城市分站目录页（/cities）
                    </label>
                </div>
            </section>

            {{-- 6. 默认城市介绍模板 --}}
            <section class="rounded-xl border border-gray-200 bg-white p-6 shadow-xs">
                <h2 class="text-base font-semibold text-gray-900">6. 默认城市介绍模板</h2>
                <p class="mt-1 text-xs text-gray-500">未单独编辑城市介绍的分站将自动使用本模板渲染 /about 页面，也可在「内容管理 → 分站内容」逐城自定义或批量 AI 改写。</p>

                <div class="mt-4 space-y-4">
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div>
                            <label class="block text-sm font-medium text-gray-700">介绍页标题模板</label>
                            <input name="city_intro_template[title_template]" value="{{ old('city_intro_template.title_template', $introTemplate['title_template']) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700">统一公开联系邮箱（可选）</label>
                            <input name="city_intro_template[contact_email]" type="email" value="{{ old('city_intro_template.contact_email', $introTemplate['contact_email'] ?? '') }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                        </div>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">城市简介短文案模板</label>
                        <textarea name="city_intro_template[summary_template]" rows="2" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">{{ old('city_intro_template.summary_template', $introTemplate['summary_template']) }}</textarea>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">城市介绍正文模板（支持 Markdown 与城市变量）</label>
                        <textarea name="city_intro_template[body_template]" rows="6" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 font-mono text-sm shadow-sm">{{ old('city_intro_template.body_template', $introTemplate['body_template']) }}</textarea>
                    </div>
                </div>
            </section>

            <div class="flex items-center justify-end gap-3">
                <a href="{{ route('admin.distribution.city-subsites.index') }}" class="inline-flex min-h-10 items-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50">取消</a>
                <button type="submit" class="inline-flex min-h-10 items-center rounded-md bg-blue-600 px-6 text-sm font-medium text-white hover:bg-blue-700">保存全部规则</button>
            </div>
        </form>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            document.querySelectorAll('[data-fill-daily]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const input = document.getElementById('daily_rollout_limit');
                    if (input) input.value = btn.dataset.fillDaily;
                });
            });

            const checkBtn = document.querySelector('[data-wildcard-check-btn]');
            const checkOut = document.querySelector('[data-wildcard-check-result]');
            checkBtn?.addEventListener('click', async () => {
                checkBtn.disabled = true;
                checkOut.textContent = '正在检测泛解析 DNS 记录...';
                try {
                    const res = await fetch(checkBtn.dataset.checkUrl, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                        },
                        body: JSON.stringify({ sample_slug: 'beijing' }),
                    });
                    const data = await res.json();
                    checkOut.textContent = data.message || '检测完成';
                    checkOut.className = `text-xs font-medium ${data.ok ? 'text-emerald-700' : 'text-amber-700'}`;
                } catch {
                    checkOut.textContent = '检测请求失败，请检查网络连接。';
                    checkOut.className = 'text-xs font-medium text-red-600';
                } finally {
                    checkBtn.disabled = false;
                }
            });

            const previewBox = document.querySelector('[data-tdk-preview]');
            if (previewBox) {
                const vars = {
                    '{city}': '昆山市',
                    '{city_short}': '昆山',
                    '{province}': '江苏省',
                    '{province_short}': '江苏',
                    '{parent_city}': '苏州市',
                    '{parent_city_short}': '苏州',
                    '{province_city}': '江苏省苏州市昆山市',
                    '{site_name}': previewBox.dataset.siteName || 'GEOFlow',
                    '{site_subtitle}': previewBox.dataset.siteSubtitle || '行业知识与本地服务',
                    '{category}': '行业资讯',
                    '{title}': '企业如何系统推进 GEO 优化',
                    '{topic}': 'AI 搜索实践专题',
                };
                const render = (tpl) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(k).join(v), tpl || '');
                const syncPreview = () => {
                    previewBox.querySelector('[data-preview-home]').textContent = render(document.querySelector('[data-tdk-input="home_title"]')?.value);
                    previewBox.querySelector('[data-preview-category]').textContent = render(document.querySelector('[data-tdk-input="category_title"]')?.value);
                    previewBox.querySelector('[data-preview-article]').textContent = render(document.querySelector('[data-tdk-input="article_title"]')?.value);
                };
                document.querySelectorAll('[data-tdk-input]').forEach((i) => i.addEventListener('input', syncPreview));
                syncPreview();
            }
        });
    </script>
@endsection
