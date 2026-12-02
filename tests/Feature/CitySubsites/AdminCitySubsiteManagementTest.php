<?php

namespace Tests\Feature\CitySubsites;

use App\Models\Admin;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Models\CitySubsiteConfig;
use App\Models\Topic;
use App\Services\CitySubsites\ChinaRegionImportService;
use App\Services\CitySubsites\CitySubsiteManagerService;
use App\Services\CitySubsites\CitySubsiteRolloutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminCitySubsiteManagementTest extends TestCase
{
    use RefreshDatabase;

    private Admin $superAdmin;

    private Author $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->superAdmin = Admin::query()->create([
            'username' => 'city_super',
            'email' => 'city_super@example.test',
            'password' => Hash::make('Secret123456!'),
            'role' => 'super_admin',
            'status' => 'active',
        ]);
        $this->author = Author::query()->create([
            'name' => '测试作者',
            'email' => 'author@example.test',
        ]);
        app(ChinaRegionImportService::class)->import();
    }

    public function test_admin_can_configure_bind_rollout_and_reconcile_city_subsites(): void
    {
        $this->actingAs($this->superAdmin, 'admin');

        $this->get(route('admin.distribution.city-subsites.index'))
            ->assertOk()
            ->assertSee('勾选绑定城市');

        // Verify select controls do not use pr-2/pr-3/px-2/px-3 that conflict with admin-controls.css
        $settingsResponse = $this->get(route('admin.distribution.city-subsites.settings'))->assertOk();
        $this->assertDoesNotMatchRegularExpression('/<select[^>]*class="[^"]*\b(?:pr-[1-4]|px-[1-4])\b/', $settingsResponse->getContent());

        // Save config: enable wildcard, daily_batch=2, indexing gate enabled
        $this->put(route('admin.distribution.city-subsites.settings.update'), [
            'name' => '主站全国城市分站',
            'enabled' => '1',
            'root_domain' => 'demo-geo.test',
            'scheme' => 'https',
            'reserved_subdomains' => 'www, admin, api, m',
            'rollout_mode' => 'daily_batch',
            'daily_rollout_limit' => 2,
            'rollout_order' => 'tier_first',
            'rollout_time_window' => '00:00-23:59',
            'indexing_gate_enabled' => '1',
            'min_articles_before_index' => 1,
            'theme_mode' => 'inherit_primary',
        ])->assertRedirect(route('admin.distribution.city-subsites.settings'));

        $config = CitySubsiteConfig::query()->firstOrFail();
        $this->assertTrue($config->enabled);
        $this->assertSame('demo-geo.test', $config->root_domain);
        $this->assertSame(2, $config->daily_rollout_limit);

        // Test 3-level region lazy API
        $this->getJson(route('admin.city-regions.index'))
            ->assertOk()
            ->assertJsonPath('mode', 'provinces');

        $this->getJson(route('admin.city-regions.index', ['province' => '320000']))
            ->assertOk()
            ->assertJsonPath('mode', 'cities');

        $this->getJson(route('admin.city-regions.index', ['search' => 'kunshan']))
            ->assertOk()
            ->assertJsonFragment(['adcode' => '320583', 'default_slug' => 'kunshan']);

        // Bind 4 cities (Suzhou, Nanjing, Wuxi, Kunshan)
        $this->post(route('admin.distribution.city-subsites.bind'), [
            'adcodes' => ['320500', '320100', '320200', '320583'],
        ])->assertRedirect(route('admin.distribution.city-subsites.index'));

        $this->assertSame(4, CitySubsite::query()->where('config_id', $config->id)->count());
        $this->assertSame(4, CitySubsite::query()->where('status', CitySubsite::STATUS_PLANNED)->count());

        // Run scheduled rollout -> should launch exactly 2 into warming (because indexing_gate_enabled = true)
        $rolloutResult = app(CitySubsiteRolloutService::class)->runScheduled($config->id, null, null, 'scheduled');
        $this->assertSame(2, $rolloutResult['launched']);
        $this->assertSame(2, CitySubsite::query()->where('status', CitySubsite::STATUS_WARMING)->count());
        $this->assertSame(2, CitySubsite::query()->where('status', CitySubsite::STATUS_PLANNED)->count());

        // Running again same day respects daily quota (0 launched)
        $secondRun = app(CitySubsiteRolloutService::class)->runScheduled($config->id, null, null, 'scheduled');
        $this->assertSame(0, $secondRun['launched']);

        // Publish 1 article to a warming subsite -> reconcile promotes it to online + index
        $warming = CitySubsite::query()->where('status', CitySubsite::STATUS_WARMING)->firstOrFail();
        $category = Category::query()->create(['name' => '资讯', 'slug' => 'news']);
        $article = Article::query()->create([
            'title' => '测试文章',
            'slug' => 'test-article-reconcile',
            'content' => '正文',
            'category_id' => $category->id,
            'author_id' => $this->author->id,
            'status' => 'published',
            'review_status' => 'approved',
            'published_at' => now(),
        ]);
        CitySubsiteArticle::query()->create([
            'city_subsite_id' => $warming->id,
            'article_id' => $article->id,
            'status' => CitySubsiteArticle::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $reconciled = app(CitySubsiteRolloutService::class)->reconcile();
        $this->assertSame(1, $reconciled['promoted']);
        $warming->refresh();
        $this->assertSame(CitySubsite::STATUS_ONLINE, $warming->status);
        $this->assertSame(CitySubsite::INDEXING_INDEX, $warming->indexing_status);
    }

    public function test_subsite_content_management_articles_topics_and_intros(): void
    {
        $this->actingAs($this->superAdmin, 'admin');

        $manager = app(CitySubsiteManagerService::class);
        $config = $manager->getOrCreatePrimaryConfig($this->superAdmin->id);
        $manager->bindRegions($config, ['320500', '320583']);

        $suzhou = CitySubsite::query()->where('region_adcode', '320500')->firstOrFail();
        $category = Category::query()->create(['name' => '案例', 'slug' => 'cases']);
        $article = Article::query()->create([
            'title' => '原始主站文章标题',
            'slug' => 'origin-article',
            'content' => '原始正文',
            'category_id' => $category->id,
            'author_id' => $this->author->id,
            'status' => 'published',
            'review_status' => 'approved',
            'published_at' => now(),
        ]);

        // Manual assign article to Suzhou with title template
        $this->post(route('admin.subsite-contents.articles.manual-assign'), [
            'article_id' => $article->id,
            'adcodes' => ['320500'],
            'title_template' => '{city_short}{title}',
        ])->assertRedirect();

        $mapping = CitySubsiteArticle::query()->where('city_subsite_id', $suzhou->id)->where('article_id', $article->id)->firstOrFail();
        $this->assertSame('苏州原始主站文章标题', $mapping->custom_title);

        // Edit subsite article independently
        $this->put(route('admin.subsite-contents.articles.update', $mapping), [
            'status' => 'published',
            'custom_title' => '苏州定制标题',
            'custom_content' => '苏州定制正文',
        ])->assertRedirect();

        $this->assertSame('苏州定制标题', $mapping->fresh()->custom_title);
        $this->assertSame('原始主站文章标题', $article->fresh()->title);

        // Copy primary topic to Suzhou & Kunshan
        $primaryTopic = Topic::query()->create([
            'site_key' => 'primary',
            'slug' => 'geo-playbook',
            'title' => 'GEO 实战指南',
            'normalized_title_key' => 'geo-playbook',
            'draft_payload' => ['title' => 'GEO 实战指南', 'intro' => '{city}专属导读'],
        ]);

        $this->post(route('admin.subsite-contents.topics.copy'), [
            'source_topic_id' => $primaryTopic->id,
            'adcodes' => ['320500', '320583'],
            'title_template' => '{city_short}{topic}',
            'publish_immediately' => '1',
        ])->assertRedirect();

        $this->assertSame(2, Topic::query()->where('site_key', 'like', 'city:%')->count());
        $this->assertDatabaseHas('topics', [
            'site_key' => $suzhou->siteKey(),
            'title' => '苏州GEO 实战指南',
        ]);

        // Edit city intro & view all 3 tabs
        $this->put(route('admin.subsite-contents.intros.update', $suzhou), [
            'intro_title' => '关于苏州本地团队',
            'intro_summary' => '苏州定制简介',
            'intro_content' => '## 苏州定制介绍',
        ])->assertRedirect();

        $this->assertSame('manual', $suzhou->fresh()->intro_source);
        $this->get(route('admin.subsite-contents.index', ['tab' => 'articles']))->assertOk();
        $this->get(route('admin.subsite-contents.index', ['tab' => 'topics']))->assertOk();
        $this->get(route('admin.subsite-contents.index', ['tab' => 'intros']))->assertOk();

        // Low-privilege client admin without articles.manage cannot mutate subsite contents
        $clientAdmin = Admin::query()->create([
            'username' => 'city_client_ro',
            'email' => 'city_client_ro@example.test',
            'password' => Hash::make('Secret123456!'),
            'role' => 'client',
            'status' => 'active',
        ]);
        $this->actingAs($clientAdmin, 'admin')
            ->put(route('admin.subsite-contents.intros.update', $suzhou), [
                'intro_title' => '越权修改',
            ])
            ->assertForbidden();
    }
}
