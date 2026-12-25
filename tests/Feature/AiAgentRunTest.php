<?php

namespace Tests\Feature;

use App\Ai\Agents\AnalyticsInsightAgent;
use App\Ai\Agents\ContentPlanningAgent;
use App\Ai\Agents\DistributionAdvisorAgent;
use App\Ai\Agents\FactCheckAgent;
use App\Ai\Agents\KnowledgeQaAgent;
use App\Ai\Agents\TaskTriageAgent;
use App\Models\Admin;
use App\Models\AiModel;
use App\Models\AiModelUsageEvent;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\DistributionChannel;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\Task;
use App\Models\TaskRun;
use App\Support\GeoFlow\ApiKeyCrypto;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AiAgentRunTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('geoflow.admin_ui_v3_enabled', true);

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

    public function test_content_planner_returns_sanitized_structured_result_and_records_usage(): void
    {
        ContentPlanningAgent::fake([[
            'angle' => '被 AI 搜索引用',
            'audience' => '内容运营团队',
            'summary' => '围绕 GEO 证据组织内容。',
            'outline' => [
                ['heading' => '为什么重要', 'points' => ['AI 搜索引用'], 'evidence_keys' => ['K1', 'K99']],
            ],
            'questions' => ['AI 搜索如何引用内容？'],
            'title_candidates' => ['GEO 内容如何被 AI 搜索引用'],
            'evidence_gaps' => [],
        ]])->preventStrayPrompts();

        $admin = $this->createAdmin('super_admin', 'agent_run_planner');
        $model = $this->createModel($admin);
        $knowledgeBase = $this->createKnowledgeBase();

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'content-planner']), [
                'ai_model_id' => $model->id,
                'topic' => 'GEOFlow 知识库产品资料',
                'keyword' => 'GEO',
                'knowledge_base_id' => $knowledgeBase->id,
            ]);

        $response->assertOk()
            ->assertJsonPath('data.agent', 'content-planner')
            ->assertJsonPath('data.agent_name', __('ai-agents.agents.content-planner.name'))
            ->assertJsonPath('data.model.id', $model->id)
            ->assertJsonPath('data.result.angle', '被 AI 搜索引用')
            ->assertJsonPath('data.result.outline.0.evidence_keys', ['K1'])
            ->assertJsonPath('data.meta.truncated', false);

        $this->assertGreaterThanOrEqual(1, (int) $response->json('data.meta.evidence_count'));
        ContentPlanningAgent::assertPrompted(
            fn ($prompt): bool => str_contains((string) $prompt->prompt, 'GEOFlow 知识库产品资料')
                && str_contains((string) $prompt->prompt, '【证据 K1】')
        );
        $this->assertDatabaseHas('ai_model_usage_events', [
            'operation' => 'ai_agent.content-planner',
            'status' => 'succeeded',
            'execution_admin_id' => $admin->id,
            'ai_model_id' => $model->id,
        ]);
    }

    public function test_run_without_a_usable_model_returns_model_unavailable(): void
    {
        ContentPlanningAgent::fake()->preventStrayPrompts();

        $admin = $this->createAdmin('admin', 'agent_run_no_model');

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'content-planner']), [
                'topic' => '没有模型的智能体',
            ]);

        $response->assertUnprocessable()
            ->assertJsonPath('error_code', 'ai_model_unavailable')
            ->assertJsonPath('message', __('ai-agents.errors.model_unavailable'));

        ContentPlanningAgent::assertNeverPrompted();
    }

    public function test_another_admins_model_cannot_be_used(): void
    {
        ContentPlanningAgent::fake()->preventStrayPrompts();

        $admin = $this->createAdmin('admin', 'agent_run_model_guest');
        $owner = $this->createAdmin('admin', 'agent_run_model_owner');
        $foreignModel = $this->createModel($owner);

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'content-planner']), [
                'ai_model_id' => $foreignModel->id,
                'topic' => '使用他人的模型',
            ]);

        $response->assertUnprocessable()
            ->assertJsonPath('error_code', 'ai_model_unavailable');

        ContentPlanningAgent::assertNeverPrompted();
    }

    public function test_knowledge_qa_rejects_missing_evidence_without_calling_the_model(): void
    {
        KnowledgeQaAgent::fake()->preventStrayPrompts();

        $admin = $this->createAdmin('admin', 'agent_run_empty_kb');
        $model = $this->createModel($admin);
        $emptyKnowledgeBase = KnowledgeBase::query()->create([
            'name' => '空知识库',
            'content' => '',
            'usage_count' => 0,
        ]);

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'knowledge-qa']), [
                'ai_model_id' => $model->id,
                'knowledge_base_id' => $emptyKnowledgeBase->id,
                'question' => '知识库里有什么？',
            ]);

        $response->assertUnprocessable()
            ->assertJsonPath('error_code', 'knowledge_unavailable')
            ->assertJsonPath('message', __('ai-agents.errors.knowledge_unavailable'));

        KnowledgeQaAgent::assertNeverPrompted();
    }

    public function test_knowledge_qa_returns_answer_with_filtered_citations(): void
    {
        KnowledgeQaAgent::fake([[
            'answer' => 'GEOFlow 知识库提供经过审核的产品资料。',
            'confidence' => 'high',
            'citations' => [
                ['evidence_key' => 'K1', 'quote' => 'GEOFlow 知识库提供经过审核的产品资料。'],
                ['evidence_key' => 'K99', 'quote' => '不存在的证据'],
                ['evidence_key' => 'K1', 'quote' => '编造的引用片段'],
                ['evidence_key' => 'K1', 'quote' => '   '],
            ],
            'not_covered' => [],
            'follow_up_questions' => ['如何更新知识库？'],
        ]])->preventStrayPrompts();

        $admin = $this->createAdmin('admin', 'agent_run_qa');
        $model = $this->createModel($admin);
        $knowledgeBase = $this->createKnowledgeBase();

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'knowledge-qa']), [
                'ai_model_id' => $model->id,
                'knowledge_base_id' => $knowledgeBase->id,
                'question' => 'GEOFlow 知识库有什么？',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.result.answer', 'GEOFlow 知识库提供经过审核的产品资料。')
            ->assertJsonCount(1, 'data.result.citations')
            ->assertJsonPath('data.result.citations.0.evidence_key', 'K1');
    }

    public function test_fact_checker_marks_long_article_content_as_truncated(): void
    {
        FactCheckAgent::fake([[
            'summary' => '发现一条高风险主张。',
            'risk_level' => 'high',
            'claims' => [[
                'claim' => '某个数字',
                'verdict' => 'unverified',
                'severity' => 'high',
                'evidence_keys' => [],
                'reason' => '证据未覆盖。',
                'suggestion' => '补充来源。',
            ]],
            'limitations' => ['文章内容已截断。'],
        ]])->preventStrayPrompts();

        $admin = $this->createAdmin('admin', 'agent_run_fact');
        $model = $this->createModel($admin);
        $article = $this->createArticle(str_repeat('长文', 7000));

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'fact-checker']), [
                'ai_model_id' => $model->id,
                'article_id' => $article->id,
            ]);

        $response->assertOk()
            ->assertJsonPath('data.result.risk_level', 'high')
            ->assertJsonPath('data.meta.truncated', true);

        FactCheckAgent::assertPrompted(
            fn ($prompt): bool => str_contains((string) $prompt->prompt, '"content_truncated":true')
        );
    }

    public function test_distribution_advisor_uses_the_channel_catalog_and_sanitizes_the_result(): void
    {
        DistributionAdvisorAgent::fake([[
            'summary' => '优先发布到主站。',
            'recommendations' => [
                [
                    'channel_id' => 1,
                    'channel_name' => '模型编造的站点名',
                    'fit' => 'high',
                    'reason' => '匹配',
                    'title_suggestion' => '建议标题',
                    'publish_window' => '工作日上午',
                ],
                [
                    'channel_id' => 9999,
                    'channel_name' => '不存在渠道',
                    'fit' => 'low',
                    'reason' => '模型猜测',
                    'title_suggestion' => '',
                    'publish_window' => '',
                ],
            ],
            'risks' => [],
            'checklist' => ['检查摘要'],
        ]])->preventStrayPrompts();

        $admin = $this->createAdmin('super_admin', 'agent_run_distribution');
        $model = $this->createModel($admin);
        $article = $this->createArticle();
        $channel = DistributionChannel::query()->create([
            'name' => '主站渠道',
            'domain' => 'agent-run.example.test',
            'endpoint_url' => 'https://agent-run.example.test',
            'channel_type' => DistributionChannel::TYPE_HOSTED_SITE,
            'status' => DistributionChannel::STATUS_ACTIVE,
        ]);

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'distribution-advisor']), [
                'ai_model_id' => $model->id,
                'article_id' => $article->id,
            ]);

        $response->assertOk();
        $actualChannelId = (int) $response->json('data.result.recommendations.0.channel_id');
        $this->assertSame((int) $channel->id, $actualChannelId);
        $response->assertJsonPath('data.result.recommendations.0.channel_name', '主站渠道');
        $response->assertJsonPath('data.result.recommendations.1.channel_id', null);
        $response->assertJsonPath('data.result.recommendations.1.channel_name', '');

        DistributionAdvisorAgent::assertPrompted(
            fn ($prompt): bool => str_contains((string) $prompt->prompt, $channel->name)
        );
    }

    public function test_distribution_advisor_is_forbidden_for_regular_admins(): void
    {
        DistributionAdvisorAgent::fake()->preventStrayPrompts();

        $admin = $this->createAdmin('admin', 'agent_run_distribution_regular');
        $model = $this->createModel($admin);
        $article = $this->createArticle();

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'distribution-advisor']), [
                'ai_model_id' => $model->id,
                'article_id' => $article->id,
            ])
            ->assertForbidden();

        DistributionAdvisorAgent::assertNeverPrompted();
    }

    public function test_analytics_insight_runs_for_regular_admins(): void
    {
        AnalyticsInsightAgent::fake([[
            'headline' => '本期内容产出稳定。',
            'key_findings' => [['title' => '文章', 'detail' => '新增 0 篇', 'metric' => 'articles_created']],
            'recommendations' => [['action' => '保持节奏', 'reason' => '数据稳定', 'priority' => 'medium']],
            'data_gaps' => [],
        ]])->preventStrayPrompts();

        $admin = $this->createAdmin('admin', 'agent_run_analytics');
        $model = $this->createModel($admin);
        Task::query()->create(['name' => '统计任务', 'status' => 'active']);

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'analytics-insight']), [
                'ai_model_id' => $model->id,
                'days' => 7,
            ]);

        $response->assertOk()
            ->assertJsonPath('data.result.headline', '本期内容产出稳定。')
            ->assertJsonPath('data.meta.truncated', false);

        AnalyticsInsightAgent::assertPrompted(function ($prompt): bool {
            $payload = json_decode((string) $prompt->prompt, true);

            return is_array($payload)
                && ($payload['days'] ?? null) === 7
                && isset($payload['current'], $payload['previous'], $payload['snapshot'])
                && ! array_key_exists('successful_distributions', (array) ($payload['current'] ?? []));
        });
    }

    public function test_task_triage_reads_task_context_and_stays_read_only(): void
    {
        TaskTriageAgent::fake([[
            'diagnosis' => '最近一次运行失败。',
            'needs_human' => true,
            'likely_causes' => [['cause' => '上游超时', 'confidence' => 'medium', 'evidence' => '最近运行 error_code']],
            'next_steps' => [['action' => '检查上游服务', 'detail' => '确认模型服务可用', 'priority' => 'high']],
            'risk_notes' => ['不要跳过质检。'],
        ]])->preventStrayPrompts();

        $admin = $this->createAdmin('admin', 'agent_run_triage');
        $model = $this->createModel($admin);
        $article = $this->createArticle();
        $task = Task::query()->create(['name' => '失败任务', 'status' => 'active', 'article_limit' => 3, 'created_count' => 1]);
        $run = TaskRun::query()->create([
            'task_id' => $task->id,
            'article_id' => $article->id,
            'status' => 'failed',
            'error_message' => '上游模型超时',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);
        $run->forceFill(['error_code' => 'provider_timeout'])->save();
        $articleCount = Article::query()->count();
        $taskCount = Task::query()->count();
        $runCount = TaskRun::query()->count();

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'task-triage']), [
                'ai_model_id' => $model->id,
                'task_id' => $task->id,
            ]);

        $response->assertOk()
            ->assertJsonPath('data.result.diagnosis', '最近一次运行失败。')
            ->assertJsonPath('data.result.needs_human', true);

        TaskTriageAgent::assertPrompted(
            fn ($prompt): bool => str_contains((string) $prompt->prompt, '上游模型超时')
                && str_contains((string) $prompt->prompt, '失败任务')
        );
        $this->assertSame($articleCount, Article::query()->count());
        $this->assertSame($taskCount, Task::query()->count());
        $this->assertSame($runCount, TaskRun::query()->count());
    }

    public function test_invalid_structured_output_returns_invalid_output_error_code(): void
    {
        ContentPlanningAgent::fake([['angle' => '缺少其他字段']])->preventStrayPrompts();

        $admin = $this->createAdmin('admin', 'agent_run_invalid_output');
        $model = $this->createModel($admin);

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'content-planner']), [
                'ai_model_id' => $model->id,
                'topic' => '输出不完整',
            ]);

        $response->assertUnprocessable()
            ->assertJsonPath('error_code', 'invalid_output')
            ->assertJsonPath('message', __('ai-agents.errors.invalid_output'));

        $this->assertSame(1, AiModelUsageEvent::query()->where('status', 'discarded')->count());
        $this->assertSame(1, (int) $model->fresh()->used_today);
        $this->assertSame(0, (int) $model->fresh()->total_used);
    }

    public function test_model_failures_return_model_failed_error_code(): void
    {
        ContentPlanningAgent::fake(function (): never {
            throw new RuntimeException('provider unavailable');
        })->preventStrayPrompts();

        $admin = $this->createAdmin('admin', 'agent_run_model_failure');
        $model = $this->createModel($admin);

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'content-planner']), [
                'ai_model_id' => $model->id,
                'topic' => '模型失败',
            ]);

        $response->assertUnprocessable()
            ->assertJsonPath('error_code', 'model_failed')
            ->assertJsonPath('message', __('ai-agents.errors.model_failed'));

        $this->assertSame(1, AiModelUsageEvent::query()->where('status', 'failed')->count());
        $this->assertSame(1, (int) $model->fresh()->used_today);
        $this->assertSame(0, (int) $model->fresh()->total_used);
    }

    public function test_failed_attempt_consumes_daily_quota_and_second_call_reports_quota_exhausted(): void
    {
        $admin = $this->createAdmin('super_admin', 'agent_run_quota');
        $model = $this->createModel($admin, ['daily_limit' => 1]);
        ContentPlanningAgent::fake(function (): never {
            throw new RuntimeException('provider failed');
        })->preventStrayPrompts();

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'content-planner']), [
                'ai_model_id' => $model->id,
                'topic' => 'GEO 主题',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'model_failed');

        $this->assertSame(1, (int) $model->fresh()->used_today);

        ContentPlanningAgent::fake([[
            'angle' => '角度',
            'audience' => '读者',
            'summary' => '摘要',
            'outline' => [],
            'questions' => [],
            'title_candidates' => [],
            'evidence_gaps' => [],
        ]])->preventStrayPrompts();

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'content-planner']), [
                'ai_model_id' => $model->id,
                'topic' => 'GEO 主题',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'model_quota_exhausted')
            ->assertJsonPath('message', __('ai-agents.errors.model_quota_exhausted'));

        $this->assertSame(1, (int) $model->fresh()->used_today);
    }

    public function test_admin_activity_log_does_not_store_agent_free_text_inputs(): void
    {
        ContentPlanningAgent::fake([[
            'angle' => '角度',
            'audience' => '读者',
            'summary' => '摘要',
            'outline' => [],
            'questions' => [],
            'title_candidates' => [],
            'evidence_gaps' => [],
        ]])->preventStrayPrompts();

        $admin = $this->createAdmin('super_admin', 'agent_run_audit');
        $model = $this->createModel($admin);
        $secretTopic = '敏感主题-'.Str::random(12);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'content-planner']), [
                'ai_model_id' => $model->id,
                'topic' => $secretTopic,
            ])
            ->assertOk();

        $log = DB::table('admin_activity_logs')
            ->where('action', 'like', 'admin.ai-agents.run%')
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($log);
        $details = (string) $log->details;
        $this->assertStringContainsString('content-planner', $details);
        $this->assertStringContainsString('"ai_model_id":"'.$model->id.'"', $details);
        $this->assertStringNotContainsString($secretTopic, $details);
    }

    public function test_assigned_scope_admin_cannot_run_agents_on_out_of_scope_articles(): void
    {
        FactCheckAgent::fake()->preventStrayPrompts();

        $admin = $this->createAdmin('admin', 'agent_run_assigned_scope');
        $admin->forceFill(['project_scope_mode' => 'assigned'])->save();
        $model = $this->createModel($admin);
        $article = $this->createArticle();

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'fact-checker']), [
                'ai_model_id' => $model->id,
                'article_id' => $article->id,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'article_unavailable')
            ->assertJsonPath('message', __('ai-agents.errors.article_unavailable'));

        FactCheckAgent::assertNeverPrompted();
        $this->assertSame(0, AiModelUsageEvent::query()->count());
    }

    public function test_validation_errors_and_unknown_agents_are_rejected(): void
    {
        $admin = $this->createAdmin('admin', 'agent_run_validation');
        $model = $this->createModel($admin);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'content-planner']), [
                'ai_model_id' => $model->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('topic');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'knowledge-qa']), [
                'ai_model_id' => $model->id,
                'question' => '没有问题所需的知识库',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('knowledge_base_id');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-agents.run', ['agent' => 'unknown-agent']), [
                'ai_model_id' => $model->id,
            ])
            ->assertNotFound();
    }

    private function createAdmin(string $role, string $username): Admin
    {
        return Admin::query()->create([
            'username' => $username,
            'password' => 'secret-123',
            'email' => $username.'@example.com',
            'display_name' => 'AI Agent Admin',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function createModel(Admin $owner, array $overrides = []): AiModel
    {
        $model = AiModel::query()->create(array_merge([
            'name' => '智能体运行模型',
            'version' => 'test',
            'api_key' => app(ApiKeyCrypto::class)->encrypt('test-api-key'),
            'model_id' => 'test-chat-model',
            'model_type' => 'chat',
            'api_url' => 'https://ai.test',
            'failover_priority' => 100,
            'daily_limit' => 0,
            'used_today' => 0,
            'total_used' => 0,
            'status' => 'active',
        ], $overrides));
        $model->forceFill([
            'owner_admin_id' => $owner->id,
            'access_scope' => AiModel::ACCESS_SCOPE_USER_CONTENT,
        ])->save();

        return $model;
    }

    private function createKnowledgeBase(string $content = 'GEOFlow 知识库提供经过审核的产品资料。'): KnowledgeBase
    {
        $knowledgeBase = KnowledgeBase::query()->create([
            'name' => '智能体运行知识库',
            'content' => $content,
            'usage_count' => 0,
            'risk_level' => 'low',
            'review_status' => 'reviewed',
        ]);
        KnowledgeChunk::query()->create([
            'knowledge_base_id' => $knowledgeBase->id,
            'chunk_index' => 0,
            'content' => $content,
            'chunk_title' => 'GEO 产品资料',
        ]);

        return $knowledgeBase;
    }

    private function createArticle(string $content = '这是一篇用于智能体运行测试的文章。'): Article
    {
        $category = Category::query()->create([
            'name' => '智能体运行分类',
            'slug' => 'ai-agent-run-category-'.count(Category::query()->get()),
        ]);
        $author = Author::query()->create(['name' => '智能体运行作者']);

        return Article::query()->create([
            'title' => '智能体运行文章',
            'slug' => 'ai-agent-run-article-'.count(Article::withTrashed()->get()),
            'content' => $content,
            'category_id' => $category->id,
            'author_id' => $author->id,
            'status' => 'draft',
            'review_status' => 'pending',
        ]);
    }
}
