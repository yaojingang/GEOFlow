<?php

namespace App\Services\AiWorkspace\Harness;

use App\Data\Admin\ProjectScope;
use App\Models\Admin;
use App\Models\Project;
use App\Services\Admin\AdminAuthorizationService;
use App\Services\Admin\AdminRecentActivityService;
use App\Services\Admin\ProjectContextResolver;
use App\Services\AiWorkspace\AdminHelpFeatureRegistry;
use App\Services\AiWorkspace\AdminHelpKnowledgeCatalog;
use App\Services\AiWorkspace\AdminHelpKnowledgeRetriever;
use App\Services\AiWorkspace\AdminHelpMediaSelector;
use App\Services\SystemUpdater\RecoveryState;
use App\Support\AdminWeb;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Laravel 侧统一后台能力执行网关（Phase 1 覆盖上下文/帮助、仪表盘与六维分析、AI 可见性诊断与跨模块只读沙箱）。
 */
final readonly class AdminCapabilityGateway
{
    public function __construct(
        private AdminAuthorizationService $authorization,
        private ProjectContextResolver $projectContext,
        private AdminRecentActivityService $recentActivity,
        private AdminHelpKnowledgeCatalog $helpCatalog,
        private AdminHelpFeatureRegistry $helpFeatures,
        private AdminHelpKnowledgeRetriever $helpRetriever,
        private AdminHelpMediaSelector $helpMedia,
        private AiButlerReadOnlyBindings $readOnlyBindings,
        private AiButlerSessionStore $sessionStore,
        private RecoveryState $recoveryState,
        private Phase2ContentCapabilities $phase2,
        private Phase3DistributionSiteCapabilities $phase3,
        private Phase4GovernanceOpsCapabilities $phase4,
    ) {}

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{ok: true, tool: string, action: string, untrusted_external: bool, data: array<string, mixed>, related_features?: list<array<string, mixed>>}
     */
    public function invoke(
        Admin $admin,
        ProjectScope $projectScope,
        string $tool,
        string $action,
        array $arguments = [],
        ?string $conversationId = null,
    ): array {
        if ($this->phase2->supports($tool)) {
            return $this->phase2->invoke($admin, $projectScope, $tool, $action, $arguments, $conversationId);
        }

        if ($this->phase3->supports($tool)) {
            return $this->phase3->invoke($admin, $projectScope, $tool, $action, $arguments, $conversationId);
        }

        if ($this->phase4->supports($tool)) {
            return $this->phase4->invoke($admin, $projectScope, $tool, $action, $arguments);
        }

        return match ($tool) {
            'geoflow_context_help' => $this->handleContextHelp($admin, $projectScope, $action, $arguments, $conversationId),
            'geoflow_dashboard_analytics' => $this->handleDashboardAnalytics($admin, $projectScope, $action, $arguments),
            'geoflow_ai_visibility' => $this->handleAiVisibility($admin, $projectScope, $action, $arguments),
            default => throw new InvalidArgumentException("Unknown capability tool: {$tool}"),
        };
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleContextHelp(
        Admin $admin,
        ProjectScope $projectScope,
        string $action,
        array $arguments,
        ?string $conversationId,
    ): array {
        return match ($action) {
            'whoami_and_context' => [
                'ok' => true,
                'tool' => 'geoflow_context_help',
                'action' => $action,
                'untrusted_external' => false,
                'data' => [
                    'admin' => [
                        'id' => (int) $admin->getKey(),
                        'username' => (string) $admin->username,
                        'display_name' => (string) $admin->name,
                        'role' => $admin->adminRole()->value,
                        'can_manage_protected_workflows' => $admin->canManageProtectedWorkflows(),
                        'project_scope_mode' => $admin->effectiveProjectScopeMode(),
                    ],
                    'active_project_scope' => [
                        'is_unrestricted_all' => $projectScope->isUnrestrictedAll,
                        'project_ids' => $projectScope->projectIds,
                        'active_project_id' => $projectScope->selectedProject?->getKey(),
                        'active_project_name' => $projectScope->selectedProject?->name,
                    ],
                    'visible_projects' => $this->projectContext->tablesReady()
                        ? $this->projectContext->visibleProjects($admin)->map(static fn (Project $p): array => [
                            'id' => (int) $p->getKey(),
                            'name' => (string) $p->name,
                            'slug' => (string) $p->slug,
                            'is_default' => (bool) $p->is_default,
                        ])->values()->all()
                        : [],
                    'features' => [
                        'admin_base_path' => AdminWeb::basePath(),
                        'hosted_sites_enabled' => (bool) config('geoflow.hosted_sites.enabled', false),
                        'update_center_enabled' => (bool) config('geoflow.update_center_enabled', true),
                        'recovery_hold_active' => (($this->recoveryState->snapshot()['phase'] ?? 'ready') !== 'ready'),
                    ],
                ],
            ],
            'list_projects' => [
                'ok' => true,
                'tool' => 'geoflow_context_help',
                'action' => $action,
                'untrusted_external' => false,
                'data' => [
                    'projects' => $this->projectContext->tablesReady()
                        ? $this->projectContext->availableProjects($admin)->map(static fn (Project $p): array => [
                            'id' => (int) $p->getKey(),
                            'name' => (string) $p->name,
                            'slug' => (string) $p->slug,
                            'is_default' => (bool) $p->is_default,
                        ])->values()->all()
                        : [],
                ],
            ],
            'switch_project', 'switch_project_scope' => $this->switchProject($admin, $arguments, $conversationId),
            'search_system_help', 'search_help' => $this->searchSystemHelp($admin, $arguments),
            'recent_activity' => [
                'ok' => true,
                'tool' => 'geoflow_context_help',
                'action' => $action,
                'untrusted_external' => false,
                'data' => $this->recentActivity->page(
                    $admin,
                    max(1, min(30, (int) ($arguments['limit'] ?? 10))),
                ),
            ],
            default => throw new InvalidArgumentException("Unsupported geoflow_context_help action: {$action}"),
        };
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function switchProject(Admin $admin, array $arguments, ?string $conversationId): array
    {
        if ($this->recoveryState->isActive()) {
            throw new HttpException(503, 'System is currently in recovery mode; session mutations are paused.');
        }

        $rawProjectId = $arguments['project_id'] ?? null;
        if ($rawProjectId === null || $rawProjectId === 'all' || $rawProjectId === '') {
            if ($admin->usesAssignedProjectScope()) {
                throw new AuthorizationException('Assigned-scope administrators cannot switch to unrestricted all projects.');
            }
            if ($conversationId !== null && $conversationId !== '') {
                $this->sessionStore->setActiveProject($conversationId, null);
            }

            return [
                'ok' => true,
                'tool' => 'geoflow_context_help',
                'action' => 'switch_project',
                'untrusted_external' => false,
                'data' => ['active_project_id' => null, 'scope' => 'all'],
            ];
        }

        $projectId = (int) $rawProjectId;
        $project = Project::query()->find($projectId);
        if (! $project instanceof Project || ! $this->projectContext->canAccessProject($admin, $project)) {
            throw new HttpException(403, 'Administrator does not have access to the requested project.');
        }

        if ($conversationId !== null && $conversationId !== '') {
            $this->sessionStore->setActiveProject($conversationId, (int) $project->getKey());
        }

        return [
            'ok' => true,
            'tool' => 'geoflow_context_help',
            'action' => 'switch_project',
            'untrusted_external' => false,
            'data' => [
                'active_project_id' => (int) $project->getKey(),
                'active_project_name' => (string) $project->name,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function searchSystemHelp(Admin $admin, array $arguments): array
    {
        $query = trim((string) ($arguments['query'] ?? ''));
        if ($query === '') {
            throw new InvalidArgumentException('query is required for search_system_help.');
        }

        $entries = $this->helpCatalog->search($admin, $query);
        $retrieved = $this->helpRetriever->retrieve($admin, $query, $entries);
        $relatedMedia = $this->helpMedia->select($admin, $retrieved['sources']);
        $relatedFeatures = collect([
            ...$this->helpFeatures->relatedFeatures($admin, $retrieved['related_route_names']),
            ...$this->helpCatalog->relatedFeatures($admin, $entries),
        ])->unique('id')->take(5)->values()->all();

        return [
            'ok' => true,
            'tool' => 'geoflow_context_help',
            'action' => 'search_system_help',
            'untrusted_external' => false,
            'data' => [
                'context' => (string) $retrieved['context'],
                'sources' => $retrieved['sources'],
                'related_media' => $relatedMedia,
                'retrieval_mode' => $retrieved['retrieval_mode'],
            ],
            'related_features' => $relatedFeatures,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleDashboardAnalytics(
        Admin $admin,
        ProjectScope $projectScope,
        string $action,
        array $arguments,
    ): array {
        $binding = match ($action) {
            'dashboard_snapshot', 'dashboard_overview' => 'dashboard.snapshot',
            'analytics_overview', 'geo_overview' => 'analytics.overview',
            'analytics_content', 'content_metrics' => 'analytics.content',
            'analytics_traffic', 'site_analytics' => 'analytics.traffic',
            'analytics_leads', 'lead_funnel' => 'analytics.leads',
            'analytics_distribution', 'distribution_health' => 'analytics.distribution',
            default => throw new InvalidArgumentException("Unsupported geoflow_dashboard_analytics action: {$action}"),
        };

        $routeName = match ($binding) {
            'dashboard.snapshot' => 'admin.dashboard',
            'analytics.overview' => 'admin.analytics',
            'analytics.content' => 'admin.analytics.content',
            'analytics.traffic' => 'admin.analytics.traffic',
            'analytics.leads' => 'admin.analytics.leads',
            'analytics.distribution' => 'admin.analytics.distribution',
        };

        return [
            'ok' => true,
            'tool' => 'geoflow_dashboard_analytics',
            'action' => $action,
            'untrusted_external' => false,
            'data' => $this->readOnlyBindings->call($admin, $projectScope, $binding, $arguments),
            'related_features' => $this->helpFeatures->relatedFeatures($admin, [$routeName]),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleAiVisibility(
        Admin $admin,
        ProjectScope $projectScope,
        string $action,
        array $arguments,
    ): array {
        if (! $this->authorization->allows($admin, 'analytics.ai_visibility.manage')) {
            throw new AuthorizationException('Administrator is not authorized to access AI visibility diagnostics.');
        }

        $data = match ($action) {
            'visibility_overview', 'engine_summary', 'brand_trend' => $this->readOnlyBindings->call($admin, $projectScope, 'visibility.overview', $arguments),
            'visibility_competitors', 'competitor_comparison' => $this->readOnlyBindings->call($admin, $projectScope, 'visibility.competitors', $arguments),
            'visibility_runs', 'check_detail', 'citation_sources' => $this->readOnlyBindings->call($admin, $projectScope, 'visibility.runs', $arguments),
            'visibility_diagnose' => [
                'overview' => $this->readOnlyBindings->call($admin, $projectScope, 'visibility.overview', $arguments),
                'competitors' => $this->readOnlyBindings->call($admin, $projectScope, 'visibility.competitors', $arguments),
                'recent_runs' => $this->readOnlyBindings->call($admin, $projectScope, 'visibility.runs', [
                    'days' => (int) ($arguments['days'] ?? 30),
                    'keyword' => (string) ($arguments['query'] ?? $arguments['keyword'] ?? ''),
                    'limit' => 25,
                ]),
            ],
            default => throw new InvalidArgumentException("Unsupported geoflow_ai_visibility action: {$action}"),
        };

        // Visibility runs can include external web snippets/citations -> mark untrusted_external=true
        // so Harness Taint-Escalation Guard upgrades any subsequent write in this turn.
        return [
            'ok' => true,
            'tool' => 'geoflow_ai_visibility',
            'action' => $action,
            'untrusted_external' => true,
            'data' => $data,
            'related_features' => $this->helpFeatures->relatedFeatures($admin, ['admin.analytics.ai-visibility']),
        ];
    }
}
