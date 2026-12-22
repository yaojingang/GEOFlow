<?php

namespace Tests\Feature\AiWorkspace;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\AiButlerInteraction;
use App\Models\AiConversation;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\Task;
use App\Services\Admin\ProjectService;
use App\Services\AiWorkspace\Harness\AiButlerInteractionService;
use App\Services\AiWorkspace\Harness\HarnessRequestSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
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
