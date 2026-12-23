<?php

namespace App\Services\GeoFlow;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\Article;
use App\Models\ArticleAiOptimizationRun;
use App\Models\ArticleAiQualityCheck;
use App\Models\ArticleAiQualityRelease;
use App\Models\Task;
use Illuminate\Support\Facades\DB;
use Throwable;

/** 判断文章当前卡在哪个质检环节、谁可以放行，并执行放行。 */
class ArticleAiQualityReleaseService
{
    public const ELEVATED_PERMISSION = 'articles.quality.force_release';

    /** 质检判定禁止发布的正文，仅超级管理员可以放行。 */
    public const REFUSED_PERMISSION = 'articles.quality.release_blocked';

    public const ELEVATED_REASON_MIN_LENGTH = 10;

    public function __construct(
        private readonly ArticleAiQualityPolicyResolver $policyResolver,
        private readonly ArticlePublicationEligibilityService $eligibility,
        private readonly ArticleAiQualityReleaseLedger $ledger,
        private readonly ArticleAiQualityGate $gate,
    ) {}

    /**
     * 只读评估，不触发质检。level 为 null 表示当前无需放行（code 为 null）或应先等待、重检。
     *
     * permission 是执行该级放行所需的权限；refused 表示当前正文已被质检判定禁止发布。
     *
     * @return array{code:?string,level:?string,check:?ArticleAiQualityCheck,permission:?string,refused:bool}
     */
    public function assess(Article $article): array
    {
        $assessment = $this->blocker($article);
        $refused = $assessment['level'] === ArticleAiQualityRelease::LEVEL_ELEVATED
            && ($assessment['code'] === 'ai_quality_blocked' || $this->ledger->standingRefusal($article) !== null);

        return $assessment + [
            'refused' => $refused,
            'permission' => match ($assessment['level']) {
                ArticleAiQualityRelease::LEVEL_ELEVATED => $refused ? self::REFUSED_PERMISSION : self::ELEVATED_PERMISSION,
                ArticleAiQualityRelease::LEVEL_REVIEWER => 'articles.manage',
                default => null,
            },
        ];
    }

    /** @return array{code:?string,level:?string,check:?ArticleAiQualityCheck} */
    private function blocker(Article $article): array
    {
        $check = $article->latestAiQualityCheck()->first();
        $result = static fn (?string $code, ?string $level = null): array => ['code' => $code, 'level' => $level, 'check' => $check];
        $reviewer = ArticleAiQualityRelease::LEVEL_REVIEWER;
        $elevated = ArticleAiQualityRelease::LEVEL_ELEVATED;

        $policy = $this->policyResolver->resolve($article);
        if (! ($policy['required'] ?? false)) {
            return (string) $article->status !== 'published' && $this->ledger->standingRefusal($article) !== null
                ? $result('ai_quality_blocked', $elevated)
                : $result(null);
        }
        try {
            $this->policyResolver->assertExecutable($policy);
        } catch (Throwable) {
            return $result('ai_quality_config_unavailable', $elevated);
        }
        if (! $check) {
            return $result('ai_quality_queued');
        }
        $status = (string) $check->status;
        if (in_array($status, ['queued', 'running'], true)) {
            return $check->deadline_at?->isPast()
                ? $result('ai_quality_stalled', $elevated)
                : $result('ai_quality_'.$status);
        }
        if ($status === 'failed' || ($status === 'completed' && $check->decision === 'error')) {
            return $result('ai_quality_failed', $elevated);
        }
        if ($status !== 'completed' || ! $this->eligibility->qualityBasisCurrent($article, $check, $policy)) {
            return $result('ai_quality_stale');
        }
        if ($check->inspection_scope === 'fallback_sampled' && ! $this->gate->sampledResultCanAuthorize($check, $policy)) {
            return $result('ai_quality_sampled_stale');
        }
        // 较新的结果没有推翻同一正文的禁止结论时，仍按禁止发布处理。
        if (! $this->ledger->isRefusal($check) && $this->ledger->standingRefusal($article) !== null) {
            return $result('ai_quality_blocked', $elevated);
        }
        if ($check->decision === 'needs_review' && ! $check->is_overridden) {
            return $this->ledger->withinReviewerReach($check)
                ? $result('ai_quality_needs_review', $reviewer)
                : $result('ai_quality_low_score', $elevated);
        }
        if ($check->decision === 'blocked') {
            return $result('ai_quality_blocked', $elevated);
        }
        $optimization = $this->eligibility->optimizationReasons($article, $check, $policy);

        return $optimization === [] ? $result(null) : $result($optimization[0], $reviewer);
    }

    /** 记录放行。调用方负责质检结论本身允许的审核级放行（is_overridden）。 */
    public function release(Article $article, Admin $admin, string $reason, bool $elevated, ?int $apiTokenId = null): ArticleAiQualityRelease
    {
        return DB::transaction(function () use ($article, $admin, $reason, $elevated, $apiTokenId): ArticleAiQualityRelease {
            $taskId = (int) Article::query()->whereKey($article->id)->value('task_id');
            $task = $taskId > 0 ? Task::withTrashed()->whereKey($taskId)->lockForUpdate()->first() : null;
            $locked = Article::query()->whereKey($article->id)->lockForUpdate()->firstOrFail();
            $locked->setRelation('task', $task);
            $assessment = $this->assess($locked);
            if ($assessment['level'] === null) {
                throw new ApiException(
                    'article_ai_quality_release_unavailable',
                    __('article_quality_flow.errors.'.($assessment['code'] === null ? 'nothing_to_release' : 'wait_for_result')),
                    409,
                    ['blocker' => $assessment['code']],
                );
            }
            if ($assessment['level'] === ArticleAiQualityRelease::LEVEL_ELEVATED) {
                $this->assertElevated($admin, $elevated, $reason, $assessment);
            }
            $this->cancelActiveOptimization($locked, $admin);

            return $this->ledger->record(
                $locked,
                $assessment['check'],
                $admin,
                (string) $assessment['level'],
                (string) $assessment['code'],
                $reason,
                $apiTokenId,
            );
        });
    }

    /** @param array{code:?string,permission:?string,refused:bool} $assessment */
    private function assertElevated(Admin $admin, bool $elevated, string $reason, array $assessment): void
    {
        $blocker = (string) $assessment['code'];
        if (! $admin->hasPermission((string) $assessment['permission'])) {
            throw new ApiException('forbidden', __('article_quality_flow.errors.'.($assessment['refused'] ? 'refused_forbidden' : 'elevated_forbidden')), 403, [
                'reason_code' => $assessment['refused'] ? 'quality_refused_release_super_admin_required' : 'quality_elevated_release_permission_required',
                'blocker' => $blocker,
            ]);
        }
        if (! $elevated) {
            throw new ApiException('article_ai_quality_elevated_release_required', __('article_quality_flow.errors.elevated_required'), 409, [
                'blocker' => $blocker,
            ]);
        }
        if (mb_strlen($reason, 'UTF-8') < self::ELEVATED_REASON_MIN_LENGTH) {
            throw new ApiException('validation_failed', __('article_quality_flow.errors.elevated_reason_short', [
                'min' => self::ELEVATED_REASON_MIN_LENGTH,
            ]), 422, ['field_errors' => ['reason' => __('article_quality_flow.errors.elevated_reason_short', [
                'min' => self::ELEVATED_REASON_MIN_LENGTH,
            ])]]);
        }
    }

    private function cancelActiveOptimization(Article $article, Admin $admin): void
    {
        $run = ArticleAiOptimizationRun::query()
            ->where('article_id', (int) $article->id)
            ->whereIn('status', ArticleAiOptimizationRun::ACTIVE_STATUSES)
            ->latest('id')
            ->lockForUpdate()
            ->first();
        if ($run) {
            $this->gate->cancelOptimizationForOverride($run, (int) $admin->id);
        }
    }
}
