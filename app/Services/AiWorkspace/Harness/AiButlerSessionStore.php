<?php

namespace App\Services\AiWorkspace\Harness;

use App\Models\AiButlerSession;
use App\Models\AiButlerSessionEvent;
use App\Models\AiConversation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * DeepSeek Harness SessionPersistence (PersistenceBackend) 的数据库持久化后端。
 *
 * 维护 ai_butler_sessions 与 ai_butler_session_events：
 * - 单调连续 seq 校验（不允许空洞）
 * - 单调递增 revision（供 Harness PersistenceCoordinator 检测并发变更）
 * - 支持 fromSeq 索引寻址读取（loadStoredFrom）与崩溃尾修复（commitRepair）
 */
final class AiButlerSessionStore
{
    /**
     * @return array{meta: array<string, mixed>, events: list<array<string, mixed>>, revision: string}|null
     */
    public function loadStored(string $conversationId): ?array
    {
        $session = AiButlerSession::query()->find($conversationId);
        if (! $session instanceof AiButlerSession) {
            return null;
        }

        $events = AiButlerSessionEvent::query()
            ->where('conversation_id', $conversationId)
            ->orderBy('seq')
            ->get()
            ->map(static fn (AiButlerSessionEvent $row): array => $row->payload)
            ->all();

        return [
            'meta' => $this->formatHeader($session),
            'events' => $events,
            'revision' => $this->formatRevision($session),
        ];
    }

    /**
     * @return array{meta: array<string, mixed>, events: list<array<string, mixed>>, revision: string}|null
     */
    public function loadStoredFrom(string $conversationId, int $fromSeq): ?array
    {
        if ($fromSeq < 0) {
            throw new InvalidArgumentException('fromSeq must be a non-negative integer.');
        }

        $session = AiButlerSession::query()->find($conversationId);
        if (! $session instanceof AiButlerSession) {
            return null;
        }

        $events = AiButlerSessionEvent::query()
            ->where('conversation_id', $conversationId)
            ->where('seq', '>=', $fromSeq)
            ->orderBy('seq')
            ->get()
            ->map(static fn (AiButlerSessionEvent $row): array => $row->payload)
            ->all();

        return [
            'meta' => $this->formatHeader($session),
            'events' => $events,
            'revision' => $this->formatRevision($session),
        ];
    }

    public function readStoredRevision(string $conversationId): ?string
    {
        $session = AiButlerSession::query()
            ->select(['conversation_id', 'revision', 'last_seq'])
            ->find($conversationId);

        return $session instanceof AiButlerSession ? $this->formatRevision($session) : null;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<array<string, mixed>>  $events
     * @return array{revision: string, last_seq: int}
     */
    public function appendBatch(string $conversationId, array $meta, array $events, ?int $adminId = null, ?string $harnessBootId = null): array
    {
        return DB::transaction(function () use ($conversationId, $meta, $events, $adminId, $harnessBootId): array {
            $session = AiButlerSession::query()->lockForUpdate()->find($conversationId);
            if (! $session instanceof AiButlerSession) {
                $conversation = AiConversation::query()->find($conversationId);
                if (! $conversation instanceof AiConversation) {
                    throw new RuntimeException('Target conversation does not exist for harness session.');
                }

                $resolvedAdminId = $adminId ?? (is_numeric($conversation->participant_id) ? (int) $conversation->participant_id : null);
                $session = AiButlerSession::query()->create([
                    'conversation_id' => $conversationId,
                    'admin_id' => $resolvedAdminId,
                    'format_version' => (int) ($meta['version'] ?? 0),
                    'revision' => 0,
                    'harness_boot_id' => $harnessBootId,
                    'header_json' => $this->sanitizeHeader($conversationId, $meta),
                    'last_seq' => -1,
                    'last_event_at' => now(),
                ]);
            }

            if ($events === []) {
                if ($harnessBootId !== null && $session->harness_boot_id !== $harnessBootId) {
                    $session->forceFill(['harness_boot_id' => $harnessBootId])->save();
                }

                return [
                    'revision' => $this->formatRevision($session),
                    'last_seq' => (int) $session->last_seq,
                ];
            }

            $expectedSeq = (int) $session->last_seq + 1;
            $rows = [];
            $now = now();
            $lastOccurredAt = $now;

            foreach ($events as $event) {
                if (! isset($event['seq']) || ! is_int($event['seq'])) {
                    throw new InvalidArgumentException('Each session event must contain an integer seq.');
                }
                if ($event['seq'] !== $expectedSeq) {
                    throw new RuntimeException(sprintf(
                        'Session event seq gap for %s: expected %d, got %d.',
                        $conversationId,
                        $expectedSeq,
                        $event['seq'],
                    ));
                }

                $eventType = trim((string) ($event['type'] ?? ''));
                if ($eventType === '') {
                    throw new InvalidArgumentException('Each session event must contain a non-empty type.');
                }

                $occurredAt = isset($event['time']) && is_numeric($event['time'])
                    ? Carbon::createFromTimestampMs((int) $event['time'])
                    : $now;
                $lastOccurredAt = $occurredAt;

                $rows[] = [
                    'conversation_id' => $conversationId,
                    'seq' => $event['seq'],
                    'event_type' => mb_substr($eventType, 0, 80),
                    'ignorable' => (bool) ($event['ignorable'] ?? false),
                    'payload' => json_encode($event, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'occurred_at' => $occurredAt,
                    'created_at' => $now,
                ];
                $expectedSeq++;
            }

            AiButlerSessionEvent::query()->insert($rows);

            $session->forceFill([
                'revision' => (int) $session->revision + 1,
                'last_seq' => $expectedSeq - 1,
                'last_event_at' => $lastOccurredAt,
                'harness_boot_id' => $harnessBootId ?? $session->harness_boot_id,
            ])->save();

            return [
                'revision' => $this->formatRevision($session),
                'last_seq' => (int) $session->last_seq,
            ];
        }, 3);
    }

    /**
     * 崩溃尾修复：可选截断 tornFromSeq 及之后的半截事件，再原子追加合成闭合事件。
     *
     * @param  array<string, mixed>  $meta
     * @param  list<array<string, mixed>>  $closers
     * @return array{revision: string, last_seq: int}
     */
    public function commitRepair(
        string $conversationId,
        array $meta,
        ?int $tornFromSeq,
        array $closers,
        ?string $harnessBootId = null,
    ): array {
        return DB::transaction(function () use ($conversationId, $meta, $tornFromSeq, $closers, $harnessBootId): array {
            $session = AiButlerSession::query()->lockForUpdate()->findOrFail($conversationId);

            if ($tornFromSeq !== null && $tornFromSeq >= 0) {
                AiButlerSessionEvent::query()
                    ->where('conversation_id', $conversationId)
                    ->where('seq', '>=', $tornFromSeq)
                    ->delete();

                $maxSeq = AiButlerSessionEvent::query()
                    ->where('conversation_id', $conversationId)
                    ->max('seq');
                $session->forceFill([
                    'last_seq' => $maxSeq === null ? -1 : (int) $maxSeq,
                    'revision' => (int) $session->revision + 1,
                ])->save();
            }

            if ($closers === []) {
                return [
                    'revision' => $this->formatRevision($session),
                    'last_seq' => (int) $session->last_seq,
                ];
            }

            return $this->appendBatch($conversationId, $meta, $closers, $session->admin_id, $harnessBootId);
        }, 3);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listHeaders(?int $adminId = null, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));

        return AiButlerSession::query()
            ->when($adminId !== null, static fn ($query) => $query->where('admin_id', $adminId))
            ->where('last_seq', '>=', 0)
            ->orderByDesc('last_event_at')
            ->limit($limit)
            ->get()
            ->map(fn (AiButlerSession $session): array => $this->formatHeader($session))
            ->all();
    }

    public function setActiveProject(string $conversationId, ?int $projectId): void
    {
        AiButlerSession::query()
            ->where('conversation_id', $conversationId)
            ->update(['active_project_id' => $projectId]);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function sanitizeHeader(string $conversationId, array $meta): array
    {
        return [
            'version' => (int) ($meta['version'] ?? 0),
            'id' => $conversationId,
            'createdAt' => (int) ($meta['createdAt'] ?? now()->getTimestampMs()),
            'cwd' => is_string($meta['cwd'] ?? null) ? $meta['cwd'] : '/geoflow',
            'parentSession' => is_string($meta['parentSession'] ?? null) ? $meta['parentSession'] : null,
            'seedLength' => is_int($meta['seedLength'] ?? null) ? $meta['seedLength'] : null,
            'origin' => is_string($meta['origin'] ?? null) ? $meta['origin'] : 'interactive',
            'delegationDepth' => is_int($meta['delegationDepth'] ?? null) ? $meta['delegationDepth'] : 0,
        ];
    }

    /** @return array<string, mixed> */
    private function formatHeader(AiButlerSession $session): array
    {
        $header = is_array($session->header_json) ? $session->header_json : [];
        $formatted = [
            'version' => (int) ($header['version'] ?? $session->format_version),
            'id' => (string) $session->conversation_id,
            'createdAt' => (int) ($header['createdAt'] ?? ($session->created_at?->getTimestampMs() ?? now()->getTimestampMs())),
            'cwd' => (string) ($header['cwd'] ?? '/geoflow'),
            'origin' => (string) ($header['origin'] ?? 'interactive'),
            'delegationDepth' => (int) ($header['delegationDepth'] ?? 0),
        ];
        if (is_string($header['parentSession'] ?? null) && $header['parentSession'] !== '') {
            $formatted['parentSession'] = $header['parentSession'];
        }
        if (is_int($header['seedLength'] ?? null)) {
            $formatted['seedLength'] = $header['seedLength'];
        }

        return $formatted;
    }

    private function formatRevision(AiButlerSession $session): string
    {
        return sprintf('pg:%s:%d:%d', $session->conversation_id, (int) $session->revision, (int) $session->last_seq);
    }
}
