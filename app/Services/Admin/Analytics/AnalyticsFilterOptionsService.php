<?php

namespace App\Services\Admin\Analytics;

use App\Data\Admin\ProjectScope;
use App\Models\Article;
use App\Models\Category;
use App\Models\DistributionChannel;
use App\Models\Task;
use App\Services\Admin\ProjectScopedQueryService;
use Illuminate\Support\Facades\Schema;

class AnalyticsFilterOptionsService
{
    /**
     * @return array<string, mixed>
     */
    public function get(bool $includeChannels = false, ?AnalyticsFilter $filter = null): array
    {
        $scope = $filter?->projectScope;
        $shouldScope = $scope instanceof ProjectScope && $scope->shouldFilterQueries();
        $scopedQuery = $shouldScope ? app(ProjectScopedQueryService::class) : null;

        $channels = collect();
        if ($includeChannels && Schema::hasTable('distribution_channels')) {
            if (! $shouldScope) {
                $channels = DistributionChannel::query()->orderBy('name')->select('id', 'name')->get();
            } elseif ($scope->distributionChannelIds !== []) {
                $channels = DistributionChannel::query()
                    ->whereIn('id', $scope->distributionChannelIds)
                    ->orderBy('name')
                    ->select('id', 'name')
                    ->get();
            }
        }

        $tasks = collect();
        if (! ($filter?->publishedOnly ?? false) && Schema::hasTable('tasks')) {
            $taskQuery = Task::query();
            if ($shouldScope && $scopedQuery !== null) {
                $scopedQuery->applyTasksScope($taskQuery, $scope, 'tasks');
            }
            $tasks = $taskQuery
                ->when($filter?->taskId !== null, fn ($query) => $query->orderByRaw('CASE WHEN tasks.id = ? THEN 0 ELSE 1 END', [$filter->taskId]))
                ->orderByDesc('created_at')
                ->select('id', 'name')
                ->limit(100)
                ->get();
        }

        $articles = collect();
        if (Schema::hasTable('articles')) {
            $articleQuery = Article::query()->whereNull('deleted_at');
            if ($shouldScope && $scopedQuery !== null) {
                $scopedQuery->applyArticlesScope($articleQuery, $scope, 'articles');
            }
            if ($filter?->publishedOnly ?? false) {
                $articleQuery->where('status', 'published');
            }
            $articles = $articleQuery
                ->when($filter?->articleId !== null, fn ($query) => $query->orderByRaw('CASE WHEN articles.id = ? THEN 0 ELSE 1 END', [$filter->articleId]))
                ->orderByDesc('created_at')
                ->select('id', 'title')
                ->limit(100)
                ->get();
        }

        return [
            'channels' => $channels,
            'tasks' => $tasks,
            'categories' => Schema::hasTable('categories') ? Category::query()
                ->orderBy('name')
                ->select('id', 'name')
                ->get() : collect(),
            'articles' => $articles,
        ];
    }
}
