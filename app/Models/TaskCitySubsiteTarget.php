<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskCitySubsiteTarget extends Model
{
    public const TYPE_REGION = 'region';

    public const TYPE_SUBSITE = 'subsite';

    protected $table = 'task_city_subsite_targets';

    protected $fillable = [
        'policy_id',
        'target_type',
        'region_adcode',
        'city_subsite_id',
        'include_descendants',
    ];

    protected $attributes = [
        'target_type' => self::TYPE_REGION,
        'include_descendants' => true,
    ];

    protected function casts(): array
    {
        return [
            'policy_id' => 'integer',
            'city_subsite_id' => 'integer',
            'include_descendants' => 'boolean',
        ];
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(TaskCitySubsitePolicy::class, 'policy_id');
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(ChinaRegion::class, 'region_adcode', 'adcode');
    }

    public function subsite(): BelongsTo
    {
        return $this->belongsTo(CitySubsite::class, 'city_subsite_id');
    }
}
