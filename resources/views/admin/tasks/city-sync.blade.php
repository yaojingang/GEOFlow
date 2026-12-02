@extends('admin.layouts.app')

@php
    $isEdit = $task !== null;
    $syncSource = (array) ($policyData['sync_source_config'] ?? []);
    $selectedCategories = array_map('intval', (array) old('source_category_ids', $syncSource['category_ids'] ?? []));
    $selectedSourceTasks = array_map('intval', (array) old('source_task_ids', $syncSource['source_task_ids'] ?? []));
@endphp

@section('content')
    <div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-0">
        <header class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <a href="{{ route('admin.tasks.index') }}" class="inline-flex min-h-9 items-center gap-1 text-sm font-medium text-gray-500 hover:text-gray-900">
                    <i data-lucide="arrow-left" class="h-4 w-4"></i>
                    返回任务管理
                </a>
                <h1 class="mt-1 text-2xl font-bold text-gray-900">{{ $isEdit ? '编辑分站内容同步任务' : '创建分站内容同步任务' }}</h1>
                <p class="mt-1 text-sm text-gray-600">无需重复消耗 AI 额度，将主站已发布的优质内容按计划自动同步更新到全国或指定省/市/县城市分站。</p>
            </div>
            @if (! $isEdit)
                <div class="flex flex-wrap gap-2 text-xs">
                    <a href="{{ route('admin.tasks.create') }}" class="rounded-md border border-gray-300 bg-white px-3 py-2 font-medium text-gray-700 hover:bg-gray-50">切换为文章任务</a>
                    <a href="{{ route('admin.tasks.create', ['content_type' => 'topic']) }}" class="rounded-md border border-gray-300 bg-white px-3 py-2 font-medium text-gray-700 hover:bg-gray-50">切换为专题任务</a>
                </div>
            @endif
        </header>

        <form method="POST" action="{{ $isEdit ? route('admin.tasks.update', ['taskId' => $task->id]) : route('admin.tasks.store') }}" class="space-y-6">
            @csrf
            @if ($isEdit) @method('PUT') @endif
            <input type="hidden" name="content_type" value="city_subsite_sync">

            <section class="rounded-xl border border-gray-200 bg-white p-6 shadow-xs">
                <h2 class="text-base font-semibold text-gray-900">1. 基础信息与同步频率</h2>
                <div class="mt-4 grid grid-cols-1 gap-5 md:grid-cols-2 lg:grid-cols-4">
                    <div class="md:col-span-2">
                        <label for="name" class="block text-sm font-medium text-gray-700">任务名称</label>
                        <input id="name" name="name" required value="{{ old('name', $task?->name) }}" placeholder="例如：华东城市分站每日内容同步" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                    </div>
                    <div>
                        <label for="status" class="block text-sm font-medium text-gray-700">任务状态</label>
                        <select id="status" name="status" class="mt-1 block w-full rounded-md border-gray-300 pl-3 py-2 text-sm shadow-sm">
                            <option value="paused" @selected(old('status', $task?->status ?? 'paused') === 'paused')>暂停（稍后手动启动）</option>
                            <option value="active" @selected(old('status', $task?->status ?? 'paused') === 'active')>立即启用调度</option>
                        </select>
                    </div>
                    <div>
                        <label for="publish_interval_minutes" class="block text-sm font-medium text-gray-700">同步周期（分钟）</label>
                        <input id="publish_interval_minutes" name="publish_interval_minutes" type="number" min="1" max="43200" required value="{{ old('publish_interval_minutes', $task ? max(1, (int) round(($task->publish_interval ?: 3600) / 60)) : 60) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                    </div>
                    <div>
                        <label for="batch_size" class="block text-sm font-medium text-gray-700">每轮同步源文章数</label>
                        <input id="batch_size" name="batch_size" type="number" min="1" max="50" required value="{{ old('batch_size', $syncSource['batch_size'] ?? 3) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                    </div>
                    <div>
                        <label for="article_limit" class="block text-sm font-medium text-gray-700">累计同步上限</label>
                        <input id="article_limit" name="article_limit" type="number" min="1" max="100000" required value="{{ old('article_limit', $task?->article_limit ?? 500) }}" class="mt-1 block w-full rounded-md border-gray-300 px-3 py-2 text-sm shadow-sm">
                    </div>
                    <div class="flex items-end pb-2">
                        <label class="inline-flex cursor-pointer items-center gap-2 text-sm text-gray-700">
                            <input type="hidden" name="skip_already_synced" value="0">
                            <input type="checkbox" name="skip_already_synced" value="1" @checked(filter_var(old('skip_already_synced', $syncSource['skip_already_synced'] ?? true), FILTER_VALIDATE_BOOLEAN)) class="h-4 w-4 rounded border-gray-300 text-blue-600">
                            跳过本任务已同步文章
                        </label>
                    </div>
                    <div class="flex items-end pb-2">
                        <label class="inline-flex cursor-pointer items-center gap-2 text-sm text-gray-700">
                            <input type="hidden" name="is_loop" value="0">
                            <input type="checkbox" name="is_loop" value="1" @checked(filter_var(old('is_loop', (bool) ($task?->is_loop ?? true)), FILTER_VALIDATE_BOOLEAN)) class="h-4 w-4 rounded border-gray-300 text-blue-600">
                            持续循环监听新发布文章
                        </label>
                    </div>
                </div>
            </section>

            <section class="rounded-xl border border-gray-200 bg-white p-6 shadow-xs">
                <h2 class="text-base font-semibold text-gray-900">2. 源内容筛选范围（留空默认同步全站已发布文章）</h2>
                <div class="mt-4 grid grid-cols-1 gap-6 md:grid-cols-2">
                    <div>
                        <div class="text-sm font-medium text-gray-700">限定栏目（可多选）</div>
                        <div class="mt-2 max-h-44 space-y-1.5 overflow-y-auto rounded-lg border border-gray-200 p-3 text-sm">
                            @forelse ($categories as $cat)
                                <label class="flex cursor-pointer items-center gap-2">
                                    <input type="checkbox" name="source_category_ids[]" value="{{ $cat->id }}" @checked(in_array((int) $cat->id, $selectedCategories, true)) class="h-4 w-4 rounded border-gray-300 text-blue-600">
                                    <span>{{ $cat->name }}</span>
                                </label>
                            @empty
                                <span class="text-xs text-gray-400">暂无栏目</span>
                            @endforelse
                        </div>
                    </div>
                    <div>
                        <div class="text-sm font-medium text-gray-700">限定来源生成任务（可多选）</div>
                        <div class="mt-2 max-h-44 space-y-1.5 overflow-y-auto rounded-lg border border-gray-200 p-3 text-sm">
                            @forelse ($sourceTasks as $st)
                                <label class="flex cursor-pointer items-center gap-2">
                                    <input type="checkbox" name="source_task_ids[]" value="{{ $st->id }}" @checked(in_array((int) $st->id, $selectedSourceTasks, true)) class="h-4 w-4 rounded border-gray-300 text-blue-600">
                                    <span class="truncate">#{{ $st->id }} · {{ $st->name }}</span>
                                </label>
                            @empty
                                <span class="text-xs text-gray-400">暂无文章任务</span>
                            @endforelse
                        </div>
                    </div>
                </div>
            </section>

            <section class="rounded-xl border border-gray-200 bg-white p-6 shadow-xs">
                <h2 class="text-base font-semibold text-gray-900">3. 目标城市分站与路由模式</h2>
                @include('admin.tasks.partials.city-subsite-policy', [
                    'policyData' => $policyData,
                    'onlineCitySubsitesCount' => $onlineCitySubsitesCount,
                    'alwaysEnabled' => true,
                ])
            </section>

            <div class="flex justify-end gap-3">
                <a href="{{ route('admin.tasks.index') }}" class="inline-flex min-h-10 items-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700">取消</a>
                <button type="submit" class="inline-flex min-h-10 items-center rounded-md bg-blue-600 px-6 text-sm font-medium text-white hover:bg-blue-700">
                    {{ $isEdit ? '保存同步任务' : '创建分站同步任务' }}
                </button>
            </div>
        </form>
    </div>
@endsection
