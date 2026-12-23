<?php

namespace App\Services\AiWorkspace\Harness;

use App\Data\Admin\ProjectScope;
use App\Models\Admin;
use App\Models\ArticleDistribution;
use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Models\DistributionChannel;
use App\Models\HostedSiteProfile;
use App\Models\LeadForm;
use App\Models\LeadSubmission;
use App\Models\ManualPublication;
use App\Models\SiteSetting;
use App\Services\Admin\AdminAuthorizationService;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\CitySubsites\CitySubsiteAccess;
use App\Services\CitySubsites\CitySubsiteManagerService;
use App\Services\GeoFlow\ArticleAiQualityReleaseLedger;
use App\Services\GeoFlow\DistributionChannelOperationLeaseService;
use App\Services\GeoFlow\DistributionOrchestrator;
use App\Services\GeoFlow\ManualPublicationService;
use App\Services\HostedSites\HostedSiteLifecycleService;
use App\Services\Site\LinkPoolSiteService;
use App\Services\Site\SiteAppearanceService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 3 能力处理器：
 * 覆盖 geoflow_subsite_contents / geoflow_distribution / geoflow_subsites_hosted /
 * geoflow_manual_pub / geoflow_link_pool / geoflow_leads / geoflow_site_themes。
 */
final readonly class Phase3DistributionSiteCapabilities
{
    public function __construct(
        private AdminAuthorizationService $authorization,
        private ProjectScopedQueryService $scopedQuery,
        private DistributionOrchestrator $distributionOrchestrator,
        private DistributionChannelOperationLeaseService $channelLease,
        private CitySubsiteManagerService $citySubsites,
        private HostedSiteLifecycleService $hostedSites,
        private ManualPublicationService $manualPublications,
        private LinkPoolSiteService $linkPoolSite,
        private SiteAppearanceService $siteAppearance,
        private AiButlerAttachmentService $attachments,
        private CitySubsiteAccess $citySubsiteAccess,
    ) {}

    public function supports(string $tool): bool
    {
        return in_array($tool, [
            'geoflow_subsite_contents',
            'geoflow_distribution',
            'geoflow_subsites_hosted',
            'geoflow_manual_pub',
            'geoflow_link_pool',
            'geoflow_leads',
            'geoflow_site_themes',
        ], true);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function invoke(
        Admin $admin,
        ProjectScope $projectScope,
        string $tool,
        string $action,
        array $arguments = [],
        ?string $conversationId = null,
    ): array {
        return match ($tool) {
            'geoflow_subsite_contents' => $this->handleSubsiteContents($admin, $projectScope, $action, $arguments),
            'geoflow_distribution' => $this->handleDistribution($admin, $action, $arguments),
            'geoflow_subsites_hosted' => $this->handleSubsitesHosted($admin, $action, $arguments),
            'geoflow_manual_pub' => $this->handleManualPub($admin, $action, $arguments),
            'geoflow_link_pool' => $this->handleLinkPool($admin, $action, $arguments),
            'geoflow_leads' => $this->handleLeads($admin, $projectScope, $action, $arguments, $conversationId),
            'geoflow_site_themes' => $this->handleSiteThemes($admin, $action, $arguments),
            default => throw new InvalidArgumentException("Unsupported Phase 3 tool: {$tool}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleSubsiteContents(Admin $admin, ProjectScope $projectScope, string $action, array $arguments): array
    {
        return match ($action) {
            'list_articles' => (function () use ($admin, $projectScope, $arguments): array {
                $this->requirePermission($admin, 'articles.view');
                if (! Schema::hasTable('city_subsite_articles')) {
                    return ['ok' => true, 'tool' => 'geoflow_subsite_contents', 'action' => 'list_articles', 'untrusted_external' => true, 'data' => ['items' => []]];
                }
                $limit = max(1, min(50, (int) ($arguments['limit'] ?? 20)));
                $query = CitySubsiteArticle::query()->select([
                    'id', 'city_subsite_id', 'article_id', 'status', 'custom_title', 'published_at', 'updated_at',
                ]);
                if ($projectScope->shouldFilterQueries()) {
                    $query->whereHas('article', function ($articleQuery) use ($projectScope): void {
                        $this->scopedQuery->applyArticlesScope($articleQuery, $projectScope);
                    });
                }
                if (isset($arguments['city_subsite_id']) && is_numeric($arguments['city_subsite_id'])) {
                    $query->where('city_subsite_id', (int) $arguments['city_subsite_id']);
                }
                if (isset($arguments['status']) && is_string($arguments['status']) && $arguments['status'] !== '') {
                    $query->where('status', $arguments['status']);
                }

                return [
                    'ok' => true,
                    'tool' => 'geoflow_subsite_contents',
                    'action' => 'list_articles',
                    'untrusted_external' => true,
                    'data' => ['items' => $query->latest('id')->limit($limit)->get()->toArray()],
                ];
            })(),
            'update_article_override' => (function () use ($admin, $projectScope, $arguments): array {
                $this->requirePermission($admin, 'articles.manage');
                $query = CitySubsiteArticle::query()->whereKey((int) ($arguments['subsite_article_id'] ?? 0));
                if ($projectScope->shouldFilterQueries()) {
                    $query->whereHas('article', function ($articleQuery) use ($projectScope): void {
                        $this->scopedQuery->applyArticlesScope($articleQuery, $projectScope);
                    });
                }
                $row = $query->first();
                if (! $row instanceof CitySubsiteArticle) {
                    throw new HttpException(404, '未找到目标分站文章或无权操作该项目下的内容。');
                }
                if (isset($arguments['status']) && is_string($arguments['status']) && ! in_array($arguments['status'], ['draft', 'published', 'hidden'], true)) {
                    throw new InvalidArgumentException('Subsite article status must be draft, published, or hidden.');
                }
                $updates = array_filter([
                    'custom_title' => array_key_exists('custom_title', $arguments) ? (string) $arguments['custom_title'] : null,
                    'custom_excerpt' => array_key_exists('custom_excerpt', $arguments) ? (string) $arguments['custom_excerpt'] : null,
                    'custom_keywords' => array_key_exists('custom_keywords', $arguments) ? (string) $arguments['custom_keywords'] : null,
                    'custom_meta_description' => array_key_exists('custom_meta_description', $arguments) ? (string) $arguments['custom_meta_description'] : null,
                    'status' => isset($arguments['status']) && is_string($arguments['status']) ? $arguments['status'] : null,
                ], static fn (mixed $v): bool => $v !== null);
                DB::transaction(static function () use ($row, $updates): void {
                    if (($updates['status'] ?? null) === CitySubsiteArticle::STATUS_PUBLISHED
                        && app(ArticleAiQualityReleaseLedger::class)->barsCitySubsiteDisplay($row)) {
                        throw new AuthorizationException(__('article_quality_flow.errors.refused_forbidden'));
                    }
                    $row->forceFill($updates)->save();
                });

                return [
                    'ok' => true,
                    'tool' => 'geoflow_subsite_contents',
                    'action' => 'update_article_override',
                    'untrusted_external' => false,
                    'data' => ['subsite_article' => $row->fresh()?->toArray()],
                ];
            })(),
            'update_city_intro' => (function () use ($admin, $projectScope, $arguments): array {
                $this->requirePermission($admin, 'articles.manage');
                if (! $admin->canManageProtectedWorkflows() && ! $projectScope->includesPrimarySite) {
                    throw new AuthorizationException('No permission to update primary-site city subsite intro.');
                }
                $subsites = CitySubsite::query();
                if (! $admin->canManageProtectedWorkflows()) {
                    $this->citySubsiteAccess->limitSubsites($subsites, $projectScope);
                }
                $subsite = $subsites->findOrFail((int) ($arguments['city_subsite_id'] ?? 0));
                $updates = array_filter([
                    'intro_title' => array_key_exists('intro_title', $arguments) ? (string) $arguments['intro_title'] : null,
                    'custom_seo_title' => array_key_exists('custom_seo_title', $arguments) ? (string) $arguments['custom_seo_title'] : null,
                    'custom_seo_description' => array_key_exists('custom_seo_description', $arguments) ? (string) $arguments['custom_seo_description'] : null,
                ], static fn (mixed $v): bool => $v !== null);
                $subsite->forceFill($updates)->save();

                return [
                    'ok' => true,
                    'tool' => 'geoflow_subsite_contents',
                    'action' => 'update_city_intro',
                    'untrusted_external' => false,
                    'data' => ['subsite' => $subsite->fresh()?->toArray()],
                ];
            })(),
            default => throw new InvalidArgumentException("Unsupported geoflow_subsite_contents action: {$action}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleDistribution(Admin $admin, string $action, array $arguments): array
    {
        $this->requireSuperAdmin($admin, 'distribution.manage');

        return match ($action) {
            'list_channels' => [
                'ok' => true,
                'tool' => 'geoflow_distribution',
                'action' => 'list_channels',
                'untrusted_external' => false,
                'data' => [
                    'channels' => DistributionChannel::query()
                        ->select(['id', 'name', 'domain', 'channel_type', 'status', 'last_health_status', 'last_health_checked_at'])
                        ->orderBy('id')
                        ->limit(100)
                        ->get()
                        ->toArray(),
                ],
            ],
            'channel_detail' => (function () use ($arguments): array {
                $channel = DistributionChannel::query()->findOrFail((int) ($arguments['channel_id'] ?? 0));

                return [
                    'ok' => true,
                    'tool' => 'geoflow_distribution',
                    'action' => 'channel_detail',
                    'untrusted_external' => false,
                    'data' => [
                        'channel' => $channel->only([
                            'id', 'name', 'domain', 'endpoint_url', 'channel_type', 'front_mode',
                            'template_key', 'status', 'description', 'last_health_status', 'last_health_checked_at', 'last_error_message',
                        ]),
                    ],
                ];
            })(),
            'health_check' => (function () use ($arguments): array {
                $channel = DistributionChannel::query()->findOrFail((int) ($arguments['channel_id'] ?? 0));

                return [
                    'ok' => true,
                    'tool' => 'geoflow_distribution',
                    'action' => 'health_check',
                    'untrusted_external' => true,
                    'data' => $this->distributionOrchestrator->healthCheck($channel),
                ];
            })(),
            'toggle_channel_status' => (function () use ($arguments): array {
                $channel = DistributionChannel::query()->findOrFail((int) ($arguments['channel_id'] ?? 0));
                $targetStatus = (string) ($arguments['status'] ?? 'paused');
                if (! in_array($targetStatus, ['active', 'paused'], true)) {
                    throw new InvalidArgumentException('Target channel status must be active or paused.');
                }
                $this->channelLease->run($channel, 'ai_butler_toggle_status', function () use ($channel, $targetStatus): void {
                    $channel->forceFill(['status' => $targetStatus])->save();
                });

                return [
                    'ok' => true,
                    'tool' => 'geoflow_distribution',
                    'action' => 'toggle_channel_status',
                    'untrusted_external' => false,
                    'data' => ['channel_id' => (int) $channel->getKey(), 'status' => $targetStatus],
                ];
            })(),
            'list_distributions' => (function () use ($arguments): array {
                $limit = max(1, min(50, (int) ($arguments['limit'] ?? 20)));
                $query = ArticleDistribution::query()
                    ->select(['id', 'article_id', 'distribution_channel_id', 'status', 'attempt_count', 'remote_url', 'last_error_message', 'updated_at']);
                if (isset($arguments['status']) && is_string($arguments['status']) && $arguments['status'] !== '') {
                    $query->where('status', $arguments['status']);
                }
                if (isset($arguments['channel_id']) && is_numeric($arguments['channel_id'])) {
                    $query->where('distribution_channel_id', (int) $arguments['channel_id']);
                }

                return [
                    'ok' => true,
                    'tool' => 'geoflow_distribution',
                    'action' => 'list_distributions',
                    'untrusted_external' => false,
                    'data' => ['items' => $query->latest('id')->limit($limit)->get()->toArray()],
                ];
            })(),
            'retry_distribution' => (function () use ($arguments): array {
                $distributionId = (int) ($arguments['distribution_id'] ?? 0);
                $retried = $this->distributionOrchestrator->retryUndispatched($distributionId);

                return [
                    'ok' => true,
                    'tool' => 'geoflow_distribution',
                    'action' => 'retry_distribution',
                    'untrusted_external' => false,
                    'data' => ['distribution_id' => $distributionId, 'retried' => $retried],
                ];
            })(),
            default => throw new InvalidArgumentException("Unsupported geoflow_distribution action: {$action}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleSubsitesHosted(Admin $admin, string $action, array $arguments): array
    {
        if ($action === 'list_regions') {
            if (! Schema::hasTable('china_regions')) {
                return ['ok' => true, 'tool' => 'geoflow_subsites_hosted', 'action' => 'list_regions', 'untrusted_external' => false, 'data' => ['regions' => []]];
            }
            $query = DB::table('china_regions')->select(['adcode', 'name', 'level', 'parent_adcode']);
            if (isset($arguments['keyword']) && is_string($arguments['keyword']) && trim($arguments['keyword']) !== '') {
                $query->where('name', 'like', '%'.trim($arguments['keyword']).'%');
            }
            if (isset($arguments['level']) && is_numeric($arguments['level'])) {
                $query->where('level', (int) $arguments['level']);
            }

            return [
                'ok' => true,
                'tool' => 'geoflow_subsites_hosted',
                'action' => 'list_regions',
                'untrusted_external' => false,
                'data' => ['regions' => $query->limit(50)->get()->all()],
            ];
        }

        $this->requireSuperAdmin($admin, 'distribution.manage');

        return match ($action) {
            'list_subsites' => (function () use ($arguments): array {
                $limit = max(1, min(100, (int) ($arguments['limit'] ?? 50)));
                $query = CitySubsite::query()->select([
                    'id', 'region_adcode', 'slug', 'hostname', 'status', 'indexing_status', 'launched_at',
                ]);
                if (isset($arguments['status']) && is_string($arguments['status']) && $arguments['status'] !== '') {
                    $query->where('status', $arguments['status']);
                }

                return [
                    'ok' => true,
                    'tool' => 'geoflow_subsites_hosted',
                    'action' => 'list_subsites',
                    'untrusted_external' => false,
                    'data' => ['subsites' => $query->orderBy('id')->limit($limit)->get()->toArray()],
                ];
            })(),
            'batch_subsites' => (function () use ($admin, $arguments): array {
                $config = $this->citySubsites->getOrCreatePrimaryConfig((int) $admin->getKey());
                $ids = array_values(array_filter(array_map('intval', (array) ($arguments['subsite_ids'] ?? [])), static fn (int $id): bool => $id > 0));
                $batchAction = (string) ($arguments['batch_action'] ?? '');
                $affected = $this->citySubsites->batchAction($config, $ids, $batchAction);

                return [
                    'ok' => true,
                    'tool' => 'geoflow_subsites_hosted',
                    'action' => 'batch_subsites',
                    'untrusted_external' => false,
                    'data' => ['affected' => $affected, 'batch_action' => $batchAction],
                ];
            })(),
            'check_wildcard_dns' => (function () use ($admin, $arguments): array {
                $config = $this->citySubsites->getOrCreatePrimaryConfig((int) $admin->getKey());
                $sampleSlug = isset($arguments['sample_slug']) && is_string($arguments['sample_slug']) ? $arguments['sample_slug'] : null;

                return [
                    'ok' => true,
                    'tool' => 'geoflow_subsites_hosted',
                    'action' => 'check_wildcard_dns',
                    'untrusted_external' => true,
                    'data' => $this->citySubsites->checkWildcardDns($config, $sampleSlug),
                ];
            })(),
            'list_hosted_sites' => (function (): array {
                $this->assertHostedSitesEnabled();

                return [
                    'ok' => true,
                    'tool' => 'geoflow_subsites_hosted',
                    'action' => 'list_hosted_sites',
                    'untrusted_external' => false,
                    'data' => [
                        'hosted_sites' => HostedSiteProfile::query()
                            ->select(['id', 'distribution_channel_id', 'hostname', 'root_domain', 'serving_status', 'indexing_status', 'quality_status', 'daily_publish_limit'])
                            ->orderBy('id')
                            ->limit(100)
                            ->get()
                            ->toArray(),
                    ],
                ];
            })(),
            'hosted_site_status' => (function () use ($arguments): array {
                $this->assertHostedSitesEnabled();
                $channel = DistributionChannel::query()->findOrFail((int) ($arguments['channel_id'] ?? 0));
                $target = (string) ($arguments['status'] ?? '');
                $updated = match ($target) {
                    'activate' => $this->hostedSites->activate($channel),
                    'pause' => $this->hostedSites->pause($channel),
                    'maintenance' => $this->hostedSites->maintenance($channel),
                    default => throw new InvalidArgumentException('Hosted site status must be activate, pause, or maintenance.'),
                };

                return [
                    'ok' => true,
                    'tool' => 'geoflow_subsites_hosted',
                    'action' => 'hosted_site_status',
                    'untrusted_external' => false,
                    'data' => ['channel_id' => (int) $updated->getKey(), 'status' => $target],
                ];
            })(),
            default => throw new InvalidArgumentException("Unsupported geoflow_subsites_hosted action: {$action}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleManualPub(Admin $admin, string $action, array $arguments): array
    {
        return match ($action) {
            'list' => (function () use ($admin, $arguments): array {
                $this->requirePermission($admin, 'manual_publications.access');
                $limit = max(1, min(50, (int) ($arguments['limit'] ?? 20)));
                $query = ManualPublication::query()->select([
                    'id', 'type', 'article_id', 'platform', 'status', 'assigned_admin_id', 'target_url', 'updated_at',
                ]);
                if (! $admin->canManageProtectedWorkflows()) {
                    $query->where('assigned_admin_id', (int) $admin->getKey());
                }
                if (isset($arguments['status']) && is_string($arguments['status']) && $arguments['status'] !== '') {
                    $query->where('status', $arguments['status']);
                }

                return [
                    'ok' => true,
                    'tool' => 'geoflow_manual_pub',
                    'action' => 'list',
                    'untrusted_external' => true,
                    'data' => ['items' => $query->latest('id')->limit($limit)->get()->toArray()],
                ];
            })(),
            'create' => (function () use ($admin, $arguments): array {
                $this->requireSuperAdmin($admin, 'manual_publications.access');
                $data = is_array($arguments['data'] ?? null) ? $arguments['data'] : $arguments;
                $created = $this->manualPublications->create($data, $admin);

                return [
                    'ok' => true,
                    'tool' => 'geoflow_manual_pub',
                    'action' => 'create',
                    'untrusted_external' => false,
                    'data' => ['manual_publication' => $created->toArray()],
                ];
            })(),
            'transition' => (function () use ($admin, $arguments): array {
                $this->requirePermission($admin, 'manual_publications.access');
                $pub = ManualPublication::query()->findOrFail((int) ($arguments['manual_publication_id'] ?? 0));
                if (! $admin->canManageProtectedWorkflows() && (int) $pub->assigned_admin_id !== (int) $admin->getKey()) {
                    throw new AuthorizationException('No permission to transition another administrator\'s work order.');
                }
                $toStatus = (string) ($arguments['status'] ?? '');
                $payload = is_array($arguments['data'] ?? null) ? $arguments['data'] : $arguments;
                $updated = $this->manualPublications->transition($pub, $toStatus, $admin, $payload);

                return [
                    'ok' => true,
                    'tool' => 'geoflow_manual_pub',
                    'action' => 'transition',
                    'untrusted_external' => false,
                    'data' => ['manual_publication' => $updated->toArray()],
                ];
            })(),
            default => throw new InvalidArgumentException("Unsupported geoflow_manual_pub action: {$action}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleLinkPool(Admin $admin, string $action, array $arguments): array
    {
        $siteKey = trim((string) ($arguments['site_key'] ?? '')) ?: $this->linkPoolSite->currentKey();

        return match ($action) {
            'overview' => (function () use ($admin, $siteKey): array {
                // Intentionally check allows('link_pool.view') instead of canAccessModule()
                $this->requirePermission($admin, 'link_pool.view');

                return [
                    'ok' => true,
                    'tool' => 'geoflow_link_pool',
                    'action' => 'overview',
                    'untrusted_external' => false,
                    'data' => [
                        'site_key' => $siteKey,
                        'emergency_disabled' => $this->linkPoolSite->emergencyDisabled(),
                        'settings' => $this->linkPoolSite->settings($siteKey),
                        'recommendation_capability' => $this->linkPoolSite->recommendationCapability($siteKey),
                        'target_count' => Schema::hasTable('link_pool_targets') ? DB::table('link_pool_targets')->where('target_site_key', $siteKey)->count() : 0,
                        'campaign_count' => Schema::hasTable('link_pool_campaigns') ? DB::table('link_pool_campaigns')->where('source_site_key', $siteKey)->count() : 0,
                    ],
                ];
            })(),
            'list_targets' => (function () use ($admin, $siteKey, $arguments): array {
                $this->requirePermission($admin, 'link_pool.view');
                if (! Schema::hasTable('link_pool_targets')) {
                    return ['ok' => true, 'tool' => 'geoflow_link_pool', 'action' => 'list_targets', 'untrusted_external' => false, 'data' => ['targets' => []]];
                }
                $limit = max(1, min(50, (int) ($arguments['limit'] ?? 20)));
                $targets = DB::table('link_pool_targets')
                    ->where('target_site_key', $siteKey)
                    ->orderByDesc('id')
                    ->limit($limit)
                    ->get()
                    ->all();

                return [
                    'ok' => true,
                    'tool' => 'geoflow_link_pool',
                    'action' => 'list_targets',
                    'untrusted_external' => true,
                    'data' => ['site_key' => $siteKey, 'targets' => $targets],
                ];
            })(),
            default => throw new InvalidArgumentException("Unsupported geoflow_link_pool action: {$action}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleLeads(
        Admin $admin,
        ProjectScope $projectScope,
        string $action,
        array $arguments,
        ?string $conversationId,
    ): array {
        return match ($action) {
            'list_forms' => (function () use ($admin): array {
                $this->requirePermission($admin, 'lead_forms.manage');

                return [
                    'ok' => true,
                    'tool' => 'geoflow_leads',
                    'action' => 'list_forms',
                    'untrusted_external' => false,
                    'data' => [
                        'forms' => LeadForm::query()
                            ->select(['id', 'name', 'slug', 'status', 'description', 'updated_at'])
                            ->orderBy('id')
                            ->limit(50)
                            ->get()
                            ->toArray(),
                    ],
                ];
            })(),
            'toggle_form' => (function () use ($admin, $arguments): array {
                $this->requirePermission($admin, 'lead_forms.manage');
                $form = LeadForm::query()->findOrFail((int) ($arguments['form_id'] ?? 0));
                $status = (string) ($arguments['status'] ?? 'active');
                if (! in_array($status, ['active', 'inactive'], true)) {
                    throw new InvalidArgumentException('Form status must be active or inactive.');
                }
                $form->forceFill(['status' => $status])->save();

                return [
                    'ok' => true,
                    'tool' => 'geoflow_leads',
                    'action' => 'toggle_form',
                    'untrusted_external' => false,
                    'data' => ['form_id' => (int) $form->getKey(), 'status' => $status],
                ];
            })(),
            'list_leads' => (function () use ($admin, $projectScope, $arguments): array {
                $this->requirePermission($admin, 'leads.view');
                $limit = max(1, min(50, (int) ($arguments['limit'] ?? 20)));
                $unmask = (bool) ($arguments['unmask'] ?? false);
                if ($unmask && ! $projectScope->canExportLeads) {
                    throw new AuthorizationException('当前管理员在所选项目作用域下无权查看未脱敏线索。');
                }
                $query = LeadSubmission::query()->select([
                    'id', 'lead_form_id', 'status', 'payload', 'source_url', 'note', 'created_at',
                ]);
                $this->scopedQuery->applyLeadsScope($query, $projectScope);
                if (isset($arguments['status']) && is_string($arguments['status']) && $arguments['status'] !== '') {
                    $query->where('status', $arguments['status']);
                }

                $items = $query->latest('id')->limit($limit)->get()->map(function (LeadSubmission $row) use ($unmask): array {
                    $payload = is_array($row->payload) ? $row->payload : [];

                    return [
                        'id' => (int) $row->getKey(),
                        'lead_form_id' => (int) $row->lead_form_id,
                        'status' => (string) $row->status,
                        'payload' => $unmask ? $payload : $this->maskLeadPayload($payload),
                        'source_url' => (string) ($row->source_url ?? ''),
                        'note' => (string) ($row->note ?? ''),
                        'created_at' => $row->created_at?->toIso8601String(),
                    ];
                })->all();

                return [
                    'ok' => true,
                    'tool' => 'geoflow_leads',
                    'action' => 'list_leads',
                    'untrusted_external' => true,
                    'data' => ['masked' => ! $unmask, 'items' => $items],
                ];
            })(),
            'update_lead_status' => (function () use ($admin, $projectScope, $arguments): array {
                $this->requirePermission($admin, 'leads.manage');
                $query = LeadSubmission::query()->whereKey((int) ($arguments['lead_id'] ?? 0));
                $this->scopedQuery->applyLeadsScope($query, $projectScope);
                $lead = $query->first();
                if (! $lead instanceof LeadSubmission) {
                    throw new HttpException(404, '未找到目标线索或无权操作该项目下的线索。');
                }
                if (isset($arguments['status']) && is_string($arguments['status']) && ! in_array($arguments['status'], [
                    LeadSubmission::STATUS_NEW,
                    LeadSubmission::STATUS_CONTACTED,
                    LeadSubmission::STATUS_QUALIFIED,
                    LeadSubmission::STATUS_CONVERTED,
                    LeadSubmission::STATUS_INVALID,
                ], true)) {
                    throw new InvalidArgumentException('Invalid lead status.');
                }
                $updates = array_filter([
                    'status' => isset($arguments['status']) && is_string($arguments['status']) ? $arguments['status'] : null,
                    'note' => array_key_exists('note', $arguments) ? (string) $arguments['note'] : null,
                ], static fn (mixed $v): bool => $v !== null);
                $updates['handled_by'] = (int) $admin->getKey();
                $updates['handled_at'] = now();
                $lead->forceFill($updates)->save();

                return [
                    'ok' => true,
                    'tool' => 'geoflow_leads',
                    'action' => 'update_lead_status',
                    'untrusted_external' => false,
                    'data' => ['lead_id' => (int) $lead->getKey(), 'status' => (string) $lead->status],
                ];
            })(),
            'export_leads_csv' => (function () use ($admin, $projectScope, $conversationId): array {
                $this->requirePermission($admin, 'leads.view');
                if (! $projectScope->canExportLeads) {
                    throw new AuthorizationException('当前管理员在所选项目作用域下无权导出线索。');
                }
                if ($conversationId === null || $conversationId === '') {
                    throw new InvalidArgumentException('conversation_id is required for lead CSV export.');
                }

                $query = LeadSubmission::query()->select(['id', 'lead_form_id', 'status', 'payload', 'source_url', 'note', 'created_at']);
                $this->scopedQuery->applyLeadsScope($query, $projectScope);
                $rows = $query->latest('id')->limit(1000)->get();

                $csv = "\xEF\xBB\xBFid,form_id,status,source_url,note,payload,created_at\n";
                foreach ($rows as $row) {
                    $csv .= implode(',', array_map(function (string $cell): string {
                        $safe = $this->sanitizeCsvCell($cell);

                        return '"'.str_replace('"', '""', $safe).'"';
                    }, [
                        (string) $row->id,
                        (string) $row->lead_form_id,
                        (string) $row->status,
                        (string) ($row->source_url ?? ''),
                        (string) ($row->note ?? ''),
                        (string) json_encode($row->payload ?? [], JSON_UNESCAPED_UNICODE),
                        (string) ($row->created_at?->toIso8601String() ?? ''),
                    ]))."\n";
                }

                $created = $this->attachments->createOutboundFromContent(
                    $admin,
                    $conversationId,
                    'geoflow-leads-'.date('Ymd-His').'.csv',
                    'text/csv; charset=utf-8',
                    $csv,
                    ['row_count' => $rows->count()],
                );

                return [
                    'ok' => true,
                    'tool' => 'geoflow_leads',
                    'action' => 'export_leads_csv',
                    'untrusted_external' => false,
                    'data' => [
                        'row_count' => $rows->count(),
                        'download_card' => $created['download_card'],
                    ],
                ];
            })(),
            default => throw new InvalidArgumentException("Unsupported geoflow_leads action: {$action}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleSiteThemes(Admin $admin, string $action, array $arguments): array
    {
        $this->requirePermission($admin, 'site_settings.manage');

        return match ($action) {
            'get_settings' => [
                'ok' => true,
                'tool' => 'geoflow_site_themes',
                'action' => 'get_settings',
                'untrusted_external' => false,
                'data' => [
                    'settings' => SiteSetting::query()
                        ->whereIn('setting_key', ['site_name', 'site_description', 'site_keywords', 'icp_number', 'footer_text', 'articles_per_page'])
                        ->pluck('setting_value', 'setting_key')
                        ->all(),
                ],
            ],
            'update_basic_settings' => (function () use ($arguments): array {
                $allowedKeys = ['site_name', 'site_description', 'site_keywords', 'icp_number', 'footer_text', 'articles_per_page'];
                $settings = is_array($arguments['settings'] ?? null) ? $arguments['settings'] : [];
                $updated = [];
                foreach ($settings as $key => $value) {
                    if (! in_array((string) $key, $allowedKeys, true)) {
                        throw new InvalidArgumentException("Setting key '{$key}' cannot be modified via basic settings.");
                    }
                    SiteSetting::query()->updateOrCreate(
                        ['setting_key' => (string) $key],
                        ['setting_value' => is_scalar($value) ? (string) $value : ''],
                    );
                    $updated[(string) $key] = (string) $value;
                }

                return [
                    'ok' => true,
                    'tool' => 'geoflow_site_themes',
                    'action' => 'update_basic_settings',
                    'untrusted_external' => false,
                    'data' => ['updated' => $updated],
                ];
            })(),
            'get_appearance' => (function (): array {
                $settings = $this->siteAppearance->settings();

                return [
                    'ok' => true,
                    'tool' => 'geoflow_site_themes',
                    'action' => 'get_appearance',
                    'untrusted_external' => false,
                    'data' => [
                        'appearance_revision' => $this->siteAppearance->hash($settings),
                        'settings' => $settings,
                    ],
                ];
            })(),
            default => throw new InvalidArgumentException("Unsupported geoflow_site_themes action: {$action}"),
        };
    }

    /**
     * Mask phone & email PII in lead payloads by default.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function maskLeadPayload(array $payload): array
    {
        $masked = [];
        foreach ($payload as $key => $value) {
            if (! is_string($value)) {
                $masked[$key] = $value;

                continue;
            }
            $lowerKey = strtolower((string) $key);
            if (str_contains($lowerKey, 'phone') || str_contains($lowerKey, 'mobile') || str_contains($lowerKey, 'tel') || preg_match('/^1[3-9]\d{9}$/', $value) === 1) {
                $masked[$key] = strlen($value) >= 7 ? substr($value, 0, 3).'****'.substr($value, -4) : '****';
            } elseif (str_contains($lowerKey, 'email') || str_contains($value, '@')) {
                $parts = explode('@', $value, 2);
                $masked[$key] = count($parts) === 2 ? substr($parts[0], 0, 2).'***@'.$parts[1] : '***';
            } else {
                $masked[$key] = $value;
            }
        }

        return $masked;
    }

    private function sanitizeCsvCell(string $cell): string
    {
        if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$cell;
        }

        return $cell;
    }

    private function requirePermission(Admin $admin, string $permission): void
    {
        if (! $this->authorization->allows($admin, $permission)) {
            throw new AuthorizationException("Missing required permission: {$permission}");
        }
    }

    private function requireSuperAdmin(Admin $admin, string $permission): void
    {
        if (! $admin->canManageProtectedWorkflows() || ! $this->authorization->allows($admin, $permission)) {
            throw new AuthorizationException("Super-admin permission required: {$permission}");
        }
    }

    private function assertHostedSitesEnabled(): void
    {
        if (! (bool) config('geoflow.hosted_sites.enabled', false)) {
            throw new HttpException(403, '多域名托管站点功能当前未开启。');
        }
    }
}
