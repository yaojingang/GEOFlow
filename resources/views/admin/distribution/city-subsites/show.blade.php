@extends('admin.layouts.app')

@section('content')
    <div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-0">
        <header class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <a href="{{ route('admin.distribution.city-subsites.index') }}" class="inline-flex min-h-9 items-center gap-1 text-sm font-medium text-gray-500 hover:text-gray-900">
                    <i data-lucide="arrow-left" class="h-4 w-4"></i>
                    返回城市分站列表
                </a>
                <div class="mt-1 flex flex-wrap items-center gap-2.5">
                    <h1 class="text-2xl font-bold text-gray-900">{{ $subsite->region?->name ?? $subsite->slug }}分站</h1>
                    <span class="rounded-full bg-blue-50 px-2.5 py-0.5 text-xs font-semibold text-blue-700">{{ $subsite->statusLabel() }}</span>
                    <span class="rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-600">{{ $subsite->indexing_status }}</span>
                </div>
                <p class="mt-1 text-sm text-gray-600">
                    <a href="{{ $subsite->baseUrl() }}" target="_blank" rel="noopener noreferrer" class="font-mono text-blue-600 hover:underline">{{ $subsite->baseUrl() }}</a>
                    · {{ $subsite->region?->province?->name }} · {{ $subsite->region?->kindLabel() }} ({{ $subsite->region_adcode }})
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if ($subsite->status !== 'online')
                    <form method="POST" action="{{ route('admin.distribution.city-subsites.action', [$subsite, 'launch']) }}">
                        @csrf
                        <button type="submit" class="inline-flex min-h-10 items-center rounded-md bg-emerald-600 px-4 text-sm font-medium text-white hover:bg-emerald-700">立即上线</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('admin.distribution.city-subsites.action', [$subsite, 'pause']) }}">
                        @csrf
                        <button type="submit" class="inline-flex min-h-10 items-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50">暂停更新</button>
                    </form>
                @endif
                <form method="POST" action="{{ route('admin.distribution.city-subsites.action', [$subsite, 'offline']) }}">
                    @csrf
                    <button type="submit" class="inline-flex min-h-10 items-center rounded-md border border-amber-300 bg-amber-50 px-4 text-sm font-medium text-amber-800 hover:bg-amber-100">下线维护</button>
                </form>
                <a href="{{ route('admin.subsite-contents.index', ['subsite_id' => $subsite->id]) }}" class="inline-flex min-h-10 items-center rounded-md border border-blue-200 bg-blue-50 px-4 text-sm font-medium text-blue-700 hover:bg-blue-100">管理分站内容</a>
            </div>
        </header>

        @if (session('message'))
            <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('message') }}</div>
        @endif

        <div class="grid grid-cols-2 gap-4 md:grid-cols-4">
            <div class="rounded-lg border border-gray-200 bg-white p-4">
                <div class="text-xs text-gray-500">分站文章</div>
                <div class="mt-1 text-2xl font-semibold tabular-nums text-gray-900">{{ (int) $subsite->article_count }}</div>
            </div>
            <div class="rounded-lg border border-gray-200 bg-white p-4">
                <div class="text-xs text-gray-500">分站专题</div>
                <div class="mt-1 text-2xl font-semibold tabular-nums text-gray-900">{{ (int) $subsite->topic_count }}</div>
            </div>
            <div class="rounded-lg border border-gray-200 bg-white p-4">
                <div class="text-xs text-gray-500">累计访问 PV</div>
                <div class="mt-1 text-2xl font-semibold tabular-nums text-gray-900">{{ (int) $viewCount }}</div>
            </div>
            <div class="rounded-lg border border-gray-200 bg-white p-4">
                <div class="text-xs text-gray-500">线索提交</div>
                <div class="mt-1 text-2xl font-semibold tabular-nums text-gray-900">{{ (int) $leadCount }}</div>
            </div>
        </div>

        <form method="POST" action="{{ route('admin.distribution.city-subsites.update', $subsite) }}" class="space-y-6 rounded-xl border border-gray-200 bg-white p-6 shadow-xs">
            @csrf
            @method('PUT')
            <h2 class="text-base font-semibold text-gray-900">单站独立覆写配置（留空自动继承全局规则）</h2>

            <div class="grid grid-cols-1 gap-5 md:grid-cols-3">
                <div>
                    <label for="slug" class="block text-sm font-medium text-gray-700">二级域名前缀（Slug）</label>
                    <input id="slug" name="slug" required value="{{ old('slug', $subsite->slug) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 font-mono text-sm shadow-sm">
                    <p class="mt-1 text-xs text-gray-500">完整域名：{slug}.{{ $config?->root_domain }}</p>
                </div>
                <div>
                    <label for="custom_theme_key" class="block text-sm font-medium text-gray-700">独立模板覆写</label>
                    <select id="custom_theme_key" name="custom_theme_key" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                        <option value="">跟随分站全局模板设置</option>
                        @foreach ($availableThemes as $theme)
                            <option value="{{ $theme['id'] }}" @selected(old('custom_theme_key', $subsite->custom_theme_key) === $theme['id'])>{{ $theme['name'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="indexing_status" class="block text-sm font-medium text-gray-700">搜索引擎索引状态</label>
                    <select id="indexing_status" name="indexing_status" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                        <option value="index" @selected(old('indexing_status', $subsite->indexing_status) === 'index')>允许索引（index）</option>
                        <option value="noindex" @selected(old('indexing_status', $subsite->indexing_status) === 'noindex')>禁止索引（noindex）</option>
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">自定义分站名称</label>
                    <input name="custom_site_name" value="{{ old('custom_site_name', $subsite->custom_site_name) }}" placeholder="留空按全局标题模板生成" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                </div>
                <div class="md:col-span-2">
                    <label class="block text-sm font-medium text-gray-700">自定义首页 SEO Title</label>
                    <input name="custom_seo_title" value="{{ old('custom_seo_title', $subsite->custom_seo_title) }}" placeholder="留空按全局 TDK 规则渲染" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                </div>
                <div class="md:col-span-3">
                    <label class="block text-sm font-medium text-gray-700">自定义 SEO Keywords</label>
                    <input name="custom_seo_keywords" value="{{ old('custom_seo_keywords', $subsite->custom_seo_keywords) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                </div>
                <div class="md:col-span-3">
                    <label class="block text-sm font-medium text-gray-700">自定义 SEO Description</label>
                    <textarea name="custom_seo_description" rows="2" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">{{ old('custom_seo_description', $subsite->custom_seo_description) }}</textarea>
                </div>
            </div>

            <div class="space-y-4 border-t border-gray-100 pt-5">
                <h3 class="text-sm font-semibold text-gray-900">城市介绍自定义（/about）</h3>
                <div>
                    <label class="block text-sm font-medium text-gray-700">城市介绍标题</label>
                    <input name="intro_title" value="{{ old('intro_title', $subsite->intro_title) }}" placeholder="留空使用默认城市介绍标题模板" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">城市简介摘要</label>
                    <textarea name="intro_summary" rows="2" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">{{ old('intro_summary', $subsite->intro_summary) }}</textarea>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">城市介绍正文（Markdown）</label>
                    <textarea name="intro_content" rows="6" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 font-mono text-sm shadow-sm">{{ old('intro_content', $subsite->intro_content) }}</textarea>
                </div>
            </div>

            <div class="flex justify-end">
                <button type="submit" class="inline-flex min-h-10 items-center rounded-md bg-blue-600 px-5 text-sm font-medium text-white hover:bg-blue-700">保存单站设置</button>
            </div>
        </form>

        <section class="rounded-xl border border-gray-200 bg-white p-6 shadow-xs">
            <div class="flex items-center justify-between gap-4 border-b border-gray-100 pb-3">
                <h2 class="text-base font-semibold text-gray-900">最近同步到本分站的文章</h2>
                <a href="{{ route('admin.subsite-contents.index', ['subsite_id' => $subsite->id]) }}" class="text-xs font-medium text-blue-600 hover:text-blue-800">查看全部</a>
            </div>
            @if ($recentArticles->isEmpty())
                <p class="py-8 text-center text-sm text-gray-500">该城市分站暂未分配文章。</p>
            @else
                <div class="divide-y divide-gray-100 text-sm">
                    @foreach ($recentArticles as $item)
                        <div class="flex flex-wrap items-center justify-between gap-2 py-3">
                            <div class="min-w-0 flex-1">
                                <div class="truncate font-medium text-gray-900">{{ $item->effectiveTitle() }}</div>
                                <div class="mt-0.5 text-xs text-gray-500">来源：{{ $item->source_type }} · 状态：{{ $item->status }}</div>
                            </div>
                            <a href="{{ route('admin.subsite-contents.articles.edit', $item) }}" class="text-xs font-medium text-blue-600 hover:text-blue-800">编辑分站版</a>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    </div>
@endsection
