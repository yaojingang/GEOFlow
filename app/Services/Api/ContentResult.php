<?php

namespace App\Services\Api;

use App\Data\Admin\ProjectScope;
use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\AiModel;
use App\Models\Article;
use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Models\DistributionChannel;
use App\Models\EnterpriseKnowledgeProject;
use App\Models\EnterpriseKnowledgeSource;
use App\Models\LeadSubmission;
use App\Models\SiteThemeReplication;
use App\Models\SystemUpdateRun;
use App\Services\Admin\Analytics\AiVisibilityAnalyticsFilter;
use App\Services\Admin\Analytics\AnalyticsFilter;
use App\Services\Admin\Analytics\AnalyticsLogFilter;
use App\Services\Admin\Analytics\LeadAnalyticsFilter;
use App\Services\Topics\TopicTemplateCatalog;
use App\Support\Api\DistributionCatalog;
use App\Support\Api\GovernanceCatalog;
use App\Support\Api\IntelligenceCatalog;
use App\Support\Api\SiteCatalog;
use App\Support\Site\ArticlePermalinkPolicy;
use App\Support\TopicAdminContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Session\Store;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ContentResult
{
    private const GOVERNANCE_MODELS = [
        'Admin' => 'username display_name email role status project_scope_mode ai_config_access_version shared_ai_config_owner_id',
        'AdminActivityLog' => 'admin_id admin_username admin_role action request_method page target_type target_id ip_address details',
        'Project' => 'name status',
        'SystemUpdateRun' => 'run_uuid action status current_version target_version current_commit target_commit deployment_mode risk_level error_message started_by_admin_id started_at finished_at',
        'SystemUpdateBackup' => 'backup_uuid run_id from_version to_version from_commit to_commit file_count total_bytes status created_by_admin_id',
    ];

    private const SITE_FIELDS = 'pageTitle settings appearanceRevision canEditAnalytics canManageProtectedWorkflows availableThemes themeLibrary recentThemeReplications homeCarouselSlides homepageEditorPage friendLinkSnapshot homepageModuleCount articleDetailAds articleDetailTextAds articlePermalinkPolicy articlePermalinkPresets articlePermalinkPreview aiWorkspaceRuntime articlePermalinkInstalledThemeWarning homepageModules homepageStyle homepageModuleTypes homepageModuleLayouts homepageArticleSources leadForms homepageContainerWidths homepageSpacings homepageRadii homepageAlignments homepagePresets homepagePresetModes friendLinkInstalledTheme sensitiveWords isSuperAdmin maxMegabytes export package inspection theme isActive file source image pages selectedPage activeChatModels schemaReady replication latestVersion logs progress fileDiff failureAdvice';

    private const REPORT_FIELDS = 'pageTitle projectScope analyticsPage canManageProtectedWorkflows dashboardStats dashboardTodayStats taskHealth materialHealth aiHealth distributionHealth urlImportHealth overview isClient filters filterOptions kpis publicationTrend taskTrend contentFunnel topContent aiUsageSummary categoryDistribution performanceStats latestArticles logFilters logSummary summary distributionStatus selectedRun aiVisibilityOverview keywordLibraries competitorReport competitors topCitedUrls';

    private const DISTRIBUTION_FIELDS = 'pageTitle stats filters channels defaultSite channelSyncSummaries logs availableThemes platformAccounts channel remoteSiteSettings articleDetailTextAds articleTextAdPolicy frontendExperienceMode frontendExperienceModes frontendExperienceReport jobs effectiveArticleTextAds impact distribution article scope previewReport profiles pendingAllocationCount profile articlePermalinkPolicy articlePermalinkPresets articlePermalinkPreview assignments allocationRequests boundTasks todayUsedCount viewCount leadCount config subsites estimatedRemainingDays provinces filterCities rolloutLogs regionSummary seoRules urlRules interlinkRules introTemplate permalinkPresets primarySiteName primarySiteSubtitle subsite recentArticles tab subsiteOptions activeSubsite articles topics intros primaryArticles primaryTopics topicSubsites item defaultRendered siteKey summary targetSiteKey targets inbound clicks campaignCounts status search rows input counts campaigns articleId related block campaignId campaignNames campaignChoices campaign draftAvailable version articleChoices articleSearch days totals trend perCampaign bots botStatus targetBots edgeCount targetRows zeroInbound coveredSources eligibleSources histogram chartDays chartMax chartSeries settings adaptation siteName siteDomain themeId themeName themeReady adaptationAvailable draft payload targetSearch sourceSearch sourceChoices categories sourceReady importDelimiter siteLabels emergencyDisabled canWrite';

    private const VIEW_FIELDS = 'pageTitle isEdit stats filters articleId articleForm riskScan aiQualityCheck aiQualityProgress aiQualityRetrieval aiOptimization aiQualityHistory formOptions articles canManageArticles canManageProtectedWorkflows tasks authors distributionChannels isTrashView canCreateManualPublication articleExportMaxArticles urlProtectedCategoryIds author authorForm authorId authorsPagination categories categoryId categoryForm search libraries library libraryId libraryForm titles keywords images totalImages usageTotal generationStatus maxUploadBytes maxUploadMegabytes uploadAccept uploadMimeTypes uploadExtensions keywordLibraries aiModels maxTitleCount importLimits context editContext site sites activeSite siteKey siteOptions hasSiteAccess topics topic status states topicDetails topicTasks models payload runs publicUrl sourceOptions formToken state settings topicView revisions preview rows requestKey hasErrors executableCount batchData runData current sourceNames namespaceConflicts rollbackState canEdit publications publication duplicates canCreate canTransition canReopen selectedArticle prefilledContent platforms admins personas accounts logs jobs job result aiModelReady change credential phrase targetDetails';

    private const INTELLIGENCE_FIELDS = 'projects project validationItems canEditSystemKnowledge chunkCount chunkPreviewRows chunkRows chunkStats factSummary hasDefaultEmbeddingModel isSystemKnowledge knowledgeBase knowledgeBaseId knowledgeBases knowledgeForm knowledgeMediaAssets relatedTasks systemKnowledgeHealth systemOfficialContent systemReadOnly activeGenerationRun factEvidenceChunks factGenerationModels factGenerationRuns factLibrary facts mergeTargets publishReadiness accessPreview actorIsSuperAdmin contentMaxTokens governanceModels governancePaginator model models myModels personalDefaultChatModelId personalDefaultEmbeddingModelId personalDefaultModelOptions sharedModels showSystemConfiguration supportsModelMaxTokens prompt prompts arkApiConfig arkModelId arkModels deepSeekApiConfig deepSeekModelId deepSeekModels defaultDoubaoEndpoint provider providers descriptionPromptContent keywordPromptContent assistantAvailable assistantConnection starterActions showSystemCollectionConfiguration embeddingModels chatModels defaultEmbeddingModelId chunkingConfig pgvectorEnabled';

    private const MODEL_FIELDS = [
        'KnowledgeBase' => 'name description content file_type character_count used_task_count source_name source_url source_type business_line effective_date risk_level review_status chunk_sync_status chunk_synced_at chunk_sync_error',
        'KnowledgeBaseRevision' => 'knowledge_base_id revision_number source content_hash restored_from_revision_id',
        'KnowledgeChunk' => 'knowledge_base_id chunk_index section_path content content_hash source_hash',
        'KnowledgeFactLibrary' => 'knowledge_base_id workflow_status serving_status working_version active_revision_id active_hash active_fact_count source_hash active_health_json',
        'KnowledgeFactLibraryRevision' => 'library_id version library_hash source_hash published_by_admin_id published_at restored_from_revision_id',
        'KnowledgeFact' => 'library_id stable_key label subject predicate value_type locale aliases_json importance usage_scope review_status is_enabled lock_version',
        'KnowledgeFactValue' => 'fact_id canonical_value_json canonical_answer temporal_kind scope_json valid_from valid_to observed_at comparison_policy_json review_status conflict_status lock_version',
        'KnowledgeFactEvidence' => 'value_id knowledge_chunk_id source_hash content_hash source_locator_json excerpt is_primary',
        'KnowledgeFactGenerationRun' => 'library_id mode target_count status result_hash ai_model_id started_at completed_at error_message',
        'KnowledgeMediaAsset' => 'knowledge_base_id asset_key asset_version route_name title section_key caption alt_text sort_order is_active needs_review keywords_json locale width height mime_type',
        'EnterpriseKnowledgeProject' => 'name description status draft_content validation_json published_knowledge_base_id ai_model_id error_message error_code retryable_failure',
        'EnterpriseKnowledgeRevision' => 'enterprise_knowledge_project_id source summary content_hash created_by_admin_id',
        'EnterpriseKnowledgeSource' => 'enterprise_knowledge_project_id original_name file_type character_count',
        'Prompt' => 'name type content variables system_key system_version',
        'AiSourceProvider' => 'name provider_code model_id api_url status sort_order',

        'Article' => 'title slug status review_status category_id author_id task_id project_id workflow_version publication_intent scheduled_at published_at deleted_at risk_status workflow_summary',
        'Topic' => 'title slug site_key draft_version public_revision_id approved_revision_id pending_revision_id task_id withdrawn_at deleted_at',
        'TopicRevision' => 'number topic_id draft_version',
        'TopicBuildRun' => 'topic_id batch_id status site_key',
        'ArticleAiQualityCheck' => 'status decision score issues gate_reasons pass_score finished_at',
        'Author' => 'name bio email website social_links article_count articles_count',
        'Category' => 'name description sort_order slug articles_count article_count',
        'Image' => 'library_id original_name filename file_name file_path tags width height mime_type file_size used_count usage_count',
        'Keyword' => 'library_id keyword used_count usage_count',
        'Title' => 'library_id title keyword used_count usage_count is_ai_generated',
        'ImageLibrary' => 'name description image_count images_count usage_total',
        'KeywordLibrary' => 'name description keyword_count keywords_count usage_total',
        'TitleLibrary' => 'name description title_count titles_count usage_total',
        'ManualPublication' => 'type source_distribution_id article_id persona_id account_id assigned_admin_id platform custom_platform target_url target_context content disclosure_snapshot risk_status risk_result duplicate_warning_count scheduled_at status completion_url result_note revision completed_at',
        'ManualPublicationAccount' => 'persona_id platform custom_platform account_name profile_url notes is_active',
        'ManualPublicationPersona' => 'name bio tone domain disclosure_text is_active',
        'UrlChangeRequest' => 'operation target_id applied_at finished_at old_value new_value status summary error expires_at',
        'UrlImportJob' => 'url project_name source_label content_language source_domain page_title status current_step progress_percent error_message error_code retryable_failure',
        'UrlImportJobLog' => 'level message step',
        'Admin' => 'username display_name',
    ];

    private const DISTRIBUTION_MODELS = [
        'HostedSiteProfile' => 'distribution_channel_id hostname root_domain topic locale timezone daily_publish_limit publish_weight min_publish_interval_minutes min_articles_before_index serving_status indexing_status quality_status settings_version consecutive_publish_failures cooldown_until last_published_at activated_at indexed_at archived_at',
        'HostedSiteArticleAssignment' => 'article_id hosted_site_profile_id status content_fingerprint capacity_date reservation_expires_at assigned_at published_at withdrawn_at last_error_message',
        'HostedSiteAllocationRequest' => 'article_id task_id hosted_site_profile_id hosted_site_article_assignment_id status attempt_count next_attempt_at last_attempt_at last_error_code last_error_message workflow_fence',
        'CitySubsite' => 'config_id region_adcode slug hostname status indexing_status scheduled_launch_date launched_at last_content_at custom_site_name custom_theme_key custom_seo_title custom_seo_description custom_seo_keywords intro_title intro_summary intro_source article_count topic_count version',
        'CitySubsiteConfig' => 'name target_type target_channel_id enabled root_domain scheme reserved_subdomains wildcard_verified_at wildcard_check_result rollout_mode daily_rollout_limit rollout_order rollout_time_window rollout_paused indexing_gate_enabled min_articles_before_index theme_mode template_key homepage_settings seo_rules url_rules interlink_rules city_intro_template settings_version created_by_admin_id',
        'ChinaRegion' => 'adcode parent_adcode province_adcode city_adcode level region_kind name short_name province_short_name pinyin pinyin_short default_slug tier is_hk_mo_tw sort_order is_enabled',
        'CitySubsiteRolloutLog' => 'config_id trigger admin_id requested_count launched_count launched_subsite_ids status message',
        'DistributionLog' => 'distribution_channel_id article_distribution_id article_id level event message created_at',
        'ArticleDistribution' => 'article_id distribution_channel_id action status remote_id remote_url attempt_count next_retry_at last_attempt_at last_error_message',
        'CitySubsiteArticle' => 'city_subsite_id article_id task_id source_type status custom_title title_localized_mode published_at',
        'DistributionChannel' => 'name domain endpoint_url channel_type front_mode template_key site_settings channel_config status description last_health_status last_health_checked_at last_error_message created_by_admin_id',
        'AiModel' => 'name',
        'DistributionChannel' => 'name domain status',
    ];

    private const SITE_MODELS = [
        'SiteThemeReplication' => 'name theme_id base_theme_id ai_model_id status home_url category_url article_url style_preference current_version compliance_status compliance_report_json iteration_count error_message published_at',
        'SiteThemeReplicationVersion' => 'replication_id version feedback compliance_report_json',
        'SiteThemeReplicationLog' => 'replication_id level step message',
        'AiVisibilityRun' => 'keyword ai_visibility_topic_id provider_type status answer_text raw_response_json completed_at',
        'AiVisibilitySource' => 'title url domain site_name snippet summary rank authority_level published_at',
        'AiVisibilityTopic' => 'name',
        'AiVisibilityCompetitor' => 'name aliases is_active source',
    ];

    private function fields(mixed $value): mixed
    {
        if ($value instanceof ProjectScope) {
            return ['project_id' => $value->queryParamValue(), 'empty' => $value->isEmpty, 'unrestricted' => $value->isUnrestrictedAll,
                'projects' => $value->availableProjects->map(fn ($p) => $p->only(['id', 'name']))->values()->all()];
        }
        if ($value instanceof AnalyticsFilter || $value instanceof AnalyticsLogFilter || $value instanceof AiVisibilityAnalyticsFilter || $value instanceof LeadAnalyticsFilter || $value instanceof ArticlePermalinkPolicy) {
            return $this->fields($value->toArray());
        }
        if ($value instanceof AbstractPaginator) {
            return ['items' => $this->fields($value->items()), 'page' => $value->currentPage(), 'has_more' => $value->hasMorePages(),
                'total' => method_exists($value, 'total') ? $value->total() : null];
        }
        if ($value instanceof Model) {
            $keys = self::MODEL_FIELDS[class_basename($value)] ?? 'name title status';

            if ($value instanceof AiModel && request()->route()?->getName() === 'admin.ai-models.edit') {
                $keys = 'name model_id model_type access_scope api_url version failover_priority daily_limit max_tokens status';
            }
            if ($value instanceof EnterpriseKnowledgeProject && request()->route()?->getName() === 'admin.enterprise-knowledge.index') {
                $keys = 'name description status sources_count revisions_count published_knowledge_base_id';
            }
            $route = request()->route()?->getName();
            if (isset(GovernanceCatalog::ROUTES[Str::after((string) $route, 'admin.')])) {
                $keys = self::GOVERNANCE_MODELS[class_basename($value)] ?? $keys;
            }
            if (isset(SiteCatalog::ROUTES[Str::after((string) $route, 'admin.')])) {
                $keys = self::SITE_MODELS[class_basename($value)] ?? $keys;
            }
            if ($value instanceof SiteThemeReplication) {
                return $this->fields($value->only(explode(' ', 'id created_at updated_at '.$keys)) + [
                    'preview_ready' => $value->isPreviewReady(),
                    'can_package' => $value->canPackage(),
                    'can_archive' => $value->canBeArchived(),
                    'can_delete_drafts' => $value->canDeleteDrafts(),
                ]);
            }
            if ($route === 'admin.analytics.leads' && $value instanceof LeadSubmission) {
                $identity = collect(['name', 'email', 'phone'])->map(fn ($key) => trim((string) ($value->payload[$key] ?? '')))->first(fn ($item) => $item !== '');

                return $this->fields($value->only(['id', 'status', 'created_at']) + ['identity' => $identity ?: '#'.$value->id, 'form_name' => $value->form?->name]);
            }
            if (str_starts_with((string) $route, 'admin.distribution.') || str_starts_with((string) $route, 'admin.subsite-contents.')) {
                $keys = self::DISTRIBUTION_MODELS[class_basename($value)] ?? $keys;
            }
            if (str_starts_with((string) $route, 'admin.link-pool.')) {
                $keys = match (class_basename($value)) {
                    'HostedSiteProfile' => 'hostname',
                    'DistributionChannel' => 'name',
                    'LinkPoolThemeAdaptation' => 'site_key theme_id status phase error_code error_message started_at finished_at',
                    'Article' => 'title slug',
                    default => $keys,
                };
            }
            if ($route === 'admin.subsite-contents.index') {
                $keys = match (class_basename($value)) {
                    'Topic' => 'title site_key status slug published_at',
                    'CitySubsite' => 'region_adcode slug hostname status intro_source intro_title intro_summary',
                    'Article' => 'title slug status category_id',
                    default => $keys,
                };
            }
            if ($route === 'admin.subsite-contents.articles.edit' && $value instanceof CitySubsiteArticle) {
                $keys .= ' custom_content custom_excerpt custom_meta_description custom_keywords';
            }
            if (in_array($route, ['admin.subsite-contents.intros.edit', 'admin.distribution.city-subsites.show'], true) && $value instanceof CitySubsite) {
                $keys .= ' intro_content';
            }
            if (in_array($route, ['admin.subsite-contents.articles.edit', 'admin.distribution.article.edit'], true) && $value instanceof Article) {
                $keys .= ' content keywords excerpt meta_description';
            }
            $fields = $value->only(explode(' ', 'id created_at updated_at '.$keys));
            if ($route === 'admin.system-updates.runs.show' && $value instanceof SystemUpdateRun) {
                $progress = $value->plan_json['progress'] ?? [];
                $fields['progress'] = collect(is_array($progress) ? $progress : [])->filter(fn ($step) => is_array($step))->map(fn (array $step) => Arr::only($step, ['key', 'status', 'at', 'message']))->values()->all();
            }
            if ($value instanceof CitySubsiteArticle && $route === 'admin.subsite-contents.index') {
                $fields['effective_title'] = $value->effectiveTitle();
                $fields['has_overrides'] = $value->hasOverrides();
            }
            if ($value instanceof DistributionChannel && $value->relationLoaded('activeSecret') && str_starts_with((string) $route, 'admin.distribution.')) {
                $fields['key_id'] = $value->activeSecret?->key_id;
            }
            if ($value instanceof EnterpriseKnowledgeSource) {
                $fields['preview'] = Str::limit(trim((string) $value->content), 180);
            }
            $relations = match (class_basename($value)) {
                'SystemUpdateRun' => ['startedBy', 'backups'],
                'SystemUpdateBackup' => ['createdBy', 'run'],
                'AdminActivityLog' => ['admin'],
                'AiVisibilityRun' => ['sources'],
                'KeywordLibrary' => $route === 'admin.analytics.ai-visibility' ? ['keywords'] : [],
                'CitySubsiteArticle' => ['article', 'task', 'subsite'],
                'CitySubsite' => ['region'],
                'HostedSiteProfile' => ['channel'],
                'ArticleDistribution','DistributionLog','HostedSiteArticleAssignment','HostedSiteAllocationRequest' => ['article', 'channel', 'task'],
                'EnterpriseKnowledgeProject' => ['sources', 'revisions'],
                'KnowledgeBase','KnowledgeFactLibrary' => ['revisions'],
                'KnowledgeFact' => ['values'],
                'KnowledgeFactValue' => ['evidences'],
                default => [],
            };

            return $this->fields($fields + Arr::only($value->getRelations(), $relations));
        }
        if ($value instanceof Collection) {
            $value = $value->all();
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $v) {
                if (! in_array($key, ['api_key_configured', 'masked_api_key', 'secret_count'], true) && preg_match('/password|api_?key|secret|access_token|activation_token|device_hash|recovery_epoch|private_key|^_token$|^reasoning$/i', (string) $key)) {
                    continue;
                }
                $out[$key] = $this->fields($v);
            }

            return $out;
        }

        return is_scalar($value) ? $value : null;
    }

    private function publicTheme(array $theme): array
    {
        $result = Arr::only($theme, explode(' ', 'id preview_id name display_name version description display_description source topic distribution can_export content_sha256 installed_at already_installed active private thumbnail'));
        if (isset($theme['versions'])) {
            $result['versions'] = array_map($this->publicTheme(...), $theme['versions']);
        }

        return $result;
    }

    private function view(Admin $actor, View $view, string $name): array
    {
        $data = $view->getData();
        if (isset(GovernanceCatalog::ROUTES[$name])) {
            if (isset($data['sharingImpact'])) {
                $data['sharingImpact'] = ['shared_default_count' => $data['sharingImpact']->sharedDefaultCount(), 'pending_task_counts' => $data['sharingImpact']->pendingTaskCounts];
            }
            if (isset($data['tokens'])) {
                $data['tokens'] = array_map(fn ($row) => Arr::except($row, ['token_hash']), $data['tokens']);
            }

            return $this->fields(Arr::only($data, explode(' ', 'pageTitle admins stats currentAdminId sharedProvider availableProjects selectedProjectIds targetAdmin isSelf switchSharedProvider sharingImpact tokens availableScopes defaultExpiresAtInput submissionToken filters logs summary run backup capabilities receipt error points instanceId requestId')));
        }
        if (isset(SiteCatalog::ROUTES[$name])) {
            if (str_starts_with($name, 'analytics') || $name === 'dashboard') {
                if (! $actor->isSuperAdmin()) {
                    unset($data['selectedRun'],$data['keywordLibraries']);
                }

                return $this->fields(Arr::only($data, explode(' ', self::REPORT_FIELDS)));
            }
            if (! $actor->isSuperAdmin()) {
                unset($data['aiWorkspaceRuntime'],$data['articlePermalinkPreview']);
            }
            $publicTheme = $this->publicTheme(...);
            if (isset($data['themeLibrary'])) {
                $data['themeLibrary']['current'] = $publicTheme($data['themeLibrary']['current']);
                $data['themeLibrary']['items']->through($publicTheme);
            }
            if (isset($data['availableThemes'])) {
                $data['availableThemes'] = array_map($publicTheme, $data['availableThemes']);
            }
            if (isset($data['theme'])) {
                $data['theme'] = $publicTheme($data['theme']);
            }
            if ($name === 'site-settings.theme-packages.imports.file') {
                $data['file'] = Arr::only($data['file'], ['path', 'sha256', 'bytes']);
            }
            $handle = $data['export']['token'] ?? null;
            unset($data['export']['token'],$data['inspection']['token'],$data['export']['admin_id'],$data['inspection']['admin_id']);
            $result = $this->fields(Arr::only($data, explode(' ', self::SITE_FIELDS)));
            if ($name === 'site-settings.theme-packages.exports.store') {
                $result['package_handle'] = $handle;
            }

            return $result;
        }
        if (isset(DistributionCatalog::ROUTES[$name])) {
            abort_if($actor->isClient() && $name !== 'subsite-contents.index', 403);

            return $this->fields(Arr::only($data, explode(' ', self::DISTRIBUTION_FIELDS)));
        }
        if ($actor->isClient()) {
            if ($name === 'topics.preview') {
                return ['topicView' => $this->fields($data['topicView'])];
            }
            if ($name === 'topics.index') {
                $items = $data['topics']->through(function ($topic) use ($data) {
                    return ['id' => $topic->id, 'title' => $topic->title,
                        'details' => Arr::only($data['topicDetails'][$topic->id] ?? [], ['intro', 'count', 'public_updated'])];
                });

                return ['topics' => $this->fields($items), 'hasSiteAccess' => $data['hasSiteAccess']];
            }
            abort_unless($name === 'articles.index', 403);
            $data['articles']->through(fn ($row) => $row->only(['id', 'title', 'slug', 'published_at', 'status']));

            return $this->fields(Arr::only($data, ['articles', 'stats', 'filters']));
        }
        if ($name === 'manual-publications.browser-connect.show') {
            return ['authorization' => Arr::only($data['authorization'] ?? [], ['status', 'client_name', 'expires_at'])];
        }
        if ($name === 'topics.settings') {
            $data['settings']['template_options'] = app(TopicTemplateCatalog::class)->options(TopicAdminContext::site(request()));
        }

        $fields = isset(IntelligenceCatalog::ROUTES[$name]) ? 'pageTitle stats filters isEdit '.self::INTELLIGENCE_FIELDS : self::VIEW_FIELDS;

        return $this->fields(Arr::only($data, explode(' ', $fields)));
    }

    public function present(Admin $actor, mixed $response, Store $session, string $name, int $offset): array
    {
        if (in_array($name, ['articles.editor.generate', 'ai-workspace.messages.store', 'ai-prompts.test'], true) && $response instanceof StreamedResponse) {
            $stream = '';
            ob_start(static function ($chunk) use (&$stream) {
                $stream .= $chunk;

                return '';
            }, 8192);
            try {
                $response->sendContent();
            } finally {
                ob_end_clean();
            }
            if ($name !== 'articles.editor.generate') {
                return $this->events($stream, $name === 'ai-prompts.test' ? 'article_complete' : 'done');
            }
            $content = null;
            foreach (explode("\n", $stream) as $line) {
                if (! str_starts_with($line, 'data: ')) {
                    continue;
                }
                $event = trim(substr($line, 6));
                if ($event === '[DONE]' && is_string($content)) {
                    return ['content' => $content];
                }
                $data = json_decode($event, true);
                if (($data['type'] ?? null) === 'article_content_replacement') {
                    $content = $data['content'] ?? null;
                }
            }

            return ['outcome' => 'rejected', 'error_code' => 'generation_incomplete'];
        }
        if (in_array($name, SiteCatalog::FRAMES, true) && $response instanceof Response) {
            abort_unless($response->isSuccessful(), $response->getStatusCode());
            $html = (string) $response->getContent();

            return $this->download(response()->stream(static function () use ($html) {
                echo $html;
            }), $offset, false);
        }
        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse) {
            return $this->download($response, $offset, in_array($name, ['distribution.download-package', 'link-pool.import.errors'], true));
        }
        if ($response instanceof RedirectResponse) {
            if ($session->has('system_updater_error')) {
                return ['outcome' => 'rejected', 'error' => $this->fields($session->get('system_updater_error'))];
            }
            $lookup = [];
            if ($name === 'system-updates.updater.submit') {
                // The redirect records the submission attempt. Only the host receipt can establish the outcome.
                parse_str((string) parse_url($response->getTargetUrl(), PHP_URL_QUERY), $lookup);
                $lookup = ['parameters' => Arr::only($lookup, ['request']), 'host_receipt_required' => true];
            }
            $errors = $session->get('errors');
            if ($errors && $errors->hasBag('friend_links') && $errors->getBag('friend_links')->any()) {
                return ['outcome' => 'rejected', 'errors' => $this->fields($errors->getBag('friend_links')->getMessages()), 'reload_required' => $session->get('friend_links_reload_required')];
            }
            if ($errors && $errors->any()) {
                return ['outcome' => 'rejected', 'errors' => $this->fields($errors->getBag('default')->getMessages())] + $this->fields($session->only(['message', 'warning'])) + $lookup;
            }
            $data = $lookup + $session->only(['theme_library_retained', 'friend_links_saved', 'link_pool_message', 'message', 'success', 'warning', 'image_upload', 'bulk_results', 'topic_form_saved', 'topic_batch_transfer']);
            if ($session->has('error')) {
                return ['outcome' => 'rejected', 'message' => $session->get('error')];
            }
            if ($name === 'api-tokens.store') {
                $secret = $session->pull('new_api_token');
                abort_unless(is_string($secret) && $secret !== '', 409);

                return ['one_time_secret' => $secret, 'token_id' => (int) Str::before($secret, '|')] + $data;
            }
            if ($name === 'system-updates.updater.action-plan') {
                $data['plan'] = $this->fields($session->get('coordinated_updater_plan'));
                abort_unless(is_array($data['plan']), 409);
            }
            $url = $response->getTargetUrl();
            $data['location'] = parse_url($url, PHP_URL_PATH);
            if ($name === 'site-settings.theme-packages.imports.store') {
                $data['package_handle'] = basename($data['location']);
                unset($data['location']);
            }
            parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
            $data['parameters'] = Arr::only($query, ['request', 'ai_run', 'site', 'fromBatch', 'jobId', 'run_id', 'page', 'content_type']);
            if (isset($data['bulk_results'])) {
                $data['failed_count'] = count(array_filter($data['bulk_results'], fn ($row) => ! $row['ok']));
            }

            $safe = $this->fields($data);
            if (in_array($name, ['distribution.store', 'distribution.reveal-secret', 'distribution.rotate-secret'], true) && $session->has('distribution_secret')) {
                $issued = $session->pull('distribution_secret');
                $safe += Arr::only($issued, ['key_id', 'endpoint_url']);
                $safe['one_time_secret'] = $issued['secret'];
            }

            return $safe;
        }
        if ($response instanceof JsonResponse) {
            $data = $response->getData(true);
            if (! $response->isSuccessful() || ($data['success'] ?? true) === false) {
                if (! request()->isMethod('GET')) {
                    return ['outcome' => 'rejected', 'http_status' => $response->getStatusCode(), 'message' => $data['message'] ?? '操作未完成', 'errors' => $this->fields($data['errors'] ?? [])];
                }
                throw new ApiException('content_rejected', (string) ($data['message'] ?? '操作未完成'), $response->isSuccessful() ? 422 : $response->getStatusCode());
            }
            if (isset($data['totals'])) {
                $data['failed_count'] = array_sum(Arr::only($data['totals'], ['failed', 'blocked', 'conflict']));
            }

            $value = is_array($data['data'] ?? null) && count($data) === 1 ? $data['data'] : $data;
            $safe = $this->fields($value);
            if ($name === 'ai-workspace.protected-actions.execute' && isset($value['one_time_secret'])) {
                $safe['one_time_secret'] = $value['one_time_secret'];
            }

            return $name === 'ai-workspace.conversations.index' && array_is_list($safe) ? ['items' => $safe] : $safe;
        }
        if ($response instanceof Response) {
            $response = $response->getOriginalContent();
        }
        abort_unless($response instanceof View, 409);

        return $this->view($actor, $response, $name);
    }

    private function events(string $stream, string $terminal): array
    {
        $events = [];
        $type = null;
        $completed = false;
        $failed = false;
        foreach (explode("\n", $stream) as $line) {
            $line = trim($line);
            if (str_starts_with($line, 'event:')) {
                $type = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $data = json_decode(trim(substr($line, 5)), true);
                $event = $type ?? $data['type'] ?? null;
                $type = null;
                if (! is_array($data) || ! is_string($event) || $event === 'reasoning') {
                    continue;
                }
                $completed = $completed || $event === $terminal;
                $failed = $failed || $event === 'error';
                $events[] = ['type' => $event] + $this->fields($data);
            }
        }

        return ['events' => $events] + ($completed && ! $failed ? [] : ['outcome' => 'rejected', 'error_code' => 'generation_incomplete']);
    }

    private function download(BinaryFileResponse|StreamedResponse $response, int $offset, bool $private): array
    {
        $stream = $response instanceof BinaryFileResponse ? fopen($response->getFile()->getPathname(), 'rb') : tmpfile();
        abort_unless($stream, 503);
        try {
            if ($response instanceof StreamedResponse) {
                ob_start(static function ($chunk) use ($stream) {
                    if (fwrite($stream, $chunk) !== strlen($chunk)) {
                        throw new \RuntimeException('Download staging failed');
                    }

                    return '';
                }, 65536);
                try {
                    $response->sendContent();
                } finally {
                    ob_end_clean();
                }
            }
            $size = fstat($stream)['size'];
            abort_if($offset > $size, 422);
            rewind($stream);
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);
            abort_unless(fseek($stream, $offset) === 0, 503);
            if ($private) {
                abort_if($size > 24 * 1024 * 1024, 413);

                return ['one_time_file' => base64_encode(stream_get_contents($stream)), 'size' => $size, 'sha256' => hash_final($hash)];
            }
            $bytes = stream_get_contents($stream, 2097152);
            $end = $offset + strlen($bytes);

            return ['bytes' => base64_encode($bytes), 'size' => $size, 'sha256' => hash_final($hash), 'next' => $end < $size ? $end : null];
        } finally {
            fclose($stream);
        }
    }
}
