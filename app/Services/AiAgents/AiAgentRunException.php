<?php

namespace App\Services\AiAgents;

use RuntimeException;
use Throwable;

/**
 * 智能体运行期间可安全暴露给调用方的业务错误。
 *
 * errorCode 与各语言包 ai-agents.php 的 errors.* 键保持一致，消息只包含本地化文案，
 * 不携带提示词、模型输出或供应商异常正文。
 */
final class AiAgentRunException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
