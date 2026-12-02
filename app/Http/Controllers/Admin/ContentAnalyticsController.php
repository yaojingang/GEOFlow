<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\Analytics\AnalyticsFilter;
use App\Services\Admin\Analytics\AnalyticsFilterOptionsService;
use App\Services\Admin\Analytics\AnalyticsOverviewService;
use App\Services\Admin\ProjectContextResolver;
use App\Support\AdminWeb;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ContentAnalyticsController extends Controller
{
    public function __construct(
        private readonly AnalyticsOverviewService $analytics,
        private readonly AnalyticsFilterOptionsService $filterOptions,
        private readonly ProjectContextResolver $projectContext,
    ) {}

    public function __invoke(Request $request): View
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $isClient = $admin->isClient();
        $projectScope = $this->projectContext->resolveScope($admin, $request);
        $filter = AnalyticsFilter::fromRequest($request->query(), $projectScope, publishedOnly: $isClient);

        $emptyAiUsage = [
            'used_today' => 0,
            'total_used' => 0,
            'active_models' => 0,
            'model_rows' => [],
        ];

        return view('admin.analytics.content', [
            'pageTitle' => __('admin.analytics.pages.content.title'),
            'activeMenu' => 'analytics',
            'analyticsPage' => 'content',
            'adminSiteName' => AdminWeb::siteName(),
            'projectScope' => $projectScope,
            'isClient' => $isClient,
            'filters' => $filter,
            'filterOptions' => $this->filterOptions->get(filter: $filter),
            'kpis' => $this->analytics->kpis($filter, false),
            'publicationTrend' => $this->analytics->publicationTrend($filter),
            'taskTrend' => $isClient ? [] : $this->analytics->taskTrend($filter),
            'contentFunnel' => $this->analytics->contentFunnel($filter),
            'topContent' => $this->analytics->topContent($filter),
            'aiUsageSummary' => ($isClient || $admin->isStaff()) ? $emptyAiUsage : $this->analytics->aiUsageSummary($filter),
            'categoryDistribution' => $this->analytics->categoryDistribution($filter),
            'performanceStats' => $isClient ? [] : $this->analytics->performanceStats($filter),
            'latestArticles' => $this->analytics->latestArticles($filter),
        ]);
    }
}
