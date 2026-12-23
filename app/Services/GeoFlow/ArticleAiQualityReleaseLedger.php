<?php

namespace App\Services\GeoFlow;

use App\Models\Admin;
use App\Models\Article;
use App\Models\ArticleAiQualityCheck;
use App\Models\ArticleAiQualityRelease;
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

            return $release?->used_at !== null ? $release : null;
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
            'acknowledged' => $this->acknowledgement($check) + ['refused' => $this->standingRefusal($article) !== null],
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
     * 当前正文尚未被推翻的禁止发布结论。
     *
     * 只有同一正文新的完整质检可以推翻它，且得分要达到当时的放行线，所以事后调低分数线、关闭质检或更换任务都不起作用。
     * 重检排队、失败、超时、依据过期、抽样结果，以及仅按新分数线重算的结果也不能推翻它，除非分数线由超级管理员调整。
     */
    public function standingRefusal(Article $article): ?ArticleAiQualityCheck
    {
        $refused = $this->conclusionQuery($article)->where(static fn (Builder $query) => $query
            ->where('decision', 'blocked')
            ->orWhere(static fn (Builder $low) => $low->where('decision', 'needs_review')->whereColumn('score', '<', 'manual_override_min_score')));
        if (! $refused->exists()) {
            return null;
        }
        $reinspectedScore = null;
        $newest = true;
        foreach ($this->conclusions($article) as $check) {
            $recalculation = data_get($check->execution_meta, 'threshold_recalculation');
            if ($this->isRefusal($check)) {
                // 重算得出的禁止结论只代表当时的分数线，之后分数线恢复时以原质检结论为准。
                if (($recalculation === null || $newest)
                    && ($reinspectedScore === null || $reinspectedScore < (int) $check->manual_override_min_score)) {
                    return $check;
                }
            } elseif ($recalculation !== null) {
                if (data_get($recalculation, 'lifts_refusal') === true) {
                    return null;
                }
            } elseif ((string) $check->inspection_scope !== 'fallback_sampled') {
                $reinspectedScore = max($reinspectedScore ?? 0, (int) $check->score);
            }
            $newest = false;
        }

        return null;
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
        $latest = $concluded ? $latest : $this->conclusions($article)->first();
        if (! $latest || (string) $latest->decision === 'passed' || (int) $latest->id <= $seenCheckId) {
            return true;
        }
        if ($release->level === ArticleAiQualityRelease::LEVEL_REVIEWER && ! $this->withinReviewerReach($latest)) {
            return false;
        }

        return $this->introducesNothingNew($release, $latest, contentUnchanged: true);
    }

    /** @return LazyCollection<int, ArticleAiQualityCheck> 同一正文已得出的结论，新的在前；过期的结论仍保留当时的判定。 */
    private function conclusions(Article $article): LazyCollection
    {
        $hash = ArticleContentIdentity::hash($article);

        return $this->conclusionQuery($article)
            ->lazyByIdDesc(20)
            ->filter(static fn (ArticleAiQualityCheck $check): bool => hash_equals($hash, ArticleContentIdentity::hash((array) $check->article_snapshot)));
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
