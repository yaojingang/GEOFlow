<?php

namespace App\Services\AiWorkspace\Harness;

use App\Data\Admin\ProjectScope;
use App\Models\Admin;
use App\Models\AiVisibilityRun;
use App\Models\Article;
use App\Models\DistributionChannel;
use App\Models\LeadSubmission;
use App\Models\Project;
use App\Models\Task;
use App\Models\Topic;
use App\Services\Admin\AdminAuthorizationService;
use App\Services\Admin\Analytics\AiVisibilityAnalyticsFilter;
use App\Services\Admin\Analytics\AiVisibilityAnalyticsService;
use App\Services\Admin\Analytics\AiVisibilityCompetitorReportService;
use App\Services\Admin\Analytics\AnalyticsFilter;
use App\Services\Admin\Analytics\AnalyticsLogFilter;
use App\Services\Admin\Analytics\AnalyticsLogQueryService;
use App\Services\Admin\Analytics\AnalyticsOverviewService;
use App\Services\Admin\Analytics\DistributionAnalyticsService;
use App\Services\Admin\Analytics\GrowthOverviewService;
use App\Services\Admin\Analytics\LeadAnalyticsFilter;
use App\Services\Admin\Analytics\LeadAnalyticsService;
use App\Services\Admin\DashboardMetricsService;
use App\Services\Admin\ProjectScopedQueryService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * 供 geoflow_data_sandbox (dsh-code-runtime-worker) 与只读能力处理器共用的有界只读查询绑定。
 *
 * 所有绑定强制执行 AdminAuthorizationService::allows() + ProjectScopedQueryService + 行数上限。
 */
final readonly class AiButlerReadOnlyBindings
{
    public function __construct(
        private AdminAuthorizationService $authorization,
        private ProjectScopedQueryService $scopedQuery,
        private DashboardMetricsService $dashboardMetrics,
        private GrowthOverviewService $growthOverview,
        private AnalyticsOverviewService $analyticsOverview,
        private AnalyticsLogQueryService $analyticsLogs,
        private LeadAnalyticsService $leadAnalytics,
        private DistributionAnalyticsService $distributionAnalytics,
        private AiVisibilityAnalyticsService $aiVisibility,
        private AiVisibilityCompetitorReportService $competitorReport,
    ) {}

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function call(Admin $admin, ProjectScope $projectScope, string $binding, array $args = []): array
    {
        return match ($binding) {
            'dashboard.snapshot', 'dashboardOverview' => $this->dashboardSnapshot($admin, $projectScope),
            'analytics.overview', 'geoOverview' => $this->analyticsOverviewData($admin, $projectScope, $args),
            'analytics.content', 'contentMetrics' => $this->analyticsContent($admin, $projectScope, $args),
            'analytics.traffic', 'siteAnalytics' => $this->analyticsTraffic($admin, $projectScope, $args),
            'analytics.leads', 'leadFunnel' => $this->analyticsLeads($admin, $projectScope, $args),
            'analytics.distribution', 'distributionHealth' => $this->analyticsDistribution($admin, $projectScope, $args),
            'visibility.overview' => $this->visibilityOverview($admin, $projectScope, $args),
            'visibility.competitors' => $this->visibilityCompetitors($admin, $args),
            'visibility.runs', 'listAiVisibilityChecks' => $this->visibilityRuns($admin, $projectScope, $args),
            'tasks.list', 'listTasks' => $this->tasksList($admin, $projectScope, $args),
            'articles.list', 'listArticles' => $this->articlesList($admin, $projectScope, $args),
            'topics.list', 'listTopics' => $this->topicsList($admin, $projectScope, $args),
            'projects.list', 'listProjects' => $this->projectsList($admin, $projectScope, $args),
            'materials.summary', 'listMaterialLibraries' => $this->materialsSummary($admin),
            'leads.summary', 'listLeads' => $this->leadsSummary($admin, $projectScope, $args),
            'distribution.channels', 'listDistributionPosts' => $this->distributionChannels($admin),
            'link_pool.overview', 'listLinkPoolSites' => $this->linkPoolOverview($admin),
            default => throw new InvalidArgumentException("Unsupported read-only sandbox binding: {$binding}"),
        };
    }

    /** @return array<string, mixed> */
    private function dashboardSnapshot(Admin $admin, ProjectScope $projectScope): array
    {
        $this->requirePermission($admin, 'dashboard.view');
        $snapshot = $this->dashboardMetrics->snapshot($projectScope, $admin->canManageProtectedWorkflows());

        return $this->normalizeJson($snapshot);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function analyticsOverviewData(Admin $admin, ProjectScope $projectScope, array $args): array
    {
        $this->requirePermission($admin, 'analytics.view');
        $includeDistribution = $admin->canManageProtectedWorkflows();
        $filter = AnalyticsFilter::fromRequest($args, $projectScope);

        return $this->normalizeJson([
            'filter' => $filter->toArray(),
            'growth' => $this->growthOverview->snapshot($includeDistribution, $projectScope, false),
            'kpis' => $this->analyticsOverview->kpis($filter, $includeDistribution),
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function analyticsContent(Admin $admin, ProjectScope $projectScope, array $args): array
    {
        $this->requirePermission($admin, 'analytics.view');
        $filter = AnalyticsFilter::fromRequest($args, $projectScope);
        $limit = $this->boundedLimit($args['limit'] ?? 20, 100);

        return $this->normalizeJson([
            'filter' => $filter->toArray(),
            'kpis' => $this->analyticsOverview->kpis($filter, $admin->canManageProtectedWorkflows()),
            'publication_trend' => $this->analyticsOverview->publicationTrend($filter),
            'content_funnel' => $this->analyticsOverview->contentFunnel($filter),
            'top_content' => $this->analyticsOverview->topContent($filter, $limit),
            'category_distribution' => $this->analyticsOverview->categoryDistribution($filter),
            'performance' => $this->analyticsOverview->performanceStats($filter),
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function analyticsTraffic(Admin $admin, ProjectScope $projectScope, array $args): array
    {
        $this->requirePermission($admin, 'analytics.view');
        $contentFilter = AnalyticsFilter::fromRequest($args, $projectScope);
        $logFilter = AnalyticsLogFilter::fromRequest($args);

        return $this->normalizeJson([
            'filter' => $logFilter->toArray(),
            'summary' => $this->analyticsLogs->summary($logFilter, $contentFilter),
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function analyticsLeads(Admin $admin, ProjectScope $projectScope, array $args): array
    {
        $this->requirePermission($admin, 'analytics.view');
        $filter = LeadAnalyticsFilter::fromRequest($args, $projectScope);

        return $this->normalizeJson([
            'filter' => $filter->toArray(),
            'summary' => $this->leadAnalytics->summary($filter),
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function analyticsDistribution(Admin $admin, ProjectScope $projectScope, array $args): array
    {
        $this->requireSuperAdmin($admin, 'analytics.distribution.view');
        $filter = AnalyticsFilter::fromRequest($args, $projectScope);
        $status = is_string($args['status'] ?? null) ? trim((string) $args['status']) : 'all';

        return $this->normalizeJson([
            'filter' => $filter->toArray(),
            'summary' => $this->distributionAnalytics->summary($filter, $status),
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function visibilityOverview(Admin $admin, ProjectScope $projectScope, array $args): array
    {
        $this->requirePermission($admin, 'analytics.view');
        $filter = isset($args['days']) && is_numeric($args['days'])
            ? AiVisibilityAnalyticsFilter::forDays((int) $args['days'], $projectScope)
            : AiVisibilityAnalyticsFilter::fromRequest($args, $projectScope);

        return $this->normalizeJson([
            'filter' => $filter->toArray(),
            'overview' => $this->aiVisibility->overview($filter, false),
            'snapshot' => $this->aiVisibility->snapshot($filter->days(), $projectScope),
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function visibilityCompetitors(Admin $admin, array $args): array
    {
        $this->requirePermission($admin, 'analytics.view');
        $days = max(1, min(90, (int) ($args['days'] ?? 30)));

        return $this->normalizeJson([
            'days' => $days,
            'stats' => $this->competitorReport->stats($days),
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function visibilityRuns(Admin $admin, ProjectScope $projectScope, array $args): array
    {
        $this->requirePermission($admin, 'analytics.view');
        $days = max(1, min(90, (int) ($args['days'] ?? 30)));
        $limit = $this->boundedLimit($args['limit'] ?? 50);
        $keyword = trim((string) ($args['keyword'] ?? ''));

        $query = AiVisibilityRun::query()
            ->where('created_at', '>=', now()->subDays($days))
            ->when($keyword !== '', static fn ($q) => $q->where('query_text', 'like', '%'.$keyword.'%'))
            ->orderByDesc('created_at')
            ->limit($limit);

        $rows = $query->get([
            'id',
            'provider',
            'query_text',
            'status',
            'brand_mentioned',
            'site_cited',
            'created_at',
        ])->toArray();

        return $this->normalizeJson([
            'days' => $days,
            'count' => count($rows),
            'runs' => $rows,
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function tasksList(Admin $admin, ProjectScope $projectScope, array $args): array
    {
        $this->requirePermission($admin, 'tasks.view');
        $limit = $this->boundedLimit($args['limit'] ?? 50);
        $status = trim((string) ($args['status'] ?? ''));

        $query = Task::query();
        if ($projectScope->shouldFilterQueries()) {
            $this->scopedQuery->applyTasksScope($query, $projectScope);
        }
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $tasks = $query
            ->orderByDesc('id')
            ->limit($limit)
            ->get([
                'id',
                'name',
                'content_type',
                'status',
                'publish_scope',
                'article_limit',
                'publish_interval',
                'need_review',
                'updated_at',
            ])
            ->toArray();

        return $this->normalizeJson([
            'count' => count($tasks),
            'tasks' => $tasks,
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function articlesList(Admin $admin, ProjectScope $projectScope, array $args): array
    {
        $this->requirePermission($admin, 'articles.view');
        $limit = $this->boundedLimit($args['limit'] ?? 50);
        $status = trim((string) ($args['status'] ?? ''));
        $reviewStatus = trim((string) ($args['review_status'] ?? ''));

        $query = Article::query()->whereNull('deleted_at');
        if ($projectScope->shouldFilterQueries()) {
            $this->scopedQuery->applyArticlesScope($query, $projectScope);
        }
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }
        if ($reviewStatus !== '' && $reviewStatus !== 'all') {
            $query->where('review_status', $reviewStatus);
        }

        $articles = $query
            ->orderByDesc('id')
            ->limit($limit)
            ->get([
                'id',
                'title',
                'slug',
                'status',
                'review_status',
                'category_id',
                'author_id',
                'task_id',
                'view_count',
                'published_at',
                'created_at',
            ])
            ->toArray();

        return $this->normalizeJson([
            'count' => count($articles),
            'articles' => $articles,
        ]);
    }

    /** @return array<string, mixed> */
    private function materialsSummary(Admin $admin): array
    {
        $this->requirePermission($admin, 'materials.view');

        return $this->normalizeJson($this->dashboardMetrics->buildMaterialHealth());
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function leadsSummary(Admin $admin, ProjectScope $projectScope, array $args): array
    {
        $this->requirePermission($admin, 'leads.view');
        $limit = $this->boundedLimit($args['limit'] ?? 50);

        $query = LeadSubmission::query();
        if ($projectScope->shouldFilterQueries()) {
            $this->scopedQuery->applyLeadsScope($query, $projectScope);
        }

        $byStatus = (clone $query)
            ->selectRaw('status, COUNT(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status')
            ->map(static fn ($count): int => (int) $count)
            ->all();

        // Keep PII out of default sandbox summaries.
        $recent = (clone $query)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get(['id', 'lead_form_id', 'status', 'source_url', 'created_at'])
            ->toArray();

        return $this->normalizeJson([
            'total' => array_sum($byStatus),
            'by_status' => $byStatus,
            'recent_masked' => $recent,
        ]);
    }

    /** @return array<string, mixed> */
    private function distributionChannels(Admin $admin): array
    {
        $this->requireSuperAdmin($admin, 'distribution.manage');

        $channels = DistributionChannel::query()
            ->orderBy('id')
            ->get([
                'id',
                'name',
                'channel_type',
                'status',
                'target_url',
                'last_health_status',
                'last_health_checked_at',
                'updated_at',
            ])
            ->toArray();

        return $this->normalizeJson([
            'count' => count($channels),
            'channels' => $channels,
            'health' => $this->dashboardMetrics->buildDistributionHealth(),
        ]);
    }

    /** @return array<string, mixed> */
    private function linkPoolOverview(Admin $admin): array
    {
        // Note: check allows('link_pool.view') directly instead of canAccessModule('link_pool'),
        // because super_admin folds link_pool under distribution in V3 sidebar navigation.
        $this->requirePermission($admin, 'link_pool.view');

        $targetsTotal = Schema::hasTable('link_pool_targets') ? (int) DB::table('link_pool_targets')->count() : 0;
        $campaignsTotal = Schema::hasTable('link_campaigns') ? (int) DB::table('link_campaigns')->count() : 0;
        $activeCampaigns = Schema::hasTable('link_campaigns')
            ? (int) DB::table('link_campaigns')->where('status', 'active')->count()
            : 0;

        return [
            'targets_total' => $targetsTotal,
            'campaigns_total' => $campaignsTotal,
            'active_campaigns' => $activeCampaigns,
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function topicsList(Admin $admin, ProjectScope $projectScope, array $args): array
    {
        $this->requirePermission($admin, 'topics.view');
        if (! Schema::hasTable('topics')) {
            return ['items' => []];
        }

        $limit = $this->boundedLimit($args['limit'] ?? 50);
        $query = Topic::query()->select(['id', 'title', 'slug', 'site_key', 'draft_version', 'published_at', 'withdrawn_at', 'created_at']);
        if ($projectScope->shouldFilterQueries()) {
            if ($projectScope->siteKeys === []) {
                return ['items' => []];
            }
            $query->whereIn('site_key', $projectScope->siteKeys);
        }

        $items = $query->latest('id')->limit($limit)->get()->map(static fn (Topic $topic): array => [
            'id' => (int) $topic->getKey(),
            'title' => (string) $topic->title,
            'slug' => (string) ($topic->slug ?? ''),
            'site_key' => (string) ($topic->site_key ?? ''),
            'draft_version' => (int) ($topic->draft_version ?? 1),
            'published_at' => $topic->published_at?->toIso8601String(),
            'withdrawn_at' => $topic->withdrawn_at?->toIso8601String(),
            'created_at' => $topic->created_at?->toIso8601String(),
        ])->all();

        return ['items' => $items];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function projectsList(Admin $admin, ProjectScope $projectScope, array $args): array
    {
        $this->requirePermission($admin, 'projects.view');
        if (! Schema::hasTable('projects')) {
            return ['items' => []];
        }

        $limit = $this->boundedLimit($args['limit'] ?? 50);
        $query = Project::query()->select(['id', 'name', 'slug', 'is_default', 'created_at']);
        if ($projectScope->shouldFilterQueries()) {
            if ($projectScope->projectIds === []) {
                return ['items' => []];
            }
            $query->whereIn('id', $projectScope->projectIds);
        }

        $items = $query->orderBy('id')->limit($limit)->get()->map(static fn (Project $project): array => [
            'id' => (int) $project->getKey(),
            'name' => (string) $project->name,
            'slug' => (string) ($project->slug ?? ''),
            'is_default' => (bool) $project->is_default,
            'created_at' => $project->created_at?->toIso8601String(),
        ])->all();

        return ['items' => $items];
    }

    private function requirePermission(Admin $admin, string $permission): void
    {
        if (! $this->authorization->allows($admin, $permission)) {
            throw new AuthorizationException("Missing required permission: {$permission}");
        }
    }

    private function requireSuperAdmin(Admin $admin, string $permission): void
    {
        if (! $admin->canManageProtectedWorkflows() || ! $this->authorization->allows($admin, $permission)) {
            throw new AuthorizationException("Super-admin permission required: {$permission}");
        }
    }

    private function boundedLimit(mixed $requested, ?int $overrideMax = null): int
    {
        $max = $overrideMax ?? max(10, (int) config('ai-workspace.harness.sandbox.max_rows_per_query', 500));

        return max(1, min($max, is_numeric($requested) ? (int) $requested : 50));
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeJson(mixed $value): array
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $decoded = is_string($encoded) ? json_decode($encoded, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
