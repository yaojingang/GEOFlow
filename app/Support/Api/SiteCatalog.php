<?php

namespace App\Support\Api;

final class SiteCatalog
{
    /** Named Web route, verb, controller, permission (! requires protected workflows), operation IDs. */
    public const ROUTES = [
        'site-settings.ads' => ['POST', 'SiteSettingsController@updateArticleDetailAds', 'site_settings.manage', 'site.ads.update'],
        'site-settings.ai-workspace.update' => ['POST', 'AiWorkspaceRuntimeSettingsController', 'site_settings.manage!', 'workspace.runtime.update'],
        'site-settings.article-permalink.activate' => ['POST', 'ArticlePermalinkController@activate', 'site_settings.manage!', 'site.permalinks.activate'],
        'site-settings.article-permalink.migration-map' => ['GET', 'ArticlePermalinkController@migrationMap', 'site_settings.manage!', 'site.permalinks.migration-map'],
        'site-settings.article-permalink.preview' => ['POST', 'ArticlePermalinkController@preview', 'site_settings.manage!', 'site.permalinks.preview'],
        'site-settings.friend-links.edit' => ['GET', 'FriendLinkSettingsController@edit', 'site_settings.manage', 'site.friend-links.show'],
        'site-settings.friend-links.update' => ['POST', 'FriendLinkSettingsController', 'site_settings.manage', 'site.friend-links.update'],
        'site-settings.homepage-modules' => ['POST', 'SiteSettingsController@updateHomepageModules', 'site_settings.manage', 'site.homepage.update'],
        'site-settings.homepage-modules.edit' => ['GET', 'SiteSettingsController@editHomepageModules', 'site_settings.manage', 'site.homepage.show'],
        'site-settings.homepage-modules.import' => ['POST', 'SiteSettingsController@importHomepageModuleDesign', 'site_settings.manage', 'site.homepage.import'],
        'site-settings.homepage-modules.preset' => ['POST', 'SiteSettingsController@applyHomepageModulePreset', 'site_settings.manage', 'site.homepage.preset.apply'],
        'site-settings.index' => ['GET', 'SiteSettingsController@index', 'site_settings.manage', 'site.settings.show'],
        'site-settings.sensitive-words' => ['GET', 'SecuritySettingsController@index', 'site_settings.manage', 'security.sensitive-words.list'],
        'site-settings.sensitive-words.delete' => ['POST', 'SecuritySettingsController@destroySensitiveWord', 'site_settings.manage!', 'security.sensitive-words.delete'],
        'site-settings.sensitive-words.store' => ['POST', 'SecuritySettingsController@storeSensitiveWords', 'site_settings.manage!', 'security.sensitive-words.create'],
        'site-settings.sensitive-words.update' => ['PUT', 'SecuritySettingsController@updateSensitiveWord', 'site_settings.manage!', 'security.sensitive-words.update'],
        'site-settings.text-ads' => ['POST', 'SiteSettingsController@updateArticleDetailTextAds', 'site_settings.manage', 'site.text-ads.update'],
        'site-settings.theme' => ['POST', 'SiteSettingsController@updateTheme', 'site_settings.manage', 'site.theme.bind'],
        'site-settings.theme-packages.exports.download' => ['GET', 'SiteThemePackageController@download', 'site_settings.manage!', 'theme-packages.exports.download'],
        'site-settings.theme-packages.exports.store' => ['POST', 'SiteThemePackageController@export', 'site_settings.manage!', 'theme-packages.exports.create'],
        'site-settings.theme-packages.imports.create' => ['GET', 'SiteThemePackageController@create', 'site_settings.manage!', 'theme-packages.imports.create-schema'],
        'site-settings.theme-packages.imports.file' => ['GET', 'SiteThemePackageController@file', 'site_settings.manage!', 'theme-packages.imports.file'],
        'site-settings.theme-packages.imports.install' => ['POST', 'SiteThemePackageController@install', 'site_settings.manage!', 'theme-packages.imports.install'],
        'site-settings.theme-packages.imports.show' => ['GET', 'SiteThemePackageController@inspection', 'site_settings.manage!', 'theme-packages.imports.inspect'],
        'site-settings.theme-packages.imports.store' => ['POST', 'SiteThemePackageController@upload', 'site_settings.manage!', 'theme-packages.imports.create'],
        'site-settings.theme-packages.preview' => ['GET', 'SiteThemePreviewController@show', 'site_settings.manage!', 'themes.installed.preview'],
        'site-settings.theme-packages.preview.frame' => ['GET', 'SiteThemePreviewController@frame', 'site_settings.manage!', 'themes.installed.preview-frame'],
        'site-settings.theme-replications.archive' => ['POST', 'SiteThemeReplicationController@archive', 'site_settings.manage!', 'theme-replications.archive'],
        'site-settings.theme-replications.copy' => ['POST', 'SiteThemeReplicationController@copy', 'site_settings.manage!', 'theme-replications.copy'],
        'site-settings.theme-replications.create' => ['GET', 'SiteThemeReplicationController@create', 'site_settings.manage!', 'theme-replications.create-schema'],
        'site-settings.theme-replications.delete-drafts' => ['POST', 'SiteThemeReplicationController@deleteDrafts', 'site_settings.manage!', 'theme-replications.drafts.delete'],
        'site-settings.theme-replications.iterate' => ['POST', 'SiteThemeReplicationController@iterate', 'site_settings.manage!', 'theme-replications.iterate'],
        'site-settings.theme-replications.package' => ['GET', 'SiteThemeReplicationController@downloadPackage', 'site_settings.manage!', 'theme-replications.package.download'],
        'site-settings.theme-replications.preview' => ['GET', 'SiteThemeReplicationController@preview', 'site_settings.manage!', 'theme-replications.preview'],
        'site-settings.theme-replications.publish' => ['POST', 'SiteThemeReplicationController@publish', 'site_settings.manage!', 'theme-replications.package.build'],
        'site-settings.theme-replications.retry' => ['POST', 'SiteThemeReplicationController@retry', 'site_settings.manage!', 'theme-replications.retry'],
        'site-settings.theme-replications.show' => ['GET', 'SiteThemeReplicationController@show', 'site_settings.manage!', 'theme-replications.show'],
        'site-settings.theme-replications.status' => ['GET', 'SiteThemeReplicationController@status', 'site_settings.manage!', 'theme-replications.status'],
        'site-settings.theme-replications.store' => ['POST', 'SiteThemeReplicationController@store', 'site_settings.manage!', 'theme-replications.create'],
        'site-settings.themes.library' => ['POST', 'SiteSettingsController@manageThemeLibrary', 'site_settings.manage!', 'site.themes.archive site.themes.restore'],
        'site-settings.themes.preview' => ['GET', 'SiteThemePreviewController@libraryShow', 'site_settings.manage!', 'themes.builtin.preview'],
        'site-settings.themes.preview.frame' => ['GET', 'SiteThemePreviewController@libraryFrame', 'site_settings.manage!', 'themes.builtin.preview-frame'],
        'site-settings.update' => ['POST', 'SiteSettingsController@update', 'site_settings.manage', 'site.settings.update'],
        'analytics' => ['GET', 'AnalyticsController@index', 'analytics.view', 'analytics.overview'],
        'analytics.ai-visibility' => ['GET', 'AiVisibilityAnalyticsController', 'analytics.view', 'visibility.overview'],
        'analytics.ai-visibility.assign-topic' => ['POST', 'AiVisibilityAnalyticsController@assignTopic', 'analytics.view!', 'visibility.terms.assign-topic'],
        'analytics.ai-visibility.collect' => ['POST', 'AiVisibilityAnalyticsController@collect', 'analytics.view!', 'visibility.collect'],
        'analytics.ai-visibility.competitors.destroy' => ['DELETE', 'AiVisibilityAnalyticsController@destroyCompetitor', 'analytics.view!', 'visibility.competitors.delete'],
        'analytics.ai-visibility.competitors.detect' => ['POST', 'AiVisibilityAnalyticsController@detectCompetitors', 'analytics.view!', 'visibility.competitors.detect'],
        'analytics.ai-visibility.competitors.store' => ['POST', 'AiVisibilityAnalyticsController@storeCompetitor', 'analytics.view!', 'visibility.competitors.create'],
        'analytics.ai-visibility.refresh-terms' => ['POST', 'AiVisibilityAnalyticsController@refreshTerms', 'analytics.view!', 'visibility.terms.refresh'],
        'analytics.ai-visibility.search' => ['POST', 'AiVisibilityAnalyticsController@search', 'analytics.view!', 'visibility.search'],
        'analytics.content' => ['GET', 'ContentAnalyticsController', 'analytics.view', 'analytics.content'],
        'analytics.distribution' => ['GET', 'DistributionAnalyticsController', 'analytics.view!', 'analytics.distribution'],
        'analytics.leads' => ['GET', 'LeadAnalyticsController', 'analytics.view', 'analytics.leads'],
        'analytics.traffic' => ['GET', 'TrafficAnalyticsController', 'analytics.view', 'analytics.traffic'],
        'dashboard' => ['GET', 'DashboardController@index', 'dashboard.view', 'dashboard.list'],
    ];

    public const FRAMES = ['site-settings.theme-packages.preview.frame', 'site-settings.themes.preview.frame', 'site-settings.theme-replications.preview'];

    private const FIELDS = [
        'site-settings.ads' => 'ads appearance_revision',
        'site-settings.ai-workspace.update' => 'enabled',
        'site-settings.article-permalink.activate' => 'change_id confirmation credential',
        'site-settings.article-permalink.preview' => 'pattern',
        'site-settings.friend-links.update' => 'friend_links',
        'site-settings.homepage-modules' => 'homepage_modules homepage_style appearance_revision',
        'site-settings.homepage-modules.import' => 'homepage_design_json import_mode appearance_revision',
        'site-settings.homepage-modules.preset' => 'homepage_preset preset_mode appearance_revision',
        'site-settings.sensitive-words.store' => 'words severity category is_enabled suggestion applies_to',
        'site-settings.sensitive-words.update' => 'word severity category is_enabled suggestion applies_to',
        'site-settings.text-ads' => 'text_ad_modules text_ads appearance_revision',
        'site-settings.theme' => 'active_theme appearance_revision',
        'site-settings.theme-packages.exports.store' => 'theme_id',
        'site-settings.theme-packages.imports.install' => 'trusted_source',

        'site-settings.theme-replications.copy' => 'name theme_id',
        'site-settings.theme-replications.iterate' => 'feedback',
        'site-settings.theme-replications.store' => 'name theme_id base_theme_id ai_model_id home_url category_url article_url style_preference compliance_ack',
        'site-settings.themes.library' => 'theme_ids theme_tab theme_search theme_source',
        'site-settings.update' => 'site_name site_subtitle site_description site_keywords copyright_info filing_info filing_url site_logo site_favicon analytics_code analytics_code_base64 seo_title_template seo_description_template featured_limit per_page home_carousel_slides admin_base_path appearance_revision',
        'analytics.ai-visibility.assign-topic' => 'run_id topic_id',
        'analytics.ai-visibility.collect' => 'keyword_ids',
        'analytics.ai-visibility.competitors.store' => 'name aliases',
        'analytics.ai-visibility.search' => 'query mode count need_summary query_rewrite time_range industry auth_info_level summary_length image_count competitor_analysis sites block_hosts topic_id',
    ];

    public static function queryFields(string $name): array
    {
        $content = 'preset date_from date_to task_id article_id category_id channel_id';
        $visibility = 'ai_preset ai_date_from ai_date_to ai_keyword ai_provider ai_topic';
        $fields = match ($name) {
            'dashboard','analytics' => 'project_id',
            'analytics.content' => 'project_id '.$content,
            'analytics.distribution' => 'project_id '.$content.' distribution_status',
            'analytics.traffic' => 'project_id '.$content.' log_preset log_date_from log_date_to log_source log_traffic_type traffic_type',
            'analytics.leads' => 'project_id lead_preset lead_date_from lead_date_to lead_form_id lead_status',
            'analytics.ai-visibility' => 'project_id ai_run '.$visibility,
            'analytics.ai-visibility.refresh-terms' => $visibility,
            'site-settings.index' => 'theme_tab theme_search theme_source theme_page',
            'site-settings.article-permalink.migration-map' => 'change_id part',
            default => '',
        };

        return $fields === '' ? [] : explode(' ', $fields);
    }

    public static function formFields(string $name): array
    {
        return isset(self::FIELDS[$name]) ? explode(' ', self::FIELDS[$name]) : [];
    }
}
