<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectSiteBinding extends Model
{
    public const TYPE_PRIMARY = 'primary';

    public const TYPE_HOSTED_SITE = 'hosted_site';

    public const TYPE_DISTRIBUTION_CHANNEL = 'distribution_channel';

    protected $fillable = [
        'project_id',
        'binding_type',
        'binding_key',
        'distribution_channel_id',
        'hosted_site_profile_id',
        'is_primary_binding',
    ];

    protected $attributes = [
        'is_primary_binding' => false,
    ];

    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'distribution_channel_id' => 'integer',
            'hosted_site_profile_id' => 'integer',
            'is_primary_binding' => 'boolean',
        ];
    }

    public static function bindingKeyForPrimary(): string
    {
        return self::TYPE_PRIMARY;
    }

    public static function bindingKeyForHostedSite(int $hostedSiteProfileId): string
    {
        return 'hosted_site:'.$hostedSiteProfileId;
    }

    public static function bindingKeyForChannel(int $distributionChannelId): string
    {
        return 'channel:'.$distributionChannelId;
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(DistributionChannel::class, 'distribution_channel_id');
    }

    public function hostedSiteProfile(): BelongsTo
    {
        return $this->belongsTo(HostedSiteProfile::class, 'hosted_site_profile_id');
    }
}
