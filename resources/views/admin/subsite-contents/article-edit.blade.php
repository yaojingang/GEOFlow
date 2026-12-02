@extends('admin.layouts.app')

@section('content')
    <div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-0">
        <div>
            <a href="{{ route('admin.subsite-contents.index', ['tab' => 'articles', 'subsite_id' => $item->city_subsite_id]) }}" class="inline-flex min-h-9 items-center gap-1 text-sm font-medium text-gray-500 hover:text-gray-900">
                <i data-lucide="arrow-left" class="h-4 w-4"></i>
                返回分站内容列表
            </a>
            <h1 class="mt-1 text-2xl font-bold text-gray-900">编辑分站文章内容</h1>
            <p class="mt-1 text-sm text-gray-600">
                所属分站：<strong>{{ $item->subsite?->region?->name ?? $item->subsite?->slug }}</strong>（{{ $item->subsite?->hostname }}）· 修改仅覆盖当前分站展示，不修改主站源文章 #{{ $item->article_id }}。
            </p>
        </div>

        <form method="POST" action="{{ route('admin.subsite-contents.articles.update', $item) }}" class="space-y-5 rounded-xl border border-gray-200 bg-white p-6 shadow-xs">
            @csrf
            @method('PUT')

            <div class="rounded-lg border border-gray-100 bg-gray-50 p-4 text-xs text-gray-600">
                <div class="font-semibold text-gray-800">源文章信息（参考）</div>
                <div class="mt-1">原标题：{{ $item->article?->title }}</div>
                <div class="mt-0.5">栏目：{{ $item->article?->category?->name ?? '未分类' }}</div>
            </div>

            <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                <div>
                    <label for="status" class="block text-sm font-medium text-gray-700">分站展示状态</label>
                    <select id="status" name="status" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                        <option value="published" @selected(old('status', $item->status) === 'published')>已发布（前台可见）</option>
                        <option value="draft" @selected(old('status', $item->status) === 'draft')>草稿</option>
                        <option value="hidden" @selected(old('status', $item->status) === 'hidden')>已隐藏</option>
                    </select>
                </div>
                <div>
                    <label for="custom_keywords" class="block text-sm font-medium text-gray-700">分站专属关键词（留空继承原文）</label>
                    <input id="custom_keywords" name="custom_keywords" value="{{ old('custom_keywords', $item->custom_keywords) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                </div>
            </div>

            <div>
                <label for="custom_title" class="block text-sm font-medium text-gray-700">分站专属标题（留空跟随源文章标题）</label>
                <input id="custom_title" name="custom_title" value="{{ old('custom_title', $item->custom_title) }}" placeholder="{{ $item->article?->title }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
            </div>

            <div>
                <label for="custom_meta_description" class="block text-sm font-medium text-gray-700">分站专属 SEO 描述（留空继承原文）</label>
                <textarea id="custom_meta_description" name="custom_meta_description" rows="2" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">{{ old('custom_meta_description', $item->custom_meta_description) }}</textarea>
            </div>

            <div>
                <label for="custom_excerpt" class="block text-sm font-medium text-gray-700">分站专属摘要（留空继承原文）</label>
                <textarea id="custom_excerpt" name="custom_excerpt" rows="3" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">{{ old('custom_excerpt', $item->custom_excerpt) }}</textarea>
            </div>

            <div>
                <label for="custom_content" class="block text-sm font-medium text-gray-700">分站专属正文（Markdown，留空继承原文）</label>
                <textarea id="custom_content" name="custom_content" rows="12" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 font-mono text-sm shadow-sm">{{ old('custom_content', $item->custom_content) }}</textarea>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-4">
                <label class="inline-flex cursor-pointer items-center gap-2 text-xs text-gray-600">
                    <input type="checkbox" name="reset_overrides" value="1" class="h-4 w-4 rounded border-gray-300 text-blue-600">
                    清除独立覆写，恢复跟随源文章内容
                </label>
                <div class="flex items-center gap-2">
                    <a href="{{ route('admin.subsite-contents.index', ['tab' => 'articles']) }}" class="inline-flex min-h-10 items-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700">取消</a>
                    <button type="submit" class="inline-flex min-h-10 items-center rounded-md bg-blue-600 px-5 text-sm font-medium text-white hover:bg-blue-700">保存分站内容</button>
                </div>
            </div>
        </form>
    </div>
@endsection
