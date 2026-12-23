<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class GeoFlowDeployEntrypointTest extends TestCase
{
    public function test_entrypoint_forwards_arguments_and_requires_an_explicit_data_recovery_point(): void
    {
        $temporary = sys_get_temp_dir().'/geoflow-deploy-'.bin2hex(random_bytes(8));
        mkdir($temporary, 0700);
        file_put_contents($temporary.'/geoflow-updater', "#!/bin/sh\nprintf '%s\\n' \"\$@\"\n");
        chmod($temporary.'/geoflow-updater', 0700);
        try {
            foreach ([
                [['install', '--root', '/opt/site with spaces', '--url', 'https://geo.example'], ['install', '--root', '/opt/site with spaces', '--url', 'https://geo.example']],
                [['status', '--instance', 'primary'], ['doctor', '--instance', 'primary']],
                [['rollback', '--application', '--instance', 'primary'], ['switch-back', '--instance', 'primary']],
                [['rollback', '--data', '--recovery-point', 'point'], ['rollback', '--recovery-point', 'point']],
            ] as [$arguments, $expected]) {
                $process = new Process(['bash', base_path('scripts/geoflow-deploy.sh'), ...$arguments], null, ['PATH' => $temporary.':'.getenv('PATH')]);
                $process->mustRun();
                $this->assertSame(implode("\n", $expected)."\n", $process->getOutput());
            }
            $process = new Process(['bash', base_path('scripts/geoflow-deploy.sh'), 'rollback', '--data'], null, ['PATH' => $temporary.':'.getenv('PATH')]);
            $this->assertSame(2, $process->run());
            $this->assertSame('', $process->getOutput());
            $this->assertStringContainsString('explicit --recovery-point', $process->getErrorOutput());
        } finally {
            File::deleteDirectory($temporary);
        }
    }

    public function test_first_install_never_keeps_the_published_example_secrets(): void
    {
        $temporary = sys_get_temp_dir().'/geoflow-first-install-'.bin2hex(random_bytes(8));
        mkdir($temporary, 0700);
        copy(base_path('.env.prod.example'), $temporary.'/.env.prod.example');
        $library = preg_replace('/^main "\$@"$/m', '', (string) file_get_contents(base_path('deploy-scripts/geoflow-docker-deploy.sh')));
        file_put_contents($temporary.'/library.sh', $library);
        file_put_contents($temporary.'/run.sh', "set -Eeuo pipefail\nsource \"\$GEOFLOW_APP_DIR/library.sh\"\nprepare_env\nprint_summary\n");

        try {
            $output = $this->runDeployFunctions($temporary);
            $installed = $this->environmentValues($temporary);
            foreach (['DB_PASSWORD', 'REDIS_PASSWORD', 'REVERB_APP_SECRET'] as $key) {
                $this->assertMatchesRegularExpression('/^[a-f0-9]{48}$/', $installed[$key], $key);
            }
            $this->assertStringNotContainsString('Default admin password: password', $output);
            $this->assertStringNotContainsString($installed['DB_PASSWORD'], $output);

            $this->runDeployFunctions($temporary);
            $this->assertSame($installed, $this->environmentValues($temporary));

            // 已有数据库的口令只提示、不改动；Reverb 口令没有持久化数据，可以直接更换。
            copy($temporary.'/.env.prod.example', $temporary.'/.env.prod');
            $output = $this->runDeployFunctions($temporary);
            $existing = $this->environmentValues($temporary);
            $this->assertStringContainsString('DB_PASSWORD in .env.prod is a published placeholder', $output);
            $this->assertSame('geo_password', $existing['DB_PASSWORD']);
            $this->assertMatchesRegularExpression('/^[a-f0-9]{48}$/', $existing['REVERB_APP_SECRET']);

            // 公网入口不再转发 Reverb 管理接口：旧文件缺少内网广播地址时补齐，自定义值保持不变。
            $environment = $temporary.'/.env.prod';
            file_put_contents($environment, preg_replace('/^REVERB_BROADCAST_.*\n/m', '', (string) file_get_contents($environment)));
            $this->runDeployFunctions($temporary);
            $this->assertStringContainsString("\nREVERB_BROADCAST_HOST=reverb\n", (string) file_get_contents($environment));
            $this->assertStringContainsString("\nREVERB_BROADCAST_PORT=18080\n", (string) file_get_contents($environment));
            file_put_contents($environment, str_replace('REVERB_BROADCAST_HOST=reverb', 'REVERB_BROADCAST_HOST=realtime.internal', (string) file_get_contents($environment)));
            $this->runDeployFunctions($temporary);
            $this->assertStringContainsString("\nREVERB_BROADCAST_HOST=realtime.internal\n", (string) file_get_contents($environment));
        } finally {
            File::deleteDirectory($temporary);
        }
    }

    private function runDeployFunctions(string $directory): string
    {
        $process = new Process(['bash', $directory.'/run.sh'], $directory, [
            'GEOFLOW_APP_DIR' => $directory,
            'GEOFLOW_NONINTERACTIVE' => '1',
            'GEOFLOW_APP_URL' => 'https://geo.example',
            'GEOFLOW_DB_PASSWORD' => false,
            'GEOFLOW_REDIS_PASSWORD' => false,
            'GEOFLOW_REVERB_SECRET' => false,
        ]);
        $process->mustRun();

        return $process->getOutput().$process->getErrorOutput();
    }

    /** @return array{DB_PASSWORD:string,REDIS_PASSWORD:string,REVERB_APP_SECRET:string} */
    private function environmentValues(string $directory): array
    {
        $values = [];
        foreach (['DB_PASSWORD', 'REDIS_PASSWORD', 'REVERB_APP_SECRET'] as $key) {
            preg_match('/^'.$key.'=(.*)$/m', (string) file_get_contents($directory.'/.env.prod'), $matches);
            $values[$key] = $matches[1] ?? '';
        }

        return $values;
    }
}
