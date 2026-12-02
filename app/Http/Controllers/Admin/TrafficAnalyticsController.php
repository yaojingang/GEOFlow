<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\Analytics\AnalyticsFilter;
use App\Services\Admin\Analytics\AnalyticsFilterOptionsService;
use App\Services\Admin\Analytics\AnalyticsLogFilter;
use App\Services\Admin\Analytics\AnalyticsLogQueryService;
use App\Services\Admin\ProjectContextResolver;
use App\Support\AdminWeb;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TrafficAnalyticsController extends Controller
{
    public function __construct(
        private readonly AnalyticsLogQueryService $analytics,
        private readonly AnalyticsFilterOptionsService $filterOptions,
        private readonly ProjectContextResolver $projectContext,
    ) {}

    public function __invoke(Request $request): View
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $projectScope = $this->projectContext->resolveScope($admin, $request);
        $contentFilter = AnalyticsFilter::fromRequest($request->query(), $projectScope);
        $logFilter = AnalyticsLogFilter::fromRequest($request->query());

        return view('admin.analytics.traffic', [
            'pageTitle' => __('admin.analytics.pages.traffic.title'),
            'activeMenu' => 'analytics',
            'analyticsPage' => 'traffic',
            'adminSiteName' => AdminWeb::siteName(),
            'projectScope' => $projectScope,
            'filters' => $contentFilter,
            'logFilters' => $logFilter,
            'filterOptions' => $this->filterOptions->get(filter: $contentFilter),
            'logSummary' => $this->analytics->summary($logFilter, $contentFilter),
        ]);
    }
}
