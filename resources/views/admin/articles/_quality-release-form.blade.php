@php
    $elevatedRelease = $publicationFlow['release_level'] === 'elevated';
    $releaseCopy = $publicationFlow['release_refused'] ? 'refused' : 'elevated';
    $blockerLabel = __('article_workflow.blocking.'.$publicationFlow['release_blocker']);
@endphp
<div id="quality-release" data-quality-release-form data-release-level="{{ $publicationFlow['release_level'] }}" class="rounded-lg border {{ $elevatedRelease ? 'border-amber-300' : 'border-blue-200' }} bg-white p-4">
    <h4 class="text-sm font-semibold text-gray-900">{{ $elevatedRelease ? __('article_quality_flow.release.'.$releaseCopy.'_heading') : __('admin.articles.ai_quality.override_title') }}</h4>
    @if(! $publicationFlow['can_release'])
        <p class="mt-1 text-sm leading-6 text-gray-600">{{ __('article_quality_flow.release.'.($publicationFlow['release_refused'] ? 'refused_no_permission' : ($publicationFlow['release_hosted_only'] ? 'hosted_no_permission' : 'no_permission'))) }}</p>
    @else
        <p class="mt-1 text-xs leading-5 text-gray-500">{{ $elevatedRelease ? __('article_quality_flow.release.'.$releaseCopy.'_help', ['blocker' => $blockerLabel]) : __('article_quality_flow.release.help') }}</p>
        @if($publicationFlow['release_blocker'] === 'ai_quality_needs_review' && $publicationFlow['workflow']['publication_intent'] === 'scheduled')
            <p class="mt-1 text-xs leading-5 text-gray-500" data-release-schedule-note>{{ __('article_quality_flow.release.scheduled_note') }}</p>
        @endif
        <input form="article-ai-quality-override-form" type="hidden" name="workflow_version" value="{{ $publicationFlow['workflow_version'] }}">
        <input form="article-ai-quality-override-form" type="hidden" name="ai_quality_check_id" value="{{ $publicationFlow['check_id'] }}">
        <textarea form="article-ai-quality-override-form" name="ai_quality_override_reason" rows="3" required minlength="{{ $elevatedRelease ? \App\Services\GeoFlow\ArticleAiQualityReleaseService::ELEVATED_REASON_MIN_LENGTH : 4 }}" maxlength="1000" aria-label="{{ __('article_quality_flow.release.reason_label') }}" class="mt-3 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm" placeholder="{{ __('admin.articles.ai_quality.override_placeholder') }}">{{ old('ai_quality_override_reason', $publicationFlow['previous_reason']) }}</textarea>
        @if($publicationFlow['previous_reason'] !== '')
            <p class="mt-1 text-xs text-gray-500">{{ __('article_quality_flow.release.previous_reason') }}</p>
        @endif
        @if($elevatedRelease)
            <input form="article-ai-quality-override-form" type="hidden" name="ai_quality_release_elevated" value="1">
            <label class="mt-3 flex items-start gap-2 text-sm text-gray-700">
                <input form="article-ai-quality-override-form" type="checkbox" name="ai_quality_release_acknowledge" value="1" required class="mt-1 rounded border-gray-300 text-amber-600 focus:ring-amber-500">
                <span>{{ __('article_quality_flow.release.acknowledge') }}</span>
            </label>
        @endif
        <div class="mt-3 flex flex-wrap gap-2">
            <button type="submit" form="article-ai-quality-override-form" name="publish_after_release" value="1" data-admin-confirm-submit disabled aria-disabled="true" class="inline-flex items-center rounded-md bg-blue-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-60">
                <i data-lucide="send" class="mr-1.5 h-4 w-4"></i>
                {{ __('article_quality_flow.release.submit_publish') }}
            </button>
            <button type="submit" form="article-ai-quality-override-form" data-admin-confirm-submit disabled aria-disabled="true" class="inline-flex items-center rounded-md border border-gray-300 bg-white px-3.5 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60">
                <i data-lucide="user-check" class="mr-1.5 h-4 w-4"></i>
                {{ __('admin.articles.ai_quality.override_action') }}
            </button>
        </div>
    @endif
</div>
