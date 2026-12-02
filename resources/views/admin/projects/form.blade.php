@extends('admin.layouts.app')

@section('content')
    @php
        $isEdit = $project instanceof \App\Models\Project;
        $formAction = $isEdit
            ? route('admin.projects.update', ['project' => $project->id])
            : route('admin.projects.store');
        $checkedChannels = array_map('intval', (array) old('channel_ids', $selectedChannelIds));
        $checkedMembers = array_map('intval', (array) old('member_ids', []));
    @endphp
    <div class="mx-auto max-w-5xl px-4 sm:px-0">
        <header class="mb-6 flex items-start gap-4">
            <a href="{{ $isEdit ? route('admin.projects.show', ['project' => $project->id]) : route('admin.projects.index') }}" aria-label="{{ __('admin.common.back') }}" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-white text-gray-500 shadow ring-1 ring-gray-200 hover:bg-gray-50 hover:text-gray-800">
                <i data-lucide="arrow-left" class="h-5 w-5"></i>
            </a>
            <div class="min-w-0">
                <h1 class="text-2xl font-bold text-gray-900">{{ $isEdit ? __('admin.projects.edit_title') : __('admin.projects.create_title') }}</h1>
                <p class="mt-1 text-sm text-gray-600">{{ __('admin.projects.form_subtitle') }}</p>
            </div>
        </header>

        <form method="POST" action="{{ $formAction }}" class="overflow-hidden rounded-xl bg-white shadow">
            @csrf
            @if ($isEdit)
                @method('PUT')
            @endif

            <div class="space-y-8 px-5 py-6 sm:px-6">
                <fieldset>
                    <legend class="text-sm font-semibold text-gray-900">{{ __('admin.projects.section_basic') }}</legend>
                    <div class="mt-4 grid grid-cols-1 gap-5 md:grid-cols-2">
                        <div>
                            <label for="name" class="block text-sm font-medium text-gray-700">{{ __('admin.projects.field_name') }}</label>
                            <input id="name" name="name" type="text" required value="{{ old('name', $project?->name ?? '') }}" class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500" placeholder="{{ __('admin.projects.placeholder_name') }}">
                        </div>
                        <div>
                            <label for="client_name" class="block text-sm font-medium text-gray-700">{{ __('admin.projects.field_client_name') }}</label>
                            <input id="client_name" name="client_name" type="text" value="{{ old('client_name', $project?->client_name ?? '') }}" class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500" placeholder="{{ __('admin.projects.placeholder_client_name') }}">
                        </div>
                        <div>
                            <label for="slug" class="block text-sm font-medium text-gray-700">{{ __('admin.projects.field_slug') }}</label>
                            <input id="slug" name="slug" type="text" value="{{ old('slug', $project?->slug ?? '') }}" @disabled($isEdit && $project->is_default) class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500 disabled:bg-gray-100" placeholder="{{ __('admin.projects.placeholder_slug') }}">
                        </div>
                        @if ($isEdit && ! $project->is_default)
                            <div>
                                <label for="status" class="block text-sm font-medium text-gray-700">{{ __('admin.projects.field_status') }}</label>
                                <select id="status" name="status" class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                                    <option value="active" @selected(old('status', $project->status) === 'active')>{{ __('admin.projects.status_active') }}</option>
                                    <option value="archived" @selected(old('status', $project->status) === 'archived')>{{ __('admin.projects.status_archived') }}</option>
                                </select>
                            </div>
                        @endif
                        <div class="md:col-span-2">
                            <label for="description" class="block text-sm font-medium text-gray-700">{{ __('admin.projects.field_description') }}</label>
                            <textarea id="description" name="description" rows="3" class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500" placeholder="{{ __('admin.projects.placeholder_description') }}">{{ old('description', $project?->description ?? '') }}</textarea>
                        </div>
                    </div>
                </fieldset>

                <fieldset class="border-t border-gray-200 pt-7">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <legend class="text-sm font-semibold text-gray-900">{{ __('admin.projects.section_sites') }}</legend>
                            <p class="mt-1 text-sm text-gray-600">{{ __('admin.projects.section_sites_help') }}</p>
                        </div>
                        @if ($canCreateHostedSite)
                            <a href="{{ route('admin.distribution.hosted-sites.create') }}" class="inline-flex items-center text-xs font-medium text-blue-600 hover:underline">
                                <i data-lucide="plus" class="mr-1 h-3.5 w-3.5"></i>
                                {{ __('admin.projects.create_hosted_site_link') }}
                            </a>
                        @endif
                    </div>

                    @if ($isEdit && $project->is_default)
                        <div class="mt-4 rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900">
                            {{ __('admin.projects.default_primary_locked_notice') }}
                        </div>
                    @endif

                    <div class="mt-4 space-y-5">
                        <div>
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">{{ __('admin.projects.hosted_channels_heading') }}</h3>
                            @if ($hostedChannels->isEmpty())
                                <p class="mt-2 rounded-lg bg-gray-50 px-4 py-3 text-sm text-gray-500">{{ __('admin.projects.no_unbound_hosted_channels') }}</p>
                            @else
                                <div class="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    @foreach ($hostedChannels as $channel)
                                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-gray-200 bg-white p-3.5 hover:border-blue-300 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/40">
                                            <input type="checkbox" name="channel_ids[]" value="{{ $channel->id }}" @checked(in_array((int) $channel->id, $checkedChannels, true)) class="mt-0.5 h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                                            <span class="min-w-0 flex-1">
                                                <span class="block text-sm font-medium text-gray-900">{{ $channel->name }}</span>
                                                <span class="mt-0.5 block truncate text-xs text-gray-500">{{ $channel->hostedSiteProfile?->hostname ?: $channel->domain }}</span>
                                            </span>
                                        </label>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                        <div>
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">{{ __('admin.projects.external_channels_heading') }}</h3>
                            @if ($externalChannels->isEmpty())
                                <p class="mt-2 rounded-lg bg-gray-50 px-4 py-3 text-sm text-gray-500">{{ __('admin.projects.no_unbound_external_channels') }}</p>
                            @else
                                <div class="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    @foreach ($externalChannels as $channel)
                                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-gray-200 bg-white p-3.5 hover:border-blue-300 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/40">
                                            <input type="checkbox" name="channel_ids[]" value="{{ $channel->id }}" @checked(in_array((int) $channel->id, $checkedChannels, true)) class="mt-0.5 h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                                            <span class="min-w-0 flex-1">
                                                <span class="block text-sm font-medium text-gray-900">{{ $channel->name }}</span>
                                                <span class="mt-0.5 block truncate text-xs text-gray-500">{{ $channel->domain ?: $channel->endpoint_url }} · {{ $channel->channel_type }}</span>
                                            </span>
                                        </label>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                </fieldset>

                @if (! $isEdit && $assignableAdmins->isNotEmpty())
                    <fieldset class="border-t border-gray-200 pt-7">
                        <legend class="text-sm font-semibold text-gray-900">{{ __('admin.projects.section_initial_members') }}</legend>
                        <p class="mt-1 text-sm text-gray-600">{{ __('admin.projects.section_initial_members_help') }}</p>
                        <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                            @foreach ($assignableAdmins as $candidate)
                                <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-gray-200 bg-white p-3 hover:border-blue-300 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/40">
                                    <input type="checkbox" name="member_ids[]" value="{{ $candidate->id }}" @checked(in_array((int) $candidate->id, $checkedMembers, true)) class="h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                                    <span class="min-w-0 flex-1">
                                        <span class="block text-sm font-medium text-gray-900">{{ $candidate->name }} <span class="text-xs font-normal text-gray-500">({{ $candidate->username }})</span></span>
                                        <span class="mt-0.5 inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium {{ $candidate->adminRole()->badgeClasses() }}">{{ $candidate->roleLabel() }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @endif
            </div>

            <div class="flex flex-wrap items-center justify-end gap-3 border-t border-gray-200 bg-gray-50 px-5 py-4 sm:px-6">
                <a href="{{ $isEdit ? route('admin.projects.show', ['project' => $project->id]) : route('admin.projects.index') }}" class="inline-flex min-h-10 items-center rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100">
                    {{ __('admin.button.cancel') }}
                </a>
                <button type="submit" class="inline-flex min-h-10 items-center rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-blue-700">
                    <i data-lucide="save" class="mr-2 h-4 w-4"></i>
                    {{ $isEdit ? __('admin.projects.update_submit') : __('admin.projects.create_submit') }}
                </button>
            </div>
        </form>
    </div>
@endsection
