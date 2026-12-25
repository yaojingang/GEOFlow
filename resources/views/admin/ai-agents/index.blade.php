@extends('admin.layouts.app')

@section('content')
    <section
        class="px-4 sm:px-0"
        data-ai-agents
        data-default-model-id="{{ $defaultModelId ?? '' }}"
        aria-labelledby="ai-agents-page-title"
    >
        <script type="application/json" data-ai-agents-labels>{!! \Illuminate\Support\Js::encode(__('ai-agents')) !!}</script>

        <div class="mb-8 flex flex-col items-start gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0">
                <h1 id="ai-agents-page-title" class="break-words text-2xl font-bold text-gray-900 text-balance">{{ __('ai-agents.page.title') }}</h1>
                <p class="mt-1 max-w-3xl text-pretty text-sm leading-6 text-gray-600">{{ __('ai-agents.page.subtitle') }}</p>
            </div>
            <a
                href="{{ route('admin.ai-workspace') }}"
                class="inline-flex min-h-10 shrink-0 items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 shadow-sm transition-[background-color,border-color,color,transform] duration-150 [@media(hover:hover)]:hover:border-blue-300 [@media(hover:hover)]:hover:bg-blue-50 [@media(hover:hover)]:hover:text-blue-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 active:scale-[0.96]"
            >
                <i data-lucide="message-square" class="h-4 w-4" aria-hidden="true"></i>
                {{ __('ai-agents.page.workspace_link') }}
            </a>
        </div>

        <div class="mb-6 flex gap-3 rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm leading-6 text-blue-800">
            <i data-lucide="info" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true"></i>
            <p>{{ __('ai-agents.page.advisory_note') }}</p>
        </div>

        <div class="mb-6 rounded-lg bg-white shadow">
            <div class="px-5 py-5 sm:px-6">
                <label for="ai-agents-model" class="block text-sm font-medium text-gray-700">{{ __('ai-agents.page.model_label') }}</label>
                @if (empty($context['models']))
                    <div class="mt-2 flex gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm leading-6 text-amber-800" role="status">
                        <i data-lucide="triangle-alert" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true"></i>
                        <div class="min-w-0">
                            <p>{{ __('ai-agents.page.no_models') }}</p>
                            <a href="{{ route('admin.ai-models.index') }}" class="mt-1 inline-flex min-h-10 items-center font-semibold text-amber-900 underline underline-offset-2 transition-colors duration-150 [@media(hover:hover)]:hover:text-amber-950 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-500 focus-visible:ring-offset-2">
                                {{ __('ai-agents.page.no_models_link') }}
                            </a>
                        </div>
                    </div>
                @endif
                <select
                    id="ai-agents-model"
                    data-ai-agent-model
                    @disabled(empty($context['models']))
                    class="mt-1 block min-h-10 w-full max-w-xl rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 shadow-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:cursor-not-allowed disabled:bg-gray-100 disabled:text-gray-500"
                >
                    <option value="">{{ __('ai-agents.page.model_placeholder') }}</option>
                    @foreach ($context['models'] ?? [] as $model)
                        <option value="{{ $model['id'] }}" @selected((string) ($defaultModelId ?? '') === (string) $model['id'])>{{ $model['name'] }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs leading-5 text-gray-500">{{ __('ai-agents.page.model_hint') }}</p>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            @foreach ($agents as $agent)
                <article
                    class="flex flex-col overflow-hidden rounded-lg bg-white shadow"
                    data-agent-card
                    data-agent-key="{{ $agent['key'] }}"
                    aria-labelledby="ai-agent-{{ $agent['key'] }}-title"
                >
                    <header class="border-b border-gray-200 px-5 py-4 sm:px-6">
                        <div class="flex items-start gap-3">
                            <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-blue-700" aria-hidden="true">
                                <i data-lucide="{{ $agent['icon'] }}" class="h-5 w-5"></i>
                            </span>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h2 id="ai-agent-{{ $agent['key'] }}-title" class="break-words text-base font-semibold leading-6 text-gray-900">{{ $agent['name'] }}</h2>
                                    <span class="inline-flex items-center rounded-full bg-blue-50 px-2 py-0.5 text-xs font-semibold text-blue-700 ring-1 ring-inset ring-blue-600/20">{{ $agent['category'] }}</span>
                                </div>
                                <p class="mt-1 text-sm leading-6 text-gray-600">{{ $agent['description'] }}</p>
                            </div>
                        </div>
                    </header>

                    <form
                        class="flex flex-1 flex-col"
                        data-agent-form
                        action="{{ route('admin.ai-agents.run', ['agent' => $agent['key']]) }}"
                        method="POST"
                    >
                        <div class="flex flex-1 flex-col gap-4 px-5 py-5 sm:px-6">
                            @foreach ($agent['fields'] as $field)
                                @php
                                    $fieldId = 'ai-agent-'.$agent['key'].'-'.$field['name'];
                                    $fieldLabel = $field['label'] ?? '';
                                    $fieldPlaceholder = $field['placeholder'] ?? '';
                                    $fieldHint = $field['hint'] ?? '';
                                    $fieldRequired = ! empty($field['required']);
                                    $fieldDefault = (string) ($field['default'] ?? '');
                                    $fieldMaxlength = ! empty($field['maxlength']) ? (int) $field['maxlength'] : null;
                                    $fieldSource = $field['source'] ?? null;
                                    $fieldOptions = $field['options'] ?? [];
                                    $controlClass = 'mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 shadow-sm placeholder:text-gray-400 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500';
                                @endphp
                                <div>
                                    <label for="{{ $fieldId }}" class="block text-sm font-medium text-gray-700">
                                        {{ $fieldLabel }}
                                        @if ($fieldRequired)
                                            <span class="text-red-600" aria-hidden="true">*</span>
                                        @endif
                                    </label>
                                    @if ($field['type'] === 'textarea')
                                        <textarea
                                            id="{{ $fieldId }}"
                                            name="{{ $field['name'] }}"
                                            rows="3"
                                            @if ($fieldRequired) required @endif
                                            @if ($fieldMaxlength !== null) maxlength="{{ $fieldMaxlength }}" @endif
                                            placeholder="{{ $fieldPlaceholder }}"
                                            class="{{ $controlClass }} min-h-24"
                                        >{{ $fieldDefault }}</textarea>
                                    @elseif ($field['type'] === 'select')
                                        <select
                                            id="{{ $fieldId }}"
                                            name="{{ $field['name'] }}"
                                            @if ($fieldRequired) required @endif
                                            class="{{ $controlClass }} min-h-10 pr-8"
                                        >
                                            <option value="">{{ $fieldPlaceholder }}</option>
                                            @if ($fieldSource === 'knowledge_bases')
                                                @foreach ($context['knowledge_bases'] ?? [] as $option)
                                                    <option value="{{ $option['id'] }}" @selected($fieldDefault === (string) $option['id'])>{{ $option['name'] }}</option>
                                                @endforeach
                                            @elseif ($fieldSource === 'articles')
                                                @foreach ($context['articles'] ?? [] as $option)
                                                    <option value="{{ $option['id'] }}" @selected($fieldDefault === (string) $option['id'])>{{ $option['title'] }}</option>
                                                @endforeach
                                            @elseif ($fieldSource === 'tasks')
                                                @foreach ($context['tasks'] ?? [] as $option)
                                                    <option value="{{ $option['id'] }}" @selected($fieldDefault === (string) $option['id'])>{{ $option['name'] }}</option>
                                                @endforeach
                                            @elseif (! empty($fieldOptions))
                                                @foreach ($fieldOptions as $option)
                                                    <option value="{{ $option }}" @selected($fieldDefault === (string) $option)>{{ __('ai-agents.fields.days_options.'.$option) }}</option>
                                                @endforeach
                                            @endif
                                        </select>
                                    @else
                                        <input
                                            type="text"
                                            id="{{ $fieldId }}"
                                            name="{{ $field['name'] }}"
                                            value="{{ $fieldDefault }}"
                                            @if ($fieldRequired) required @endif
                                            @if ($fieldMaxlength !== null) maxlength="{{ $fieldMaxlength }}" @endif
                                            placeholder="{{ $fieldPlaceholder }}"
                                            class="{{ $controlClass }} min-h-10"
                                        >
                                    @endif
                                    @if ($fieldHint !== '')
                                        <p class="mt-1 text-xs leading-5 text-gray-500">{{ $fieldHint }}</p>
                                    @endif
                                </div>
                            @endforeach

                            <div class="mt-auto flex flex-wrap items-center gap-3 pt-1">
                                <button
                                    type="submit"
                                    data-agent-submit
                                    class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition-[background-color,transform] duration-150 [@media(hover:hover)]:hover:bg-blue-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 active:scale-[0.96] disabled:cursor-not-allowed disabled:opacity-60 disabled:active:scale-100"
                                >{{ __('ai-agents.page.run') }}</button>
                                <button
                                    type="button"
                                    data-agent-reset
                                    class="inline-flex min-h-10 items-center justify-center rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 shadow-sm transition-[background-color,border-color,color,transform] duration-150 [@media(hover:hover)]:hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 active:scale-[0.96] disabled:cursor-not-allowed disabled:opacity-60"
                                >{{ __('ai-agents.page.reset') }}</button>
                                <p class="min-h-5 text-sm leading-5 text-gray-600" data-agent-status role="status" aria-live="polite"></p>
                            </div>

                            <p class="text-sm leading-6 text-red-700" data-agent-error role="alert" hidden></p>

                            <div class="rounded-lg border border-gray-200 bg-gray-50 px-4 py-4" data-agent-result hidden></div>

                            <p class="text-sm leading-6 text-gray-500" data-agent-empty>{{ __('ai-agents.page.empty_result') }}</p>
                        </div>
                    </form>
                </article>
            @endforeach
        </div>
    </section>
@endsection
