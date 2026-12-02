<?php

namespace App\Services\CitySubsites;

use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Models\CitySubsiteConfig;
use App\Models\Topic;
use App\Services\Site\CitySubsiteResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CitySubsiteRolloutService
{
    public function __construct(private readonly CitySubsiteResolver $resolver) {}

    /**
     * Launch due planned subsites for active daily_batch (or immediate) configs.
     *
     * @return array{configs_processed:int,launched:int,subsite_ids:list<int>}
     */
    public function runScheduled(
        ?int $configId = null,
        ?int $manualLimit = null,
        ?int $adminId = null,
        string $trigger = 'scheduled',
    ): array {
        if (! Schema::hasTable('city_subsite_configs') || ! Schema::hasTable('city_subsites')) {
            return ['configs_processed' => 0, 'launched' => 0, 'subsite_ids' => []];
        }

        $configs = CitySubsiteConfig::query()
            ->where('enabled', true)
            ->when($configId !== null, fn ($q) => $q->whereKey($configId))
            ->when($trigger === 'scheduled', fn ($q) => $q
                ->where('rollout_paused', false)
                ->whereIn('rollout_mode', [CitySubsiteConfig::ROLLOUT_DAILY_BATCH, CitySubsiteConfig::ROLLOUT_IMMEDIATE]))
            ->orderBy('id')
            ->get();

        $totalLaunched = 0;
        $allLaunchedIds = [];

        foreach ($configs as $config) {
            if ($trigger === 'scheduled' && ! $this->withinTimeWindow($config->rollout_time_window)) {
                continue;
            }

            $batch = $this->launchForConfig($config, $manualLimit, $adminId, $trigger);
            $totalLaunched += $batch['launched'];
            $allLaunchedIds = array_merge($allLaunchedIds, $batch['subsite_ids']);
        }

        if ($totalLaunched > 0) {
            $this->resolver->invalidate();
        }

        return [
            'configs_processed' => $configs->count(),
            'launched' => $totalLaunched,
            'subsite_ids' => $allLaunchedIds,
        ];
    }

    /** @return array{launched:int,subsite_ids:list<int>} */
    private function launchForConfig(
        CitySubsiteConfig $config,
        ?int $manualLimit,
        ?int $adminId,
        string $trigger,
    ): array {
        return DB::transaction(function () use ($config, $manualLimit, $adminId, $trigger): array {
            $lockedConfig = CitySubsiteConfig::query()->whereKey($config->id)->lockForUpdate()->first();
            if (! $lockedConfig instanceof CitySubsiteConfig || ! $lockedConfig->enabled) {
                return ['launched' => 0, 'subsite_ids' => []];
            }

            $quota = $manualLimit;
            if ($quota === null) {
                if ($lockedConfig->rollout_mode === CitySubsiteConfig::ROLLOUT_IMMEDIATE) {
                    $quota = 5000;
                } else {
                    $todayStart = now()->startOfDay();
                    $todayLaunched = CitySubsite::query()
                        ->where('config_id', $lockedConfig->id)
                        ->whereIn('status', [CitySubsite::STATUS_ONLINE, CitySubsite::STATUS_WARMING])
                        ->where('launched_at', '>=', $todayStart)
                        ->count();
                    $quota = max(0, (int) $lockedConfig->daily_rollout_limit - $todayLaunched);
                }
            }

            if ($quota <= 0) {
                return ['launched' => 0, 'subsite_ids' => []];
            }

            $candidateQuery = CitySubsite::query()
                ->select('city_subsites.*')
                ->join('china_regions', 'china_regions.adcode', '=', 'city_subsites.region_adcode')
                ->where('city_subsites.config_id', $lockedConfig->id)
                ->where('city_subsites.status', CitySubsite::STATUS_PLANNED);

            match ($lockedConfig->rollout_order) {
                'pinyin_asc' => $candidateQuery->orderBy('china_regions.pinyin')->orderBy('city_subsites.id'),
                'adcode_asc' => $candidateQuery->orderBy('city_subsites.region_adcode')->orderBy('city_subsites.id'),
                'random' => $candidateQuery->inRandomOrder(),
                default => $candidateQuery
                    ->orderBy('china_regions.level')
                    ->orderBy('china_regions.tier')
                    ->orderBy('china_regions.sort_order')
                    ->orderBy('city_subsites.id'),
            };

            // Parent config row is locked with lockForUpdate(); avoid FOR UPDATE with joined tables for PostgreSQL compatibility.
            $candidates = $candidateQuery->limit($quota)->get();
            if ($candidates->isEmpty()) {
                return ['launched' => 0, 'subsite_ids' => []];
            }

            $now = now();
            $targetStatus = $lockedConfig->indexing_gate_enabled
                ? CitySubsite::STATUS_WARMING
                : CitySubsite::STATUS_ONLINE;
            $targetIndexing = $targetStatus === CitySubsite::STATUS_ONLINE
                ? CitySubsite::INDEXING_INDEX
                : CitySubsite::INDEXING_NOINDEX;

            $launchedIds = $candidates->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            CitySubsite::query()
                ->whereIn('id', $launchedIds)
                ->update([
                    'status' => $targetStatus,
                    'indexing_status' => $targetIndexing,
                    'launched_at' => $now,
                    'scheduled_launch_date' => $now->toDateString(),
                    'version' => DB::raw('version + 1'),
                    'updated_at' => $now,
                ]);

            $lockedConfig->rolloutLogs()->create([
                'trigger' => $trigger,
                'admin_id' => $adminId,
                'requested_count' => $quota,
                'launched_count' => count($launchedIds),
                'launched_subsite_ids' => array_slice($launchedIds, 0, 200),
                'status' => 'completed',
                'message' => sprintf('已上线 %d 个城市分站（目标状态：%s）。', count($launchedIds), $targetStatus),
            ]);

            return ['launched' => count($launchedIds), 'subsite_ids' => $launchedIds];
        }, 3);
    }

    public function recalculateScheduleDates(CitySubsiteConfig $config): void
    {
        $planned = CitySubsite::query()
            ->select('city_subsites.id', 'city_subsites.region_adcode')
            ->leftJoin('china_regions', 'china_regions.adcode', '=', 'city_subsites.region_adcode')
            ->where('city_subsites.config_id', $config->id)
            ->where('city_subsites.status', CitySubsite::STATUS_PLANNED);

        match ($config->rollout_order) {
            'pinyin_asc' => $planned->orderBy('china_regions.pinyin')->orderBy('city_subsites.id'),
            'adcode_asc' => $planned->orderBy('city_subsites.region_adcode')->orderBy('city_subsites.id'),
            default => $planned
                ->orderBy('china_regions.level')
                ->orderBy('china_regions.tier')
                ->orderBy('china_regions.sort_order')
                ->orderBy('city_subsites.id'),
        };

        $ids = $planned->pluck('city_subsites.id')->all();
        if ($ids === []) {
            return;
        }

        if ($config->rollout_mode === CitySubsiteConfig::ROLLOUT_MANUAL) {
            CitySubsite::query()->whereIn('id', $ids)->update(['scheduled_launch_date' => null]);

            return;
        }

        $daily = $config->rollout_mode === CitySubsiteConfig::ROLLOUT_IMMEDIATE
            ? max(1, count($ids))
            : max(1, (int) $config->daily_rollout_limit);

        $baseDate = CarbonImmutable::today();
        foreach (array_chunk($ids, $daily) as $dayOffset => $chunkIds) {
            CitySubsite::query()
                ->whereIn('id', $chunkIds)
                ->update(['scheduled_launch_date' => $baseDate->addDays($dayOffset)->toDateString()]);
        }
    }

    /**
     * Promote warming subsites that reached article threshold and reconcile counts.
     *
     * @return array{promoted:int,reconciled:int}
     */
    public function reconcile(int $limit = 500): array
    {
        if (! Schema::hasTable('city_subsites') || ! Schema::hasTable('city_subsite_articles')) {
            return ['promoted' => 0, 'reconciled' => 0];
        }

        $promoted = 0;
        $reconciled = 0;

        $subsites = CitySubsite::query()
            ->with('config')
            ->whereIn('status', [CitySubsite::STATUS_WARMING, CitySubsite::STATUS_ONLINE, CitySubsite::STATUS_PAUSED])
            ->orderByRaw("CASE WHEN status = 'warming' THEN 0 ELSE 1 END")
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit(max(1, min(5000, $limit)))
            ->get();

        if ($subsites->isEmpty()) {
            return ['promoted' => 0, 'reconciled' => 0];
        }

        $ids = $subsites->pluck('id')->all();
        $articleCounts = CitySubsiteArticle::query()
            ->whereIn('city_subsite_id', $ids)
            ->where('status', CitySubsiteArticle::STATUS_PUBLISHED)
            ->whereNull('deleted_at')
            ->selectRaw('city_subsite_id, COUNT(*) as aggregate')
            ->groupBy('city_subsite_id')
            ->pluck('aggregate', 'city_subsite_id');

        $siteKeys = array_map(static fn (int $id): string => 'city:'.$id, $ids);
        $topicCounts = Schema::hasTable('topics')
            ? Topic::query()
                ->whereIn('site_key', $siteKeys)
                ->whereNotNull('public_revision_id')
                ->selectRaw('site_key, COUNT(*) as aggregate')
                ->groupBy('site_key')
                ->pluck('aggregate', 'site_key')
            : collect();

        foreach ($subsites as $subsite) {
            $actualArticles = (int) ($articleCounts[$subsite->id] ?? 0);
            $actualTopics = (int) ($topicCounts['city:'.$subsite->id] ?? 0);
            $dirty = false;

            if ((int) $subsite->article_count !== $actualArticles || (int) $subsite->topic_count !== $actualTopics) {
                $subsite->article_count = $actualArticles;
                $subsite->topic_count = $actualTopics;
                $dirty = true;
                $reconciled++;
            }

            $minArticles = max(1, (int) ($subsite->config?->min_articles_before_index ?? 3));
            if ($subsite->status === CitySubsite::STATUS_WARMING && $actualArticles >= $minArticles) {
                $subsite->status = CitySubsite::STATUS_ONLINE;
                $subsite->indexing_status = CitySubsite::INDEXING_INDEX;
                $subsite->version = (int) $subsite->version + 1;
                $dirty = true;
                $promoted++;
            }

            if ($dirty) {
                $subsite->save();
            }
        }

        if ($promoted > 0) {
            $this->resolver->invalidate();
        }

        return ['promoted' => $promoted, 'reconciled' => $reconciled];
    }

    private function withinTimeWindow(?string $window): bool
    {
        if (! is_string($window) || ! preg_match('/^(\d{2}:\d{2})-(\d{2}:\d{2})$/', trim($window), $m)) {
            return true;
        }

        $nowHm = now()->format('H:i');
        [$start, $end] = [$m[1], $m[2]];

        if ($start <= $end) {
            return $nowHm >= $start && $nowHm <= $end;
        }

        return $nowHm >= $start || $nowHm <= $end;
    }
}
