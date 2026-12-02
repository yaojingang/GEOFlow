<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CitySubsite extends Model
{
    public const STATUS_PLANNED = 'planned';

    public const STATUS_WARMING = 'warming';

    public const STATUS_ONLINE = 'online';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_OFFLINE = 'offline';

    public const STATUS_ARCHIVED = 'archived';

    public const INDEXING_INDEX = 'index';

    public const INDEXING_NOINDEX = 'noindex';

    public const PUBLIC_SERVING_STATUSES = [
        self::STATUS_WARMING,
        self::STATUS_ONLINE,
        self::STATUS_PAUSED,
    ];

    public const ACTIVE_DELIVERY_STATUSES = [
        self::STATUS_WARMING,
        self::STATUS_ONLINE,
    ];

    protected $table = 'city_subsites';

    protected $fillable = [
        'config_id',
        'region_adcode',
        'slug',
        'hostname',
        'status',
        'indexing_status',
        'scheduled_launch_date',
        'launched_at',
        'last_content_at',
        'custom_site_name',
        'custom_theme_key',
        'custom_seo_title',
        'custom_seo_description',
        'custom_seo_keywords',
        'intro_title',
        'intro_summary',
        'intro_content',
        'intro_source',
        'custom_settings',
        'article_count',
        'topic_count',
        'version',
    ];

    protected $attributes = [
        'status' => self::STATUS_PLANNED,
        'indexing_status' => self::INDEXING_INDEX,
        'intro_source' => 'template',
        'article_count' => 0,
        'topic_count' => 0,
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'config_id' => 'integer',
            'scheduled_launch_date' => 'date',
            'launched_at' => 'datetime',
            'last_content_at' => 'datetime',
            'custom_settings' => 'array',
            'article_count' => 'integer',
            'topic_count' => 'integer',
            'version' => 'integer',
        ];
    }

    public function config(): BelongsTo
    {
        return $this->belongsTo(CitySubsiteConfig::class, 'config_id');
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(ChinaRegion::class, 'region_adcode', 'adcode');
    }

    public function subsiteArticles(): HasMany
    {
        return $this->hasMany(CitySubsiteArticle::class, 'city_subsite_id');
    }

    public function siteKey(): string
    {
        return 'city:'.$this->id;
    }

    public function baseUrl(): string
    {
        $scheme = $this->config?->scheme === 'http' ? 'http' : 'https';

        return $scheme.'://'.$this->hostname;
    }

    public function isPubliclyAccessible(): bool
    {
        return in_array($this->status, self::PUBLIC_SERVING_STATUSES, true);
    }

    public function isIndexable(): bool
    {
        return $this->status === self::STATUS_ONLINE
            && $this->indexing_status === self::INDEXING_INDEX;
    }

    /** @param Builder<self> $query @return Builder<self> */
    public function scopeOnlineOrWarming(Builder $query): Builder
    {
        return $query->whereIn('status', self::ACTIVE_DELIVERY_STATUSES);
    }

    /** @param Builder<self> $query @return Builder<self> */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->whereIn('status', self::PUBLIC_SERVING_STATUSES);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PLANNED => '待上线',
            self::STATUS_WARMING => '预热中',
            self::STATUS_ONLINE => '已上线',
            self::STATUS_PAUSED => '暂停更新',
            self::STATUS_OFFLINE => '已下线',
            self::STATUS_ARCHIVED => '已归档',
            default => $this->status,
        };
    }
}
