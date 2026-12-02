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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ProjectScopedQueryService
{
    /** @var array<string, bool> */
    private array $tableExistsCache = [];

    /** @var array<string, bool> */
    private array $columnExistsCache = [];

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

        $hasProjectIdColumn = Schema::hasColumn('articles', 'project_id');
        $hasHostedAssignments = Schema::hasTable('hosted_site_article_assignments');
        $hasDistributions = Schema::hasTable('article_distributions');
        $hasTaskChannels = Schema::hasTable('task_distribution_channels');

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

        $publishedArticles = 0;
        if (Schema::hasTable('articles')) {
            $articleQuery = Article::query()->whereNull('deleted_at')->where('status', 'published');
            $this->applyArticlesScope($articleQuery, $scope);
            $publishedArticles = (int) $articleQuery->count();
        }

        $todayViews = 0;
        if (Schema::hasTable('view_logs')) {
            $viewQuery = DB::table('view_logs')
                ->whereDate('created_at', now()->toDateString())
                ->where('method', 'GET')
                ->whereIn('source', AnalyticsLogFilter::supportedSources());
            $this->applyViewLogsScope($viewQuery, $scope);
            $todayViews = (int) $viewQuery->count();
        }

        $totalLeads = 0;
        $pendingLeads = 0;
        if (Schema::hasTable('lead_submissions')) {
            $leadQuery = LeadSubmission::query();
            $this->applyLeadsScope($leadQuery, $scope);
            $leadStats = $leadQuery
                ->selectRaw('COUNT(*) AS total_count')
                ->selectRaw('SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) AS pending_count', [
                    LeadSubmission::STATUS_NEW,
                    LeadSubmission::STATUS_CONTACTED,
                ])
                ->first();
            $totalLeads = (int) ($leadStats->total_count ?? 0);
            $pendingLeads = (int) ($leadStats->pending_count ?? 0);
        }

        return [
            'published_articles' => $publishedArticles,
            'today_views' => $todayViews,
            'pending_leads' => $pendingLeads,
            'total_leads' => $totalLeads,
            'member_count' => $project->members->count(),
            'binding_count' => $project->siteBindings->count(),
        ];
    }
}
