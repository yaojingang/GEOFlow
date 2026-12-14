<?php

namespace App\Services\AiWorkspace\Harness;

use App\Models\Admin;
use App\Models\AiConversation;
use App\Services\AiWorkspace\AiConversationRepository;
use App\Services\AiWorkspace\AiWorkspaceRuntimeStatus;
use App\Support\GeoFlow\AiExecutionErrorSanitizer;
use Generator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\StreamedEvent;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * 将 DeepSeek Harness 运行时的 SSE 事件流桥接到 GEOFlow AI 管家前端协议，
 * 并负责会话生成状态锁、消息持久化与异常降级清理。
 */
final readonly class HarnessButlerAnswerStream
{
    public function __construct(
        private AiConversationRepository $conversations,
        private HarnessRuntimeClient $harnessClient,
        private AiWorkspaceRuntimeStatus $runtimeStatus,
        private AiExecutionErrorSanitizer $errorSanitizer,
    ) {}

    public function respond(
        Admin $admin,
        AiConversation $conversation,
        string $question,
        ?int $activeProjectId = null,
    ): StreamedResponse {
        $question = trim($question);

        return response()->eventStream(
            fn (): Generator => $this->events($admin, $conversation, $question, $activeProjectId),
            [
                'Cache-Control' => 'no-cache, no-transform',
                'X-Accel-Buffering' => 'no',
            ],
            null,
        );
    }

    /**
     * @return Generator<int, StreamedEvent, mixed, void>
     */
    private function events(
        Admin $admin,
        AiConversation $conversation,
        string $question,
        ?int $activeProjectId,
    ): Generator {
        if (! $this->runtimeStatus->enabled()) {
            yield $this->errorEvent('ai_unavailable', __('admin.ai_workspace.ai_unavailable'), false);

            return;
        }

        $generationId = null;
        $completed = false;

        try {
            try {
                $generation = $this->conversations->startGeneration($conversation, $question);
            } catch (ModelNotFoundException) {
                yield $this->errorEvent('conversation_closed', __('admin.ai_workspace.conversation_closed'), false);

                return;
            } catch (RuntimeException $exception) {
                yield $this->errorEvent('conversation_busy', $exception->getMessage(), false);

                return;
            }

            $userMessage = $generation['message'];
            $generationId = $generation['generation_id'];
            $emitLocalTitle = (bool) ($userMessage->meta['auto_title_pending'] ?? false);

            if ($emitLocalTitle) {
                yield $this->event('title', ['title' => (string) $conversation->title]);
            }

            yield $this->event('status', [
                'stage' => 'preparing',
                'label' => __('admin.ai_workspace.status_preparing'),
            ]);

            $content = '';
            $reasoning = '';
            $charts = [];
            $todos = [];
            $downloadCards = [];
            $jobs = [];
            $toolCalls = [];
            $relatedFeatures = [];
            $finalModel = null;

            foreach ($this->harnessClient->streamPrompt($admin, (string) $conversation->id, $question, $activeProjectId) as $event) {
                $type = (string) ($event['type'] ?? '');

                if ($type === 'reasoning') {
                    $delta = (string) ($event['delta'] ?? '');
                    if ($delta !== '') {
                        $reasoning .= $delta;
                        yield $this->event('reasoning', ['delta' => $delta]);
                    }
                } elseif ($type === 'tool_call') {
                    yield $this->event('status', [
                        'stage' => 'retrieving',
                        'label' => (string) ($event['summary'] ?? $event['label'] ?? '正在调用工具'),
                    ]);
                    yield $this->event('tool_call', [
                        'call_id' => (string) ($event['call_id'] ?? ''),
                        'tool' => (string) ($event['tool'] ?? ''),
                        'label' => (string) ($event['label'] ?? ''),
                        'summary' => (string) ($event['summary'] ?? ''),
                    ]);
                } elseif ($type === 'tool_result') {
                    $entry = [
                        'call_id' => (string) ($event['call_id'] ?? ''),
                        'tool' => (string) ($event['tool'] ?? ''),
                        'ok' => (bool) ($event['ok'] ?? false),
                        'label' => (string) ($event['label'] ?? ''),
                        'summary' => (string) ($event['summary'] ?? ''),
                    ];
                    $toolCalls[] = $entry;
                    yield $this->event('tool_result', $entry);
                } elseif ($type === 'todo') {
                    $todos = is_array($event['items'] ?? null) ? array_values($event['items']) : [];
                    yield $this->event('todo', ['items' => $todos]);
                } elseif ($type === 'chart' && is_array($event['chart'] ?? null)) {
                    $charts[] = $event['chart'];
                    yield $this->event('chart', ['chart' => $event['chart']]);
                } elseif ($type === 'interaction' && is_array($event['interaction'] ?? null)) {
                    yield $this->event('interaction', ['interaction' => $event['interaction']]);
                } elseif ($type === 'interaction_resolved') {
                    yield $this->event('interaction_resolved', [
                        'interaction_id' => (string) ($event['interaction_id'] ?? ''),
                        'decision' => (string) ($event['decision'] ?? ''),
                    ]);
                } elseif ($type === 'job_progress' && is_array($event['job'] ?? null)) {
                    $jobs[] = $event['job'];
                    yield $this->event('job_progress', ['job' => $event['job']]);
                } elseif ($type === 'download_card' && is_array($event['card'] ?? null)) {
                    $downloadCards[] = $event['card'];
                    yield $this->event('download_card', ['card' => $event['card']]);
                } elseif ($type === 'related_features' && is_array($event['features'] ?? null)) {
                    $relatedFeatures = array_values(array_merge($relatedFeatures, $event['features']));
                } elseif ($type === 'delta') {
                    $delta = (string) ($event['delta'] ?? '');
                    if ($delta !== '') {
                        $content .= $delta;
                        yield $this->event('delta', ['content' => $delta]);
                    }
                } elseif ($type === 'title') {
                    $title = trim((string) ($event['title'] ?? ''));
                    if ($title !== '' && $emitLocalTitle) {
                        $this->conversations->rename($admin, (string) $conversation->id, $title);
                        yield $this->event('title', ['title' => $title]);
                    }
                } elseif ($type === 'error') {
                    yield $this->errorEvent(
                        (string) ($event['code'] ?? 'harness_error'),
                        (string) ($event['message'] ?? __('admin.ai_workspace.workspace_internal_error')),
                        true,
                    );

                    return;
                } elseif ($type === 'done') {
                    if ($content === '' && is_string($event['content'] ?? null)) {
                        $content = $event['content'];
                    }
                    if ($reasoning === '' && is_string($event['reasoning'] ?? null)) {
                        $reasoning = $event['reasoning'];
                    }
                    if (is_array($event['charts'] ?? null) && $charts === []) {
                        $charts = array_values($event['charts']);
                    }
                    if (is_array($event['download_cards'] ?? null) && $downloadCards === []) {
                        $downloadCards = array_values($event['download_cards']);
                    }
                    if (is_array($event['jobs'] ?? null) && $jobs === []) {
                        $jobs = array_values($event['jobs']);
                    }
                    if (is_array($event['todos'] ?? null) && $todos === []) {
                        $todos = array_values($event['todos']);
                    }
                    if (is_array($event['tool_calls'] ?? null) && $toolCalls === []) {
                        $toolCalls = array_values($event['tool_calls']);
                    }
                    if (is_array($event['related_features'] ?? null) && $relatedFeatures === []) {
                        $relatedFeatures = array_values($event['related_features']);
                    }
                    if (is_array($event['model'] ?? null)) {
                        $finalModel = $event['model'];
                    }

                    $meta = array_filter([
                        'engine' => 'deepseek_harness',
                        'reasoning' => $reasoning !== '' ? $reasoning : null,
                        'tool_calls' => $toolCalls !== [] ? $toolCalls : null,
                        'todos' => $todos !== [] ? $todos : null,
                        'charts' => $charts !== [] ? $charts : null,
                        'download_cards' => $downloadCards !== [] ? $downloadCards : null,
                        'jobs' => $jobs !== [] ? $jobs : null,
                        'related_features' => $relatedFeatures !== [] ? $relatedFeatures : null,
                        'model' => $finalModel,
                    ], static fn (mixed $v): bool => $v !== null);

                    $this->conversations->completeGeneration($conversation, $generationId, $content, $meta);
                    $completed = true;

                    yield $this->event('done', [
                        'conversation_title' => (string) $conversation->fresh()?->title,
                        'reasoning' => $reasoning !== '' ? $reasoning : null,
                        'tool_calls' => $toolCalls,
                        'todos' => $todos,
                        'charts' => $charts,
                        'download_cards' => $downloadCards,
                        'jobs' => $jobs,
                        'related_features' => $relatedFeatures,
                    ]);

                    return;
                }
            }

            if (! $completed) {
                yield $this->errorEvent(
                    'harness_stream_incomplete',
                    __('admin.ai_workspace.workspace_internal_error'),
                    true,
                );
            }
        } catch (Throwable $exception) {
            report(new RuntimeException($this->errorSanitizer->sanitize($exception)));
            yield $this->errorEvent(
                'harness_unavailable',
                __('admin.ai_workspace.workspace_internal_error'),
                $generationId !== null,
            );
        } finally {
            if ($generationId !== null && ! $completed) {
                if (connection_aborted()) {
                    $this->harnessClient->cancel((string) $conversation->id);
                }
                $this->conversations->finishGeneration(
                    $conversation,
                    $generationId,
                    connection_aborted() ? 'cancelled' : 'failed',
                );
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function event(string $name, array $data): StreamedEvent
    {
        return new StreamedEvent(event: $name, data: $data);
    }

    private function errorEvent(string $code, string $message, bool $persisted): StreamedEvent
    {
        return $this->event('error', [
            'code' => $code,
            'message' => $message,
            'persisted' => $persisted,
        ]);
    }
}
