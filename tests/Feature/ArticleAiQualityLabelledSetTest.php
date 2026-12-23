<?php

namespace Tests\Feature;

use App\Contracts\ArticleAiQualityReviewer;
use App\Models\AiModel;
use App\Models\Article;
use App\Models\ArticleAiQualityRollout;
use App\Models\Author;
use App\Models\Category;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFactLibrary;
use App\Models\Prompt;
use App\Models\Task;
use App\Services\GeoFlow\ArticleAiQualityInspectionService;
use App\Services\GeoFlow\ArticleAiQualityRolloutPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 小型标注集：同一篇文章在三种质检方式下走完整流程后的判定。
 *
 * 模型回答是预设的，只验证“模型这样回答时系统如何判定”，不能证明模型本身的判断能力。
 */
class ArticleAiQualityLabelledSetTest extends TestCase
{
    use RefreshDatabase;

    private const MODES = ['knowledge_broad', 'chunk', 'atomic_first'];

    /** @return array<string, array{string, array<string, mixed>, array<string, string>}> */
    public static function cases(): array
    {
        $same = static fn (string $decision): array => array_fill_keys(self::MODES, $decision);

        return [
            '正确文章' => ['GEOFlow 客户数量为 800 家。', [], $same('passed')],
            '写错事实，模型给出原句和依据' => ['GEOFlow 客户数量为 900 家。', ['issues' => [
                ['code' => 'knowledge_contradiction', 'severity' => 'critical', 'quote' => 'GEOFlow 客户数量为 900 家', 'knowledge_refs' => ['K1']],
            ]], $same('blocked')],
            '写错事实，模型没有发现' => ['GEOFlow 客户数量为 900 家。', [], ['knowledge_broad' => 'passed', 'chunk' => 'passed', 'atomic_first' => 'blocked']],
            '多条主张在知识库中找不到依据' => ['GEOFlow 客户数量为 800 家。产品覆盖多个行业。团队经验丰富。', [
                'knowledge_coverage' => 'insufficient',
                'issues' => [['code' => 'unsupported_claim', 'severity' => 'critical', 'quote' => '产品覆盖多个行业']],
                'uncertainties' => ['产品覆盖多个行业', '团队经验丰富', '服务响应及时', '方案持续更新', '交付流程规范', '客户反馈良好'],
            ], $same('needs_review')],
            '模型引用了正文中不存在的句子' => ['GEOFlow 客户数量为 800 家。', ['issues' => [
                ['code' => 'knowledge_contradiction', 'severity' => 'critical', 'quote' => 'GEOFlow 成立于 1990 年', 'knowledge_refs' => ['K1']],
            ]], $same('needs_review')],
            '模型判定严重问题但没有给出依据' => ['GEOFlow 客户数量为 800 家。', ['issues' => [
                ['code' => 'knowledge_contradiction', 'severity' => 'critical', 'quote' => 'GEOFlow 客户数量为 800 家'],
            ]], $same('needs_review')],
        ];
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  array<string, string>  $expected
     */
    #[DataProvider('cases')]
    public function test_each_mode_judges_the_labelled_article_as_expected(string $content, array $answer, array $expected): void
    {
        foreach (self::MODES as $mode) {
            $this->assertDecision($expected[$mode], $mode, $content, $answer);
        }
    }

    public function test_conflicting_knowledge_bases_send_the_article_to_review_only_where_the_conflict_is_detected(): void
    {
        foreach (['knowledge_broad' => 'passed', 'chunk' => 'passed', 'atomic_first' => 'needs_review'] as $mode => $expected) {
            $this->assertDecision($expected, $mode, 'GEOFlow 客户数量为 800 家。', [], ['800', '1200']);
        }
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  list<string>  $knowledgeValues
     */
    private function assertDecision(string $expected, string $mode, string $content, array $answer, array $knowledgeValues = ['800']): void
    {
        Queue::fake();
        $this->answerWith($answer);
        ArticleAiQualityRollout::query()->updateOrCreate(['id' => 1], [
            'execution_percent' => 0, 'scoring_percent' => 0, 'shadow_percent' => 0, 'principle_percent' => 0,
            'atomic_shadow_percent' => 0, 'atomic_fact_percent' => 100, 'atomic_fact_frozen' => false,
            'sampled_auto_release_enabled' => true, 'frozen' => false,
        ]);
        app(ArticleAiQualityRolloutPolicy::class)->forget();
        $article = $this->article($mode, $content, $knowledgeValues);
        $service = app(ArticleAiQualityInspectionService::class);

        $check = $service->process($service->createOrReuse($article, dispatch: false));

        $this->assertSame('completed', $check->status, $mode.' '.$check->error_code);
        $this->assertSame($mode, $check->effective_retrieval_mode);
        $this->assertSame($expected, $check->decision, $mode.' '.$check->score.' '.json_encode($check->gate_reasons));
    }

    /** @param array<string, mixed> $answer */
    private function answerWith(array $answer): void
    {
        $result = [
            'summary' => '预设回答。', 'promotion_context' => 'informational',
            'knowledge_coverage' => $answer['knowledge_coverage'] ?? 'sufficient',
            'issues' => array_map(static fn (array $issue): array => $issue + [
                'field' => 'content', 'paragraph_index' => 1, 'heading' => '', 'fact_candidate_id' => '', 'article_claim' => $issue['quote'],
                'evidence_value' => '', 'knowledge_refs' => [], 'legal_refs' => [], 'reason' => '预设原因', 'suggestion' => '预设建议',
            ], $answer['issues'] ?? []),
            'uncertainties' => array_map(static fn (string $claim): array => [
                'claim' => $claim, 'reason' => '知识库没有相关内容', 'materiality' => 'high', 'needed_evidence' => '相关资料',
            ], $answer['uncertainties'] ?? []),
        ];
        $this->app->bind(ArticleAiQualityReviewer::class, static fn () => new class($result) implements ArticleAiQualityReviewer
        {
            /** @param array<string, mixed> $result */
            public function __construct(private readonly array $result) {}

            public function review(AiModel $model, string $instructions): array
            {
                return ['result' => $this->result, 'usage' => [], 'model' => ['id' => (int) $model->id, 'model_id' => (string) $model->model_id], 'mode' => 'structured'];
            }
        });
        $this->app->forgetInstance(ArticleAiQualityInspectionService::class);
    }

    /** @param list<string> $knowledgeValues */
    private function article(string $mode, string $content, array $knowledgeValues): Article
    {
        $suffix = uniqid();
        $model = AiModel::query()->create(['name' => '标注集模型', 'version' => '1', 'api_key' => 'test', 'model_id' => 'labelled-'.$suffix, 'api_url' => 'https://example.test', 'status' => 'active']);
        $task = Task::query()->create([
            'name' => '标注集任务', 'status' => 'active', 'schedule_enabled' => 1, 'ai_model_id' => $model->id, 'need_review' => 1,
            'ai_quality_enabled' => true, 'ai_quality_retrieval_mode' => $mode,
            'ai_quality_prompt_id' => Prompt::query()->where('system_key', 'article_quality.cn_ads_knowledge.v1')->firstOrFail()->id,
            'ai_quality_pass_score' => 85, 'ai_quality_manual_override_min_score' => 70,
        ]);
        foreach ($knowledgeValues as $index => $value) {
            $task->knowledgeBases()->attach($this->knowledgeBase($value)->id, ['sort_order' => $index]);
        }

        return Article::query()->create([
            'title' => '标注文章', 'slug' => 'labelled-'.$suffix, 'content' => $content, 'task_id' => $task->id, 'status' => 'draft', 'review_status' => 'pending',
            'category_id' => Category::query()->create(['name' => '标注集', 'slug' => 'labelled-'.$suffix])->id,
            'author_id' => Author::query()->create(['name' => '标注集作者'])->id,
        ])->fresh();
    }

    private function knowledgeBase(string $value): KnowledgeBase
    {
        $answer = 'GEOFlow 客户数量为 '.$value.' 家。';
        $base = KnowledgeBase::query()->create(['name' => '标注集知识库 '.$value, 'content' => $answer, 'review_status' => 'reviewed'])->fresh();
        $source = (string) $base->ai_quality_content_hash;
        $base->forceFill([
            'chunk_sync_status' => 'ready', 'chunk_source_hash' => $source, 'chunk_serving_generation' => 'serving-v1', 'chunk_serving_source_hash' => $source,
        ])->save();
        $chunk = KnowledgeChunk::query()->create([
            'knowledge_base_id' => $base->id, 'generation_key' => 'serving-v1', 'chunk_index' => 0, 'content' => $answer, 'content_hash' => hash('sha256', $answer), 'source_hash' => $source,
            'chunk_title' => '客户数据', 'section_path' => '企业资料', 'metadata_json' => json_encode(['review_status' => 'reviewed'], JSON_UNESCAPED_UNICODE),
        ]);
        $library = KnowledgeFactLibrary::query()->create(['knowledge_base_id' => $base->id]);
        $revision = $library->revisions()->create([
            'version' => 1, 'library_hash' => hash('sha256', 'library'.$answer), 'source_hash' => $source, 'published_at' => now(),
            'manifest_json' => ['schema_version' => 1, 'source_hash' => $source, 'facts' => [[
                'stable_key' => 'company.customers', 'label' => '客户数量', 'subject' => 'GEOFlow', 'predicate' => '客户数量为',
                'value_type' => 'number', 'importance' => 'critical', 'aliases' => [],
                'values' => [['canonical_value' => ['value' => $value, 'unit' => '家'], 'canonical_answer' => $answer, 'evidence' => [['knowledge_chunk_id' => $chunk->id, 'excerpt' => $answer]]]],
            ]]],
        ]);
        $library->forceFill(['active_revision_id' => $revision->id, 'active_hash' => $revision->library_hash, 'source_hash' => $source, 'serving_status' => 'ready', 'active_fact_count' => 1])->save();

        return $base->fresh();
    }
}
