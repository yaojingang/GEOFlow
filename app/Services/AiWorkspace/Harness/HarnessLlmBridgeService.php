<?php

namespace App\Services\AiWorkspace\Harness;

use App\Exceptions\AiModelAccessException;
use App\Exceptions\PermanentAiProviderException;
use App\Models\Admin;
use App\Models\AiModel;
use App\Services\Admin\AiModelUsageAttemptFactory;
use App\Services\AiWorkspace\AiModelInvocationLock;
use App\Services\AiWorkspace\AiWorkspaceExecutionAccessGuard;
use App\Services\AiWorkspace\AiWorkspaceModelReadiness;
use App\Services\AiWorkspace\AiWorkspaceRuntimeStatus;
use App\Services\GeoFlow\AiUsageQuotaService;
use App\Services\Outbound\SafeOutboundHttpClient;
use App\Support\GeoFlow\AiExecutionErrorSanitizer;
use App\Support\GeoFlow\AiModelFailoverDecider;
use App\Support\GeoFlow\ApiKeyCrypto;
use App\Support\GeoFlow\OpenAiRuntimeProvider;
use Generator;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * DeepSeek Harness <-> GEOFlow 多模型流式代理桥。
 *
 * - 密钥零出 PHP：按管理员权限动态解析候选 AiModel，内存中解密 api_key 并通过 SafeOutboundHttpClient 出站。
 * - 支持 DeepSeek / OpenAI / OpenRouter / 火山方舟 / OpenAI-Compatible（含 reasoning_content 历史回传与 KV Cache 前缀稳定）。
 * - 支持 Google Gemini 原生流式协议转换（functionDeclarations / functionCall / thought）。
 * - 支持非流式降级模型自动合成 StreamChunk 与首包前候选模型自动 Failover。
 */
final readonly class HarnessLlmBridgeService
{
    private const MAX_RESPONSE_BYTES = 16 * 1024 * 1024;

    public function __construct(
        private ApiKeyCrypto $apiKeyCrypto,
        private AiUsageQuotaService $usageQuota,
        private AiWorkspaceModelReadiness $readiness,
        private AiWorkspaceExecutionAccessGuard $executionGuard,
        private AiModelInvocationLock $invocationLocks,
        private AiModelFailoverDecider $failoverDecider,
        private AiExecutionErrorSanitizer $errorSanitizer,
        private AiModelUsageAttemptFactory $usageAttempts,
        private AiWorkspaceRuntimeStatus $runtimeStatus,
        private SafeOutboundHttpClient $outboundHttp,
    ) {}

    /**
     * @param  array<string, mixed>  $requestPayload
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    public function stream(Admin $admin, array $requestPayload): Generator
    {
        if (! $this->runtimeStatus->enabled()) {
            yield [
                'type' => 'finish',
                'reason' => 'error',
                'error' => ['code' => 'RUNTIME_DISABLED', 'message' => 'AI 管家运行时未开启。'],
            ];

            return;
        }

        $requestedModelId = isset($requestPayload['requested_model_id']) && is_numeric($requestPayload['requested_model_id'])
            ? (int) $requestPayload['requested_model_id']
            : null;
        $requestId = trim((string) ($requestPayload['request_id'] ?? '')) ?: ('harness-llm:'.bin2hex(random_bytes(8)));
        $context = $this->executionGuard->directContext($admin, $requestedModelId, $requestId);

        $candidates = $this->executionGuard->resolveCandidates($context);
        if ($candidates->isEmpty()) {
            yield [
                'type' => 'finish',
                'reason' => 'error',
                'error' => ['code' => 'MODEL_UNAVAILABLE', 'message' => '当前没有可用的对话模型。'],
            ];

            return;
        }

        $lastError = '没有可用的对话模型。';

        foreach ($candidates as $candidate) {
            if (! $this->readiness->canAttempt($candidate)) {
                continue;
            }

            $emittedVisible = false;
            $invocationLock = null;
            $reservation = null;

            try {
                $invocationLock = $this->invocationLocks->acquireForInvocation((int) $candidate->getKey());
                [$model, $receipt] = $this->executionGuard->claimModelForCall($context, (int) $candidate->getKey());
                $reservation = $this->usageQuota->reserveModel($model, $context->modelAccessAdminId);

                $baseUrl = OpenAiRuntimeProvider::resolveChatBaseUrl((string) $model->api_url);
                $apiKey = $this->apiKeyCrypto->decrypt((string) $model->getRawOriginal('api_key'));
                $modelId = trim((string) $model->model_id);
                if ($baseUrl === '' || $apiKey === '' || $modelId === '') {
                    throw PermanentAiProviderException::fromProviderFailure(
                        new RuntimeException('ai_model_configuration_invalid'),
                    );
                }

                $driver = OpenAiRuntimeProvider::resolveChatDriver($baseUrl, $modelId);
                $preferPlainText = $this->readiness->prefersPlainTextFallback($model);
                $timeout = max(15, (int) config('ai-workspace.model_total_timeout_seconds', 90));

                yield [
                    'type' => 'meta',
                    'provider' => $driver,
                    'model' => $modelId,
                    'model_record_id' => (int) $model->getKey(),
                ];

                $stream = $driver === 'gemini'
                    ? $this->invokeGemini($baseUrl, $apiKey, $modelId, $requestPayload, $timeout, ! $preferPlainText)
                    : $this->invokeOpenAiCompatible($driver, $baseUrl, $apiKey, $modelId, $requestPayload, $timeout, ! $preferPlainText);

                $finishReason = 'stop';
                foreach ($stream as $chunk) {
                    $this->executionGuard->assertReceiptCurrent($context, $receipt);
                    if (in_array((string) ($chunk['type'] ?? ''), ['text-delta', 'reasoning-delta', 'tool-call-start'], true)) {
                        $emittedVisible = true;
                    }
                    if (($chunk['type'] ?? null) === 'finish') {
                        $finishReason = (string) ($chunk['reason'] ?? 'stop');
                    }
                    yield $chunk;
                }

                $this->executionGuard->assertReceiptCurrent($context, $receipt);
                $this->executionGuard->recordResolvedModel($context, $model);
                $this->usageQuota->recordModelSuccess($reservation);
                $this->readiness->recordRuntimeSuccess($model, ! $preferPlainText);

                if ($finishReason !== 'error') {
                    return;
                }
            } catch (AiModelAccessException $exception) {
                yield [
                    'type' => 'finish',
                    'reason' => 'error',
                    'error' => ['code' => 'AUTHORIZATION_REVOKED', 'message' => '管理员模型授权已变更。'],
                ];

                return;
            } catch (Throwable $exception) {
                $lastError = $this->errorSanitizer->sanitize($exception);
                $isPermanent = $exception instanceof PermanentAiProviderException
                    || $this->failoverDecider->isPermanentProviderFailure($exception);

                if ($emittedVisible || $isPermanent) {
                    yield [
                        'type' => 'finish',
                        'reason' => 'error',
                        'error' => [
                            'code' => $this->classifyErrorCode($exception),
                            'message' => $lastError,
                        ],
                    ];

                    return;
                }
            } finally {
                $this->invocationLocks->release($invocationLock);
                if ($reservation !== null) {
                    $this->usageQuota->recordModelAttempt($reservation);
                }
            }
        }

        yield [
            'type' => 'finish',
            'reason' => 'error',
            'error' => ['code' => 'MODEL_UNAVAILABLE', 'message' => $lastError],
        ];
    }

    /**
     * @param  array<string, mixed>  $requestPayload
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    private function invokeOpenAiCompatible(
        string $driver,
        string $baseUrl,
        string $apiKey,
        string $modelId,
        array $requestPayload,
        int $timeout,
        bool $streaming,
    ): Generator {
        $endpoint = rtrim($baseUrl, '/').'/chat/completions';
        $body = $this->buildOpenAiBody($driver, $modelId, $requestPayload, $streaming);
        $headers = [
            'Authorization' => 'Bearer '.$apiKey,
            'Accept' => $streaming ? 'text/event-stream' : 'application/json',
            'Content-Type' => 'application/json',
        ];
        if (($requestPayload['purpose'] ?? null) === 'compaction') {
            $headers['x-deepseek-harness-compact'] = '1';
        }

        $pending = Http::timeout($timeout)->withHeaders($headers);
        if ($streaming) {
            $pending = $pending->withOptions(['stream' => true]);
        }

        $response = $this->outboundHttp->post($pending, $endpoint, $body, self::MAX_RESPONSE_BYTES);
        if ($response->failed()) {
            throw new RuntimeException($this->formatProviderHttpError($response));
        }

        if (! $streaming) {
            yield from $this->emitOpenAiNonStreamingResponse($response->json() ?? []);

            return;
        }

        yield from $this->parseOpenAiSseStream($response);
    }

    /**
     * @param  array<string, mixed>  $requestPayload
     * @return array<string, mixed>
     */
    private function buildOpenAiBody(string $driver, string $modelId, array $requestPayload, bool $streaming): array
    {
        $messages = [];
        $system = trim((string) ($requestPayload['system'] ?? ''));
        if ($system !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }

        foreach ((array) ($requestPayload['messages'] ?? []) as $message) {
            if (! is_array($message)) {
                continue;
            }
            $converted = $this->convertMessageToOpenAi($message);
            if ($converted !== null) {
                $messages[] = $converted;
            }
        }

        $body = [
            'model' => $modelId,
            'messages' => $messages,
            'stream' => $streaming,
        ];
        if ($streaming) {
            $body['stream_options'] = ['include_usage' => true];
        }

        $tools = $this->convertToolsToOpenAi((array) ($requestPayload['tools'] ?? []));
        if ($tools !== []) {
            $body['tools'] = $tools;
        }

        $maxTokens = $requestPayload['max_tokens'] ?? $requestPayload['maxTokens'] ?? null;
        if (is_int($maxTokens) && $maxTokens > 0) {
            $body['max_tokens'] = $maxTokens;
        }
        if (isset($requestPayload['temperature']) && is_numeric($requestPayload['temperature'])) {
            $body['temperature'] = (float) $requestPayload['temperature'];
        }

        $reasoningEffort = is_string($requestPayload['reasoningEffort'] ?? null)
            ? trim((string) $requestPayload['reasoningEffort'])
            : '';
        if ($driver === 'deepseek') {
            if ($reasoningEffort === 'off' || ($requestPayload['purpose'] ?? null) === 'session-title') {
                $body['thinking'] = ['type' => 'disabled'];
            } elseif (in_array($reasoningEffort, ['low', 'high', 'max'], true)) {
                $body['reasoning_effort'] = $reasoningEffort;
            }
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>|null
     */
    private function convertMessageToOpenAi(array $message): ?array
    {
        $role = (string) ($message['role'] ?? 'user');
        $content = $message['content'] ?? '';

        if ($role === 'tool') {
            return [
                'role' => 'tool',
                'tool_call_id' => (string) ($message['tool_call_id'] ?? $message['toolCallId'] ?? $message['callId'] ?? ''),
                'content' => is_string($content) ? $content : $this->blocksToPlainText((array) $content),
            ];
        }

        if ($role === 'assistant') {
            $textParts = [];
            $reasoningParts = [];
            $toolCalls = [];

            if (is_string($message['reasoning_content'] ?? null) && $message['reasoning_content'] !== '') {
                $reasoningParts[] = (string) $message['reasoning_content'];
            }

            if (is_string($content)) {
                if ($content !== '') {
                    $textParts[] = $content;
                }
            } elseif (is_array($content)) {
                foreach ($content as $block) {
                    if (! is_array($block)) {
                        continue;
                    }
                    $type = (string) ($block['type'] ?? '');
                    if ($type === 'text') {
                        $textParts[] = (string) ($block['text'] ?? '');
                    } elseif ($type === 'reasoning') {
                        $reasoningParts[] = (string) ($block['text'] ?? $block['reasoning'] ?? '');
                    } elseif ($type === 'tool-call') {
                        $args = $block['arguments'] ?? '{}';
                        $toolCalls[] = [
                            'id' => (string) ($block['callId'] ?? $block['id'] ?? ''),
                            'type' => 'function',
                            'function' => [
                                'name' => (string) ($block['name'] ?? ''),
                                'arguments' => is_string($args) ? $args : json_encode($args, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                            ],
                        ];
                    }
                }
            }

            foreach ((array) ($message['tool_calls'] ?? []) as $tc) {
                if (! is_array($tc)) {
                    continue;
                }
                if (isset($tc['function']) && is_array($tc['function'])) {
                    $toolCalls[] = $tc;

                    continue;
                }
                $args = $tc['arguments'] ?? [];
                $toolCalls[] = [
                    'id' => (string) ($tc['id'] ?? $tc['callId'] ?? ''),
                    'type' => 'function',
                    'function' => [
                        'name' => (string) ($tc['name'] ?? ''),
                        'arguments' => is_string($args) ? $args : json_encode($args === [] ? (object) [] : $args, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    ],
                ];
            }

            $out = [
                'role' => 'assistant',
                'content' => implode('', $textParts) !== '' ? implode('', $textParts) : ($toolCalls !== [] ? null : ''),
            ];
            if ($reasoningParts !== []) {
                // DeepSeek thinking mode requires reasoning_content passback on assistant tool-call turns.
                $out['reasoning_content'] = implode('', $reasoningParts);
            }
            if ($toolCalls !== []) {
                $out['tool_calls'] = $toolCalls;
            }

            return $out;
        }

        return [
            'role' => 'user',
            'content' => is_string($content) ? $content : $this->blocksToPlainText((array) $content),
        ];
    }

    /**
     * @param  list<mixed>  $tools
     * @return list<array<string, mixed>>
     */
    private function convertToolsToOpenAi(array $tools): array
    {
        $converted = [];
        foreach ($tools as $tool) {
            if (! is_array($tool) || trim((string) ($tool['name'] ?? '')) === '') {
                continue;
            }
            $converted[] = [
                'type' => 'function',
                'function' => [
                    'name' => (string) $tool['name'],
                    'description' => (string) ($tool['description'] ?? ''),
                    'parameters' => is_array($tool['parameters'] ?? null)
                        ? $tool['parameters']
                        : ['type' => 'object', 'properties' => (object) []],
                ],
            ];
        }

        return $converted;
    }

    /**
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    private function parseOpenAiSseStream(Response $response): Generator
    {
        $psrBody = $response->toPsrResponse()->getBody();
        $buffer = '';
        $openToolCalls = [];
        $finishReason = 'stop';
        $usage = null;

        while (! $psrBody->eof()) {
            $chunk = $psrBody->read(4096);
            if ($chunk === '') {
                continue;
            }
            $buffer .= str_replace("\r\n", "\n", $chunk);

            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $pos));
                $buffer = substr($buffer, $pos + 1);
                if ($line === '' || str_starts_with($line, ':') || ! str_starts_with($line, 'data:')) {
                    continue;
                }

                $data = trim(substr($line, 5));
                if ($data === '[DONE]') {
                    break 2;
                }

                $decoded = json_decode($data, true);
                if (! is_array($decoded)) {
                    continue;
                }

                if (is_array($decoded['usage'] ?? null)) {
                    $usage = $this->normalizeOpenAiUsage($decoded['usage']);
                }

                $choice = $decoded['choices'][0] ?? null;
                if (! is_array($choice)) {
                    continue;
                }

                $delta = is_array($choice['delta'] ?? null) ? $choice['delta'] : [];
                $reasoning = (string) ($delta['reasoning_content'] ?? '');
                if ($reasoning !== '') {
                    yield ['type' => 'reasoning-delta', 'delta' => $reasoning];
                }

                $content = (string) ($delta['content'] ?? '');
                if ($content !== '') {
                    yield ['type' => 'text-delta', 'delta' => $content];
                }

                foreach ((array) ($delta['tool_calls'] ?? []) as $tc) {
                    if (! is_array($tc)) {
                        continue;
                    }
                    $index = (int) ($tc['index'] ?? 0);
                    if (! isset($openToolCalls[$index])) {
                        $callId = (string) ($tc['id'] ?? ('call_'.$index.'_'.bin2hex(random_bytes(4))));
                        $name = (string) ($tc['function']['name'] ?? '');
                        $openToolCalls[$index] = ['callId' => $callId, 'name' => $name];
                        yield [
                            'type' => 'tool-call-start',
                            'callId' => $callId,
                            'name' => $name,
                        ];
                    }
                    $argsDelta = (string) ($tc['function']['arguments'] ?? '');
                    if ($argsDelta !== '') {
                        yield [
                            'type' => 'tool-call-delta',
                            'callId' => $openToolCalls[$index]['callId'],
                            'argumentsDelta' => $argsDelta,
                        ];
                    }
                }

                if (is_string($choice['finish_reason'] ?? null) && $choice['finish_reason'] !== '') {
                    $finishReason = $this->mapOpenAiFinishReason($choice['finish_reason']);
                }
            }
        }

        foreach ($openToolCalls as $tc) {
            yield ['type' => 'tool-call-end', 'callId' => $tc['callId']];
        }
        if ($usage !== null) {
            yield ['type' => 'usage', ...$usage];
        }
        yield ['type' => 'finish', 'reason' => $openToolCalls !== [] ? 'tool-calls' : $finishReason];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    private function emitOpenAiNonStreamingResponse(array $payload): Generator
    {
        $choice = is_array($payload['choices'][0] ?? null) ? $payload['choices'][0] : [];
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];

        $reasoning = (string) ($message['reasoning_content'] ?? '');
        if ($reasoning !== '') {
            yield ['type' => 'reasoning-delta', 'delta' => $reasoning];
        }
        $content = (string) ($message['content'] ?? '');
        if ($content !== '') {
            yield ['type' => 'text-delta', 'delta' => $content];
        }
        $toolCalls = (array) ($message['tool_calls'] ?? []);
        foreach ($toolCalls as $index => $tc) {
            if (! is_array($tc)) {
                continue;
            }
            $callId = (string) ($tc['id'] ?? ('call_'.$index.'_'.bin2hex(random_bytes(4))));
            $name = (string) ($tc['function']['name'] ?? '');
            $args = (string) ($tc['function']['arguments'] ?? '{}');
            yield ['type' => 'tool-call-start', 'callId' => $callId, 'name' => $name];
            yield ['type' => 'tool-call-delta', 'callId' => $callId, 'argumentsDelta' => $args];
            yield ['type' => 'tool-call-end', 'callId' => $callId];
        }
        if (is_array($payload['usage'] ?? null)) {
            yield ['type' => 'usage', ...$this->normalizeOpenAiUsage($payload['usage'])];
        }
        $finishReason = $this->mapOpenAiFinishReason((string) ($choice['finish_reason'] ?? 'stop'));
        yield ['type' => 'finish', 'reason' => $toolCalls !== [] ? 'tool-calls' : $finishReason];
    }

    /**
     * @param  array<string, mixed>  $requestPayload
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    private function invokeGemini(
        string $baseUrl,
        string $apiKey,
        string $modelId,
        array $requestPayload,
        int $timeout,
        bool $streaming,
    ): Generator {
        $action = $streaming ? 'streamGenerateContent?alt=sse' : 'generateContent';
        $endpoint = rtrim($baseUrl, '/').'/models/'.rawurlencode($modelId).':'.$action;

        $contents = [];
        foreach ((array) ($requestPayload['messages'] ?? []) as $message) {
            if (! is_array($message)) {
                continue;
            }
            $role = (string) ($message['role'] ?? 'user');
            if ($role === 'tool') {
                $contents[] = [
                    'role' => 'user',
                    'parts' => [[
                        'functionResponse' => [
                            'name' => (string) ($message['tool_name'] ?? $message['toolName'] ?? 'tool'),
                            'response' => ['result' => is_string($message['content'] ?? '') ? $message['content'] : $this->blocksToPlainText((array) ($message['content'] ?? []))],
                        ],
                    ]],
                ];

                continue;
            }
            $parts = [];
            $content = $message['content'] ?? '';
            if (is_string($content) && $content !== '') {
                $parts[] = ['text' => $content];
            } elseif (is_array($content)) {
                foreach ($content as $block) {
                    if (! is_array($block)) {
                        continue;
                    }
                    if (($block['type'] ?? null) === 'text' && (string) ($block['text'] ?? '') !== '') {
                        $parts[] = ['text' => (string) $block['text']];
                    } elseif (($block['type'] ?? null) === 'tool-call') {
                        $rawArgs = $block['arguments'] ?? '{}';
                        $parsedArgs = is_string($rawArgs) ? (json_decode($rawArgs, true) ?: []) : (array) $rawArgs;
                        $parts[] = [
                            'functionCall' => [
                                'name' => (string) ($block['name'] ?? ''),
                                'args' => $parsedArgs === [] ? (object) [] : $parsedArgs,
                            ],
                        ];
                    }
                }
            }
            if ($role === 'assistant') {
                foreach ((array) ($message['tool_calls'] ?? []) as $tc) {
                    if (! is_array($tc)) {
                        continue;
                    }
                    $rawArgs = $tc['arguments'] ?? [];
                    $parsedArgs = is_string($rawArgs) ? (json_decode($rawArgs, true) ?: []) : (array) $rawArgs;
                    $parts[] = [
                        'functionCall' => [
                            'name' => (string) ($tc['name'] ?? ''),
                            'args' => $parsedArgs === [] ? (object) [] : $parsedArgs,
                        ],
                    ];
                }
            }
            if ($parts !== []) {
                $contents[] = ['role' => $role === 'assistant' ? 'model' : 'user', 'parts' => $parts];
            }
        }

        $body = ['contents' => $contents];
        $system = trim((string) ($requestPayload['system'] ?? ''));
        if ($system !== '') {
            $body['systemInstruction'] = ['parts' => [['text' => $system]]];
        }
        $declarations = [];
        foreach ((array) ($requestPayload['tools'] ?? []) as $tool) {
            if (! is_array($tool) || trim((string) ($tool['name'] ?? '')) === '') {
                continue;
            }
            $declarations[] = [
                'name' => (string) $tool['name'],
                'description' => (string) ($tool['description'] ?? ''),
                'parameters' => is_array($tool['parameters'] ?? null)
                    ? $tool['parameters']
                    : ['type' => 'object', 'properties' => (object) []],
            ];
        }
        if ($declarations !== []) {
            $body['tools'] = [['functionDeclarations' => $declarations]];
        }
        $maxTokens = $requestPayload['max_tokens'] ?? $requestPayload['maxTokens'] ?? null;
        if (is_int($maxTokens) && $maxTokens > 0) {
            $body['generationConfig'] = ['maxOutputTokens' => $maxTokens];
        }

        $pending = Http::timeout($timeout)->withHeaders([
            'x-goog-api-key' => $apiKey,
            'Content-Type' => 'application/json',
        ]);
        if ($streaming) {
            $pending = $pending->withOptions(['stream' => true]);
        }

        $response = $this->outboundHttp->post($pending, $endpoint, $body, self::MAX_RESPONSE_BYTES);
        if ($response->failed()) {
            throw new RuntimeException($this->formatProviderHttpError($response));
        }

        $payloads = $streaming ? $this->collectSseJsonPayloads($response) : [$response->json() ?? []];
        $hasToolCalls = false;
        $usage = null;
        $finishReason = 'stop';

        foreach ($payloads as $decoded) {
            if (! is_array($decoded)) {
                continue;
            }
            if (is_array($decoded['usageMetadata'] ?? null)) {
                $meta = $decoded['usageMetadata'];
                $usage = [
                    'inputTokens' => (int) ($meta['promptTokenCount'] ?? 0),
                    'outputTokens' => (int) ($meta['candidatesTokenCount'] ?? 0),
                    'cacheReadTokens' => (int) ($meta['cachedContentTokenCount'] ?? 0),
                ];
            }
            $candidate = is_array($decoded['candidates'][0] ?? null) ? $decoded['candidates'][0] : [];
            $parts = (array) ($candidate['content']['parts'] ?? []);
            foreach ($parts as $part) {
                if (! is_array($part)) {
                    continue;
                }
                if (($part['thought'] ?? false) === true && is_string($part['text'] ?? null) && $part['text'] !== '') {
                    yield ['type' => 'reasoning-delta', 'delta' => $part['text']];

                    continue;
                }
                if (is_string($part['text'] ?? null) && $part['text'] !== '') {
                    yield ['type' => 'text-delta', 'delta' => $part['text']];
                }
                if (is_array($part['functionCall'] ?? null)) {
                    $hasToolCalls = true;
                    $callId = 'gemini_call_'.bin2hex(random_bytes(5));
                    $name = (string) ($part['functionCall']['name'] ?? '');
                    $args = json_encode($part['functionCall']['args'] ?? (object) [], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    yield ['type' => 'tool-call-start', 'callId' => $callId, 'name' => $name];
                    yield ['type' => 'tool-call-delta', 'callId' => $callId, 'argumentsDelta' => $args];
                    yield ['type' => 'tool-call-end', 'callId' => $callId];
                }
            }
            if (($candidate['finishReason'] ?? null) === 'MAX_TOKENS') {
                $finishReason = 'max-tokens';
            }
        }

        if ($usage !== null) {
            yield ['type' => 'usage', ...$usage];
        }
        yield ['type' => 'finish', 'reason' => $hasToolCalls ? 'tool-calls' : $finishReason];
    }

    /** @return Generator<int, array<string, mixed>, mixed, void> */
    private function collectSseJsonPayloads(Response $response): Generator
    {
        $psrBody = $response->toPsrResponse()->getBody();
        $buffer = '';
        while (! $psrBody->eof()) {
            $chunk = $psrBody->read(4096);
            if ($chunk === '') {
                continue;
            }
            $buffer .= str_replace("\r\n", "\n", $chunk);
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $pos));
                $buffer = substr($buffer, $pos + 1);
                if (! str_starts_with($line, 'data:')) {
                    continue;
                }
                $decoded = json_decode(trim(substr($line, 5)), true);
                if (is_array($decoded)) {
                    yield $decoded;
                }
            }
        }
        $trailing = trim($buffer);
        if (str_starts_with($trailing, 'data:')) {
            $decoded = json_decode(trim(substr($trailing, 5)), true);
            if (is_array($decoded)) {
                yield $decoded;
            }
        }
    }

    /** @param array<string, mixed> $raw @return array{inputTokens: int, outputTokens: int, cacheReadTokens: int} */
    private function normalizeOpenAiUsage(array $raw): array
    {
        $cacheRead = (int) ($raw['prompt_cache_hit_tokens']
            ?? ($raw['prompt_tokens_details']['cached_tokens'] ?? 0));

        return [
            'inputTokens' => max(0, (int) ($raw['prompt_tokens'] ?? 0)),
            'outputTokens' => max(0, (int) ($raw['completion_tokens'] ?? 0)),
            'cacheReadTokens' => max(0, $cacheRead),
        ];
    }

    private function mapOpenAiFinishReason(string $reason): string
    {
        return match ($reason) {
            'tool_calls', 'function_call' => 'tool-calls',
            'length' => 'max-tokens',
            default => 'stop',
        };
    }

    /** @param list<mixed> $blocks */
    private function blocksToPlainText(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            if (is_string($block)) {
                $parts[] = $block;
            } elseif (is_array($block) && isset($block['text']) && is_string($block['text'])) {
                $parts[] = $block['text'];
            }
        }

        return implode("\n", $parts);
    }

    private function formatProviderHttpError(Response $response): string
    {
        $status = $response->status();
        $msg = (string) data_get($response->json(), 'error.message', $response->reason());

        return sprintf('LLM provider HTTP %d: %s', $status, trim($msg) !== '' ? trim($msg) : 'request failed');
    }

    private function classifyErrorCode(Throwable $exception): string
    {
        $message = strtolower($exception->getMessage());
        if (str_contains($message, 'context_length') || str_contains($message, 'maximum context') || str_contains($message, 'too many tokens')) {
            return 'CONTEXT_WINDOW_EXCEEDED';
        }
        if (str_contains($message, '429') || str_contains($message, 'rate limit')) {
            return 'RATE_LIMIT';
        }
        if (str_contains($message, '401') || str_contains($message, '403')) {
            return 'AUTH';
        }

        return 'PROVIDER_ERROR';
    }
}
