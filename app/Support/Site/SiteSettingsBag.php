<?php

namespace App\Support\Site;

use App\Models\CitySubsite;
use App\Models\CitySubsiteConfig;
use App\Models\SiteSetting;
use App\Services\CitySubsites\CityTemplateVariableRenderer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * 前台读取 {@see SiteSetting} 键值（与后台站点设置对齐），带短 TTL 缓存减轻重复查询。
 */
final class SiteSettingsBag
{
    private const CACHE_KEY = 'geoflow.site_settings.public_map';

    private const CACHE_TTL_SECONDS = 60;

    private static int $localRevision = 0;

    /**
     * @return array<string, string>
     */
    public static function all(): array
    {
        if (app()->bound(CurrentSite::class)) {
            $currentSite = app(CurrentSite::class);
            if ($currentSite->isResolved() && $currentSite->isHosted()) {
                return self::hosted($currentSite);
            }
            if ($currentSite->isResolved() && $currentSite->isCitySubsite()) {
                return self::citySubsite($currentSite);
            }
        }

        return self::primaryAll();
    }

    /** @return array<string, string> */
    public static function primaryAll(): array
    {
        if (! Schema::hasTable('site_settings')) {
            return [];
        }

        $cached = Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, static function (): array {
            /** @var array<string, string> $map */
            $map = SiteSetting::query()
                ->pluck('setting_value', 'setting_key')
                ->all();

            return $map;
        });

        return array_replace($cached, app(ThemeRevisionContext::class)->snapshot()['settings'] ?? []);
    }

    /** @return array<string,string> */
    private static function hosted(CurrentSite $currentSite): array
    {
        $profile = $currentSite->profile();
        if ($profile === null) {
            return [];
        }

        $cacheKey = sprintf(
            'geoflow.hosted_sites.settings.%d.v%d',
            (int) $profile->id,
            (int) $profile->settings_version,
        );

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, static function () use ($profile): array {
            $channel = $profile->channel;
            if ($channel === null) {
                return [];
            }

            $stored = is_array($channel->site_settings) ? $channel->site_settings : [];
            $siteName = trim((string) ($stored['site_name'] ?? $channel->name));
            $settings = [
                'site_name' => $siteName !== '' ? $siteName : (string) $channel->name,
                'site_subtitle' => '',
                'site_description' => '',
                'site_keywords' => '',
                'copyright_info' => '',
                'site_logo' => '',
                'site_favicon' => '',
                'filing_info' => '',
                'filing_url' => '',
                'about_title' => '',
                'about_content' => '',
                'contact_email' => '',
                'featured_limit' => '5',
                'per_page' => (string) config('geoflow.items_per_page', 12),
                'lead_form_slugs' => '[]',
                'homepage_style' => '{}',
                'homepage_modules' => '[]',
                'home_carousel_slides' => '[]',
                'article_detail_text_ads' => '[]',
                'article_detail_ads' => '[]',
                'article_permalink_policy' => (string) json_encode(ArticlePermalinkPolicy::defaults()->toArray(), JSON_UNESCAPED_SLASHES),
            ];

            foreach ([
                'site_name', 'site_subtitle', 'site_description', 'site_keywords', 'copyright_info',
                'site_logo', 'site_favicon', 'filing_info', 'filing_url', 'about_title', 'about_content', 'contact_email',
                'featured_limit', 'per_page', 'lead_form_slugs', 'homepage_style', 'homepage_modules',
                'home_carousel_slides', 'article_detail_text_ads', 'article_detail_ads',
                'article_permalink_policy',
                'article_recommendations',
                'topics',
            ] as $key) {
                if (array_key_exists($key, $stored)) {
                    $settings[$key] = self::stringValue($stored[$key]);
                }
            }

            $settings['active_theme'] = trim((string) ($stored['theme_id'] ?? $channel->template_key ?? ''));
            $settings['analytics_code'] = '';
            $settings['custom_html'] = '';
            $settings['custom_header_html'] = '';
            $settings['custom_footer_html'] = '';

            return array_map(static fn (mixed $value): string => self::stringValue($value), $settings);
        });
    }

    /** @return array<string,string> */
    private static function citySubsite(CurrentSite $currentSite): array
    {
        $subsite = $currentSite->citySubsite();
        if (! $subsite instanceof CitySubsite) {
            return self::primaryAll();
        }

        $subsite->loadMissing(['config', 'region']);
        $config = $subsite->config;
        if (! $config instanceof CitySubsiteConfig) {
            return self::primaryAll();
        }

        $cacheKey = sprintf(
            'geoflow.city_subsites.settings.%d.c%d.s%d.p%d',
            (int) $subsite->id,
            (int) $config->settings_version,
            (int) $subsite->version,
            self::$localRevision,
        );

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, static function () use ($subsite, $config): array {
            $primary = self::primaryAll();
            $renderer = app(CityTemplateVariableRenderer::class);
            $primarySiteName = trim((string) ($primary['site_name'] ?? config('geoflow.site_name', config('app.name'))));
            $primarySubtitle = trim((string) ($primary['site_subtitle'] ?? ''));
            $primaryKeywords = trim((string) ($primary['site_keywords'] ?? config('geoflow.site_keywords', '')));

            $vars = $renderer->variables($subsite, [
                'site_name' => $primarySiteName,
                'site_subtitle' => $primarySubtitle,
                'site_keywords' => $primaryKeywords,
            ]);

            $seo = $config->resolvedSeoRules();
            $urlRules = $config->resolvedUrlRules();
            $introTemplate = $config->resolvedCityIntroTemplate();
            $custom = is_array($subsite->custom_settings) ? $subsite->custom_settings : [];

            $resolvedSiteName = filled($subsite->custom_site_name)
                ? trim((string) $subsite->custom_site_name)
                : $renderer->render((string) ($seo['site_name_template'] ?? '{city_short}{site_name}'), $vars);
            $resolvedSubtitle = $renderer->render((string) ($seo['site_subtitle_template'] ?? '{province_city}本地专栏与服务资讯'), $vars);
            $resolvedDescription = filled($subsite->custom_seo_description)
                ? trim((string) $subsite->custom_seo_description)
                : $renderer->render((string) ($seo['home_description_template'] ?? ''), $vars);
            $resolvedKeywords = filled($subsite->custom_seo_keywords)
                ? trim((string) $subsite->custom_seo_keywords)
                : trim($renderer->render((string) ($seo['home_keywords_template'] ?? ''), $vars), ',， ');

            $aboutTitle = filled($subsite->intro_title)
                ? trim((string) $subsite->intro_title)
                : $renderer->render((string) ($introTemplate['title_template'] ?? '关于{city_short}{site_name}'), $vars);
            $aboutSummary = filled($subsite->intro_summary)
                ? trim((string) $subsite->intro_summary)
                : $renderer->render((string) ($introTemplate['summary_template'] ?? ''), $vars);
            $aboutContent = filled($subsite->intro_content)
                ? (string) $subsite->intro_content
                : $renderer->render((string) ($introTemplate['body_template'] ?? ''), $vars);

            $activeTheme = filled($subsite->custom_theme_key)
                ? trim((string) $subsite->custom_theme_key)
                : ($config->theme_mode === CitySubsiteConfig::THEME_CUSTOM && filled($config->template_key)
                    ? trim((string) $config->template_key)
                    : trim((string) ($primary['active_theme'] ?? config('geoflow.default_theme', ''))));

            $permalinkPolicy = ($urlRules['permalink_mode'] ?? 'inherit_primary') === 'custom'
                ? self::stringValue($urlRules['article_permalink_policy'] ?? ArticlePermalinkPolicy::defaults()->toArray())
                : (string) ($primary[ArticlePermalinkPolicy::SETTING_KEY] ?? self::stringValue(ArticlePermalinkPolicy::defaults()->toArray()));

            $topicsConfig = [
                'enabled' => (bool) ($urlRules['topics_enabled'] ?? true),
                'home_enabled' => true,
                'home_limit' => 3,
                'navigation_enabled' => (bool) ($urlRules['topics_enabled'] ?? true),
                'require_review' => false,
                'default_template' => 'default',
                'channel_name' => (string) ($urlRules['topic_channel_name'] ?? '专题'),
            ];

            $settings = array_replace($primary, [
                'site_name' => $resolvedSiteName !== '' ? $resolvedSiteName : $primarySiteName,
                'site_subtitle' => $resolvedSubtitle,
                'site_description' => $resolvedDescription,
                'site_keywords' => $resolvedKeywords,
                'active_theme' => $activeTheme,
                'about_title' => $aboutTitle,
                'about_summary' => $aboutSummary,
                'about_content' => $aboutContent,
                'contact_email' => trim((string) ($custom['contact_email'] ?? $introTemplate['contact_email'] ?? ($primary['contact_email'] ?? ''))),
                ArticlePermalinkPolicy::SETTING_KEY => $permalinkPolicy,
                'topics' => self::stringValue($topicsConfig),
                'city_seo_home_title_template' => filled($subsite->custom_seo_title)
                    ? trim((string) $subsite->custom_seo_title)
                    : (string) ($seo['home_title_template'] ?? '{city_short}{site_name} - {site_subtitle}'),
                'city_seo_category_title_template' => (string) ($seo['category_title_template'] ?? '{city_short}{category} - {site_name}'),
                'city_seo_article_title_template' => (string) ($seo['article_title_template'] ?? '{title} - {city_short}{site_name}'),
                'city_seo_topic_title_template' => (string) ($seo['topic_title_template'] ?? '{city_short}{topic} - {site_name}'),
                'city_seo_canonical_mode' => (string) ($seo['canonical_mode'] ?? 'self'),
            ]);

            if (is_array($config->homepage_settings) && ($config->homepage_settings['mode'] ?? 'inherit_primary') === 'custom') {
                foreach (['homepage_style', 'homepage_modules', 'home_carousel_slides'] as $hpKey) {
                    if (array_key_exists($hpKey, $config->homepage_settings)) {
                        $settings[$hpKey] = self::stringValue($config->homepage_settings[$hpKey]);
                    }
                }
            }

            return array_map(static fn (mixed $value): string => self::stringValue($value), $settings);
        });
    }

    private static function stringValue(mixed $value): string
    {
        if (is_array($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return (string) $value;
    }

    public static function get(string $key, string $default = ''): string
    {
        $map = self::all();

        return isset($map[$key]) ? (string) $map[$key] : $default;
    }

    /**
     * 站点设置变更后由后台调用，避免前台读到旧缓存。
     */
    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
        self::$localRevision++;
    }

    public static function localRevision(): int
    {
        return self::$localRevision;
    }
}
