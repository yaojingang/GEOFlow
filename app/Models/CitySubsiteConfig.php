<?php

namespace App\Models;

use App\Support\Site\ArticlePermalinkPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CitySubsiteConfig extends Model
{
    public const TARGET_PRIMARY = 'primary';

    public const TARGET_HOSTED_ROOT = 'hosted_root';

    public const ROLLOUT_IMMEDIATE = 'immediate';

    public const ROLLOUT_DAILY_BATCH = 'daily_batch';

    public const ROLLOUT_MANUAL = 'manual';

    public const ROLLOUT_ORDERS = [
        'tier_first',
        'pinyin_asc',
        'adcode_asc',
        'random',
    ];

    public const THEME_INHERIT_PRIMARY = 'inherit_primary';

    public const THEME_CUSTOM = 'custom';

    protected $table = 'city_subsite_configs';

    protected $fillable = [
        'name',
        'target_type',
        'target_channel_id',
        'enabled',
        'root_domain',
        'scheme',
        'reserved_subdomains',
        'wildcard_verified_at',
        'wildcard_check_result',
        'rollout_mode',
        'daily_rollout_limit',
        'rollout_order',
        'rollout_time_window',
        'rollout_paused',
        'indexing_gate_enabled',
        'min_articles_before_index',
        'theme_mode',
        'template_key',
        'homepage_settings',
        'seo_rules',
        'url_rules',
        'interlink_rules',
        'city_intro_template',
        'settings_version',
        'created_by_admin_id',
    ];

    protected $attributes = [
        'name' => '主站全国城市分站',
        'target_type' => self::TARGET_PRIMARY,
        'enabled' => false,
        'scheme' => 'https',
        'rollout_mode' => self::ROLLOUT_DAILY_BATCH,
        'daily_rollout_limit' => 10,
        'rollout_order' => 'tier_first',
        'rollout_time_window' => '09:00-22:00',
        'rollout_paused' => false,
        'indexing_gate_enabled' => false,
        'min_articles_before_index' => 3,
        'theme_mode' => self::THEME_INHERIT_PRIMARY,
        'settings_version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'target_channel_id' => 'integer',
            'enabled' => 'boolean',
            'reserved_subdomains' => 'array',
            'wildcard_verified_at' => 'datetime',
            'wildcard_check_result' => 'array',
            'daily_rollout_limit' => 'integer',
            'rollout_paused' => 'boolean',
            'indexing_gate_enabled' => 'boolean',
            'min_articles_before_index' => 'integer',
            'homepage_settings' => 'array',
            'seo_rules' => 'array',
            'url_rules' => 'array',
            'interlink_rules' => 'array',
            'city_intro_template' => 'array',
            'settings_version' => 'integer',
            'created_by_admin_id' => 'integer',
        ];
    }

    public function targetChannel(): BelongsTo
    {
        return $this->belongsTo(DistributionChannel::class, 'target_channel_id');
    }

    public function subsites(): HasMany
    {
        return $this->hasMany(CitySubsite::class, 'config_id');
    }

    public function rolloutLogs(): HasMany
    {
        return $this->hasMany(CitySubsiteRolloutLog::class, 'config_id')->orderByDesc('id');
    }

    /** @return array<string,string> */
    public static function defaultSeoRules(): array
    {
        return [
            'site_name_template' => '{city_short}{site_name}',
            'site_subtitle_template' => '{province_city}本地专栏与服务资讯',
            'home_title_template' => '{city_short}{site_name} - {site_subtitle}',
            'home_description_template' => '{site_name}{city}分站，专注为{province_city}地区提供权威资讯与专业服务。',
            'home_keywords_template' => '{city_short},{city},{province},{site_keywords}',
            'category_title_template' => '{city_short}{category} - {site_name}',
            'article_title_template' => '{title} - {city_short}{site_name}',
            'topic_title_template' => '{city_short}{topic} - {site_name}',
            'canonical_mode' => 'self',
        ];
    }

    /** @return array<string,mixed> */
    public static function defaultUrlRules(): array
    {
        return [
            'permalink_mode' => 'inherit_primary',
            'article_permalink_policy' => ArticlePermalinkPolicy::defaults()->toArray(),
            'topics_enabled' => true,
            'topic_channel_name' => '专题',
            'city_intro_path' => '/about',
        ];
    }

    /** @return array<string,mixed> */
    public static function defaultInterlinkRules(): array
    {
        return [
            'enable_city_matrix' => true,
            'matrix_strategy' => 'mixed',
            'matrix_max_links' => 12,
            'matrix_rotation' => 'deterministic_hash',
            'link_back_to_primary' => true,
            'primary_city_directory_enabled' => true,
            'article_link_pool_scope' => 'current_subsite',
        ];
    }

    /** @return array<string,string> */
    public static function defaultCityIntroTemplate(): array
    {
        return [
            'title_template' => '关于{city_short}{site_name}',
            'summary_template' => '{site_name}{city}分站面向{province_city}本地用户持续更新精选内容、专题指南与本地化服务信息。',
            'body_template' => "## {city}分站介绍\n\n欢迎访问 **{site_name} · {city}分站**。本站立足{province_city}，围绕本地用户关注的核心需求持续发布高质量文章、精选专题与实用指南。\n\n### 覆盖范围\n\n重点服务{province_city}及周边区域用户，持续同步主站优质内容并结合本地场景不断完善。",
            'contact_email' => '',
        ];
    }

    /** @return array<string,string> */
    public function resolvedSeoRules(): array
    {
        $stored = is_array($this->seo_rules) ? $this->seo_rules : [];

        return array_replace(self::defaultSeoRules(), array_filter(
            $stored,
            static fn (mixed $v): bool => is_string($v) && trim($v) !== ''
        ));
    }

    /** @return array<string,mixed> */
    public function resolvedUrlRules(): array
    {
        $stored = is_array($this->url_rules) ? $this->url_rules : [];
        $merged = array_replace(self::defaultUrlRules(), $stored);
        $merged['permalink_mode'] = in_array($merged['permalink_mode'] ?? '', ['inherit_primary', 'custom'], true)
            ? $merged['permalink_mode']
            : 'inherit_primary';
        $merged['topics_enabled'] = (bool) ($merged['topics_enabled'] ?? true);
        $merged['topic_channel_name'] = trim((string) ($merged['topic_channel_name'] ?? '专题')) ?: '专题';
        $merged['article_permalink_policy'] = ArticlePermalinkPolicy::fromRaw(
            $merged['article_permalink_policy'] ?? null
        )->toArray();

        return $merged;
    }

    /** @return array<string,mixed> */
    public function resolvedInterlinkRules(): array
    {
        $stored = is_array($this->interlink_rules) ? $this->interlink_rules : [];
        $merged = array_replace(self::defaultInterlinkRules(), $stored);
        $merged['enable_city_matrix'] = (bool) ($merged['enable_city_matrix'] ?? true);
        $merged['matrix_max_links'] = max(0, min(30, (int) ($merged['matrix_max_links'] ?? 12)));
        $merged['link_back_to_primary'] = (bool) ($merged['link_back_to_primary'] ?? true);
        $merged['primary_city_directory_enabled'] = (bool) ($merged['primary_city_directory_enabled'] ?? true);

        return $merged;
    }

    /** @return array<string,string> */
    public function resolvedCityIntroTemplate(): array
    {
        $stored = is_array($this->city_intro_template) ? $this->city_intro_template : [];

        return array_replace(self::defaultCityIntroTemplate(), array_map('strval', $stored));
    }

    /** @return list<string> */
    public function resolvedReservedSubdomains(): array
    {
        $stored = is_array($this->reserved_subdomains) ? $this->reserved_subdomains : [];

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $v): string => strtolower(trim((string) $v)),
            $stored
        ))));
    }
}
