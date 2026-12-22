<?php

namespace App\Services\CitySubsites;

use App\Data\Admin\ProjectScope;
use App\Models\Admin;
use App\Models\Article;
use App\Models\CitySubsiteArticle;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskCitySubsitePolicy;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectScopedQueryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CitySubsiteSyncTaskService
{
    public const CONTENT_TYPE = 'city_subsite_sync';

    public function __construct(
        private readonly CitySubsiteDeliveryService $delivery,
        private readonly CitySubsiteRoutingService $routing,
        private readonly ProjectContextResolver $projects,
        private readonly ProjectScopedQueryService $scopedQuery,
    ) {}

    /**
     * 同步任务会把主站内容写入全国城市分站，项目范围受限的账号必须持有绑定主站的项目，
     * 且只能选用本项目范围内的来源任务。返回该任务需要绑定的项目，全局账号返回 null。
     *
     * @param  list<int>  $sourceTaskIds
     */
    public function authorize(Admin $actor, array $sourceTaskIds = []): ?Project
    {
        $scope = $this->projects->fullAuthorizedScope($actor);
        if (! $scope->shouldFilterQueries()) {
            return null;
        }

        $project = $scope->availableProjects->first(static fn (Project $project): bool => $project->bindsPrimarySite());
        abort_unless($project instanceof Project, 403);

        $sourceTaskIds = array_values(array_unique($sourceTaskIds));
        if ($sourceTaskIds !== []) {
            $allowed = Task::query()->whereKey($sourceTaskIds);
            $this->scopedQuery->applyTasksScope($allowed, $scope);
            abort_unless($allowed->count() === count($sourceTaskIds), 403);
        }

        return $project;
    }

    /** @param array<string,mixed> $data */
    public function save(array $data, Admin $actor, ?Task $task = null): Task
    {
        $syncSource = [
            'category_ids' => array_values(array_unique(array_filter(array_map('intval', (array) ($data['source_category_ids'] ?? []))))),
            'source_task_ids' => array_values(array_unique(array_filter(array_map('intval', (array) ($data['source_task_ids'] ?? []))))),
            'batch_size' => max(1, min(50, (int) ($data['batch_size'] ?? 3))),
            'skip_already_synced' => filter_var($data['skip_already_synced'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
        // 来源范围一经限定就跟随策略保存：他人编辑任务或项目被删除，都不会把它放宽为全站文章。
        $project = $this->authorize($actor, $syncSource['source_task_ids']);
        $projectId = $task?->citySubsitePolicy()->first()?->sync_source_config['project_id'] ?? $project?->id;
        if ($projectId !== null) {
            $syncSource['project_id'] = (int) $projectId;
        }

        $policyInput = [
            'enabled' => true,
            'scope_mode' => (string) ($data['city_scope_mode'] ?? TaskCitySubsitePolicy::SCOPE_ALL_ONLINE),
            'allowed_levels' => (array) ($data['city_allowed_levels'] ?? []),
            'routing_strategy' => (string) ($data['city_routing_strategy'] ?? TaskCitySubsitePolicy::ROUTING_RANDOM_BALANCED),
            'targets_per_article' => max(1, min(50, (int) ($data['city_targets_per_article'] ?? 1))),
            'localization_mode' => (string) ($data['city_localization_mode'] ?? TaskCitySubsitePolicy::LOCALIZATION_AS_IS),
            'title_template' => $data['city_title_template'] ?? null,
            'daily_limit_per_subsite' => $data['city_daily_limit_per_subsite'] ?? null,
            'region_adcodes' => (array) ($data['city_region_adcodes'] ?? []),
            'sync_source_config' => $syncSource,
        ];

        if ($policyInput['scope_mode'] === TaskCitySubsitePolicy::SCOPE_SELECTED_REGIONS
            && array_filter($policyInput['region_adcodes']) === []) {
            throw ValidationException::withMessages(['city_region_adcodes' => '请至少勾选一个目标省、市或区县。']);
        }

        $intervalSeconds = max(60, (int) ($data['publish_interval_minutes'] ?? 60) * 60);
        $status = in_array($data['status'] ?? '', ['active', 'paused'], true) ? (string) $data['status'] : 'paused';

        return DB::transaction(function () use ($data, $actor, $task, $project, $policyInput, $intervalSeconds, $status): Task {
            $attributes = [
                'name' => trim((string) $data['name']),
                'content_type' => self::CONTENT_TYPE,
                'target_site_key' => 'city_subsites',
                'publish_scope' => 'distribution_only',
                'distribution_strategy' => 'broadcast',
                'publish_interval' => $intervalSeconds,
                'article_limit' => max(1, min(100000, (int) ($data['article_limit'] ?? 100))),
                'draft_limit' => 10,
                'is_loop' => filter_var($data['is_loop'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                'need_review' => 0,
                'status' => $status,
                'schedule_enabled' => $status === 'active' ? 1 : 0,
                'next_run_at' => $status === 'active' ? now() : null,
                'model_access_admin_id' => (int) $actor->id,
                'model_access_admin_role' => (string) $actor->role,
                'model_access_policy_version' => (int) ($actor->ai_config_access_version ?? 1),
            ];

            if (! $task instanceof Task) {
                $task = new Task;
                if ($project instanceof Project) {
                    $attributes['project_id'] = (int) $project->id;
                }
            }
            $task->forceFill($attributes)->save();

            $this->delivery->syncTaskPolicy($task, $policyInput);

            return $task->fresh('citySubsitePolicy.targets');
        });
    }

    public function hasWork(Task $task): bool
    {
        if ($task->content_type !== self::CONTENT_TYPE || $task->status !== 'active') {
            return false;
        }

        $policy = $task->citySubsitePolicy()->with('targets')->first();
        if (! $policy instanceof TaskCitySubsitePolicy || ! $policy->enabled) {
            return false;
        }

        $limit = max(1, (int) ($task->article_limit ?? 100));
        if (! (bool) $task->is_loop && (int) $task->published_count >= $limit) {
            return false;
        }

        return $this->routing->eligibleSubsites($policy)->isNotEmpty();
    }

    /**
     * Execute one scheduled batch of content synchronization to city subsites.
     *
     * @return array{article_id:?int,title:string,message:string,meta:array<string,mixed>}
     */
    public function run(Task $task): array
    {
        $policy = $task->citySubsitePolicy()->with('targets')->first();
        if (! $policy instanceof TaskCitySubsitePolicy || ! $policy->enabled) {
            return [
                'article_id' => null,
                'title' => $task->name,
                'message' => '分站同步策略未启用，已跳过。',
                'meta' => ['content_type' => self::CONTENT_TYPE, 'synced' => 0],
            ];
        }

        $sourceConfig = is_array($policy->sync_source_config) ? $policy->sync_source_config : [];
        $batchSize = max(1, min(50, (int) ($sourceConfig['batch_size'] ?? 3)));
        $categoryIds = array_values(array_filter(array_map('intval', (array) ($sourceConfig['category_ids'] ?? []))));
        $sourceTaskIds = array_values(array_filter(array_map('intval', (array) ($sourceConfig['source_task_ids'] ?? []))));
        $skipAlreadySynced = (bool) ($sourceConfig['skip_already_synced'] ?? true);

        $articleQuery = Article::query()
            ->published()
            ->when($categoryIds !== [], fn ($q) => $q->whereIn('category_id', $categoryIds))
            ->when($sourceTaskIds !== [], fn ($q) => $q->whereIn('task_id', $sourceTaskIds))
            ->when($skipAlreadySynced, function ($q) use ($task): void {
                $q->whereNotExists(function ($sub) use ($task): void {
                    $sub->selectRaw('1')
                        ->from('city_subsite_articles')
                        ->whereColumn('city_subsite_articles.article_id', 'articles.id')
                        ->where('city_subsite_articles.task_id', (int) $task->id)
                        ->whereNull('city_subsite_articles.deleted_at');
                });
            })
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit($batchSize);
        if (isset($sourceConfig['project_id'])) {
            $project = Project::query()->find((int) $sourceConfig['project_id']);
            $this->scopedQuery->applyArticlesScope($articleQuery, $project?->bindsPrimarySite()
                ? ProjectScope::forProject($project)
                : ProjectScope::empty(collect()));
        }

        $articles = $articleQuery->get();
        $totalDeliveries = 0;
        $lastArticleId = null;
        $lastTitle = $task->name;

        foreach ($articles as $article) {
            $deliveredIds = $this->delivery->deliverArticleToPolicy($article, $policy, CitySubsiteArticle::SOURCE_TASK_SYNC);
            if ($deliveredIds !== []) {
                $totalDeliveries += count($deliveredIds);
                $lastArticleId = (int) $article->id;
                $lastTitle = (string) $article->title;
            }
        }

        $intervalSeconds = max(60, (int) ($task->publish_interval ?: 3600));
        $now = now();

        $task->forceFill([
            'created_count' => (int) $task->created_count + $totalDeliveries,
            'published_count' => (int) $task->published_count + $totalDeliveries,
            'last_run_at' => $now,
            'last_success_at' => $now,
            'next_run_at' => $now->copy()->addSeconds($intervalSeconds),
        ])->save();

        return [
            'article_id' => $lastArticleId,
            'title' => $lastTitle,
            'message' => sprintf('本轮同步 %d 篇源文章，写入 %d 条城市分站内容。', $articles->count(), $totalDeliveries),
            'meta' => [
                'content_type' => self::CONTENT_TYPE,
                'source_articles' => $articles->count(),
                'synced_deliveries' => $totalDeliveries,
            ],
        ];
    }
}
