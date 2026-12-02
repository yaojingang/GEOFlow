<?php

namespace Tests\Feature;

use App\Data\Ai\AiExecutionContext;
use App\Models\Admin;
use App\Models\AiModel;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\DistributionChannel;
use App\Models\Prompt;
use App\Models\Task;
use App\Models\TaskRun;
use App\Models\Title;
use App\Models\TitleLibrary;
use App\Services\GeoFlow\AiExecutionContextFactory;
use App\Services\GeoFlow\ArticlePublicationEligibilityService;
use App\Services\GeoFlow\ArticleWorkflowTransitionService;
use App\Services\GeoFlow\DistributionOrchestrator;
use App\Services\GeoFlow\TaskLifecycleService;
use App\Services\GeoFlow\TaskMonitoringQueryService;
use App\Services\GeoFlow\WorkerExecutionService;
use App\Support\GeoFlow\ApiKeyCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class TaskDraftOnlyPublishScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_edit_and_view_draft_only_task_without_distribution_channels(): void
    {
        $admin = $this->createAdmin('draft_only_admin');
        $deps = $this->createTaskDependencies($admin);
        $channel = DistributionChannel::query()->create([
            'name' => '目标站点',
            'domain' => 'draft-only-target.example.com',
            'endpoint_url' => 'https://draft-only-target.example.com',
            'status' => 'active',
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.tasks.create'))
            ->assertOk()
            ->assertSee('value="draft_only"', false)
            ->assertSee(__('admin.task_create.distribution.scope_draft_only'));

        $this->actingAs($admin, 'admin')
            ->post(route('admin.tasks.store'), [
                'task_name' => '仅存草稿箱任务',
                'title_library_id' => $deps['title_library']->id,
                'prompt_id' => $deps['prompt']->id,
                'ai_model_id' => $deps['ai_model']->id,
                'fixed_category_id' => $deps['category']->id,
                'status' => 'paused',
                'publish_scope' => Task::PUBLISH_SCOPE_DRAFT_ONLY,
                'article_limit' => 5,
                'draft_limit' => 5,
                'publish_interval' => 60,
                'category_mode' => 'fixed',
                'model_selection_mode' => 'fixed',
                'distribution_channel_ids' => [(string) $channel->id],
            ])
            ->assertRedirect(route('admin.tasks.index'))
            ->assertSessionHasNoErrors();

        $task = Task::query()->where('name', '仅存草稿箱任务')->firstOrFail();
        $this->assertSame(Task::PUBLISH_SCOPE_DRAFT_ONLY, (string) $task->publish_scope);
        $this->assertTrue($task->isDraftOnly());
        $this->assertFalse($task->requiresPublicationScope());
        $this->assertDatabaseMissing('task_distribution_channels', [
            'task_id' => $task->id,
            'distribution_channel_id' => $channel->id,
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.tasks.edit', ['taskId' => $task->id]))
            ->assertOk()
            ->assertSee('name="publish_scope" value="draft_only" checked', false)
            ->assertSee(__('admin.task_create.ai_quality.workflow_draft_only'))
            ->assertSee(__('admin.task_create.ai_quality.publish_cadence_draft_only'));

        $this->actingAs($admin, 'admin')
            ->get(route('admin.tasks.index'))
            ->assertOk()
            ->assertSee(__('admin.tasks.label.publish_scope_draft_only'));

        $health = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.tasks.health'))
            ->assertOk();
        $this->assertSame(
            Task::PUBLISH_SCOPE_DRAFT_ONLY,
            collect($health->json('tasks'))->firstWhere('id', $task->id)['publish_scope'],
        );
    }

    public function test_worker_saves_generated_draft_only_article_locally_and_never_auto_publishes_or_distributes(): void
    {
        Queue::fake();
        Http::fake([
            'https://ai.test/v1/chat/completions' => Http::response([
                'model' => 'test-chat-model',
                'choices' => [[
                    'index' => 0,
                    'message' => ['role' => 'assistant', 'content' => "# 草稿箱标题\n\n仅保存到本地草稿箱的正文内容。"],
                    'finish_reason' => 'stop',
                ]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 20, 'total_tokens' => 30],
            ]),
        ]);

        $admin = $this->createAdmin('draft_only_worker_admin');
        $deps = $this->createTaskDependencies($admin);
        Title::query()->create([
            'library_id' => $deps['title_library']->id,
            'title' => '草稿箱标题',
            'keyword' => 'GEO草稿',
        ]);

        $task = Task::query()->create([
            'name' => '不发布生成任务',
            'title_library_id' => $deps['title_library']->id,
            'prompt_id' => $deps['prompt']->id,
            'ai_model_id' => $deps['ai_model']->id,
            'category_mode' => 'fixed',
            'fixed_category_id' => $deps['category']->id,
            'status' => 'active',
            'schedule_enabled' => 1,
            'need_review' => 0,
            'publish_scope' => Task::PUBLISH_SCOPE_DRAFT_ONLY,
            'article_limit' => 2,
            'draft_limit' => 2,
            'publish_interval' => 60,
        ]);

        $context = $this->createExecutionContext($admin, $task, $deps['ai_model']);
        $result = app(WorkerExecutionService::class)->executeTask((int) $task->id, $context);

        $this->assertSame('generate_draft', $result['meta']['action']);
        $article = Article::query()->findOrFail((int) $result['article_id']);
        $this->assertSame('draft', $article->status);
        $this->assertSame('none', $article->publication_intent);
        $this->assertNull($article->published_at);
        $this->assertNull($task->fresh()->next_publish_at);

        // Even if an existing draft is approved, scheduled, and next_publish_at is in the past, worker must not publish it.
        $article->update([
            'review_status' => 'approved',
            'publication_intent' => 'scheduled',
        ]);
        $task->update([
            'created_count' => 2,
            'next_publish_at' => now()->subMinutes(5),
        ]);

        $secondContext = $this->createExecutionContext($admin, $task->fresh(), $deps['ai_model']);
        $secondResult = app(WorkerExecutionService::class)->executeTask((int) $task->id, $secondContext);

        $this->assertSame('noop', $secondResult['meta']['action']);
        $this->assertNull($secondResult['article_id']);
        $this->assertSame('draft', $article->fresh()->status);
        $this->assertNull($article->fresh()->published_at);
        $this->assertSame(0, (int) $task->fresh()->published_count);
    }

    public function test_scheduler_and_monitoring_never_treat_draft_only_articles_as_publishable(): void
    {
        Queue::fake();
        $admin = $this->createAdmin('draft_only_scheduler_admin');
        $deps = $this->createTaskDependencies($admin);

        $task = Task::query()->create([
            'name' => '草稿箱调度检查',
            'title_library_id' => $deps['title_library']->id,
            'prompt_id' => $deps['prompt']->id,
            'ai_model_id' => $deps['ai_model']->id,
            'category_mode' => 'fixed',
            'fixed_category_id' => $deps['category']->id,
            'status' => 'active',
            'schedule_enabled' => 1,
            'need_review' => 0,
            'publish_scope' => Task::PUBLISH_SCOPE_DRAFT_ONLY,
            'article_limit' => 1,
            'draft_limit' => 1,
            'created_count' => 1,
            'publish_interval' => 60,
            'next_run_at' => now()->subMinute(),
            'next_publish_at' => now()->subMinute(),
        ]);

        Article::query()->create([
            'title' => '历史待排期草稿',
            'slug' => 'legacy-scheduled-draft',
            'content' => '正文内容。',
            'category_id' => $deps['category']->id,
            'author_id' => $deps['author']->id,
            'task_id' => $task->id,
            'status' => 'draft',
            'review_status' => 'approved',
            'publication_intent' => 'scheduled',
        ]);

        $this->assertSame(0, Article::query()->scheduledCandidates($task)->count());

        $snapshot = collect(app(TaskMonitoringQueryService::class)->buildTaskSnapshot())
            ->firstWhere('id', $task->id);
        $this->assertSame(0, $snapshot['publishable_drafts']);
        $this->assertSame('limit_reached', $snapshot['batch_status']);

        Artisan::call('geoflow:schedule-tasks');
        $this->assertSame(0, TaskRun::query()->where('task_id', $task->id)->count());
    }

    public function test_draft_only_task_blocks_scheduling_and_distribution_while_allowing_manual_local_publish(): void
    {
        Queue::fake();
        $admin = $this->createAdmin('draft_only_workflow_admin');
        $deps = $this->createTaskDependencies($admin);
        $channel = DistributionChannel::query()->create([
            'name' => '不应分发渠道',
            'domain' => 'no-sync.example.com',
            'endpoint_url' => 'https://no-sync.example.com',
            'status' => 'active',
        ]);

        $task = Task::query()->create([
            'name' => '不发布工作流任务',
            'title_library_id' => $deps['title_library']->id,
            'prompt_id' => $deps['prompt']->id,
            'ai_model_id' => $deps['ai_model']->id,
            'category_mode' => 'fixed',
            'fixed_category_id' => $deps['category']->id,
            'status' => 'active',
            'schedule_enabled' => 1,
            'need_review' => 0,
            'publish_scope' => Task::PUBLISH_SCOPE_DRAFT_ONLY,
            'article_limit' => 5,
            'draft_limit' => 5,
            'publish_interval' => 60,
        ]);
        $task->distributionChannels()->sync([$channel->id => ['sort_order' => 0]]);

        $article = Article::query()->create([
            'title' => '可手动发布的本地草稿',
            'slug' => 'manual-local-publish-draft',
            'content' => '安全合规的正文内容。',
            'category_id' => $deps['category']->id,
            'author_id' => $deps['author']->id,
            'task_id' => $task->id,
            'status' => 'draft',
            'review_status' => 'auto_approved',
            'publication_intent' => 'none',
        ]);

        $eligibility = app(ArticlePublicationEligibilityService::class)->evaluate($article->fresh(['task']));
        $this->assertNotContains('schedule', $eligibility['actions']);
        $this->assertContains('publish', $eligibility['actions']);

        $transitions = app(ArticleWorkflowTransitionService::class);
        try {
            $transitions->humanAction($article, 'schedule', $admin->id);
            $this->fail('Expected scheduling an article in a draft_only task to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('task_draft_only', $exception->getMessage());
        }

        $published = $transitions->humanAction($article->fresh(), 'publish', $admin->id);
        $this->assertSame('published', $published->status);
        $this->assertSame([], app(DistributionOrchestrator::class)->enqueueForArticle($published->fresh()));
    }

    public function test_api_accepts_draft_only_publish_scope_and_skips_publication_scope_requirement(): void
    {
        Queue::fake();
        $admin = $this->createAdmin('draft_only_api_admin');
        $deps = $this->createTaskDependencies($admin);
        Title::query()->create([
            'library_id' => $deps['title_library']->id,
            'title' => 'API 草稿标题',
        ]);
        $token = $admin->createToken('draft-only-token', ['tasks:read', 'tasks:write'])->plainTextToken;

        $createResponse = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/tasks', [
                'name' => 'API 不发布任务',
                'title_library_id' => $deps['title_library']->id,
                'prompt_id' => $deps['prompt']->id,
                'ai_model_id' => $deps['ai_model']->id,
                'fixed_category_id' => $deps['category']->id,
                'category_mode' => 'fixed',
                'status' => 'paused',
                'publish_scope' => Task::PUBLISH_SCOPE_DRAFT_ONLY,
                'article_limit' => 1,
                'draft_limit' => 1,
                'publish_interval' => 3600,
            ])
            ->assertCreated();

        $taskId = (int) $createResponse->json('data.id');
        $this->assertSame(Task::PUBLISH_SCOPE_DRAFT_ONLY, $createResponse->json('data.publish_scope'));

        $task = Task::query()->findOrFail($taskId);
        $task->update(['need_review' => 0]);
        $this->assertFalse($task->fresh()->requiresPublicationScope());

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/tasks/'.$taskId.'/start', ['enqueue_now' => false])
            ->assertOk();
    }

    public function test_article_edit_hides_schedule_option_translates_blocked_schedule_and_clears_next_publish_at(): void
    {
        $admin = $this->createAdmin('draft_only_article_edit_admin');
        $deps = $this->createTaskDependencies($admin);

        $task = Task::query()->create([
            'name' => '切换为不发布任务',
            'title_library_id' => $deps['title_library']->id,
            'prompt_id' => $deps['prompt']->id,
            'ai_model_id' => $deps['ai_model']->id,
            'category_mode' => 'fixed',
            'fixed_category_id' => $deps['category']->id,
            'status' => 'paused',
            'schedule_enabled' => 0,
            'need_review' => 0,
            'publish_scope' => Task::PUBLISH_SCOPE_LOCAL_ONLY,
            'article_limit' => 5,
            'draft_limit' => 5,
            'publish_interval' => 3600,
            'next_publish_at' => now()->addHour(),
        ]);

        app(TaskLifecycleService::class)->updateTask(
            (int) $task->id,
            ['publish_scope' => Task::PUBLISH_SCOPE_DRAFT_ONLY],
            false,
            (int) $admin->id,
        );
        $this->assertNull($task->fresh()->next_publish_at);

        // Even if a future next_publish_at is present on a draft_only task, eligibility suppresses cadence leakage.
        $task->update(['next_publish_at' => now()->addHour()]);
        $article = Article::query()->create([
            'title' => '不发布任务文章',
            'slug' => 'draft-only-article-edit',
            'content' => '安全合规的正文内容。',
            'category_id' => $deps['category']->id,
            'author_id' => $deps['author']->id,
            'task_id' => $task->id,
            'status' => 'draft',
            'review_status' => 'auto_approved',
            'publication_intent' => 'scheduled',
        ]);

        $evaluation = app(ArticlePublicationEligibilityService::class)->evaluate($article->fresh(['task']));
        $this->assertContains('task_draft_only', $evaluation['blocking_reasons']);
        $this->assertNotContains('publication_interval', $evaluation['blocking_reasons']);
        $this->assertNotContains('task_paused', $evaluation['blocking_reasons']);
        $this->assertNull($evaluation['next_publish_at']);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.articles.edit', ['articleId' => $article->id]))
            ->assertOk()
            ->assertDontSee('<option value="scheduled"', false);

        $this->actingAs($admin, 'admin')
            ->put(route('admin.articles.update', ['articleId' => $article->id]), [
                'title' => $article->title,
                'excerpt' => '摘要',
                'content' => $article->content,
                'keywords' => '',
                'meta_description' => '',
                'category_id' => $deps['category']->id,
                'author_id' => $deps['author']->id,
                'status' => 'scheduled',
                'review_status' => 'keep',
            ])
            ->assertRedirect();

        $this->assertSame(
            [__('article_workflow.reason.task_draft_only')],
            session('errors')?->all(),
        );
    }

    private function createAdmin(string $username): Admin
    {
        return Admin::query()->create([
            'username' => $username,
            'password' => 'secret-123',
            'email' => $username.'@example.com',
            'display_name' => $username,
            'role' => 'admin',
            'status' => 'active',
        ]);
    }

    /**
     * @return array{ai_model:AiModel,prompt:Prompt,title_library:TitleLibrary,category:Category,author:Author}
     */
    private function createTaskDependencies(Admin $admin): array
    {
        $aiModel = AiModel::query()->create([
            'name' => '草稿测试模型',
            'version' => 'test',
            'api_key' => app(ApiKeyCrypto::class)->encrypt('test-api-key'),
            'model_id' => 'test-chat-model',
            'model_type' => 'chat',
            'api_url' => 'https://ai.test',
            'daily_limit' => 10,
            'status' => 'active',
        ]);
        $aiModel->forceFill([
            'owner_admin_id' => $admin->id,
            'access_scope' => AiModel::ACCESS_SCOPE_USER_CONTENT,
        ])->save();

        return [
            'ai_model' => $aiModel,
            'prompt' => Prompt::query()->create([
                'name' => '草稿正文提示词',
                'type' => 'content',
                'content' => '请写 {{title}}',
            ]),
            'title_library' => TitleLibrary::query()->create([
                'name' => '草稿标题库',
            ]),
            'category' => Category::query()->create([
                'name' => '草稿分类',
                'slug' => 'draft-cat-'.uniqid(),
            ]),
            'author' => Author::query()->create([
                'name' => '草稿作者',
                'email' => uniqid().'@example.com',
            ]),
        ];
    }

    private function createExecutionContext(Admin $admin, Task $task, AiModel $model): AiExecutionContext
    {
        $task->forceFill([
            'model_access_admin_id' => $admin->id,
            'model_access_admin_role' => 'admin',
            'model_access_policy_version' => AiExecutionContext::CURRENT_RESOLVER_POLICY_VERSION,
        ])->save();
        $run = TaskRun::query()->create([
            'task_id' => $task->id,
            'status' => 'running',
            'started_at' => now(),
        ]);
        $run->forceFill([
            'model_access_admin_id' => $admin->id,
            'model_access_admin_role' => 'admin',
            'ai_config_access_version' => (int) $admin->ai_config_access_version,
            'requested_ai_model_id' => $model->id,
            'resolver_policy_version' => AiExecutionContext::CURRENT_RESOLVER_POLICY_VERSION,
            'execution_lease_token' => (string) Str::uuid(),
        ])->save();

        return app(AiExecutionContextFactory::class)->fromTaskRun($run);
    }
}
