<?php

namespace App\Services\CitySubsites;

use App\Models\ChinaRegion;
use App\Models\CitySubsite;
use App\Models\CitySubsiteConfig;
use App\Models\HostedSiteProfile;
use App\Services\Site\CitySubsiteResolver;
use App\Support\Site\ArticlePermalinkPattern;
use App\Support\Site\ArticlePermalinkPolicy;
use App\Support\Site\CitySubsiteHostPolicy;
use App\Support\Site\SiteSettingsBag;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class CitySubsiteManagerService
{
    public function __construct(
        private readonly ChinaRegionImportService $regionImporter,
        private readonly CitySubsiteResolver $resolver,
        private readonly CitySubsiteRolloutService $rollout,
    ) {}

    public function getOrCreatePrimaryConfig(?int $adminId = null): CitySubsiteConfig
    {
        $this->regionImporter->ensureSeeded();

        $config = CitySubsiteConfig::query()
            ->where('target_type', CitySubsiteConfig::TARGET_PRIMARY)
            ->orderBy('id')
            ->first();

        if ($config instanceof CitySubsiteConfig) {
            return $config;
        }

        $inferred = CitySubsiteHostPolicy::inferPrimaryRootDomain();
        $rootDomain = $inferred !== '' ? $inferred : 'example.com';

        return CitySubsiteConfig::query()->create([
            'name' => '主站全国城市分站',
            'target_type' => CitySubsiteConfig::TARGET_PRIMARY,
            'enabled' => false,
            'root_domain' => $rootDomain,
            'scheme' => str_starts_with((string) config('geoflow.site_url', config('app.url', '')), 'http://') ? 'http' : 'https',
            'reserved_subdomains' => ['www', 'admin', 'api', 'm', 'cdn', 'static'],
            'seo_rules' => CitySubsiteConfig::defaultSeoRules(),
            'url_rules' => CitySubsiteConfig::defaultUrlRules(),
            'interlink_rules' => CitySubsiteConfig::defaultInterlinkRules(),
            'city_intro_template' => CitySubsiteConfig::defaultCityIntroTemplate(),
            'created_by_admin_id' => $adminId,
        ]);
    }

    /** @param array<string,mixed> $data */
    public function updateConfig(CitySubsiteConfig $config, array $data): CitySubsiteConfig
    {
        $rootDomain = CitySubsiteHostPolicy::normalizeRootDomain((string) ($data['root_domain'] ?? $config->root_domain));
        if ($rootDomain === '') {
            throw new DomainException('请输入有效的泛解析根域名（例如 example.com，无需包含协议或 *. 前缀）。');
        }

        $existingOther = CitySubsiteConfig::query()
            ->where('root_domain', $rootDomain)
            ->whereKeyNot($config->id)
            ->exists();
        if ($existingOther) {
            throw new DomainException('该泛解析根域名已被其他分站配置占用。');
        }

        $reserved = $this->parseReservedSubdomains($data['reserved_subdomains'] ?? $config->resolvedReservedSubdomains());

        $seoRules = array_replace(
            $config->resolvedSeoRules(),
            array_intersect_key((array) ($data['seo_rules'] ?? []), CitySubsiteConfig::defaultSeoRules())
        );
        $urlRules = $config->resolvedUrlRules();
        if (is_array($data['url_rules'] ?? null)) {
            $inputUrl = $data['url_rules'];
            $urlRules['permalink_mode'] = in_array($inputUrl['permalink_mode'] ?? '', ['inherit_primary', 'custom'], true)
                ? $inputUrl['permalink_mode']
                : $urlRules['permalink_mode'];
            $urlRules['topics_enabled'] = (bool) ($inputUrl['topics_enabled'] ?? $urlRules['topics_enabled']);
            $urlRules['topic_channel_name'] = trim((string) ($inputUrl['topic_channel_name'] ?? $urlRules['topic_channel_name'])) ?: '专题';
            if ($urlRules['permalink_mode'] === 'custom' && ! empty($inputUrl['permalink_pattern'])) {
                $compiled = ArticlePermalinkPattern::compile((string) $inputUrl['permalink_pattern']);
                $currentPolicy = ArticlePermalinkPolicy::fromRaw($urlRules['article_permalink_policy'] ?? null);
                if ($currentPolicy->currentPattern !== $compiled->pattern()) {
                    $urlRules['article_permalink_policy'] = $currentPolicy->activate($compiled->pattern())->toArray();
                }
            }
        }

        $interlinkRules = $config->resolvedInterlinkRules();
        if (is_array($data['interlink_rules'] ?? null)) {
            $in = $data['interlink_rules'];
            $interlinkRules['enable_city_matrix'] = (bool) ($in['enable_city_matrix'] ?? false);
            $interlinkRules['matrix_strategy'] = in_array($in['matrix_strategy'] ?? '', ['same_province', 'parent_and_children', 'hot_cities', 'mixed'], true)
                ? $in['matrix_strategy']
                : 'mixed';
            $interlinkRules['matrix_max_links'] = max(0, min(30, (int) ($in['matrix_max_links'] ?? 12)));
            $interlinkRules['matrix_rotation'] = in_array($in['matrix_rotation'] ?? '', ['deterministic_hash', 'fixed_tier'], true)
                ? $in['matrix_rotation']
                : 'deterministic_hash';
            $interlinkRules['link_back_to_primary'] = (bool) ($in['link_back_to_primary'] ?? false);
            $interlinkRules['primary_city_directory_enabled'] = (bool) ($in['primary_city_directory_enabled'] ?? false);
            $interlinkRules['article_link_pool_scope'] = in_array($in['article_link_pool_scope'] ?? '', ['current_subsite', 'same_province', 'global_pool', 'disabled'], true)
                ? $in['article_link_pool_scope']
                : 'current_subsite';
        }

        $introTemplate = $config->resolvedCityIntroTemplate();
        if (is_array($data['city_intro_template'] ?? null)) {
            foreach (['title_template', 'summary_template', 'body_template', 'contact_email'] as $field) {
                if (array_key_exists($field, $data['city_intro_template'])) {
                    $introTemplate[$field] = trim((string) $data['city_intro_template'][$field]);
                }
            }
        }

        $rolloutMode = in_array($data['rollout_mode'] ?? '', [
            CitySubsiteConfig::ROLLOUT_IMMEDIATE,
            CitySubsiteConfig::ROLLOUT_DAILY_BATCH,
            CitySubsiteConfig::ROLLOUT_MANUAL,
        ], true) ? (string) $data['rollout_mode'] : $config->rollout_mode;

        $rolloutOrder = in_array($data['rollout_order'] ?? '', CitySubsiteConfig::ROLLOUT_ORDERS, true)
            ? (string) $data['rollout_order']
            : $config->rollout_order;

        $themeMode = in_array($data['theme_mode'] ?? '', [
            CitySubsiteConfig::THEME_INHERIT_PRIMARY,
            CitySubsiteConfig::THEME_CUSTOM,
        ], true) ? (string) $data['theme_mode'] : $config->theme_mode;

        $domainChanged = $config->root_domain !== $rootDomain;
        $rolloutChanged = $config->rollout_mode !== $rolloutMode
            || (int) $config->daily_rollout_limit !== max(1, (int) ($data['daily_rollout_limit'] ?? $config->daily_rollout_limit))
            || $config->rollout_order !== $rolloutOrder;

        $updated = DB::transaction(function () use (
            $config, $data, $rootDomain, $reserved, $seoRules, $urlRules,
            $interlinkRules, $introTemplate, $rolloutMode, $rolloutOrder, $themeMode, $domainChanged
        ): CitySubsiteConfig {
            $locked = CitySubsiteConfig::query()->whereKey($config->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill([
                'name' => trim((string) ($data['name'] ?? $locked->name)) ?: '主站全国城市分站',
                'enabled' => (bool) ($data['enabled'] ?? $locked->enabled),
                'root_domain' => $rootDomain,
                'scheme' => ($data['scheme'] ?? $locked->scheme) === 'http' ? 'http' : 'https',
                'reserved_subdomains' => $reserved,
                'rollout_mode' => $rolloutMode,
                'daily_rollout_limit' => max(1, min(5000, (int) ($data['daily_rollout_limit'] ?? $locked->daily_rollout_limit))),
                'rollout_order' => $rolloutOrder,
                'rollout_time_window' => $this->normalizeTimeWindow((string) ($data['rollout_time_window'] ?? $locked->rollout_time_window)),
                'rollout_paused' => (bool) ($data['rollout_paused'] ?? $locked->rollout_paused),
                'indexing_gate_enabled' => (bool) ($data['indexing_gate_enabled'] ?? $locked->indexing_gate_enabled),
                'min_articles_before_index' => max(1, min(500, (int) ($data['min_articles_before_index'] ?? $locked->min_articles_before_index))),
                'theme_mode' => $themeMode,
                'template_key' => $themeMode === CitySubsiteConfig::THEME_CUSTOM
                    ? (trim((string) ($data['template_key'] ?? '')) ?: null)
                    : null,
                'seo_rules' => $seoRules,
                'url_rules' => $urlRules,
                'interlink_rules' => $interlinkRules,
                'city_intro_template' => $introTemplate,
                'settings_version' => (int) $locked->settings_version + 1,
            ])->save();

            if ($domainChanged) {
                CitySubsite::query()
                    ->where('config_id', $locked->id)
                    ->orderBy('id')
                    ->chunkById(200, function ($subsites) use ($rootDomain): void {
                        foreach ($subsites as $subsite) {
                            $newHostname = $subsite->slug.'.'.$rootDomain;
                            $this->assertHostnameAvailable($newHostname, (int) $subsite->id);
                            $subsite->forceFill([
                                'hostname' => $newHostname,
                                'version' => (int) $subsite->version + 1,
                            ])->save();
                        }
                    });
            }

            return $locked->fresh();
        });

        if ($rolloutChanged) {
            $this->rollout->recalculateScheduleDates($updated);
        }

        if ($updated->enabled && $updated->rollout_mode === CitySubsiteConfig::ROLLOUT_IMMEDIATE && ! $updated->rollout_paused) {
            $this->rollout->runScheduled((int) $updated->id, null, null, 'config_immediate');
        }

        $this->resolver->invalidate();
        SiteSettingsBag::forget();

        return $updated;
    }

    /**
     * Bind selected region adcodes (or a preset) into city_subsites.
     *
     * @param  list<string>  $adcodes
     * @return array{created:int,skipped:int,launched:int,conflicts:list<string>}
     */
    public function bindRegions(
        CitySubsiteConfig $config,
        array $adcodes = [],
        ?string $preset = null,
        bool $includeDistrictsForSelectedProvinces = false,
        ?int $adminId = null,
    ): array {
        $this->regionImporter->ensureSeeded();

        $regions = $this->resolveRegionsForBinding($adcodes, $preset, $includeDistrictsForSelectedProvinces);
        if ($regions->isEmpty()) {
            return ['created' => 0, 'skipped' => 0, 'launched' => 0, 'conflicts' => []];
        }

        $reserved = $config->resolvedReservedSubdomains();
        $rootDomain = $config->root_domain;
        $existingAdcodes = CitySubsite::query()
            ->where('config_id', $config->id)
            ->pluck('region_adcode')
            ->flip()
            ->all();
        $existingHostnames = CitySubsite::query()->pluck('hostname')->flip()->all();
        $hostedHostnames = Schema::hasTable('hosted_site_profiles')
            ? HostedSiteProfile::query()->pluck('hostname')->flip()->all()
            : [];
        $primaryHosts = array_flip(array_map('strtolower', (array) config('geoflow.hosted_sites.primary_hosts', [])));

        $now = now();
        $immediateLaunch = $config->enabled
            && $config->rollout_mode === CitySubsiteConfig::ROLLOUT_IMMEDIATE
            && ! $config->rollout_paused;
        $initialStatus = $immediateLaunch
            ? ($config->indexing_gate_enabled ? CitySubsite::STATUS_WARMING : CitySubsite::STATUS_ONLINE)
            : CitySubsite::STATUS_PLANNED;
        $initialIndexing = $initialStatus === CitySubsite::STATUS_ONLINE
            ? CitySubsite::INDEXING_INDEX
            : CitySubsite::INDEXING_NOINDEX;

        $toInsert = [];
        $skipped = 0;
        $conflicts = [];

        foreach ($regions as $region) {
            $adcode = (string) $region->adcode;
            if (isset($existingAdcodes[$adcode])) {
                $skipped++;

                continue;
            }

            $slug = strtolower(trim((string) $region->default_slug));
            if (! CitySubsiteHostPolicy::isValidSlug($slug) || CitySubsiteHostPolicy::isReservedSlug($slug, $reserved)) {
                $slug = 'c'.$adcode;
            }

            $hostname = $slug.'.'.$rootDomain;
            if (isset($existingHostnames[$hostname]) || isset($hostedHostnames[$hostname]) || isset($primaryHosts[$hostname])) {
                $altSlug = 'c'.$adcode;
                $altHostname = $altSlug.'.'.$rootDomain;
                if (isset($existingHostnames[$altHostname]) || isset($hostedHostnames[$altHostname]) || isset($primaryHosts[$altHostname])) {
                    $conflicts[] = $region->name.' ('.$hostname.')';

                    continue;
                }
                $slug = $altSlug;
                $hostname = $altHostname;
            }

            $existingAdcodes[$adcode] = true;
            $existingHostnames[$hostname] = true;

            $toInsert[] = [
                'config_id' => (int) $config->id,
                'region_adcode' => $adcode,
                'slug' => $slug,
                'hostname' => $hostname,
                'status' => $initialStatus,
                'indexing_status' => $initialIndexing,
                'scheduled_launch_date' => $immediateLaunch ? $now->toDateString() : null,
                'launched_at' => $immediateLaunch ? $now : null,
                'intro_source' => 'template',
                'article_count' => 0,
                'topic_count' => 0,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($toInsert !== []) {
            DB::transaction(function () use ($toInsert): void {
                foreach (array_chunk($toInsert, 300) as $chunk) {
                    CitySubsite::query()->insert($chunk);
                }
            });
        }

        if (! $immediateLaunch && $toInsert !== []) {
            $this->rollout->recalculateScheduleDates($config);
        }

        if ($immediateLaunch && $toInsert !== []) {
            $config->rolloutLogs()->create([
                'trigger' => 'bind_immediate',
                'admin_id' => $adminId,
                'requested_count' => count($toInsert),
                'launched_count' => count($toInsert),
                'launched_subsite_ids' => [],
                'status' => 'completed',
                'message' => sprintf('绑定并立即上线 %d 个城市分站。', count($toInsert)),
            ]);
        }

        $this->resolver->invalidate();

        return [
            'created' => count($toInsert),
            'skipped' => $skipped,
            'launched' => $immediateLaunch ? count($toInsert) : 0,
            'conflicts' => $conflicts,
        ];
    }

    /** @param array<string,mixed> $data */
    public function updateSubsite(CitySubsite $subsite, array $data): CitySubsite
    {
        $subsite->loadMissing('config');
        $config = $subsite->config;
        if (! $config instanceof CitySubsiteConfig) {
            throw new DomainException('分站主配置缺失。');
        }

        $slug = strtolower(trim((string) ($data['slug'] ?? $subsite->slug)));
        if (! CitySubsiteHostPolicy::isValidSlug($slug)) {
            throw new DomainException('子域名前缀仅允许小写字母、数字与短横线，且首尾需为字母或数字。');
        }
        if (CitySubsiteHostPolicy::isReservedSlug($slug, $config->resolvedReservedSubdomains())) {
            throw new DomainException('该子域名前缀属于保留词，禁止使用。');
        }

        $hostname = $slug.'.'.$config->root_domain;
        $this->assertHostnameAvailable($hostname, (int) $subsite->id);

        $oldHostname = (string) $subsite->hostname;
        $introContent = array_key_exists('intro_content', $data) ? trim((string) $data['intro_content']) : $subsite->intro_content;
        $introTitle = array_key_exists('intro_title', $data) ? trim((string) $data['intro_title']) : $subsite->intro_title;
        $introSummary = array_key_exists('intro_summary', $data) ? trim((string) $data['intro_summary']) : $subsite->intro_summary;

        $introSource = $subsite->intro_source;
        if (filled($introContent) || filled($introTitle) || filled($introSummary)) {
            $introSource = (string) ($data['intro_source'] ?? 'manual');
        } else {
            $introSource = 'template';
        }

        $subsite->forceFill([
            'slug' => $slug,
            'hostname' => $hostname,
            'custom_site_name' => filled($data['custom_site_name'] ?? null) ? trim((string) $data['custom_site_name']) : null,
            'custom_theme_key' => filled($data['custom_theme_key'] ?? null) ? trim((string) $data['custom_theme_key']) : null,
            'custom_seo_title' => filled($data['custom_seo_title'] ?? null) ? trim((string) $data['custom_seo_title']) : null,
            'custom_seo_description' => filled($data['custom_seo_description'] ?? null) ? trim((string) $data['custom_seo_description']) : null,
            'custom_seo_keywords' => filled($data['custom_seo_keywords'] ?? null) ? trim((string) $data['custom_seo_keywords']) : null,
            'intro_title' => filled($introTitle) ? $introTitle : null,
            'intro_summary' => filled($introSummary) ? $introSummary : null,
            'intro_content' => filled($introContent) ? $introContent : null,
            'intro_source' => $introSource,
            'indexing_status' => in_array($data['indexing_status'] ?? '', [CitySubsite::INDEXING_INDEX, CitySubsite::INDEXING_NOINDEX], true)
                ? (string) $data['indexing_status']
                : $subsite->indexing_status,
            'version' => (int) $subsite->version + 1,
        ])->save();

        $this->resolver->invalidate($oldHostname);
        if ($oldHostname !== $hostname) {
            $this->resolver->invalidate($hostname);
        }

        return $subsite->fresh(['config', 'region']);
    }

    /**
     * @param  list<int>  $subsiteIds
     * @param  array<string,mixed>  $payload
     */
    public function batchAction(CitySubsiteConfig $config, array $subsiteIds, string $action, array $payload = []): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $subsiteIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return 0;
        }

        $query = CitySubsite::query()->where('config_id', $config->id)->whereIn('id', $ids);
        $now = now();
        $affected = match ($action) {
            'launch' => $query->update([
                'status' => CitySubsite::STATUS_ONLINE,
                'indexing_status' => CitySubsite::INDEXING_INDEX,
                'launched_at' => DB::raw("COALESCE(launched_at, '".$now->toDateTimeString()."')"),
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]),
            'pause' => $query->update([
                'status' => CitySubsite::STATUS_PAUSED,
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]),
            'offline' => $query->update([
                'status' => CitySubsite::STATUS_OFFLINE,
                'indexing_status' => CitySubsite::INDEXING_NOINDEX,
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]),
            'index' => $query->update([
                'indexing_status' => CitySubsite::INDEXING_INDEX,
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]),
            'noindex' => $query->update([
                'indexing_status' => CitySubsite::INDEXING_NOINDEX,
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]),
            'set_theme' => $query->update([
                'custom_theme_key' => filled($payload['theme_key'] ?? null) ? trim((string) $payload['theme_key']) : null,
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]),
            'remove' => $query->delete(),
            default => throw new DomainException('不支持的批量操作：'.$action),
        };

        $this->resolver->invalidate();

        return (int) $affected;
    }

    /**
     * Probe wildcard DNS resolution for the configured root domain.
     *
     * @return array{ok:bool,root_domain:string,checked_at:string,probes:list<array{hostname:string,resolved:bool,records:list<string>}>,message:string}
     */
    public function checkWildcardDns(CitySubsiteConfig $config, ?string $sampleSlug = null): array
    {
        $rootDomain = $config->root_domain;
        $normalizedSample = $sampleSlug !== null ? strtolower(trim($sampleSlug)) : '';
        if ($normalizedSample === '' || ! CitySubsiteHostPolicy::isValidSlug($normalizedSample)) {
            $normalizedSample = 'beijing';
        }
        $slugs = [
            $normalizedSample,
            'gf-probe-'.substr(bin2hex(random_bytes(4)), 0, 8),
        ];

        $probes = [];
        $allResolved = true;
        foreach ($slugs as $slug) {
            $hostname = $slug.'.'.$rootDomain;
            $records = $this->resolveDnsRecords($hostname);
            $resolved = $records !== [];
            if (! $resolved) {
                $allResolved = false;
            }
            $probes[] = [
                'hostname' => $hostname,
                'resolved' => $resolved,
                'records' => $records,
            ];
        }

        $result = [
            'ok' => $allResolved,
            'root_domain' => $rootDomain,
            'checked_at' => now()->toIso8601String(),
            'probes' => $probes,
            'message' => $allResolved
                ? '泛解析 DNS 检测通过：测试二级域名已返回有效 A/AAAA/CNAME 记录。请确保 Nginx / 反向代理与泛域名 SSL 证书已放行 *.'.$rootDomain.'。'
                : '暂未检测到 *.'.$rootDomain.' 的有效泛解析 DNS 记录。请在域名解析商处添加主机记录为 * 的 A 或 CNAME 记录后重试。',
        ];

        $config->forceFill([
            'wildcard_verified_at' => $allResolved ? now() : $config->wildcard_verified_at,
            'wildcard_check_result' => $result,
        ])->save();

        return $result;
    }

    /** @return list<string> */
    private function resolveDnsRecords(string $hostname): array
    {
        try {
            $records = @dns_get_record($hostname, DNS_A + DNS_AAAA + DNS_CNAME);
            if (! is_array($records)) {
                return [];
            }

            $out = [];
            foreach ($records as $rec) {
                $value = (string) ($rec['ip'] ?? $rec['ipv6'] ?? $rec['target'] ?? '');
                if ($value !== '') {
                    $out[] = strtoupper((string) ($rec['type'] ?? 'A')).': '.$value;
                }
            }

            return array_values(array_unique($out));
        } catch (Throwable) {
            return [];
        }
    }

    /** @param list<string> $adcodes */
    private function resolveRegionsForBinding(
        array $adcodes,
        ?string $preset,
        bool $includeDistrictsForSelectedProvinces,
    ) {
        if ($preset === 'all_prefecture_cities') {
            return ChinaRegion::query()
                ->enabled()
                ->where('level', ChinaRegion::LEVEL_CITY)
                ->where('is_hk_mo_tw', false)
                ->orderBy('tier')
                ->orderBy('sort_order')
                ->get();
        }

        if ($preset === 'tier1_and_capitals') {
            return ChinaRegion::query()
                ->enabled()
                ->where('level', ChinaRegion::LEVEL_CITY)
                ->where('is_hk_mo_tw', false)
                ->where('tier', '<=', 2)
                ->orderBy('tier')
                ->orderBy('sort_order')
                ->get();
        }

        if ($preset === 'all_mainland_cities_and_counties') {
            return ChinaRegion::query()
                ->selectableSubsiteNodes()
                ->where('is_hk_mo_tw', false)
                ->orderBy('level')
                ->orderBy('tier')
                ->orderBy('sort_order')
                ->get();
        }

        $cleanCodes = array_values(array_unique(array_filter(array_map('trim', $adcodes))));
        if ($cleanCodes === []) {
            return collect();
        }

        $selected = ChinaRegion::query()
            ->enabled()
            ->whereIn('adcode', $cleanCodes)
            ->get();

        $provinceCodes = $selected->where('level', ChinaRegion::LEVEL_PROVINCE)->pluck('adcode')->all();
        $directSelectable = $selected->whereIn('level', [ChinaRegion::LEVEL_CITY, ChinaRegion::LEVEL_DISTRICT])->keyBy('adcode');

        if ($provinceCodes !== []) {
            $expanded = ChinaRegion::query()
                ->enabled()
                ->whereIn('province_adcode', $provinceCodes)
                ->whereIn('level', $includeDistrictsForSelectedProvinces
                    ? [ChinaRegion::LEVEL_CITY, ChinaRegion::LEVEL_DISTRICT]
                    : [ChinaRegion::LEVEL_CITY])
                ->orderBy('level')
                ->orderBy('tier')
                ->orderBy('sort_order')
                ->get();
            foreach ($expanded as $row) {
                $directSelectable->put($row->adcode, $row);
            }
        }

        return $directSelectable->values();
    }

    private function assertHostnameAvailable(string $hostname, ?int $ignoreSubsiteId = null): void
    {
        $primaryHosts = array_map('strtolower', (array) config('geoflow.hosted_sites.primary_hosts', []));
        if (in_array($hostname, $primaryHosts, true)) {
            throw new DomainException('域名 '.$hostname.' 与主站域名冲突。');
        }

        if (Schema::hasTable('hosted_site_profiles')
            && HostedSiteProfile::query()->where('hostname', $hostname)->exists()) {
            throw new DomainException('域名 '.$hostname.' 已被托管渠道站点占用。');
        }

        $exists = CitySubsite::query()
            ->where('hostname', $hostname)
            ->when($ignoreSubsiteId !== null, fn ($q) => $q->whereKeyNot($ignoreSubsiteId))
            ->exists();
        if ($exists) {
            throw new DomainException('域名 '.$hostname.' 已被其他城市分站占用。');
        }
    }

    /** @return list<string> */
    private function parseReservedSubdomains(mixed $raw): array
    {
        $items = is_array($raw)
            ? $raw
            : (preg_split('/[\s,，;；]+/', (string) $raw) ?: []);

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $v): string => strtolower(trim((string) $v)),
            $items
        ))));
    }

    private function normalizeTimeWindow(string $value): string
    {
        $value = trim($value);

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', $value) === 1
            ? $value
            : '09:00-22:00';
    }
}
