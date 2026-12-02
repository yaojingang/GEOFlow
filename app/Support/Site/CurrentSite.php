<?php

namespace App\Support\Site;

use App\Models\CitySubsite;
use App\Models\HostedSiteProfile;
use LogicException;

final class CurrentSite
{
    public const TYPE_PRIMARY = 'primary';

    public const TYPE_HOSTED = 'hosted';

    public const TYPE_CITY_SUBSITE = 'city_subsite';

    private ?string $type = null;

    private ?string $hostname = null;

    private ?HostedSiteProfile $profile = null;

    private ?CitySubsite $citySubsite = null;

    public function setPrimary(string $hostname): void
    {
        $this->type = self::TYPE_PRIMARY;
        $this->hostname = $hostname;
        $this->profile = null;
        $this->citySubsite = null;
    }

    public function setHosted(HostedSiteProfile $profile): void
    {
        $this->type = self::TYPE_HOSTED;
        $this->hostname = $profile->hostname;
        $this->profile = $profile;
        $this->citySubsite = null;
    }

    public function setCitySubsite(CitySubsite $subsite): void
    {
        $this->type = self::TYPE_CITY_SUBSITE;
        $this->hostname = $subsite->hostname;
        $this->profile = null;
        $this->citySubsite = $subsite;
    }

    public function clear(): void
    {
        $this->type = null;
        $this->hostname = null;
        $this->profile = null;
        $this->citySubsite = null;
    }

    public function isResolved(): bool
    {
        return $this->type !== null;
    }

    public function isPrimary(): bool
    {
        return $this->type === self::TYPE_PRIMARY;
    }

    public function isHosted(): bool
    {
        return $this->type === self::TYPE_HOSTED;
    }

    public function isCitySubsite(): bool
    {
        return $this->type === self::TYPE_CITY_SUBSITE;
    }

    public function type(): string
    {
        return $this->type ?? throw new LogicException('Current site has not been resolved.');
    }

    public function siteKey(): string
    {
        if ($this->isHosted()) {
            return 'hosted:'.$this->profileId();
        }
        if ($this->isCitySubsite()) {
            return 'city:'.$this->citySubsiteId();
        }

        return 'primary';
    }

    public function hostname(): string
    {
        return $this->hostname ?? throw new LogicException('Current site has not been resolved.');
    }

    public function profile(): ?HostedSiteProfile
    {
        return $this->profile;
    }

    public function profileId(): ?int
    {
        return $this->profile?->id;
    }

    public function citySubsite(): ?CitySubsite
    {
        return $this->citySubsite;
    }

    public function citySubsiteId(): ?int
    {
        return $this->citySubsite?->id;
    }

    public function channelId(): ?int
    {
        return $this->profile?->distribution_channel_id;
    }

    public function baseUrl(): string
    {
        if ($this->isHosted()) {
            return 'https://'.$this->hostname();
        }
        if ($this->isCitySubsite()) {
            $scheme = $this->citySubsite?->config?->scheme === 'http' ? 'http' : 'https';

            return $scheme.'://'.$this->hostname();
        }

        return rtrim((string) config('geoflow.site_url', config('app.url')), '/');
    }
}
