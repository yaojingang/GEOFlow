<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\DashboardMetricsService;
use App\Services\Admin\ProjectContextResolver;
use App\Support\AdminWeb;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 管理首页：为自动化工作流面板提供真实运行状态。
 */
class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardMetricsService $metrics,
        private readonly ProjectContextResolver $projectContext,
    ) {}

    public function index(Request $request): View
    {
        $admin = $request->user('admin');
        $canManageProtectedWorkflows = $admin instanceof Admin && $admin->canManageProtectedWorkflows();
        $projectScope = $admin instanceof Admin
            ? $this->projectContext->resolveScope($admin, $request)
            : null;
        $snapshot = $this->metrics->snapshot($projectScope, $canManageProtectedWorkflows);

        return view('admin.dashboard', [
            'pageTitle' => __('admin.dashboard.page_title'),
            'activeMenu' => 'dashboard',
            'adminSiteName' => AdminWeb::siteName(),
            'projectScope' => $projectScope,
            'dashboardStats' => $snapshot['stats'],
            'dashboardTodayStats' => $snapshot['today_stats'],
            'taskHealth' => $snapshot['task_health'],
            'materialHealth' => $snapshot['material_health'],
            'aiHealth' => $snapshot['ai_health'],
            'canManageProtectedWorkflows' => $canManageProtectedWorkflows,
            'distributionHealth' => $snapshot['distribution_health'],
            'urlImportHealth' => $snapshot['url_import_health'],
        ]);
    }
}
