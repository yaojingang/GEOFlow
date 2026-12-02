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
        $projectScope = $this->projectContext->resolveScope($admin, $request);
        $filter = AnalyticsFilter::fromRequest($request->query(), $projectScope);

        return view('admin.analytics.content', [
            'pageTitle' => __('admin.analytics.pages.content.title'),
            'activeMenu' => 'analytics',
            'analyticsPage' => 'content',
            'adminSiteName' => AdminWeb::siteName(),
            'projectScope' => $projectScope,
            'filters' => $filter,
            'filterOptions' => $this->filterOptions->get(filter: $filter),
            'kpis' => $this->analytics->kpis($filter, false),
            'publicationTrend' => $this->analytics->publicationTrend($filter),
            'taskTrend' => $admin->isClient() ? [] : $this->analytics->taskTrend($filter),
            'contentFunnel' => $this->analytics->contentFunnel($filter),
            'topContent' => $this->analytics->topContent($filter),
            'aiUsageSummary' => $admin->isClient() ? [] : $this->analytics->aiUsageSummary($filter),
            'categoryDistribution' => $this->analytics->categoryDistribution($filter),
            'performanceStats' => $this->analytics->performanceStats($filter),
            'latestArticles' => $this->analytics->latestArticles($filter),
        ]);
    }
}
