<?php

namespace App\Services\GeoFlow;

use App\Exceptions\TaskRunDeferredException;
use App\Jobs\ProcessGeoFlowTaskJob;
use App\Models\AiModel;
use App\Models\Task;
use App\Models\TaskRun;
use App\Support\GeoFlow\TaskQueueLane;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

/**
 * 任务准入调度器：从 task_runs 中挑选“现在就能执行”的记录写入 Redis。
 *
 * task_runs 是排队的事实来源，Redis 只保留已获准入的消息，因此积压再多也不会撑大 Redis，
 * 也不会产生重复消息。生成通道同时遵守三条规则：
 * 1. 全局并发上限；
 * 2. 单模型并发上限，模型冷却或当日额度用尽时不准入；
 * 3. 公平轮转：先选占用名额最少的管理员，再选最久没有被服务的管理员，同一管理员内先到先得。
 */
class TaskRunDispatcher
{
    private const LOCK_KEY = 'geoflow:task-run-dispatch';

    /** 控制通道单次最多投递的记录数，剩余记录由下一次调度继续处理。 */
    private const CONTROL_BATCH = 500;

    /** 使用静态变量：sync 队列会在同一进程内解析出新的调度器实例。 */
    private static bool $dispatching = false;

    private static bool $dispatchAgain = false;

    public function __construct(
        private readonly TaskGenerationThrottle $throttle,
    ) {}

    /**
     * @return int 本次写入队列的记录数
     */
    public function dispatchReady(): int
    {
        // sync 队列会在投递时直接执行任务，并在完成后再次进入这里；改为外层循环处理，避免递归加深。
        if (self::$dispatching) {
            self::$dispatchAgain = true;

            return 0;
        }

        self::$dispatching = true;
        $dispatched = 0;
        try {
            do {
                self::$dispatchAgain = false;
                // 发布通道不计算名额，先完成投递，不受生成名额分配失败的影响。
                foreach ([$this->reserveControlRuns(...), $this->reserveGenerationSlots(...)] as $reserve) {
                    $runs = $reserve();
                    $this->publish($runs);
                    $dispatched += count($runs);
                }
            } while (self::$dispatchAgain);
        } finally {
            self::$dispatching = false;
        }

        return $dispatched;
    }

    /**
     * 在互斥锁内标记准入的记录；消息在锁外写入，避免 Redis 抖动拉长临界区。
     *
     * @return list<TaskRun>
     */
    private function reserveGenerationSlots(): array
    {
        $runs = [];
        try {
            Cache::lock(self::LOCK_KEY, 15)->block(3, function () use (&$runs): void {
                $runs = $this->reserveGenerationRuns();
            });
        } catch (LockTimeoutException) {
            // 其他进程正在分配名额；未被它看到的记录会在下一次完成回调或分钟调度时处理。
        } catch (Throwable $exception) {
            // 释放锁失败时名额已经写入数据库，仍要投递，否则这些记录要等 720 秒才会补投。
            if ($runs === []) {
                throw $exception;
            }
            report($exception);
        }

        return $runs;
    }

    /**
     * 生成 worker 被移除（停用服务或回滚 compose）后，把它的队列中剩余的消息移到仍有 worker 消费的队列。
     *
     * 专题批次、专题生成和企业知识草稿没有各自的补投机制，留在无人消费的队列里会一直停在排队状态。
     * 先写入新队列再删除原消息：中途失败最多重复投递一次，各任务都有领取条件拦住重复执行。
     *
     * @return int 移动的消息数
     */
    public function reclaimAbandonedGenerationMessages(int $limit = 500): int
    {
        $target = TaskQueueLane::queueFor(TaskQueueLane::GENERATION);
        if ($target === TaskQueueLane::GENERATION_QUEUE) {
            return 0;
        }

        $queue = Queue::connection();
        for ($moved = 0; $moved < $limit; $moved++) {
            $message = $queue->pop(TaskQueueLane::GENERATION_QUEUE);
            if ($message === null) {
                break;
            }
            $queue->pushRaw($message->getRawBody(), $target);
            $message->delete();
        }

        return $moved;
    }

    /** @return list<TaskRun> */
    private function reserveControlRuns(): array
    {
        return $this->markDispatched(
            $this->waitingRuns(TaskQueueLane::CONTROL)
                ->orderBy('available_at')
                ->orderBy('id')
                ->limit(self::CONTROL_BATCH)
                ->pluck('id')
                ->all(),
        );
    }

    /** @return list<TaskRun> */
    private function reserveGenerationRuns(): array
    {
        if (! $this->waitingRuns(TaskQueueLane::GENERATION)->exists()) {
            return [];
        }

        $inFlight = TaskRun::query()
            ->where('lane', TaskQueueLane::GENERATION)
            ->where(fn (Builder $query): Builder => $query
                ->where('status', 'running')
                ->orWhere(fn (Builder $pending): Builder => $pending->where('status', 'pending')->whereNotNull('dispatched_at')))
            ->get(['requested_ai_model_id', 'model_access_admin_id']);
        $capacity = max(1, (int) config('geoflow.task_generation.concurrency', 2)) - $inFlight->count();
        if ($capacity <= 0) {
            return [];
        }

        $modelIds = $this->waitingModelIds();
        $unavailable = $this->unavailableModels($modelIds);
        $modelRoom = $this->modelRoom($modelIds, $inFlight, $unavailable);
        $topicFallbacks = $this->topicTasksWithAvailableFallback($unavailable);
        $candidates = $this->candidates($modelRoom, $unavailable, $topicFallbacks, $capacity);
        $adminLoad = $inFlight->countBy(static fn (TaskRun $run): int => (int) $run->model_access_admin_id)->all();
        $lastServed = $this->lastServedAt($candidates->keys()->all());

        $selected = [];
        while ($capacity > 0) {
            $adminId = $candidates
                ->filter(static fn (Collection $runs): bool => $runs->isNotEmpty())
                ->keys()
                ->sortBy([
                    static fn (int $a, int $b): int => ($adminLoad[$a] ?? 0) <=> ($adminLoad[$b] ?? 0),
                    static fn (int $a, int $b): int => ($lastServed[$a] ?? '') <=> ($lastServed[$b] ?? ''),
                    static fn (int $a, int $b): int => $a <=> $b,
                ])
                ->first();
            if ($adminId === null) {
                break;
            }

            $run = $candidates[$adminId]->shift();
            $modelId = (int) $run->requested_ai_model_id;
            // 主模型不可用时，智能切换任务和设置了备用模型的专题任务会改用备用模型，不占主模型的名额。
            $usesFallback = isset($unavailable[$modelId])
                && ($run->model_selection_mode === 'smart_failover' || in_array((int) $run->task_id, $topicFallbacks, true));
            if ($modelId > 0 && ! $usesFallback) {
                if (($modelRoom[$modelId] ?? 0) <= 0) {
                    continue;
                }
                $modelRoom[$modelId]--;
            }

            $selected[] = (int) $run->id;
            $adminLoad[$adminId] = ($adminLoad[$adminId] ?? 0) + 1;
            $capacity--;
        }

        return $this->markDispatched($selected);
    }

    /**
     * 指定模型中，当前处于冷却或当日额度已用尽的部分及其原因。
     *
     * @param  list<int>  $modelIds
     * @return array<int,string>
     */
    private function unavailableModels(array $modelIds): array
    {
        if ($modelIds === []) {
            return [];
        }

        $unavailable = [];
        foreach ($modelIds as $modelId) {
            if ($this->throttle->cooldownSeconds($modelId) > 0) {
                $unavailable[$modelId] = TaskRunDeferredException::RATE_LIMITED;
            }
        }
        $exhausted = AiModel::query()
            ->whereKey($modelIds)
            ->where('daily_limit', '>', 0)
            ->whereColumn('used_today', '>=', 'daily_limit')
            ->whereDate('usage_date', now()->toDateString())
            ->pluck('id');
        foreach ($exhausted as $modelId) {
            $unavailable[(int) $modelId] = TaskRunDeferredException::MODEL_QUOTA;
        }

        return $unavailable;
    }

    /**
     * 主模型正在冷却、但仍有备用模型可用的专题任务。
     *
     * 专题的备用模型保存在 topic_settings 中，只在限流或服务故障时启用；额度用尽不会切换，继续等待。
     *
     * @param  array<int,string>  $unavailable
     * @return list<int>
     */
    private function topicTasksWithAvailableFallback(array $unavailable): array
    {
        $cooling = array_keys($unavailable, TaskRunDeferredException::RATE_LIMITED, true);
        if ($cooling === []) {
            return [];
        }

        $fallbacks = Task::query()
            ->where('content_type', 'topic')
            ->whereIn('id', $this->waitingRuns(TaskQueueLane::GENERATION)->whereIn('requested_ai_model_id', $cooling)->select('task_id'))
            ->get(['id', 'topic_settings'])
            ->mapWithKeys(static fn (Task $task): array => [
                (int) $task->id => array_map('intval', $task->topic_settings['fallback_model_ids'] ?? []),
            ]);
        $unavailableFallbacks = $this->unavailableModels($fallbacks->flatten()->unique()->values()->all());

        return $fallbacks
            ->filter(static fn (array $modelIds): bool => array_diff($modelIds, array_keys($unavailableFallbacks)) !== [])
            ->keys()
            ->all();
    }

    /** @return list<int> */
    private function waitingModelIds(): array
    {
        return $this->waitingRuns(TaskQueueLane::GENERATION)
            ->whereNotNull('requested_ai_model_id')
            ->distinct()
            ->pluck('requested_ai_model_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * 计算每个等待中模型的剩余名额；不可用时为 0。
     *
     * @param  list<int>  $modelIds
     * @param  Collection<int, TaskRun>  $inFlight
     * @param  array<int,string>  $unavailable
     * @return array<int,int>
     */
    private function modelRoom(array $modelIds, Collection $inFlight, array $unavailable): array
    {
        $used = $inFlight->countBy(static fn (TaskRun $run): int => (int) $run->requested_ai_model_id);
        $room = [];
        foreach ($modelIds as $modelId) {
            $room[$modelId] = isset($unavailable[$modelId])
                ? 0
                : max(0, $this->throttle->allowedConcurrency($modelId) - (int) $used->get($modelId, 0));
        }

        return $room;
    }

    /**
     * 为因模型冷却或额度用尽而等待的记录写入原因，供任务页展示；恢复后清除。每分钟调用一次。
     */
    public function annotateWaiting(): void
    {
        $byReason = [];
        foreach ($this->unavailableModels($this->waitingModelIds()) as $modelId => $reason) {
            $byReason[$reason][] = $modelId;
        }

        foreach ($byReason as $reason => $modelIds) {
            $this->waitingRuns(TaskQueueLane::GENERATION)
                ->whereIn('requested_ai_model_id', $modelIds)
                ->where(static fn (Builder $query): Builder => $query->whereNull('wait_reason')->orWhere('wait_reason', '!=', $reason))
                ->update(['wait_reason' => $reason]);
        }
        $this->waitingRuns(TaskQueueLane::GENERATION)
            ->whereNotNull('wait_reason')
            ->whereNotIn('requested_ai_model_id', array_merge([], ...array_values($byReason)))
            ->update(['wait_reason' => null]);
    }

    /**
     * 模型配置被修改后清除限流状态，并让因失败而冷却的任务在下一次调度时重试。
     */
    public function modelConfigurationChanged(AiModel $model): void
    {
        if (! $model->wasChanged(['api_key', 'api_url', 'model_id', 'version', 'status', 'max_tokens', 'daily_limit'])) {
            return;
        }

        $modelId = (int) $model->getKey();
        DB::afterCommit(function () use ($modelId): void {
            $this->throttle->forget($modelId);
            // last_error_at 在执行成功后清空，不为空表示最近一次执行失败。
            Task::query()
                ->where('status', 'active')
                ->whereNotNull('last_error_at')
                ->where('next_run_at', '>', now())
                ->where(static fn (Builder $query): Builder => $query
                    ->where('ai_model_id', $modelId)
                    ->orWhere('model_selection_mode', 'smart_failover'))
                ->update(['next_run_at' => now()]);
        });
    }

    /**
     * 按管理员分组取出候选记录。窗口函数保证每位管理员都有代表，积压最多的一方不会占满候选集。
     *
     * @param  array<int,int>  $modelRoom
     * @param  array<int,string>  $unavailable
     * @param  list<int>  $topicFallbacks
     * @return Collection<int, Collection<int, TaskRun>>
     */
    private function candidates(array $modelRoom, array $unavailable, array $topicFallbacks, int $capacity): Collection
    {
        $saturated = array_keys(array_filter($modelRoom, static fn (int $room): bool => $room <= 0));
        $ranked = $this->waitingRuns(TaskQueueLane::GENERATION, 'task_runs.')
            ->join('tasks', 'tasks.id', '=', 'task_runs.task_id')
            ->when($saturated !== [], static fn (Builder $query): Builder => $query->where(
                static fn (Builder $model): Builder => $model
                    ->whereNull('task_runs.requested_ai_model_id')
                    ->orWhereNotIn('task_runs.requested_ai_model_id', $saturated)
                    ->orWhereIn('task_runs.task_id', $topicFallbacks)
                    ->orWhere(static fn (Builder $fallback): Builder => $fallback
                        ->where('tasks.model_selection_mode', 'smart_failover')
                        ->whereIn('task_runs.requested_ai_model_id', array_keys($unavailable))),
            ))
            ->select(['task_runs.id', 'task_runs.task_id', 'task_runs.available_at', 'task_runs.requested_ai_model_id', 'task_runs.model_access_admin_id', 'tasks.model_selection_mode'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY COALESCE(task_runs.model_access_admin_id, 0) ORDER BY task_runs.available_at, task_runs.id) AS admin_position');

        return TaskRun::query()
            ->fromSub($ranked, 'task_runs')
            // 多取一些，供选取过程中某个模型名额用完时跳过。
            ->where('admin_position', '<=', $capacity * 4)
            ->orderBy('admin_position')
            ->get()
            ->groupBy(static fn (TaskRun $run): int => (int) $run->model_access_admin_id);
    }

    /**
     * 最近一天内各管理员最后一次开始生成的时间；没有记录的管理员优先。
     *
     * @param  list<int>  $adminIds
     * @return array<int,string>
     */
    private function lastServedAt(array $adminIds): array
    {
        if (count($adminIds) < 2) {
            return [];
        }

        return DB::table('task_runs')
            ->where('lane', TaskQueueLane::GENERATION)
            ->whereIn('model_access_admin_id', $adminIds)
            ->where('started_at', '>=', now()->subDay())
            ->groupBy('model_access_admin_id')
            ->selectRaw('model_access_admin_id, MAX(started_at) AS last_started_at')
            ->pluck('last_started_at', 'model_access_admin_id')
            ->map(static fn (mixed $value): string => (string) $value)
            ->all();
    }

    private function waitingRuns(string $lane, string $prefix = ''): Builder
    {
        return TaskRun::query()
            ->where($prefix.'status', 'pending')
            ->where($prefix.'lane', $lane)
            ->whereNull($prefix.'dispatched_at')
            ->where($prefix.'available_at', '<=', now());
    }

    /**
     * @param  list<int>  $runIds
     * @return list<TaskRun>
     */
    private function markDispatched(array $runIds): array
    {
        if ($runIds === []) {
            return [];
        }

        // 缓存锁保证名额计算准确；行锁保证同一条记录即使在锁失效时也只会被标记一次。
        // 正被取消、领取或恢复的记录直接跳过，不等待，避免与 Task -> TaskRun 的加锁顺序形成死锁。
        return DB::transaction(static function () use ($runIds): array {
            $runs = TaskRun::query()
                ->whereKey($runIds)
                ->where('status', 'pending')
                ->whereNull('dispatched_at')
                ->orderBy('available_at')
                ->orderBy('id')
                ->lock('for update skip locked')
                ->get(['id', 'lane', 'available_at']);
            TaskRun::query()
                ->whereKey($runs->modelKeys())
                ->update(['dispatched_at' => now(), 'wait_reason' => null]);

            return $runs->all();
        });
    }

    /**
     * @param  list<TaskRun>  $runs
     */
    private function publish(array $runs): void
    {
        foreach ($runs as $index => $run) {
            try {
                // dispatch() 返回的对象在析构时才写入队列，赋值为 null 使异常在 try 内抛出。
                $pending = ProcessGeoFlowTaskJob::dispatch((int) $run->id, (string) Str::uuid())
                    ->onQueue(TaskQueueLane::queueFor($run->lane))
                    ->delay($run->available_at);
                $pending = null;
            } catch (Throwable $exception) {
                // 尚未写入队列的记录退回等待状态，由下一次调度重新投递。
                TaskRun::query()
                    ->whereKey(array_map(static fn (TaskRun $left): int => (int) $left->id, array_slice($runs, $index)))
                    ->where('status', 'pending')
                    ->update(['dispatched_at' => null]);

                throw $exception;
            }
        }
    }
}
