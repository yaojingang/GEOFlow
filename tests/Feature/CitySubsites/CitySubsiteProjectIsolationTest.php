<?php

namespace Tests\Feature\CitySubsites;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Models\CitySubsiteConfig;
use App\Models\DistributionChannel;
use App\Models\HostedSiteProfile;
use App\Models\Project;
use App\Models\Task;
use App\Models\Topic;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectService;
use App\Services\AiWorkspace\Harness\Phase3DistributionSiteCapabilities;
use App\Services\CitySubsites\ChinaRegionImportService;
use App\Services\CitySubsites\CitySubsiteManagerService;
use App\Services\CitySubsites\CitySubsiteSyncTaskService;
use App\Services\GeoFlow\WorkerExecutionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 城市分站内容与同步任务必须遵守项目隔离：分站文章跟随源文章的项目，分站跟随所属站点的项目。
 */
class CitySubsiteProjectIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Admin $superAdmin;

    private Admin $primaryStaff;

    private Admin $hostedStaff;

    private Admin $hostedAdmin;

    private Admin $hostedClient;

    private Project $primaryProject;

    private Project $hostedProject;

    private CitySubsite $suzhou;

    private CitySubsite $kunshan;

    private Article $primaryArticle;

    private Article $hostedArticle;

    protected function setUp(): void
    {
        parent::setUp();

        app(ChinaRegionImportService::class)->import();
        $this->superAdmin = $this->createAdmin('iso_root', AdminRole::SuperAdmin);
        $this->primaryStaff = $this->createAdmin('iso_primary_staff', AdminRole::Staff);
        $this->hostedStaff = $this->createAdmin('iso_hosted_staff', AdminRole::Staff);
        $this->hostedAdmin = $this->createAdmin('iso_hosted_admin', AdminRole::Admin, ['project_scope_mode' => 'assigned']);
        $this->hostedClient = $this->createAdmin('iso_hosted_client', AdminRole::Client);

        $projects = app(ProjectService::class);
        $this->primaryProject = $projects->ensureDefaultProject();
        $projects->addMember($this->superAdmin, $this->primaryProject, (int) $this->primaryStaff->id);
        $this->hostedProject = $projects->createProject($this->superAdmin, [
            'name' => 'Hosted Only',
            'channel_ids' => [$this->createHostedChannel()->id],
            'member_ids' => [$this->hostedStaff->id, $this->hostedAdmin->id, $this->hostedClient->id],
        ]);

        $manager = app(CitySubsiteManagerService::class);
        $config = $manager->getOrCreatePrimaryConfig($this->superAdmin->id);
        $config->forceFill([
            'enabled' => true,
            'root_domain' => 'iso.test',
            'rollout_mode' => CitySubsiteConfig::ROLLOUT_IMMEDIATE,
        ])->save();
        $manager->bindRegions($config, ['320500', '320583']);
        $this->suzhou = CitySubsite::query()->where('region_adcode', '320500')->firstOrFail();
        $this->kunshan = CitySubsite::query()->where('region_adcode', '320583')->firstOrFail();

        $this->primaryArticle = $this->createArticle('Primary confidential title', 'iso-primary', $this->primaryProject);
        $this->hostedArticle = $this->createArticle('Hosted project title', 'iso-hosted', $this->hostedProject);
    }

    public function test_members_of_other_projects_cannot_list_city_subsite_content(): void
    {
        $this->mapArticle($this->primaryArticle, $this->suzhou);
        $this->createTopic('primary', 'Primary topic title');
        $this->createTopic($this->suzhou->siteKey(), 'Suzhou topic title');

        foreach ([$this->hostedStaff, $this->hostedAdmin, $this->hostedClient] as $outsider) {
            $this->actingAsAdmin($outsider);
            $this->get(route('admin.subsite-contents.index', ['tab' => 'articles']))
                ->assertOk()
                ->assertDontSee('Primary confidential title');
            $this->get(route('admin.subsite-contents.index', ['tab' => 'topics']))
                ->assertOk()
                ->assertDontSee('Primary topic title')
                ->assertDontSee('Suzhou topic title');
        }

        $this->actingAsAdmin($this->primaryStaff);
        $this->get(route('admin.subsite-contents.index', ['tab' => 'articles']))
            ->assertOk()
            ->assertSee('Primary confidential title')
            ->assertDontSee('Hosted project title');
        $this->get(route('admin.subsite-contents.index', ['tab' => 'topics']))
            ->assertOk()
            ->assertSee('Suzhou topic title');
    }

    public function test_no_role_can_change_city_subsite_content_of_other_projects(): void
    {
        $mapping = $this->mapArticle($this->primaryArticle, $this->suzhou);
        $ownMapping = $this->mapArticle($this->hostedArticle, $this->suzhou);
        $topic = $this->createTopic('primary', 'Primary topic title');

        foreach ([$this->hostedStaff, $this->hostedAdmin, $this->hostedClient] as $outsider) {
            $this->actingAsAdmin($outsider);
            $this->get(route('admin.subsite-contents.articles.edit', $mapping))->assertForbidden();
            $this->put(route('admin.subsite-contents.articles.update', $mapping), [
                'status' => 'hidden',
                'custom_title' => 'Defaced',
            ])->assertForbidden();
            foreach (['publish', 'hide', 'delete', 'transfer'] as $action) {
                foreach ([[$mapping->id], [$ownMapping->id, $mapping->id]] as $itemIds) {
                    $this->post(route('admin.subsite-contents.articles.batch'), [
                        'action' => $action,
                        'item_ids' => $itemIds,
                        'target_subsite_id' => $this->kunshan->id,
                    ])->assertForbidden();
                }
            }
            $this->post(route('admin.subsite-contents.topics.copy'), [
                'source_topic_id' => $topic->id,
                'adcodes' => ['320500'],
                'publish_immediately' => '1',
            ])->assertForbidden();
            $this->get(route('admin.subsite-contents.intros.edit', $this->suzhou))->assertForbidden();
            $this->put(route('admin.subsite-contents.intros.update', $this->suzhou), [
                'intro_title' => 'Defaced',
            ])->assertForbidden();
        }

        foreach ([$mapping, $ownMapping] as $record) {
            $record->refresh();
            $this->assertSame(CitySubsiteArticle::STATUS_PUBLISHED, $record->status);
            $this->assertNull($record->custom_title);
            $this->assertSame((int) $this->suzhou->id, (int) $record->city_subsite_id);
        }
        $this->assertSame(0, Topic::query()->where('site_key', 'like', 'city:%')->count());
        $this->assertNotSame('Defaced', $this->suzhou->fresh()->intro_title);
    }

    public function test_primary_project_members_and_global_admins_keep_every_operation(): void
    {
        $globalAdmin = $this->createAdmin('iso_global_admin', AdminRole::Admin);
        $topic = $this->createTopic('primary', 'Primary topic title');

        foreach ([$this->primaryStaff, $globalAdmin, $this->superAdmin] as $index => $actor) {
            $mapping = $this->mapArticle($this->primaryArticle, $this->suzhou);
            $this->actingAsAdmin($actor);

            $this->get(route('admin.subsite-contents.index', ['tab' => 'articles']))->assertOk()->assertSee('Primary confidential title');
            $this->get(route('admin.subsite-contents.articles.edit', $mapping))->assertOk();
            $this->put(route('admin.subsite-contents.articles.update', $mapping), [
                'status' => 'published',
                'custom_title' => 'Localized '.$index,
            ])->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame('Localized '.$index, $mapping->fresh()->custom_title);

            $this->batch($mapping, 'hide');
            $this->assertSame(CitySubsiteArticle::STATUS_HIDDEN, $mapping->fresh()->status);
            $this->batch($mapping, 'publish');
            $this->assertSame(CitySubsiteArticle::STATUS_PUBLISHED, $mapping->fresh()->status);
            $this->batch($mapping, 'transfer');
            $this->assertSame((int) $this->kunshan->id, (int) $mapping->fresh()->city_subsite_id);
            $this->batch($mapping, 'delete');
            $this->assertSoftDeleted($mapping);

            $this->post(route('admin.subsite-contents.topics.copy'), [
                'source_topic_id' => $topic->id,
                'adcodes' => ['320583'],
                'title_template' => 'Copied '.$index.' {topic}',
            ])->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame(1, Topic::query()->where('title', 'Copied '.$index.' Primary topic title')->count());

            $this->get(route('admin.subsite-contents.intros.edit', $this->suzhou))->assertOk();
            $this->put(route('admin.subsite-contents.intros.update', $this->suzhou), [
                'intro_title' => 'Intro '.$index,
            ])->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame('Intro '.$index, $this->suzhou->fresh()->intro_title);

            $mapping->forceDelete();
        }
    }

    public function test_records_of_trashed_articles_stay_with_the_owning_project(): void
    {
        $mapping = $this->mapArticle($this->primaryArticle, $this->suzhou);
        $this->primaryArticle->delete();

        $this->actingAsAdmin($this->hostedStaff);
        $this->post(route('admin.subsite-contents.articles.batch'), ['action' => 'delete', 'item_ids' => [$mapping->id]])->assertForbidden();

        $this->actingAsAdmin($this->primaryStaff);
        $this->get(route('admin.subsite-contents.index', ['tab' => 'articles']))->assertOk()->assertSee('源文章 #'.$this->primaryArticle->id);
        $this->batch($mapping, 'delete');
        $this->assertSoftDeleted($mapping);
    }

    public function test_hosted_project_members_keep_the_city_subsites_of_their_own_site(): void
    {
        $config = CitySubsiteConfig::query()->create([
            'name' => 'Hosted cities',
            'target_type' => CitySubsiteConfig::TARGET_HOSTED_ROOT,
            'target_channel_id' => $this->hostedProject->distributionChannelIds()[0],
            'root_domain' => 'hosted-cities.test',
            'enabled' => true,
        ]);
        app(CitySubsiteManagerService::class)->bindRegions($config, ['320583']);
        $hostedCity = CitySubsite::query()->where('config_id', $config->id)->firstOrFail();
        $mapping = $this->mapArticle($this->hostedArticle, $hostedCity);

        $this->actingAsAdmin($this->hostedStaff);
        $this->get(route('admin.subsite-contents.index', ['tab' => 'articles']))->assertOk()->assertSee('Hosted project title');
        $this->get(route('admin.subsite-contents.articles.edit', $mapping))->assertOk();
        $this->batch($mapping, 'hide', $hostedCity);
        $this->assertSame(CitySubsiteArticle::STATUS_HIDDEN, $mapping->fresh()->status);
        $this->put(route('admin.subsite-contents.intros.update', $hostedCity), ['intro_title' => 'Own intro'])->assertRedirect();
        $this->assertSame('Own intro', $hostedCity->fresh()->intro_title);

        $this->actingAsAdmin($this->primaryStaff);
        $this->get(route('admin.subsite-contents.intros.edit', $hostedCity))->assertForbidden();
    }

    public function test_ai_butler_only_updates_introductions_inside_the_assigned_project(): void
    {
        $primaryAdmin = $this->createAdmin('iso_primary_admin', AdminRole::Admin, ['project_scope_mode' => 'assigned']);
        app(ProjectService::class)->addMember($this->superAdmin, $this->primaryProject, (int) $primaryAdmin->id);
        $config = CitySubsiteConfig::query()->create([
            'name' => 'Hosted cities',
            'target_type' => CitySubsiteConfig::TARGET_HOSTED_ROOT,
            'target_channel_id' => $this->hostedProject->distributionChannelIds()[0],
            'root_domain' => 'hosted-cities.test',
            'enabled' => true,
        ]);
        app(CitySubsiteManagerService::class)->bindRegions($config, ['320583']);
        $hostedCity = CitySubsite::query()->where('config_id', $config->id)->firstOrFail();
        $update = fn (CitySubsite $city): array => app(Phase3DistributionSiteCapabilities::class)->invoke(
            $primaryAdmin,
            app(ProjectContextResolver::class)->fullAuthorizedScope($primaryAdmin),
            'geoflow_subsite_contents',
            'update_city_intro',
            ['city_subsite_id' => $city->id, 'intro_title' => 'Butler intro'],
        );

        $this->assertTrue($update($this->suzhou)['ok']);
        $this->assertSame('Butler intro', $this->suzhou->fresh()->intro_title);

        try {
            $update($hostedCity);
            $this->fail('其他项目的城市分站介绍被修改。');
        } catch (ModelNotFoundException) {
            $this->assertNotSame('Butler intro', $hostedCity->fresh()->intro_title);
        }
    }

    public function test_staff_cannot_push_other_projects_articles_to_city_subsites(): void
    {
        $this->actingAsAdmin($this->primaryStaff)
            ->post(route('admin.subsite-contents.articles.manual-assign'), [
                'article_id' => $this->hostedArticle->id,
                'adcodes' => ['320500'],
            ])->assertForbidden();
        $this->assertSame(0, CitySubsiteArticle::query()->count());

        $this->post(route('admin.subsite-contents.articles.manual-assign'), [
            'article_id' => $this->primaryArticle->id,
            'adcodes' => ['320583'],
        ])->assertRedirect();
        $this->assertSame(1, CitySubsiteArticle::query()->where('article_id', $this->primaryArticle->id)->count());
    }

    public function test_city_sync_tasks_require_a_primary_site_project_and_in_scope_sources(): void
    {
        $foreignTask = Task::query()->forceCreate([
            'name' => 'Hosted secret task',
            'content_type' => 'article',
            'status' => 'paused',
            'project_id' => $this->hostedProject->id,
        ]);

        $this->actingAsAdmin($this->hostedStaff);
        $this->get(route('admin.tasks.create', ['content_type' => 'city_subsite_sync']))->assertForbidden();
        $this->post(route('admin.tasks.store'), $this->syncTaskInput())->assertForbidden();

        $this->actingAsAdmin($this->primaryStaff);
        $this->get(route('admin.tasks.create', ['content_type' => 'city_subsite_sync']))
            ->assertOk()
            ->assertDontSee('Hosted secret task');
        $this->post(route('admin.tasks.store'), $this->syncTaskInput(['source_task_ids' => [$foreignTask->id]]))
            ->assertForbidden();
        $this->assertSame(0, $this->syncTasks()->count());
    }

    public function test_city_sync_tasks_created_by_staff_only_deliver_their_project_articles(): void
    {
        $this->actingAsAdmin($this->primaryStaff);
        $this->post(route('admin.tasks.store'), $this->syncTaskInput())->assertRedirect();
        $task = $this->syncTasks()->firstOrFail();

        app(WorkerExecutionService::class)->executeTask((int) $task->id);

        $this->assertSame(
            [(int) $this->primaryArticle->id],
            CitySubsiteArticle::query()->distinct()->pluck('article_id')->map(static fn (mixed $id): int => (int) $id)->all(),
        );

        $this->assertSame((int) $this->primaryProject->id, (int) $task->fresh()->project_id);

        // 全局管理员再次保存不会放宽原有的来源范围。
        $this->actingAsAdmin($this->superAdmin);
        $this->put(route('admin.tasks.update', ['taskId' => $task->id]), $this->syncTaskInput())->assertRedirect();
        $this->assertSame(
            (int) $this->primaryProject->id,
            (int) $task->fresh()->citySubsitePolicy->sync_source_config['project_id'],
        );
    }

    public function test_super_admin_sync_tasks_still_cover_every_project(): void
    {
        $this->actingAsAdmin($this->superAdmin);
        $this->post(route('admin.tasks.store'), $this->syncTaskInput())->assertRedirect();

        app(WorkerExecutionService::class)->executeTask((int) $this->syncTasks()->firstOrFail()->id);

        $this->assertEqualsCanonicalizing(
            [(int) $this->primaryArticle->id, (int) $this->hostedArticle->id],
            CitySubsiteArticle::query()->distinct()->pluck('article_id')->map(static fn (mixed $id): int => (int) $id)->all(),
        );
    }

    private function actingAsAdmin(Admin $admin): static
    {
        return $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])->actingAs($admin, 'admin');
    }

    private function batch(CitySubsiteArticle $mapping, string $action, ?CitySubsite $target = null): void
    {
        $this->post(route('admin.subsite-contents.articles.batch'), [
            'action' => $action,
            'item_ids' => [$mapping->id],
            'target_subsite_id' => ($target ?? $this->kunshan)->id,
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    /** @param array<string,mixed> $overrides */
    private function createAdmin(string $username, AdminRole $role, array $overrides = []): Admin
    {
        $admin = new Admin;
        $admin->forceFill([
            'username' => $username,
            'password' => 'Secret123!',
            'email' => $username.'@example.test',
            'display_name' => $username,
            'role' => $role->value,
            'project_scope_mode' => $role->defaultProjectScopeMode(),
            'status' => 'active',
            'auth_version' => 1,
            ...$overrides,
        ])->save();

        return $admin->refresh();
    }

    private function createHostedChannel(): DistributionChannel
    {
        $channel = DistributionChannel::query()->create([
            'name' => 'Isolated Hosted',
            'domain' => 'iso.hosted.example.com',
            'endpoint_url' => 'https://iso.hosted.example.com',
            'channel_type' => DistributionChannel::TYPE_HOSTED_SITE,
            'status' => DistributionChannel::STATUS_ACTIVE,
        ]);
        HostedSiteProfile::query()->create([
            'distribution_channel_id' => $channel->id,
            'hostname' => 'iso.hosted.example.com',
            'root_domain' => 'hosted.example.com',
            'serving_status' => HostedSiteProfile::SERVING_ONLINE,
        ]);

        return $channel;
    }

    private function createArticle(string $title, string $slug, Project $project): Article
    {
        $article = new Article;
        $article->forceFill([
            'title' => $title,
            'slug' => $slug,
            'content' => '正文',
            'category_id' => Category::query()->firstOrCreate(['slug' => 'iso'], ['name' => '隔离'])->id,
            'author_id' => Author::query()->firstOrCreate(['email' => 'iso@example.test'], ['name' => '作者'])->id,
            'status' => 'published',
            'review_status' => 'approved',
            'published_at' => now()->subHour(),
            'project_id' => $project->id,
        ])->save();

        return $article;
    }

    private function mapArticle(Article $article, CitySubsite $subsite): CitySubsiteArticle
    {
        return CitySubsiteArticle::query()->create([
            'city_subsite_id' => $subsite->id,
            'article_id' => $article->id,
            'status' => CitySubsiteArticle::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);
    }

    private function createTopic(string $siteKey, string $title): Topic
    {
        return Topic::query()->create([
            'site_key' => $siteKey,
            'slug' => 'topic-'.substr(sha1($siteKey.$title), 0, 8),
            'title' => $title,
            'normalized_title_key' => substr(sha1($siteKey.$title), 0, 16),
            'draft_payload' => ['title' => $title, 'intro' => '导读'],
        ]);
    }

    /** @return Builder<Task> */
    private function syncTasks(): Builder
    {
        return Task::query()->where('content_type', CitySubsiteSyncTaskService::CONTENT_TYPE);
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function syncTaskInput(array $overrides = []): array
    {
        return array_replace([
            'content_type' => CitySubsiteSyncTaskService::CONTENT_TYPE,
            'name' => 'Isolation sync task',
            'status' => 'active',
            'publish_interval_minutes' => 30,
            'batch_size' => 10,
            'article_limit' => 50,
            'skip_already_synced' => '1',
            'is_loop' => '1',
            'city_scope_mode' => 'selected_regions',
            'city_region_adcodes' => ['320000'],
            'city_routing_strategy' => 'random_balanced',
            'city_targets_per_article' => 1,
            'city_localization_mode' => 'as_is',
        ], $overrides);
    }
}
