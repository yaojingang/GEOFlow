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
        'ai_quality_blocked' => ['edit', 'elevated_release'],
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
     * @return list<string>
     */
    public static function actionsFor(array $reasons): array
    {
        $actions = [];
        foreach ($reasons as $reason) {
            $actions = array_merge($actions, self::ACTIONS[$reason] ?? ['recheck']);
        }

        return array_values(array_unique($actions));
    }
}
