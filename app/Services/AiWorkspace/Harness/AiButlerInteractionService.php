<?php

namespace App\Services\AiWorkspace\Harness;

use App\Models\Admin;
use App\Models\AiButlerInteraction;
use App\Models\AiConversation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 持久化挂起中的追问（question）、方案审阅（plan_review）与 T2 写操作确认（approval），
 * 支持 Harness 容器跨重启识别（harness_boot_id）与参数/目标指纹防漂移校验。
 */
final class AiButlerInteractionService
{
    private const DEFAULT_TTL_MINUTES = 30;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createPending(
        string $conversationId,
        int $adminId,
        string $kind,
        string $title,
        array $payload,
        ?string $harnessBootId = null,
        ?string $toolName = null,
        ?string $actionName = null,
        ?string $summary = null,
        ?string $targetDigest = null,
        int $ttlMinutes = self::DEFAULT_TTL_MINUTES,
    ): AiButlerInteraction {
        if (! in_array($kind, [
            AiButlerInteraction::KIND_QUESTION,
            AiButlerInteraction::KIND_PLAN_REVIEW,
            AiButlerInteraction::KIND_APPROVAL,
            AiButlerInteraction::KIND_PROTECTED_ACTION,
        ], true)) {
            throw new InvalidArgumentException("Invalid interaction kind: {$kind}");
        }

        if (! AiConversation::query()->whereKey($conversationId)->exists()) {
            throw (new ModelNotFoundException)->setModel(AiConversation::class, [$conversationId]);
        }

        $parameterDigest = hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return AiButlerInteraction::query()->create([
            'id' => (string) Str::uuid7(),
            'conversation_id' => $conversationId,
            'admin_id' => $adminId,
            'kind' => $kind,
            'status' => AiButlerInteraction::STATUS_PENDING,
            'harness_boot_id' => $harnessBootId,
            'tool_name' => $toolName,
            'action_name' => $actionName,
            'title' => Str::limit(trim($title), 255, ''),
            'summary' => $summary,
            'payload' => $payload,
            'parameter_digest' => $parameterDigest,
            'target_digest' => $targetDigest,
            'expires_at' => now()->addMinutes(max(1, min(1440, $ttlMinutes))),
        ]);
    }

    /**
     * @param  array<string, mixed>  $decisionPayload
     * @return array{interaction: AiButlerInteraction, decision: string}
     */
    public function resolveForAdmin(
        Admin $admin,
        string $conversationId,
        string $interactionId,
        string $decision,
        array $decisionPayload = [],
    ): array {
        $normalizedDecision = match ($decision) {
            'approve', 'approved' => AiButlerInteraction::STATUS_APPROVED,
            'reject', 'rejected', 'cancel' => AiButlerInteraction::STATUS_REJECTED,
            'answer', 'answered' => AiButlerInteraction::STATUS_ANSWERED,
            default => throw new InvalidArgumentException("Unsupported interaction decision: {$decision}"),
        };

        return DB::transaction(function () use ($admin, $conversationId, $interactionId, $normalizedDecision, $decisionPayload): array {
            $interaction = AiButlerInteraction::query()
                ->whereKey($interactionId)
                ->where('conversation_id', $conversationId)
                ->lockForUpdate()
                ->first();

            if (! $interaction instanceof AiButlerInteraction) {
                throw (new ModelNotFoundException)->setModel(AiButlerInteraction::class, [$interactionId]);
            }

            if ((int) $interaction->admin_id !== (int) $admin->getKey()) {
                throw new AuthorizationException('Interaction belongs to a different administrator.');
            }

            if ($interaction->status !== AiButlerInteraction::STATUS_PENDING) {
                throw new HttpException(409, '该交互请求已被处理，请勿重复提交。');
            }

            if ($interaction->isExpired()) {
                $interaction->forceFill(['status' => AiButlerInteraction::STATUS_EXPIRED])->save();
                throw new HttpException(410, '该交互请求已过期，请重新发起指令。');
            }

            $interaction->forceFill([
                'status' => $normalizedDecision,
                'decision_payload' => $decisionPayload,
                'resolved_at' => now(),
            ])->save();

            return [
                'interaction' => $interaction->fresh() ?? $interaction,
                'decision' => $normalizedDecision,
            ];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pendingForConversation(Admin $admin, string $conversationId): array
    {
        return AiButlerInteraction::query()
            ->where('conversation_id', $conversationId)
            ->where('admin_id', (int) $admin->getKey())
            ->where('status', AiButlerInteraction::STATUS_PENDING)
            ->where('expires_at', '>', now())
            ->orderBy('created_at')
            ->get()
            ->map(static fn (AiButlerInteraction $row): array => [
                'id' => (string) $row->id,
                'kind' => (string) $row->kind,
                'status' => (string) $row->status,
                'tool_name' => $row->tool_name,
                'action_name' => $row->action_name,
                'title' => (string) $row->title,
                'summary' => $row->summary,
                'payload' => $row->payload ?? [],
                'expires_at' => $row->expires_at?->toIso8601String(),
            ])
            ->all();
    }
}
