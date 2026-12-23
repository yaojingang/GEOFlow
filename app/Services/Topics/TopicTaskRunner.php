<?php

namespace App\Services\Topics;

use App\Data\Ai\AiExecutionContext;
use App\Models\Task;

/** Routes topic execution and readiness through the authoritative topic task service. */
final class TopicTaskRunner
{
    public function __construct(private readonly TopicTaskService $tasks) {}

    /** @return array<string,mixed> */
    public function readiness(Task $task): array
    {
        return $this->tasks->readiness($task);
    }

    /**
     * @param  bool  $publishOnly  只发布到期专题；没有到期内容时直接结束，不生成
     * @return array<string,mixed>
     */
    public function execute(Task $task, ?AiExecutionContext $context, bool $publishOnly = false): array
    {
        return $this->tasks->execute($task, $context, $publishOnly);
    }
}
