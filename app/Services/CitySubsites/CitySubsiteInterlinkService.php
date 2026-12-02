<?php

namespace App\Services\CitySubsites;

use App\Models\ChinaRegion;
use App\Models\CitySubsite;
use App\Models\CitySubsiteConfig;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

final class CitySubsiteInterlinkService
{
    /**
     * Build deterministic interlink matrix for a city subsite page.
     *
     * @return array{
     *   enabled:bool,
     *   link_back_to_primary:bool,
     *   primary_url:string,
     *   primary_name:string,
     *   directory_url:?string,
     *   parent:?array{name:string,short_name:string,url:string,hostname:string},
     *   children:list<array{name:string,short_name:string,url:string,hostname:string}>,
     *   siblings:list<array{name:string,short_name:string,url:string,hostname:string}>,
     *   hot:list<array{name:string,short_name:string,url:string,hostname:string}>,
     *   items:list<array{name:string,short_name:string,url:string,hostname:string,group:string}>
     * }
     */
    public function forSubsite(CitySubsite $subsite): array
    {
        $config = $subsite->config;
        $rules = $config?->resolvedInterlinkRules() ?? CitySubsiteConfig::defaultInterlinkRules();
        $primaryUrl = rtrim((string) config('geoflow.site_url', config('app.url')), '/');
        $primaryName = (string) config('geoflow.site_name', config('app.name'));
        $directoryUrl = ! empty($rules['primary_city_directory_enabled']) ? $primaryUrl.'/cities' : null;

        $empty = [
            'enabled' => (bool) ($rules['enable_city_matrix'] ?? true),
            'link_back_to_primary' => (bool) ($rules['link_back_to_primary'] ?? true),
            'primary_url' => $primaryUrl,
            'primary_name' => $primaryName,
            'directory_url' => $directoryUrl,
            'parent' => null,
            'children' => [],
            'siblings' => [],
            'hot' => [],
            'items' => [],
        ];

        if (! $config instanceof CitySubsiteConfig || ! $empty['enabled']) {
            return $empty;
        }

        $cacheKey = sprintf(
            'geoflow.city_subsites.interlinks.%d.c%d.s%d',
            (int) $subsite->id,
            (int) $config->settings_version,
            (int) $subsite->version,
        );

        return Cache::remember($cacheKey, 120, function () use ($subsite, $config, $rules, $empty): array {
            $maxLinks = max(0, min(30, (int) ($rules['matrix_max_links'] ?? 12)));
            if ($maxLinks === 0) {
                return $empty;
            }

            $region = $subsite->region;
            $strategy = (string) ($rules['matrix_strategy'] ?? 'mixed');
            $rotation = (string) ($rules['matrix_rotation'] ?? 'deterministic_hash');
            $seed = (string) $subsite->hostname;
            $scheme = $config->scheme === 'http' ? 'http' : 'https';

            $baseQuery = CitySubsite::query()
                ->with('region')
                ->where('config_id', (int) $config->id)
                ->whereKeyNot((int) $subsite->id)
                ->whereIn('status', CitySubsite::PUBLIC_SERVING_STATUSES);

            $parentItem = null;
            $childrenItems = [];
            $siblingItems = [];
            $hotItems = [];

            if ($region instanceof ChinaRegion) {
                // Parent city if current is level 3 district/county
                if ($region->level === ChinaRegion::LEVEL_DISTRICT && $region->city_adcode) {
                    $parent = (clone $baseQuery)->where('region_adcode', $region->city_adcode)->first();
                    if ($parent instanceof CitySubsite) {
                        $parentItem = $this->formatLink($parent, $scheme);
                    }
                }

                // Child counties/districts if current is level 2 city
                if ($region->level === ChinaRegion::LEVEL_CITY) {
                    $children = (clone $baseQuery)
                        ->whereHas('region', fn ($q) => $q->where('city_adcode', $region->adcode)->where('level', ChinaRegion::LEVEL_DISTRICT))
                        ->limit(60)
                        ->get();
                    $childrenItems = $this->pickLinks($children, $seed.':children', $rotation, $scheme, $maxLinks);
                }

                // Same province cities
                $siblings = (clone $baseQuery)
                    ->whereHas('region', fn ($q) => $q->where('province_adcode', $region->province_adcode)->where('level', $region->level))
                    ->limit(80)
                    ->get();
                $siblingItems = $this->pickLinks($siblings, $seed.':siblings', $rotation, $scheme, $maxLinks);
            }

            // National hot/tier-1&2 cities
            $hot = (clone $baseQuery)
                ->whereHas('region', fn ($q) => $q->where('level', ChinaRegion::LEVEL_CITY)->where('tier', '<=', 2))
                ->limit(60)
                ->get();
            $hotItems = $this->pickLinks($hot, $seed.':hot', $rotation, $scheme, $maxLinks);

            $combined = [];
            $seenHostnames = [];
            $append = static function (array $list, string $group) use (&$combined, &$seenHostnames, $maxLinks): void {
                foreach ($list as $item) {
                    if (count($combined) >= $maxLinks) {
                        return;
                    }
                    if (isset($seenHostnames[$item['hostname']])) {
                        continue;
                    }
                    $seenHostnames[$item['hostname']] = true;
                    $combined[] = $item + ['group' => $group];
                }
            };

            if ($parentItem !== null) {
                $append([$parentItem], 'parent');
            }

            match ($strategy) {
                'same_province' => (function () use ($append, $siblingItems, $hotItems): void {
                    $append($siblingItems, 'same_province');
                    $append($hotItems, 'hot');
                })(),
                'parent_and_children' => (function () use ($append, $childrenItems, $siblingItems): void {
                    $append($childrenItems, 'children');
                    $append($siblingItems, 'same_province');
                })(),
                'hot_cities' => (function () use ($append, $hotItems, $siblingItems): void {
                    $append($hotItems, 'hot');
                    $append($siblingItems, 'same_province');
                })(),
                default => (function () use ($append, $childrenItems, $siblingItems, $hotItems): void {
                    $append(array_slice($childrenItems, 0, 6), 'children');
                    $append(array_slice($siblingItems, 0, 8), 'same_province');
                    $append($hotItems, 'hot');
                })(),
            };

            return array_replace($empty, [
                'parent' => $parentItem,
                'children' => $childrenItems,
                'siblings' => $siblingItems,
                'hot' => $hotItems,
                'items' => $combined,
            ]);
        });
    }

    /**
     * Primary site national city directory grouped by province.
     *
     * @return list<array{province_adcode:string,province_name:string,province_short:string,subsites:list<array{name:string,short_name:string,level:int,kind:string,url:string,hostname:string,article_count:int}>}>
     */
    public function primaryDirectoryGroups(): array
    {
        if (! Schema::hasTable('city_subsite_configs') || ! Schema::hasTable('city_subsites')) {
            return [];
        }

        $config = CitySubsiteConfig::query()
            ->where('target_type', CitySubsiteConfig::TARGET_PRIMARY)
            ->where('enabled', true)
            ->first();

        if (! $config instanceof CitySubsiteConfig) {
            return [];
        }

        $rules = $config->resolvedInterlinkRules();
        if (empty($rules['primary_city_directory_enabled'])) {
            return [];
        }

        $scheme = $config->scheme === 'http' ? 'http' : 'https';
        $subsites = CitySubsite::query()
            ->with(['region', 'region.province'])
            ->where('config_id', (int) $config->id)
            ->whereIn('status', CitySubsite::PUBLIC_SERVING_STATUSES)
            ->orderBy('region_adcode')
            ->get();

        $groups = [];
        foreach ($subsites as $subsite) {
            $region = $subsite->region;
            if (! $region instanceof ChinaRegion) {
                continue;
            }
            $provCode = (string) $region->province_adcode;
            if (! isset($groups[$provCode])) {
                $groups[$provCode] = [
                    'province_adcode' => $provCode,
                    'province_name' => (string) ($region->province?->name ?? $region->province_short_name),
                    'province_short' => (string) $region->province_short_name,
                    'subsites' => [],
                ];
            }
            $groups[$provCode]['subsites'][] = [
                'name' => (string) $region->name,
                'short_name' => (string) $region->short_name,
                'level' => (int) $region->level,
                'kind' => $region->kindLabel(),
                'url' => $scheme.'://'.$subsite->hostname,
                'hostname' => (string) $subsite->hostname,
                'article_count' => (int) $subsite->article_count,
            ];
        }

        return array_values($groups);
    }

    /**
     * @param  Collection<int, CitySubsite>  $candidates
     * @return list<array{name:string,short_name:string,url:string,hostname:string}>
     */
    private function pickLinks(Collection $candidates, string $seed, string $rotation, string $scheme, int $limit): array
    {
        if ($candidates->isEmpty() || $limit <= 0) {
            return [];
        }

        $sorted = $rotation === 'fixed_tier'
            ? $candidates->sortBy(static fn (CitySubsite $s): string => sprintf('%02d-%08d', (int) ($s->region?->tier ?? 9), (int) ($s->region?->sort_order ?? 999999)))
            : $candidates->sortBy(static fn (CitySubsite $s): int => crc32($seed.':'.$s->slug));

        return $sorted
            ->take($limit)
            ->map(fn (CitySubsite $s): array => $this->formatLink($s, $scheme))
            ->values()
            ->all();
    }

    /** @return array{name:string,short_name:string,url:string,hostname:string} */
    private function formatLink(CitySubsite $subsite, string $scheme): array
    {
        return [
            'name' => (string) ($subsite->region?->name ?? $subsite->slug),
            'short_name' => (string) ($subsite->region?->short_name ?? $subsite->slug),
            'url' => $scheme.'://'.$subsite->hostname,
            'hostname' => (string) $subsite->hostname,
        ];
    }
}
