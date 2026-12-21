<?php

namespace App\Services\Admin;

use App\Data\Admin\ProjectScope;
use App\Models\Admin;
use App\Models\Article;
use App\Models\LeadSubmission;
use App\Models\Project;
use App\Services\Admin\Analytics\AnalyticsLogFilter;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ProjectScopedQueryService
{
    /** @var array<string, bool> */
    private array $tableExistsCache = [];

    /** @var array<string, bool> */
    private array $columnExistsCache = [];

    public function projectIndex(Collection $allVisible, string $search, string $statusFilter): array
    {
        $allVisible->load(['members.admin:id,username,display_name,role,status']);

        $filtered = $allVisible->filter(static function (Project $project) use ($search, $statusFilter): bool {
            if ($statusFilter !== 'all' && (string) $project->status !== $statusFilter) {
                return false;
            }
            if ($search !== '') {
                $haystack = strtolower(implode(' ', array_filter([
                    (string) $project->name,
                    (string) ($project->client_name ?? ''),
                    (string) $project->slug,
                    (string) ($project->primarySiteSummary()['label'] ?? ''),
                ])));

                return str_contains($haystack, strtolower($search));
            }

            return true;
        })->values();

        $snapshots = $this->projectSnapshots($filtered);

        $stats = [
            'total_projects' => $allVisible->count(),
            'active_projects' => $allVisible->where('status', Project::STATUS_ACTIVE)->count(),
            'bound_sites' => $allVisible->sum(static fn (Project $p): int => $p->siteBindings->count()),
            'assigned_members' => $allVisible->pluck('members')->flatten()->pluck('admin_id')->unique()->count(),
        ];

        return [$filtered, $snapshots, $stats];
    }

    public function recentProjectActivity(Admin $admin, ProjectScope $scope): array
    {
        $recentArticles = collect();
        if (Schema::hasTable('articles')) {
            $articleQuery = Article::query()
                ->whereNull('deleted_at')
                ->when($admin->isClient(), static fn ($q) => $q->where('status', 'published'))
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->limit(6);
            $this->applyArticlesScope($articleQuery, $scope);
            $recentArticles = $articleQuery->get(['id', 'title', 'slug', 'status', 'published_at', 'created_at']);
        }

        $recentLeads = collect();
        if (Schema::hasTable('lead_submissions')) {
            $leadQuery = LeadSubmission::query()
                ->with('form:id,name')
                ->orderByDesc('created_at')
                ->limit(5);
            $this->applyLeadsScope($leadQuery, $scope);
            $recentLeads = $leadQuery->get(['id', 'lead_form_id', 'status', 'source_url', 'created_at']);
        }

        return [$recentArticles, $recentLeads];
    }

    private function hasTable(string $table): bool
    {
        return $this->tableExistsCache[$table] ??= Schema::hasTable($table);
    }

    private function hasColumn(string $table, string $column): bool
    {
        return $this->columnExistsCache[$table.'.'.$column] ??= Schema::hasColumn($table, $column);
    }

    /**
     * Assert that every existing article ID in the list is accessible within the admin's authorized project scope.
     *
     * @param  list<int>  $articleIds
     */
    public function assertArticlesAccessible(Admin $admin, array $articleIds, bool $trashed = false): void
    {
        if (! $admin->usesAssignedProjectScope()) {
            return;
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $articleIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return;
        }

        $scope = app(ProjectContextResolver::class)->fullAuthorizedScope($admin);
        $baseQuery = $trashed ? Article::onlyTrashed() : Article::query();
        $existingIds = (clone $baseQuery)->whereIn('id', $ids)->pluck('id')->all();
        if ($existingIds === []) {
            return;
        }

        $scopedQuery = $trashed ? Article::onlyTrashed() : Article::query();
        $this->applyArticlesScope($scopedQuery, $scope);
        $allowedCount = $scopedQuery->whereIn('id', $existingIds)->count();

        abort_if($allowedCount !== count($existingIds), 403, 'Forbidden');
    }

    public function applyViewLogsScope(QueryBuilder $query, ProjectScope $scope, string $table = 'view_logs'): QueryBuilder
    {
        if (! $scope->shouldFilterQueries()) {
            return $query;
        }

        if ($scope->isEmpty || (! $scope->includesPrimarySite && $scope->hostedSiteProfileIds === [])) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (QueryBuilder $scoped) use ($scope, $table): void {
            $hasCondition = false;
            if ($scope->includesPrimarySite) {
                $scoped->where(function (QueryBuilder $primary) use ($table): void {
                    $primary->whereNull($table.'.hosted_site_profile_id')
                        ->whereIn($table.'.source', ['local', 'server']);
                });
                $hasCondition = true;
            }

            if ($scope->hostedSiteProfileIds !== []) {
                $method = $hasCondition ? 'orWhereIn' : 'whereIn';
                $scoped->{$method}($table.'.hosted_site_profile_id', $scope->hostedSiteProfileIds);
            }
        });
    }

    public function applyLeadsScope(EloquentBuilder|QueryBuilder $query, ProjectScope $scope, string $table = 'lead_submissions'): EloquentBuilder|QueryBuilder
    {
        if (! $scope->shouldFilterQueries()) {
            return $query;
        }

        if ($scope->isEmpty || (! $scope->includesPrimarySite && $scope->hostedSiteProfileIds === [])) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function ($scoped) use ($scope, $table): void {
            $hasCondition = false;
            if ($scope->includesPrimarySite) {
                $scoped->whereNull($table.'.hosted_site_profile_id');
                $hasCondition = true;
            }

            if ($scope->hostedSiteProfileIds !== []) {
                $method = $hasCondition ? 'orWhereIn' : 'whereIn';
                $scoped->{$method}($table.'.hosted_site_profile_id', $scope->hostedSiteProfileIds);
            }
        });
    }

    public function applyDistributionsScope(EloquentBuilder|QueryBuilder $query, ProjectScope $scope, string $table = 'article_distributions'): EloquentBuilder|QueryBuilder
    {
        if (! $scope->shouldFilterQueries()) {
            return $query;
        }

        if ($scope->isEmpty || $scope->distributionChannelIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn($table.'.distribution_channel_id', $scope->distributionChannelIds);
    }

    public function applyTasksScope(EloquentBuilder|QueryBuilder $query, ProjectScope $scope, string $table = 'tasks'): EloquentBuilder|QueryBuilder
    {
        if (! $scope->shouldFilterQueries()) {
            return $query;
        }

        if ($scope->isEmpty) {
            return $query->whereRaw('1 = 0');
        }

        $hasProjectIdColumn = $this->hasColumn('tasks', 'project_id');
        $hasPivotTable = $this->hasTable('task_distribution_channels');
        $hasTargetSiteKey = $this->hasColumn('tasks', 'target_site_key');
        $hasContentType = $this->hasColumn('tasks', 'content_type');

        // Explicit ownership takes precedence. Only legacy rows may inherit access from a site or channel.
        if ($hasProjectIdColumn) {
            $query->where(function ($owned) use ($table, $scope): void {
                $owned->whereNull($table.'.project_id')->orWhereIn($table.'.project_id', $scope->projectIds);
            });
        }

        return $query->where(function ($scoped) use ($scope, $table, $hasProjectIdColumn, $hasPivotTable, $hasTargetSiteKey, $hasContentType): void {
            $hasCondition = false;

            if ($hasProjectIdColumn && $scope->projectIds !== []) {
                $scoped->whereIn($table.'.project_id', $scope->projectIds);
                $hasCondition = true;
            }

            if ($scope->includesPrimarySite) {
                $method = $hasCondition ? 'orWhere' : 'where';
                $scoped->{$method}(function ($primary) use ($table, $hasProjectIdColumn, $hasTargetSiteKey, $hasContentType): void {
                    if ($hasProjectIdColumn) {
                        $primary->whereNull($table.'.project_id');
                    }
                    $primary->where(function ($publishScope) use ($table): void {
                        $publishScope->whereNull($table.'.publish_scope')
                            ->orWhere($table.'.publish_scope', '!=', 'distribution_only');
                    });
                    if ($hasTargetSiteKey && $hasContentType) {
                        $primary->where(function ($topicScope) use ($table): void {
                            $topicScope->whereNull($table.'.content_type')
                                ->orWhere($table.'.content_type', '!=', 'topic')
                                ->orWhereNull($table.'.target_site_key')
                                ->orWhere($table.'.target_site_key', 'primary');
                        });
                    }
                });
                $hasCondition = true;
            }

            if ($hasPivotTable && $scope->distributionChannelIds !== []) {
                $method = $hasCondition ? 'orWhereExists' : 'whereExists';
                $scoped->{$method}(function (QueryBuilder $exists) use ($scope, $table): void {
                    $exists->selectRaw('1')
                        ->from('task_distribution_channels as tdc')
                        ->whereColumn('tdc.task_id', $table.'.id')
                        ->whereIn('tdc.distribution_channel_id', $scope->distributionChannelIds);
                });
                $hasCondition = true;
            }

            if ($scope->siteKeys !== [] && Schema::hasColumn('tasks', 'target_site_key')) {
                $method = $hasCondition ? 'orWhereIn' : 'whereIn';
                $scoped->{$method}($table.'.target_site_key', $scope->siteKeys);
                $hasCondition = true;
            }

            if (! $hasCondition) {
                $scoped->whereRaw('1 = 0');
            }
        });
    }

    public function applyArticlesScope(EloquentBuilder|QueryBuilder $query, ProjectScope $scope, string $table = 'articles'): EloquentBuilder|QueryBuilder
    {
        if (! $scope->shouldFilterQueries()) {
            return $query;
        }

        if ($scope->isEmpty) {
            return $query->whereRaw('1 = 0');
        }

        $hasProjectIdColumn = $this->hasColumn('articles', 'project_id');
        $hasHostedAssignments = $this->hasTable('hosted_site_article_assignments');
        $hasDistributions = $this->hasTable('article_distributions');
        $hasTaskChannels = $this->hasTable('task_distribution_channels');

        return $query->where(function ($scoped) use (
            $scope,
            $table,
            $hasProjectIdColumn,
            $hasHostedAssignments,
            $hasDistributions,
            $hasTaskChannels,
        ): void {
            $hasCondition = false;

            if ($hasProjectIdColumn && $scope->projectIds !== []) {
                $scoped->whereIn($table.'.project_id', $scope->projectIds);
                $hasCondition = true;
            }

            if ($scope->includesPrimarySite) {
                $method = $hasCondition ? 'orWhere' : 'where';
                $scoped->{$method}(function ($primary) use ($table, $hasProjectIdColumn): void {
                    if ($hasProjectIdColumn) {
                        $primary->whereNull($table.'.project_id');
                    }
                    $primary->where(function ($taskScope) use ($table): void {
                        $taskScope->whereNull($table.'.task_id')
                            ->orWhereExists(function (QueryBuilder $taskQuery) use ($table): void {
                                $taskQuery->selectRaw('1')
                                    ->from('tasks as p_task')
                                    ->whereColumn('p_task.id', $table.'.task_id')
                                    ->where(function (QueryBuilder $ps): void {
                                        $ps->whereNull('p_task.publish_scope')
                                            ->orWhere('p_task.publish_scope', '!=', 'distribution_only');
                                    });
                            });
                    });
                });
                $hasCondition = true;
            }

            if ($hasHostedAssignments && $scope->hostedSiteProfileIds !== []) {
                $method = $hasCondition ? 'orWhereExists' : 'whereExists';
                $scoped->{$method}(function (QueryBuilder $exists) use ($scope, $table): void {
                    $exists->selectRaw('1')
                        ->from('hosted_site_article_assignments as hsaa')
                        ->whereColumn('hsaa.article_id', $table.'.id')
                        ->whereIn('hsaa.hosted_site_profile_id', $scope->hostedSiteProfileIds);
                });
                $hasCondition = true;
            }

            if ($hasDistributions && $scope->distributionChannelIds !== []) {
                $method = $hasCondition ? 'orWhereExists' : 'whereExists';
                $scoped->{$method}(function (QueryBuilder $exists) use ($scope, $table): void {
                    $exists->selectRaw('1')
                        ->from('article_distributions as pad')
                        ->whereColumn('pad.article_id', $table.'.id')
                        ->whereIn('pad.distribution_channel_id', $scope->distributionChannelIds);
                });
                $hasCondition = true;
            }

            if ($hasTaskChannels && $scope->distributionChannelIds !== []) {
                $method = $hasCondition ? 'orWhereExists' : 'whereExists';
                $scoped->{$method}(function (QueryBuilder $exists) use ($scope, $table): void {
                    $exists->selectRaw('1')
                        ->from('task_distribution_channels as ptdc')
                        ->whereColumn('ptdc.task_id', $table.'.task_id')
                        ->whereIn('ptdc.distribution_channel_id', $scope->distributionChannelIds);
                });
                $hasCondition = true;
            }

            if (! $hasCondition) {
                $scoped->whereRaw('1 = 0');
            }
        });
    }

    public function applyAiVisibilityScope(EloquentBuilder|QueryBuilder $query, ProjectScope $scope, string $table): EloquentBuilder|QueryBuilder
    {
        if (! $scope->shouldFilterQueries()) {
            return $query;
        }

        if ($scope->isEmpty) {
            return $query->whereRaw('1 = 0');
        }

        if (! Schema::hasColumn($table, 'project_id')) {
            return $scope->includesPrimarySite ? $query : $query->whereRaw('1 = 0');
        }

        return $query->where(function ($scoped) use ($scope, $table): void {
            $scoped->whereIn($table.'.project_id', $scope->projectIds);
            if ($scope->includesPrimarySite) {
                $scoped->orWhereNull($table.'.project_id');
            }
        });
    }

    /**
     * @return array{published_articles:int,today_views:int,pending_leads:int,total_leads:int,member_count:int,binding_count:int}
     */
    public function snapshotForProject(Project $project): array
    {
        $project->loadMissing(['siteBindings', 'members']);

        return $this->projectSnapshots(collect([$project]))[(int) $project->id];
    }

    /** Reuse the same scope predicates for single and grouped counters. */
    private function projectSnapshots(Collection $projects): array
    {
        $snapshots = [];
        $batch = null;
        $size = 0;
        $flush = static function () use (&$batch, &$size, &$snapshots): void {
            if ($batch === null) {
                return;
            }
            foreach ($batch->get() as $row) {
                $values = (array) $row;
                unset($values['snapshot_id']);
                $snapshots[(int) $row->snapshot_id] = array_map('intval', $values);
            }
            $batch = null;
            $size = 0;
        };

        foreach ($projects as $project) {
            $query = $this->snapshotQuery($project);
            if ($batch && ($size >= 20 || count($batch->getBindings()) + count($query->getBindings()) > 900)) {
                $flush();
            }
            $batch = $batch ? $batch->unionAll($query) : $query;
            $size++;
        }
        $flush();

        return $snapshots;
    }

    private function snapshotQuery(Project $project): QueryBuilder
    {
        $scope = new ProjectScope(
            isUnrestrictedAll: false,
            isEmpty: false,
            selectedProject: $project,
            projectIds: [(int) $project->id],
            includesPrimarySite: $project->bindsPrimarySite(),
            hostedSiteProfileIds: $project->hostedSiteProfileIds(),
            distributionChannelIds: $project->distributionChannelIds(),
            siteKeys: $project->siteKeys(),
            availableProjects: collect([$project]),
            canSelectAllOption: false,
        );

        $query = DB::query()->selectRaw('CAST(? AS BIGINT) AS snapshot_id', [(int) $project->id]);
        if ($this->hasTable('articles')) {
            $articles = Article::query()->whereNull('deleted_at')->where('status', 'published');
            $this->applyArticlesScope($articles, $scope);
            $query->selectSub($articles->selectRaw('COUNT(*)'), 'published_articles');
        } else {
            $query->selectRaw('0 AS published_articles');
        }
        if ($this->hasTable('view_logs')) {
            $views = DB::table('view_logs')->whereDate('created_at', now()->toDateString())
                ->where('method', 'GET')->whereIn('source', AnalyticsLogFilter::supportedSources());
            $this->applyViewLogsScope($views, $scope);
            $query->selectSub($views->selectRaw('COUNT(*)'), 'today_views');
        } else {
            $query->selectRaw('0 AS today_views');
        }
        if ($this->hasTable('lead_submissions')) {
            $leads = LeadSubmission::query();
            $this->applyLeadsScope($leads, $scope);
            $query->fromSub($leads->selectRaw('COUNT(*) AS total_leads')
                ->selectRaw('SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) AS pending_leads', [
                    LeadSubmission::STATUS_NEW,
                    LeadSubmission::STATUS_CONTACTED,
                ]), 'lead_counts')->addSelect(['pending_leads', 'total_leads']);
        } else {
            $query->selectRaw('0 AS pending_leads, 0 AS total_leads');
        }

        return $query->selectRaw('CAST(? AS BIGINT) AS member_count, CAST(? AS BIGINT) AS binding_count', [
            $project->members->count(), $project->siteBindings->count(),
        ]);
    }
}
