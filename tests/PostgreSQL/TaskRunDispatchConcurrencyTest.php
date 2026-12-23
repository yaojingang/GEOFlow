<?php

namespace Tests\PostgreSQL;

use App\Jobs\ProcessGeoFlowTaskJob;
use App\Models\TaskRun;
use App\Services\GeoFlow\TaskRunDispatcher;
use App\Support\GeoFlow\TaskQueueLane;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BuildsTaskExecutions;

class TaskRunDispatchConcurrencyTest extends PostgreSqlTestCase
{
    use BuildsTaskExecutions;
    use DatabaseMigrations;

    public function test_concurrent_dispatchers_never_exceed_the_generation_limit(): void
    {
        config()->set('cache.default', 'database');
        config()->set('geoflow.task_generation.concurrency', 3);
        config()->set('geoflow.task_generation.model_concurrency', 3);
        $this->waitingRuns(TaskQueueLane::GENERATION, 20);

        $pushed = $this->dispatchFromProcesses(6);

        $this->assertCount(3, $pushed);
        $this->assertCount(3, array_unique($pushed));
        $this->assertSame(3, TaskRun::query()->whereNotNull('dispatched_at')->count());
    }

    /** 缓存锁不在进程间共享时（array 驱动），仍由数据库行锁保证不重复投递。 */
    public function test_a_run_is_published_once_even_without_a_shared_cache_lock(): void
    {
        config()->set('cache.default', 'array');
        $this->waitingRuns(TaskQueueLane::CONTROL, 60);

        $pushed = $this->dispatchFromProcesses(6);

        $this->assertSame(count(array_unique($pushed)), count($pushed));
        app(TaskRunDispatcher::class)->dispatchReady();
        $this->assertSame(0, TaskRun::query()->whereNull('dispatched_at')->count());
    }

    private function waitingRuns(string $lane, int $count): void
    {
        $admin = $this->executionAdmin('dispatch-admin');
        $model = $this->chatModel($admin, 'dispatch-model');
        $library = $this->titleLibrary('Dispatch');
        for ($i = 0; $i < $count; $i++) {
            $task = $this->articleTask($admin, $model, 'Dispatch '.$i, ['title_library_id' => $library->id]);
            $run = TaskRun::query()->create([
                'task_id' => $task->id,
                'status' => 'pending',
                'meta' => [],
                'lane' => $lane,
                'available_at' => now()->subMinute(),
            ]);
            $run->forceFill(['model_access_admin_id' => $admin->id, 'requested_ai_model_id' => $model->id])->save();
        }
    }

    /** @return list<int> */
    private function dispatchFromProcesses(int $processes): array
    {
        $startAt = microtime(true) + 0.5;
        DB::disconnect('pgsql');
        $children = [];
        for ($i = 0; $i < $processes; $i++) {
            $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $this->assertIsArray($sockets);
            $pid = pcntl_fork();
            $this->assertGreaterThanOrEqual(0, $pid);
            if ($pid === 0) {
                fclose($sockets[0]);
                DB::purge('pgsql');
                Queue::fake();
                time_sleep_until($startAt);
                try {
                    app(TaskRunDispatcher::class)->dispatchReady();
                    $ids = Queue::pushed(ProcessGeoFlowTaskJob::class)->map(static fn (ProcessGeoFlowTaskJob $job): int => $job->taskRunId)->all();
                    fwrite($sockets[1], json_encode(array_values($ids))."\n");
                } catch (\Throwable $exception) {
                    fwrite($sockets[1], json_encode($exception::class.': '.$exception->getMessage())."\n");
                }
                fclose($sockets[1]);
                posix_kill(getmypid(), SIGKILL);
            }
            fclose($sockets[1]);
            $children[$pid] = $sockets[0];
        }

        $pushed = [];
        foreach ($children as $pid => $socket) {
            stream_set_timeout($socket, 20);
            $ids = json_decode((string) fgets($socket), true);
            pcntl_waitpid($pid, $status);
            $this->assertIsArray($ids, 'Dispatcher process failed: '.json_encode($ids));
            array_push($pushed, ...$ids);
        }
        DB::purge('pgsql');

        return $pushed;
    }
}
