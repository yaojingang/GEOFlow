<?php

namespace App\Services\GeoFlow;

/**
 * 每个阻塞原因对应的人工出口。新增阻塞原因时必须同时登记出口，避免文章进入无法处理的状态。
 */
final class ArticlePublicationExitMatrix
{
    /** @var array<string, list<string>> */
    public const ACTIONS = [
        'manual_rejected' => ['edit', 'approve'],
        'manual_review_required' => ['approve', 'reject'],
        'risk_check_required' => ['publish'],
        'risk_warning' => ['edit', 'confirm_risk'],
        'risk_blocked' => ['edit'],
        'ai_quality_queued' => ['wait'],
        'ai_quality_running' => ['wait'],
        'ai_quality_retry_waiting' => ['wait', 'recheck', 'elevated_release'],
        'ai_quality_stale' => ['recheck'],
        'ai_quality_sampled_stale' => ['recheck'],
        'ai_quality_cancelled' => ['recheck'],
        'ai_quality_failed' => ['recheck', 'elevated_release'],
        'ai_quality_error' => ['recheck', 'elevated_release'],
        'ai_quality_needs_review' => ['edit', 'release'],
        'ai_quality_blocked' => ['edit', 'super_admin_release'],
        'optimization_queued' => ['wait', 'release'],
        'optimization_awaiting_quality' => ['wait', 'release'],
        'optimization_planning' => ['wait', 'release'],
        'optimization_rewriting' => ['wait', 'release'],
        'optimization_validating' => ['wait', 'release'],
        'optimization_evaluating' => ['wait', 'release'],
        'optimization_applying' => ['wait', 'release'],
        'optimization_candidate_ready' => ['apply_optimization', 'release'],
        'optimization_needs_review' => ['edit', 'release'],
        'optimization_failed' => ['recheck', 'release'],
        'optimization_stale' => ['recheck', 'release'],
        'optimization_target_not_met' => ['edit', 'release'],
        'optimization_capability_unavailable' => ['release', 'configure'],
        'quality_release_manual_only' => ['publish'],
        'manual_hold' => ['schedule', 'publish'],
        'publication_not_requested' => ['schedule', 'publish'],
        'task_paused' => ['resume_task', 'publish'],
        'task_draft_only' => ['publish'],
        'publication_interval' => ['wait', 'publish'],
    ];

    /**
     * @param  list<string>  $reasons
     * @param  bool  $refused  当前正文已被质检判定禁止发布，质检环节只能由超级管理员放行
     * @return list<string>
     */
    public static function actionsFor(array $reasons, bool $refused = false): array
    {
        $actions = [];
        foreach ($reasons as $reason) {
            $exits = self::ACTIONS[$reason] ?? ['recheck'];
            if ($refused && str_starts_with($reason, 'ai_quality_')) {
                $exits = array_map(static fn (string $action): string => in_array($action, ['release', 'elevated_release'], true) ? 'super_admin_release' : $action, $exits);
            }
            $actions = array_merge($actions, $exits);
        }

        return array_values(array_unique($actions));
    }
}
