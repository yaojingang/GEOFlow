<?php

namespace App\Support\GeoFlow;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * 任务执行的两条队列通道，以及“哪条通道现在有人消费”的判断。
 *
 * - control：发布到期草稿、站点同步等秒级工作，始终走 `geoflow`；
 * - generation：分钟级的模型生成，优先走独立的 `geoflow-generation`。
 *
 * 旧版 compose 没有 generation-queue 服务。worker 每次轮询都会登记自己监听的队列，
 * 投递前据此选择通道，因此只更新代码、不更新 compose 的部署仍由原有 worker 消费全部任务。
 */
final class TaskQueueLane
{
    public const CONTROL = 'control';

    public const GENERATION = 'generation';

    public const CONTROL_QUEUE = 'geoflow';

    public const GENERATION_QUEUE = 'geoflow-generation';

    /** 登记有效期必须长于 worker 的最长 timeout（930 秒），否则长任务执行期间会被误判为离线。 */
    private const LISTENER_TTL_SECONDS = 1000;

    private const LISTENER_REFRESH_SECONDS = 30;

    /** @var array<string,int> */
    private static array $refreshedAt = [];

    /** 记录当前 worker 监听的队列；同一进程 30 秒内只写一次缓存。 */
    public static function recordListener(string $queues): void
    {
        $now = time();
        if (($now - (self::$refreshedAt[$queues] ?? 0)) < self::LISTENER_REFRESH_SECONDS) {
            return;
        }
        self::$refreshedAt[$queues] = $now;

        $names = self::parse($queues);
        try {
            foreach (array_intersect([self::CONTROL_QUEUE, self::GENERATION_QUEUE], $names) as $queue) {
                Cache::put(self::listenerKey($queue), $names, self::LISTENER_TTL_SECONDS);
            }
        } catch (Throwable $exception) {
            // 登记失败只影响通道选择，不能让缓存抖动终止 worker。
            report($exception);
        }
    }

    public static function queueFor(?string $lane): string
    {
        if ($lane !== self::GENERATION) {
            return self::CONTROL_QUEUE;
        }

        if (is_array(Cache::get(self::listenerKey(self::GENERATION_QUEUE)))) {
            return self::GENERATION_QUEUE;
        }

        // 单 worker 部署按严格优先级消费多个队列。把慢生成放到它的最后一个队列 default，
        // 发布、分发和主题任务最多只等待正在执行的那一次生成。
        $shared = Cache::get(self::listenerKey(self::CONTROL_QUEUE));
        if (is_array($shared) && array_search('default', $shared, true) > array_search(self::CONTROL_QUEUE, $shared, true)) {
            return 'default';
        }

        return self::CONTROL_QUEUE;
    }

    /** 测试与长驻进程重置用。 */
    public static function flushLocalState(): void
    {
        self::$refreshedAt = [];
    }

    private static function listenerKey(string $queue): string
    {
        return 'geoflow:queue-listener:'.$queue;
    }

    /** @return list<string> */
    private static function parse(string $queues): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $queues))));
    }
}
