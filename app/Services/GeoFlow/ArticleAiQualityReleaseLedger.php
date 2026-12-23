<?php

namespace App\Services\GeoFlow;

use App\Models\Admin;
use App\Models\Article;
use App\Models\ArticleAiQualityCheck;
use App\Models\ArticleAiQualityRelease;
use App\Models\CitySubsiteArticle;
use App\Models\Task;
use App\Support\GeoFlow\ArticleContentIdentity;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\LazyCollection;

/**
 * 人工放行台账：记录、匹配和撤销。
 *
 * 放行只对放行时的正文有效，只能由人工发布动作使用，自动发布不会读取台账。
 * 需复核且不低于放行线的结论由审核人确认后，会同时标记在质检结果上，计划发布可以照常继续。
 */
class ArticleAiQualityReleaseLedger
{
    /** 由人直接触发的发布动作。 */
    private const HUMAN_TRIGGERS = ['manual_publish'];

    /** 文章已经由人凭放行单发布后，同一正文的后续交付环节。 */
    private const DELIVERY_TRIGGERS = [
        'distribution_enqueue', 'distribution_send', 'distribution_send_fenced', 'distribution_immediate_send_fenced',
        'hosted_site_allocation_request', 'hosted_site_allocate', 'hosted_site_restore',
        'manual_publication_prepare', 'manual_publication_transition', 'browser_publication_claim',
    ];

    private const CONCLUSIONS = ['passed', 'needs_review', 'blocked'];

    private const SEVERITY_RANKS = ['low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4];

    public function __construct(private readonly AiQualityAuditService $auditService) {}

    /**
     * 门禁入口：返回可用于本次触发的放行单，自动触发永远返回 null。
     *
     * @param  Closure(): bool  $basisCurrent  最新质检结果的依据是否仍然有效，仅在沿用旧放行时需要判断
     */
    public function honour(Article $article, ?ArticleAiQualityCheck $latest, string $trigger, ?int $adminId, Closure $basisCurrent): ?ArticleAiQualityRelease
    {
        if (in_array($trigger, self::DELIVERY_TRIGGERS, true)) {
            $release = $this->usable($article, $latest);

            // 已经发布的文章没有新的发布动作可以“使用”放行单，放行后直接恢复交付。
            return $release && ($release->used_at !== null || $this->isPublished($article)) ? $release : null;
        }
        if (! in_array($trigger, self::HUMAN_TRIGGERS, true)) {
            return null;
        }
        $release = $this->usable($article, $latest) ?? $this->carryForward($article, $latest, $adminId, $basisCurrent);
        if ($release && $release->used_at === null) {
            $release->forceFill(['used_at' => now()])->save();
        }

        return $release;
    }

    /** 当前正文上仍然有效、且覆盖最新质检结论的放行单。 */
    public function usable(Article $article, ?ArticleAiQualityCheck $latest): ?ArticleAiQualityRelease
    {
        $release = ArticleAiQualityRelease::query()
            ->where('article_id', (int) $article->id)
            ->where('content_hash', ArticleContentIdentity::hash($article))
            ->when(
                (int) $article->task_id > 0,
                fn ($query) => $query->where('task_id', (int) $article->task_id),
                fn ($query) => $query->whereNull('task_id'),
            )
            ->whereNull('revoked_at')
            ->latest('id')
            ->first();

        return $release && $this->covers($release, $article, $latest) ? $release : null;
    }

    /** 最近一次未撤销的放行，用于“再次确认”时回填依据。 */
    public function previous(Article $article): ?ArticleAiQualityRelease
    {
        return ArticleAiQualityRelease::query()
            ->where('article_id', (int) $article->id)
            ->whereNull('revoked_at')
            ->latest('id')
            ->first();
    }

    public function record(
        Article $article,
        ?ArticleAiQualityCheck $check,
        Admin $admin,
        string $level,
        string $blockerCode,
        string $reason,
        ?int $apiTokenId = null,
        ?int $carriedFromId = null,
    ): ArticleAiQualityRelease {
        $release = ArticleAiQualityRelease::query()->create([
            'article_id' => (int) $article->id,
            'task_id' => $article->task_id ? (int) $article->task_id : null,
            'article_ai_quality_check_id' => $check?->id,
            'carried_from_id' => $carriedFromId,
            'level' => $level,
            'blocker_code' => $blockerCode,
            'content_hash' => ArticleContentIdentity::hash($article),
            'decision' => $check?->decision,
            'score' => $check?->score,
            'acknowledged' => $this->acknowledgement($check) + [
                // 只有超级管理员的放行才算处理了禁止结论；其他账号放行已发布文章的技术问题时，旧结论仍然有效。
                'refused' => $admin->hasPermission(ArticleAiQualityReleaseService::REFUSED_PERMISSION) && $this->standingRefusal($article) !== null,
                'body_hash' => ArticleContentIdentity::bodyHash($article),
            ],
            'reason' => $reason,
            'admin_id' => (int) $admin->id,
            'admin_name' => mb_substr((string) $admin->name, 0, 120, 'UTF-8'),
            'api_token_id' => $apiTokenId,
        ]);
        $this->auditService->record('article_quality_release_granted', [
            'article_id' => (int) $article->id,
            'task_id' => $article->task_id ? (int) $article->task_id : null,
            'article_ai_quality_check_id' => $check?->id,
            'admin_id' => (int) $admin->id,
            'api_token_id' => $apiTokenId,
            'authorization_result' => 'allowed',
            'policy_version' => max(1, (int) $article->ai_quality_policy_version),
            'after_hash' => $release->content_hash,
            'reason_code' => $blockerCode,
            'metadata' => [
                'release_id' => (int) $release->id, 'release_level' => $level, 'carried_from_id' => $carriedFromId,
                'overridden_status' => $check?->status, 'overridden_decision' => $check?->decision, 'overridden_score' => $check?->score,
                'reason' => $reason,
            ],
        ]);

        return $release;
    }

    public function revokeForArticle(Article $article, string $reason): int
    {
        return ArticleAiQualityRelease::query()
            ->where('article_id', (int) $article->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_reason' => $reason, 'updated_at' => now()]);
    }

    public function withinReviewerReach(ArticleAiQualityCheck $check): bool
    {
        return (string) $check->status === 'completed'
            && (string) $check->decision === 'needs_review'
            && (string) $check->inspection_scope !== 'fallback_sampled'
            && (int) $check->score >= (int) $check->manual_override_min_score;
    }

    /** 质检判定该正文禁止发布：明确的禁止结论，或得分低于人工放行线。 */
    public function isRefusal(ArticleAiQualityCheck $check): bool
    {
        return (string) $check->decision === 'blocked'
            || ((string) $check->decision === 'needs_review' && (int) $check->score < (int) $check->manual_override_min_score);
    }

    /**
     * 当前标题和正文尚未被推翻的禁止发布结论。
     *
     * 只有新的完整质检可以推翻它，且得分要达到当时的放行线，所以事后调低分数线、关闭质检、更换任务或只改关键词都不起作用。
     * 重检排队、失败、超时、依据过期、抽样结果，以及仅按新分数线重算的结果也不能推翻它。
     * 其他账号临时调高分数线期间得出的结论，恢复后重新质检时按超级管理员认可的放行线比较。
     */
    public function standingRefusal(Article $article): ?ArticleAiQualityCheck
    {
        if (! $this->whereRefused($this->conclusionQuery($article))->exists()) {
            return null;
        }
        $reinspectedScore = null;
        $newest = true;
        foreach ($this->conclusions($article, ArticleContentIdentity::bodyHash(...)) as $check) {
            $recalculation = data_get($check->execution_meta, 'threshold_recalculation');
            // 普通账号调整分数线后的重算只代表当时的分数线，不是新的判断。
            $judged = $recalculation === null || data_get($recalculation, 'authorized') === true;
            if ($this->isRefusal($check)) {
                if (($judged || ($newest && (int) $check->score < $this->currentReleaseLine($article, $check)))
                    && ($reinspectedScore === null || $reinspectedScore < $this->authorizedReleaseLine($check))) {
                    return $check;
                }
            } elseif ($judged && (string) $check->inspection_scope !== 'fallback_sampled') {
                $reinspectedScore = max($reinspectedScore ?? 0, (int) $check->score);
            }
            $newest = false;
        }

        return null;
    }

    /**
     * 本次发布或交付需要超级管理员处理的禁止结论。正文已经发布时不追溯旧结论，只看最近一次得出的结论。
     *
     * @param  bool  $required  当前是否要求质检；已发布的文章关闭质检后不受影响
     */
    public function pendingRefusal(Article $article, bool $required): ?ArticleAiQualityCheck
    {
        if (! $this->isPublished($article)) {
            return $this->standingRefusal($article);
        }
        if (! $required || ! $this->whereRefused($this->conclusionQuery($article))->exists()) {
            return null;
        }
        $latest = $this->conclusions($article, ArticleContentIdentity::bodyHash(...))->first();

        return $latest && $this->isRefusal($latest) ? $latest : null;
    }

    /** 已通过发布门禁：在主站发布，或仅分发的任务已完成发布（保存为私有，且没有待处理的发布安排）。 */
    public function isPublished(Article $article): bool
    {
        return (string) $article->status === 'published'
            || ((string) $article->status === 'private' && (string) $article->publication_intent === 'none');
    }

    /** 正文被禁止且没有放行时，不能从城市分站等入口展示到新的位置。任务是否开启质检不影响判断。 */
    public function barsDisplay(Article $article): bool
    {
        $refusal = $this->pendingRefusal($article, true);

        return $refusal !== null && ! $this->refusalReleased($article, $refusal);
    }

    /** 城市分站的文章记录能否开始展示。会锁定文章，避免检查后正文被改掉；回收站中的文章恢复后会立即展示，同样检查。 */
    public function barsCitySubsiteDisplay(CitySubsiteArticle $item): bool
    {
        if ((string) $item->status === CitySubsiteArticle::STATUS_PUBLISHED) {
            return false;
        }
        $article = Article::withTrashed()->whereKey((int) $item->article_id)->lockForUpdate()->first();

        return $article !== null && $this->barsDisplay($article);
    }

    /** 本次操作使被禁止的标题和正文开始对外展示；原本就在展示的正文，以及超级管理员放行过的同一正文除外。 */
    public function barsNewlyVisibleText(Article $before, Article $article): bool
    {
        if (! $this->isVisible($article)
            || ($this->isVisible($before) && ArticleContentIdentity::bodyHash($before) === ArticleContentIdentity::bodyHash($article))) {
            return false;
        }
        $refusal = $this->standingRefusal($article);

        return $refusal !== null && ! $this->refusalReleased($article, $refusal);
    }

    /** 超级管理员在该禁止结论之后放行过同一标题和正文。 */
    private function refusalReleased(Article $article, ArticleAiQualityCheck $refusal): bool
    {
        return ArticleAiQualityRelease::query()
            ->where('article_id', (int) $article->id)
            ->where('article_ai_quality_check_id', '>=', (int) $refusal->id)
            ->whereNull('revoked_at')
            ->get(['id', 'acknowledged'])
            ->contains(static fn (ArticleAiQualityRelease $release): bool => data_get($release->acknowledged, 'refused') === true
                && data_get($release->acknowledged, 'body_hash') === ArticleContentIdentity::bodyHash($article));
    }

    /** 托管站文章：所属任务面向托管站，或文章已单独分配给托管站。 */
    public function isHostedArticle(Article $article): bool
    {
        return ((int) $article->task_id > 0 && Task::withTrashed()->whereKey((int) $article->task_id)->forHostedSite()->exists())
            || $article->hostedSiteAssignment()->exists();
    }

    /**
     * 新的质检结论没有带来放行人未见过的问题时，原放行继续有效。
     * 尚未得出新结论（等待、过期、失败）不会推翻已经作出的人工决定，也不会抹掉放行之后已经得出的结论。
     */
    private function covers(ArticleAiQualityRelease $release, Article $article, ?ArticleAiQualityCheck $latest): bool
    {
        $seenCheckId = (int) $release->article_ai_quality_check_id;
        if (data_get($release->acknowledged, 'refused') !== true && $this->standingRefusal($article) !== null) {
            return false;
        }
        $concluded = $latest && (string) $latest->status === 'completed' && in_array((string) $latest->decision, self::CONCLUSIONS, true);
        $latest = $concluded ? $latest : $this->conclusions($article, ArticleContentIdentity::hash(...))->first();
        if (! $latest || (string) $latest->decision === 'passed' || (int) $latest->id <= $seenCheckId) {
            return true;
        }
        if ($release->level === ArticleAiQualityRelease::LEVEL_REVIEWER && ! $this->withinReviewerReach($latest)) {
            return false;
        }

        return $this->introducesNothingNew($release, $latest, contentUnchanged: true);
    }

    /** 正在主站、分发渠道或城市分站展示。 */
    private function isVisible(Article $article): bool
    {
        return $this->isPublished($article) || ((string) $article->status === 'private'
            && $article->citySubsiteArticles()->where('status', CitySubsiteArticle::STATUS_PUBLISHED)->exists());
    }

    /** 任务当前的放行线；文章没有任务时沿用结论自身的放行线。 */
    private function currentReleaseLine(Article $article, ArticleAiQualityCheck $check): int
    {
        return (int) ($article->task->ai_quality_manual_override_min_score ?? $check->manual_override_min_score);
    }

    /** 重新质检需要达到的放行线：质检时的放行线；其他账号后来调整过的，不高于超级管理员认可的放行线。 */
    private function authorizedReleaseLine(ArticleAiQualityCheck $check): int
    {
        $authorized = $check->task_id
            ? Task::withTrashed()->whereKey((int) $check->task_id)->value('ai_quality_authorized_release_line')
            : null;

        return min((int) $check->manual_override_min_score, (int) ($authorized ?? $check->manual_override_min_score));
    }

    /**
     * 同一正文已得出的结论，新的在前；过期的结论仍保留当时的判定。
     *
     * @param  Closure(array<string,mixed>|Article): string  $identity  判断是否为同一正文的口径
     * @return LazyCollection<int, ArticleAiQualityCheck>
     */
    private function conclusions(Article $article, Closure $identity): LazyCollection
    {
        $hash = $identity($article);

        return $this->conclusionQuery($article)
            ->lazyByIdDesc(20)
            ->filter(static fn (ArticleAiQualityCheck $check): bool => hash_equals($hash, $identity((array) $check->article_snapshot)));
    }

    /** @param Builder<ArticleAiQualityCheck> $query @return Builder<ArticleAiQualityCheck> */
    private function whereRefused(Builder $query): Builder
    {
        return $query->where(static fn (Builder $refused) => $refused
            ->where('decision', 'blocked')
            ->orWhere(static fn (Builder $low) => $low->where('decision', 'needs_review')->whereColumn('score', '<', 'manual_override_min_score')));
    }

    /** @return Builder<ArticleAiQualityCheck> */
    private function conclusionQuery(Article $article): Builder
    {
        return ArticleAiQualityCheck::query()
            ->where('article_id', (int) $article->id)
            ->where('gate_applied', true)
            ->whereIn('decision', self::CONCLUSIONS);
    }

    /** 正文修改并重检后，剩余问题都已被确认过时，本次点击发布的人可沿用原审核级放行，并单独留痕。 */
    private function carryForward(Article $article, ?ArticleAiQualityCheck $latest, ?int $adminId, Closure $basisCurrent): ?ArticleAiQualityRelease
    {
        $admin = $adminId ? Admin::query()->find($adminId) : null;
        if (! $admin || ! $latest || ! $this->withinReviewerReach($latest)
            || ! ArticleContentIdentity::same($article, (array) $latest->article_snapshot)) {
            return null;
        }
        $previous = $this->previous($article);
        if (! $previous
            || $previous->level !== ArticleAiQualityRelease::LEVEL_REVIEWER
            || $previous->decision !== 'needs_review'
            || (int) $previous->task_id !== (int) $article->task_id
            || ! $this->introducesNothingNew($previous, $latest, contentUnchanged: false)
            || ! $admin->hasPermission('articles.manage')
            || ($this->isHostedArticle($article) && ! $admin->canManageProtectedWorkflows())
            || $this->standingRefusal($article) !== null
            || ! $basisCurrent()) {
            return null;
        }

        return $this->record(
            $article,
            $latest,
            $admin,
            ArticleAiQualityRelease::LEVEL_REVIEWER,
            'ai_quality_needs_review',
            (string) $previous->reason,
            carriedFromId: (int) $previous->id,
        );
    }

    private function introducesNothingNew(ArticleAiQualityRelease $release, ArticleAiQualityCheck $latest, bool $contentUnchanged): bool
    {
        $known = (array) $release->acknowledged;
        $current = $this->acknowledgement($latest);
        if (array_diff($current['gate_reasons'], (array) ($known['gate_reasons'] ?? [])) !== []) {
            return false;
        }
        foreach ($current['issues'] as $issue) {
            $seenBefore = collect((array) ($known['issues'] ?? []))->contains(
                fn (array $seen): bool => $seen['code'] === $issue['code']
                    && $seen['field'] === $issue['field']
                    && (self::SEVERITY_RANKS[$issue['severity']] ?? 4) <= (self::SEVERITY_RANKS[$seen['severity']] ?? 0)
                    && $this->sameText($seen['text'], $issue['text'], $contentUnchanged),
            );
            if (! $seenBefore) {
                return false;
            }
        }

        return collect($current['uncertainties'])->every(
            fn (string $claim): bool => collect((array) ($known['uncertainties'] ?? []))->contains(
                fn (string $seen): bool => $this->sameText($seen, $claim, $contentUnchanged),
            ),
        );
    }

    /** @return array{issues:list<array{code:string,field:string,severity:string,text:string}>,uncertainties:list<string>,gate_reasons:list<string>} */
    private function acknowledgement(?ArticleAiQualityCheck $check): array
    {
        return [
            'issues' => collect((array) $check?->issues)->filter(static fn (mixed $issue): bool => is_array($issue))
                ->map(fn (array $issue): array => [
                    'code' => (string) ($issue['code'] ?? ''),
                    'field' => (string) ($issue['field'] ?? 'content'),
                    'severity' => (string) ($issue['severity'] ?? 'critical'),
                    'text' => $this->normalize((string) ($issue['quote'] ?? '')),
                ])->values()->all(),
            'uncertainties' => collect((array) $check?->uncertainties)->filter(static fn (mixed $item): bool => is_array($item))
                ->map(fn (array $item): string => $this->normalize((string) ($item['claim'] ?? '')))
                ->filter()->unique()->values()->all(),
            'gate_reasons' => array_values(array_map('strval', (array) $check?->gate_reasons)),
        ];
    }

    /**
     * 模型两次引用同一句话的长度可能不同，较短一方至少 6 个字且被完整包含才视为同一处。
     * 正文改过后，新引用比原引用更长可能意味着新增了表述，只接受原引用范围内的内容。
     */
    private function sameText(string $seen, string $current, bool $contentUnchanged): bool
    {
        if ($seen === '' || $current === '') {
            return false;
        }

        return $seen === $current
            || (mb_strlen($current, 'UTF-8') >= 6 && str_contains($seen, $current))
            || ($contentUnchanged && mb_strlen($seen, 'UTF-8') >= 6 && str_contains($current, $seen));
    }

    /** 保留小数点、百分号和正负号，避免把不同数值当成同一处。 */
    private function normalize(string $value): string
    {
        $value = preg_replace('/\s+/u', '', $value) ?? $value;

        return mb_strtolower(preg_replace('/[。！？!?；;，,：:]+$/u', '', $value) ?? $value, 'UTF-8');
    }
}
