<?php

namespace Tests\Feature;

use App\Ai\Agents\AnalyticsInsightAgent;
use App\Ai\Agents\ContentPlanningAgent;
use App\Ai\Agents\DistributionAdvisorAgent;
use App\Ai\Agents\FactCheckAgent;
use App\Ai\Agents\KnowledgeQaAgent;
use App\Ai\Agents\TaskTriageAgent;
use App\Data\Admin\ProjectScope;
use App\Exceptions\AiModelAccessException;
use App\Exceptions\AiModelRuntimeEligibilityException;
use App\Models\Admin;
use App\Models\AiModel;
use App\Models\AiModelUsageEvent;
use App\Models\AiVisibilityRun;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\DistributionChannel;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\LeadSubmission;
use App\Models\Task;
use App\Models\TaskRun;
use App\Services\AiAgents\AiAgentCatalog;
use App\Services\AiAgents\AiAgentRunException;
use App\Services\AiAgents\AiAgentRunner;
use App\Support\GeoFlow\ApiKeyCrypto;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AiAgentRunnerTest extends TestCase
{
    use RefreshDatabase;

    public function test_content_planner_uses_retrieved_evidence_and_filters_invented_evidence_keys(): void
    {
        $admin = $this->createAdmin('content_planner');
        $model = $this->createModel($admin);
        $knowledgeBase = $this->createKnowledgeBase('GEO 内容工程需要结合检索证据与结构化写作流程，提升被 AI 搜索引用的机会。');

        $fake = [
            'angle' => '从证据工程角度切入',
            'audience' => '内容运营负责人',
            'summary' => '围绕 GEO 内容工程给出策划。',
            'outline' => [[
                'heading' => '为什么需要证据工程',
                'points' => ['证据是内容被 AI 搜索引用的基础'],
                'evidence_keys' => ['K1', 'K9', 'K1'],
            ]],
            'questions' => ['GEO 内容如何被 AI 搜索引用？'],
            'title_candidates' => ['GEO 内容工程实战指南'],
            'evidence_gaps' => ['缺少效果数据'],
        ];
        $capturedPrompts = [];
        ContentPlanningAgent::fake(function (string $prompt) use (&$capturedPrompts, $fake): array {
            $capturedPrompts[] = $prompt;

            return $fake;
        })->preventStrayPrompts();

        $run = $this->runAgent($admin, 'content-planner', [
            'topic' => 'GEO 内容工程',
            'keyword' => 'GEO',
            'knowledge_base_id' => $knowledgeBase->id,
            'ai_model_id' => $model->id,
        ]);

        $expected = $fake;
        $expected['outline'][0]['evidence_keys'] = ['K1'];
        $this->assertRunShape($run, $model, 'content-planner', 1, 0, false);
        $this->assertSame($expected, $run['result']);
        $this->assertSucceededUsageEvents('content-planner', 1);

        $this->assertCount(1, $capturedPrompts);
        $payload = $this->decodePrompt($capturedPrompts[0]);
        $this->assertSame(['topic', 'keyword', 'knowledge_context'], array_keys($payload));
        $this->assertSame('GEO 内容工程', $payload['topic']);
        $this->assertSame('GEO', $payload['keyword']);
        $this->assertStringContainsString('【证据 K1】', $payload['knowledge_context']);
        $this->assertStringContainsString('GEO 内容工程需要结合检索证据', $payload['knowledge_context']);
    }

    public function test_fact_checker_truncates_long_articles_and_succeeds(): void
    {
        $admin = $this->createAdmin('fact_checker');
        $model = $this->createModel($admin);
        $article = $this->createArticle([
            'title' => 'GEO 长文核查',
            'excerpt' => '长文摘要',
            'content' => str_repeat('事', 12050),
        ]);
        $knowledgeBase = $this->createKnowledgeBase('GEO 长文核查证据：用于核查文章主张的证据片段。');

        $fake = [
            'summary' => '核查了长文，部分主张缺少证据。',
            'risk_level' => 'medium',
            'claims' => [[
                'claim' => '文章中的一条主张',
                'verdict' => 'unverified',
                'severity' => 'medium',
                'evidence_keys' => ['K1', 'K7'],
                'reason' => '知识证据未覆盖该主张',
                'suggestion' => '补充可核验来源',
            ]],
            'limitations' => ['文章内容已截断，核查仅覆盖已提供的文本'],
        ];
        $capturedPrompts = [];
        FactCheckAgent::fake(function (string $prompt) use (&$capturedPrompts, $fake): array {
            $capturedPrompts[] = $prompt;

            return $fake;
        })->preventStrayPrompts();

        $run = $this->runAgent($admin, 'fact-checker', [
            'article_id' => $article->id,
            'knowledge_base_id' => $knowledgeBase->id,
            'ai_model_id' => $model->id,
        ]);

        $expected = $fake;
        $expected['claims'][0]['evidence_keys'] = ['K1'];
        $this->assertRunShape($run, $model, 'fact-checker', 1, 0, true);
        $this->assertSame($expected, $run['result']);
        $this->assertSucceededUsageEvents('fact-checker', 2);

        $this->assertCount(1, $capturedPrompts);
        $payload = $this->decodePrompt($capturedPrompts[0]);
        $this->assertSame(['article', 'knowledge_context'], array_keys($payload));
        $this->assertSame(['title', 'excerpt', 'content', 'content_truncated'], array_keys($payload['article']));
        $this->assertSame('GEO 长文核查', $payload['article']['title']);
        $this->assertSame('长文摘要', $payload['article']['excerpt']);
        $this->assertTrue($payload['article']['content_truncated']);
        $this->assertSame(12000, mb_strlen($payload['article']['content'], 'UTF-8'));
        $this->assertStringContainsString('【证据 K1】', $payload['knowledge_context']);
    }

    public function test_knowledge_qa_answers_with_grounded_citations_and_drops_ungrounded_ones(): void
    {
        $admin = $this->createAdmin('knowledge_qa');
        $model = $this->createModel($admin);
        $groundedQuote = '知识库问答只依据检索证据回答';
        $knowledgeBase = $this->createKnowledgeBase('GEOFlow 的'.$groundedQuote.'，并给出可核对引用。');

        $fabricatedCitations = [
            ['evidence_key' => 'K9', 'quote' => '不存在的证据编号'],
            ['evidence_key' => 'K1', 'quote' => '编造的引用片段'],
            ['evidence_key' => 'K1', 'quote' => '   '],
        ];
        for ($index = 0; $index < 12; $index++) {
            $fabricatedCitations[] = ['evidence_key' => 'K1', 'quote' => $groundedQuote];
        }

        $fake = [
            'answer' => '只依据证据回答。',
            'confidence' => 'high',
            'citations' => $fabricatedCitations,
            'not_covered' => [],
            'follow_up_questions' => ['如何补充证据？'],
        ];
        $capturedPrompts = [];
        KnowledgeQaAgent::fake(function (string $prompt) use (&$capturedPrompts, $fake): array {
            $capturedPrompts[] = $prompt;

            return $fake;
        })->preventStrayPrompts();

        $run = $this->runAgent($admin, 'knowledge-qa', [
            'knowledge_base_id' => $knowledgeBase->id,
            'question' => '知识库问答依据什么？',
            'ai_model_id' => $model->id,
        ]);

        $expected = $fake;
        $expected['citations'] = array_fill(0, 10, ['evidence_key' => 'K1', 'quote' => $groundedQuote]);
        $this->assertRunShape($run, $model, 'knowledge-qa', 1, 0, false);
        $this->assertSame($expected, $run['result']);
        $this->assertCount(10, $run['result']['citations']);
        $quotes = array_column($run['result']['citations'], 'quote');
        $this->assertNotContains('编造的引用片段', $quotes);
        $this->assertNotContains('不存在的证据编号', $quotes);
        $this->assertNotContains('   ', $quotes);
        $this->assertSucceededUsageEvents('knowledge-qa', 3);

        $this->assertCount(1, $capturedPrompts);
        $payload = $this->decodePrompt($capturedPrompts[0]);
        $this->assertSame(['question', 'knowledge_context'], array_keys($payload));
        $this->assertSame('知识库问答依据什么？', $payload['question']);
        $this->assertStringContainsString('【证据 K1】', $payload['knowledge_context']);
        $this->assertStringContainsString('知识库问答只依据检索证据回答', $payload['knowledge_context']);
    }

    public function test_knowledge_qa_rejects_empty_evidence_before_calling_the_model(): void
    {
        $admin = $this->createAdmin('knowledge_qa_empty');
        $model = $this->createModel($admin);
        $knowledgeBase = KnowledgeBase::query()->create([
            'name' => '空知识库',
            'content' => '',
            'usage_count' => 0,
        ]);
        KnowledgeQaAgent::fake()->preventStrayPrompts();

        try {
            $this->runAgent($admin, 'knowledge-qa', [
                'knowledge_base_id' => $knowledgeBase->id,
                'question' => '没有证据可以回答的问题',
                'ai_model_id' => $model->id,
            ]);
            $this->fail('Expected knowledge_unavailable to be thrown.');
        } catch (AiAgentRunException $exception) {
            $this->assertSame('knowledge_unavailable', $exception->errorCode);
            $this->assertSame(__('ai-agents.errors.knowledge_unavailable'), $exception->getMessage());
        }

        KnowledgeQaAgent::assertNeverPrompted();
        $this->assertSame(0, AiModelUsageEvent::query()->count());
        $this->assertSame(0, (int) $model->fresh()->used_today);
        $this->assertSame(0, (int) $model->fresh()->total_used);
    }

    public function test_distribution_advisor_sanitizes_channel_references_and_skips_deleting_channels(): void
    {
        $superAdmin = $this->createAdmin('distribution_advisor', 'super_admin');
        $model = $this->createModel($superAdmin);
        $article = $this->createArticle([
            'title' => 'GEO 分发文章',
            'excerpt' => '分发摘要',
            'keywords' => 'GEO,AI 搜索',
            'meta_description' => '分发元描述',
            'content' => str_repeat('分', 3100),
        ]);
        $active = $this->createChannel('Beta 活跃站点', 'beta.sites.test', DistributionChannel::STATUS_ACTIVE);
        $paused = $this->createChannel('Alpha 暂停站点', 'alpha.sites.test', DistributionChannel::STATUS_PAUSED);
        $deleting = $this->createChannel('Gamma 删除中站点', 'gamma.sites.test', DistributionChannel::STATUS_DELETING);

        $fake = [
            'summary' => '建议优先分发到活跃渠道。',
            'recommendations' => [
                [
                    'channel_id' => $paused->id,
                    'channel_name' => '模型猜测的名称',
                    'fit' => 'medium',
                    'reason' => '渠道处于暂停状态',
                    'title_suggestion' => 'GEO 分发文章（暂停站点版）',
                    'publish_window' => '恢复后发布',
                ],
                [
                    'channel_id' => 99999,
                    'channel_name' => '不存在的渠道',
                    'fit' => 'low',
                    'reason' => '模型编造的渠道',
                    'title_suggestion' => '编造标题',
                    'publish_window' => '随时',
                ],
                [
                    'channel_id' => $deleting->id,
                    'channel_name' => '正在删除的渠道',
                    'fit' => 'low',
                    'reason' => '渠道正在删除',
                    'title_suggestion' => '不应推荐',
                    'publish_window' => '随时',
                ],
                [
                    'channel_id' => $active->id,
                    'channel_name' => '另一个被模型改写的名称',
                    'fit' => 'high',
                    'reason' => '渠道活跃且健康',
                    'title_suggestion' => 'GEO 分发文章（活跃站点版）',
                    'publish_window' => '工作日发布',
                ],
            ],
            'risks' => ['存在暂停渠道'],
            'checklist' => ['确认目标站点可访问'],
        ];
        $capturedPrompts = [];
        DistributionAdvisorAgent::fake(function (string $prompt) use (&$capturedPrompts, $fake): array {
            $capturedPrompts[] = $prompt;

            return $fake;
        })->preventStrayPrompts();

        $run = $this->runAgent($superAdmin, 'distribution-advisor', [
            'article_id' => $article->id,
            'ai_model_id' => $model->id,
        ]);

        $expected = $fake;
        $expected['recommendations'][0]['channel_name'] = 'Alpha 暂停站点';
        $expected['recommendations'][1]['channel_id'] = null;
        $expected['recommendations'][1]['channel_name'] = '';
        $expected['recommendations'][2]['channel_id'] = null;
        $expected['recommendations'][2]['channel_name'] = '';
        $expected['recommendations'][3]['channel_id'] = $active->id;
        $expected['recommendations'][3]['channel_name'] = 'Beta 活跃站点';

        $this->assertRunShape($run, $model, 'distribution-advisor', 0, 2, true);
        $this->assertSame($expected, $run['result']);
        $this->assertSame($paused->id, $run['result']['recommendations'][0]['channel_id']);
        $this->assertNull($run['result']['recommendations'][1]['channel_id']);
        $this->assertSame('', $run['result']['recommendations'][1]['channel_name']);
        $this->assertNull($run['result']['recommendations'][2]['channel_id']);
        $this->assertSame('', $run['result']['recommendations'][2]['channel_name']);
        $this->assertSame('Beta 活跃站点', $run['result']['recommendations'][3]['channel_name']);
        $this->assertSucceededUsageEvents('distribution-advisor', 4);

        $this->assertCount(1, $capturedPrompts);
        $payload = $this->decodePrompt($capturedPrompts[0]);
        $this->assertSame(['article', 'channels', 'channels_truncated'], array_keys($payload));
        $this->assertFalse($payload['channels_truncated']);
        $this->assertSame(['title', 'excerpt', 'keywords', 'meta_description', 'content'], array_keys($payload['article']));
        $this->assertSame('GEO 分发文章', $payload['article']['title']);
        $this->assertSame(3000, mb_strlen($payload['article']['content'], 'UTF-8'));
        $this->assertCount(2, $payload['channels']);
        $this->assertSame([$active->id, $paused->id], array_column($payload['channels'], 'channel_id'));
        $this->assertSame(
            ['channel_id', 'name', 'type', 'status', 'domain', 'description', 'last_health_status'],
            array_keys($payload['channels'][0]),
        );
        $this->assertSame('Beta 活跃站点', $payload['channels'][0]['name']);
        $this->assertNotContains($deleting->id, array_column($payload['channels'], 'channel_id'));
    }

    public function test_analytics_insight_compares_periods_and_hides_distribution_metrics_from_ordinary_admins(): void
    {
        Http::fake();

        $ordinary = $this->createAdmin('analytics_ordinary', 'admin');
        $ordinaryModel = $this->createModel($ordinary);
        $superAdmin = $this->createAdmin('analytics_super', 'super_admin');
        $superModel = $this->createModel($superAdmin);

        $category = Category::query()->create(['name' => '数据洞察分类', 'slug' => 'analytics-insight-category']);
        $author = Author::query()->create(['name' => '数据洞察作者']);
        $syncedChannel = $this->createChannel('数据洞察同步站点', 'analytics-synced.sites.test', DistributionChannel::STATUS_ACTIVE);
        $failedChannel = $this->createChannel('数据洞察失败站点', 'analytics-failed.sites.test', DistributionChannel::STATUS_ACTIVE);

        $activeTask = Task::query()->create(['name' => '运行中的 GEO 任务', 'status' => 'active']);
        Task::query()->create(['name' => '已暂停的 GEO 任务', 'status' => 'paused']);

        $currentArticle = $this->createArticle([
            'title' => '当前周期已发布文章',
            'slug' => 'analytics-current-published',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'task_id' => $activeTask->id,
            'status' => 'published',
            'review_status' => 'approved',
            'published_at' => now()->subDay(),
        ]);
        $this->createArticle([
            'title' => '当前周期草稿',
            'slug' => 'analytics-current-draft',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'task_id' => $activeTask->id,
            'status' => 'draft',
            'review_status' => 'pending',
        ]);
        $previousArticle = $this->createArticle([
            'title' => '上一周期已发布文章',
            'slug' => 'analytics-previous-published',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'task_id' => $activeTask->id,
            'status' => 'published',
            'review_status' => 'approved',
            'published_at' => now()->subDays(10),
        ]);
        $previousDraft = $this->createArticle([
            'title' => '上一周期草稿',
            'slug' => 'analytics-previous-draft',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'task_id' => $activeTask->id,
            'status' => 'draft',
            'review_status' => 'pending',
        ]);
        $deletedArticle = $this->createArticle([
            'title' => '已删除文章',
            'slug' => 'analytics-deleted-article',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'task_id' => $activeTask->id,
            'status' => 'draft',
            'review_status' => 'pending',
        ]);
        DB::table('articles')->whereIn('id', [$previousArticle->id, $previousDraft->id])->update([
            'created_at' => now()->subDays(10),
        ]);

        LeadSubmission::query()->create(['status' => 'new', 'payload' => ['name' => '当前周期线索']]);
        $previousLeadIds = [];
        foreach ([1, 2] as $index) {
            $previousLeadIds[] = LeadSubmission::query()->create([
                'status' => 'new',
                'payload' => ['name' => '上一周期线索'.$index],
            ])->id;
        }
        DB::table('lead_submissions')->whereIn('id', $previousLeadIds)->update(['created_at' => now()->subDays(9)]);

        AiVisibilityRun::query()->create([
            'keyword' => 'geo',
            'prompt' => 'geo',
            'provider_type' => AiVisibilityRun::PROVIDER_DEEPSEEK_ANALYSIS,
            'status' => AiVisibilityRun::STATUS_COMPLETED,
        ]);
        AiVisibilityRun::query()->create([
            'keyword' => 'geo',
            'prompt' => 'geo',
            'provider_type' => AiVisibilityRun::PROVIDER_COMPETITOR_DETECTION,
            'status' => AiVisibilityRun::STATUS_COMPLETED,
        ]);
        $previousRun = AiVisibilityRun::query()->create([
            'keyword' => 'geo',
            'prompt' => 'geo',
            'provider_type' => AiVisibilityRun::PROVIDER_DOUBAO_ARK_RESPONSES,
            'status' => AiVisibilityRun::STATUS_COMPLETED,
        ]);
        DB::table('ai_visibility_runs')->where('id', $previousRun->id)->update(['created_at' => now()->subDays(9)]);

        $this->insertDistribution($currentArticle->id, $syncedChannel->id, 'synced', now()->subDay());
        $this->insertDistribution($currentArticle->id, $failedChannel->id, 'failed', now()->subDay());
        $this->insertDistribution($previousArticle->id, $syncedChannel->id, 'synced', now()->subDays(10));
        $this->insertDistribution($deletedArticle->id, $syncedChannel->id, 'synced', now()->subDay());
        $deletedArticle->delete();

        $fake = [
            'headline' => '本期内容产出与上期持平。',
            'key_findings' => [[
                'title' => '文章产出持平',
                'detail' => '当前周期新增文章 2 篇，上一周期同样为 2 篇。',
                'metric' => 'articles_created：2 vs 2',
            ]],
            'recommendations' => [[
                'action' => '补充线索来源分析',
                'reason' => '当前周期线索数量少于上一周期。',
                'priority' => 'medium',
            ]],
            'data_gaps' => ['未提供渠道转化数据。'],
        ];
        $capturedPrompts = [];
        AnalyticsInsightAgent::fake(function (string $prompt) use (&$capturedPrompts, $fake): array {
            $capturedPrompts[] = $prompt;

            return $fake;
        })->preventStrayPrompts();

        $countsBefore = $this->readOnlyTableCounts();

        $ordinaryRun = $this->runAgent($ordinary, 'analytics-insight', ['days' => 7, 'ai_model_id' => $ordinaryModel->id]);
        $superRun = $this->runAgent($superAdmin, 'analytics-insight', ['days' => 7, 'ai_model_id' => $superModel->id]);

        $this->assertSame($countsBefore, $this->readOnlyTableCounts());

        $this->assertRunShape($ordinaryRun, $ordinaryModel, 'analytics-insight', 0, 0, false);
        $this->assertRunShape($superRun, $superModel, 'analytics-insight', 0, 0, false);
        $this->assertSame($fake, $ordinaryRun['result']);
        $this->assertSame($fake, $superRun['result']);
        $this->assertSucceededUsageEvents('analytics-insight', 5, 2);

        $this->assertCount(2, $capturedPrompts);
        $ordinaryPrompt = $this->decodePrompt($capturedPrompts[0]);
        $superPrompt = $this->decodePrompt($capturedPrompts[1]);

        $this->assertSame(
            ['days', 'current_period', 'previous_period', 'current', 'previous', 'snapshot'],
            array_keys($ordinaryPrompt),
        );
        $this->assertSame(7, $ordinaryPrompt['days']);
        $this->assertSame(
            ['articles_created' => 2, 'articles_published' => 1, 'new_leads' => 1, 'visibility_runs' => 1],
            $ordinaryPrompt['current'],
        );
        $this->assertSame(
            ['articles_created' => 2, 'articles_published' => 1, 'new_leads' => 2, 'visibility_runs' => 1],
            $ordinaryPrompt['previous'],
        );
        $this->assertSame(['total_tasks' => 2, 'active_tasks' => 1], $ordinaryPrompt['snapshot']);
        $this->assertSame(['from', 'to'], array_keys($ordinaryPrompt['current_period']));
        $this->assertSame(['from', 'to'], array_keys($ordinaryPrompt['previous_period']));
        $this->assertSame(now()->toDateString(), $ordinaryPrompt['current_period']['to']);
        $this->assertSame(now()->subDays(6)->toDateString(), $ordinaryPrompt['current_period']['from']);
        $this->assertSame(now()->subDays(7)->toDateString(), $ordinaryPrompt['previous_period']['to']);
        $this->assertSame(now()->subDays(13)->toDateString(), $ordinaryPrompt['previous_period']['from']);
        $this->assertArrayNotHasKey('successful_distributions', $ordinaryPrompt['current']);
        $this->assertArrayNotHasKey('successful_distributions', $ordinaryPrompt['previous']);

        $this->assertSame(1, $superPrompt['current']['successful_distributions']);
        $this->assertSame(1, $superPrompt['previous']['successful_distributions']);
        $this->assertSame(
            ['articles_created' => 2, 'articles_published' => 1, 'new_leads' => 1, 'visibility_runs' => 1, 'successful_distributions' => 1],
            $superPrompt['current'],
        );
        $this->assertSame(['total_tasks' => 2, 'active_tasks' => 1], $superPrompt['snapshot']);
    }

    public function test_task_triage_includes_task_configuration_counts_and_recent_runs(): void
    {
        $admin = $this->createAdmin('task_triage');
        $model = $this->createModel($admin);
        $lastRunAt = now()->subMinutes(50);
        $task = Task::query()->create([
            'name' => 'GEO 采集任务',
            'content_type' => 'article',
            'status' => 'paused',
            'schedule_enabled' => 1,
            'publish_interval' => 3600,
            'article_limit' => 20,
            'topic_limit' => 15,
            'created_count' => 4,
            'published_count' => 2,
            'loop_count' => 1,
            'last_run_at' => $lastRunAt,
            'last_error_at' => now()->subMinutes(5),
            'last_error_message' => str_repeat('错', 600),
            'publish_scope' => 'local_and_distribution',
            'distribution_strategy' => 'broadcast',
            'ai_quality_enabled' => true,
            'target_site_key' => 'primary',
        ]);

        $this->createArticle(['task_id' => $task->id, 'status' => 'published', 'review_status' => 'auto_approved']);
        $this->createArticle(['task_id' => $task->id, 'status' => 'draft', 'review_status' => 'pending']);
        $this->createArticle(['task_id' => $task->id, 'status' => 'draft', 'review_status' => 'pending']);

        for ($index = 1; $index <= 11; $index++) {
            $latest = $index === 11;
            $taskRun = new TaskRun;
            $taskRun->forceFill([
                'task_id' => $task->id,
                'status' => $latest ? 'failed' : 'succeeded',
                'error_code' => $latest ? 'provider_timeout' : null,
                'error_message' => $latest
                    ? 'GEO provider timed out after 90 seconds '.str_repeat('x', 600)
                    : null,
                'content_type' => 'article',
                'duration_ms' => 1000 * $index,
                'started_at' => now()->subMinutes(60 - $index),
                'finished_at' => now()->subMinutes(60 - $index)->addMinute(),
            ])->save();
        }

        $fake = [
            'diagnosis' => '任务最近一次运行因模型超时失败。',
            'needs_human' => true,
            'likely_causes' => [[
                'cause' => '模型响应超时',
                'confidence' => 'high',
                'evidence' => '最近运行 error_code=provider_timeout',
            ]],
            'next_steps' => [[
                'action' => '检查模型可用性后重试',
                'detail' => '确认供应商状态与任务配置后再手动重试。',
                'priority' => 'high',
            ]],
            'risk_notes' => ['不要跳过质检流程。'],
        ];
        $capturedPrompts = [];
        TaskTriageAgent::fake(function (string $prompt) use (&$capturedPrompts, $fake): array {
            $capturedPrompts[] = $prompt;

            return $fake;
        })->preventStrayPrompts();

        $run = $this->runAgent($admin, 'task-triage', [
            'task_id' => $task->id,
            'ai_model_id' => $model->id,
        ]);

        $this->assertRunShape($run, $model, 'task-triage', 0, 0, false);
        $this->assertSame($fake, $run['result']);
        $this->assertSucceededUsageEvents('task-triage', 6);

        $this->assertCount(1, $capturedPrompts);
        $payload = $this->decodePrompt($capturedPrompts[0]);
        $this->assertSame(['task', 'article_counts', 'recent_runs'], array_keys($payload));
        $this->assertSame([
            'id', 'name', 'content_type', 'status', 'schedule_enabled', 'publish_interval',
            'article_limit', 'topic_limit', 'created_count', 'published_count', 'loop_count',
            'last_run_at', 'next_run_at', 'last_success_at', 'last_error_at', 'last_error_message',
            'publish_scope', 'distribution_strategy', 'ai_quality_enabled', 'target_site_key', 'created_at',
        ], array_keys($payload['task']));
        $this->assertSame($task->id, $payload['task']['id']);
        $this->assertSame('GEO 采集任务', $payload['task']['name']);
        $this->assertSame('paused', $payload['task']['status']);
        $this->assertTrue($payload['task']['schedule_enabled']);
        $this->assertTrue($payload['task']['ai_quality_enabled']);
        $this->assertSame('article', $payload['task']['content_type']);
        $this->assertSame($lastRunAt->toIso8601String(), $payload['task']['last_run_at']);
        $this->assertSame(500, mb_strlen($payload['task']['last_error_message'], 'UTF-8'));
        $this->assertSame('local_and_distribution', $payload['task']['publish_scope']);
        $this->assertSame('broadcast', $payload['task']['distribution_strategy']);
        $this->assertSame('primary', $payload['task']['target_site_key']);
        $this->assertIsString($payload['task']['created_at']);

        $this->assertSame([
            'by_status' => [
                ['status' => 'draft', 'count' => 2],
                ['status' => 'published', 'count' => 1],
            ],
            'by_review_status' => [
                ['status' => 'auto_approved', 'count' => 1],
                ['status' => 'pending', 'count' => 2],
            ],
        ], $payload['article_counts']);

        $this->assertCount(10, $payload['recent_runs']);
        $this->assertSame([
            'status', 'error_code', 'error_message', 'started_at', 'finished_at', 'duration_ms', 'content_type',
        ], array_keys($payload['recent_runs'][0]));
        $this->assertSame('failed', $payload['recent_runs'][0]['status']);
        $this->assertSame('provider_timeout', $payload['recent_runs'][0]['error_code']);
        $this->assertSame('article', $payload['recent_runs'][0]['content_type']);
        $this->assertSame(11000, $payload['recent_runs'][0]['duration_ms']);
        $this->assertStringStartsWith('GEO provider timed out after 90 seconds', (string) $payload['recent_runs'][0]['error_message']);
        $this->assertSame(500, mb_strlen((string) $payload['recent_runs'][0]['error_message'], 'UTF-8'));
        $this->assertIsString($payload['recent_runs'][0]['started_at']);
        $this->assertIsString($payload['recent_runs'][0]['finished_at']);
        $this->assertStringContainsString('GEO provider timed out after 90 seconds', $capturedPrompts[0]);
        $this->assertStringContainsString('"recent_runs"', $capturedPrompts[0]);
    }

    public function test_structurally_invalid_or_oversized_results_are_discarded_as_invalid_output(): void
    {
        $admin = $this->createAdmin('invalid_output');
        $model = $this->createModel($admin);

        $validResult = [
            'angle' => '角度',
            'audience' => '读者',
            'summary' => '摘要',
            'outline' => [],
            'questions' => [],
            'title_candidates' => [],
            'evidence_gaps' => [],
        ];
        $missingKey = $validResult;
        unset($missingKey['evidence_gaps']);
        $tooLarge = $validResult;
        $tooLarge['summary'] = str_repeat('A', 150001);
        $nestedInvalid = $validResult;
        $nestedInvalid['outline'] = [['heading' => '标题', 'points' => '不是数组', 'evidence_keys' => []]];

        ContentPlanningAgent::fake([$missingKey, 'not-a-structured-result', $tooLarge, $nestedInvalid])->preventStrayPrompts();

        foreach ([1, 2, 3, 4] as $attempt) {
            try {
                $this->runAgent($admin, 'content-planner', [
                    'topic' => 'GEO 主题',
                    'ai_model_id' => $model->id,
                ]);
                $this->fail('Expected invalid_output on attempt '.$attempt);
            } catch (AiAgentRunException $exception) {
                $this->assertSame('invalid_output', $exception->errorCode);
                $this->assertSame(__('ai-agents.errors.invalid_output'), $exception->getMessage());
            }
        }

        $events = AiModelUsageEvent::query()->orderBy('id')->get();
        $this->assertCount(4, $events);
        foreach ($events as $event) {
            $this->assertSame(AiModelUsageEvent::STATUS_DISCARDED, $event->status);
            $this->assertSame('ai_agent_invalid_output', $event->error_code);
            $this->assertSame('ai_agent.content-planner', $event->operation);
        }
        $this->assertSame(0, (int) $model->fresh()->total_used);
        $this->assertSame(4, (int) $model->fresh()->used_today);
    }

    public function test_model_failures_are_wrapped_and_recorded_as_failed(): void
    {
        $admin = $this->createAdmin('model_failure');
        $model = $this->createModel($admin);
        ContentPlanningAgent::fake(
            static fn (): never => throw new RuntimeException('secret provider failure for GEO prompt'),
        )->preventStrayPrompts();

        try {
            $this->runAgent($admin, 'content-planner', [
                'topic' => 'GEO 主题',
                'ai_model_id' => $model->id,
            ]);
            $this->fail('Expected model_failed to be thrown.');
        } catch (AiAgentRunException $exception) {
            $this->assertSame('model_failed', $exception->errorCode);
            $this->assertSame(__('ai-agents.errors.model_failed'), $exception->getMessage());
            $this->assertInstanceOf(RuntimeException::class, $exception->getPrevious());
            $this->assertStringNotContainsString('secret provider failure', $exception->getMessage());
        }

        $event = AiModelUsageEvent::query()->sole();
        $this->assertSame(AiModelUsageEvent::STATUS_FAILED, $event->status);
        $this->assertSame('ai_provider_request_failed', $event->error_code);
        $this->assertSame('ai_agent.content-planner', $event->operation);
        $this->assertSame(0, (int) $model->fresh()->total_used);
        $this->assertSame(1, (int) $model->fresh()->used_today);
    }

    public function test_failed_external_attempt_consumes_daily_limit_and_blocks_the_next_call(): void
    {
        $admin = $this->createAdmin('daily_limit');
        $model = $this->createModel($admin, ['daily_limit' => 1]);
        ContentPlanningAgent::fake(
            static fn (): never => throw new RuntimeException('provider failed'),
        )->preventStrayPrompts();

        try {
            $this->runAgent($admin, 'content-planner', [
                'topic' => 'GEO 主题',
                'ai_model_id' => $model->id,
            ]);
            $this->fail('Expected model_failed to be thrown.');
        } catch (AiAgentRunException $exception) {
            $this->assertSame('model_failed', $exception->errorCode);
        }

        $this->assertSame(1, (int) $model->fresh()->used_today);
        $this->assertSame(0, (int) $model->fresh()->total_used);

        ContentPlanningAgent::fake([[
            'angle' => '角度',
            'audience' => '读者',
            'summary' => '摘要',
            'outline' => [],
            'questions' => [],
            'title_candidates' => [],
            'evidence_gaps' => [],
        ]])->preventStrayPrompts();

        try {
            $this->runAgent($admin, 'content-planner', [
                'topic' => 'GEO 主题',
                'ai_model_id' => $model->id,
            ]);
            $this->fail('Expected quota exhaustion to be thrown.');
        } catch (AiModelRuntimeEligibilityException $exception) {
            $this->assertSame('quota_exhausted', $exception->reason);
        }

        $this->assertSame(1, (int) $model->fresh()->used_today);
        $this->assertSame(1, AiModelUsageEvent::query()->count());
    }

    public function test_runner_rejects_agents_outside_the_admin_role(): void
    {
        $admin = $this->createAdmin('permission');
        DistributionAdvisorAgent::fake()->preventStrayPrompts();

        try {
            $this->runAgent($admin, 'distribution-advisor', []);
            $this->fail('Expected authorization failure.');
        } catch (AuthorizationException) {
            // Expected.
        }

        DistributionAdvisorAgent::assertNeverPrompted();
        $this->assertSame(0, AiModelUsageEvent::query()->count());
    }

    public function test_invalid_nested_types_and_enum_values_are_rejected_as_invalid_output(): void
    {
        $admin = $this->createAdmin('nested_validation');
        $model = $this->createModel($admin);

        AnalyticsInsightAgent::fake([[
            'headline' => '本期稳定',
            'key_findings' => [['title' => '文章', 'detail' => '稳定', 'metric' => 'articles_created']],
            'recommendations' => [['action' => '保持', 'reason' => '稳定', 'priority' => 'urgent']],
            'data_gaps' => [],
        ]])->preventStrayPrompts();
        try {
            $this->runAgent($admin, 'analytics-insight', ['days' => 7, 'ai_model_id' => $model->id]);
            $this->fail('Expected invalid_output for an invalid enum.');
        } catch (AiAgentRunException $exception) {
            $this->assertSame('invalid_output', $exception->errorCode);
        }

        ContentPlanningAgent::fake([[
            'angle' => '角度',
            'audience' => '读者',
            'summary' => '摘要',
            'outline' => [['heading' => '标题', 'points' => '不是数组', 'evidence_keys' => []]],
            'questions' => [],
            'title_candidates' => [],
            'evidence_gaps' => [],
        ]])->preventStrayPrompts();
        try {
            $this->runAgent($admin, 'content-planner', ['topic' => 'GEO 主题', 'ai_model_id' => $model->id]);
            $this->fail('Expected invalid_output for a nested type violation.');
        } catch (AiAgentRunException $exception) {
            $this->assertSame('invalid_output', $exception->errorCode);
        }

        $this->assertSame(2, (int) $model->fresh()->used_today);
        $this->assertSame(0, (int) $model->fresh()->total_used);
    }

    public function test_access_revoked_during_the_model_call_is_recorded_as_revoked_and_rethrown(): void
    {
        $admin = $this->createAdmin('revoked_mid_call');
        $model = $this->createModel($admin);
        ContentPlanningAgent::fake(function () use ($admin): array {
            DB::table('admins')->where('id', $admin->id)->increment('ai_config_access_version');

            return [
                'angle' => '角度',
                'audience' => '读者',
                'summary' => '摘要',
                'outline' => [],
                'questions' => [],
                'title_candidates' => [],
                'evidence_gaps' => [],
            ];
        })->preventStrayPrompts();

        try {
            $this->runAgent($admin, 'content-planner', [
                'topic' => 'GEO 主题',
                'ai_model_id' => $model->id,
            ]);
            $this->fail('Expected access revocation to be thrown.');
        } catch (AiModelAccessException $exception) {
            $this->assertSame(AiModelAccessException::AI_CONFIG_ACCESS_REVOKED, $exception->getErrorCode());
        }

        $event = AiModelUsageEvent::query()->sole();
        $this->assertSame(AiModelUsageEvent::STATUS_REVOKED, $event->status);
        $this->assertSame(AiModelAccessException::AI_CONFIG_ACCESS_REVOKED, $event->error_code);
        $this->assertSame('ai_agent.content-planner', $event->operation);
        $this->assertSame(0, (int) $model->fresh()->total_used);
        $this->assertSame(1, (int) $model->fresh()->used_today);
    }

    public function test_missing_article_or_task_is_reported_before_model_usage(): void
    {
        $admin = $this->createAdmin('missing_subject');
        $model = $this->createModel($admin);
        FactCheckAgent::fake()->preventStrayPrompts();
        TaskTriageAgent::fake()->preventStrayPrompts();

        try {
            $this->runAgent($admin, 'fact-checker', [
                'article_id' => 999999,
                'ai_model_id' => $model->id,
            ]);
            $this->fail('Expected article_unavailable to be thrown.');
        } catch (AiAgentRunException $exception) {
            $this->assertSame('article_unavailable', $exception->errorCode);
            $this->assertSame(__('ai-agents.errors.article_unavailable'), $exception->getMessage());
        }

        try {
            $this->runAgent($admin, 'task-triage', [
                'task_id' => 999999,
                'ai_model_id' => $model->id,
            ]);
            $this->fail('Expected task_unavailable to be thrown.');
        } catch (AiAgentRunException $exception) {
            $this->assertSame('task_unavailable', $exception->errorCode);
            $this->assertSame(__('ai-agents.errors.task_unavailable'), $exception->getMessage());
        }

        FactCheckAgent::assertNeverPrompted();
        TaskTriageAgent::assertNeverPrompted();
        $this->assertSame(0, AiModelUsageEvent::query()->count());
        $this->assertSame(0, (int) $model->fresh()->used_today);
        $this->assertSame(0, (int) $model->fresh()->total_used);
    }

    private function runAgent(Admin $admin, string $agentKey, array $input): array
    {
        $definition = app(AiAgentCatalog::class)->find($agentKey);
        $this->assertNotNull($definition, 'Unknown AI agent definition: '.$agentKey);

        return app(AiAgentRunner::class)->run($admin, $definition, $input, ProjectScope::unrestrictedAll(collect()));
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePrompt(string $prompt): array
    {
        $decoded = json_decode($prompt, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function assertRunShape(
        array $run,
        AiModel $model,
        string $agentKey,
        int $evidenceCount,
        int $channelCount,
        bool $truncated,
    ): void {
        $this->assertSame(['agent', 'model', 'result', 'meta'], array_keys($run));
        $this->assertSame($agentKey, $run['agent']);
        $this->assertSame(['id' => (int) $model->id, 'name' => (string) $model->name], $run['model']);
        $this->assertIsArray($run['result']);
        $this->assertSame(
            ['request_id', 'duration_ms', 'evidence_count', 'channel_count', 'truncated'],
            array_keys($run['meta']),
        );
        $this->assertIsString($run['meta']['request_id']);
        $this->assertNotSame('', $run['meta']['request_id']);
        $this->assertIsInt($run['meta']['duration_ms']);
        $this->assertGreaterThanOrEqual(0, $run['meta']['duration_ms']);
        $this->assertSame($evidenceCount, $run['meta']['evidence_count']);
        $this->assertSame($channelCount, $run['meta']['channel_count']);
        $this->assertSame($truncated, $run['meta']['truncated']);
    }

    private function assertSucceededUsageEvents(string $agentKey, int $sourceId, int $expectedCount = 1): void
    {
        $events = AiModelUsageEvent::query()
            ->where('operation', 'ai_agent.'.$agentKey)
            ->orderBy('id')
            ->get();
        $this->assertCount($expectedCount, $events);
        foreach ($events as $event) {
            $this->assertSame(AiModelUsageEvent::STATUS_SUCCEEDED, $event->status);
            $this->assertNull($event->error_code);
            $this->assertSame('ai_agent', $event->business_source);
            $this->assertSame('ai_agent', $event->source_type);
            $this->assertSame((string) $sourceId, $event->source_id);
        }
    }

    private function createAdmin(string $suffix, string $role = 'admin'): Admin
    {
        return Admin::query()->create([
            'username' => 'ai_agent_'.$suffix,
            'password' => 'secret-123',
            'email' => $suffix.'@example.com',
            'display_name' => 'AI Agent Test Admin',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createModel(Admin $owner, array $overrides = []): AiModel
    {
        $model = AiModel::query()->create(array_merge([
            'name' => '测试对话模型',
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
            'name' => 'GEO 产品知识库',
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createArticle(array $overrides = []): Article
    {
        $category = Category::query()->firstOrCreate(
            ['slug' => 'ai-agent-test-category'],
            ['name' => 'AI 智能体测试分类'],
        );
        $author = Author::query()->firstOrCreate(['name' => 'AI 智能体测试作者']);

        return Article::query()->create(array_merge([
            'title' => 'GEO 测试文章',
            'slug' => 'ai-agent-article-'.Str::random(12),
            'excerpt' => 'GEO 测试摘要',
            'content' => 'GEO 测试正文内容。',
            'keywords' => 'GEO,AI 搜索',
            'meta_description' => 'GEO 测试元描述',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'status' => 'draft',
            'review_status' => 'pending',
        ], $overrides));
    }

    private function createChannel(string $name, string $domain, string $status): DistributionChannel
    {
        return DistributionChannel::query()->create([
            'name' => $name,
            'domain' => $domain,
            'endpoint_url' => 'https://'.$domain,
            'channel_type' => DistributionChannel::TYPE_HOSTED_SITE,
            'status' => $status,
            'description' => $name.' 的渠道描述',
            'last_health_status' => 'ok',
        ]);
    }

    private function insertDistribution(int $articleId, int $channelId, string $status, DateTimeInterface $createdAt): void
    {
        DB::table('article_distributions')->insert([
            'article_id' => $articleId,
            'distribution_channel_id' => $channelId,
            'action' => 'publish',
            'status' => $status,
            'idempotency_key' => 'ai-agent-'.Str::uuid(),
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function readOnlyTableCounts(): array
    {
        return [
            'articles' => DB::table('articles')->count(),
            'article_distributions' => DB::table('article_distributions')->count(),
            'distribution_channels' => DB::table('distribution_channels')->count(),
            'tasks' => DB::table('tasks')->count(),
            'task_runs' => DB::table('task_runs')->count(),
            'lead_submissions' => DB::table('lead_submissions')->count(),
            'ai_visibility_runs' => DB::table('ai_visibility_runs')->count(),
        ];
    }
}
