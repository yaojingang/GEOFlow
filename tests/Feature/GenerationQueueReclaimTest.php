<?php

namespace Tests\Feature;

use App\Jobs\GenerateEnterpriseKnowledgeDraftJob;
use App\Jobs\ProcessTopicBatchJob;
use App\Jobs\ProcessTopicBuildJob;
use App\Support\GeoFlow\TaskQueueLane;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class GenerationQueueReclaimTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('queue.default', 'database');
        Cache::flush();
        TaskQueueLane::flushLocalState();
        foreach ([new ProcessTopicBatchJob(1, 1), new ProcessTopicBuildJob(2, 'key'), new GenerateEnterpriseKnowledgeDraftJob(3)] as $job) {
            Queue::connection()->pushOn(TaskQueueLane::GENERATION_QUEUE, $job);
        }
    }

    public function test_messages_left_by_a_removed_generation_worker_move_to_the_shared_worker(): void
    {
        event(new Looping('redis', 'system-updates,geoflow,distribution,theme-replication,default'));
        $before = DB::table('jobs')->orderBy('id')->pluck('payload')->all();

        $this->artisan('geoflow:schedule-tasks')->assertSuccessful();

        $this->assertSame(['default'], DB::table('jobs')->distinct()->pluck('queue')->all());
        $this->assertSame($before, DB::table('jobs')->orderBy('id')->pluck('payload')->all());
        $this->assertSame([0], DB::table('jobs')->distinct()->pluck('attempts')->map(static fn (mixed $attempts): int => (int) $attempts)->all());
    }

    public function test_messages_stay_while_the_generation_worker_is_alive(): void
    {
        event(new Looping('redis', 'geoflow-generation,theme-replication'));

        $this->artisan('geoflow:schedule-tasks')->assertSuccessful();

        $this->assertSame([TaskQueueLane::GENERATION_QUEUE], DB::table('jobs')->distinct()->pluck('queue')->all());
    }
}
