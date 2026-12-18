<?php

namespace App\Services\AiAgents;

use App\Data\Admin\ProjectScope;
use App\Data\Ai\AiExecutionContext;
use App\Exceptions\AiModelAccessException;
use App\Exceptions\AiModelRuntimeEligibilityException;
use App\Models\Admin;
use App\Models\AiModel;
use App\Services\GeoFlow\AiUsageQuotaService;
use App\Services\GeoFlow\DirectAdminAiExecutionGuard;
use App\Services\GeoFlow\DirectAdminAiModelInvocation;
use App\Services\GeoFlow\DirectAdminAiModelInvocationGateway;
use App\Support\GeoFlow\ApiKeyCrypto;
use App\Support\GeoFlow\OpenAiRuntimeProvider;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Responses\AgentResponse;
use RuntimeException;
use Throwable;

/**
 * 运行单个 AI 智能体：冻结管理员执行身份、构建只读上下文、经统一网关注册模型、
 * 调用结构化智能体、净化输出并记录用量。
 *
 * 安全约束：提示词、模型输出正文与供应商异常正文不得写入日志或异常消息；
 * 未通过结构校验的输出按 invalid_output 处理并记录为 discarded。已发起外部模型
 * 请求但失败或输出无效时仍消耗每日额度，避免绕过 daily_limit。
 */
final class AiAgentRunner
{
    private const INVOCATION_LEASE_SECONDS = 90;

    private const PROVIDER_TIMEOUT_SECONDS = 60;

    private const MAX_RESULT_BYTES = 150000;

    private const INVALID_OUTPUT_ERROR_CODE = 'ai_agent_invalid_output';

    private const MAX_CITATIONS = 10;

    public function __construct(
        private readonly AiAgentCatalog $catalog,
        private readonly AiAgentContextBuilder $contextBuilder,
        private readonly DirectAdminAiExecutionGuard $guard,
        private readonly DirectAdminAiModelInvocationGateway $gateway,
        private readonly ApiKeyCrypto $apiKeyCrypto,
        private readonly AiUsageQuotaService $usageQuota,
        private readonly AiAgentResultValidator $resultValidator,
    ) {}

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $input
     * @return array{
     *     agent:string,
     *     model:array{id:int, name:string},
     *     result:array<string, mixed>,
     *     meta:array{request_id:string, duration_ms:int, evidence_count:int, channel_count:int, truncated:bool}
     * }
     *
     * @throws AuthorizationException
     */
    public function run(Admin $admin, array $definition, array $input, ProjectScope $scope): array
    {
        $key = (string) ($definition['key'] ?? '');
        $canonical = $this->catalog->find($key);
        if ($canonical === null) {
            throw new AiAgentRunException('run_failed', __('ai-agents.errors.run_failed'));
        }
        if (! $this->catalog->allows($admin, $canonical)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $startedAt = hrtime(true);
        $context = $this->guard->freeze(
            $admin,
            'ai_agent',
            (int) $canonical['source_id'],
            AiExecutionContext::CAPABILITY_CHAT,
            requestedModelId: isset($input['ai_model_id']) ? (int) $input['ai_model_id'] : null,
        );

        // 上下文构建失败（知识库无证据、文章/任务越权或不存在）发生在获取模型与用量预占之前，
        // 直接作为业务异常上抛，不记为供应商失败。
        $built = $this->contextBuilder->build($admin, $canonical, $input, $context->requestId, $scope);

        $invocation = null;
        $providerReturned = false;
        $externalAttempted = false;
        $usage = null;

        try {
            $invocation = $this->gateway->acquire($context, self::INVOCATION_LEASE_SECONDS);
            $model = $invocation->model;

            try {
                $provider = $this->resolveProvider($model);
            } catch (Throwable $exception) {
                $invocation->recordProviderFailure();

                throw new AiAgentRunException('model_failed', __('ai-agents.errors.model_failed'), $exception);
            }

            $invocation->beginUsageAttempt(
                $built['prompt'],
                'ai_agent.'.$key,
                'ai_agent',
                'ai_agent',
                (string) $canonical['source_id'],
            );

            $externalAttempted = true;

            try {
                $response = $this->promptAgent($canonical, $built['prompt'], $provider, (string) $model->model_id);
            } catch (AiModelAccessException|AiModelRuntimeEligibilityException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                $invocation->recordProviderFailure();
                $this->consumeQuota($invocation);

                throw new AiAgentRunException('model_failed', __('ai-agents.errors.model_failed'), $exception);
            }

            $providerReturned = true;
            $usage = $response->usage ?? null;

            $this->guard->assertModelCurrent($context, $model);

            $structured = $this->structuredOutput($response);
            if (! is_array($structured)
                || ! $this->hasResultKeys($structured, $canonical)
                || ! $this->resultValidator->isValid($canonical, $structured)
                || ! $this->withinResultByteLimit($structured)) {
                $invocation->recordDiscarded(self::INVALID_OUTPUT_ERROR_CODE, $usage);
                $this->consumeQuota($invocation);

                throw new AiAgentRunException('invalid_output', __('ai-agents.errors.invalid_output'));
            }

            $result = $this->sanitizeResult($key, $structured, $built);
            if (! $this->withinResultByteLimit($result)) {
                $invocation->recordDiscarded(self::INVALID_OUTPUT_ERROR_CODE, $usage);
                $this->consumeQuota($invocation);

                throw new AiAgentRunException('invalid_output', __('ai-agents.errors.invalid_output'));
            }

            $invocation->recordSuccess($usage);

            return [
                'agent' => $key,
                'model' => [
                    'id' => (int) $model->id,
                    'name' => (string) $model->name,
                ],
                'result' => $result,
                'meta' => [
                    'request_id' => $context->requestId,
                    'duration_ms' => $this->durationMs($startedAt),
                    'evidence_count' => (int) $built['evidence_count'],
                    'channel_count' => (int) $built['channel_count'],
                    'truncated' => (bool) $built['truncated'],
                ],
            ];
        } catch (AiModelAccessException|AiModelRuntimeEligibilityException $exception) {
            // 包含模型调用后 assertModelCurrent 触发的撤权；已发起外部请求时保留额度消耗。
            $invocation?->recordRevoked($this->revocationCode($exception), $usage);
            if ($externalAttempted) {
                $this->consumeQuota($invocation);
            }

            throw $exception;
        } catch (AiAgentRunException $exception) {
            // invalid_output / model_failed 已在上面记录用量并结算额度，业务错误原样上抛。
            throw $exception;
        } catch (Throwable $exception) {
            if ($invocation instanceof DirectAdminAiModelInvocation) {
                if ($providerReturned || $externalAttempted) {
                    $invocation->recordDiscarded('ai_agent_run_failed', $usage);
                    if ($externalAttempted) {
                        $this->consumeQuota($invocation);
                    }
                } else {
                    $invocation->recordProviderFailure();
                }
            }

            Log::warning('AI agent run failed safely.', [
                'agent' => $key,
                'error_code' => 'run_failed',
                'exception_type' => $exception::class,
            ]);

            throw $exception;
        } finally {
            $invocation?->close();
        }
    }

    /**
     * 保留预占的每日额度，但不计入成功调用总数；与已失败的模型尝试口径一致。
     */
    private function consumeQuota(?DirectAdminAiModelInvocation $invocation): void
    {
        if (! $invocation instanceof DirectAdminAiModelInvocation) {
            return;
        }

        try {
            $this->usageQuota->recordModelAttempt($invocation->reservation);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function promptAgent(array $definition, string $prompt, string $provider, string $modelId): AgentResponse
    {
        $agentClass = (string) ($definition['agent'] ?? '');
        if ($agentClass === '' || ! is_a($agentClass, Agent::class, true)) {
            throw new RuntimeException('AI agent class is not configured.');
        }

        $agent = new $agentClass;

        return $agent->prompt($prompt, [], $provider, $modelId, self::PROVIDER_TIMEOUT_SECONDS);
    }

    private function resolveProvider(AiModel $model): string
    {
        $providerUrl = OpenAiRuntimeProvider::resolveChatBaseUrl((string) ($model->api_url ?? ''));
        if ($providerUrl === '') {
            throw new RuntimeException('AI 模型 API 地址为空');
        }

        $apiKey = $this->apiKeyCrypto->decrypt((string) ($model->getRawOriginal('api_key') ?? ''));
        if ($apiKey === '') {
            throw new RuntimeException('AI 模型密钥为空');
        }

        $modelId = trim((string) ($model->model_id ?? ''));
        if ($modelId === '') {
            throw new RuntimeException('AI 模型标识为空');
        }

        $driver = OpenAiRuntimeProvider::resolveChatDriver($providerUrl, $modelId);

        return OpenAiRuntimeProvider::registerProvider('ai_agents', $driver, $providerUrl, $apiKey);
    }

    private function structuredOutput(AgentResponse $response): mixed
    {
        return isset($response->structured) ? $response->structured : null;
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $definition
     */
    private function hasResultKeys(array $result, array $definition): bool
    {
        $resultKeys = $definition['result_keys'] ?? [];
        if (! is_array($resultKeys)) {
            return false;
        }

        foreach ($resultKeys as $resultKey) {
            if (! array_key_exists((string) $resultKey, $result)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function withinResultByteLimit(array $result): bool
    {
        try {
            $encoded = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return false;
        }

        return strlen($encoded) <= self::MAX_RESULT_BYTES;
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array{evidence_keys:list<string>, evidence_map:array<string, string>, channels:array<int, string>}  $built
     * @return array<string, mixed>
     */
    private function sanitizeResult(string $key, array $result, array $built): array
    {
        return match ($key) {
            'content-planner', 'fact-checker' => $this->filterEvidenceKeys($result, $built['evidence_keys']),
            'knowledge-qa' => $this->filterCitations($result, $built['evidence_keys'], $built['evidence_map']),
            'distribution-advisor' => $this->sanitizeRecommendations($result, $built['channels']),
            default => $result,
        };
    }

    /**
     * 递归过滤所有 evidence_keys 字段，只保留本次检索真实存在的 K 编号，避免模型编造引用。
     *
     * @param  array<int|string, mixed>  $value
     * @param  list<string>  $allowed
     * @return array<int|string, mixed>
     */
    private function filterEvidenceKeys(array $value, array $allowed): array
    {
        foreach ($value as $name => $item) {
            if ($name === 'evidence_keys') {
                $filtered = [];
                foreach (is_array($item) ? $item : [] as $evidenceKey) {
                    if (is_string($evidenceKey)
                        && in_array($evidenceKey, $allowed, true)
                        && ! in_array($evidenceKey, $filtered, true)) {
                        $filtered[] = $evidenceKey;
                    }
                }
                $value[$name] = $filtered;
            } elseif (is_array($item)) {
                $value[$name] = $this->filterEvidenceKeys($item, $allowed);
            }
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  list<string>  $allowed
     * @param  array<string, string>  $evidenceMap
     * @return array<string, mixed>
     */
    private function filterCitations(array $result, array $allowed, array $evidenceMap): array
    {
        if (! array_key_exists('citations', $result)) {
            return $result;
        }

        $citations = [];
        foreach (is_array($result['citations']) ? $result['citations'] : [] as $citation) {
            if (! is_array($citation)) {
                continue;
            }

            $evidenceKey = $citation['evidence_key'] ?? null;
            if (! is_string($evidenceKey) || ! in_array($evidenceKey, $allowed, true)) {
                continue;
            }

            $quote = $citation['quote'] ?? null;
            if (! is_string($quote)) {
                continue;
            }

            $normalizedQuote = $this->normalizeQuote($quote);
            $source = $evidenceMap[$evidenceKey] ?? '';
            if ($normalizedQuote === '' || $source === '' || ! str_contains($this->normalizeQuote($source), $normalizedQuote)) {
                continue;
            }

            $citations[] = $citation;
            if (count($citations) >= self::MAX_CITATIONS) {
                break;
            }
        }

        $result['citations'] = $citations;

        return $result;
    }

    private function normalizeQuote(string $value): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($value));

        return is_string($normalized) ? $normalized : '';
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<int, string>  $channels
     * @return array<string, mixed>
     */
    private function sanitizeRecommendations(array $result, array $channels): array
    {
        if (! array_key_exists('recommendations', $result)) {
            return $result;
        }

        $recommendations = [];
        foreach (is_array($result['recommendations']) ? $result['recommendations'] : [] as $recommendation) {
            if (! is_array($recommendation)) {
                continue;
            }

            $channelId = $this->channelId($recommendation['channel_id'] ?? null);
            if ($channelId === null || ! array_key_exists($channelId, $channels)) {
                $recommendation['channel_id'] = null;
                $recommendation['channel_name'] = '';
            } else {
                $recommendation['channel_id'] = $channelId;
                $recommendation['channel_name'] = $channels[$channelId];
            }

            $recommendations[] = $recommendation;
        }

        $result['recommendations'] = $recommendations;

        return $result;
    }

    private function channelId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return null;
    }

    private function revocationCode(AiModelAccessException|AiModelRuntimeEligibilityException $exception): string
    {
        return $exception instanceof AiModelAccessException
            ? $exception->getErrorCode()
            : $exception->reason;
    }

    private function durationMs(int $startedAt): int
    {
        return (int) max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000));
    }
}
