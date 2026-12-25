<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class InfrastructureGatewayConfigurationTest extends TestCase
{
    public function test_local_compose_exposes_only_the_nginx_gateway_for_http_and_reverb(): void
    {
        $compose = $this->read('docker-compose.yml');
        $init = $this->serviceBlock($compose, 'init', 'app');
        $app = $this->serviceBlock($compose, 'app', 'web');
        $web = $this->serviceBlock($compose, 'web', 'queue');
        $reverb = $this->serviceBlock($compose, 'reverb', null);

        self::assertStringContainsString('TRUSTED_PROXIES: "${TRUSTED_PROXIES:-REMOTE_ADDR}"', $init);
        self::assertStringContainsString('TRUSTED_PROXIES: "${TRUSTED_PROXIES:-REMOTE_ADDR}"', $app);
        self::assertStringNotContainsString("\n    ports:", $app);
        self::assertStringContainsString('"--no-reload"', $app);
        self::assertStringContainsString('"127.0.0.1:${APP_PORT:-18080}:80"', $web);
        self::assertStringContainsString('GEOFLOW_FORWARDED_PREFIX: "${GEOFLOW_FORWARDED_PREFIX:-}"', $web);
        self::assertStringContainsString('./docker/nginx/local.conf:/etc/nginx/templates/default.conf.template:ro', $web);
        self::assertStringNotContainsString("\n    ports:", $reverb);
        self::assertStringContainsString("\n    expose:\n      - \"8080\"", $reverb);
        self::assertStringNotContainsString("\n  horizon:\n", $compose);
    }

    public function test_fresh_checkout_configuration_matches_the_documented_local_gateway(): void
    {
        $localEnvironment = $this->read('.env.example');
        $uiV3Environment = $this->read('.env.ui-v3.example');
        $productionEnvironment = $this->read('.env.prod.example');
        $deploymentGuide = $this->read('docs/deployment/DEPLOYMENT.md');
        $readme = $this->read('README.md');

        self::assertStringContainsString('APP_URL=http://localhost:18080', $localEnvironment);
        self::assertStringContainsString('SITE_URL="${APP_URL}"', $localEnvironment);
        self::assertStringContainsString('APP_PORT=18080', $localEnvironment);
        self::assertStringContainsString('ADMIN_BASE_PATH=geo_admin', $localEnvironment);
        self::assertStringContainsString('GEOFLOW_PRIMARY_HOSTS=localhost', $localEnvironment);
        self::assertStringContainsString('REVERB_HOST=localhost', $localEnvironment);
        self::assertStringContainsString('REVERB_PORT=18080', $localEnvironment);
        self::assertStringContainsString('REVERB_SCHEME=http', $localEnvironment);
        self::assertStringContainsString('REVERB_ALLOWED_ORIGINS=localhost', $localEnvironment);
        self::assertStringContainsString("\nGEOFLOW_FORWARDED_PREFIX=\n", $localEnvironment);
        self::assertStringContainsString("\nGEOFLOW_FORWARDED_PREFIX=\n", $uiV3Environment);
        self::assertStringContainsString('GEOFLOW_FORWARDED_PREFIX=/wiki', $deploymentGuide);
        self::assertStringContainsString('升级后应先补充此变量，再重建 `web` 容器', $deploymentGuide);
        self::assertStringContainsString('http://localhost:18080', $readme);
        self::assertStringContainsString('http://localhost:18080/geo_admin/login', $readme);

        self::assertStringContainsString('APP_URL=https://your-domain.com', $productionEnvironment);
        self::assertStringContainsString(
            'GEOFLOW_PRIMARY_HOSTS=your-domain.com,www.your-domain.com',
            $productionEnvironment,
        );
    }

    public function test_ui_v3_compose_uses_the_local_nginx_template_mount(): void
    {
        $compose = $this->read('docker-compose.ui-v3.yml');
        $web = $this->serviceBlock($compose, 'web', 'queue');

        self::assertStringContainsString('./docker/nginx/local.conf:/etc/nginx/templates/default.conf.template:ro', $web);
        self::assertStringNotContainsString('/etc/nginx/conf.d/default.conf', $web);
    }

    public function test_local_nginx_serves_fingerprinted_assets_and_same_origin_reverb(): void
    {
        $nginx = $this->read('docker/nginx/local.conf');

        self::assertStringContainsString('location ^~ /build/assets/', $nginx);
        self::assertStringContainsString('max-age=31536000, immutable', $nginx);
        $this->assertPwaAssetsRemainRevalidatable($nginx);
        self::assertStringContainsString('location ^~ /reverb/app/ {', $nginx);
        self::assertStringContainsString('proxy_set_header Upgrade $http_upgrade;', $nginx);
        self::assertStringContainsString('set $geoflow_reverb reverb:8080;', $nginx);
        self::assertStringContainsString('add_header Cache-Control "no-store" always;', $nginx);
        self::assertStringContainsString(<<<'NGINX'
map $http_x_forwarded_proto $geoflow_forwarded_proto {
    default $scheme;
    ~*^http$ http;
    ~*^https$ https;
}
NGINX, $nginx);
        self::assertStringContainsString('map $http_x_forwarded_port $geoflow_forwarded_port_header {', $nginx);
        self::assertStringContainsString(<<<'NGINX'
map "$geoflow_forwarded_port_header:$geoflow_host_port:$geoflow_forwarded_proto" $geoflow_forwarded_port {
    ~^([0-9]+): $1;
    ~^:([0-9]+): $1;
    ~^::https$ 443;
    default $server_port;
}
NGINX, $nginx);
        $proxyLocations = [
            $this->nginxLocationBlock($nginx, 'location ^~ /reverb/app/ {'),
            $this->nginxLocationBlock($nginx, 'location @geoflow_app {'),
        ];

        foreach ($proxyLocations as $location) {
            self::assertSame(1, substr_count($location, 'proxy_set_header X-Forwarded-Proto $geoflow_forwarded_proto;'));
            self::assertSame(1, substr_count($location, 'proxy_set_header X-Forwarded-Port $geoflow_forwarded_port;'));
            self::assertSame(1, substr_count($location, 'proxy_set_header X-Forwarded-Prefix $geoflow_forwarded_prefix;'));
            self::assertStringNotContainsString('proxy_set_header X-Forwarded-Proto $scheme;', $location);
        }
    }

    public function test_local_nginx_accepts_only_valid_forwarded_ports(): void
    {
        $nginx = $this->read('docker/nginx/local.conf');
        $forwardedPortPattern = $this->nginxMapPattern(
            $nginx,
            'map $http_x_forwarded_port $geoflow_forwarded_port_header {',
            '$http_x_forwarded_port',
        );
        $hostPortPattern = $this->nginxMapPattern(
            $nginx,
            'map $http_host $geoflow_host_port {',
            '$1',
        );

        foreach ([
            '1', '80', '443', '8443',
            '9999', '10000', '59999', '60000',
            '64999', '65000', '65499', '65500',
            '65529', '65530', '65535',
        ] as $port) {
            self::assertSame(1, preg_match($forwardedPortPattern, $port), "Forwarded port {$port} should be accepted.");
            self::assertSame(1, preg_match($hostPortPattern, "geo.example.com:{$port}"), "Host port {$port} should be accepted.");
        }

        foreach (['', '0', '00080', '65536', '99999', '443, 80', 'invalid'] as $port) {
            self::assertSame(0, preg_match($forwardedPortPattern, $port), "Forwarded port {$port} should be rejected.");
            self::assertSame(0, preg_match($hostPortPattern, "geo.example.com:{$port}"), "Host port {$port} should be rejected.");
        }
    }

    public function test_local_nginx_accepts_only_bounded_single_segment_forwarded_prefixes(): void
    {
        $nginx = $this->read('docker/nginx/local.conf');
        $forwardedPrefixPattern = $this->nginxMapPattern(
            $nginx,
            'map "${GEOFLOW_FORWARDED_PREFIX}" $geoflow_forwarded_prefix {',
            '"${GEOFLOW_FORWARDED_PREFIX}"',
        );

        self::assertStringNotContainsString('$http_x_forwarded_prefix', $nginx);

        foreach (['/docs', '/wiki-1', '/site_v2', '/a.b~c', '/'.str_repeat('a', 64)] as $prefix) {
            self::assertSame(1, preg_match($forwardedPrefixPattern, $prefix), "Forwarded prefix {$prefix} should be accepted.");
        }

        foreach (['', '/', '/docs/', '/docs/admin', '/../', '//evil', 'https://evil', '/中文', '/'.str_repeat('a', 65)] as $prefix) {
            self::assertSame(0, preg_match($forwardedPrefixPattern, $prefix), "Forwarded prefix {$prefix} should be rejected.");
        }
    }

    public function test_fresh_checkout_uses_an_inert_broadcast_default_until_the_environment_enables_reverb(): void
    {
        $broadcasting = $this->read('config/broadcasting.php');
        $localEnvironment = $this->read('.env.example');
        $productionEnvironment = $this->read('.env.prod.example');

        self::assertStringContainsString("env('BROADCAST_CONNECTION', 'null')", $broadcasting);
        self::assertStringContainsString('BROADCAST_CONNECTION=reverb', $localEnvironment);
        self::assertStringContainsString('BROADCAST_CONNECTION=reverb', $productionEnvironment);
    }

    public function test_public_gateways_do_not_forward_the_reverb_management_api(): void
    {
        foreach (['docker/nginx/default.conf.template', 'docker/nginx/local.conf'] as $path) {
            $nginx = $this->read($path);

            self::assertSame(1, preg_match_all('~^\s*location [^\n]*/reverb/[^\n]*\{~m', $nginx, $locations), $path);
            self::assertSame('location ^~ /reverb/app/ {', trim($locations[0][0]), $path);
        }
    }

    public function test_production_compose_passes_every_nginx_template_variable(): void
    {
        preg_match_all('/\$\{(GEOFLOW_NGINX_[A-Z_]+)\}/', $this->read('docker/nginx/default.conf.template'), $variables);
        $variables = array_unique($variables[1]);
        self::assertContains('GEOFLOW_NGINX_CITY_SUBSITE_WILDCARDS', $variables);

        foreach (['docker-compose.prod.yml', 'docker-compose.prebuilt.yml'] as $path) {
            $web = $this->serviceBlock($this->read($path), 'web', 'queue');
            foreach ($variables as $variable) {
                self::assertStringContainsString("\n      {$variable}: \"\${{$variable}:-", $web, $path);
            }
            // 空值会渲染出无效的 server_name，Nginx 将无法启动。
            self::assertStringContainsString('${GEOFLOW_NGINX_CITY_SUBSITE_WILDCARDS:-invalid}', $web, $path);
        }
        self::assertStringContainsString("\nGEOFLOW_NGINX_CITY_SUBSITE_WILDCARDS=\n", $this->read('.env.prod.example'));
    }

    public function test_harness_callbacks_use_a_container_only_port(): void
    {
        $nginx = $this->read('docker/nginx/default.conf.template');
        $start = strpos($nginx, "    listen 8081;\n");
        self::assertNotFalse($start);
        $internal = substr($nginx, $start, strpos($nginx, "\n}\n", $start) - $start);
        self::assertStringContainsString('location ^~ /internal/ai-harness/ {', $internal);
        self::assertStringContainsString("location / {\n        return 404;", $internal);
        self::assertStringContainsString('fastcgi_param HTTP_HOST "${GEOFLOW_NGINX_PRIMARY_HOST}";', $internal);
        self::assertStringNotContainsString('GEOFLOW_PUBLIC_ENTRY', $internal);
        self::assertSame(1, substr_count($nginx, '/internal/ai-harness/'));

        // 公开入口共用的片段拒绝内部路径，并给每个 PHP 请求带上公开入口标记。
        $public = $this->read('docker/nginx/geoflow-app.conf');
        self::assertStringContainsString("internal/ai-harness(?:/|$) {\n    return 404;", $public);
        self::assertSame(substr_count($public, 'fastcgi_pass '), substr_count($public, 'fastcgi_param GEOFLOW_PUBLIC_ENTRY 1;'));

        // 开发编排使用同样的内部端口，本机入口拒绝内部路径。
        [$localPublic, $localInternal] = explode("    listen 8081;\n", $this->read('docker/nginx/local.conf'));
        self::assertStringContainsString("location ^~ /internal/ai-harness/ {\n        return 404;", $localPublic);
        self::assertStringContainsString("location / {\n        return 404;", $localInternal);
        self::assertStringContainsString('proxy_set_header Host "${GEOFLOW_AI_HARNESS_CALLBACK_HOST}";', $localInternal);
        $development = $this->read('docker-compose.yml');
        self::assertStringContainsString('GEOFLOW_AI_HARNESS_CALLBACK_HOST: "${GEOFLOW_AI_HARNESS_CALLBACK_HOST:-localhost}"', $this->serviceBlock($development, 'web', 'queue'));
        self::assertStringContainsString('GEOFLOW_LARAVEL_INTERNAL_URL: "http://web:8081"', $this->serviceBlock($development, 'harness', null));

        foreach (['docker-compose.prod.yml', 'docker-compose.prebuilt.yml'] as $path) {
            $compose = $this->read($path);
            $harness = $this->serviceBlock($compose, 'harness', null);
            self::assertStringContainsString('GEOFLOW_LARAVEL_INTERNAL_URL: "http://web:8081"', $harness, $path);
            self::assertStringContainsString("\n    stop_signal: SIGTERM\n", $harness, $path);
            self::assertStringNotContainsString(':8081"', $this->serviceBlock($compose, 'web', 'queue'), $path);
        }
    }

    public function test_the_harness_runtime_reads_the_secret_documented_for_laravel(): void
    {
        self::assertStringContainsString("env('GEOFLOW_AI_HARNESS_SECRET'", $this->read('config/ai-workspace.php'));
        self::assertStringContainsString('process.env.GEOFLOW_AI_HARNESS_SECRET', $this->read('packages/geoflow-harness/src/server.ts'));

        $production = $this->read('.env.prod.example');
        foreach (["GEOFLOW_AI_HARNESS_ENABLED=false\n", "GEOFLOW_AI_HARNESS_URL=http://harness:3081\n", "GEOFLOW_AI_HARNESS_SECRET=\n"] as $setting) {
            self::assertStringContainsString("\n".$setting, $production);
        }
    }

    public function test_production_nginx_keeps_security_headers_where_a_location_overrides_them(): void
    {
        $nginx = $this->read('docker/nginx/default.conf.template');

        // 默认 location 直接返回 /storage 等静态文件；声明了 add_header 就不再继承上级响应头。
        $location = $this->nginxLocationBlock($nginx, 'location / {');
        self::assertStringContainsString('try_files $uri $uri/ /index.php?$query_string;', $location);
        self::assertStringContainsString('add_header X-Content-Type-Options nosniff always;', $location);
        self::assertStringContainsString('add_header X-Frame-Options SAMEORIGIN always;', $location);
        self::assertStringContainsString('add_header Referrer-Policy strict-origin-when-cross-origin always;', $location);
    }

    public function test_production_nginx_does_not_mark_mutable_assets_as_immutable(): void
    {
        $nginx = $this->read('docker/nginx/default.conf.template');

        self::assertStringContainsString('location ^~ /build/assets/', $nginx);
        self::assertStringContainsString('max-age=31536000, immutable', $nginx);
        self::assertStringContainsString('max-age=300', $nginx);
        $this->assertPwaAssetsRemainRevalidatable($nginx);

        $mutableAssets = substr(
            $nginx,
            (int) strpos($nginx, 'location ~* \\.(?:css|js'),
            (int) strpos($nginx, 'location / {') - (int) strpos($nginx, 'location ~* \\.(?:css|js'),
        );

        self::assertStringNotContainsString('immutable', $mutableAssets);
    }

    public function test_candidate_and_production_seed_entrypoints_cannot_import_demo_content(): void
    {
        $candidateEnvironment = $this->read('.env.ui-v3.example');
        $databaseSeeder = $this->read('database/seeders/DatabaseSeeder.php');
        $installCommand = $this->read('app/Console/Commands/GeoFlowInstallCommand.php');

        self::assertStringContainsString('GEOFLOW_SEED_FRONTEND_DEMO=false', $candidateEnvironment);
        self::assertStringContainsString('GEOFLOW_SEED_FRONTEND_DEMO_OVERWRITE=false', $candidateEnvironment);
        self::assertStringNotContainsString('FrontendDemoSeeder', $databaseSeeder);
        self::assertStringNotContainsString('seed_frontend_demo', $databaseSeeder);
        self::assertStringNotContainsString('FrontendDemoSeeder', $installCommand);
        self::assertStringNotContainsString('seed_frontend_demo', $installCommand);
    }

    private function read(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__, 2).'/'.$path);
        self::assertIsString($contents);

        return $contents;
    }

    private function nginxMapPattern(string $nginx, string $mapDeclaration, string $result): string
    {
        $mapStart = strpos($nginx, $mapDeclaration);
        self::assertNotFalse($mapStart);
        $mapEnd = strpos($nginx, "\n}", $mapStart);
        self::assertNotFalse($mapEnd);
        $map = substr($nginx, $mapStart, $mapEnd - $mapStart);
        self::assertIsString($map);
        self::assertStringContainsString('default "";', $map);

        $matched = preg_match('/"~(?<pattern>[^"]+)"\\s+'.preg_quote($result, '/').';/', $map, $matches);
        self::assertSame(1, $matched);

        return '~'.str_replace('~', '\\~', $matches['pattern']).'~D';
    }

    private function nginxLocationBlock(string $nginx, string $declaration): string
    {
        $locationStart = strpos($nginx, "    {$declaration}\n");
        self::assertNotFalse($locationStart, "Missing {$declaration} location.");
        $locationEnd = strpos($nginx, "\n    }", $locationStart);
        self::assertNotFalse($locationEnd, "Missing closing brace for {$declaration} location.");

        return substr($nginx, $locationStart, $locationEnd - $locationStart + strlen("\n    }"));
    }

    private function assertPwaAssetsRemainRevalidatable(string $nginx): void
    {
        self::assertStringContainsString('location = /manifest.webmanifest', $nginx);
        self::assertStringContainsString('location = /service-worker.js', $nginx);
        self::assertStringContainsString('default_type application/manifest+json;', $nginx);
        self::assertStringContainsString('add_header Service-Worker-Allowed "/" always;', $nginx);
        self::assertGreaterThanOrEqual(2, substr_count($nginx, 'no-cache, max-age=0, must-revalidate'));
    }

    private function serviceBlock(string $compose, string $service, ?string $nextService): string
    {
        $start = strpos($compose, "\n  {$service}:\n");
        self::assertNotFalse($start, "Missing {$service} service.");

        if ($nextService === null) {
            return substr($compose, (int) $start);
        }

        $end = strpos($compose, "\n  {$nextService}:\n", (int) $start + 1);
        self::assertNotFalse($end, "Missing {$nextService} service after {$service}.");

        return substr($compose, (int) $start, (int) $end - (int) $start);
    }
}
