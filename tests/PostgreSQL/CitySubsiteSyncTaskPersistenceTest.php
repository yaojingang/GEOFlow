<?php

namespace Tests\PostgreSQL;

use App\Models\Admin;
use App\Models\CitySubsiteConfig;
use App\Models\TaskRun;
use App\Services\CitySubsites\ChinaRegionImportService;
use App\Services\CitySubsites\CitySubsiteManagerService;
use App\Services\CitySubsites\CitySubsiteSyncTaskService;
use App\Services\GeoFlow\JobQueueService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/** SQLite 不检查列宽，只有 PostgreSQL 能发现任务类型超长。 */
class CitySubsiteSyncTaskPersistenceTest extends PostgreSqlTestCase
{
    use DatabaseMigrations;

    public function test_city_sync_task_can_be_created_and_queued_and_survives_a_migration_rollback(): void
    {
        Queue::fake();
        $admin = Admin::query()->create([
            'username' => 'pg_city_sync_admin',
            'password' => 'secret-123',
            'email' => 'pg-city-sync@example.test',
            'role' => 'super_admin',
            'status' => 'active',
        ]);
        app(ChinaRegionImportService::class)->import();
        $manager = app(CitySubsiteManagerService::class);
        $config = $manager->getOrCreatePrimaryConfig((int) $admin->id);
        $config->forceFill([
            'enabled' => true,
            'root_domain' => 'sync.test',
            'rollout_mode' => CitySubsiteConfig::ROLLOUT_IMMEDIATE,
        ])->save();
        $manager->bindRegions($config, ['320500']);

        $task = app(CitySubsiteSyncTaskService::class)->save([
            'name' => '城市同步任务',
            'status' => 'active',
            'publish_interval_minutes' => 30,
            'batch_size' => 2,
            'article_limit' => 50,
            'city_scope_mode' => 'selected_regions',
            'city_region_adcodes' => ['320000'],
            'city_routing_strategy' => 'random_balanced',
            'city_targets_per_article' => 1,
        ], $admin->fresh());
        $this->assertSame(CitySubsiteSyncTaskService::CONTENT_TYPE, $task->fresh()->content_type);
        app(JobQueueService::class)->enqueueTaskJob((int) $task->id, CitySubsiteSyncTaskService::CONTENT_TYPE);
        $this->assertSame(CitySubsiteSyncTaskService::CONTENT_TYPE, TaskRun::query()->where('task_id', $task->id)->value('content_type'));

        $migration = require database_path('migrations/2026_12_22_110000_widen_task_content_type_columns.php');
        $migration->down();
        $this->assertSame(CitySubsiteSyncTaskService::CONTENT_TYPE, $task->fresh()->content_type);

        DB::table('task_runs')->delete();
        DB::table('tasks')->delete();
        $migration->down();
        $this->assertStringContainsString('(16)', $this->contentTypeDefinition());
        $migration->up();
        $this->assertStringContainsString('(32)', $this->contentTypeDefinition());
    }

    private function contentTypeDefinition(): string
    {
        return (string) collect(Schema::getColumns('tasks'))->firstWhere('name', 'content_type')['type'];
    }
}
