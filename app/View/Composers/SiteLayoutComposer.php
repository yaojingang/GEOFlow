<?php

namespace App\View\Composers;

use App\Models\Category;
use App\Models\CitySubsite;
use App\Models\CitySubsiteConfig;
use App\Models\HostedSiteProfile;
use App\Services\CitySubsites\CitySubsiteInterlinkService;
use App\Services\Site\SiteScopedArticleQuery;
use App\Services\Site\SiteUrlGenerator;
use App\Support\Site\CurrentSite;
use App\Support\Site\SiteSettingsBag;
use App\Support\Site\SiteThemePreviewContext;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * 为前台 Blade 布局注入站点名称、分类导航等公共变量。
 */
final class SiteLayoutComposer
{
    public function __construct(
        private readonly SiteScopedArticleQuery $siteArticles,
        private readonly CurrentSite $currentSite,
        private readonly SiteUrlGenerator $siteUrls,
        private readonly CitySubsiteInterlinkService $cityInterlinks,
    ) {}

    public function compose(View $view): void
    {
        $map = SiteSettingsBag::all();
        $siteName = (string) ($map['site_name'] ?? config('geoflow.site_name', config('app.name')));
        $siteLogo = (string) ($map['site_logo'] ?? '');
        $siteFavicon = (string) ($map['site_favicon'] ?? '');
        $copyright = (string) ($map['copyright_info'] ?? '');
        $filingInfo = trim((string) ($map['filing_info'] ?? ''));
        $filingUrl = trim((string) ($map['filing_url'] ?? ''));
        $analyticsCode = app(SiteThemePreviewContext::class)->isActive() ? '' : (string) ($map['analytics_code'] ?? '');

        $categories = collect();
        if (Schema::hasTable('categories')) {
            $categories = Category::query()
                ->whereHas('articles', function ($q): void {
                    $this->siteArticles->apply($q);
                })
                ->orderBy('sort_order')
                ->orderBy('id')
                ->withCount([
                    'articles as published_count' => function ($q): void {
                        $this->siteArticles->apply($q);
                    },
                ])
                ->get();
        }

        $citySubsite = $this->currentSite->isResolved() && $this->currentSite->isCitySubsite()
            ? $this->currentSite->citySubsite()
            : null;
        $cityInterlinkData = $citySubsite instanceof CitySubsite
            ? $this->cityInterlinks->forSubsite($citySubsite)
            : null;
        $primaryCityDirectoryUrl = $this->resolvePrimaryCityDirectoryUrl();

        $siteIndexingAllowed = true;
        if ($this->currentSite->isResolved() && $this->currentSite->isHosted()) {
            $siteIndexingAllowed = $this->currentSite->profile()?->indexing_status === HostedSiteProfile::INDEXING_INDEX;
        } elseif ($citySubsite instanceof CitySubsite) {
            $siteIndexingAllowed = $citySubsite->isIndexable();
        }

        $view->with([
            'siteName' => $siteName,
            'siteLogo' => $siteLogo,
            'siteFavicon' => $siteFavicon,
            'footerCopyright' => $copyright,
            'footerFilingInfo' => $filingInfo,
            'footerFilingUrl' => $filingUrl,
            'headAnalyticsCode' => $analyticsCode,
            'navCategories' => $categories,
            'siteIndexingAllowed' => $siteIndexingAllowed,
            'siteUrls' => $this->siteUrls,
            'citySubsite' => $citySubsite,
            'cityInterlinks' => $cityInterlinkData,
            'primaryCityDirectoryUrl' => $primaryCityDirectoryUrl,
        ]);
    }

    private function resolvePrimaryCityDirectoryUrl(): ?string
    {
        if (! $this->currentSite->isResolved() || ! $this->currentSite->isPrimary() || ! Schema::hasTable('city_subsite_configs')) {
            return null;
        }

        $config = CitySubsiteConfig::query()
            ->where('target_type', CitySubsiteConfig::TARGET_PRIMARY)
            ->where('enabled', true)
            ->first();

        if (! $config instanceof CitySubsiteConfig) {
            return null;
        }

        $rules = $config->resolvedInterlinkRules();
        if (empty($rules['primary_city_directory_enabled'])) {
            return null;
        }

        return $this->siteUrls->url('/cities');
    }
}
