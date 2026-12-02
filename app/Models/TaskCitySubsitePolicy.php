<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaskCitySubsitePolicy extends Model
{
    public const SCOPE_ALL_ONLINE = 'all_online';

    public const SCOPE_BY_LEVEL = 'by_level';

    public const SCOPE_SELECTED_REGIONS = 'selected_regions';

    public const SCOPE_SELECTED_SUBSITES = 'selected_subsites';

    public const ROUTING_RANDOM_BALANCED = 'random_balanced';

    public const ROUTING_RANDOM = 'random';

    public const ROUTING_ROUND_ROBIN = 'round_robin';

    public const ROUTING_CITY_MATCHED = 'city_matched';

    public const ROUTING_BROADCAST_SELECTED = 'broadcast_selected';

    public const ROUTING_STRATEGIES = [
        self::ROUTING_RANDOM_BALANCED,
        self::ROUTING_RANDOM,
        self::ROUTING_ROUND_ROBIN,
        self::ROUTING_CITY_MATCHED,
        self::ROUTING_BROADCAST_SELECTED,
    ];

    public const LOCALIZATION_AS_IS = 'as_is';

    public const LOCALIZATION_TITLE_TEMPLATE = 'title_template';

    public const LOCALIZATION_AI_LOCALIZE = 'ai_localize';

    protected $table = 'task_city_subsite_policies';

    protected $fillable = [
        'task_id',
        'enabled',
        'config_id',
        'scope_mode',
        'allowed_levels',
        'routing_strategy',
        'targets_per_article',
        'localization_mode',
        'title_template',
        'daily_limit_per_subsite',
        'city_cursor',
        'sync_source_config',
    ];

    protected $attributes = [
        'enabled' => false,
        'scope_mode' => self::SCOPE_ALL_ONLINE,
        'routing_strategy' => self::ROUTING_RANDOM_BALANCED,
        'targets_per_article' => 1,
        'localization_mode' => self::LOCALIZATION_AS_IS,
        'city_cursor' => 0,
    ];

    protected function casts(): array
    {
        return [
            'task_id' => 'integer',
            'enabled' => 'boolean',
            'config_id' => 'integer',
            'allowed_levels' => 'array',
            'targets_per_article' => 'integer',
            'daily_limit_per_subsite' => 'integer',
            'city_cursor' => 'integer',
            'sync_source_config' => 'array',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    public function config(): BelongsTo
    {
        return $this->belongsTo(CitySubsiteConfig::class, 'config_id');
    }

    public function targets(): HasMany
    {
        return $this->hasMany(TaskCitySubsiteTarget::class, 'policy_id');
    }
}
