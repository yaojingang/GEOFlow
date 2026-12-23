<?php

namespace Tests\Feature;

use App\Exceptions\TaskRunDeferredException;
use App\Jobs\ProcessGeoFlowTaskJob;
use App\Models\AiModel;
use App\Models\Article;
use App\Models\Task;
use App\Models\TaskRun;
use App\Models\Title;
use App\Services\GeoFlow\AiExecutionContextFactory;
use App\Services\GeoFlow\JobQueueService;
use App\Services\GeoFlow\TaskGenerationThrottle;
use App\Services\GeoFlow\WorkerExecutionService;
use App\Support\GeoFlow\ApiKeyCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use Tests\Support\BuildsTaskExecutions;
use Tests\TestCase;

class TaskRunRetryPolicyTest extends TestCase
{
    use BuildsTaskExecutions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Cache::flush();
        $this->travelTo(now()->startOfMinute());
    }

    public function test_rate_limited_generation_waits_without_using_an_attempt(): void
    {
        [$task, $run] = $this->queuedTask();
        Http::fake(['*' => Http::response(['error' => ['message' => 'slow down']], 429, ['Retry-After' => '120'])]);

        $this->process($run);

        $run->refresh();
        $this->assertSame('pending', $run->status);
        $this->assertSame(TaskRunDeferredException::RATE_LIMITED, $run->wait_reason);
        $this->assertSame(0, (int) data_get($run->meta, 'attempt_count'));
        $this->assertSame(1, (int) data_get($run->meta, 'deferral_count'));
        $this->assertNull($run->dispatched_at);
        $this->assertNull($run->execution_lease_token);
        $this->assertGreaterThanOrEqual(120, (int) now()->diffInSeconds($run->available_at));
        $this->assertGreaterThan(0, app(TaskGenerationThrottle::class)->cooldownSeconds((int) $task->ai_model_id));
        $this->assertSame(0, (int) Title::query()->sum('used_count'));
    }

    public function test_cooling_model_is_not_called_at_all(): void
    {
        [$task, $run] = $this->queuedTask();
        app(TaskGenerationThrottle::class)->recordThrottled((int) $task->ai_model_id, 300);
        Http::fake();

        $this->process($run);

        Http::assertNothingSent();
        $this->assertSame(TaskRunDeferredException::RATE_LIMITED, $run->refresh()->wait_reason);
    }

    public function test_endless_rate_limiting_eventually_counts_as_failure(): void
    {
        config()->set('geoflow.task_generation.throttle_max_wait_seconds', 3600);
        [, $run] = $this->queuedTask();
        Http::fake(['*' => Http::response(['error' => ['message' => 'slow down']], 429, ['Retry-After' => '60'])]);

        $this->process($run);
        $this->travel(61)->minutes();
        $this->process($run);

        $run->refresh();
        $this->assertSame('pending', $run->status);
        $this->assertSame(1, (int) data_get($run->meta, 'attempt_count'));
        $this->assertNull($run->wait_reason);
    }

    public function test_failed_attempts_back_off_exponentially_and_then_cool_the_task_down(): void
    {
        [$task, $run] = $this->queuedTask();
        Http::fake(['*' => Http::response(['error' => ['message' => 'broken']], 500)]);

        $this->process($run);
        $first = (int) now()->diffInSeconds($run->refresh()->available_at);
        $this->assertSame('pending', $run->status);
        $this->assertGreaterThanOrEqual(60, $first);
        $this->assertLessThanOrEqual(75, $first);

        $this->travel($first)->seconds();
        $this->process($run);
        $second = (int) now()->diffInSeconds($run->refresh()->available_at);
        $this->assertGreaterThanOrEqual(120, $second);
        $this->assertLessThanOrEqual(150, $second);

        $this->travel($second)->seconds();
        $this->process($run);
        $this->assertSame('failed', $run->refresh()->status);
        $cooldown = (int) now()->diffInSeconds($task->refresh()->next_run_at);
        $this->assertGreaterThanOrEqual(300, $cooldown);
        $this->assertLessThanOrEqual(375, $cooldown);

        $this->travel(2)->minutes();
        $this->artisan('geoflow:schedule-tasks')->assertSuccessful();
        $this->assertSame(1, TaskRun::query()->where('task_id', $task->id)->count());
    }

    public function test_repeated_permanent_errors_slow_down_scheduling(): void
    {
        [$task, $run] = $this->queuedTask();
        Http::fake(['*' => Http::response(['error' => ['message' => 'invalid api key']], 401)]);
        $cooldowns = [];

        for ($i = 0; $i < 4; $i++) {
            $this->process($run);
            $this->assertSame('failed', $run->refresh()->status);
            $cooldowns[] = (int) now()->diffInSeconds($task->refresh()->next_run_at);
            $this->travelTo($task->next_run_at->copy()->addSecond());
            $run = $this->taskRun(app(JobQueueService::class)->enqueueTaskJob((int) $task->id));
        }

        $this->assertGreaterThanOrEqual(300, $cooldowns[0]);
        $this->assertGreaterThanOrEqual(600, $cooldowns[1]);
        $this->assertGreaterThanOrEqual(1200, $cooldowns[2]);
        $this->assertGreaterThanOrEqual(1800, $cooldowns[3]);
        $this->assertLessThanOrEqual(2250, $cooldowns[3]);
    }

    public function test_a_run_that_keeps_killing_its_worker_is_stopped(): void
    {
        [$task, $run] = $this->queuedTask();
        $queue = app(JobQueueService::class);

        foreach (['pending', 'pending', 'failed'] as $expectedStatus) {
            $this->assertIsArray($queue->claimPendingJobById((int) $run->id, 'worker'));
            $this->travel(13)->minutes();
            $queue->recoverStaleJobs();
            $this->assertSame($expectedStatus, $run->refresh()->status);
        }

        $this->assertTrue($task->refresh()->next_run_at->isFuture());
    }

    public function test_a_run_waiting_behind_a_long_generation_is_redelivered_but_executed_once(): void
    {
        [$task, $run] = $this->queuedTask();
        Http::fake(['*' => Http::response($this->chatCompletion())]);
        $queue = app(JobQueueService::class);

        // 唯一的 worker 一直忙，消息仍在 Redis 中，投递时间两次超过 720 秒。
        foreach ([1, 2] as $_) {
            $this->travel(13)->minutes();
            $queue->recoverStaleJobs();
        }

        $run->refresh();
        $this->assertSame('pending', $run->status);
        $this->assertSame(0, (int) $run->meta['attempt_count']);
        $this->assertArrayNotHasKey('recovery_count', $run->meta);
        $this->assertNull($task->refresh()->last_error_at);
        Queue::assertPushed(ProcessGeoFlowTaskJob::class, 3);

        foreach ([1, 2, 3] as $_) {
            $this->process($run);
        }

        Http::assertSentCount(1);
        $this->assertSame('completed', $run->refresh()->status);
        $this->assertSame(1, Article::query()->count());
        $this->assertNull($task->refresh()->last_error_at);
    }

    public function test_concurrent_runs_do_not_generate_the_same_title(): void
    {
        $admin = $this->executionAdmin('title-admin');
        $model = $this->chatModel($admin, 'title-model');
        $library = $this->titleLibrary('Shared', 2);
        $tasks = array_map(fn (int $i): Task => $this->articleTask($admin, $model, 'Shared '.$i, ['title_library_id' => $library->id]), [1, 2, 3]);
        $queue = app(JobQueueService::class);
        config()->set('geoflow.task_generation.concurrency', 3);
        config()->set('geoflow.task_generation.model_concurrency', 3);
        $runs = array_map(fn (Task $task): TaskRun => $this->taskRun($queue->enqueueTaskJob((int) $task->id)), $tasks);

        // 每次模型调用尚未返回时，启动下一个任务，模拟多个 worker 同时执行。
        $depth = 0;
        Http::fake(function () use (&$depth, $runs) {
            $depth++;
            if ($depth < 3) {
                $this->process($runs[$depth]);
            }

            return Http::response($this->chatCompletion());
        });
        $this->process($runs[0]);

        $this->assertSame(2, Article::query()->count());
        $this->assertSame(2, Article::query()->distinct()->count('source_title_id'));
        $this->assertSame([1, 1], Title::query()->orderBy('id')->pluck('used_count')->map(static fn ($count): int => (int) $count)->all());
        $this->assertSame(TaskRunDeferredException::TITLE_BUSY, $runs[2]->refresh()->wait_reason);
    }

    public function test_a_title_used_during_generation_is_not_consumed_twice(): void
    {
        [, $run] = $this->queuedTask();
        Http::fake(function () {
            Title::query()->orderBy('id')->limit(1)->update(['used_count' => 1]);

            return Http::response($this->chatCompletion());
        });

        $this->process($run);

        $this->assertSame(0, Article::query()->count());
        $this->assertSame(TaskRunDeferredException::TITLE_BUSY, $run->refresh()->wait_reason);
        $this->assertSame(0, (int) data_get($run->meta, 'attempt_count'));
    }

    public function test_publish_only_run_never_generates(): void
    {
        [$task] = $this->queuedTask();
        Http::fake();
        $run = $this->taskRun(app(JobQueueService::class)->enqueueTaskJob((int) $task->id, JobQueueService::JOB_TYPE_PUBLISH));

        $this->process($run);

        Http::assertNothingSent();
        $this->assertSame('completed', $run->refresh()->status);
        $this->assertSame('noop', data_get($run->meta, 'action'));
    }

    public function test_changing_the_task_model_releases_a_run_waiting_for_the_old_model(): void
    {
        [$task, $run] = $this->queuedTask();
        Http::fake(['*' => Http::response(['error' => ['message' => 'slow down']], 429, ['Retry-After' => '3000'])]);
        $this->process($run);
        $this->assertTrue($run->refresh()->available_at->isAfter(now()->addMinutes(40)));
        $replacement = $this->chatModel($task->modelAccessAdmin()->firstOrFail(), 'replacement-model');
        $task->update(['ai_model_id' => $replacement->id]);

        $this->travel(1)->minutes();
        $this->artisan('geoflow:schedule-tasks')->assertSuccessful();

        $run->refresh();
        $this->assertSame((int) $replacement->id, (int) $run->requested_ai_model_id);
        $this->assertNotNull($run->dispatched_at);
        $this->assertIsArray(app(JobQueueService::class)->claimPendingJobById((int) $run->id, 'worker'));
    }

    public function test_repairing_the_model_or_replacing_it_ends_the_failure_cooldown(): void
    {
        [$task, $run] = $this->queuedTask();
        Http::fake(['*' => Http::response(['error' => ['message' => 'invalid api key']], 401)]);
        $this->process($run);
        $this->assertTrue($task->refresh()->next_run_at->isAfter(now()->addMinutes(4)));

        $model = $task->aiModel()->firstOrFail();
        $model->update(['name' => 'Renamed model']);
        $this->assertTrue($task->refresh()->next_run_at->isAfter(now()->addMinutes(4)), 'Unrelated edits keep the cooldown.');

        $model->update(['api_key' => app(ApiKeyCrypto::class)->encrypt('repaired-key')]);
        $this->assertTrue($task->refresh()->next_run_at->lte(now()));

        $this->process($this->taskRun(app(JobQueueService::class)->enqueueTaskJob((int) $task->id)));
        $this->assertTrue($task->refresh()->next_run_at->isFuture());
        // 后台编辑任务使用查询构造器更新，不触发模型事件。
        Task::query()->whereKey($task->id)->update(['ai_model_id' => $this->chatModel($task->modelAccessAdmin()->firstOrFail(), 'second-model')->id]);
        $this->artisan('geoflow:schedule-tasks')->expectsOutputToContain('queued=1')->assertSuccessful();
    }

    public function test_publishing_does_not_erase_an_unresolved_generation_error(): void
    {
        [$task, $run] = $this->queuedTask();
        $queue = app(JobQueueService::class);
        $claimed = $queue->claimPendingJobById((int) $run->id, 'worker');
        $this->assertIsArray($claimed);
        $queue->failForPermanentAiProviderError((int) $run->id, (int) $task->id, 'ai_provider_request_rejected', 1, null, $run->refresh()->execution_lease_token);
        $task->refresh();
        $failedAt = $task->last_error_at;
        $this->dueDraft($task, 'due-while-generation-fails');
        $task->update(['next_publish_at' => now()->subSecond()]);

        $publish = $this->taskRun($queue->enqueueTaskJob((int) $task->id, JobQueueService::JOB_TYPE_PUBLISH));
        $this->process($publish);

        $this->assertSame('completed', $publish->refresh()->status);
        $task->refresh();
        $this->assertSame('ai_provider_request_rejected', $task->last_error_message);
        $this->assertTrue($task->last_error_at?->equalTo($failedAt) ?? false);
        $this->assertTrue($task->next_run_at->isFuture());
        AiModel::query()->findOrFail($task->ai_model_id)->update(['api_key' => app(ApiKeyCrypto::class)->encrypt('repaired')]);
        $this->assertFalse($task->refresh()->next_run_at->isFuture(), 'Repairing the key must still end the cooldown.');
    }

    public function test_a_later_successful_publish_clears_a_publish_error(): void
    {
        [$task] = $this->queuedTask();
        $queue = app(JobQueueService::class);
        $task->update(['last_error_at' => now(), 'last_error_message' => 'publish failed']);
        $this->dueDraft($task, 'published-on-second-try');
        $task->update(['next_publish_at' => now()->subSecond()]);

        $this->process($this->taskRun($queue->enqueueTaskJob((int) $task->id, JobQueueService::JOB_TYPE_PUBLISH)));

        $this->assertNull($task->refresh()->last_error_at);
    }

    public function test_repairing_the_model_clears_its_rate_limit_state(): void
    {
        [$task] = $this->queuedTask();
        $throttle = app(TaskGenerationThrottle::class);
        $throttle->recordThrottled((int) $task->ai_model_id, 600);

        $task->aiModel()->firstOrFail()->update(['api_key' => app(ApiKeyCrypto::class)->encrypt('higher-tier-key')]);

        $this->assertSame(0, $throttle->cooldownSeconds((int) $task->ai_model_id));
    }

    public function test_a_failed_publish_does_not_postpone_generation(): void
    {
        [$task] = $this->queuedTask();
        $queue = app(JobQueueService::class);
        $nextRunAt = $task->refresh()->next_run_at;
        $run = $this->taskRun($queue->enqueueTaskJob((int) $task->id, JobQueueService::JOB_TYPE_PUBLISH));

        for ($i = 0; $i < 3; $i++) {
            $this->assertIsArray($queue->claimPendingJobById((int) $run->id, 'worker'));
            $queue->failJob((int) $run->id, (int) $task->id, 'publish failed', 10, executionLeaseToken: $run->refresh()->execution_lease_token);
            $this->travelTo($run->refresh()->available_at->copy()->addSecond());
        }

        $this->assertSame('failed', $run->status);
        $this->assertTrue($task->refresh()->next_run_at->equalTo($nextRunAt));
    }

    public function test_a_failover_model_only_gets_the_time_left_before_the_job_timeout(): void
    {
        $admin = $this->executionAdmin('budget-admin');
        $primary = $this->chatModel($admin, 'budget-primary', ['failover_priority' => 10]);
        $this->chatModel($admin, 'budget-fallback', ['failover_priority' => 20]);
        $task = $this->articleTask($admin, $primary, 'Budget', ['model_selection_mode' => 'smart_failover']);
        $run = $this->taskRun(app(JobQueueService::class)->enqueueTaskJob((int) $task->id));
        $this->assertIsArray(app(JobQueueService::class)->claimPendingJobById((int) $run->id, 'worker'));
        $timeouts = [];
        Http::fake(function ($request, array $options) use (&$timeouts) {
            $timeouts[] = (int) $options['timeout'];

            return count($timeouts) === 1
                ? Http::response(['error' => ['message' => 'broken']], 500)
                : Http::response($this->chatCompletion());
        });

        // 本次执行已经用去 500 秒，第二个模型不能再等待完整的 600 秒。
        (new ReflectionMethod(WorkerExecutionService::class, 'generateContentWithModelSelection'))->invoke(
            app(WorkerExecutionService::class),
            $task,
            'prompt',
            app(AiExecutionContextFactory::class)->fromTaskRun($run->refresh()),
            static fn (array $generation): array => $generation,
            microtime(true) - 500,
        );

        $this->assertCount(2, $timeouts);
        $this->assertLessThanOrEqual(130, $timeouts[1]);
        $this->assertGreaterThanOrEqual(60, $timeouts[1]);
    }

    public function test_on_time_publishing_keeps_its_cadence_and_late_publishing_keeps_its_gap(): void
    {
        $admin = $this->executionAdmin('cadence-admin');
        $task = $this->articleTask($admin, $this->chatModel($admin, 'cadence-model'), 'Cadence', [
            'publish_interval' => 3600,
            'next_publish_at' => now(),
        ]);
        $this->dueDraft($task, 'cadence-one');
        $this->dueDraft($task, 'cadence-two');
        $queue = app(JobQueueService::class);
        $scheduledAt = $task->next_publish_at->copy();

        $this->travel(40)->seconds();
        $this->process($this->taskRun($queue->enqueueTaskJob((int) $task->id, JobQueueService::JOB_TYPE_PUBLISH)));
        $this->assertTrue($task->refresh()->next_publish_at->equalTo($scheduledAt->copy()->addHour()));

        $this->travelTo($scheduledAt->copy()->addHour()->addMinutes(50));
        $this->process($this->taskRun($queue->enqueueTaskJob((int) $task->id, JobQueueService::JOB_TYPE_PUBLISH)));
        $this->assertTrue($task->refresh()->next_publish_at->equalTo(now()->addHour()));
        $this->assertSame(2, Article::query()->where('status', 'published')->count());
    }

    /** @return array{Task,TaskRun} */
    private function queuedTask(): array
    {
        $admin = $this->executionAdmin('retry-admin');
        $task = $this->articleTask($admin, $this->chatModel($admin, 'retry-model'), 'Retry');

        return [$task, $this->taskRun(app(JobQueueService::class)->enqueueTaskJob((int) $task->id))];
    }

    private function process(TaskRun $run): void
    {
        (new ProcessGeoFlowTaskJob((int) $run->id))->handle(
            app(JobQueueService::class),
            app(WorkerExecutionService::class),
        );
    }
}
