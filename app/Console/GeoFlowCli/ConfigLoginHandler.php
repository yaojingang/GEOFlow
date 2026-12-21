<?php

namespace App\Console\GeoFlowCli;

use App\Support\Api\ManagementOperationRegistry;

final class ConfigLoginHandler
{
    public function __construct(private readonly CommandRuntime $runtime) {}

    public function handle(string $command): int
    {
        return $command === 'login' ? $this->login() : $this->config();
    }

    private function config(): int
    {
        $action = $this->runtime->context->positionals[1];
        if ($action === 'show') {
            $config = $this->runtime->configuration->resolve($this->runtime->context->options, false);
            $this->runtime->writeConfigWarnings($config);
            $this->runtime->writeJson([
                'config_files' => $config['config_files'],
                'base_url' => $config['base_url'],
                'base_url_source' => $config['base_url_source'],
                'token_masked' => SecretRedactor::mask(isset($config['token']) ? (string) $config['token'] : null),
                'token_source' => $config['token_source'],
                'timeout' => $config['timeout'],
                'timeout_source' => $config['timeout_source'],
                'allow_insecure_http' => $config['allow_insecure_http'],
                'allow_insecure_http_source' => $config['allow_insecure_http_source'],
                'endpoint_source_type' => $config['endpoint_source_type'],
                'credential_source_type' => $config['credential_source_type'],
                'credential_binding' => $config['credential_binding'],
                'credential_binding_valid' => $config['credential_binding_valid'],
            ]);

            return 0;
        }

        $path = $this->runtime->targetConfigPath();
        $allowInsecureHttp = $this->runtime->flag('allow-insecure-http');
        $baseUrl = BaseUrlPolicy::validate($this->runtime->requiredOption('base-url'), $allowInsecureHttp);
        $token = trim((string) ($this->runtime->context->options['token'] ?? ''));
        if ($token === '') {
            $token = $this->environmentToken();
        }
        if ($token === '' && ! $this->runtime->context->input->isInteractive()) {
            throw new CliException('缺少 token。请使用 GEOFLOW_TOKEN/GEOFLOW_API_TOKEN/--token-stdin；交互模式会使用隐藏提示');
        }
        if ($token === '') {
            $token = $this->runtime->prompt('API Token: ', true);
        }
        if ($token === '') {
            throw new CliException('token 不能为空');
        }

        $timeout = $this->runtime->integerOption('timeout', 30);
        $payload = [
            'base_url' => $baseUrl,
            'token' => $token,
            'timeout' => $timeout,
            'allow_insecure_http' => $allowInsecureHttp,
        ];
        $warnings = $this->runtime->configuration->withLock(
            $path,
            function (string $lockedPath) use ($payload): array {
                if (is_file($lockedPath) && ! $this->runtime->flag('force')) {
                    throw new CliException("配置文件已存在，使用 --force 覆盖: {$lockedPath}");
                }

                return $this->runtime->configuration->saveLocked($lockedPath, $payload);
            },
        );
        foreach ($warnings as $warning) {
            $this->runtime->context->errorOutput->writeln(SecretRedactor::text($warning));
        }
        $this->runtime->writeJson([
            'saved' => true,
            'config_file' => $path,
            'base_url' => $baseUrl,
            'token_masked' => SecretRedactor::mask($token),
            'timeout' => $timeout,
            'allow_insecure_http' => $allowInsecureHttp,
        ]);

        return 0;
    }

    private function login(): int
    {
        $path = $this->runtime->targetConfigPath();
        if (is_file($path) && ! $this->runtime->flag('force')) {
            throw new CliException("配置文件已存在，登录前请传入 --force 允许覆盖: {$path}");
        }
        $config = $this->runtime->configuration->resolve($this->runtime->context->options, false);
        $this->runtime->deferConfigWarnings($config);
        if (! is_string($config['base_url']) || $config['base_url'] === '') {
            throw new CliException('缺少系统地址，请传入 --base-url 或提供配置');
        }

        $usesImplicitLocalTarget = $config['profile_source'] === 'local'
            && ! array_key_exists('base-url', $this->runtime->context->options)
            && ! array_key_exists('config', $this->runtime->context->options);
        if ($usesImplicitLocalTarget) {
            if (! $this->runtime->context->input->isInteractive()) {
                throw new CliException('非交互登录使用 cwd 配置时必须显式传入 --base-url 或 --config');
            }
            if (! $this->runtime->confirm('即将向 '.$config['base_url'].' 发送登录凭据，确认继续？ [y/N] ')) {
                throw new CliException('登录操作已取消');
            }
        }

        $username = trim((string) ($this->runtime->context->options['username'] ?? ''));
        if ($username === '') {
            $username = $this->runtime->prompt('管理员用户名: ');
        }
        if ($this->runtime->flag('password-stdin') && array_key_exists('password', $this->runtime->context->options)) {
            throw new CliException('--password 和 --password-stdin 不能同时使用');
        }
        $password = $this->runtime->flag('password-stdin')
            ? $this->runtime->readSecretLine('password')
            : (string) ($this->runtime->context->options['password'] ?? '');
        if ($password === '' && ! $this->runtime->context->input->isInteractive()) {
            throw new CliException('缺少密码。请使用 --password-stdin；交互模式会使用隐藏提示');
        }
        if ($password === '') {
            $password = $this->runtime->prompt('管理员密码: ', true);
        }
        if ($username === '' || $password === '') {
            throw new CliException('用户名和密码不能为空');
        }

        $result = $this->runtime->configuration->withLock(
            $path,
            function (string $lockedPath) use ($config, $username, $password): array {
                if (is_file($lockedPath) && ! $this->runtime->flag('force')) {
                    throw new CliException("配置文件已存在，登录前请传入 --force 允许覆盖: {$lockedPath}");
                }

                $loginBody = ['username' => $username, 'password' => $password];
                $account = isset($this->runtime->context->options['permission-set']);
                if ($account) {
                    $set = $this->runtime->requiredOption('permission-set');
                    if (! isset($this->runtime->context->options['profile']) && ! isset($this->runtime->context->options['config'])) {
                        throw new CliException('账号模式需要显式指定 --profile 或 --config');
                    }
                    if (! in_array($set, ['account', 'tasks', 'read'], true) || isset($this->runtime->context->options['scopes']) || isset($this->runtime->context->options['password'])) {
                        throw new CliException('账号模式请选择 account、tasks 或 read，使用安全密码输入且不混用 --scopes');
                    }
                    $loginBody['permission_set'] = $set;
                }
                if (isset($this->runtime->context->options['scopes'])) {
                    $loginBody['requested_scopes'] = array_values(array_unique(array_map('trim', explode(',', $this->runtime->requiredOption('scopes')))));
                }
                $apiResult = $this->runtime->client(
                    $config['base_url'],
                    null,
                    $config['timeout'],
                )->send($account ? 'account.login' : 'auth.login', body: $loginBody);
                $returnedToken = $apiResult->payload['data']['token'] ?? null;
                $token = is_string($returnedToken) ? trim($returnedToken) : '';
                if ($token === '' || preg_match('/[\x00-\x1F\x7F]/', $token) === 1) {
                    throw new CliException('登录成功，但服务端没有返回 token');
                }
                try {
                    if ($account && (($apiResult->payload['data']['account_contract'] ?? null) !== ManagementOperationRegistry::ACCOUNT_CONTRACT || ($apiResult->payload['data']['scopes'] ?? []) !== [$set])) {
                        throw new CliException('账号契约或授权包不匹配');
                    }
                    if (isset($loginBody['requested_scopes'])) {
                        $requested = $loginBody['requested_scopes'];
                        $granted = $apiResult->payload['data']['scopes'] ?? [];
                        $granted = is_array($granted) && array_is_list($granted)
                            && count(array_filter($granted, static fn (mixed $scope): bool => is_string($scope) && $scope !== '')) === count($granted)
                            ? $granted : [];
                        sort($requested);
                        sort($granted);
                        if ($requested !== $granted) {
                            throw new CliException('目标实例未按请求授予权限，请升级实例或调整 --scopes');
                        }
                    }
                    $instanceId = $apiResult->payload['data']['instance_id'] ?? null;
                    $adminId = $apiResult->payload['data']['admin']['id'] ?? null;
                    if (($instanceId !== null && (! is_string($instanceId) || trim($instanceId) === '' || strlen($instanceId) > 128))
                        || ($adminId !== null && ((! is_int($adminId) && ! is_string($adminId)) || filter_var($adminId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false))
                        || (($account || isset($loginBody['requested_scopes'])) && ($instanceId === null || $adminId === null))) {
                        throw new CliException('服务端没有返回有效的实例和账号身份，未保存登录');
                    }
                    $warnings = $this->runtime->configuration->saveLocked($lockedPath, [
                        'base_url' => $config['base_url'],
                        'token' => $token,
                        'instance_id' => $instanceId,
                        'recovery_epoch' => ApiClient::recoveryEpoch($apiResult->payload['data'] ?? []),
                        'admin_id' => $adminId !== null ? (string) $adminId : null,
                        'timeout' => $config['timeout'],
                        'allow_insecure_http' => $config['allow_insecure_http'],
                    ]);
                } catch (\Throwable $exception) {
                    try {
                        try {
                            $cleanup = $this->runtime->client($config['base_url'], $token, $config['timeout'], ApiClient::recoveryEpoch($apiResult->payload['data'] ?? []));
                        } catch (CliException) {
                            $cleanup = $this->runtime->client($config['base_url'], $token, $config['timeout']);
                            $cleanup->send($account ? 'account.session' : 'auth.session');
                        }
                        $revoked = ($cleanup->send($account ? 'account.logout' : 'auth.logout')->payload['data']['revoked'] ?? false) === true;
                    } catch (\Throwable) {
                        $revoked = false;
                    }
                    if (! $revoked) {
                        $this->runtime->context->deferWarnings(['远端新令牌撤销未确认，请在目标后台检查。']);
                        $this->runtime->context->flushWarnings();
                    }
                    throw $exception;
                }

                return ['api_result' => $apiResult, 'token' => $token, 'warnings' => $warnings];
            },
        );

        $this->runtime->context->deferWarnings($result['warnings']);
        $this->runtime->context->flushWarnings();
        $this->runtime->writeJson([
            'logged_in' => true,
            'config_file' => $path,
            'base_url' => $config['base_url'],
            'token_masked' => SecretRedactor::mask($result['token']),
            'instance_id' => $result['api_result']->payload['data']['instance_id'] ?? null,
            'scopes' => $result['api_result']->payload['data']['scopes'] ?? [],
            'admin' => $result['api_result']->payload['data']['admin'] ?? null,
            'expires_at' => $result['api_result']->payload['data']['expires_at'] ?? null,
        ]);

        return 0;
    }

    private function environmentToken(): string
    {
        foreach (['GEOFLOW_TOKEN', 'GEOFLOW_API_TOKEN'] as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return '';
    }
}
