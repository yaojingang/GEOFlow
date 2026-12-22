<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * 执行条件暂时不满足（限流、额度用尽、标题被占用），应释放 worker 并稍后重试，不消耗重试次数。
 */
final class TaskRunDeferredException extends RuntimeException
{
    public const RATE_LIMITED = 'model_rate_limited';

    public const MODEL_QUOTA = 'model_quota';

    public const TITLE_BUSY = 'title_busy';

    public function __construct(
        public readonly string $reason,
        public readonly int $delaySeconds,
        ?Throwable $previous = null,
    ) {
        parent::__construct($previous?->getMessage() ?? $reason, 0, $previous);
    }
}
