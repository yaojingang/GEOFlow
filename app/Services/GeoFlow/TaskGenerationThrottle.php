<?php

namespace App\Services\GeoFlow;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * 单个 AI 模型的生成并发控制，状态放在共享缓存中，对全部 worker 生效。
 *
 * - 收到限流：并发减半并进入冷却，冷却时间优先采用供应商的 Retry-After，否则指数增长并加抖动；
 * - 连续故障：达到阈值后熔断，冷却后只放行降低后的并发进行试探；
 * - 持续成功：每完成一轮当前并发数的调用，允许并发加一；刚被限流的并发数在 10 分钟内不再尝试，
 *   使并发稳定在供应商允许的水平，而不是反复触发限流和冷却。
 *
 * 缓存不可用时按配置上限放行：节流是保护手段，不能反过来阻断生成。
 */
final class TaskGenerationThrottle
{
    private const THROTTLE_BASE_SECONDS = 15;

    private const FAILURE_BASE_SECONDS = 60;

    private const FAILURE_THRESHOLD = 5;

    /** 冷却结束后只放行降低后的并发试探，代价很小；上限过长会让供应商恢复后仍空等。 */
    private const MAX_COOLDOWN_SECONDS = 300;

    private const CEILING_SECONDS = 600;

    private const STATE_TTL_SECONDS = 7200;

    /** 当前允许的并发数；冷却期间为 0。 */
    public function allowedConcurrency(int $modelId): int
    {
        if ($this->cooldownSeconds($modelId) > 0) {
            return 0;
        }

        return $this->allowed($this->state($modelId));
    }

    public function cooldownSeconds(int $modelId): int
    {
        return max(0, (int) ($this->state($modelId)['cooldown_until'] ?? 0) - now()->getTimestamp());
    }

    /**
     * 正在冷却的模型排到最后，其余顺序不变。
     *
     * @param  list<int>  $modelIds
     * @return list<int>
     */
    public function availableFirst(array $modelIds): array
    {
        $cooling = [];
        foreach ($modelIds as $modelId) {
            $cooling[$modelId] = $this->cooldownSeconds($modelId) > 0;
        }
        usort($modelIds, static fn (int $a, int $b): int => $cooling[$a] <=> $cooling[$b]);

        return $modelIds;
    }

    /** @return int 建议的等待秒数 */
    public function recordThrottled(int $modelId, ?int $retryAfterSeconds = null): int
    {
        $this->mutate($modelId, function (array $state) use ($retryAfterSeconds): array {
            return $this->open($state, self::THROTTLE_BASE_SECONDS, $retryAfterSeconds, rateLimited: true);
        });

        // 缓存写入失败时仍要给出合理的等待时间，不能让调用方立即重试。
        return max($retryAfterSeconds ?? self::THROTTLE_BASE_SECONDS, $this->cooldownSeconds($modelId));
    }

    /** 记录 5xx、连接失败、超时等供应商故障；连续达到阈值才熔断。 */
    public function recordProviderFailure(int $modelId): void
    {
        $this->mutate($modelId, function (array $state): array {
            $state['failures'] = (int) ($state['failures'] ?? 0) + 1;

            return $state['failures'] >= self::FAILURE_THRESHOLD
                ? $this->open($state, self::FAILURE_BASE_SECONDS, null)
                : $state;
        });
    }

    public function recordSuccess(int $modelId): void
    {
        if ($this->state($modelId) === []) {
            return;
        }

        $this->mutate($modelId, function (array $state): array {
            // 冷却前已发出的请求可能随后成功，不能因此提前结束冷却。
            if ((int) ($state['cooldown_until'] ?? 0) > now()->getTimestamp()) {
                return $state;
            }

            $allowed = $this->allowed($state);
            $successes = (int) ($state['successes'] ?? 0) + 1;
            $strikes = (int) ($state['strikes'] ?? 0);
            if ($successes >= $allowed) {
                $allowed = max($allowed, min($allowed + 1, $this->ceiling($state)));
                $successes = 0;
                $strikes = max(0, $strikes - 1);
            }

            // 已恢复到配置上限，删除状态即回到默认行为。
            return $allowed >= $this->limit()
                ? []
                : [
                    'allowed' => $allowed,
                    'successes' => $successes,
                    'strikes' => $strikes,
                    'failures' => 0,
                    ...$this->ceilingState($state),
                ];
        });
    }

    /** 模型的密钥、地址或状态被修改后，之前的限流和故障记录不再适用。 */
    public function forget(int $modelId): void
    {
        $this->mutate($modelId, static fn (array $state): array => []);
    }

    /**
     * @param  array<string,int>  $state
     * @return array<string,int>
     */
    private function open(array $state, int $baseSeconds, ?int $retryAfterSeconds, bool $rateLimited = false): array
    {
        $now = now()->getTimestamp();
        $cooldownUntil = (int) ($state['cooldown_until'] ?? 0);

        // 同一批并发请求会几乎同时收到限流，只按一次处罚，避免冷却时间被并发数放大。
        if ($cooldownUntil > $now) {
            $state['cooldown_until'] = max($cooldownUntil, $now + (int) $retryAfterSeconds);

            return $state;
        }

        $strikes = min(10, (int) ($state['strikes'] ?? 0) + 1);
        $allowed = $this->allowed($state);
        $delay = $retryAfterSeconds ?? min(self::MAX_COOLDOWN_SECONDS, $baseSeconds * (2 ** ($strikes - 1)));

        return [
            'allowed' => max(1, intdiv($allowed, 2)),
            'successes' => 0,
            'strikes' => $strikes,
            'failures' => 0,
            'cooldown_until' => $now + $delay + random_int(0, max(1, intdiv($delay, 4))),
            ...($rateLimited
                ? ['ceiling' => max(1, $allowed - 1), 'ceiling_until' => $now + $delay + self::CEILING_SECONDS]
                : $this->ceilingState($state)),
        ];
    }

    /** @param array<string,int> $state */
    private function ceiling(array $state): int
    {
        return $this->ceilingState($state)['ceiling'] ?? $this->limit();
    }

    /**
     * 仍在有效期内的并发上限。
     *
     * @param  array<string,int>  $state
     * @return array{ceiling?:int,ceiling_until?:int}
     */
    private function ceilingState(array $state): array
    {
        return (int) ($state['ceiling_until'] ?? 0) > now()->getTimestamp()
            ? ['ceiling' => (int) $state['ceiling'], 'ceiling_until' => (int) $state['ceiling_until']]
            : [];
    }

    /** @param array<string,int> $state */
    private function allowed(array $state): int
    {
        return max(1, min($this->limit(), (int) ($state['allowed'] ?? $this->limit())));
    }

    private function limit(): int
    {
        return max(1, (int) config('geoflow.task_generation.model_concurrency', 2));
    }

    /** @return array<string,int> */
    private function state(int $modelId): array
    {
        try {
            $state = Cache::get($this->key($modelId));
        } catch (\Throwable) {
            return [];
        }

        return is_array($state) ? $state : [];
    }

    /** @param callable(array<string,int>):array<string,int> $callback */
    private function mutate(int $modelId, callable $callback): void
    {
        $key = $this->key($modelId);
        try {
            Cache::lock($key.':lock', 5)->block(2, function () use ($key, $modelId, $callback): void {
                $state = $callback($this->state($modelId));
                $state === [] ? Cache::forget($key) : Cache::put($key, $state, self::STATE_TTL_SECONDS);
            });
        } catch (LockTimeoutException) {
            // 其他 worker 正在写入同一模型的状态，本次样本可以丢弃。
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    private function key(int $modelId): string
    {
        return 'geoflow:task-generation:model:'.$modelId;
    }
}
