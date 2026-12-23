<?php

namespace App\Support\GeoFlow;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Laravel\Ai\Exceptions\RateLimitedException;
use Throwable;

/**
 * 从异常链中识别“供应商要求放慢”的信号：429、529、带 Retry-After 的 503，以及 SDK 对应的限流异常。
 *
 * 这类响应不代表本次生成有问题，不应消耗任务的重试次数。没有 Retry-After 的 503 按服务故障处理。
 */
final readonly class AiProviderThrottleSignal
{
    private const MAX_RETRY_AFTER_SECONDS = 3600;

    private const THROTTLE_STATUSES = [429, 529];

    private function __construct(public ?int $retryAfterSeconds) {}

    public static function fromThrowable(Throwable $exception): ?self
    {
        $throttled = false;
        $current = $exception;

        for ($depth = 0; $depth < 8 && $current instanceof Throwable; $depth++) {
            if ($current instanceof RequestException && $current->response !== null) {
                $status = $current->response->status();
                $retryAfterSeconds = self::parseRetryAfter((string) $current->response->header('Retry-After'));

                return in_array($status, self::THROTTLE_STATUSES, true) || ($status === 503 && $retryAfterSeconds !== null)
                    ? new self($retryAfterSeconds)
                    : null;
            }
            if ($current instanceof RateLimitedException) {
                $throttled = true;
            }

            $current = $current->getPrevious();
        }

        return $throttled ? new self(null) : null;
    }

    /** Retry-After 允许秒数或 HTTP 日期两种格式。 */
    private static function parseRetryAfter(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $seconds = (int) ceil((float) $value);
        } else {
            try {
                $seconds = (int) ceil(now()->diffInSeconds(Carbon::parse($value), false));
            } catch (Throwable) {
                return null;
            }
        }

        return $seconds > 0 ? min(self::MAX_RETRY_AFTER_SECONDS, $seconds) : null;
    }
}
