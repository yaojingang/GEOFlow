<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Services\AiWorkspace\Harness\AdminCapabilityGateway;
use App\Services\AiWorkspace\Harness\AiButlerInteractionService;
use App\Services\AiWorkspace\Harness\AiButlerReadOnlyBindings;
use App\Services\AiWorkspace\Harness\AiButlerSessionStore;
use App\Services\AiWorkspace\Harness\HarnessActorResolver;
use App\Services\AiWorkspace\Harness\HarnessLlmBridgeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * DeepSeek Harness 内部回连网关（仅允许通过 HMAC-SHA256 签名中间件访问）。
 *
 * 所有路由挂载在 `/internal/ai-harness/*`（路由名前缀 `internal.ai-harness.`），
 * 不属于外部 `admin.*` 管理面路由。
 */
final class HarnessInternalController extends Controller
{
    public function __construct(
        private readonly AiButlerSessionStore $sessionStore,
        private readonly HarnessActorResolver $actorResolver,
        private readonly HarnessLlmBridgeService $llmBridge,
        private readonly AdminCapabilityGateway $capabilityGateway,
        private readonly AiButlerReadOnlyBindings $readOnlyBindings,
        private readonly AiButlerInteractionService $interactions,
    ) {}

    public function listSessions(Request $request): JsonResponse
    {
        $adminId = $request->query('admin_id');
        $limit = max(1, min(200, (int) $request->query('limit', 50)));

        $headers = $this->sessionStore->listHeaders(
            is_numeric($adminId) ? (int) $adminId : null,
            $limit,
        );

        return response()->json([
            'ok' => true,
            'sessions' => $headers,
        ]);
    }

    public function loadSession(Request $request, string $conversationId): JsonResponse
    {
        $fromSeq = $request->query('from_seq');
        try {
            $loaded = is_numeric($fromSeq)
                ? $this->sessionStore->loadStoredFrom($conversationId, (int) $fromSeq)
                : $this->sessionStore->loadStored($conversationId);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        if ($loaded === null) {
            return response()->json([
                'ok' => true,
                'found' => false,
                'session' => null,
            ]);
        }

        return response()->json([
            'ok' => true,
            'found' => true,
            'session' => $loaded,
        ]);
    }

    public function readRevision(string $conversationId): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'revision' => $this->sessionStore->readStoredRevision($conversationId),
        ]);
    }

    public function appendEvents(Request $request, string $conversationId): JsonResponse
    {
        $payload = $request->validate([
            'meta' => ['required', 'array'],
            'events' => ['required', 'array'],
            'admin_id' => ['nullable', 'integer', 'min:1'],
            'harness_boot_id' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $result = $this->sessionStore->appendBatch(
                $conversationId,
                $payload['meta'],
                $payload['events'],
                isset($payload['admin_id']) ? (int) $payload['admin_id'] : null,
                isset($payload['harness_boot_id']) ? (string) $payload['harness_boot_id'] : null,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 409);
        }

        return response()->json([
            'ok' => true,
            'revision' => $result['revision'],
            'last_seq' => $result['last_seq'],
        ]);
    }

    public function repairSession(Request $request, string $conversationId): JsonResponse
    {
        $payload = $request->validate([
            'meta' => ['required', 'array'],
            'torn_from_seq' => ['nullable', 'integer', 'min:0'],
            'closers' => ['nullable', 'array'],
            'admin_id' => ['nullable', 'integer', 'min:1'],
            'harness_boot_id' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $result = $this->sessionStore->commitRepair(
                $conversationId,
                $payload['meta'],
                isset($payload['torn_from_seq']) ? (int) $payload['torn_from_seq'] : null,
                is_array($payload['closers'] ?? null) ? $payload['closers'] : [],
                isset($payload['admin_id']) ? (int) $payload['admin_id'] : null,
                isset($payload['harness_boot_id']) ? (string) $payload['harness_boot_id'] : null,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'revision' => $result['revision'],
            'last_seq' => $result['last_seq'],
        ]);
    }

    public function streamLlm(Request $request): StreamedResponse|JsonResponse
    {
        $payload = $request->validate([
            'actor' => ['required', 'array'],
            'actor.admin_id' => ['required', 'integer', 'min:1'],
            'actor.auth_version' => ['required', 'integer', 'min:1'],
            'actor.active_project_id' => ['nullable'],
            'conversation_id' => ['nullable', 'string', 'max:64'],
            'requested_model_id' => ['nullable', 'integer', 'min:1'],
            'request_id' => ['nullable', 'string', 'max:128'],
            'system' => ['nullable', 'string'],
            'messages' => ['required', 'array'],
            'tools' => ['nullable', 'array'],
            'max_tokens' => ['nullable', 'integer', 'min:1', 'max:32768'],
            'temperature' => ['nullable', 'numeric', 'min:0', 'max:2'],
        ]);

        try {
            $resolved = $this->actorResolver->resolve(
                $payload['actor'],
                isset($payload['conversation_id']) ? (string) $payload['conversation_id'] : null,
            );
        } catch (AuthorizationException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 403);
        } catch (HttpException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }

        $admin = $resolved['admin'];

        return response()->stream(function () use ($admin, $payload): void {
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }

            try {
                foreach ($this->llmBridge->stream($admin, $payload) as $chunk) {
                    echo 'data: '.json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    flush();
                }
            } catch (Throwable $e) {
                $errorChunk = [
                    'type' => 'finish',
                    'reason' => 'error',
                    'error' => [
                        'code' => 'BRIDGE_EXCEPTION',
                        'message' => $e->getMessage(),
                    ],
                ];
                echo 'data: '.json_encode($errorChunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-store, private',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function invokeCapability(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'actor' => ['required', 'array'],
            'actor.admin_id' => ['required', 'integer', 'min:1'],
            'actor.auth_version' => ['required', 'integer', 'min:1'],
            'actor.active_project_id' => ['nullable'],
            'conversation_id' => ['nullable', 'string', 'max:64'],
            'tool' => ['required', 'string', 'max:64'],
            'action' => ['required', 'string', 'max:64'],
            'arguments' => ['nullable', 'array'],
        ]);

        try {
            $conversationId = isset($payload['conversation_id']) ? (string) $payload['conversation_id'] : null;
            $resolved = $this->actorResolver->resolve($payload['actor'], $conversationId);
            $result = $this->capabilityGateway->invoke(
                $resolved['admin'],
                $resolved['project_scope'],
                (string) $payload['tool'],
                (string) $payload['action'],
                is_array($payload['arguments'] ?? null) ? $payload['arguments'] : [],
                $conversationId,
            );
        } catch (AuthorizationException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (HttpException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }

        return response()->json($result);
    }

    public function readSandboxBinding(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'actor' => ['required', 'array'],
            'actor.admin_id' => ['required', 'integer', 'min:1'],
            'actor.auth_version' => ['required', 'integer', 'min:1'],
            'actor.active_project_id' => ['nullable'],
            'conversation_id' => ['nullable', 'string', 'max:64'],
            'binding' => ['required', 'string', 'max:64'],
            'args' => ['nullable', 'array'],
        ]);

        try {
            $conversationId = isset($payload['conversation_id']) ? (string) $payload['conversation_id'] : null;
            $resolved = $this->actorResolver->resolve($payload['actor'], $conversationId);
            $data = $this->readOnlyBindings->call(
                $resolved['admin'],
                $resolved['project_scope'],
                (string) $payload['binding'],
                is_array($payload['args'] ?? null) ? $payload['args'] : [],
            );
        } catch (AuthorizationException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (HttpException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }

        return response()->json([
            'ok' => true,
            'binding' => (string) $payload['binding'],
            'data' => $data,
        ]);
    }

    public function createInteraction(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'actor' => ['required', 'array'],
            'actor.admin_id' => ['required', 'integer', 'min:1'],
            'actor.auth_version' => ['required', 'integer', 'min:1'],
            'actor.active_project_id' => ['nullable'],
            'conversation_id' => ['required', 'string', 'max:64'],
            'harness_boot_id' => ['nullable', 'string', 'max:64'],
            'kind' => ['required', 'string', 'in:question,plan_review,approval,protected_action'],
            'title' => ['required', 'string', 'max:255'],
            'summary' => ['nullable', 'string'],
            'tool_name' => ['nullable', 'string', 'max:64'],
            'action_name' => ['nullable', 'string', 'max:64'],
            'payload' => ['required', 'array'],
            'target_digest' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $resolved = $this->actorResolver->resolve($payload['actor'], (string) $payload['conversation_id']);
            $interaction = $this->interactions->createPending(
                (string) $payload['conversation_id'],
                (int) $resolved['admin']->getKey(),
                (string) $payload['kind'],
                (string) $payload['title'],
                $payload['payload'],
                isset($payload['harness_boot_id']) ? (string) $payload['harness_boot_id'] : null,
                isset($payload['tool_name']) ? (string) $payload['tool_name'] : null,
                isset($payload['action_name']) ? (string) $payload['action_name'] : null,
                isset($payload['summary']) ? (string) $payload['summary'] : null,
                isset($payload['target_digest']) ? (string) $payload['target_digest'] : null,
            );
        } catch (AuthorizationException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (HttpException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], $e->getStatusCode());
        }

        return response()->json([
            'ok' => true,
            'interaction' => [
                'id' => (string) $interaction->id,
                'kind' => (string) $interaction->kind,
                'title' => (string) $interaction->title,
                'summary' => $interaction->summary,
                'tool_name' => $interaction->tool_name,
                'action_name' => $interaction->action_name,
                'payload' => $interaction->payload ?? [],
                'expires_at' => $interaction->expires_at?->toIso8601String(),
            ],
        ], 201);
    }
}
