<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CitySubsiteRolloutLog extends Model
{
    protected $table = 'city_subsite_rollout_logs';

    protected $fillable = [
        'config_id',
        'trigger',
        'admin_id',
        'requested_count',
        'launched_count',
        'launched_subsite_ids',
        'status',
        'message',
    ];

    protected function casts(): array
    {
        return [
            'config_id' => 'integer',
            'admin_id' => 'integer',
            'requested_count' => 'integer',
            'launched_count' => 'integer',
            'launched_subsite_ids' => 'array',
        ];
    }

    public function config(): BelongsTo
    {
        return $this->belongsTo(CitySubsiteConfig::class, 'config_id');
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'admin_id');
    }
}
