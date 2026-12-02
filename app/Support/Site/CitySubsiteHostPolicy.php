<?php

namespace App\Support\Site;

use App\Models\CitySubsiteConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class CitySubsiteHostPolicy
{
    public const ROOT_DOMAINS_CACHE_KEY = 'geoflow.city_subsites.active_root_domains';

    /** @var list<string> */
    public const SYSTEM_RESERVED_SUBDOMAINS = [
        'www', 'admin', 'api', 'horizon', 'reverb', 'mail', 'smtp', 'ftp',
        'cdn', 'static', 'assets', 'status', 'up', 'localhost', 'm', 'wap',
        'app', 'geo_admin', 'geoadmin', 'ns1', 'ns2', 'mx', 'sso', 'auth',
        'login', 'pay', 'cities', 'topics', 'article', 'category', 'archive',
        'about', 'forms', 'sitemaps', 'robots', 'llms',
    ];

    /**
     * Regex host patterns trusted by Laravel's TrustHosts middleware.
     * Safe to call even before migrations have run.
     *
     * @return list<string>
     */
    public static function trustedHostPatterns(): array
    {
        $patterns = [];
        foreach (self::activeRootDomains() as $rootDomain) {
            $patterns[] = '^[^.]+\\.'.preg_quote($rootDomain, '/').'$';
        }

        return $patterns;
    }

    /** @return list<string> */
    public static function activeRootDomains(): array
    {
        $domains = [];

        foreach ((array) config('geoflow.city_subsites.root_domains', []) as $domain) {
            $normalized = self::normalizeRootDomain((string) $domain);
            if ($normalized !== '') {
                $domains[$normalized] = true;
            }
        }

        try {
            $fromDb = Cache::remember(self::ROOT_DOMAINS_CACHE_KEY, 60, static function (): array {
                if (! Schema::hasTable('city_subsite_configs')) {
                    return [];
                }

                return CitySubsiteConfig::query()
                    ->where('enabled', true)
                    ->pluck('root_domain')
                    ->map(static fn (mixed $v): string => self::normalizeRootDomain((string) $v))
                    ->filter(static fn (string $v): bool => $v !== '')
                    ->values()
                    ->all();
            });

            foreach ($fromDb as $domain) {
                $domains[$domain] = true;
            }
        } catch (Throwable) {
            // Early boot / pre-migration / disconnected DB fallback.
        }

        return array_keys($domains);
    }

    public static function forgetCache(): void
    {
        try {
            Cache::forget(self::ROOT_DOMAINS_CACHE_KEY);
        } catch (Throwable) {
            // Ignore cache backend errors during bootstrap/tests.
        }
    }

    public static function normalizeRootDomain(string $raw): string
    {
        $value = strtolower(trim($raw));
        $value = preg_replace('#^https?://#i', '', $value) ?? $value;
        $value = explode('/', $value, 2)[0];
        $value = explode(':', $value, 2)[0];
        $value = ltrim($value, '*.');
        $value = rtrim($value, '.');

        if ($value === '' || ! str_contains($value, '.') || str_contains($value, '..')) {
            return '';
        }

        return preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+)+$/', $value) === 1 ? $value : '';
    }

    public static function inferPrimaryRootDomain(): string
    {
        $siteUrl = (string) config('geoflow.site_url', config('app.url', ''));
        $host = strtolower(trim((string) parse_url($siteUrl, PHP_URL_HOST)));
        if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) {
            return '';
        }

        if (str_starts_with($host, 'www.')) {
            $candidate = substr($host, 4);
            if (substr_count($candidate, '.') >= 1) {
                return self::normalizeRootDomain($candidate);
            }
        }

        return self::normalizeRootDomain($host);
    }

    public static function isValidSlug(string $slug): bool
    {
        return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $slug) === 1;
    }

    /** @param list<string> $extraReserved */
    public static function isReservedSlug(string $slug, array $extraReserved = []): bool
    {
        $slug = strtolower(trim($slug));
        if ($slug === '') {
            return true;
        }

        $reserved = array_merge(
            self::SYSTEM_RESERVED_SUBDOMAINS,
            (array) config('geoflow.hosted_sites.reserved_labels', []),
            array_map('strtolower', $extraReserved),
        );

        return in_array($slug, $reserved, true);
    }
}
