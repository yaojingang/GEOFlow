<?php

namespace Tests\Browser;

use App\Contracts\ArticleAiOptimizationRefiner;
use App\Models\Admin;
use App\Models\AiModel;
use App\Models\Article;
use App\Models\ArticleAiOptimizationStep;
use App\Models\ArticleAiQualityCheck;
use App\Models\Author;
use App\Models\Category;
use App\Models\KnowledgeBase;
use App\Models\Prompt;
use App\Models\Task;
use App\Models\Title;
use App\Models\TitleLibrary;
use App\Services\GeoFlow\AiExecutionContextFactory;
use App\Services\GeoFlow\ArticleAiOptimizationCoordinator;
use App\Services\GeoFlow\ArticleAiQualityInspectionService;
use App\Services\GeoFlow\ArticleAiQualityPolicyResolver;
use App\Services\GeoFlow\ArticleAiQualityPrincipleCompiler;
use App\Services\GeoFlow\ArticleAiQualityVersionPolicy;
use App\Support\GeoFlow\ApiKeyCrypto;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

final class AccountOptimizationFixture
{
    public static function make(Admin $executionAdmin, ?int $projectId = null): array
    {
        $suffix = $projectId ? '-'.$executionAdmin->id : '';
        $contentPrompt = Prompt::query()->create([
            'name' => '正文提示词',
            'type' => 'content',
            'content' => '撰写正文',
        ]);
        $qualityPrompt = Prompt::query()
            ->where('system_key', 'article_quality.cn_ads_knowledge.v1')
            ->firstOrFail();
        $model = AiModel::query()->create([
            'name' => '内容模型',
            'version' => '1',
            'api_key' => $projectId ? app(ApiKeyCrypto::class)->encrypt('fixture') : 'test',
            'model_id' => 'content-model',
            'api_url' => 'https://example.test',
            'status' => 'active',
        ]);
        $model->forceFill([
            'owner_admin_id' => $executionAdmin->id,
            'access_scope' => AiModel::ACCESS_SCOPE_USER_CONTENT,
        ])->save();
        $knowledgeBase = KnowledgeBase::query()->create([
            'name' => '知识库',
            'content' => '本产品可以帮助改善使用体验。',
            'review_status' => 'approved',
        ]);
        $library = TitleLibrary::query()->create(['name' => 'Optimization titles']);
        Title::query()->create(['library_id' => $library->id, 'title' => 'Optimization title']);
        $task = Task::query()->create([
            'name' => '优化任务', 'project_id' => $projectId,
            'title_library_id' => $library->id, 'article_limit' => 1,
            'status' => 'active',
            'schedule_enabled' => 1,
            'prompt_id' => $contentPrompt->id,
            'ai_model_id' => $model->id,
            'knowledge_base_id' => $knowledgeBase->id,
            'ai_quality_enabled' => true,
            'ai_quality_retrieval_mode' => 'knowledge_broad',
            'ai_quality_prompt_id' => $qualityPrompt->id,
            'ai_quality_model_id' => $model->id,
            'ai_quality_pass_score' => 85,
        ]);
        $task->forceFill([
            'model_access_admin_id' => $executionAdmin->id,
            'model_access_admin_role' => app(AiExecutionContextFactory::class)->normalizedRole($executionAdmin),
            'model_access_policy_version' => 1,
        ])->save();
        $task->knowledgeBases()->sync([$knowledgeBase->id => ['sort_order' => 0]]);
        $category = Category::query()->create(['name' => '优化', 'slug' => 'optimization'.$suffix]);
        $author = Author::query()->create(['name' => '优化员']);
        $article = Article::query()->create([
            'title' => '产品说明', 'project_id' => $projectId,
            'slug' => 'optimization-article'.$suffix,
            'excerpt' => '产品摘要',
            'content' => '开场说明。保证100%有效，请结合实际情况使用。',
            'keywords' => '产品,说明',
            'meta_description' => '产品说明摘要',
            'status' => 'draft',
            'review_status' => 'pending',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'task_id' => $task->id,
            'ai_quality_required_at_creation' => true,
        ]);
        $snapshot = app(ArticleAiQualityPolicyResolver::class)->articleSnapshot($article);
        $check = app(ArticleAiQualityInspectionService::class)->createOrReuse($article, dispatch: false);
        $check->forceFill([
            'article_id' => $article->id,
            'task_id' => $task->id,
            'prompt_id' => $qualityPrompt->id,
            'ai_model_id' => $model->id,
            'request_key' => (string) Str::uuid(),
            'status' => 'completed',
            'active_dedupe_key' => null,
            'decision' => 'blocked',
            'score' => 62,
            'pass_score' => 85,
            'manual_override_min_score' => 70,
            'article_snapshot' => $snapshot,
            'article_content_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE)),
            'input_fingerprint' => hash('sha256', 'quality-input'),
            'algorithm_version' => 'test',
            'gate_applied' => true,
            'evaluation_mode' => 'primary',
            'inspection_scope' => 'full',
            'issues' => [[
                'code' => 'ad_absolute_claim',
                'severity' => 'high',
                'field' => 'content',
                'quote' => '保证100%有效',
                'location_status' => 'resolved',
                'start_offset' => 5,
                'end_offset' => 13,
                'root_cause_key' => 'ad_absolute_claim:content:5',
                'reason' => '绝对化承诺',
                'suggestion' => '收敛表达',
                'evidence_keys' => [],
            ]],
            'evidence_snapshot' => [],
            'finished_at' => now(),
        ])->save();
        $qualityPolicyResolver = app(ArticleAiQualityPolicyResolver::class);
        $qualityPolicy = $qualityPolicyResolver->forExecutionAdmin(
            $qualityPolicyResolver->resolveForManualInspection($article->fresh()),
            $executionAdmin,
        );
        $versionSelection = app(ArticleAiQualityVersionPolicy::class)->selection((int) $article->id);
        $fullRules = app(ArticleAiQualityInspectionService::class)->rules();
        $principleSnapshot = app(ArticleAiQualityPrincipleCompiler::class)->compile(
            $snapshot,
            $fullRules,
            array_values(app(ArticleAiQualityPolicyResolver::class)->fingerprintInput(
                $article->fresh(),
                $qualityPolicy,
                $fullRules,
            )['knowledge'] ?? []),
            is_array($qualityPolicy['publication_context'] ?? null) ? $qualityPolicy['publication_context'] : [],
        );
        $rules = (string) ($versionSelection['principles'] ?? 'v1') === 'v2'
            ? app(ArticleAiQualityPrincipleCompiler::class)->rules($principleSnapshot)
            : $fullRules;
        $inputFingerprint = app(ArticleAiQualityInspectionService::class)->currentFingerprint(
            $article->fresh(),
            $qualityPolicy,
            $fullRules,
            $versionSelection,
        );
        $check->forceFill([
            'input_fingerprint' => $inputFingerprint,
            'algorithm_version' => $versionSelection['algorithm_version'],
            'prompt_template_snapshot' => (string) $qualityPrompt->content,
            'advertising_rules_snapshot' => $rules,
            'knowledge_hash' => hash('sha256', 'knowledge'),
            'execution_meta' => array_replace(is_array($check->execution_meta) ? $check->execution_meta : [], [
                'policy_snapshot' => app(ArticleAiQualityPolicyResolver::class)->snapshot($qualityPolicy),
                'version_selection' => $versionSelection,
                'principle_snapshot' => $principleSnapshot,
            ]),
        ])->save();

        return [$article, $model, $check];
    }

    public static function candidate(int $id): void
    {
        $oldText = '保证100%有效';
        app()->instance(ArticleAiOptimizationRefiner::class, new class($oldText) implements ArticleAiOptimizationRefiner
        {
            public function __construct(private readonly string $oldText) {}

            public function refine(
                AiModel $model,
                string $instructions,
                int $timeoutSeconds,
                int $quotaReserve = 0,
            ): array {
                preg_match('/"base_article_hash":"([a-f0-9]{64})"/', $instructions, $matches);

                return [
                    'result' => [
                        'base_article_hash' => (string) ($matches[1] ?? ''),
                        'strategy' => 'excellent_80',
                        'operations' => [[
                            'field' => 'content',
                            'anchor_start' => 5,
                            'anchor_end' => 13,
                            'replace_start' => 5,
                            'replace_end' => 13,
                            'old_text_hash' => hash('sha256', $this->oldText),
                            'replacement' => '有助于改善体验',
                            'issue_codes' => ['ad_absolute_claim'],
                            'root_cause_keys' => ['ad_absolute_claim:content:5'],
                            'evidence_keys' => [],
                            'reason' => '收敛绝对化承诺',
                        ]],
                    ],
                    'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 40],
                    'model' => ['id' => (int) $model->id],
                    'mode' => 'structured',
                ];
            }
        });
        // Consume the actual dispatched job, including a cancelled predecessor if present.
        $queue = config('geoflow.ai_quality_optimization_queue', 'ai-content-optimization');
        Artisan::call('queue:work', [
            'connection' => 'redis', '--queue' => $queue, '--stop-when-empty' => true,
            '--max-jobs' => 2, '--tries' => 1, '--sleep' => 0,
        ]);
        $step = ArticleAiOptimizationStep::query()->where('run_id', $id)->firstOrFail();
        $candidate = ArticleAiQualityCheck::query()->findOrFail((int) $step->output_check_id);
        $candidate->forceFill([
            'status' => 'completed',
            'decision' => 'passed',
            'score' => 88,
            'issues' => [],
            'gate_reasons' => [],
            'active_dedupe_key' => null,
            'finished_at' => now(),
        ])->save();
        app(ArticleAiOptimizationCoordinator::class)->candidateCompleted((int) $candidate->id);
    }
}
