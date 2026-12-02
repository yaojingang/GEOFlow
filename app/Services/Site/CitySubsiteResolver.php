<?php

namespace App\Services\Site;

use App\Models\CitySubsite;
use App\Support\Site\CitySubsiteHostPolicy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

final class CitySubsiteResolver
{
    private const NOT_FOUND = 0;

    private const VERSION_CACHE_KEY = 'geoflow.city_subsites.resolver_version';

    public function findByHostname(string $hostname): ?CitySubsite
    {
        $hostname = strtolower(rtrim(trim($hostname), '.'));
        if ($hostname === '' || ! Schema::hasTable('city_subsites')) {
            return null;
        }

        if (! $this->matchesActiveWildcardDomain($hostname)) {
            return null;
        }

        $version = (int) Cache::get(self::VERSION_CACHE_KEY, 1);
        $cacheKey = 'geoflow.city_subsites.resolve.'.$version.'.'.hash('sha256', $hostname);
        $positiveTtl = max(1, (int) config('geoflow.city_subsites.resolver_positive_ttl', 300));
        $negativeTtl = max(1, (int) config('geoflow.city_subsites.resolver_negative_ttl', 30));

        $cachedId = Cache::get($cacheKey);
        if ($cachedId === self::NOT_FOUND) {
            return null;
        }

        if (is_int($cachedId) && $cachedId > 0) {
            $subsite = CitySubsite::query()->with(['config', 'region'])->find($cachedId);
            if ($subsite instanceof CitySubsite && $subsite->config?->enabled === true) {
                return $subsite;
            }

            Cache::forget($cacheKey);
        }

        $subsite = CitySubsite::query()
            ->with(['config', 'region'])
            ->where('hostname', $hostname)
            ->first();

        if (! $subsite instanceof CitySubsite || $subsite->config?->enabled !== true) {
            Cache::put($cacheKey, self::NOT_FOUND, $negativeTtl);

            return null;
        }

        Cache::put($cacheKey, (int) $subsite->id, $positiveTtl);

        return $subsite;
    }

    public function matchesActiveWildcardDomain(string $hostname): bool
    {
        foreach (CitySubsiteHostPolicy::activeRootDomains() as $rootDomain) {
            $suffix = '.'.$rootDomain;
            if (! str_ends_with($hostname, $suffix)) {
                continue;
            }

            $label = substr($hostname, 0, -strlen($suffix));
            if ($label !== ''
                && ! str_contains($label, '.')
                && CitySubsiteHostPolicy::isValidSlug($label)) {
                return true;
            }
        }

        return false;
    }

    public function invalidate(?string $hostname = null): void
    {
        CitySubsiteHostPolicy::forgetCache();

        if ($hostname !== null && trim($hostname) !== '') {
            $version = (int) Cache::get(self::VERSION_CACHE_KEY, 1);
            $normalized = strtolower(rtrim(trim($hostname), '.'));
            Cache::forget('geoflow.city_subsites.resolve.'.$version.'.'.hash('sha256', $normalized));

            return;
        }

        $current = (int) Cache::get(self::VERSION_CACHE_KEY, 1);
        Cache::forever(self::VERSION_CACHE_KEY, $current + 1);
    }
}
