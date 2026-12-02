@extends('admin.layouts.app')

@section('content')
    <div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-0">
        <div>
            <a href="{{ route('admin.subsite-contents.index', ['tab' => 'intros']) }}" class="inline-flex min-h-9 items-center gap-1 text-sm font-medium text-gray-500 hover:text-gray-900">
                <i data-lucide="arrow-left" class="h-4 w-4"></i>
                返回城市介绍列表
            </a>
            <h1 class="mt-1 text-2xl font-bold text-gray-900">编辑「{{ $subsite->region?->name ?? $subsite->slug }}」城市介绍</h1>
            <p class="mt-1 text-sm text-gray-600">对应前台页面：<span class="font-mono text-blue-600">{{ $subsite->baseUrl() }}/about</span>（留空将自动使用默认全局模板）。</p>
        </div>

        <form method="POST" action="{{ route('admin.subsite-contents.intros.update', $subsite) }}" class="space-y-5 rounded-xl border border-gray-200 bg-white p-6 shadow-xs">
            @csrf
            @method('PUT')

            <details class="rounded-lg border border-gray-200 bg-gray-50">
                <summary class="gf-disclosure cursor-pointer py-3 text-xs font-semibold text-gray-700">查看默认全局模板渲染效果（供参考）</summary>
                <div class="space-y-2 border-t border-gray-200 p-4 text-xs text-gray-700">
                    <div><strong>默认标题：</strong>{{ $defaultRendered['title'] }}</div>
                    <div><strong>默认摘要：</strong>{{ $defaultRendered['summary'] }}</div>
                    <pre class="whitespace-pre-wrap rounded bg-white p-3 font-mono text-xs text-gray-600">{{ $defaultRendered['body'] }}</pre>
                </div>
            </details>

            <div>
                <label class="block text-sm font-medium text-gray-700">介绍页标题</label>
                <input name="intro_title" value="{{ old('intro_title', $subsite->intro_title) }}" placeholder="{{ $defaultRendered['title'] }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">城市简介摘要</label>
                <textarea name="intro_summary" rows="3" placeholder="{{ $defaultRendered['summary'] }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">{{ old('intro_summary', $subsite->intro_summary) }}</textarea>
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700">城市介绍正文（Markdown）</label>
                <textarea name="intro_content" rows="10" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 font-mono text-sm shadow-sm">{{ old('intro_content', $subsite->intro_content) }}</textarea>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-4">
                <label class="inline-flex cursor-pointer items-center gap-2 text-xs text-gray-600">
                    <input type="checkbox" name="reset_default" value="1" class="h-4 w-4 rounded border-gray-300 text-blue-600">
                    恢复使用默认全局模板
                </label>
                <div class="flex items-center gap-2">
                    <a href="{{ route('admin.subsite-contents.index', ['tab' => 'intros']) }}" class="inline-flex min-h-10 items-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700">取消</a>
                    <button type="submit" class="inline-flex min-h-10 items-center rounded-md bg-blue-600 px-5 text-sm font-medium text-white hover:bg-blue-700">保存城市介绍</button>
                </div>
            </div>
        </form>
    </div>
@endsection
