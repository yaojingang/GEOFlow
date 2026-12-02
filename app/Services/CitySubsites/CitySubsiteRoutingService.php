<?php

namespace App\Services\CitySubsites;

use App\Models\Article;
use App\Models\ChinaRegion;
use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Models\CitySubsiteConfig;
use App\Models\TaskCitySubsitePolicy;
use App\Models\TaskCitySubsiteTarget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class CitySubsiteRoutingService
{
    /**
     * Resolve all currently eligible city subsites for a task policy.
     * Dynamically expands province/city adcodes so newly launched subsites are included automatically.
     *
     * @return Collection<int, CitySubsite>
     */
    public function eligibleSubsites(TaskCitySubsitePolicy $policy): Collection
    {
        $configId = $policy->config_id ?: CitySubsiteConfig::query()
            ->where('target_type', CitySubsiteConfig::TARGET_PRIMARY)
            ->value('id');
        if (! $configId) {
            return collect();
        }

        $query = CitySubsite::query()
            ->with('region')
            ->where('config_id', (int) $configId)
            ->whereIn('status', CitySubsite::ACTIVE_DELIVERY_STATUSES);

        $scopeMode = (string) $policy->scope_mode;

        if ($scopeMode === TaskCitySubsitePolicy::SCOPE_BY_LEVEL) {
            $levels = array_values(array_filter(
                array_map('intval', (array) ($policy->allowed_levels ?? [ChinaRegion::LEVEL_CITY])),
                static fn (int $lvl): bool => in_array($lvl, [ChinaRegion::LEVEL_CITY, ChinaRegion::LEVEL_DISTRICT], true)
            ));
            if ($levels !== []) {
                $query->whereHas('region', fn ($rq) => $rq->whereIn('level', $levels));
            }
        } elseif ($scopeMode === TaskCitySubsitePolicy::SCOPE_SELECTED_REGIONS) {
            $targets = $policy->relationLoaded('targets')
                ? $policy->targets
                : $policy->targets()->get();
            $regionCodes = $targets
                ->where('target_type', TaskCitySubsiteTarget::TYPE_REGION)
                ->pluck('region_adcode')
                ->filter()
                ->unique()
                ->values()
                ->all();
            $subsiteIds = $targets
                ->where('target_type', TaskCitySubsiteTarget::TYPE_SUBSITE)
                ->pluck('city_subsite_id')
                ->filter()
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            if ($regionCodes === [] && $subsiteIds === []) {
                return collect();
            }

            $regions = $regionCodes !== []
                ? ChinaRegion::query()->whereIn('adcode', $regionCodes)->get()
                : collect();
            $provCodes = $regions->where('level', ChinaRegion::LEVEL_PROVINCE)->pluck('adcode')->all();
            $cityCodes = $regions->where('level', ChinaRegion::LEVEL_CITY)->pluck('adcode')->all();
            $directCodes = $regions->whereIn('level', [ChinaRegion::LEVEL_CITY, ChinaRegion::LEVEL_DISTRICT])->pluck('adcode')->all();

            if ($subsiteIds === [] && $directCodes === [] && $provCodes === [] && $cityCodes === []) {
                return collect();
            }

            $query->where(function ($scope) use ($subsiteIds, $provCodes, $cityCodes, $directCodes): void {
                if ($subsiteIds !== []) {
                    $scope->orWhereIn('city_subsites.id', $subsiteIds);
                }
                if ($directCodes !== []) {
                    $scope->orWhereIn('city_subsites.region_adcode', $directCodes);
                }
                if ($provCodes !== []) {
                    $scope->orWhereHas('region', fn ($rq) => $rq->whereIn('province_adcode', $provCodes));
                }
                if ($cityCodes !== []) {
                    $scope->orWhereHas('region', fn ($rq) => $rq->whereIn('city_adcode', $cityCodes));
                }
            });
        } elseif ($scopeMode === TaskCitySubsitePolicy::SCOPE_SELECTED_SUBSITES) {
            $subsiteIds = $policy->targets()
                ->where('target_type', TaskCitySubsiteTarget::TYPE_SUBSITE)
                ->pluck('city_subsite_id')
                ->map(static fn ($id): int => (int) $id)
                ->filter(static fn (int $id): bool => $id > 0)
                ->unique()
                ->values()
                ->all();
            if ($subsiteIds === []) {
                return collect();
            }
            $query->whereIn('city_subsites.id', $subsiteIds);
        }

        $candidates = $query->orderBy('region_adcode')->orderBy('id')->get();

        // Filter by daily limit per subsite if configured
        $dailyLimit = (int) ($policy->daily_limit_per_subsite ?? 0);
        if ($dailyLimit > 0 && $candidates->isNotEmpty()) {
            $todayCounts = CitySubsiteArticle::query()
                ->whereIn('city_subsite_id', $candidates->pluck('id')->all())
                ->where('created_at', '>=', now()->startOfDay())
                ->selectRaw('city_subsite_id, COUNT(*) as aggregate')
                ->groupBy('city_subsite_id')
                ->pluck('aggregate', 'city_subsite_id');

            $candidates = $candidates
                ->filter(static fn (CitySubsite $s): bool => (int) ($todayCounts[$s->id] ?? 0) < $dailyLimit)
                ->values();
        }

        return $candidates;
    }

    /**
     * Select target city subsites for one article according to policy routing strategy.
     *
     * @return Collection<int, CitySubsite>
     */
    public function selectTargets(TaskCitySubsitePolicy $policy, Article $article): Collection
    {
        $candidates = $this->eligibleSubsites($policy);
        if ($candidates->isEmpty()) {
            return collect();
        }

        // Exclude subsites that already hold this article
        $alreadyAssignedIds = CitySubsiteArticle::query()
            ->where('article_id', (int) $article->id)
            ->pluck('city_subsite_id')
            ->map(static fn ($id): int => (int) $id)
            ->flip()
            ->all();

        $fresh = $candidates
            ->reject(static fn (CitySubsite $s): bool => isset($alreadyAssignedIds[(int) $s->id]))
            ->values();

        if ($fresh->isEmpty()) {
            return collect();
        }

        $strategy = (string) ($policy->routing_strategy ?: TaskCitySubsitePolicy::ROUTING_RANDOM_BALANCED);
        $count = max(1, min(50, (int) ($policy->targets_per_article ?: 1)));

        if ($strategy === TaskCitySubsitePolicy::ROUTING_BROADCAST_SELECTED) {
            $hardLimit = max(1, (int) config('geoflow.city_subsites.broadcast_hard_limit', 500));

            return $fresh->take($hardLimit)->values();
        }

        if ($strategy === TaskCitySubsitePolicy::ROUTING_CITY_MATCHED) {
            $matched = $this->matchByArticleText($fresh, $article);
            if ($matched->isNotEmpty()) {
                return $matched->take($count)->values();
            }
            // Fall back to random_balanced when no explicit city name matched
            $strategy = TaskCitySubsitePolicy::ROUTING_RANDOM_BALANCED;
        }

        if ($strategy === TaskCitySubsitePolicy::ROUTING_ROUND_ROBIN) {
            return $this->pickRoundRobin($policy, $fresh, $count);
        }

        if ($strategy === TaskCitySubsitePolicy::ROUTING_RANDOM) {
            return $fresh->shuffle()->take($count)->values();
        }

        // Default: random_balanced — pick from subsites with the fewest published articles
        $sorted = $fresh->sortBy(static fn (CitySubsite $s): int => (int) $s->article_count)->values();
        $picked = collect();
        $remaining = $sorted;

        while ($picked->count() < $count && $remaining->isNotEmpty()) {
            $minCount = (int) $remaining->first()->article_count;
            $bucket = $remaining->filter(static fn (CitySubsite $s): bool => (int) $s->article_count === $minCount)->values();
            $chosen = $bucket->random();
            $picked->push($chosen);
            $remaining = $remaining->reject(static fn (CitySubsite $s): bool => (int) $s->id === (int) $chosen->id)->values();
        }

        return $picked;
    }

    /**
     * @param  Collection<int, CitySubsite>  $candidates
     * @return Collection<int, CitySubsite>
     */
    private function pickRoundRobin(TaskCitySubsitePolicy $policy, Collection $candidates, int $count): Collection
    {
        $total = $candidates->count();
        $take = min($count, $total);

        return DB::transaction(function () use ($policy, $candidates, $total, $take): Collection {
            $locked = TaskCitySubsitePolicy::query()
                ->whereKey($policy->id)
                ->lockForUpdate()
                ->first(['id', 'city_cursor']);

            $cursor = max(0, (int) ($locked?->city_cursor ?? 0));
            $selected = collect();
            for ($i = 0; $i < $take; $i++) {
                $selected->push($candidates->get(($cursor + $i) % $total));
            }

            if ($locked instanceof TaskCitySubsitePolicy) {
                $locked->forceFill(['city_cursor' => $cursor + $take])->save();
            }

            return $selected->filter()->values();
        });
    }

    /**
     * Match city names (preferring more specific level-3 names before level-2) inside title/keywords.
     *
     * @param  Collection<int, CitySubsite>  $candidates
     * @return Collection<int, CitySubsite>
     */
    private function matchByArticleText(Collection $candidates, Article $article): Collection
    {
        $haystack = mb_strtolower(trim((string) $article->title.' '.(string) $article->keywords), 'UTF-8');
        if ($haystack === '') {
            return collect();
        }

        // Check longer/more specific names first (e.g. "昆山" before "苏州")
        $ordered = $candidates->sortByDesc(static fn (CitySubsite $s): int => mb_strlen((string) ($s->region?->short_name ?? ''), 'UTF-8') + ((int) ($s->region?->level ?? 2) * 10));

        return $ordered->filter(static function (CitySubsite $subsite) use ($haystack): bool {
            $name = mb_strtolower((string) ($subsite->region?->name ?? ''), 'UTF-8');
            $short = mb_strtolower((string) ($subsite->region?->short_name ?? ''), 'UTF-8');
            if ($name !== '' && str_contains($haystack, $name)) {
                return true;
            }

            return mb_strlen($short, 'UTF-8') >= 2 && str_contains($haystack, $short);
        })->values();
    }
}
