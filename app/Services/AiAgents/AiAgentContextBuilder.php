<?php

namespace App\Services\AiAgents;

use App\Data\Admin\ProjectScope;
use App\Models\Admin;
use App\Models\AiVisibilityRun;
use App\Models\Article;
use App\Models\DistributionChannel;
use App\Models\LeadSubmission;
use App\Models\Task;
use App\Models\TaskRun;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\GeoFlow\KnowledgeRetrievalService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 把智能体表单输入组装成只读的结构化提示词。
 *
 * 所有业务数据只读：不会创建、修改、发布或删除任何记录。提示词正文统一以 JSON 传递，
 * 证据检索复用知识库混合召回；检索证据用 K1..Kn 编号，与智能体输出中的引用编号对齐。
 */
final class AiAgentContextBuilder
{
    private const FACT_CHECK_CONTENT_LIMIT = 12000;

    private const DISTRIBUTION_CONTENT_LIMIT = 3000;

    private const ERROR_MESSAGE_LIMIT = 500;

    private const ANALYTICS_DAYS = [7, 14, 30, 90];

    private const CHANNEL_LIMIT = 100;

    public function __construct(
        private readonly KnowledgeRetrievalService $retrieval,
        private readonly ProjectScopedQueryService $scopedQuery,
    ) {}

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $input
     * @return array{
     *     prompt:string,
     *     evidence_keys:list<string>,
     *     evidence_map:array<string, string>,
     *     channels:array<int, string>,
     *     truncated:bool,
     *     evidence_count:int,
     *     channel_count:int
     * }
     */
    public function build(Admin $admin, array $definition, array $input, string $requestId, ProjectScope $scope): array
    {
        return match ((string) ($definition['key'] ?? '')) {
            'content-planner' => $this->buildContentPlanner($admin, $input, $requestId),
            'fact-checker' => $this->buildFactChecker($admin, $input, $requestId, $scope),
            'knowledge-qa' => $this->buildKnowledgeQa($admin, $input, $requestId),
            'distribution-advisor' => $this->buildDistributionAdvisor($input, $scope),
            'analytics-insight' => $this->buildAnalyticsInsight($admin, $input, $scope),
            'task-triage' => $this->buildTaskTriage($input, $scope),
            default => throw new AiAgentRunException('run_failed', __('ai-agents.errors.run_failed')),
        };
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{prompt:string, evidence_keys:list<string>, evidence_map:array<string, string>, channels:array<int, string>, truncated:bool, evidence_count:int, channel_count:int}
     */
    private function buildContentPlanner(Admin $admin, array $input, string $requestId): array
    {
        $topic = $this->stringInput($input, 'topic');
        $keyword = $this->stringInput($input, 'keyword');
        $knowledgeBaseId = (int) ($input['knowledge_base_id'] ?? 0);
        $context = '';
        $evidenceMap = [];

        if ($knowledgeBaseId > 0) {
            $query = implode("\n", array_filter(
                [$topic, $keyword],
                static fn (string $value): bool => $value !== '',
            ));
            $retrieved = $this->retrieve($admin, $knowledgeBaseId, $query, 6, 5000, $requestId);
            $context = $retrieved['context'];
            $evidenceMap = $retrieved['evidence_map'];
        }

        return $this->result(
            prompt: $this->encodePrompt([
                'topic' => $topic,
                'keyword' => $keyword,
                'knowledge_context' => $context,
            ]),
            evidenceMap: $evidenceMap,
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{prompt:string, evidence_keys:list<string>, evidence_map:array<string, string>, channels:array<int, string>, truncated:bool, evidence_count:int, channel_count:int}
     */
    private function buildFactChecker(Admin $admin, array $input, string $requestId, ProjectScope $scope): array
    {
        $article = $this->findArticle((int) ($input['article_id'] ?? 0), $scope);
        $content = (string) ($article->content ?? '');
        $truncated = mb_strlen($content, 'UTF-8') > self::FACT_CHECK_CONTENT_LIMIT;
        if ($truncated) {
            $content = mb_substr($content, 0, self::FACT_CHECK_CONTENT_LIMIT, 'UTF-8');
        }

        $title = (string) ($article->title ?? '');
        $knowledgeBaseId = (int) ($input['knowledge_base_id'] ?? 0);
        $context = '';
        $evidenceMap = [];

        if ($knowledgeBaseId > 0) {
            $query = implode("\n", array_filter(
                [trim($title), mb_substr($content, 0, 200, 'UTF-8')],
                static fn (string $value): bool => $value !== '',
            ));
            $retrieved = $this->retrieve($admin, $knowledgeBaseId, $query, 8, 6000, $requestId);
            $context = $retrieved['context'];
            $evidenceMap = $retrieved['evidence_map'];
        }

        return $this->result(
            prompt: $this->encodePrompt([
                'article' => [
                    'title' => $title,
                    'excerpt' => (string) ($article->excerpt ?? ''),
                    'content' => $content,
                    'content_truncated' => $truncated,
                ],
                'knowledge_context' => $context,
            ]),
            evidenceMap: $evidenceMap,
            truncated: $truncated,
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{prompt:string, evidence_keys:list<string>, evidence_map:array<string, string>, channels:array<int, string>, truncated:bool, evidence_count:int, channel_count:int}
     */
    private function buildKnowledgeQa(Admin $admin, array $input, string $requestId): array
    {
        $question = $this->stringInput($input, 'question');
        $knowledgeBaseId = (int) ($input['knowledge_base_id'] ?? 0);
        if ($knowledgeBaseId <= 0) {
            throw new AiAgentRunException('knowledge_unavailable', __('ai-agents.errors.knowledge_unavailable'));
        }

        $retrieved = $this->retrieve($admin, $knowledgeBaseId, $question, 6, 5000, $requestId);

        return $this->result(
            prompt: $this->encodePrompt([
                'question' => $question,
                'knowledge_context' => $retrieved['context'],
            ]),
            evidenceMap: $retrieved['evidence_map'],
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{prompt:string, evidence_keys:list<string>, evidence_map:array<string, string>, channels:array<int, string>, truncated:bool, evidence_count:int, channel_count:int}
     */
    private function buildDistributionAdvisor(array $input, ProjectScope $scope): array
    {
        $article = $this->findArticle((int) ($input['article_id'] ?? 0), $scope);
        $content = (string) ($article->content ?? '');
        $contentTruncated = mb_strlen($content, 'UTF-8') > self::DISTRIBUTION_CONTENT_LIMIT;
        if ($contentTruncated) {
            $content = mb_substr($content, 0, self::DISTRIBUTION_CONTENT_LIMIT, 'UTF-8');
        }

        $channelQuery = DistributionChannel::query()
            ->where('status', '!=', DistributionChannel::STATUS_DELETING);
        if ($scope->shouldFilterQueries()) {
            $channelQuery->whereIn('id', $scope->distributionChannelIds);
        }
        $channelTotal = (clone $channelQuery)->count();
        $channels = $channelQuery
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [DistributionChannel::STATUS_ACTIVE])
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::CHANNEL_LIMIT)
            ->get([
                'id',
                'name',
                'channel_type',
                'status',
                'domain',
                'description',
                'last_health_status',
            ]);
        $channelsTruncated = $channelTotal > self::CHANNEL_LIMIT;

        $channelMap = [];
        $channelPayload = [];
        foreach ($channels as $channel) {
            $channelId = (int) $channel->id;
            $name = (string) ($channel->name ?? '');
            $channelMap[$channelId] = $name;
            $channelPayload[] = [
                'channel_id' => $channelId,
                'name' => $name,
                'type' => (string) ($channel->channel_type ?? ''),
                'status' => (string) ($channel->status ?? ''),
                'domain' => (string) ($channel->domain ?? ''),
                'description' => mb_substr((string) ($channel->description ?? ''), 0, 500, 'UTF-8'),
                'last_health_status' => (string) ($channel->last_health_status ?? ''),
            ];
        }

        return $this->result(
            prompt: $this->encodePrompt([
                'article' => [
                    'title' => (string) ($article->title ?? ''),
                    'excerpt' => (string) ($article->excerpt ?? ''),
                    'keywords' => (string) ($article->keywords ?? ''),
                    'meta_description' => (string) ($article->meta_description ?? ''),
                    'content' => $content,
                ],
                'channels' => $channelPayload,
                'channels_truncated' => $channelsTruncated,
            ]),
            channels: $channelMap,
            truncated: $contentTruncated || $channelsTruncated,
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{prompt:string, evidence_keys:list<string>, evidence_map:array<string, string>, channels:array<int, string>, truncated:bool, evidence_count:int, channel_count:int}
     */
    private function buildAnalyticsInsight(Admin $admin, array $input, ProjectScope $scope): array
    {
        $days = $this->analyticsDays($input);

        $currentEnd = now()->endOfDay();
        $currentStart = now()->startOfDay()->subDays($days - 1);
        $previousStart = $currentStart->copy()->subDays($days);
        $previousEnd = $currentStart->copy()->subSecond();

        $current = $this->periodMetrics($admin, $currentStart, $currentEnd, $scope);
        $previous = $this->periodMetrics($admin, $previousStart, $previousEnd, $scope);

        $taskQuery = Task::query();
        $this->scopedQuery->applyTasksScope($taskQuery, $scope);
        $snapshot = [
            'total_tasks' => (clone $taskQuery)->count(),
            'active_tasks' => (clone $taskQuery)->where('status', 'active')->count(),
        ];

        return $this->result(
            prompt: $this->encodePrompt([
                'days' => $days,
                'current_period' => [
                    'from' => $currentStart->toDateString(),
                    'to' => $currentEnd->toDateString(),
                ],
                'previous_period' => [
                    'from' => $previousStart->toDateString(),
                    'to' => $previousEnd->toDateString(),
                ],
                'current' => $current,
                'previous' => $previous,
                'snapshot' => $snapshot,
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{prompt:string, evidence_keys:list<string>, evidence_map:array<string, string>, channels:array<int, string>, truncated:bool, evidence_count:int, channel_count:int}
     */
    private function buildTaskTriage(array $input, ProjectScope $scope): array
    {
        $task = $this->findTask((int) ($input['task_id'] ?? 0), $scope);

        $taskPayload = [
            'id' => (int) $task->id,
            'name' => (string) ($task->name ?? ''),
            'content_type' => (string) ($task->content_type ?? ''),
            'status' => (string) ($task->status ?? ''),
            'schedule_enabled' => (bool) $task->schedule_enabled,
            'publish_interval' => (int) ($task->publish_interval ?? 0),
            'article_limit' => (int) ($task->article_limit ?? 0),
            'topic_limit' => (int) ($task->topic_limit ?? 0),
            'created_count' => (int) ($task->created_count ?? 0),
            'published_count' => (int) ($task->published_count ?? 0),
            'loop_count' => (int) ($task->loop_count ?? 0),
            'last_run_at' => $task->last_run_at?->toIso8601String(),
            'next_run_at' => $task->next_run_at?->toIso8601String(),
            'last_success_at' => $task->last_success_at?->toIso8601String(),
            'last_error_at' => $task->last_error_at?->toIso8601String(),
            'last_error_message' => $this->truncate($task->last_error_message, self::ERROR_MESSAGE_LIMIT),
            'publish_scope' => (string) ($task->publish_scope ?? ''),
            'distribution_strategy' => (string) ($task->distribution_strategy ?? ''),
            'ai_quality_enabled' => (bool) $task->ai_quality_enabled,
            'target_site_key' => (string) ($task->target_site_key ?? ''),
            'created_at' => $task->created_at?->toIso8601String(),
        ];

        $recentRuns = TaskRun::query()
            ->where('task_id', (int) $task->id)
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get([
                'status',
                'error_code',
                'error_message',
                'started_at',
                'finished_at',
                'duration_ms',
                'content_type',
            ])
            ->map(fn (TaskRun $run): array => [
                'status' => (string) ($run->status ?? ''),
                'error_code' => $run->error_code === null ? null : (string) $run->error_code,
                'error_message' => $this->truncate($run->error_message, self::ERROR_MESSAGE_LIMIT),
                'started_at' => $run->started_at?->toIso8601String(),
                'finished_at' => $run->finished_at?->toIso8601String(),
                'duration_ms' => (int) ($run->duration_ms ?? 0),
                'content_type' => (string) ($run->content_type ?? ''),
            ])
            ->values()
            ->all();

        return $this->result(
            prompt: $this->encodePrompt([
                'task' => $taskPayload,
                'article_counts' => [
                    'by_status' => $this->articleCountsBy((int) $task->id, 'status', $scope),
                    'by_review_status' => $this->articleCountsBy((int) $task->id, 'review_status', $scope),
                ],
                'recent_runs' => $recentRuns,
            ]),
        );
    }

    /**
     * @return list<array{status:string, count:int}>
     */
    private function articleCountsBy(int $taskId, string $column, ProjectScope $scope): array
    {
        $query = Article::query()->where('task_id', $taskId);
        $this->scopedQuery->applyArticlesScope($query, $scope);

        return $query
            ->selectRaw($column.' as bucket, COUNT(*) as aggregate')
            ->groupBy($column)
            ->orderBy($column)
            ->get()
            ->map(static fn ($row): array => [
                'status' => (string) ($row->bucket ?? ''),
                'count' => (int) ($row->aggregate ?? 0),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function periodMetrics(Admin $admin, Carbon $from, Carbon $to, ProjectScope $scope): array
    {
        $articlesCreated = Article::query()->whereBetween('created_at', [$from, $to]);
        $this->scopedQuery->applyArticlesScope($articlesCreated, $scope);

        $articlesPublished = Article::query()
            ->where('status', 'published')
            ->whereBetween('published_at', [$from, $to]);
        $this->scopedQuery->applyArticlesScope($articlesPublished, $scope);

        $leads = LeadSubmission::query()->whereBetween('created_at', [$from, $to]);
        $this->scopedQuery->applyLeadsScope($leads, $scope);

        $visibilityRuns = AiVisibilityRun::query()
            ->whereIn('provider_type', AiVisibilityRun::SAMPLE_PROVIDERS)
            ->whereBetween('created_at', [$from, $to]);
        $this->scopedQuery->applyAiVisibilityScope($visibilityRuns, $scope, 'ai_visibility_runs');

        $metrics = [
            'articles_created' => $articlesCreated->count(),
            'articles_published' => $articlesPublished->count(),
            'new_leads' => $leads->count(),
            'visibility_runs' => $visibilityRuns->count(),
        ];

        if ($admin->isSuperAdmin()) {
            $distributions = DB::table('article_distributions as ad')
                ->join('articles as a', 'ad.article_id', '=', 'a.id')
                ->whereNull('a.deleted_at')
                ->where('ad.status', 'synced')
                ->whereBetween('ad.created_at', [$from, $to]);
            $this->scopedQuery->applyDistributionsScope($distributions, $scope, 'ad');
            $metrics['successful_distributions'] = $distributions->count();
        }

        return $metrics;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function analyticsDays(array $input): int
    {
        $days = (int) ($input['days'] ?? 7);

        return in_array($days, self::ANALYTICS_DAYS, true) ? $days : 7;
    }

    /**
     * @return array{context:string, evidence_keys:list<string>, evidence_map:array<string, string>}
     */
    private function retrieve(Admin $admin, int $knowledgeBaseId, string $query, int $limit, int $maxChars, string $requestId): array
    {
        if ($knowledgeBaseId <= 0) {
            throw new AiAgentRunException('knowledge_unavailable', __('ai-agents.errors.knowledge_unavailable'));
        }

        $bundle = $this->retrieval->retrieveContextBundleFromMany(
            [$knowledgeBaseId],
            $query,
            $limit,
            $maxChars,
            $admin,
            $requestId,
        );

        $context = (string) ($bundle['context'] ?? '');
        if (trim($context) === '') {
            throw new AiAgentRunException('knowledge_unavailable', __('ai-agents.errors.knowledge_unavailable'));
        }

        $evidenceMap = [];
        $index = 0;
        foreach (is_array($bundle['evidence'] ?? null) ? $bundle['evidence'] : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $content = trim((string) ($item['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            $index++;
            $evidenceMap['K'.$index] = $content;
        }

        return [
            'context' => $context,
            'evidence_keys' => array_keys($evidenceMap),
            'evidence_map' => $evidenceMap,
        ];
    }

    private function findArticle(int $articleId, ProjectScope $scope): Article
    {
        $query = Article::query();
        $this->scopedQuery->applyArticlesScope($query, $scope);
        $article = $articleId > 0 ? $query->find($articleId) : null;
        if (! $article instanceof Article) {
            throw new AiAgentRunException('article_unavailable', __('ai-agents.errors.article_unavailable'));
        }

        return $article;
    }

    private function findTask(int $taskId, ProjectScope $scope): Task
    {
        $query = Task::query();
        $this->scopedQuery->applyTasksScope($query, $scope);
        $task = $taskId > 0 ? $query->find($taskId) : null;
        if (! $task instanceof Task) {
            throw new AiAgentRunException('task_unavailable', __('ai-agents.errors.task_unavailable'));
        }

        return $task;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function stringInput(array $input, string $key): string
    {
        $value = $input[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function truncate(mixed $value, int $limit): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_substr((string) $value, 0, $limit, 'UTF-8');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function encodePrompt(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, string>  $evidenceMap
     * @param  array<int, string>  $channels
     * @return array{prompt:string, evidence_keys:list<string>, evidence_map:array<string, string>, channels:array<int, string>, truncated:bool, evidence_count:int, channel_count:int}
     */
    private function result(
        string $prompt,
        array $evidenceMap = [],
        array $channels = [],
        bool $truncated = false,
    ): array {
        return [
            'prompt' => $prompt,
            'evidence_keys' => array_keys($evidenceMap),
            'evidence_map' => $evidenceMap,
            'channels' => $channels,
            'truncated' => $truncated,
            'evidence_count' => count($evidenceMap),
            'channel_count' => count($channels),
        ];
    }
}
