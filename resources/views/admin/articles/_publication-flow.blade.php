@php
    $workflow = $publicationFlow['workflow'];
    $blockingReasons = $workflow['blocking_reasons'];
    $qualityRelease = $workflow['quality_release'];
    $actionLabel = static fn (string $reason): string => collect(\App\Services\GeoFlow\ArticlePublicationExitMatrix::actionsFor([$reason], $workflow['quality_refused']))
        ->map(static fn (string $action): string => __('article_quality_flow.next.'.$action))
        ->implode(' / ');
@endphp
<section id="publication-flow" data-publication-flow class="scroll-mt-24 rounded-lg border border-gray-200 bg-white px-6 py-5 shadow-sm">
    <h3 class="text-base font-semibold text-gray-900">{{ __('article_quality_flow.title') }}</h3>
    @if($workflow['state'] === 'published' || $blockingReasons === [])
        <p class="mt-1 text-sm text-emerald-700">{{ $workflow['state'] === 'published' ? __('admin.articles.status.published') : __('article_quality_flow.ready') }}</p>
    @else
        <ul class="mt-3 grid gap-2">
            @foreach($blockingReasons as $reason)
                <li data-blocking-reason="{{ $reason }}" class="text-sm leading-6">
                    <span class="font-semibold text-gray-900">{{ __('article_workflow.blocking.'.$reason) }}</span>
                    <span class="ml-2 text-gray-600">{{ __('article_quality_flow.next_label') }}：{{ $actionLabel($reason) }}</span>
                </li>
            @endforeach
        </ul>
    @endif
    @if($qualityRelease)
        <p data-quality-release class="mt-3 rounded-md border border-blue-200 bg-blue-50 px-3 py-2 text-sm text-blue-800">
            {{ __('article_quality_flow.notices.quality_released', ['name' => $qualityRelease['admin_name']]) }}
            <span class="block text-xs text-blue-700">{{ __('article_quality_flow.release.reason_label') }}：{{ $qualityRelease['reason'] }}</span>
        </p>
    @endif
    @if(in_array('optimization_capability_unavailable', $workflow['notices'], true))
        <p class="mt-3 text-sm text-amber-700">{{ __('article_quality_flow.notices.optimization_capability_unavailable') }}</p>
    @endif
    @if(in_array('refusal_stands', $workflow['notices'], true))
        <p data-refusal-stands class="mt-3 text-sm text-amber-700">{{ __('article_quality_flow.notices.refusal_stands') }}</p>
    @endif
    @if($publicationFlow['judge_is_writer'])
        <p class="mt-3 text-xs text-gray-500">{{ __('article_quality_flow.notices.judge_is_writer') }}</p>
    @endif
    @if($showReleaseForm)
        <div class="mt-4">@include('admin.articles._quality-release-form')</div>
    @endif
</section>
