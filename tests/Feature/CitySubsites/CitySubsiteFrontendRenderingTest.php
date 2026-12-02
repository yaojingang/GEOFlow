<?php

namespace Tests\Feature\CitySubsites;

use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\ChinaRegion;
use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Models\CitySubsiteConfig;
use App\Models\Topic;
use App\Models\TopicRevision;
use App\Services\CitySubsites\ChinaRegionImportService;
use App\Services\Site\CitySubsiteResolver;
use App\Services\Topics\TopicPayload;
use App\Support\Site\CitySubsiteHostPolicy;
use App\Support\Site\SiteSettingsBag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class CitySubsiteFrontendRenderingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        SiteSettingsBag::forget();
        CitySubsiteHostPolicy::forgetCache();
        config([
            'app.url' => 'https://www.example.test',
            'geoflow.site_url' => 'https://www.example.test',
            'geoflow.site_name' => '移山科技',
            'geoflow.hosted_sites.primary_hosts' => ['www.example.test', 'example.test'],
        ]);
    }

    public function test_built_in_china_region_dataset_imports_cleanly_with_disambiguated_slugs(): void
    {
        $count = app(ChinaRegionImportService::class)->import();

        $this->assertGreaterThan(3000, $count);
        $this->assertSame('suzhou', ChinaRegion::query()->find('320500')?->default_slug);
        $this->assertSame('ahsuzhou', ChinaRegion::query()->find('341300')?->default_slug);
        $this->assertSame('fuzhou', ChinaRegion::query()->find('350100')?->default_slug);
        $this->assertSame('jxfuzhou', ChinaRegion::query()->find('361000')?->default_slug);
        $this->assertSame('kunshan', ChinaRegion::query()->find('320583')?->default_slug);
        $this->assertTrue((bool) ChinaRegion::query()->find('810100')?->is_hk_mo_tw);
        $this->assertFalse((bool) ChinaRegion::query()->find('320500')?->is_hk_mo_tw);
    }

    public function test_wildcard_host_resolution_surface_isolation_and_status_lifecycle(): void
    {
        app(ChinaRegionImportService::class)->import();

        $config = CitySubsiteConfig::query()->create([
            'enabled' => true,
            'root_domain' => 'example.test',
            'scheme' => 'https',
            'seo_rules' => CitySubsiteConfig::defaultSeoRules(),
            'url_rules' => CitySubsiteConfig::defaultUrlRules(),
            'interlink_rules' => CitySubsiteConfig::defaultInterlinkRules(),
            'city_intro_template' => CitySubsiteConfig::defaultCityIntroTemplate(),
        ]);

        $suzhou = CitySubsite::query()->create([
            'config_id' => $config->id,
            'region_adcode' => '320500',
            'slug' => 'suzhou',
            'hostname' => 'suzhou.example.test',
            'status' => CitySubsite::STATUS_ONLINE,
            'indexing_status' => CitySubsite::INDEXING_INDEX,
            'launched_at' => now(),
        ]);
        $kunshan = CitySubsite::query()->create([
            'config_id' => $config->id,
            'region_adcode' => '320583',
            'slug' => 'kunshan',
            'hostname' => 'kunshan.example.test',
            'status' => CitySubsite::STATUS_PLANNED,
            'indexing_status' => CitySubsite::INDEXING_NOINDEX,
        ]);
        $nanjing = CitySubsite::query()->create([
            'config_id' => $config->id,
            'region_adcode' => '320100',
            'slug' => 'nanjing',
            'hostname' => 'nanjing.example.test',
            'status' => CitySubsite::STATUS_WARMING,
            'indexing_status' => CitySubsite::INDEXING_NOINDEX,
            'launched_at' => now(),
        ]);
        $wuxi = CitySubsite::query()->create([
            'config_id' => $config->id,
            'region_adcode' => '320200',
            'slug' => 'wuxi',
            'hostname' => 'wuxi.example.test',
            'status' => CitySubsite::STATUS_OFFLINE,
            'indexing_status' => CitySubsite::INDEXING_NOINDEX,
        ]);

        app(CitySubsiteResolver::class)->invalidate();

        // Online city subsite renders 200 and blocks admin/api paths
        $this->get('https://suzhou.example.test/')
            ->assertOk()
            ->assertSee('苏州移山科技')
            ->assertSee('南京市');

        $this->get('https://suzhou.example.test/geo_admin/login')
            ->assertNotFound()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        // Planned subsite returns 404
        $this->get('https://kunshan.example.test/')
            ->assertNotFound()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        // Warming subsite returns 200 with noindex header
        $this->get('https://nanjing.example.test/')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        // Offline subsite returns 503
        $this->get('https://wuxi.example.test/')
            ->assertStatus(503)
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        // Unknown wildcard subdomain returns 404
        $this->get('https://notexist999.example.test/')
            ->assertNotFound();

        // Primary site /cities directory lists publicly visible subsites
        $this->get('https://www.example.test/cities')
            ->assertOk()
            ->assertSee('全国城市分站')
            ->assertSee('苏州市')
            ->assertDontSee('昆山市');

        $this->assertSame($suzhou->id, CitySubsite::query()->where('hostname', 'suzhou.example.test')->value('id'));
        $this->assertNotNull($kunshan);
        $this->assertNotNull($nanjing);
        $this->assertNotNull($wuxi);
    }

    public function test_city_subsite_renders_article_override_about_topic_and_discovery_endpoints(): void
    {
        app(ChinaRegionImportService::class)->import();

        $config = CitySubsiteConfig::query()->create([
            'enabled' => true,
            'root_domain' => 'example.test',
            'scheme' => 'https',
            'seo_rules' => CitySubsiteConfig::defaultSeoRules(),
            'url_rules' => CitySubsiteConfig::defaultUrlRules(),
            'interlink_rules' => CitySubsiteConfig::defaultInterlinkRules(),
            'city_intro_template' => CitySubsiteConfig::defaultCityIntroTemplate(),
        ]);

        $suzhou = CitySubsite::query()->create([
            'config_id' => $config->id,
            'region_adcode' => '320500',
            'slug' => 'suzhou',
            'hostname' => 'suzhou.example.test',
            'status' => CitySubsite::STATUS_ONLINE,
            'indexing_status' => CitySubsite::INDEXING_INDEX,
            'launched_at' => now(),
            'article_count' => 1,
        ]);

        $category = Category::query()->create([
            'name' => '行业方案',
            'slug' => 'solutions',
        ]);

        $author = Author::query()->create([
            'name' => '前台作者',
            'email' => 'author_front@example.test',
        ]);

        $article = Article::query()->create([
            'title' => '企业 GEO 实施白皮书',
            'slug' => 'enterprise-geo-whitepaper',
            'content' => '这是主站原文正文内容。',
            'excerpt' => '主站原文摘要。',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'status' => 'published',
            'review_status' => 'approved',
            'published_at' => now(),
        ]);

        CitySubsiteArticle::query()->create([
            'city_subsite_id' => $suzhou->id,
            'article_id' => $article->id,
            'status' => CitySubsiteArticle::STATUS_PUBLISHED,
            'custom_title' => '苏州企业 GEO 实施白皮书（本地版）',
            'custom_content' => '这是苏州分站专属本地化正文内容。',
            'published_at' => now(),
        ]);

        $topicPayload = app(TopicPayload::class)->normalize([
            'title' => '苏州 GEO 实操专题',
            'intro' => '面向苏州企业的 GEO 专题导读。',
            'summary' => ['one_sentence' => '苏州本地实践汇总。', 'facts' => [], 'scope' => '', 'reading_advice' => ''],
            'tags' => ['苏州', 'GEO'],
            'articles' => [],
            'freshness' => ['mode' => 'none'],
        ]);
        $topic = Topic::query()->create([
            'site_key' => $suzhou->siteKey(),
            'slug' => 'suzhou-geo-guide',
            'title' => '苏州 GEO 实操专题',
            'normalized_title_key' => 'suzhou-geo-guide',
            'draft_payload' => $topicPayload,
        ]);
        $rev = TopicRevision::query()->create([
            'topic_id' => $topic->id,
            'path_generation' => 1,
            'number' => 1,
            'draft_version' => 1,
            'payload' => $topic->draft_payload,
        ]);
        $topic->forceFill(['public_revision_id' => $rev->id, 'published_at' => now()])->save();

        app(CitySubsiteResolver::class)->invalidate();

        // Article detail on Suzhou subsite shows overridden title & content
        $this->get('https://suzhou.example.test/article/enterprise-geo-whitepaper')
            ->assertOk()
            ->assertSee('苏州企业 GEO 实施白皮书（本地版）')
            ->assertSee('这是苏州分站专属本地化正文内容。');

        // Primary article stays completely unmodified
        $this->get('https://www.example.test/article/enterprise-geo-whitepaper')
            ->assertOk()
            ->assertSee('企业 GEO 实施白皮书')
            ->assertSee('这是主站原文正文内容。')
            ->assertDontSee('这是苏州分站专属本地化正文内容。');

        // Category page renders city-localized title
        $this->get('https://suzhou.example.test/category/solutions')
            ->assertOk()
            ->assertSee('苏州行业方案');

        // About / City Intro page renders default template with city variables
        $this->get('https://suzhou.example.test/about')
            ->assertOk()
            ->assertSee('关于苏州移山科技')
            ->assertSee('江苏省苏州市');

        // Discovery endpoints (robots, sitemap, llms)
        $this->get('https://suzhou.example.test/robots.txt')
            ->assertOk()
            ->assertSee('https://suzhou.example.test/sitemap.xml');

        $this->get('https://suzhou.example.test/sitemap.xml')
            ->assertOk()
            ->assertSee('https://suzhou.example.test/article/enterprise-geo-whitepaper')
            ->assertSee('https://suzhou.example.test/about');

        $this->get('https://suzhou.example.test/llms.txt')
            ->assertOk()
            ->assertSee('苏州移山科技');
    }
}
