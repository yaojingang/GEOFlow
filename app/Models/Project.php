<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    public const DEFAULT_SLUG = 'default-primary-site';

    protected $fillable = [
        'name',
        'slug',
        'client_name',
        'description',
        'status',
        'is_default',
        'created_by_admin_id',
    ];

    protected $attributes = [
        'status' => self::STATUS_ACTIVE,
        'is_default' => false,
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'created_by_admin_id' => 'integer',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
    }

    public function siteBindings(): HasMany
    {
        return $this->hasMany(ProjectSiteBinding::class)->orderByDesc('is_primary_binding')->orderBy('id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(ProjectMember::class);
    }

    public function admins(): BelongsToMany
    {
        return $this->belongsToMany(Admin::class, 'project_members')
            ->withPivot(['can_export_leads', 'assigned_by_admin_id'])
            ->withTimestamps();
    }

    public function bindsPrimarySite(): bool
    {
        if ($this->relationLoaded('siteBindings')) {
            return $this->siteBindings->contains(
                static fn (ProjectSiteBinding $binding): bool => $binding->binding_type === ProjectSiteBinding::TYPE_PRIMARY
            );
        }

        return $this->siteBindings()
            ->where('binding_type', ProjectSiteBinding::TYPE_PRIMARY)
            ->exists();
    }

    /** @return list<int> */
    public function hostedSiteProfileIds(): array
    {
        $bindings = $this->relationLoaded('siteBindings')
            ? $this->siteBindings
            : $this->siteBindings()->get(['hosted_site_profile_id']);

        return $bindings
            ->pluck('hosted_site_profile_id')
            ->filter(static fn (mixed $id): bool => is_numeric($id) && (int) $id > 0)
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** @return list<int> */
    public function distributionChannelIds(): array
    {
        $bindings = $this->relationLoaded('siteBindings')
            ? $this->siteBindings
            : $this->siteBindings()->get(['distribution_channel_id']);

        return $bindings
            ->pluck('distribution_channel_id')
            ->filter(static fn (mixed $id): bool => is_numeric($id) && (int) $id > 0)
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** @return list<string> */
    public function siteKeys(): array
    {
        $keys = [];
        if ($this->bindsPrimarySite()) {
            $keys[] = 'primary';
        }
        foreach ($this->hostedSiteProfileIds() as $profileId) {
            $keys[] = 'hosted:'.$profileId;
        }

        return array_values(array_unique($keys));
    }

    public function primarySiteSummary(): array
    {
        $bindings = $this->relationLoaded('siteBindings')
            ? $this->siteBindings
            : $this->siteBindings()->with(['channel', 'hostedSiteProfile'])->get();

        $primaryBinding = $bindings->firstWhere('is_primary_binding', true) ?? $bindings->first();
        if (! $primaryBinding instanceof ProjectSiteBinding) {
            return [
                'type' => 'unbound',
                'label' => __('admin.projects.binding_unbound'),
                'url' => null,
            ];
        }

        if ($primaryBinding->binding_type === ProjectSiteBinding::TYPE_PRIMARY) {
            $siteUrl = rtrim((string) config('geoflow.site_url', config('app.url')), '/');

            return [
                'type' => ProjectSiteBinding::TYPE_PRIMARY,
                'label' => parse_url($siteUrl, PHP_URL_HOST) ?: $siteUrl,
                'url' => $siteUrl,
            ];
        }

        if ($primaryBinding->binding_type === ProjectSiteBinding::TYPE_HOSTED_SITE && $primaryBinding->hostedSiteProfile instanceof HostedSiteProfile) {
            $hostname = (string) $primaryBinding->hostedSiteProfile->hostname;
            $scheme = (string) (parse_url((string) config('app.url', 'https://localhost'), PHP_URL_SCHEME) ?: 'https');

            return [
                'type' => ProjectSiteBinding::TYPE_HOSTED_SITE,
                'label' => $hostname,
                'url' => $hostname !== '' ? $scheme.'://'.$hostname : null,
            ];
        }

        $channel = $primaryBinding->channel;

        return [
            'type' => ProjectSiteBinding::TYPE_DISTRIBUTION_CHANNEL,
            'label' => (string) ($channel?->domain ?: $channel?->name ?: __('admin.projects.binding_channel')),
            'url' => $channel?->endpoint_url ?: null,
        ];
    }
}
