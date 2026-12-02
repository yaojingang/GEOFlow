@extends('admin.layouts.app')

@section('content')
    <div class="space-y-6 px-4 sm:px-0">
        <header class="flex flex-col gap-4 xl:flex-row xl:items-center xl:justify-between">
            <div class="min-w-0 flex-1">
                <div class="sr-only">
                    <h1>{{ __('admin_pages.subsite_contents') }}</h1>
                    <p>统一管理全国城市分站的文章覆写、分站专题页与城市介绍内容。</p>
                </div>
                <x-admin.v3.articles-subnav active="subsite-contents" />
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-2">
                <a href="{{ route('admin.distribution.city-subsites.index') }}" class="inline-flex min-h-10 items-center gap-2 rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    <i data-lucide="map-pinned" class="h-4 w-4"></i>
                    城市分站管理
                </a>
                @if ($tab === 'articles')
                    <button type="button" data-subsite-modal-open="manual-assign" class="inline-flex min-h-10 items-center gap-2 rounded-md bg-blue-600 px-4 text-sm font-medium text-white hover:bg-blue-700">
                        <i data-lucide="send" class="h-4 w-4"></i>
                        手动推送文章到分站
                    </button>
                @elseif ($tab === 'topics')
                    <button type="button" data-subsite-modal-open="copy-topic" class="inline-flex min-h-10 items-center gap-2 rounded-md bg-blue-600 px-4 text-sm font-medium text-white hover:bg-blue-700">
                        <i data-lucide="copy-plus" class="h-4 w-4"></i>
                        批量复制主站专题到分站
                    </button>
                @endif
            </div>
        </header>

        @if (session('message'))
            <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('message') }}</div>
        @endif

        <div class="flex flex-wrap items-center gap-2 border-b border-gray-200 pb-3">
            <a href="{{ route('admin.subsite-contents.index', ['tab' => 'articles']) }}"
               @class([
                   'inline-flex min-h-9 items-center gap-2 rounded-lg px-3.5 text-sm font-semibold transition',
                   'bg-blue-600 text-white' => $tab === 'articles',
                   'bg-white text-gray-600 border border-gray-200 hover:bg-gray-50' => $tab !== 'articles',
               ])>
                分站文章 <span class="tabular-nums opacity-80">({{ $stats['articles'] }})</span>
            </a>
            <a href="{{ route('admin.subsite-contents.index', ['tab' => 'topics']) }}"
               @class([
                   'inline-flex min-h-9 items-center gap-2 rounded-lg px-3.5 text-sm font-semibold transition',
                   'bg-blue-600 text-white' => $tab === 'topics',
                   'bg-white text-gray-600 border border-gray-200 hover:bg-gray-50' => $tab !== 'topics',
               ])>
                分站专题 <span class="tabular-nums opacity-80">({{ $stats['topics'] }})</span>
            </a>
            <a href="{{ route('admin.subsite-contents.index', ['tab' => 'intros']) }}"
               @class([
                   'inline-flex min-h-9 items-center gap-2 rounded-lg px-3.5 text-sm font-semibold transition',
                   'bg-blue-600 text-white' => $tab === 'intros',
                   'bg-white text-gray-600 border border-gray-200 hover:bg-gray-50' => $tab !== 'intros',
               ])>
                城市介绍 <span class="tabular-nums opacity-80">({{ $stats['intros_custom'] }}/{{ $stats['subsites_total'] }})</span>
            </a>
        </div>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-xs">
            <form method="GET" class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-5">
                <input type="hidden" name="tab" value="{{ $tab }}">
                <div>
                    <label class="block text-xs font-medium text-gray-600">省份</label>
                    <select name="province" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                        <option value="">全部省份</option>
                        @foreach ($provinces as $prov)
                            <option value="{{ $prov->adcode }}" @selected($filters['province'] === $prov->adcode)>{{ $prov->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">城市分站</label>
                    <select name="subsite_id" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                        <option value="">全部分站</option>
                        @foreach ($subsiteOptions as $opt)
                            <option value="{{ $opt->id }}" @selected($filters['subsite_id'] === (int) $opt->id)>
                                {{ $opt->region?->name ?? $opt->slug }} ({{ $opt->hostname }})
                            </option>
                        @endforeach
                    </select>
                </div>
                @if ($tab === 'articles')
                    <div>
                        <label class="block text-xs font-medium text-gray-600">发布状态</label>
                        <select name="status" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                            <option value="">全部状态</option>
                            <option value="published" @selected($filters['status'] === 'published')>已发布</option>
                            <option value="draft" @selected($filters['status'] === 'draft')>草稿</option>
                            <option value="hidden" @selected($filters['status'] === 'hidden')>已隐藏</option>
                        </select>
                    </div>
                @elseif ($tab === 'intros')
                    <div>
                        <label class="block text-xs font-medium text-gray-600">介绍来源</label>
                        <select name="status" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                            <option value="">全部来源</option>
                            <option value="template" @selected($filters['status'] === 'template')>使用默认模板</option>
                            <option value="manual" @selected($filters['status'] === 'manual')>已人工自定义</option>
                            <option value="ai_generated" @selected($filters['status'] === 'ai_generated')>AI 本地化生成</option>
                        </select>
                    </div>
                @endif
                <div>
                    <label class="block text-xs font-medium text-gray-600">关键词搜索</label>
                    <input name="search" value="{{ $filters['search'] }}" placeholder="标题 / 城市名..." class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                </div>
                <div class="flex items-end gap-2">
                    <button type="submit" class="inline-flex min-h-10 flex-1 items-center justify-center rounded-md bg-blue-600 px-4 text-sm font-medium text-white hover:bg-blue-700">筛选</button>
                    <a href="{{ route('admin.subsite-contents.index', ['tab' => $tab]) }}" class="inline-flex min-h-10 items-center justify-center rounded-md border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 hover:bg-gray-50">重置</a>
                </div>
            </form>
        </section>

        @if ($tab === 'articles')
            <form method="POST" action="{{ route('admin.subsite-contents.articles.batch') }}" class="space-y-3">
                @csrf
                <div class="flex flex-wrap items-center gap-2 rounded-lg border border-gray-200 bg-white px-4 py-3">
                    <select name="action" aria-label="批量操作" class="rounded-md border-gray-300 pl-3 py-1.5 text-sm shadow-sm">
                        <option value="publish">批量发布</option>
                        <option value="hide">批量隐藏</option>
                        <option value="transfer">转移到指定城市分站</option>
                        <option value="delete">批量从分站移除</option>
                    </select>
                    <select name="target_subsite_id" aria-label="转移目标分站" class="rounded-md border-gray-300 pl-3 py-1.5 text-sm shadow-sm">
                        <option value="">（转移时选择目标分站）</option>
                        @foreach ($subsiteOptions as $opt)
                            <option value="{{ $opt->id }}">{{ $opt->region?->name ?? $opt->slug }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="inline-flex min-h-9 items-center rounded-md border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 hover:bg-gray-50">执行</button>
                </div>

                <div class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-xs">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-left text-xs font-medium uppercase text-gray-500">
                                <tr>
                                    <th class="w-10 px-4 py-3"><input type="checkbox" data-sc-all class="h-4 w-4 rounded border-gray-300 text-blue-600"></th>
                                    <th class="px-4 py-3">文章标题（分站生效版）</th>
                                    <th class="px-4 py-3">所属城市分站</th>
                                    <th class="px-4 py-3">来源与状态</th>
                                    <th class="px-4 py-3 text-right">操作</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @forelse ($articles as $item)
                                    <tr class="hover:bg-gray-50/70">
                                        <td class="px-4 py-3"><input type="checkbox" name="item_ids[]" value="{{ $item->id }}" data-sc-item class="h-4 w-4 rounded border-gray-300 text-blue-600"></td>
                                        <td class="px-4 py-3">
                                            <div class="font-medium text-gray-900">{{ $item->effectiveTitle() }}</div>
                                            <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-gray-500">
                                                <span>源文章 #{{ $item->article_id }}</span>
                                                @if ($item->hasOverrides())
                                                    <span class="rounded bg-violet-50 px-1.5 py-0.5 text-violet-700">已独立覆写</span>
                                                @endif
                                                @if ($item->task)
                                                    <span>任务：{{ $item->task->name }}</span>
                                                @endif
                                            </div>
                                        </td>
                                        <td class="px-4 py-3">
                                            <div class="font-medium text-gray-900">{{ $item->subsite?->region?->name ?? $item->subsite?->slug }}</div>
                                            <div class="text-xs font-mono text-gray-500">{{ $item->subsite?->hostname }}</div>
                                        </td>
                                        <td class="px-4 py-3 text-xs">
                                            <span @class([
                                                'inline-flex rounded-full px-2 py-0.5 font-medium',
                                                'bg-emerald-50 text-emerald-700' => $item->status === 'published',
                                                'bg-amber-50 text-amber-700' => $item->status === 'draft',
                                                'bg-gray-100 text-gray-600' => $item->status === 'hidden',
                                            ])>{{ $item->status }}</span>
                                            <div class="mt-1 text-gray-500">{{ $item->source_type }} · {{ $item->published_at?->format('Y-m-d H:i') }}</div>
                                        </td>
                                        <td class="px-4 py-3 text-right text-xs font-medium">
                                            <a href="{{ route('admin.subsite-contents.articles.edit', $item) }}" class="text-blue-600 hover:text-blue-800">编辑分站版</a>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="px-6 py-12 text-center text-sm text-gray-500">暂无分站文章，可通过任务自动分发或点击右上角手动推送文章。</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
                {{ $articles->links() }}
            </form>
        @elseif ($tab === 'topics')
            <div class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-xs">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 text-left text-xs font-medium uppercase text-gray-500">
                            <tr>
                                <th class="px-4 py-3">专题标题</th>
                                <th class="px-4 py-3">所属城市分站</th>
                                <th class="px-4 py-3">状态</th>
                                <th class="px-4 py-3 text-right">操作</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @forelse ($topics as $topic)
                                @php($sid = (int) substr((string) $topic->site_key, 5))
                                @php($sub = $topicSubsites[$sid] ?? null)
                                <tr class="hover:bg-gray-50/70">
                                    <td class="px-4 py-3">
                                        <div class="font-medium text-gray-900">{{ $topic->title }}</div>
                                        <div class="mt-0.5 text-xs font-mono text-gray-500">/topics/{{ $topic->slug }}</div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="font-medium text-gray-900">{{ $sub?->region?->name ?? $topic->site_key }}</div>
                                        <div class="text-xs font-mono text-gray-500">{{ $sub?->hostname }}</div>
                                    </td>
                                    <td class="px-4 py-3 text-xs">
                                        <span class="rounded-full px-2 py-0.5 font-medium {{ $topic->public_revision_id ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700' }}">
                                            {{ $topic->public_revision_id ? '已公开' : '草稿' }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right text-xs font-medium">
                                        <a href="{{ route('admin.topics.edit', ['topic' => $topic->id]) }}" class="text-blue-600 hover:text-blue-800">编辑专题</a>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="px-6 py-12 text-center text-sm text-gray-500">暂无分站专题，可点击右上角从主站专题批量复制到指定省市分站。</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            {{ $topics->links() }}
        @else
            <div class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-xs">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 text-left text-xs font-medium uppercase text-gray-500">
                            <tr>
                                <th class="px-4 py-3">城市分站</th>
                                <th class="px-4 py-3">介绍来源</th>
                                <th class="px-4 py-3">当前标题 / 摘要</th>
                                <th class="px-4 py-3 text-right">操作</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @forelse ($intros as $sub)
                                <tr class="hover:bg-gray-50/70">
                                    <td class="px-4 py-3">
                                        <div class="font-medium text-gray-900">{{ $sub->region?->name ?? $sub->slug }}</div>
                                        <div class="text-xs font-mono text-gray-500">{{ $sub->hostname }}</div>
                                    </td>
                                    <td class="px-4 py-3 text-xs">
                                        <span class="rounded-full px-2.5 py-0.5 font-medium {{ $sub->intro_source === 'template' ? 'bg-gray-100 text-gray-700' : 'bg-blue-50 text-blue-700' }}">
                                            {{ $sub->intro_source === 'template' ? '默认全局模板' : ($sub->intro_source === 'ai_generated' ? 'AI 本地化' : '人工自定义') }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-xs text-gray-600">
                                        <div class="font-medium text-gray-900">{{ $sub->intro_title ?: '（跟随全局介绍标题模板）' }}</div>
                                        <div class="mt-0.5 line-clamp-1 text-gray-500">{{ $sub->intro_summary ?: '（跟随全局城市简介模板）' }}</div>
                                    </td>
                                    <td class="px-4 py-3 text-right text-xs font-medium">
                                        <a href="{{ route('admin.subsite-contents.intros.edit', $sub) }}" class="text-blue-600 hover:text-blue-800">编辑城市介绍</a>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="px-6 py-12 text-center text-sm text-gray-500">尚未绑定任何城市分站。</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            {{ $intros->links() }}
        @endif
    </div>

    {{-- 手动推送文章弹窗 --}}
    @if ($tab === 'articles')
        <div data-subsite-modal="manual-assign" class="fixed inset-0 z-50 hidden items-center justify-center overflow-y-auto px-4 py-6" role="dialog" aria-modal="true">
            <div class="fixed inset-0 bg-[rgba(15,23,42,0.5)]" data-subsite-modal-close></div>
            <div class="relative mx-auto flex max-h-[calc(100dvh-3rem)] w-full max-w-4xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
                <form method="POST" action="{{ route('admin.subsite-contents.articles.manual-assign') }}" class="flex max-h-[calc(100dvh-3rem)] flex-col">
                    @csrf
                    <div class="flex items-center justify-between border-b border-gray-200 px-6 py-4">
                        <h2 class="text-lg font-semibold text-gray-900">手动推送文章到城市分站</h2>
                        <button type="button" data-subsite-modal-close class="rounded p-1.5 text-gray-400 hover:bg-gray-100"><i data-lucide="x" class="h-5 w-5"></i></button>
                    </div>
                    <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-6 py-5">
                        <div>
                            <label class="block text-sm font-medium text-gray-700">选择要推送的文章</label>
                            <select name="article_id" required class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                                <option value="">请选择已发布文章</option>
                                @foreach ($primaryArticles as $pa)
                                    <option value="{{ $pa->id }}">#{{ $pa->id }} · {{ $pa->title }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700">分站标题模板（可选，留空保持原标题）</label>
                            <input name="title_template" placeholder="例如：{city_short}{title}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                        </div>
                        <div>
                            <label class="mb-2 block text-sm font-medium text-gray-700">选择目标省 / 市 / 县分站</label>
                            <x-admin.city-region-picker id="manual-assign-picker" input-name="adcodes[]" :only-active-subsites="false" />
                        </div>
                    </div>
                    <div class="flex justify-end gap-3 border-t border-gray-200 px-6 py-4">
                        <button type="button" data-subsite-modal-close class="inline-flex min-h-10 items-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700">取消</button>
                        <button type="submit" class="inline-flex min-h-10 items-center rounded-md bg-blue-600 px-5 text-sm font-medium text-white hover:bg-blue-700">确认推送</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- 复制专题弹窗 --}}
    @if ($tab === 'topics')
        <div data-subsite-modal="copy-topic" class="fixed inset-0 z-50 hidden items-center justify-center overflow-y-auto px-4 py-6" role="dialog" aria-modal="true">
            <div class="fixed inset-0 bg-[rgba(15,23,42,0.5)]" data-subsite-modal-close></div>
            <div class="relative mx-auto flex max-h-[calc(100dvh-3rem)] w-full max-w-4xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
                <form method="POST" action="{{ route('admin.subsite-contents.topics.copy') }}" class="flex max-h-[calc(100dvh-3rem)] flex-col">
                    @csrf
                    <div class="flex items-center justify-between border-b border-gray-200 px-6 py-4">
                        <h2 class="text-lg font-semibold text-gray-900">批量复制主站专题到城市分站</h2>
                        <button type="button" data-subsite-modal-close class="rounded p-1.5 text-gray-400 hover:bg-gray-100"><i data-lucide="x" class="h-5 w-5"></i></button>
                    </div>
                    <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-6 py-5">
                        <div>
                            <label class="block text-sm font-medium text-gray-700">选择主站专题</label>
                            <select name="source_topic_id" required class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                                <option value="">请选择主站专题</option>
                                @foreach ($primaryTopics as $pt)
                                    <option value="{{ $pt->id }}">#{{ $pt->id }} · {{ $pt->title }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div>
                                <label class="block text-sm font-medium text-gray-700">分站专题标题模板</label>
                                <input name="title_template" value="{city_short}{topic}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                            </div>
                            <div class="flex items-end pb-2">
                                <label class="inline-flex cursor-pointer items-center gap-2 text-sm text-gray-700">
                                    <input type="checkbox" name="publish_immediately" value="1" checked class="h-4 w-4 rounded border-gray-300 text-blue-600">
                                    生成后立即公开到对应分站
                                </label>
                            </div>
                        </div>
                        <div>
                            <label class="mb-2 block text-sm font-medium text-gray-700">选择目标省 / 市 / 县分站</label>
                            <x-admin.city-region-picker id="copy-topic-picker" input-name="adcodes[]" />
                        </div>
                    </div>
                    <div class="flex justify-end gap-3 border-t border-gray-200 px-6 py-4">
                        <button type="button" data-subsite-modal-close class="inline-flex min-h-10 items-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700">取消</button>
                        <button type="submit" class="inline-flex min-h-10 items-center rounded-md bg-blue-600 px-5 text-sm font-medium text-white hover:bg-blue-700">开始批量生成</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            document.querySelectorAll('[data-subsite-modal-open]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const modal = document.querySelector(`[data-subsite-modal="${btn.dataset.subsiteModalOpen}"]`);
                    modal?.classList.remove('hidden');
                    modal?.classList.add('flex');
                });
            });
            document.querySelectorAll('[data-subsite-modal-close]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    btn.closest('[data-subsite-modal]')?.classList.add('hidden');
                    btn.closest('[data-subsite-modal]')?.classList.remove('flex');
                });
            });
            const all = document.querySelector('[data-sc-all]');
            const items = document.querySelectorAll('[data-sc-item]');
            all?.addEventListener('change', () => items.forEach((cb) => { cb.checked = all.checked; }));
        });
    </script>
@endsection
