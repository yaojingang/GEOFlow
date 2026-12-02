<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\CitySubsites\CitySubsiteInterlinkService;
use App\Services\Site\SiteUrlGenerator;
use App\Support\Site\CurrentSite;
use App\Support\Site\SiteSettingsBag;
use Illuminate\View\View;

final class CityDirectoryController extends Controller
{
    public function __construct(
        private readonly CurrentSite $currentSite,
        private readonly CitySubsiteInterlinkService $interlinks,
        private readonly SiteUrlGenerator $urls,
    ) {}

    public function index(): View
    {
        abort_unless($this->currentSite->isPrimary(), 404);

        $groups = $this->interlinks->primaryDirectoryGroups();
        abort_if($groups === [], 404);

        $map = SiteSettingsBag::all();
        $siteTitle = (string) ($map['site_name'] ?? config('geoflow.site_name', config('app.name')));
        $totalSubsites = array_sum(array_map(static fn (array $g): int => count($g['subsites']), $groups));

        return view('site.cities', [
            'activeNav' => 'cities',
            'groups' => $groups,
            'totalSubsites' => $totalSubsites,
            'siteTitle' => $siteTitle,
            'pageTitle' => '全国城市分站 - '.$siteTitle,
            'pageDescription' => $siteTitle.'全国城市分站导航，覆盖各省、地级市及区县分站入口。',
            'canonicalUrl' => $this->urls->url('/cities'),
            'pageOgType' => 'website',
        ]);
    }
}
