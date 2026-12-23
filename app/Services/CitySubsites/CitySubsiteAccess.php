<?php

namespace App\Services\CitySubsites;

use App\Data\Admin\ProjectScope;
use App\Models\Admin;
use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Models\CitySubsiteConfig;
use App\Models\Topic;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectScopedQueryService;
use Illuminate\Database\Eloquent\Builder;

/**
 * 城市分站内容的项目隔离规则。
 *
 * 城市分站本身不绑定项目，访问权由它依附的站点推导：主站分站要求项目绑定主站，
 * 托管站分站要求项目绑定对应渠道；分站文章则始终跟随源文章的项目归属。
 */
final readonly class CitySubsiteAccess
{
    public function __construct(
        private ProjectContextResolver $projects,
        private ProjectScopedQueryService $scopedQuery,
    ) {}

    public function scopeFor(Admin $admin): ProjectScope
    {
        return $this->projects->fullAuthorizedScope($admin);
    }

    /**
     * @param  Builder<CitySubsite>  $query
     * @return Builder<CitySubsite>
     */
    public function limitSubsites(Builder $query, ProjectScope $scope): Builder
    {
        if (! $scope->shouldFilterQueries()) {
            return $query;
        }

        return $query->whereHas('config', static function (Builder $config) use ($scope): void {
            $config->where(static function (Builder $allowed) use ($scope): void {
                $allowed->whereRaw('1 = 0');
                if ($scope->includesPrimarySite) {
                    $allowed->orWhere('target_type', CitySubsiteConfig::TARGET_PRIMARY);
                }
                if ($scope->distributionChannelIds !== []) {
                    $allowed->orWhere(static fn (Builder $hosted): Builder => $hosted
                        ->where('target_type', CitySubsiteConfig::TARGET_HOSTED_ROOT)
                        ->whereIn('target_channel_id', $scope->distributionChannelIds));
                }
            });
        });
    }

    /**
     * @param  Builder<CitySubsiteArticle>  $query
     * @return Builder<CitySubsiteArticle>
     */
    public function limitSubsiteArticles(Builder $query, ProjectScope $scope): Builder
    {
        if (! $scope->shouldFilterQueries()) {
            return $query;
        }

        return $query->whereHas('article', function (Builder $article) use ($scope): void {
            // 源文章进入回收站后，分站记录仍归原项目管理。
            $article->withTrashed();
            $this->scopedQuery->applyArticlesScope($article, $scope);
        });
    }

    /**
     * @param  Builder<Topic>  $query
     * @return Builder<Topic>
     */
    public function limitCityTopics(Builder $query, ProjectScope $scope): Builder
    {
        if (! $scope->shouldFilterQueries()) {
            return $query;
        }

        $siteKeys = $this->limitSubsites(CitySubsite::query(), $scope)
            ->pluck('id')
            ->map(static fn (mixed $id): string => 'city:'.$id)
            ->all();

        return $query->whereIn('site_key', $siteKeys);
    }

    public function assertSubsite(Admin $admin, int $subsiteId): void
    {
        $scope = $this->scopeFor($admin);
        abort_if(
            $scope->shouldFilterQueries()
                && ! $this->limitSubsites(CitySubsite::query()->whereKey($subsiteId), $scope)->exists(),
            403,
        );
    }

    /** @param list<int> $itemIds */
    public function assertSubsiteArticles(Admin $admin, array $itemIds): void
    {
        $scope = $this->scopeFor($admin);
        if (! $scope->shouldFilterQueries()) {
            return;
        }

        $ids = array_values(array_unique($itemIds));
        abort_if(
            $this->limitSubsiteArticles(CitySubsiteArticle::query()->whereKey($ids), $scope)->count() !== count($ids),
            403,
        );
    }

    public function assertTopicSource(Admin $admin, Topic $topic): void
    {
        abort_if(
            $this->scopeFor($admin)->shouldFilterQueries()
                && ! $this->projects->canAccessSiteKey($admin, (string) $topic->site_key),
            403,
        );
    }
}
