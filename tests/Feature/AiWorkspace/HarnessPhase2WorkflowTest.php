<?php

namespace Tests\Feature\AiWorkspace;

use App\Data\Ai\AiExecutionContext;
use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\AiButlerInteraction;
use App\Models\AiConversation;
use App\Models\AiModel;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\DistributionChannel;
use App\Models\HostedSiteProfile;
use App\Models\Task;
use App\Models\TaskRun;
use App\Models\Title;
use App\Models\TitleLibrary;
use App\Models\Topic;
use App\Services\Admin\ProjectService;
use App\Services\AiWorkspace\Harness\AiButlerInteractionService;
use App\Services\AiWorkspace\Harness\HarnessRequestSigner;
use App\Services\Topics\TopicService;
use App\Support\GeoFlow\ApiKeyCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class HarnessPhase2WorkflowTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'phase2-shared-secret-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config()->set('geoflow.admin_ui_v3_enabled', true);
        config()->set('ai-workspace.harness.enabled', true);
        config()->set('ai-workspace.harness.base_url', 'http://127.0.0.1:3081');
        config()->set('ai-workspace.harness.shared_secret', $this->secret);
        config()->set('geoflow.outbound_private_targets', ['127.0.0.1:3081']);
    }

    public function test_interaction_lifecycle_resolves_wakes_harness_and_blocks_duplicate_or_cross_admin(): void
    {
        $owner = $this->createAdmin('p2_owner', AdminRole::SuperAdmin);
        $other = $this->createAdmin('p2_other', AdminRole::SuperAdmin);
        $conversation = $this->createConversation($owner, '01950000-0000-7000-8000-000000000010');

        $service = app(AiButlerInteractionService::class);
        $interaction = $service->createPending(
            $conversation->id,
            (int) $owner->getKey(),
            AiButlerInteraction::KIND_APPROVAL,
            '确认发布文章 #1',
            ['tool' => 'geoflow_articles', 'action' => 'publish', 'article_id' => 1],
            'boot-1',
            'geoflow_articles',
            'publish',
        );

        Http::fake([
            'http://127.0.0.1:3081/sessions/*/interactions/*/resolve' => Http::response(['ok' => true, 'woken' => true], 200),
        ]);

        // Cross-admin cannot resolve another admin's conversation interaction
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($other, 'admin')
            ->postJson(route('admin.ai-workspace.interactions.resolve', [
                'conversation' => $conversation->id,
                'interaction' => $interaction->id,
            ]), ['decision' => 'approved'])
            ->assertNotFound();

        // Owner resolves successfully and wakes Harness
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($owner, 'admin')
            ->postJson(route('admin.ai-workspace.interactions.resolve', [
                'conversation' => $conversation->id,
                'interaction' => $interaction->id,
            ]), ['decision' => 'approved'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.woken', true)
            ->assertJsonPath('data.requires_resume', false);

        // Duplicate resolution returns 409
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($owner, 'admin')
            ->postJson(route('admin.ai-workspace.interactions.resolve', [
                'conversation' => $conversation->id,
                'interaction' => $interaction->id,
            ]), ['decision' => 'approved'])
            ->assertStatus(409);
    }

    public function test_attachment_upload_download_and_extension_guard(): void
    {
        $owner = $this->createAdmin('p2_att_owner', AdminRole::SuperAdmin);
        $other = $this->createAdmin('p2_att_other', AdminRole::SuperAdmin);
        $conversation = $this->createConversation($owner, '01950000-0000-7000-8000-000000000011');

        $upload = $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($owner, 'admin')
            ->post(route('admin.ai-workspace.attachments.store', ['conversation' => $conversation->id]), [
                'file' => UploadedFile::fake()->createWithContent('brief.md', "# GEO 规划\n核心内容"),
            ]);

        $upload->assertCreated()
            ->assertJsonPath('data.filename', 'brief.md');

        $attachmentId = (string) $upload->json('data.id');

        // Owner can download
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($owner, 'admin')
            ->get(route('admin.ai-workspace.attachments.download', ['attachment' => $attachmentId]))
            ->assertOk();

        // Other admin gets 403
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($other, 'admin')
            ->get(route('admin.ai-workspace.attachments.download', ['attachment' => $attachmentId]))
            ->assertForbidden();
    }

    public function test_phase2_content_capabilities_via_internal_gateway(): void
    {
        $admin = $this->createAdmin('p2_cap_admin', AdminRole::SuperAdmin);
        $signer = app(HarnessRequestSigner::class);

        $cases = [
            ['tool' => 'geoflow_projects', 'action' => 'list'],
            ['tool' => 'geoflow_tasks', 'action' => 'list'],
            ['tool' => 'geoflow_articles', 'action' => 'list'],
            ['tool' => 'geoflow_topics', 'action' => 'list'],
            ['tool' => 'geoflow_materials', 'action' => 'summary'],
            ['tool' => 'geoflow_knowledge', 'action' => 'list'],
            ['tool' => 'geoflow_knowledge', 'action' => 'facts_summary'],
        ];

        foreach ($cases as $case) {
            $body = json_encode([
                'actor' => [
                    'admin_id' => (int) $admin->getKey(),
                    'auth_version' => (int) $admin->auth_version,
                ],
                'tool' => $case['tool'],
                'action' => $case['action'],
                'arguments' => [],
            ], JSON_THROW_ON_ERROR);
            $headers = $signer->signHeaders('POST', '/internal/ai-harness/capabilities/invoke', $body);
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
            foreach ($headers as $k => $v) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
            }

            $this->call('POST', '/internal/ai-harness/capabilities/invoke', [], [], [], $server, $body)
                ->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('tool', $case['tool']);
        }
    }

    public function test_content_lists_and_draft_inputs_stay_inside_the_assigned_projects(): void
    {
        $root = $this->createAdmin('p2_scope_root', AdminRole::SuperAdmin);
        $admin = $this->createAdmin('p2_scope_admin', AdminRole::Admin);
        $admin->forceFill(['project_scope_mode' => 'assigned'])->save();
        $projects = app(ProjectService::class);
        $foreign = $projects->createProject($root, ['name' => 'Foreign project']);
        // 同时加入两个项目时没有“当前项目”，这正是列表过去失去过滤条件的场景。
        $owned = [
            $projects->createProject($root, ['name' => 'Owned project A', 'member_ids' => [$admin->id]]),
            $projects->createProject($root, ['name' => 'Owned project B', 'member_ids' => [$admin->id]]),
        ];
        $category = Category::query()->create(['name' => '范围', 'slug' => 'scope']);
        $author = Author::query()->create(['name' => '范围作者']);
        $records = [];
        foreach (['foreign' => $foreign, 'owned' => $owned[0]] as $name => $project) {
            $task = Task::query()->create(['name' => $name.' task', 'status' => 'paused']);
            $task->forceFill(['project_id' => $project->id])->save();
            $article = Article::query()->create([
                'title' => $name.' draft', 'slug' => $name.'-draft', 'content' => $name.' body',
                'category_id' => $category->id, 'author_id' => $author->id,
                'status' => 'draft', 'review_status' => 'pending',
            ]);
            $article->forceFill(['project_id' => $project->id])->save();
            $records[$name] = compact('task', 'article');
        }

        $this->assertSame(['owned task'], array_column($this->invokeCapability($admin, 'geoflow_tasks', 'list')->assertOk()->json('data.items'), 'name'));
        $this->assertSame(['owned draft'], array_column($this->invokeCapability($admin, 'geoflow_articles', 'list')->assertOk()->json('data.items'), 'title'));
        $this->assertSame([], $this->invokeCapability($admin, 'geoflow_articles', 'list', ['search' => 'foreign body'])->assertOk()->json('data.items'));
        $this->assertCount(2, $this->invokeCapability($root, 'geoflow_articles', 'list')->assertOk()->json('data.items'));

        $this->invokeCapability($admin, 'geoflow_articles', 'create_draft', ['data' => [
            'title' => 'Injected', 'content' => 'Injected', 'task_id' => $records['foreign']['task']->id,
        ]])->assertNotFound();
        $this->invokeCapability($admin, 'geoflow_articles', 'update', [
            'article_id' => $records['owned']['article']->id,
            'data' => ['task_id' => $records['foreign']['task']->id],
        ])->assertNotFound();
        $this->assertSame(0, Article::query()->where('task_id', $records['foreign']['task']->id)->count());
    }

    public function test_the_butler_can_start_enqueue_and_stop_a_task(): void
    {
        Queue::fake();
        $admin = $this->createAdmin('p2_task_admin', AdminRole::Admin);
        $task = $this->runnableTask($admin);

        $this->invokeCapability($admin, 'geoflow_tasks', 'start', ['task_id' => $task->id])->assertOk();
        $this->assertSame('active', $task->fresh()->status);
        $this->assertSame(0, TaskRun::query()->count(), '启动只恢复排期，不应立即生成');

        $this->invokeCapability($admin, 'geoflow_tasks', 'enqueue', ['task_id' => $task->id])->assertOk()
            ->assertJsonPath('data.result.status', 'pending');
        $this->assertSame([$task->id, 'pending'], [TaskRun::query()->sole()->task_id, TaskRun::query()->sole()->status]);

        $this->invokeCapability($admin, 'geoflow_tasks', 'stop', ['task_id' => $task->id])->assertOk();
        $this->assertSame('paused', $task->fresh()->status);
    }

    public function test_only_super_administrators_can_change_hosted_site_work_through_the_butler(): void
    {
        Queue::fake();
        $root = $this->createAdmin('p2_hosted_root', AdminRole::SuperAdmin);
        $admin = $this->createAdmin('p2_hosted_admin', AdminRole::Admin);
        $task = $this->runnableTask($admin);
        $task->distributionChannels()->attach(DistributionChannel::query()->create([
            'name' => '托管站', 'domain' => 'https://hosted.example.test', 'endpoint_url' => 'https://hosted.example.test',
            'channel_type' => DistributionChannel::TYPE_HOSTED_SITE, 'status' => 'active',
        ])->id);
        $article = Article::query()->create([
            'title' => '托管文章', 'slug' => 'hosted-article', 'content' => '原正文',
            'category_id' => Category::query()->firstOrFail()->id,
            'author_id' => Author::query()->create(['name' => '托管作者'])->id,
            'task_id' => $task->id, 'status' => 'draft', 'review_status' => 'pending',
        ]);
        $own = Article::query()->create([
            'title' => '普通文章', 'slug' => 'own-article', 'content' => '原正文',
            'category_id' => $article->category_id, 'author_id' => $article->author_id, 'status' => 'draft', 'review_status' => 'pending',
        ]);

        foreach (['update', 'publish', 'schedule', 'hold', 'trash'] as $action) {
            $this->invokeCapability($admin, 'geoflow_articles', $action, ['article_id' => $article->id, 'data' => ['content' => '被改写']])->assertForbidden();
        }
        foreach (['start', 'stop', 'enqueue', 'delete'] as $action) {
            $this->invokeCapability($admin, 'geoflow_tasks', $action, ['task_id' => $task->id])->assertForbidden();
        }
        $this->invokeCapability($admin, 'geoflow_article_quality', 'recheck', ['article_id' => $article->id])->assertForbidden();
        $this->invokeCapability($admin, 'geoflow_articles', 'create_draft', ['data' => ['title' => '注入', 'content' => '注入', 'task_id' => $task->id]])->assertForbidden();
        $this->invokeCapability($admin, 'geoflow_articles', 'update', ['article_id' => $own->id, 'data' => ['task_id' => $task->id]])->assertForbidden();
        $this->assertSame(['原正文', 'draft', 1], [$article->fresh()->content, $article->fresh()->status, Article::query()->where('task_id', $task->id)->count()]);

        $this->invokeCapability($admin, 'geoflow_articles', 'update', ['article_id' => $own->id, 'data' => ['content' => '普通文章可以修改']])->assertOk();
        $this->invokeCapability($root, 'geoflow_articles', 'update', ['article_id' => $article->id, 'data' => ['content' => '超级管理员可以修改']])->assertOk();
        $this->assertSame('超级管理员可以修改', $article->fresh()->content);
    }

    public function test_listing_topics_does_not_query_per_site(): void
    {
        $admin = $this->createAdmin('p2_topic_queries', AdminRole::Admin);
        $count = function () use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->invokeCapability($admin, 'geoflow_topics', 'list')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $count();
        $before = $count();
        foreach (range(1, 20) as $index) {
            Topic::query()->create(['site_key' => 'city:'.$index, 'slug' => 'site-'.$index, 'title' => '分站专题 '.$index, 'normalized_title_key' => 'site-'.$index, 'draft_payload' => ['title' => '分站专题']]);
        }

        $this->assertSame($before, $count());
    }

    public function test_the_butler_opens_topics_only_for_sites_the_account_can_access(): void
    {
        config(['geoflow.hosted_sites.enabled' => true]);
        $root = $this->createAdmin('p2_topic_root', AdminRole::SuperAdmin);
        $admin = $this->createAdmin('p2_topic_admin', AdminRole::Admin);
        $channel = DistributionChannel::query()->create([
            'name' => '托管站', 'domain' => 'https://topics.example.test', 'endpoint_url' => 'https://topics.example.test',
            'channel_type' => DistributionChannel::TYPE_HOSTED_SITE, 'status' => 'active',
        ]);
        $profile = HostedSiteProfile::query()->create([
            'distribution_channel_id' => $channel->id, 'hostname' => 'topics.example.test', 'root_domain' => 'example.test', 'serving_status' => 'online',
        ]);
        $hosted = app(TopicService::class)->create('hosted:'.$profile->id, ['title' => '托管站专题']);
        $primary = app(TopicService::class)->create('primary', ['title' => '主站专题']);
        $before = $hosted->fresh()->getAttributes();

        foreach (['detail', 'publish', 'withdraw'] as $action) {
            $this->invokeCapability($admin, 'geoflow_topics', $action, ['topic_id' => $hosted->id])->assertNotFound();
        }
        $this->assertSame($before, $hosted->fresh()->getAttributes());
        $titles = fn (Admin $actor): array => collect($this->invokeCapability($actor, 'geoflow_topics', 'list')->assertOk()->json('data.items'))->pluck('title')->sort()->values()->all();
        $this->assertSame(['主站专题'], $titles($admin));
        $this->assertCount(2, $titles($root));
        $this->invokeCapability($admin, 'geoflow_topics', 'detail', ['topic_id' => $primary->id])->assertOk();
        $this->invokeCapability($root, 'geoflow_topics', 'withdraw', ['topic_id' => $hosted->id])->assertOk();
    }

    private function runnableTask(Admin $admin): Task
    {
        $model = new AiModel([
            'name' => 'butler model', 'version' => 'test', 'api_key' => app(ApiKeyCrypto::class)->encrypt('test-api-key'),
            'model_id' => 'butler-model', 'model_type' => 'chat', 'api_url' => 'https://ai.example.test', 'status' => 'active',
        ]);
        $model->forceFill(['owner_admin_id' => $admin->id, 'access_scope' => AiModel::ACCESS_SCOPE_USER_CONTENT])->save();
        Category::query()->firstOrCreate(['slug' => 'hosted'], ['name' => '托管']);
        $library = TitleLibrary::query()->create(['name' => 'butler titles']);
        foreach ([1, 2, 3] as $number) {
            Title::query()->create(['library_id' => $library->id, 'title' => 'butler title '.$number, 'keyword' => 'geo']);
        }
        $task = Task::query()->create([
            'name' => 'butler task', 'status' => 'paused', 'schedule_enabled' => 1, 'ai_model_id' => $model->id, 'title_library_id' => $library->id,
        ]);
        $task->forceFill([
            'model_access_admin_id' => $admin->id, 'model_access_admin_role' => 'admin',
            'model_access_policy_version' => AiExecutionContext::CURRENT_RESOLVER_POLICY_VERSION,
            'draft_limit' => 3, 'article_limit' => 3, 'created_count' => 0, 'need_review' => 1, 'publish_scope' => 'local_only',
        ])->save();

        return $task->refresh();
    }

    /** @param array<string,mixed> $arguments */
    private function invokeCapability(Admin $admin, string $tool, string $action, array $arguments = []): TestResponse
    {
        $body = json_encode([
            'actor' => ['admin_id' => (int) $admin->getKey(), 'auth_version' => (int) $admin->auth_version],
            'tool' => $tool,
            'action' => $action,
            'arguments' => $arguments,
        ], JSON_THROW_ON_ERROR);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach (app(HarnessRequestSigner::class)->signHeaders('POST', '/internal/ai-harness/capabilities/invoke', $body) as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', '/internal/ai-harness/capabilities/invoke', [], [], [], $server, $body);
    }

    private function createAdmin(string $username, AdminRole $role): Admin
    {
        return Admin::query()->create([
            'username' => $username,
            'name' => $username,
            'password' => Hash::make('secret-123'),
            'role' => $role->value,
            'status' => 'active',
            'auth_version' => 1,
            'project_scope_mode' => 'all',
        ]);
    }

    private function createConversation(Admin $admin, string $id): AiConversation
    {
        return AiConversation::query()->create([
            'id' => $id,
            'participant_type' => Admin::class,
            'participant_id' => $admin->getKey(),
            'title' => '新对话',
        ]);
    }
}
