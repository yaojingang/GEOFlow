<?php

namespace Tests\Feature;

use App\Jobs\ProcessGeoFlowTaskJob;
use App\Models\Task;
use App\Models\TaskRun;
use App\Services\GeoFlow\TaskRealtimeBroadcastService;
use App\Support\GeoFlow\TaskQueueLane;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Support\BuildsTaskExecutions;
use Tests\TestCase;

class TaskSchedulingLanesTest extends TestCase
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

    public function test_due_publish_is_scheduled_while_the_same_task_is_generating(): void
    {
        $task = $this->task('Busy', ['next_publish_at' => now()]);
        $this->artisan('geoflow:schedule-tasks')->assertSuccessful();
        TaskRun::query()->where('task_id', $task->id)->update(['status' => 'running', 'started_at' => now()]);
        $this->dueDraft($task, 'due-while-generating');

        $this->travel(1)->minutes();
        $this->artisan('geoflow:schedule-tasks')->expectsOutputToContain('queued=1')->assertSuccessful();

        $publish = TaskRun::query()->where('task_id', $task->id)->where('status', 'pending')->sole();
        $this->assertSame(TaskQueueLane::CONTROL, $publish->lane);
        $this->assertNotNull($publish->dispatched_at);
    }

    public function test_unchanged_blocked_drafts_are_retried_less_often_until_something_changes(): void
    {
        $task = $this->task('Blocked', ['next_publish_at' => now(), 'article_limit' => 1, 'created_count' => 1]);
        $draft = $this->dueDraft($task, 'blocked-draft');
        $attempts = fn (): int => TaskRun::query()->where('task_id', $task->id)->count();

        $perMinute = [];
        for ($minute = 0; $minute < 12; $minute++) {
            $before = $attempts();
            $this->artisan('geoflow:schedule-tasks')->assertSuccessful();
            $perMinute[] = $attempts() - $before;
            // 草稿被门禁拦截：执行完成，但没有发布。
            TaskRun::query()->where('task_id', $task->id)->update(['status' => 'completed', 'finished_at' => now()]);
            $this->travel(1)->minutes();
        }
        $this->assertSame([1, 1, 0, 1, 0, 0, 1, 0, 0, 0, 1, 0], $perMinute);

        $draft->touch();
        $before = $attempts();
        $this->artisan('geoflow:schedule-tasks')->assertSuccessful();
        $this->assertSame($before + 1, $attempts());
    }

    public function test_scheduler_broadcasts_once_and_dispatches_only_what_can_run(): void
    {
        config()->set('geoflow.task_generation.concurrency', 2);
        $realtime = Mockery::mock(TaskRealtimeBroadcastService::class);
        $realtime->shouldReceive('broadcastOverview')->once();
        $this->app->instance(TaskRealtimeBroadcastService::class, $realtime);
        $admin = $this->executionAdmin('herd-admin');
        $model = $this->chatModel($admin, 'herd-model');
        foreach (range(1, 20) as $index) {
            $this->articleTask($admin, $model, 'Herd '.$index);
        }

        $this->artisan('geoflow:schedule-tasks')->expectsOutputToContain('queued=20')->assertSuccessful();

        $this->assertSame(20, TaskRun::query()->where('status', 'pending')->count());
        $this->assertSame(2, TaskRun::query()->whereNotNull('dispatched_at')->count());
        $this->assertCount(2, Queue::pushedJobs()[ProcessGeoFlowTaskJob::class] ?? []);
    }

    public function test_a_task_that_cannot_be_enqueued_does_not_stop_the_others(): void
    {
        config()->set('geoflow.admin_ai_access.access_enforce_enabled', true);
        $admin = $this->executionAdmin('isolated-admin');
        $model = $this->chatModel($admin, 'isolated-model');
        $broken = $this->articleTask($admin, $model, 'Revoked', ['model_access_admin_role' => 'super_admin']);
        $healthy = $this->articleTask($admin, $model, 'Healthy');

        $this->artisan('geoflow:schedule-tasks')->expectsOutputToContain('queued=1, skipped=1')->assertSuccessful();

        $this->assertSame(1, TaskRun::query()->where('task_id', $healthy->id)->count());
        $broken->refresh();
        $this->assertSame('ai_config_access_revoked', $broken->last_error_message);
        $this->assertTrue($broken->next_run_at->isFuture());
    }

    public function test_an_idle_tick_does_not_query_per_task(): void
    {
        $admin = $this->executionAdmin('idle-admin');
        $model = $this->chatModel($admin, 'idle-model');
        $library = $this->titleLibrary('Idle');
        $count = function (): int {
            $queries = 0;
            DB::listen(function () use (&$queries): void {
                $queries++;
            });
            $this->artisan('geoflow:schedule-tasks')->assertSuccessful();

            return $queries;
        };
        $attributes = ['title_library_id' => $library->id, 'next_run_at' => now()->addHour()];
        $this->articleTask($admin, $model, 'Idle first', $attributes);
        $single = $count();
        foreach (range(1, 30) as $index) {
            $this->articleTask($admin, $model, 'Idle '.$index, $attributes);
        }

        // DB::listen 会累加监听器；每个监听器只统计注册之后的查询，因此两次结果可以直接比较。
        $this->assertSame($single, $count());
    }

    /** @param array<string,mixed> $attributes */
    private function task(string $name, array $attributes = []): Task
    {
        $admin = $this->executionAdmin(strtolower($name).'-admin');

        return $this->articleTask($admin, $this->chatModel($admin, strtolower($name).'-model'), $name, $attributes);
    }
}
