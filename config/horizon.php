<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Name
    |--------------------------------------------------------------------------
    |
    | This name appears in notifications and in the Horizon UI. Unique names
    | can be useful while running multiple instances of Horizon within an
    | application, allowing you to identify the Horizon you're viewing.
    |
    */

    'name' => env('HORIZON_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    'middleware' => ['web', 'admin.auth', 'admin.super'],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:geoflow' => 60,
        'redis:geoflow-generation' => 900,
        'redis:distribution' => 60,
        'redis:knowledge' => 60,
        'redis:'.trim((string) env('GEOFLOW_AI_QUALITY_QUEUE', 'ai-quality')) => 10,
        'redis:'.trim((string) env('GEOFLOW_AI_QUALITY_BACKFILL_QUEUE', 'ai-quality-backfill')) => 45,
        'redis:'.trim((string) env('GEOFLOW_AI_QUALITY_OPTIMIZATION_QUEUE', 'ai-content-optimization')) => 15,
        'redis:'.trim((string) env('GEOFLOW_AI_QUALITY_OPTIMIZATION_BULK_QUEUE', 'ai-content-optimization-bulk')) => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // App\Jobs\ExampleJob::class,
    ],

    'silenced_tags' => [
        // 'notifications',
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => 64,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    'defaults' => [
        'supervisor-1' => [
            'connection' => 'redis',
            'queue' => ['system-updates', 'geoflow', 'distribution', 'theme-replication', 'default'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 3600,
            'maxJobs' => 100,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 930,
            'nice' => 0,
        ],
        // 分钟级生成任务独占进程，发布、分发等快速任务由 supervisor-1 处理。
        'supervisor-generation' => [
            'connection' => 'redis',
            'queue' => ['geoflow-generation', 'theme-replication'],
            'balance' => false,
            // Redis 只保留有空闲名额的执行，自动伸缩看不到积压；固定进程数才能用满并发上限。
            'minProcesses' => max(1, min(64, (int) env('GEOFLOW_TASK_GENERATION_CONCURRENCY', 2))),
            'maxProcesses' => max(1, min(64, (int) env('GEOFLOW_TASK_GENERATION_CONCURRENCY', 2))),
            'maxTime' => 3600,
            'maxJobs' => 100,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 930,
            'nice' => 5,
        ],
        'supervisor-knowledge' => [
            'connection' => 'redis',
            'queue' => ['knowledge'],
            'balance' => 'simple',
            'maxProcesses' => 1,
            'maxTime' => 1800,
            'maxJobs' => 20,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 210,
            'nice' => 0,
        ],
        'supervisor-ai-quality' => [
            'connection' => 'redis',
            'queue' => [trim((string) env('GEOFLOW_AI_QUALITY_QUEUE', 'ai-quality'))],
            'balance' => 'simple',
            'maxProcesses' => max(1, (int) env('AI_QUALITY_QUEUE_REPLICAS', 2)),
            'maxTime' => 3600,
            'maxJobs' => 100,
            'memory' => 128,
            'tries' => 1,
            'timeout' => max(75, min(950, (int) env('GEOFLOW_AI_QUALITY_WORKER_TIMEOUT_SECONDS', 250))),
            'force' => true,
            'nice' => 0,
        ],
        'supervisor-ai-quality-deadlines' => [
            'connection' => 'redis',
            'queue' => ['ai-quality-deadlines'],
            'balance' => 'simple',
            'maxProcesses' => 1,
            'maxTime' => 1800,
            'maxJobs' => 1000,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 35,
            'force' => true,
            'nice' => 0,
        ],
        'supervisor-ai-quality-backfill' => [
            'connection' => 'redis',
            'queue' => [trim((string) env('GEOFLOW_AI_QUALITY_BACKFILL_QUEUE', 'ai-quality-backfill'))],
            'balance' => 'simple',
            'maxProcesses' => 1,
            'maxTime' => 1800,
            'maxJobs' => 25,
            'memory' => 128,
            'tries' => 1,
            'timeout' => max(75, min(950, (int) env('GEOFLOW_AI_QUALITY_WORKER_TIMEOUT_SECONDS', 250))),
            'force' => true,
            'nice' => 10,
        ],
        'supervisor-ai-quality-optimization' => [
            'connection' => 'redis',
            'queue' => [
                trim((string) env('GEOFLOW_AI_QUALITY_OPTIMIZATION_QUEUE', 'ai-content-optimization')),
                trim((string) env('GEOFLOW_AI_QUALITY_OPTIMIZATION_BULK_QUEUE', 'ai-content-optimization-bulk')),
            ],
            'balance' => 'simple',
            'maxProcesses' => max(2, (int) env('AI_QUALITY_OPTIMIZATION_QUEUE_REPLICAS', 2)),
            'maxTime' => 3600,
            'maxJobs' => 25,
            'memory' => 192,
            'tries' => 1,
            'timeout' => max(70, min(940, (int) env('GEOFLOW_AI_QUALITY_OPTIMIZATION_WORKER_TIMEOUT_SECONDS', 900))),
            'force' => true,
            'nice' => 5,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-1' => [
                'maxProcesses' => (int) env('HORIZON_MAX_PROCESSES', 3),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
        ],

        'local' => [
            'supervisor-1' => [
                'maxProcesses' => 3,
            ],
        ],
        '*' => [
            'supervisor-1' => [
                'maxProcesses' => 3,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watcher Configuration
    |--------------------------------------------------------------------------
    |
    | The following list of directories and files will be watched when using
    | the `horizon:listen` command. Whenever any directories or files are
    | changed, Horizon will automatically restart to apply all changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
