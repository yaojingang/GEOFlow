<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChinaRegion;
use App\Models\CitySubsite;
use App\Models\CitySubsiteConfig;
use App\Models\LeadSubmission;
use App\Services\CitySubsites\ChinaRegionImportService;
use App\Services\CitySubsites\CitySubsiteManagerService;
use App\Services\CitySubsites\CitySubsiteRolloutService;
use App\Support\AdminWeb;
use App\Support\Site\ArticlePermalinkPolicy;
use App\Support\Site\SiteThemeCatalog;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class CitySubsiteController extends Controller
{
    public function __construct(
        private readonly CitySubsiteManagerService $manager,
        private readonly CitySubsiteRolloutService $rollout,
        private readonly ChinaRegionImportService $regionImporter,
        private readonly SiteThemeCatalog $themeCatalog,
    ) {}

    public function index(Request $request): View
    {
        $config = $this->manager->getOrCreatePrimaryConfig((int) auth('admin')->id());

        $provinceFilter = trim((string) $request->query('province', ''));
        $cityFilter = trim((string) $request->query('city', ''));
        $levelFilter = trim((string) $request->query('level', ''));
        $statusFilter = trim((string) $request->query('status', ''));
        $search = trim((string) $request->query('search', ''));

        $query = CitySubsite::query()
            ->with(['region', 'region.province'])
            ->where('config_id', $config->id);

        if ($provinceFilter !== '') {
            $query->whereHas('region', fn ($q) => $q->where('province_adcode', $provinceFilter));
        }
        if ($cityFilter !== '') {
            $query->whereHas('region', fn ($q) => $q->where('city_adcode', $cityFilter));
        }
        if (in_array($levelFilter, ['2', '3'], true)) {
            $query->whereHas('region', fn ($q) => $q->where('level', (int) $levelFilter));
        }
        if (in_array($statusFilter, [
            CitySubsite::STATUS_PLANNED,
            CitySubsite::STATUS_WARMING,
            CitySubsite::STATUS_ONLINE,
            CitySubsite::STATUS_PAUSED,
            CitySubsite::STATUS_OFFLINE,
            CitySubsite::STATUS_ARCHIVED,
        ], true)) {
            $query->where('status', $statusFilter);
        }
        if ($search !== '') {
            $like = '%'.mb_strtolower($search, 'UTF-8').'%';
            $query->where(function ($q) use ($like): void {
                $q->whereRaw('LOWER(hostname) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(slug) LIKE ?', [$like])
                    ->orWhereHas('region', function ($rq) use ($like): void {
                        $rq->whereRaw('LOWER(name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(short_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(pinyin) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(pinyin_short) LIKE ?', [$like]);
                    });
            });
        }

        $subsites = $query
            ->orderByRaw("CASE status WHEN 'online' THEN 1 WHEN 'warming' THEN 2 WHEN 'planned' THEN 3 WHEN 'paused' THEN 4 ELSE 5 END")
            ->orderBy('region_adcode')
            ->paginate(25)
            ->withQueryString();

        $statusCounts = CitySubsite::query()
            ->where('config_id', $config->id)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $contentTotals = CitySubsite::query()
            ->where('config_id', $config->id)
            ->selectRaw('COALESCE(SUM(article_count), 0) as articles_sum, COALESCE(SUM(topic_count), 0) as topics_sum')
            ->first();

        $provinces = ChinaRegion::query()
            ->enabled()
            ->where('level', ChinaRegion::LEVEL_PROVINCE)
            ->orderBy('sort_order')
            ->get(['adcode', 'name', 'short_name', 'is_hk_mo_tw']);

        $filterCities = $provinceFilter !== ''
            ? ChinaRegion::query()
                ->enabled()
                ->where('province_adcode', $provinceFilter)
                ->where('level', ChinaRegion::LEVEL_CITY)
                ->orderBy('sort_order')
                ->get(['adcode', 'name'])
            : collect();

        $stats = [
            'total' => (int) $statusCounts->sum(),
            'online' => (int) ($statusCounts[CitySubsite::STATUS_ONLINE] ?? 0),
            'warming' => (int) ($statusCounts[CitySubsite::STATUS_WARMING] ?? 0),
            'planned' => (int) ($statusCounts[CitySubsite::STATUS_PLANNED] ?? 0),
            'paused' => (int) ($statusCounts[CitySubsite::STATUS_PAUSED] ?? 0),
            'offline' => (int) ($statusCounts[CitySubsite::STATUS_OFFLINE] ?? 0),
            'articles' => (int) ($contentTotals->articles_sum ?? 0),
            'topics' => (int) ($contentTotals->topics_sum ?? 0),
        ];

        $estimatedRemainingDays = $stats['planned'] > 0 && $config->rollout_mode === CitySubsiteConfig::ROLLOUT_DAILY_BATCH
            ? (int) ceil($stats['planned'] / max(1, (int) $config->daily_rollout_limit))
            : 0;

        return view('admin.distribution.city-subsites.index', [
            'pageTitle' => __('admin_pages.city_subsites'),
            'activeMenu' => 'distribution',
            'adminSiteName' => AdminWeb::siteName(),
            'config' => $config,
            'subsites' => $subsites,
            'stats' => $stats,
            'estimatedRemainingDays' => $estimatedRemainingDays,
            'provinces' => $provinces,
            'filterCities' => $filterCities,
            'availableThemes' => $this->themeCatalog->all(),
            'rolloutLogs' => $config->rolloutLogs()->limit(8)->get(),
            'filters' => [
                'province' => $provinceFilter,
                'city' => $cityFilter,
                'level' => $levelFilter,
                'status' => $statusFilter,
                'search' => $search,
            ],
            'regionSummary' => [
                'prefecture_mainland' => ChinaRegion::query()->enabled()->where('level', ChinaRegion::LEVEL_CITY)->where('is_hk_mo_tw', false)->count(),
                'total_selectable' => ChinaRegion::query()->selectableSubsiteNodes()->where('is_hk_mo_tw', false)->count(),
            ],
        ]);
    }

    public function settings(): View
    {
        $config = $this->manager->getOrCreatePrimaryConfig((int) auth('admin')->id());

        return view('admin.distribution.city-subsites.settings', [
            'pageTitle' => __('admin_pages.city_subsite_settings'),
            'activeMenu' => 'distribution',
            'adminSiteName' => AdminWeb::siteName(),
            'config' => $config,
            'seoRules' => $config->resolvedSeoRules(),
            'urlRules' => $config->resolvedUrlRules(),
            'interlinkRules' => $config->resolvedInterlinkRules(),
            'introTemplate' => $config->resolvedCityIntroTemplate(),
            'availableThemes' => $this->themeCatalog->all(),
            'permalinkPresets' => ArticlePermalinkPolicy::PRESETS,
            'primarySiteName' => (string) config('geoflow.site_name', config('app.name')),
            'primarySiteSubtitle' => (string) config('geoflow.site_full_name', ''),
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $config = $this->manager->getOrCreatePrimaryConfig((int) auth('admin')->id());

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'enabled' => ['nullable', 'boolean'],
            'root_domain' => ['required', 'string', 'max:190'],
            'scheme' => ['required', 'in:https,http'],
            'reserved_subdomains' => ['nullable', 'string', 'max:1000'],
            'rollout_mode' => ['required', 'in:immediate,daily_batch,manual'],
            'daily_rollout_limit' => ['required', 'integer', 'min:1', 'max:5000'],
            'rollout_order' => ['required', 'in:tier_first,pinyin_asc,adcode_asc,random'],
            'rollout_time_window' => ['nullable', 'string', 'max:16'],
            'rollout_paused' => ['nullable', 'boolean'],
            'indexing_gate_enabled' => ['nullable', 'boolean'],
            'min_articles_before_index' => ['required', 'integer', 'min:1', 'max:500'],
            'theme_mode' => ['required', 'in:inherit_primary,custom'],
            'template_key' => ['nullable', 'string', 'max:80'],
            'seo_rules' => ['nullable', 'array'],
            'url_rules' => ['nullable', 'array'],
            'interlink_rules' => ['nullable', 'array'],
            'city_intro_template' => ['nullable', 'array'],
        ]);

        $validated['enabled'] = $request->boolean('enabled');
        $validated['rollout_paused'] = $request->boolean('rollout_paused');
        $validated['indexing_gate_enabled'] = $request->boolean('indexing_gate_enabled');

        if (is_array($validated['url_rules'] ?? null)) {
            $validated['url_rules']['topics_enabled'] = $request->boolean('url_rules.topics_enabled');
        }
        if (is_array($validated['interlink_rules'] ?? null)) {
            $validated['interlink_rules']['enable_city_matrix'] = $request->boolean('interlink_rules.enable_city_matrix');
            $validated['interlink_rules']['link_back_to_primary'] = $request->boolean('interlink_rules.link_back_to_primary');
            $validated['interlink_rules']['primary_city_directory_enabled'] = $request->boolean('interlink_rules.primary_city_directory_enabled');
        }

        try {
            $this->manager->updateConfig($config, $validated);
        } catch (DomainException|\InvalidArgumentException $exception) {
            return back()->withInput()->withErrors($exception->getMessage());
        }

        return redirect()
            ->route('admin.distribution.city-subsites.settings')
            ->with('message', '城市分站规则配置已保存并立即生效。');
    }

    public function checkWildcard(Request $request): JsonResponse
    {
        $config = $this->manager->getOrCreatePrimaryConfig((int) auth('admin')->id());
        $sample = trim((string) $request->input('sample_slug', 'beijing'));

        return response()->json($this->manager->checkWildcardDns($config, $sample !== '' ? $sample : 'beijing'));
    }

    /**
     * Lazy-loaded 3-level China regions JSON API shared by City Subsite binding and Task target pickers.
     */
    public function regions(Request $request): JsonResponse
    {
        $this->regionImporter->ensureSeeded();

        $config = CitySubsiteConfig::query()
            ->where('target_type', CitySubsiteConfig::TARGET_PRIMARY)
            ->orderBy('id')
            ->first();

        $boundStatusByAdcode = $config instanceof CitySubsiteConfig
            ? CitySubsite::query()
                ->where('config_id', $config->id)
                ->pluck('status', 'region_adcode')
                ->all()
            : [];

        $onlyActiveSubsites = $request->boolean('only_active_subsites');
        $activeAdcodes = [];
        if ($onlyActiveSubsites) {
            foreach ($boundStatusByAdcode as $code => $status) {
                if (in_array($status, CitySubsite::ACTIVE_DELIVERY_STATUSES, true)) {
                    $activeAdcodes[$code] = true;
                }
            }
        }

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $like = '%'.mb_strtolower($search, 'UTF-8').'%';
            $matches = ChinaRegion::query()
                ->selectableSubsiteNodes()
                ->where(function ($q) use ($like): void {
                    $q->whereRaw('LOWER(name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(short_name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(pinyin) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(pinyin_short) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(default_slug) LIKE ?', [$like])
                        ->orWhere('adcode', 'like', $like);
                })
                ->when($onlyActiveSubsites, fn ($q) => $q->whereIn('adcode', array_keys($activeAdcodes) ?: ['__none__']))
                ->orderBy('level')
                ->orderBy('tier')
                ->orderBy('sort_order')
                ->limit(60)
                ->get();

            return response()->json([
                'mode' => 'search',
                'items' => $matches->map(fn (ChinaRegion $r): array => $this->serializeRegion($r, $boundStatusByAdcode))->values()->all(),
            ]);
        }

        $province = trim((string) $request->query('province', ''));
        $city = trim((string) $request->query('city', ''));

        if ($city !== '') {
            $districts = ChinaRegion::query()
                ->enabled()
                ->where('city_adcode', $city)
                ->where('level', ChinaRegion::LEVEL_DISTRICT)
                ->when($onlyActiveSubsites, fn ($q) => $q->whereIn('adcode', array_keys($activeAdcodes) ?: ['__none__']))
                ->orderBy('sort_order')
                ->get();

            return response()->json([
                'mode' => 'districts',
                'city' => $city,
                'items' => $districts->map(fn (ChinaRegion $r): array => $this->serializeRegion($r, $boundStatusByAdcode))->values()->all(),
            ]);
        }

        if ($province !== '') {
            $cities = ChinaRegion::query()
                ->enabled()
                ->where('province_adcode', $province)
                ->where('level', ChinaRegion::LEVEL_CITY)
                ->orderBy('sort_order')
                ->get();

            $districtCounts = ChinaRegion::query()
                ->enabled()
                ->where('province_adcode', $province)
                ->where('level', ChinaRegion::LEVEL_DISTRICT)
                ->selectRaw('city_adcode, COUNT(*) as aggregate')
                ->groupBy('city_adcode')
                ->pluck('aggregate', 'city_adcode');

            $activeByCity = [];
            if ($onlyActiveSubsites) {
                $citySubsites = ChinaRegion::query()
                    ->where('province_adcode', $province)
                    ->whereIn('adcode', array_keys($activeAdcodes) ?: ['__none__'])
                    ->get(['adcode', 'city_adcode']);
                foreach ($citySubsites as $row) {
                    $cCode = (string) ($row->city_adcode ?: $row->adcode);
                    $activeByCity[$cCode] = ($activeByCity[$cCode] ?? 0) + 1;
                }
            }

            $items = $cities
                ->filter(fn (ChinaRegion $r): bool => ! $onlyActiveSubsites || isset($activeAdcodes[$r->adcode]) || ($activeByCity[$r->adcode] ?? 0) > 0)
                ->map(fn (ChinaRegion $r): array => $this->serializeRegion($r, $boundStatusByAdcode) + [
                    'district_count' => (int) ($districtCounts[$r->adcode] ?? 0),
                    'active_count' => (int) ($activeByCity[$r->adcode] ?? 0),
                ])
                ->values()
                ->all();

            return response()->json([
                'mode' => 'cities',
                'province' => $province,
                'items' => $items,
            ]);
        }

        $provinces = ChinaRegion::query()
            ->enabled()
            ->where('level', ChinaRegion::LEVEL_PROVINCE)
            ->orderBy('sort_order')
            ->get();

        $cityCounts = ChinaRegion::query()
            ->enabled()
            ->where('level', ChinaRegion::LEVEL_CITY)
            ->selectRaw('province_adcode, COUNT(*) as aggregate')
            ->groupBy('province_adcode')
            ->pluck('aggregate', 'province_adcode');

        $districtCounts = ChinaRegion::query()
            ->enabled()
            ->where('level', ChinaRegion::LEVEL_DISTRICT)
            ->selectRaw('province_adcode, COUNT(*) as aggregate')
            ->groupBy('province_adcode')
            ->pluck('aggregate', 'province_adcode');

        $boundByProvince = $config instanceof CitySubsiteConfig
            ? DB::table('city_subsites')
                ->join('china_regions', 'china_regions.adcode', '=', 'city_subsites.region_adcode')
                ->where('city_subsites.config_id', $config->id)
                ->when($onlyActiveSubsites, fn ($q) => $q->whereIn('city_subsites.status', CitySubsite::ACTIVE_DELIVERY_STATUSES))
                ->selectRaw('china_regions.province_adcode, COUNT(*) as aggregate')
                ->groupBy('china_regions.province_adcode')
                ->pluck('aggregate', 'province_adcode')
            : collect();

        $items = $provinces
            ->filter(fn (ChinaRegion $p): bool => ! $onlyActiveSubsites || (int) ($boundByProvince[$p->adcode] ?? 0) > 0)
            ->map(fn (ChinaRegion $p): array => [
                'adcode' => $p->adcode,
                'name' => $p->name,
                'short_name' => $p->short_name,
                'level' => $p->level,
                'kind' => $p->kindLabel(),
                'is_hk_mo_tw' => $p->is_hk_mo_tw,
                'city_count' => (int) ($cityCounts[$p->adcode] ?? 0),
                'district_count' => (int) ($districtCounts[$p->adcode] ?? 0),
                'bound_count' => (int) ($boundByProvince[$p->adcode] ?? 0),
            ])
            ->values()
            ->all();

        return response()->json([
            'mode' => 'provinces',
            'items' => $items,
        ]);
    }

    public function bind(Request $request): RedirectResponse
    {
        $config = $this->manager->getOrCreatePrimaryConfig((int) auth('admin')->id());
        $data = $request->validate([
            'preset' => ['nullable', 'in:all_prefecture_cities,tier1_and_capitals,all_mainland_cities_and_counties'],
            'adcodes' => ['nullable', 'array'],
            'adcodes.*' => ['string', 'max:12'],
            'include_districts' => ['nullable', 'boolean'],
        ]);

        $result = $this->manager->bindRegions(
            $config,
            array_values(array_map('strval', (array) ($data['adcodes'] ?? []))),
            $data['preset'] ?? null,
            $request->boolean('include_districts'),
            (int) auth('admin')->id(),
        );

        $msg = sprintf(
            '城市绑定完成：新增 %d 个分站，跳过已绑定 %d 个%s。',
            $result['created'],
            $result['skipped'],
            $result['launched'] > 0 ? sprintf('，已立即上线 %d 个', $result['launched']) : ''
        );

        return redirect()
            ->route('admin.distribution.city-subsites.index')
            ->with('message', $msg);
    }

    public function rolloutNow(Request $request): RedirectResponse
    {
        $config = $this->manager->getOrCreatePrimaryConfig((int) auth('admin')->id());
        $action = (string) $request->input('action', 'launch_batch');

        if ($action === 'toggle_pause') {
            $config->forceFill(['rollout_paused' => ! $config->rollout_paused])->save();

            return back()->with('message', $config->rollout_paused ? '已暂停自动分批上线调度。' : '已恢复自动分批上线调度。');
        }

        $limit = $request->filled('limit') ? max(1, min(5000, $request->integer('limit'))) : (int) $config->daily_rollout_limit;
        if (! $config->enabled) {
            return back()->withErrors('请先在「分站规则设置」中启用泛解析城市分站，再执行上线操作。');
        }

        $result = $this->rollout->runScheduled((int) $config->id, $limit, (int) auth('admin')->id(), 'manual');

        return back()->with('message', sprintf('手动执行上线完成：本次共上线 %d 个城市分站。', $result['launched']));
    }

    public function batchAction(Request $request): RedirectResponse
    {
        $config = $this->manager->getOrCreatePrimaryConfig((int) auth('admin')->id());
        $data = $request->validate([
            'action' => ['required', 'in:launch,pause,offline,index,noindex,set_theme,remove'],
            'subsite_ids' => ['required', 'array', 'min:1'],
            'subsite_ids.*' => ['integer', 'min:1'],
            'theme_key' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            $affected = $this->manager->batchAction(
                $config,
                array_map('intval', $data['subsite_ids']),
                $data['action'],
                ['theme_key' => $data['theme_key'] ?? null],
            );
        } catch (DomainException $exception) {
            return back()->withErrors($exception->getMessage());
        }

        return back()->with('message', sprintf('批量操作已完成，共处理 %d 个城市分站。', $affected));
    }

    public function show(CitySubsite $citySubsite): View
    {
        $citySubsite->load(['config', 'region', 'region.province', 'region.city']);
        $recentArticles = $citySubsite->subsiteArticles()
            ->with('article:id,title,slug,status')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(15)
            ->get();

        $viewCount = Schema::hasTable('view_logs') && Schema::hasColumn('view_logs', 'city_subsite_id')
            ? DB::table('view_logs')->where('city_subsite_id', $citySubsite->id)->count()
            : 0;
        $leadCount = Schema::hasTable('lead_submissions') && Schema::hasColumn('lead_submissions', 'city_subsite_id')
            ? LeadSubmission::query()->where('city_subsite_id', $citySubsite->id)->count()
            : 0;

        return view('admin.distribution.city-subsites.show', [
            'pageTitle' => ($citySubsite->region?->name ?? $citySubsite->slug).'分站',
            'activeMenu' => 'distribution',
            'adminSiteName' => AdminWeb::siteName(),
            'subsite' => $citySubsite,
            'config' => $citySubsite->config,
            'availableThemes' => $this->themeCatalog->all(),
            'recentArticles' => $recentArticles,
            'viewCount' => $viewCount,
            'leadCount' => $leadCount,
        ]);
    }

    public function update(Request $request, CitySubsite $citySubsite): RedirectResponse
    {
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:63'],
            'custom_site_name' => ['nullable', 'string', 'max:120'],
            'custom_theme_key' => ['nullable', 'string', 'max:80'],
            'custom_seo_title' => ['nullable', 'string', 'max:255'],
            'custom_seo_description' => ['nullable', 'string', 'max:500'],
            'custom_seo_keywords' => ['nullable', 'string', 'max:500'],
            'intro_title' => ['nullable', 'string', 'max:200'],
            'intro_summary' => ['nullable', 'string', 'max:1000'],
            'intro_content' => ['nullable', 'string', 'max:30000'],
            'indexing_status' => ['required', 'in:index,noindex'],
        ]);

        try {
            $this->manager->updateSubsite($citySubsite, $data);
        } catch (DomainException $exception) {
            return back()->withInput()->withErrors($exception->getMessage());
        }

        return back()->with('message', '城市分站独立配置已保存。');
    }

    public function action(CitySubsite $citySubsite, string $action): RedirectResponse
    {
        $config = $citySubsite->config;
        if (! $config instanceof CitySubsiteConfig) {
            abort(404);
        }

        try {
            $this->manager->batchAction($config, [(int) $citySubsite->id], $action);
        } catch (DomainException $exception) {
            return back()->withErrors($exception->getMessage());
        }

        if ($action === 'remove') {
            return redirect()->route('admin.distribution.city-subsites.index')->with('message', '已移除该城市分站。');
        }

        return back()->with('message', '分站状态已更新。');
    }

    /**
     * @param  array<string,string>  $boundStatusByAdcode
     * @return array<string,mixed>
     */
    private function serializeRegion(ChinaRegion $region, array $boundStatusByAdcode): array
    {
        return [
            'adcode' => $region->adcode,
            'parent_adcode' => $region->parent_adcode,
            'province_adcode' => $region->province_adcode,
            'city_adcode' => $region->city_adcode,
            'level' => $region->level,
            'kind' => $region->kindLabel(),
            'name' => $region->name,
            'short_name' => $region->short_name,
            'province_short_name' => $region->province_short_name,
            'pinyin' => $region->pinyin,
            'default_slug' => $region->default_slug,
            'tier' => $region->tier,
            'is_hk_mo_tw' => $region->is_hk_mo_tw,
            'bound_status' => $boundStatusByAdcode[$region->adcode] ?? null,
        ];
    }
}
