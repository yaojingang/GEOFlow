<?php

namespace Tests\Feature\CitySubsites;

use App\Models\Admin;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\CitySubsiteArticle;
use App\Models\CitySubsiteConfig;
use App\Models\Task;
use App\Models\TaskCitySubsitePolicy;
use App\Services\CitySubsites\ChinaRegionImportService;
use App\Services\CitySubsites\CitySubsiteDeliveryService;
use App\Services\CitySubsites\CitySubsiteManagerService;
use App\Services\CitySubsites\CitySubsiteRoutingService;
use App\Services\CitySubsites\CitySubsiteSyncTaskService;
use App\Services\GeoFlow\JobQueueService;
use App\Services\GeoFlow\WorkerExecutionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CitySubsiteTaskIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private Admin $superAdmin;

    private Author $author;

    private CitySubsiteConfig $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->superAdmin = Admin::query()->create([
            'username' => 'task_admin',
            'email' => 'task_admin@example.test',
            'password' => Hash::make('Secret123456!'),
            'role' => 'super_admin',
            'status' => 'active',
        ]);
        $this->author = Author::query()->create([
            'name' => '任务作者',
            'email' => 'task_author@example.test',
        ]);
        app(ChinaRegionImportService::class)->import();

        $manager = app(CitySubsiteManagerService::class);
        $this->config = $manager->getOrCreatePrimaryConfig($this->superAdmin->id);
        $this->config->forceFill([
            'enabled' => true,
            'root_domain' => 'sync.test',
            'rollout_mode' => CitySubsiteConfig::ROLLOUT_IMMEDIATE,
        ])->save();

        // Bind Jiangsu cities (Suzhou, Nanjing, Kunshan) + Zhejiang city (Hangzhou)
        $manager->bindRegions($this->config, ['320500', '320100', '320583', '330100']);
    }

    public function test_routing_strategies_round_robin_city_matched_and_province_dynamic_expansion(): void
    {
        $category = Category::query()->create(['name' => '动态', 'slug' => 'updates']);
        $task = Task::query()->create([
            'name' => '江苏文章任务',
            'content_type' => 'article',
            'publish_scope' => 'local_and_distribution',
            'status' => 'active',
        ]);

        // Target Jiangsu Province (320000) with city_matched strategy + title template
        $delivery = app(CitySubsiteDeliveryService::class);
        $policy = $delivery->syncTaskPolicy($task, [
            'enabled' => true,
            'scope_mode' => TaskCitySubsitePolicy::SCOPE_SELECTED_REGIONS,
            'region_adcodes' => ['320000'],
            'routing_strategy' => TaskCitySubsitePolicy::ROUTING_CITY_MATCHED,
            'localization_mode' => TaskCitySubsitePolicy::LOCALIZATION_TITLE_TEMPLATE,
            'title_template' => '{city_short}{title}',
        ]);

        // Article mentioning 昆山 should route specifically to Kunshan (320583), never Hangzhou (330100)
        $kunshanArticle = Article::query()->create([
            'task_id' => $task->id,
            'title' => '昆山制造业数字化转型报告',
            'slug' => 'kunshan-report',
            'content' => '正文',
            'category_id' => $category->id,
            'author_id' => $this->author->id,
            'status' => 'published',
            'review_status' => 'approved',
            'published_at' => now(),
        ]);

        $delivered = $delivery->dispatchForArticle($kunshanArticle);
        $this->assertCount(1, $delivered);
        $mapping = CitySubsiteArticle::query()->with('subsite')->findOrFail($delivered[0]);
        $this->assertSame('320583', $mapping->subsite->region_adcode);
        $this->assertSame('昆山昆山制造业数字化转型报告', $mapping->custom_title);

        // Newly bound & online Jiangsu city (Wuxi 320200) is dynamically included without editing task!
        app(CitySubsiteManagerService::class)->bindRegions($this->config, ['320200']);
        $wuxiArticle = Article::query()->create([
            'task_id' => $task->id,
            'title' => '无锡半导体产业洞察',
            'slug' => 'wuxi-report',
            'content' => '正文',
            'category_id' => $category->id,
            'author_id' => $this->author->id,
            'status' => 'published',
            'review_status' => 'approved',
            'published_at' => now(),
        ]);
        $deliveredWuxi = $delivery->dispatchForArticle($wuxiArticle);
        $this->assertCount(1, $deliveredWuxi);
        $this->assertSame('320200', CitySubsiteArticle::query()->with('subsite')->findOrFail($deliveredWuxi[0])->subsite->region_adcode);

        // Switch to round_robin and verify cursor progression
        $policy->update(['routing_strategy' => TaskCitySubsitePolicy::ROUTING_ROUND_ROBIN, 'city_cursor' => 0]);
        $hitSubsites = [];
        for ($i = 1; $i <= 3; $i++) {
            $art = Article::query()->create([
                'task_id' => $task->id,
                'title' => "通用轮询文章 {$i}",
                'slug' => "rr-article-{$i}",
                'content' => '正文',
                'category_id' => $category->id,
                'author_id' => $this->author->id,
                'status' => 'published',
                'review_status' => 'approved',
                'published_at' => now(),
            ]);
            $ids = $delivery->dispatchForArticle($art);
            $hitSubsites[] = CitySubsiteArticle::query()->findOrFail($ids[0])->city_subsite_id;
        }
        $this->assertCount(3, array_unique($hitSubsites));
        $this->assertSame(3, $policy->fresh()->city_cursor);
    }

    public function test_city_subsite_sync_task_crud_and_worker_execution(): void
    {
        $this->actingAs($this->superAdmin, 'admin');

        $category = Category::query()->create(['name' => '精选', 'slug' => 'featured']);
        for ($i = 1; $i <= 4; $i++) {
            Article::query()->create([
                'title' => "主站精选文章 {$i}",
                'slug' => "primary-featured-{$i}",
                'content' => '正文内容',
                'category_id' => $category->id,
                'author_id' => $this->author->id,
                'status' => 'published',
                'review_status' => 'approved',
                'published_at' => now()->subMinutes($i),
            ]);
        }

        // Render create form for city_subsite_sync
        $this->get(route('admin.tasks.create', ['content_type' => 'city_subsite_sync']))
            ->assertOk()
            ->assertSee('创建分站内容同步任务');

        // Store city_subsite_sync task
        $this->post(route('admin.tasks.store'), [
            'content_type' => 'city_subsite_sync',
            'name' => '江苏分站随机同步任务',
            'status' => 'active',
            'publish_interval_minutes' => 30,
            'batch_size' => 2,
            'article_limit' => 50,
            'skip_already_synced' => '1',
            'is_loop' => '1',
            'source_category_ids' => [$category->id],
            'city_scope_mode' => 'selected_regions',
            'city_region_adcodes' => ['320000'],
            'city_routing_strategy' => 'random_balanced',
            'city_targets_per_article' => 1,
            'city_localization_mode' => 'title_template',
            'city_title_template' => '{city_short}-{title}',
        ])->assertRedirect(route('admin.tasks.index'));

        $syncTask = Task::query()->where('content_type', CitySubsiteSyncTaskService::CONTENT_TYPE)->firstOrFail();
        $this->assertSame('江苏分站随机同步任务', $syncTask->name);

        // Execute via WorkerExecutionService (no AI model required!)
        $result = app(WorkerExecutionService::class)->executeTask($syncTask->id);
        $this->assertSame(2, $result['meta']['synced_deliveries']);
        $this->assertSame(2, CitySubsiteArticle::query()->where('task_id', $syncTask->id)->count());

        // Second execution skips already-synced articles and syncs the remaining 2
        $result2 = app(WorkerExecutionService::class)->executeTask($syncTask->id);
        $this->assertSame(2, $result2['meta']['synced_deliveries']);
        $this->assertSame(4, CitySubsiteArticle::query()->where('task_id', $syncTask->id)->count());

        // Edit page & task list index render cleanly with null title_library_id / ai_model_id
        $this->get(route('admin.tasks.edit', ['taskId' => $syncTask->id]))
            ->assertOk()
            ->assertSee('编辑分站内容同步任务');

        $this->get(route('admin.tasks.index'))
            ->assertOk()
            ->assertSee('江苏分站随机同步任务')
            ->assertSee('分站内容同步');

        // Scheduler command actually picks up and enqueues active city_subsite_sync tasks
        // even when AI execution boundary enforcement is enabled (no AI model needed)
        Queue::fake();
        config()->set('geoflow.admin_ai_access.access_enforce_enabled', true);
        $syncTask->forceFill(['next_run_at' => now()->subMinute()])->save();
        $exitCode = Artisan::call('geoflow:schedule-tasks');
        $this->assertSame(0, $exitCode);
        $this->assertDatabaseHas('task_runs', [
            'task_id' => $syncTask->id,
            'content_type' => CitySubsiteSyncTaskService::CONTENT_TYPE,
            'status' => 'pending',
        ]);

        // Unchecking skip_already_synced persists false
        $this->put(route('admin.tasks.update', ['taskId' => $syncTask->id]), [
            'content_type' => 'city_subsite_sync',
            'name' => '江苏分站随机同步任务',
            'status' => 'active',
            'publish_interval_minutes' => 30,
            'batch_size' => 2,
            'article_limit' => 50,
            'skip_already_synced' => '0',
            'is_loop' => '0',
            'city_scope_mode' => 'selected_regions',
            'city_region_adcodes' => ['320000'],
            'city_routing_strategy' => 'random_balanced',
            'city_targets_per_article' => 1,
            'city_localization_mode' => 'as_is',
        ])->assertRedirect(route('admin.tasks.index'));
        $syncTask->refresh();
        $this->assertFalse((bool) ($syncTask->citySubsitePolicy->sync_source_config['skip_already_synced'] ?? true));
        $this->assertSame(0, (int) $syncTask->is_loop);

        // Invalid adcode never matches all subsites
        $invalidPolicy = app(CitySubsiteDeliveryService::class)->syncTaskPolicy($syncTask, [
            'enabled' => true,
            'scope_mode' => TaskCitySubsitePolicy::SCOPE_SELECTED_REGIONS,
            'region_adcodes' => ['999999'],
            'routing_strategy' => TaskCitySubsitePolicy::ROUTING_RANDOM_BALANCED,
        ]);
        $this->assertCount(0, app(CitySubsiteRoutingService::class)->eligibleSubsites($invalidPolicy));
        $this->assertNotNull(app(JobQueueService::class));
    }
}
