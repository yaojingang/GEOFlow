<?php

namespace App\Services\CitySubsites;

use App\Models\Article;
use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Models\CitySubsiteConfig;
use App\Models\Task;
use App\Models\TaskCitySubsitePolicy;
use App\Models\TaskCitySubsiteTarget;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CitySubsiteDeliveryService
{
    public function __construct(
        private readonly CitySubsiteRoutingService $routing,
        private readonly CityTemplateVariableRenderer $renderer,
    ) {}

    /**
     * Persist or update a task's city subsite routing policy and selected region targets.
     *
     * @param  array<string,mixed>  $input
     */
    public function syncTaskPolicy(Task $task, array $input): TaskCitySubsitePolicy
    {
        return DB::transaction(function () use ($task, $input): TaskCitySubsitePolicy {
            $enabled = (bool) ($input['enabled'] ?? false);
            $configId = isset($input['config_id']) && (int) $input['config_id'] > 0
                ? (int) $input['config_id']
                : CitySubsiteConfig::query()->where('target_type', CitySubsiteConfig::TARGET_PRIMARY)->value('id');

            $scopeMode = in_array($input['scope_mode'] ?? '', [
                TaskCitySubsitePolicy::SCOPE_ALL_ONLINE,
                TaskCitySubsitePolicy::SCOPE_BY_LEVEL,
                TaskCitySubsitePolicy::SCOPE_SELECTED_REGIONS,
                TaskCitySubsitePolicy::SCOPE_SELECTED_SUBSITES,
            ], true) ? (string) $input['scope_mode'] : TaskCitySubsitePolicy::SCOPE_ALL_ONLINE;

            $routingStrategy = in_array($input['routing_strategy'] ?? '', TaskCitySubsitePolicy::ROUTING_STRATEGIES, true)
                ? (string) $input['routing_strategy']
                : TaskCitySubsitePolicy::ROUTING_RANDOM_BALANCED;

            $localizationMode = in_array($input['localization_mode'] ?? '', [
                TaskCitySubsitePolicy::LOCALIZATION_AS_IS,
                TaskCitySubsitePolicy::LOCALIZATION_TITLE_TEMPLATE,
                TaskCitySubsitePolicy::LOCALIZATION_AI_LOCALIZE,
            ], true) ? (string) $input['localization_mode'] : TaskCitySubsitePolicy::LOCALIZATION_AS_IS;

            $allowedLevels = array_values(array_unique(array_filter(
                array_map('intval', (array) ($input['allowed_levels'] ?? [])),
                static fn (int $lvl): bool => in_array($lvl, [2, 3], true)
            )));

            $policy = TaskCitySubsitePolicy::query()->updateOrCreate(
                ['task_id' => (int) $task->id],
                [
                    'enabled' => $enabled,
                    'config_id' => $configId ? (int) $configId : null,
                    'scope_mode' => $scopeMode,
                    'allowed_levels' => $allowedLevels !== [] ? $allowedLevels : null,
                    'routing_strategy' => $routingStrategy,
                    'targets_per_article' => max(1, min(50, (int) ($input['targets_per_article'] ?? 1))),
                    'localization_mode' => $localizationMode,
                    'title_template' => filled($input['title_template'] ?? null) ? trim((string) $input['title_template']) : null,
                    'daily_limit_per_subsite' => isset($input['daily_limit_per_subsite']) && (int) $input['daily_limit_per_subsite'] > 0
                        ? (int) $input['daily_limit_per_subsite']
                        : null,
                    'sync_source_config' => is_array($input['sync_source_config'] ?? null) ? $input['sync_source_config'] : null,
                ]
            );

            $policy->targets()->delete();

            $regionCodes = array_values(array_unique(array_filter(array_map(
                static fn (mixed $v): string => trim((string) $v),
                (array) ($input['region_adcodes'] ?? [])
            ))));
            $now = now();
            $targetRows = [];
            foreach ($regionCodes as $code) {
                $targetRows[] = [
                    'policy_id' => (int) $policy->id,
                    'target_type' => TaskCitySubsiteTarget::TYPE_REGION,
                    'region_adcode' => $code,
                    'city_subsite_id' => null,
                    'include_descendants' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            if ($targetRows !== []) {
                TaskCitySubsiteTarget::query()->insert($targetRows);
            }

            return $policy->fresh('targets');
        });
    }

    /**
     * Dispatch an article to city subsites based on its task's city subsite policy.
     *
     * @return list<int> Created/updated city_subsite_articles IDs
     */
    public function dispatchForArticle(Article $article, string $action = 'publish'): array
    {
        if (! Schema::hasTable('task_city_subsite_policies') || ! $article->task_id) {
            return [];
        }

        $policy = TaskCitySubsitePolicy::query()
            ->with('targets')
            ->where('task_id', (int) $article->task_id)
            ->first();

        if (! $policy instanceof TaskCitySubsitePolicy || ! $policy->enabled) {
            return [];
        }

        if ($action === 'delete') {
            return $this->withdrawArticle($article);
        }

        return $this->deliverArticleToPolicy($article, $policy, CitySubsiteArticle::SOURCE_TASK_AUTO);
    }

    /**
     * Deliver one article into subsites selected by a policy.
     *
     * @return list<int>
     */
    public function deliverArticleToPolicy(
        Article $article,
        TaskCitySubsitePolicy $policy,
        string $sourceType = CitySubsiteArticle::SOURCE_TASK_AUTO,
    ): array {
        $subsites = $this->routing->selectTargets($policy, $article);
        if ($subsites->isEmpty()) {
            return [];
        }

        $ids = [];
        $now = now();

        DB::transaction(function () use ($article, $policy, $subsites, $sourceType, $now, &$ids): void {
            foreach ($subsites as $subsite) {
                $customTitle = null;
                $titleMode = 'as_is';

                if ($policy->localization_mode === TaskCitySubsitePolicy::LOCALIZATION_TITLE_TEMPLATE
                    && filled($policy->title_template)) {
                    $vars = $this->renderer->variables($subsite, [
                        'title' => (string) $article->title,
                        'site_name' => (string) config('geoflow.site_name', config('app.name')),
                    ]);
                    $customTitle = $this->renderer->render((string) $policy->title_template, $vars);
                    $titleMode = 'template_prefix';
                }

                $record = CitySubsiteArticle::withTrashed()->firstOrNew([
                    'city_subsite_id' => (int) $subsite->id,
                    'article_id' => (int) $article->id,
                ]);
                $wasPublished = $record->exists && ! $record->trashed() && $record->status === CitySubsiteArticle::STATUS_PUBLISHED;
                if ($record->trashed()) {
                    $record->restore();
                }

                $record->fill([
                    'task_id' => (int) $policy->task_id,
                    'source_type' => $sourceType,
                    'status' => CitySubsiteArticle::STATUS_PUBLISHED,
                    'custom_title' => $record->title_localized_mode === 'manual' ? $record->custom_title : $customTitle,
                    'title_localized_mode' => $record->title_localized_mode === 'manual' ? 'manual' : $titleMode,
                    'published_at' => $record->published_at ?? $now,
                ])->save();

                if (! $wasPublished) {
                    CitySubsite::query()->whereKey((int) $subsite->id)->update([
                        'article_count' => DB::raw('article_count + 1'),
                        'last_content_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                $ids[] = (int) $record->id;
            }
        });

        return $ids;
    }

    /** @return list<int> */
    private function withdrawArticle(Article $article): array
    {
        $mappings = CitySubsiteArticle::query()->where('article_id', (int) $article->id)->get();
        if ($mappings->isEmpty()) {
            return [];
        }

        $subsiteIds = $mappings->pluck('city_subsite_id')->unique()->all();
        $ids = $mappings->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        CitySubsiteArticle::query()->whereIn('id', $ids)->delete();

        foreach ($subsiteIds as $subsiteId) {
            $count = CitySubsiteArticle::query()
                ->where('city_subsite_id', (int) $subsiteId)
                ->where('status', CitySubsiteArticle::STATUS_PUBLISHED)
                ->whereNull('deleted_at')
                ->count();
            CitySubsite::query()->whereKey((int) $subsiteId)->update(['article_count' => $count]);
        }

        return $ids;
    }
}
