<?php

namespace Tests\Feature;

use App\Exceptions\TaskRunDeferredException;
use App\Jobs\ProcessGeoFlowTaskJob;
use App\Models\Task;
use App\Models\TaskRun;
use App\Services\GeoFlow\JobQueueService;
use App\Services\GeoFlow\TaskGenerationThrottle;
use App\Services\GeoFlow\TaskMonitoringQueryService;
use App\Services\GeoFlow\TaskRunDispatcher;
use App\Support\GeoFlow\TaskQueueLane;
use Closure;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\Support\BuildsTaskExecutions;
use Tests\TestCase;

class TaskRunDispatcherTest extends TestCase
{
    use BuildsTaskExecutions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Cache::flush();
        TaskQueueLane::flushLocalState();
        config()->set('geoflow.task_generation.concurrency', 2);
        config()->set('geoflow.task_generation.model_concurrency', 2);
    }

    public function test_generation_runs_beyond_the_limit_wait_in_the_database_and_follow_when_a_slot_frees(): void
    {
        $admin = $this->executionAdmin('limit-admin');
        $model = $this->chatModel($admin, 'limit-model');
        $queue = app(JobQueueService::class);
        $runIds = [];
        foreach (range(1, 4) as $index) {
            $runIds[] = (int) $queue->enqueueTaskJob((int) $this->articleTask($admin, $model, 'Limit '.$index)->id);
        }

        $this->assertSame(array_slice($runIds, 0, 2), $this->pushedRunIds());
        $this->assertNull($this->taskRun($runIds[2])->dispatched_at);
        $this->assertStringContainsString('等待生成名额', $this->explanation($runIds[2]));

        $queue->claimPendingJobById($runIds[0], 'worker');
        $run = $this->taskRun($runIds[0]);
        $queue->completeJob($runIds[0], (int) $run->task_id, null, 10, ['action' => 'noop'], executionLeaseToken: $run->execution_lease_token);

        $this->assertSame(array_slice($runIds, 0, 3), $this->pushedRunIds());
    }

    public function test_publishing_is_dispatched_while_every_generation_slot_is_taken(): void
    {
        config()->set('geoflow.task_generation.concurrency', 1);
        $admin = $this->executionAdmin('lane-admin');
        $model = $this->chatModel($admin, 'lane-model');
        $queue = app(JobQueueService::class);
        $task = $this->articleTask($admin, $model, 'Lane task');

        $generation = $queue->enqueueTaskJob((int) $task->id);
        $publish = $queue->enqueueTaskJob((int) $task->id, JobQueueService::JOB_TYPE_PUBLISH);

        $this->assertSame([$generation, $publish], $this->pushedRunIds());
        $this->assertSame(TaskQueueLane::GENERATION, $this->taskRun($generation)->lane);
        $this->assertSame(TaskQueueLane::CONTROL, $this->taskRun($publish)->lane);
        $this->assertNull($queue->enqueueTaskJob((int) $task->id));
        $this->assertNull($queue->enqueueTaskJob((int) $task->id, JobQueueService::JOB_TYPE_PUBLISH));
    }

    public function test_model_limit_leaves_room_for_other_models(): void
    {
        config()->set('geoflow.task_generation.concurrency', 4);
        config()->set('geoflow.task_generation.model_concurrency', 1);
        $admin = $this->executionAdmin('model-admin');
        $busy = $this->chatModel($admin, 'busy-model');
        $other = $this->chatModel($admin, 'other-model');
        $runs = $this->enqueueTogether([
            $this->articleTask($admin, $busy, 'Busy 1'),
            $this->articleTask($admin, $busy, 'Busy 2'),
            $this->articleTask($admin, $other, 'Other 1'),
        ]);

        $this->assertSame([$runs[0], $runs[2]], $this->pushedRunIds());
    }

    public function test_slots_rotate_between_administrators_instead_of_following_backlog_size(): void
    {
        $heavy = $this->executionAdmin('heavy-admin');
        $light = $this->executionAdmin('light-admin');
        $heavyModel = $this->chatModel($heavy, 'heavy-model');
        $lightModel = $this->chatModel($light, 'light-model');
        $tasks = array_map(fn (int $i): Task => $this->articleTask($heavy, $heavyModel, 'Heavy '.$i), range(1, 6));
        $tasks[] = $this->articleTask($light, $lightModel, 'Light');

        $runs = $this->enqueueTogether($tasks);

        $this->assertEqualsCanonicalizing([$runs[0], $runs[6]], $this->pushedRunIds());
    }

    public function test_cooling_model_holds_fixed_tasks_but_not_smart_failover_tasks(): void
    {
        // 限流后并发由 4 减为 2，冷却结束时除执行中的切换任务外仍有一个名额。
        config()->set('geoflow.task_generation.model_concurrency', 4);
        $admin = $this->executionAdmin('cooling-admin');
        $model = $this->chatModel($admin, 'cooling-model');
        $fixed = $this->articleTask($admin, $model, 'Fixed');
        $failover = $this->articleTask($admin, $model, 'Failover', ['model_selection_mode' => 'smart_failover']);
        app(TaskGenerationThrottle::class)->recordThrottled((int) $model->id, 60);

        [$fixedRun, $failoverRun] = $this->enqueueTogether([$fixed, $failover]);
        app(TaskRunDispatcher::class)->annotateWaiting();

        $this->assertSame([$failoverRun], $this->pushedRunIds());
        $this->assertSame(TaskRunDeferredException::RATE_LIMITED, $this->taskRun($fixedRun)->wait_reason);
        $this->assertStringContainsString('限流', $this->explanation($fixedRun));

        $this->travel(5)->minutes();
        app(TaskRunDispatcher::class)->dispatchReady();
        $this->assertSame([$failoverRun, $fixedRun], $this->pushedRunIds());
        $this->assertNull($this->taskRun($fixedRun)->wait_reason);
    }

    public function test_exhausted_daily_quota_waits_until_the_next_day_without_running(): void
    {
        $this->travelTo(now()->setTime(12, 0));
        $admin = $this->executionAdmin('quota-admin');
        $model = $this->chatModel($admin, 'quota-model', ['daily_limit' => 5, 'used_today' => 5, 'usage_date' => now()->toDateString()]);

        [$run] = $this->enqueueTogether([$this->articleTask($admin, $model, 'Quota')]);
        app(TaskRunDispatcher::class)->annotateWaiting();

        Queue::assertNothingPushed();
        $this->assertSame(TaskRunDeferredException::MODEL_QUOTA, $this->taskRun($run)->wait_reason);

        $this->travel(1)->days();
        app(TaskRunDispatcher::class)->dispatchReady();
        $this->assertSame([$run], $this->pushedRunIds());
    }

    public function test_healthy_backlog_is_never_republished_and_lost_messages_are(): void
    {
        config()->set('geoflow.task_generation.concurrency', 1);
        $admin = $this->executionAdmin('backlog-admin');
        $model = $this->chatModel($admin, 'backlog-model');
        [$dispatched, $waiting] = $this->enqueueTogether([
            $this->articleTask($admin, $model, 'Dispatched'),
            $this->articleTask($admin, $model, 'Waiting'),
        ]);
        $queue = app(JobQueueService::class);

        $this->travel(11)->minutes();
        $this->assertSame(0, $queue->recoverStaleJobs());
        Queue::assertPushed(ProcessGeoFlowTaskJob::class, 1);

        $this->travel(2)->minutes();
        $this->assertSame(1, $queue->recoverStaleJobs());
        $this->assertSame([$dispatched, $dispatched], $this->pushedRunIds());
        $this->assertNull($this->taskRun($waiting)->dispatched_at);
    }

    public function test_a_failure_while_assigning_generation_slots_does_not_strand_reserved_runs(): void
    {
        $admin = $this->executionAdmin('strand-admin');
        $model = $this->chatModel($admin, 'strand-model');
        $task = $this->articleTask($admin, $model, 'Strand');
        // 名额已写入数据库，释放互斥锁时缓存连接中断。
        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('block')->andReturnUsing(static function (int $seconds, Closure $callback): never {
            $callback();
            throw new RuntimeException('cache connection lost');
        });
        Cache::swap(new class($this->app, $lock) extends CacheManager
        {
            public function __construct($app, private readonly Lock $failingLock)
            {
                parent::__construct($app);
            }

            public function lock(string $name, int $seconds = 0): Lock
            {
                return $this->failingLock;
            }
        });

        $queue = app(JobQueueService::class);
        foreach ([JobQueueService::JOB_TYPE_PUBLISH, 'generate_article'] as $jobType) {
            try {
                $queue->enqueueTaskJob((int) $task->id, $jobType);
            } catch (RuntimeException) {
                // 调用方可能看到异常，但已分配名额的执行必须进入队列。
            }
        }

        $reserved = TaskRun::query()->whereNotNull('dispatched_at')->orderBy('id')->pluck('id')->all();
        $this->assertCount(2, $reserved);
        $this->assertSame($reserved, $this->pushedRunIds());
    }

    public function test_generation_moves_to_whichever_queue_has_a_live_consumer(): void
    {
        $this->assertSame('geoflow', TaskQueueLane::queueFor(TaskQueueLane::GENERATION));

        // 升级了代码但没有 generation-queue 服务的部署。
        event(new Looping('redis', 'system-updates,geoflow,distribution,theme-replication,default'));
        $this->assertSame('default', TaskQueueLane::queueFor(TaskQueueLane::GENERATION));
        $this->assertSame('geoflow', TaskQueueLane::queueFor(TaskQueueLane::CONTROL));

        event(new Looping('redis', 'geoflow-generation,theme-replication'));
        $this->assertSame('geoflow-generation', TaskQueueLane::queueFor(TaskQueueLane::GENERATION));
        $this->assertSame('geoflow', TaskQueueLane::queueFor(TaskQueueLane::CONTROL));

        // 专用 worker 停止后自动回到共用 worker。
        $this->travel(1001)->seconds();
        TaskQueueLane::flushLocalState();
        event(new Looping('redis', 'system-updates,geoflow,distribution,theme-replication,default'));
        $this->assertSame('default', TaskQueueLane::queueFor(TaskQueueLane::GENERATION));
    }

    public function test_a_worker_that_only_listens_to_the_control_queue_still_receives_generation(): void
    {
        event(new Looping('redis', 'geoflow'));

        $this->assertSame('geoflow', TaskQueueLane::queueFor(TaskQueueLane::GENERATION));
    }

    /**
     * @param  list<Task>  $tasks
     * @return list<int>
     */
    private function enqueueTogether(array $tasks): array
    {
        $queue = app(JobQueueService::class);

        return $queue->batch(static fn (): array => array_map(
            static fn (Task $task): int => (int) $queue->enqueueTaskJob((int) $task->id),
            $tasks,
        ));
    }

    /** @return list<int> */
    private function pushedRunIds(): array
    {
        return Queue::pushed(ProcessGeoFlowTaskJob::class)
            ->map(static fn (ProcessGeoFlowTaskJob $job): int => $job->taskRunId)
            ->values()
            ->all();
    }

    private function explanation(int $runId): string
    {
        app()->setLocale('zh_CN');

        return (string) app(TaskMonitoringQueryService::class)->paginateRecentRuns(runId: $runId)->items()[0]['explanation'];
    }
}
