<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AiConversation;
use App\Models\AiModel;
use App\Models\AiSourceProvider;
use App\Models\Article;
use App\Models\ArticleAiOptimizationRun;
use App\Models\ArticleAiQualityCheck;
use App\Models\ArticleDistribution;
use App\Models\Author;
use App\Models\Category;
use App\Models\ChinaRegion;
use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Models\CitySubsiteConfig;
use App\Models\DistributionChannel;
use App\Models\EnterpriseKnowledgeProject;
use App\Models\ImageLibrary;
use App\Models\KeywordLibrary;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeFactGenerationRun;
use App\Models\KnowledgeFactLibrary;
use App\Models\LeadForm;
use App\Models\LeadSubmission;
use App\Models\LinkPoolThemeAdaptation;
use App\Models\ManualPublication;
use App\Models\Project;
use App\Models\Prompt;
use App\Models\SiteThemeReplication;
use App\Models\SystemUpdateBackup;
use App\Models\SystemUpdateRun;
use App\Models\Task;
use App\Models\TitleGenerationRun;
use App\Models\TitleLibrary;
use App\Models\TopicBuildRun;
use App\Models\TopicImportBatch;
use App\Models\UrlChangeRequest;
use App\Models\UrlImportJob;
use App\Services\Admin\SiteThemePackageService;
use App\Services\Topics\TopicService;
use App\Support\AdminUiRegistry;
use Database\Seeders\UiV3ReviewSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ThemePackageFixture;
use Tests\TestCase;

class AdminUiV3FullPageSmokeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('admin_activity_logs')) {
            Schema::create('admin_activity_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('admin_id')->nullable();
                $table->string('admin_username', 50);
                $table->string('admin_role', 20)->default('admin');
                $table->string('action', 120);
                $table->string('request_method', 10)->default('POST');
                $table->string('page')->default('');
                $table->string('target_type', 50)->default('');
                $table->unsignedBigInteger('target_id')->nullable();
                $table->string('ip_address', 64)->default('');
                $table->text('details')->default('');
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function test_every_v3_shell_page_renders_with_review_fixtures(): void
    {
        Storage::fake('local');
        config()->set('geoflow.admin_ui_v3_enabled', true);
        config()->set('geoflow.update_center_enabled', true);
        config()->set('geoflow.hosted_sites.enabled', true);
        config()->set('geoflow.hosted_sites.root_domains', ['ui-v3-review.test']);
        $this->seed(UiV3ReviewSeeder::class);

        $admin = Admin::query()->where('username', 'ui_v3_reviewer')->firstOrFail();
        $parameters = $this->routeParameters() + $this->themePackageParameters($admin);
        $registry = app(AdminUiRegistry::class);
        $shellRoutes = collect(Route::getRoutes())
            ->filter(fn (LaravelRoute $route): bool => in_array('GET', $route->methods(), true))
            ->filter(fn (LaravelRoute $route): bool => is_string($route->getName())
                && $registry->routeClassification($route->getName()) === 'shell')
            ->sortBy(fn (LaravelRoute $route): string => (string) $route->getName())
            ->values();

        $this->assertCount(141, $shellRoutes);

        foreach ($shellRoutes as $route) {
            $routeName = (string) $route->getName();
            $response = $this
                ->withSession([Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version])
                ->actingAs($admin, 'admin')
                ->get(route($routeName, $parameters[$routeName] ?? []));

            $this->assertSame(200, $response->status(), $routeName);
            $response->assertSee('data-gf-shell', false, $routeName);
            $response->assertSee('data-admin-product-footer', false, $routeName);

            $document = new \DOMDocument;
            @$document->loadHTML((string) $response->getContent());
            $xpath = new \DOMXPath($document);
            $headings = $xpath->query('//main[@id="main-content"]//h1');
            $topbarIdentities = $xpath->query('//*[@data-gf-topbar-identity]');
            $content = $xpath->query('//main[@id="main-content"]//*[@data-gf-page-heading]')?->item(0);
            $identity = $registry->pageIdentity($routeName);
            $settingsNavigations = $xpath->query('//*[@data-settings-navigation]');

            $this->assertSame(1, $headings?->length, $routeName.' must render exactly one page title');
            $this->assertSame(1, $topbarIdentities?->length, $routeName.' must render one topbar identity');
            $this->assertSame($identity['icon'], $topbarIdentities?->item(0)?->attributes?->getNamedItem('data-page-icon')?->nodeValue, $routeName);
            $this->assertSame($identity['body_heading'], $content?->attributes?->getNamedItem('data-gf-page-heading')?->nodeValue, $routeName);
            $this->assertStringContainsString($identity['title'], $topbarIdentities?->item(0)?->textContent ?? '', $routeName);

            $showsSettingsNavigation = $registry->activeKey($routeName) === 'site_settings'
                && ! str_starts_with($routeName, 'admin.account.');
            $this->assertSame($showsSettingsNavigation ? 1 : 0, $settingsNavigations?->length, $routeName);

            if ($showsSettingsNavigation) {
                $settingsNavigation = $settingsNavigations?->item(0);
                $activeSettingsItems = $xpath->query('.//*[@aria-current="page"]', $settingsNavigation);
                $expectedActiveItem = collect($registry->settingsNavigation($admin, $routeName))
                    ->firstWhere('active', true);

                $this->assertIsArray($expectedActiveItem, $routeName);
                $this->assertSame(1, $activeSettingsItems?->length, $routeName);
                $this->assertSame(
                    $expectedActiveItem['key'],
                    $activeSettingsItems?->item(0)?->attributes?->getNamedItem('data-settings-navigation-item')?->nodeValue,
                    $routeName,
                );
            }
        }
    }

    public function test_all_auxiliary_admin_get_flows_match_the_registry_contract(): void
    {
        Storage::fake('local');
        config()->set('geoflow.admin_ui_v3_enabled', true);
        config()->set('geoflow.update_center_enabled', true);
        config()->set('geoflow.hosted_sites.enabled', true);
        config()->set('geoflow.hosted_sites.root_domains', ['ui-v3-review.test']);
        $this->seed(UiV3ReviewSeeder::class);

        $admin = Admin::query()->where('username', 'ui_v3_reviewer')->firstOrFail();
        $parameters = $this->routeParameters() + $this->themePackageParameters($admin);
        $registry = app(AdminUiRegistry::class);
        $routesByClassification = collect(Route::getRoutes())
            ->filter(fn (LaravelRoute $route): bool => in_array('GET', $route->methods(), true))
            ->filter(fn (LaravelRoute $route): bool => is_string($route->getName())
                && str_starts_with($route->getName(), 'admin.'))
            ->groupBy(fn (LaravelRoute $route): string => (string) $registry->routeClassification((string) $route->getName()));

        $this->assertCount(4, $routesByClassification->get('special', collect()));
        $this->assertCount(3, $routesByClassification->get('redirect', collect()));
        $this->assertCount(10, $routesByClassification->get('download', collect()));
        $this->assertCount(22, $routesByClassification->get('endpoint', collect()));

        $this->get(route('admin.login'))
            ->assertOk()
            ->assertDontSee('data-gf-shell', false);

        $authenticated = $this
            ->withSession([Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version])
            ->actingAs($admin, 'admin');
        $authenticated
            ->get(route('admin.site-settings.theme-replications.preview', $parameters['admin.site-settings.theme-replications.preview']))
            ->assertOk()
            ->assertDontSee('data-gf-shell', false);

        $authenticated
            ->get(route('admin.site-settings.theme-packages.preview.frame', $parameters['admin.site-settings.theme-packages.preview.frame']))
            ->assertOk()
            ->assertSee('Fixture home')
            ->assertDontSee('data-gf-shell', false);

        $authenticated
            ->get(route('admin.site-settings.themes.preview.frame', $parameters['admin.site-settings.themes.preview.frame']))
            ->assertOk()
            ->assertSee('Fixture home')
            ->assertDontSee('data-gf-shell', false);

        foreach ($routesByClassification->get('redirect', collect()) as $route) {
            $routeName = (string) $route->getName();
            $this
                ->withSession([Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version])
                ->actingAs($admin, 'admin')
                ->get(route($routeName, $parameters[$routeName] ?? []))
                ->assertRedirect();
        }

        foreach ($routesByClassification->get('endpoint', collect()) as $route) {
            $routeName = (string) $route->getName();
            $response = $this
                ->withSession([Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version])
                ->actingAs($admin, 'admin')
                ->get(route($routeName, $parameters[$routeName] ?? []));

            if ($routeName === 'admin.ai-prompts.tests.show') {
                $response->assertNotFound();

                continue;
            }

            $this->assertSame(200, $response->status(), $routeName);
            $identity = $registry->pageIdentity($routeName);
            if ($identity !== null) {
                $response
                    ->assertSee('data-gf-shell', false)
                    ->assertSee('data-page-icon="'.$identity['icon'].'"', false)
                    ->assertSee($identity['title']);
            }
        }

        foreach ($routesByClassification->get('download', collect()) as $route) {
            $routeName = (string) $route->getName();
            $response = $this
                ->withSession([Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version])
                ->actingAs($admin, 'admin')
                ->get(route($routeName, $parameters[$routeName] ?? []));

            if ($routeName === 'admin.articles.batch.export-markdown.download') {
                $response->assertForbidden();

                continue;
            }

            $this->assertContains($response->getStatusCode(), [200, 302], $routeName);
        }
    }

    public function test_review_fixture_pages_do_not_expose_raw_translation_keys(): void
    {
        Storage::fake('local');
        config()->set('geoflow.admin_ui_v3_enabled', true);
        config()->set('geoflow.update_center_enabled', true);
        $this->seed(UiV3ReviewSeeder::class);

        $admin = Admin::query()->where('username', 'ui_v3_reviewer')->firstOrFail();
        $parameters = $this->routeParameters();

        $this
            ->withSession([Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version])
            ->actingAs($admin, 'admin')
            ->get(route('admin.enterprise-knowledge.show', $parameters['admin.enterprise-knowledge.show']))
            ->assertOk()
            ->assertDontSee('admin.no_data');

        $this
            ->withSession([Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version])
            ->actingAs($admin, 'admin')
            ->get(route('admin.system-updates.index'))
            ->assertOk()
            ->assertDontSee('admin.system_updates.backup.status_completed');
    }

    public function test_special_layouts_and_error_recovery_pages_keep_v3_accessibility_contracts(): void
    {
        config()->set('geoflow.admin_ui_v3_enabled', true);

        $this->get(route('admin.login'))
            ->assertOk()
            ->assertSee('gf-login-v3', false)
            ->assertSee('aria-label="'.e(__('admin.login.language_label')).'"', false);

        $standardAdmin = Admin::query()->create([
            'username' => 'ui_v3_standard_reviewer',
            'password' => 'ui-v3-review-only',
            'email' => 'ui-v3-standard-reviewer@example.test',
            'display_name' => 'UI V3 Standard Reviewer',
            'role' => 'admin',
            'status' => 'active',
        ]);
        $this->actingAs($standardAdmin, 'admin')
            ->get(route('admin.distribution.index'))
            ->assertForbidden()
            ->assertSee('admin-error-v3.css', false)
            ->assertSee('403');

        $this->get('/admin/ui-v3-review-missing-page')
            ->assertNotFound()
            ->assertSee('admin-error-v3.css', false)
            ->assertSee('404');

        $serverError = view('errors.500')->render();
        $this->assertStringContainsString('admin-error-v3.css', $serverError);
        $this->assertStringContainsString('500', $serverError);
    }

    public function test_legacy_icon_controls_have_accessible_names(): void
    {
        Storage::fake('local');
        config()->set('geoflow.admin_ui_v3_enabled', true);
        $this->seed(UiV3ReviewSeeder::class);

        $admin = Admin::query()->where('username', 'ui_v3_reviewer')->firstOrFail();
        $parameters = $this->routeParameters();
        $authenticated = $this
            ->withSession([Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version])
            ->actingAs($admin, 'admin');

        $authenticated
            ->get(route('admin.keyword-libraries.detail', $parameters['admin.keyword-libraries.detail']))
            ->assertOk()
            ->assertSee('aria-label="'.e(__('admin.common.back')).'"', false)
            ->assertSee('aria-label="'.e(__('admin.common.delete')).'：', false);

        $model = AiModel::query()->where('name', UiV3ReviewSeeder::AI_MODEL_NAME)->firstOrFail();
        $authenticated
            ->get(route('admin.ai-models.edit', ['modelId' => $model->id]))
            ->assertOk()
            ->assertSee('aria-label="'.e(__('admin.common.back')).'"', false)
            ->assertSee('action="'.route('admin.ai-models.update', ['modelId' => $model->id]).'"', false)
            ->assertDontSee('id="modelModal"', false);
    }

    /** @return array<string, array<string, string>> */
    private function themePackageParameters(Admin $admin): array
    {
        $service = app(SiteThemePackageService::class);
        $inspection = $service->inspect(ThemePackageFixture::archive(ThemePackageFixture::files()), $admin->id);
        $service->install($admin->id, $inspection['token'], true);
        $export = $service->export('fixture-theme', $admin->id);

        return [
            'admin.site-settings.theme-packages.imports.show' => ['token' => $inspection['token']],
            'admin.site-settings.theme-packages.imports.file' => ['token' => $inspection['token'], 'fileIndex' => 0],
            'admin.site-settings.theme-packages.exports.download' => ['token' => $export['token']],
            'admin.site-settings.theme-packages.preview' => ['themeId' => 'fixture-theme'],
            'admin.site-settings.theme-packages.preview.frame' => ['themeId' => 'fixture-theme'],
            'admin.site-settings.themes.preview' => ['themeId' => 'fixture-theme'],
            'admin.site-settings.themes.preview.frame' => ['themeId' => 'fixture-theme'],
        ];
    }

    /** @return array<string, array<string, int|string>> */
    private function routeParameters(): array
    {
        $adaptation = LinkPoolThemeAdaptation::query()->create([
            'id' => (string) Str::uuid(),
            'site_key' => 'primary', 'theme_id' => 'default', 'admin_id' => Admin::query()->firstOrFail()->id,
            'status' => 'failed', 'phase' => 'failed', 'error_message' => 'Review fixture',
        ]);
        $admin = Admin::query()->where('username', 'ui_v3_reviewer')->firstOrFail();
        $aiConversation = AiConversation::query()->firstOrCreate([
            'id' => '01987f84-7f01-7000-8000-000000000001',
        ], [
            'participant_type' => $admin->getMorphClass(),
            'participant_id' => $admin->id,
            'title' => 'UI V3 AI Workspace Review',
        ]);
        $article = Article::query()->where('slug', 'ui-v3-review-article')->firstOrFail();
        $linkCampaignId = DB::table('link_campaigns')->insertGetId([
            'source_site_key' => 'primary', 'name' => 'UI V3 review campaign', 'mode' => 'manual',
            'status' => 'draft', 'source_rules_json' => '{}', 'exclusions_json' => '[]',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $author = Author::query()->where('email', 'ui-v3-review-author@example.test')->firstOrFail();
        $category = Category::query()->where('slug', 'ui-v3-review')->firstOrFail();
        $channel = DistributionChannel::query()->where('name', UiV3ReviewSeeder::CHANNEL_NAME)->firstOrFail();
        $hostedChannel = DistributionChannel::query()->where('name', UiV3ReviewSeeder::HOSTED_CHANNEL_NAME)->firstOrFail();
        $urlChange = UrlChangeRequest::query()->create([
            'admin_id' => $admin->id, 'auth_version' => $admin->auth_version,
            'operation' => 'primary', 'old_value' => '/article/{slug}', 'new_value' => '/{slug}.html',
            'status' => 'completed', 'versions' => [], 'sites' => [], 'summary' => [],
            'progress' => ['segments' => 0, 'rows' => 0], 'applied_at' => now(), 'finished_at' => now(),
        ]);
        $hostedUrlChange = $urlChange->replicate()->fill(['operation' => 'hosted', 'target_id' => $hostedChannel->id]);
        $hostedUrlChange->save();
        $distribution = ArticleDistribution::query()->where('idempotency_key', 'ui-v3-review-distribution')->firstOrFail();
        $managedProject = Project::query()->firstOrFail();
        $project = EnterpriseKnowledgeProject::query()->where('name', UiV3ReviewSeeder::ENTERPRISE_PROJECT_NAME)->firstOrFail();
        $imageLibrary = ImageLibrary::query()->where('name', UiV3ReviewSeeder::IMAGE_LIBRARY_NAME)->firstOrFail();
        $keywordLibrary = KeywordLibrary::query()->where('name', UiV3ReviewSeeder::KEYWORD_LIBRARY_NAME)->firstOrFail();
        $knowledgeBase = KnowledgeBase::query()->where('name', UiV3ReviewSeeder::KNOWLEDGE_BASE_NAME)->firstOrFail();
        $factLibrary = KnowledgeFactLibrary::query()->firstOrCreate(['knowledge_base_id' => $knowledgeBase->id]);
        $factGenerationRun = KnowledgeFactGenerationRun::query()->firstOrCreate([
            'library_id' => $factLibrary->id,
            'request_key' => '01987f84-7f01-7000-8000-000000000103',
        ], [
            'mode' => 'initial', 'target_count' => 1, 'source_hash' => str_repeat('0', 64),
            'base_working_version' => 1, 'status' => 'completed', 'completed_at' => now(),
        ]);
        $leadForm = LeadForm::query()->where('slug', UiV3ReviewSeeder::LEAD_FORM_SLUG)->firstOrFail();
        $lead = LeadSubmission::query()->where('source_url', UiV3ReviewSeeder::LEAD_SOURCE_URL)->firstOrFail();
        $publication = ManualPublication::query()->where('target_url', UiV3ReviewSeeder::PUBLICATION_TARGET_URL)->firstOrFail();
        $model = AiModel::query()->where('name', UiV3ReviewSeeder::AI_MODEL_NAME)->firstOrFail();
        $sourceProvider = AiSourceProvider::query()->firstOrFail();
        $prompt = Prompt::query()->where('type', 'content')->firstOrFail();
        $run = SystemUpdateRun::query()->where('run_uuid', UiV3ReviewSeeder::UPDATE_RUN_UUID)->firstOrFail();
        $backup = SystemUpdateBackup::query()->where('backup_uuid', UiV3ReviewSeeder::BACKUP_UUID)->firstOrFail();
        $task = Task::query()->where('name', UiV3ReviewSeeder::TASK_NAME)->firstOrFail();
        $titleLibrary = TitleLibrary::query()->where('name', UiV3ReviewSeeder::TITLE_LIBRARY_NAME)->firstOrFail();
        $titleGenerationRun = TitleGenerationRun::query()->firstOrCreate([
            'title_library_id' => $titleLibrary->id,
            'status' => TitleGenerationRun::STATUS_COMPLETED,
        ], [
            'created_by_admin_id' => $admin->id,
            'requested_count' => 1,
            'batch_size' => 1,
            'model_request_budget' => 3,
            'title_style' => 'professional',
            'locale' => 'zh_CN',
            'keyword_snapshot' => ['GEO 内容工程'],
            'completed_at' => now(),
        ]);
        $import = UrlImportJob::query()->where('normalized_url', UiV3ReviewSeeder::IMPORT_URL)->firstOrFail();
        $replicationId = (int) SiteThemeReplication::query()
            ->where('theme_id', UiV3ReviewSeeder::THEME_ID)
            ->value('id');
        $qualityCheck = ArticleAiQualityCheck::query()->create([
            'article_id' => $article->id,
            'task_id' => $article->task_id,
            'prompt_id' => $prompt->id,
            'ai_model_id' => $model->id,
            'request_key' => '01987f84-7f01-7000-8000-000000000101',
            'status' => 'completed',
            'decision' => 'passed',
            'score' => 88,
            'article_snapshot' => [
                'title' => $article->title,
                'excerpt' => $article->excerpt,
                'content' => $article->content,
                'keywords' => $article->keywords,
                'meta_description' => $article->meta_description,
            ],
            'input_fingerprint' => hash('sha256', 'ui-v3-optimization-check'),
            'algorithm_version' => 'ui-v3-test',
            'evaluation_mode' => 'optimization_candidate',
            'inspection_scope' => 'full',
            'gate_applied' => false,
        ]);
        $optimizationRun = ArticleAiOptimizationRun::query()->create([
            'article_id' => $article->id,
            'task_id' => $article->task_id,
            'source_check_id' => $qualityCheck->id,
            'best_check_id' => $qualityCheck->id,
            'request_key' => '01987f84-7f01-7000-8000-000000000102',
            'trigger' => ArticleAiOptimizationRun::TRIGGER_ADMIN_MANUAL,
            'strategy' => 'excellent_80',
            'target_score' => 80,
            'status' => ArticleAiOptimizationRun::STATUS_CANDIDATE_READY,
            'base_article_hash' => hash('sha256', 'ui-v3-optimization-base'),
            'candidate_hash' => hash('sha256', 'ui-v3-optimization-candidate'),
            'policy_hash' => hash('sha256', 'ui-v3-optimization-policy'),
        ]);

        $topic = app(TopicService::class)->create('primary', ['title' => 'UI V3 topic review', 'intro' => 'Topic review fixture'], $admin->id);
        $revision = $topic->revisions()->create(['number' => 1, 'draft_version' => 1, 'payload' => $topic->draft_payload, 'created_by_admin_id' => $admin->id, 'created_at' => now()]);
        $batch = TopicImportBatch::query()->create(['request_key' => (string) Str::uuid(), 'owner_admin_id' => $admin->id, 'site_key' => 'primary', 'settings' => ['mode' => 'draft', 'after' => 'draft_only'], 'rows' => [], 'status' => 'completed']);
        $topicRun = TopicBuildRun::query()->create(['request_key' => (string) Str::uuid(), 'site_key' => 'primary', 'topic_id' => $topic->id, 'owner_admin_id' => $admin->id, 'identity' => [], 'input' => [], 'status' => 'completed', 'phase' => 'finished', 'result' => [], 'finished_at' => now()]);

        $cityProvince = ChinaRegion::query()->firstOrCreate(['adcode' => '320000'], [
            'parent_adcode' => null, 'level' => 1, 'region_kind' => 'province', 'name' => '江苏省', 'short_name' => '江苏',
            'province_short_name' => '江苏', 'pinyin' => 'jiangsu', 'pinyin_short' => 'js', 'default_slug' => 'jiangsu',
            'province_adcode' => '320000', 'city_adcode' => null, 'tier' => 1, 'is_hk_mo_tw' => false, 'sort_order' => 1,
        ]);
        $cityRegion = ChinaRegion::query()->firstOrCreate(['adcode' => '320500'], [
            'parent_adcode' => $cityProvince->adcode, 'level' => 2, 'region_kind' => 'prefecture', 'name' => '苏州市', 'short_name' => '苏州',
            'province_short_name' => '江苏', 'pinyin' => 'suzhou', 'pinyin_short' => 'sz', 'default_slug' => 'suzhou',
            'province_adcode' => '320000', 'city_adcode' => '320500', 'tier' => 2, 'is_hk_mo_tw' => false, 'sort_order' => 2,
        ]);
        $cityConfig = CitySubsiteConfig::query()->firstOrCreate(['target_type' => CitySubsiteConfig::TARGET_PRIMARY], [
            'name' => 'UI V3 城市分站', 'enabled' => true, 'root_domain' => 'ui-v3-city.test',
        ]);
        $citySubsite = CitySubsite::query()->firstOrCreate([
            'config_id' => $cityConfig->id,
            'region_adcode' => $cityRegion->adcode,
        ], [
            'slug' => 'suzhou', 'hostname' => 'suzhou.ui-v3-city.test',
            'status' => CitySubsite::STATUS_ONLINE, 'indexing_status' => CitySubsite::INDEXING_INDEX,
        ]);
        $citySubsiteArticle = CitySubsiteArticle::query()->firstOrCreate([
            'city_subsite_id' => $citySubsite->id,
            'article_id' => $article->id,
        ], [
            'source_type' => CitySubsiteArticle::SOURCE_MANUAL,
            'status' => CitySubsiteArticle::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        return [
            'admin.link-pool.theme-adaptations.show' => ['adaptationId' => $adaptation->id],
            'admin.link-pool.campaigns.edit' => ['campaignId' => $linkCampaignId],
            'admin.ai-workspace.conversations.show' => ['conversation' => $aiConversation->id],
            'admin.url-changes.show' => ['urlChange' => $urlChange->id],
            'admin.url-changes.status' => ['urlChange' => $urlChange->id],
            'admin.url-changes.articles' => ['urlChange' => $urlChange->id],
            'admin.url-changes.download' => ['urlChange' => $urlChange->id],
            'admin.site-settings.article-permalink.migration-map' => ['change_id' => $urlChange->id],
            'admin.articles.edit' => ['articleId' => $article->id],
            'admin.articles.ai-quality.status' => ['articleId' => $article->id],
            'admin.articles.ai-quality.optimization.candidate' => [
                'articleId' => $article->id,
                'runId' => $optimizationRun->id,
            ],
            'admin.ai-models.edit' => ['modelId' => $model->id],
            'admin.ai-source-providers.edit' => ['providerId' => $sourceProvider->id],
            'admin.ai-prompts.edit' => ['promptId' => $prompt->id],
            'admin.ai-prompts.test-options' => ['promptId' => $prompt->id, 'kind' => 'knowledge'],
            'admin.ai-prompts.tests.show' => ['promptId' => $prompt->id, 'runId' => '01987f84-7f01-7000-8000-000000000104'],
            'admin.admin-users.edit' => ['adminId' => $admin->id],
            'admin.articles.batch.export-markdown.download' => [
                'exportToken' => str_repeat('A', 40),
                'owner' => $admin->id,
                'filename' => 'geoflow-articles-20260827-120000.zip',
            ],
            'admin.authors.detail' => ['authorId' => $author->id],
            'admin.authors.edit' => ['authorId' => $author->id],
            'admin.categories.edit' => ['categoryId' => $category->id],
            'admin.distribution.article.edit' => ['distributionId' => $distribution->id],
            'admin.distribution.city-subsites.show' => ['citySubsite' => $citySubsite->id],
            'admin.subsite-contents.articles.edit' => ['item' => $citySubsiteArticle->id],
            'admin.subsite-contents.intros.edit' => ['subsite' => $citySubsite->id],
            'admin.distribution.delete' => ['channelId' => $channel->id],
            'admin.distribution.edit' => ['channelId' => $channel->id],
            'admin.distribution.hosted-sites.edit' => ['hostedSite' => $hostedChannel->id],
            'admin.distribution.hosted-sites.article-permalink.migration-map' => ['hostedSite' => $hostedChannel->id, 'change_id' => $hostedUrlChange->id],
            'admin.distribution.hosted-sites.show' => ['hostedSite' => $hostedChannel->id],
            'admin.distribution.show' => ['channelId' => $channel->id],
            'admin.distribution.sync-settings.preview' => ['channelId' => $channel->id],
            'admin.enterprise-knowledge.show' => ['projectId' => $project->id],
            'admin.enterprise-knowledge.status' => ['projectId' => $project->id],
            'admin.image-libraries.detail' => ['libraryId' => $imageLibrary->id],
            'admin.image-libraries.edit' => ['libraryId' => $imageLibrary->id],
            'admin.image-libraries.images.create' => ['libraryId' => $imageLibrary->id],
            'admin.keyword-libraries.detail' => ['libraryId' => $keywordLibrary->id],
            'admin.keyword-libraries.edit' => ['libraryId' => $keywordLibrary->id],
            'admin.keyword-libraries.import.create' => ['libraryId' => $keywordLibrary->id],
            'admin.keyword-libraries.keywords.create' => ['libraryId' => $keywordLibrary->id],
            'admin.knowledge-bases.detail' => ['knowledgeBaseId' => $knowledgeBase->id],
            'admin.knowledge-bases.chunks.index' => ['knowledgeBaseId' => $knowledgeBase->id],
            'admin.knowledge-bases.edit' => ['knowledgeBaseId' => $knowledgeBase->id],
            'admin.knowledge-bases.facts.index' => ['knowledgeBaseId' => $knowledgeBase->id],
            'admin.knowledge-bases.fact-generation.show' => ['knowledgeBaseId' => $knowledgeBase->id, 'runId' => $factGenerationRun->id],
            'admin.lead-forms.edit' => ['formId' => $leadForm->id],
            'admin.leads.show' => ['submissionId' => $lead->id],
            'admin.manual-publications.edit' => ['manualPublicationId' => $publication->id],
            'admin.manual-publications.show' => ['manualPublicationId' => $publication->id],
            'admin.projects.show' => ['project' => $managedProject->id],
            'admin.projects.edit' => ['project' => $managedProject->id],
            'admin.site-settings.theme-replications.show' => ['replicationId' => $replicationId],
            'admin.site-settings.theme-replications.package' => ['replicationId' => $replicationId],
            'admin.site-settings.theme-replications.preview' => ['replicationId' => $replicationId, 'page' => 'home'],
            'admin.site-settings.theme-replications.status' => ['replicationId' => $replicationId],
            'admin.system-updates.backups.show' => ['backupUuid' => $backup->backup_uuid],
            'admin.system-updates.runs.show' => ['runUuid' => $run->run_uuid],
            'admin.tasks.edit' => ['taskId' => $task->id],
            'admin.topics.articles' => ['topic' => $topic->id, 'form_key' => 'ui-v3-topic-review'],
            'admin.topics.edit' => ['topic' => $topic->id],
            'admin.topics.preview' => ['topic' => $topic->id],
            'admin.topics.history' => ['topic' => $topic->id],
            'admin.topics.revisions.preview' => ['topic' => $topic->id, 'revision' => $revision->id],
            'admin.topics.paths.edit' => ['topic' => $topic->id],
            'admin.topics.batches.show' => ['batch' => $batch->id],
            'admin.topics.batches.status' => ['batch' => $batch->id],
            'admin.topics.runs.show' => ['run' => $topicRun->id],
            'admin.topics.runs.status' => ['run' => $topicRun->id],

            'admin.title-libraries.ai-generate' => ['libraryId' => $titleLibrary->id],
            'admin.title-libraries.ai-generate.status' => ['libraryId' => $titleLibrary->id, 'runId' => $titleGenerationRun->id],
            'admin.title-libraries.detail' => ['libraryId' => $titleLibrary->id],
            'admin.title-libraries.edit' => ['libraryId' => $titleLibrary->id],
            'admin.title-libraries.import.create' => ['libraryId' => $titleLibrary->id],
            'admin.title-libraries.titles.create' => ['libraryId' => $titleLibrary->id],
            'admin.url-import.show' => ['jobId' => $import->id],
            'admin.url-import.status' => ['jobId' => $import->id],
            'admin.locale.switch' => ['locale' => 'zh_CN'],
        ];
    }
}
