<?php

namespace Tests\Unit;

use App\Services\AiWorkspace\AiModelInvocationLock;
use ReflectionClass;
use Tests\TestCase;

class TaskGenerationQueueConfigurationTest extends TestCase
{
    public function test_every_deployment_runs_generation_apart_from_fast_work(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['docker-compose.yml', 'docker-compose.prod.yml', 'docker-compose.prebuilt.yml'] as $file) {
            $compose = (string) file_get_contents($root.'/'.$file);
            $start = (int) strpos($compose, "\n  generation-queue:\n");
            $this->assertGreaterThan(0, $start, $file);
            $block = substr($compose, $start, (int) strpos($compose, "\n  ai-quality-queue:\n") - $start);

            $this->assertStringContainsString('"--queue=geoflow-generation,theme-replication"', $block, $file);
            $this->assertStringContainsString('replicas: ${GEOFLOW_TASK_GENERATION_CONCURRENCY:-2}', $block, $file);
            $this->assertStringContainsString('"--timeout=930"', $block, $file);
            $this->assertStringContainsString('stop_grace_period: 960s', $block, $file);
            $this->assertStringNotContainsString('container_name', $block, $file);
        }
    }

    public function test_horizon_and_environment_examples_share_the_same_concurrency_setting(): void
    {
        $supervisor = config('horizon.defaults.supervisor-generation');

        $this->assertSame(['geoflow-generation', 'theme-replication'], $supervisor['queue']);
        $this->assertSame(config('geoflow.task_generation.concurrency'), $supervisor['maxProcesses']);
        // 准入只在 Redis 中保留空闲名额，按积压量伸缩会低估所需进程数，因此进程数固定。
        $this->assertSame($supervisor['maxProcesses'], $supervisor['minProcesses'] ?? 1);
        $this->assertGreaterThan(660, $supervisor['timeout']);
        $this->assertNotContains('geoflow-generation', config('horizon.defaults.supervisor-1.queue'));
        foreach (['.env.example', '.env.prod.example'] as $file) {
            $this->assertStringContainsString('GEOFLOW_TASK_GENERATION_CONCURRENCY=2', (string) file_get_contents(base_path($file)));
        }
    }

    public function test_model_concurrency_never_exceeds_the_invocation_slots_of_a_model(): void
    {
        $slots = (new ReflectionClass(AiModelInvocationLock::class))->getConstant('INVOCATION_SLOTS');
        putenv('GEOFLOW_TASK_GENERATION_MODEL_CONCURRENCY=64');
        $_ENV['GEOFLOW_TASK_GENERATION_MODEL_CONCURRENCY'] = $_SERVER['GEOFLOW_TASK_GENERATION_MODEL_CONCURRENCY'] = '64';
        try {
            $config = require base_path('config/geoflow.php');
        } finally {
            putenv('GEOFLOW_TASK_GENERATION_MODEL_CONCURRENCY');
            unset($_ENV['GEOFLOW_TASK_GENERATION_MODEL_CONCURRENCY'], $_SERVER['GEOFLOW_TASK_GENERATION_MODEL_CONCURRENCY']);
        }

        $this->assertSame($slots, $config['task_generation']['model_concurrency']);
    }

    public function test_deploy_and_health_scripts_manage_the_generation_worker(): void
    {
        $deploy = (string) file_get_contents(base_path('deploy-scripts/geoflow-docker-deploy.sh'));
        $healthcheck = (string) file_get_contents(base_path('deploy-scripts/geoflow-healthcheck.sh'));

        $this->assertMatchesRegularExpression('/ stop web app queue [^\n]* generation-queue\n/', $deploy);
        $this->assertMatchesRegularExpression('/ up -d --remove-orphans app web queue [^\n]* generation-queue\n/', $deploy);
        $this->assertStringContainsString('required+=(generation-queue)', $healthcheck);
    }
}
