<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\Analytics\AnalyticsFilter;
use App\Services\Admin\Analytics\AnalyticsFilterOptionsService;
use App\Services\Admin\Analytics\DistributionAnalyticsService;
use App\Services\Admin\ProjectContextResolver;
use App\Support\AdminWeb;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DistributionAnalyticsController extends Controller
{
    public function __construct(
        private readonly DistributionAnalyticsService $analytics,
        private readonly AnalyticsFilterOptionsService $filterOptions,
        private readonly ProjectContextResolver $projectContext,
    ) {}

    public function __invoke(Request $request): View
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $projectScope = $this->projectContext->resolveScope($admin, $request);
        $query = $request->query();
        if (! array_key_exists('preset', $query) && ! array_key_exists('date_from', $query) && ! array_key_exists('date_to', $query)) {
            $query['preset'] = '30d';
        }
        $filter = AnalyticsFilter::fromRequest($query, $projectScope);
        $status = (string) $request->query('distribution_status', 'all');

        return view('admin.analytics.distribution', [
            'pageTitle' => __('admin.analytics.pages.distribution.title'),
            'activeMenu' => 'analytics',
            'analyticsPage' => 'distribution',
            'adminSiteName' => AdminWeb::siteName(),
            'projectScope' => $projectScope,
            'filters' => $filter,
            'distributionStatus' => $status,
            'filterOptions' => $this->filterOptions->get(includeChannels: true, filter: $filter),
            'summary' => $this->analytics->summary($filter, $status),
        ]);
    }
}
