<?php

namespace App\Console\GeoFlowCli;

use App\Support\Api\ManagementOperationRegistry;

final class AccountHandler
{
    public function __construct(private readonly CommandRuntime $runtime) {}

    public function handle(): int
    {
        $args = $this->runtime->context->positionals;
        $command = CommandSpec::resolve($args)['name'];
        if ($command === 'account.info') {
            $this->runtime->writeJson(['version' => CliVersion::VALUE, 'login' => ['permission_sets' => ['account', 'read', 'tasks'], 'password_input' => ['prompt', 'stdin'], 'requires' => ['base-url', 'username', 'profile']], 'account_contract' => ManagementOperationRegistry::ACCOUNT_CONTRACT, 'commands' => array_values(array_filter(array_keys(CommandSpec::all()), fn ($k) => str_starts_with($k, 'account.')))]);

            return 0;
        }
        $options = $this->runtime->context->options;
        if (! isset($options['profile']) && ! isset($options['config'])) {
            throw new CliException('请显式指定账号登录所用的 --profile 或 --config');
        }
        $config = $this->runtime->configuration->resolve($options, true);
        if ($config['base_url_source'] !== 'file:'.$config['profile_path'] || $config['token_source'] !== 'file:'.$config['profile_path']) {
            throw new CliException('请使用同一配置文件内绑定的地址和令牌');
        }
        $management = new ManagementHandler($this->runtime);
        if ($command === 'account.logout') {
            return $management->logout(true);
        }
        $api = $this->runtime->apiClient();
        $session = $api->send('account.session')->payload['data'] ?? [];
        $management->assertIdentity($session, true);
        if (($session['account_contract'] ?? null) !== ManagementOperationRegistry::ACCOUNT_CONTRACT) {
            throw new CliException('账号契约不兼容，请核对客户端与实例');
        }
        if ($command === 'account.catalog' || $command === 'account.describe') {
            $entries = $session['catalog'] ?? [];
            foreach ($session['actions'] ?? [] as $op => $decision) {
                if ($decision !== 'denied') {
                    $entries[$op] = in_array($op, ['tasks.update', 'tasks.enqueue'], true) ? 'preview_required' : 'read';
                }
            }
            if ($command === 'account.describe') {
                $op = $args[2];
                if (! isset($entries[$op])) {
                    throw new CliException('当前版本或账号未开放该操作，请检查账号权限、授权包和发布范围');
                }
                $this->runtime->writeJson(['operation' => $op, 'mode' => $entries[$op], 'target_check_required' => true] + ($session['content_inputs'][$op] ?? []));

                return 0;
            }
            ksort($entries);
            $this->runtime->writeJson(['account_contract' => $session['account_contract'], 'catalog_sha256' => $session['catalog_sha256'], 'rollout' => $session['rollout'], 'operations' => $entries]);

            return 0;
        }
        if ($command === 'account.whoami') {
            $this->runtime->writeJson($session);

            return 0;
        }
        if ($command === 'account.leads.export') {
            if (! isset($session['catalog']['leads.export'])) {
                throw new CliException('当前账号未开放线索导出');
            }

            return $this->exportLeads($api);
        }
        if ($command === 'account.manage') {
            if ($args[2] === 'leads.export') {
                throw new CliException('请使用 account leads export 指定本地文件');
            }
            $action = $args[2];
            $entry = $session['catalog'][$action] ?? null;
            if (! in_array($entry, ['read', 'preview_required'], true)) {
                throw new CliException('当前账号未开放该操作，请查看 account whoami');
            }
            if (in_array($action, ['content.site.permalinks.activate', 'content.site.settings.update', 'content.channels.create', 'content.channels.update', 'content.channels.delete', 'content.channels.secret.reveal', 'content.channels.package.download', 'content.hosted-sites.permalinks.activate', 'content.workspace.protected-actions.execute', 'content.ai-models.create', 'content.ai-models.update', 'content.ai-sources.create', 'content.ai-sources.update', 'content.ai-sources.bindings.upsert-model', 'content.ai-sources.bindings.test', 'content.ai-sources.bindings.update', 'members.quick-client', 'account.password.update'], true) && $this->runtime->requiredOption('input') !== '-' && PHP_OS_FAMILY !== 'Windows') {
                $file = $this->runtime->configuration->expandPath($this->runtime->requiredOption('input'));
                $permissions = @fileperms($file);
                if ($permissions === false || ($permissions & 0077) !== 0 || is_link($file)) {
                    throw new CliException('敏感操作请使用私有输入文件（权限 0600）或标准输入');
                }
            }
            $input = ManagementOperationRegistry::knowledgeDocument($action)
                ? $this->runtime->loadJson($this->runtime->requiredOption('input'), 20 * 1024 * 1024)
                : $this->runtime->jsonBody('input');
            $keys = ManagementOperationRegistry::CREDENTIALS[$action] ?? [];
            if ($keys || isset($options['credentials-file'])) {
                if (! $keys || ! is_array($input['form'] ?? []) || array_intersect_key($input['form'] ?? [], array_flip($keys))) {
                    throw new CliException('凭据须通过专用 --credentials-file 传入，仅限支持的操作');
                }
                if (isset($options['credentials-file']) || $action !== 'content.admins.update') {
                    $credentials = $this->runtime->credentialsFile($this->runtime->requiredOption('credentials-file'));
                    $requiredKeys = $action === 'content.updater.operations.create' ? ['authorization_code'] : $keys;
                    if (array_diff(array_keys($credentials), $keys) || array_diff($requiredKeys, array_keys($credentials)) || array_filter($credentials, fn ($value) => ! is_string($value))) {
                        throw new CliException('凭据字段与操作不符，请核对账号操作说明');
                    }
                    $input['form'] = ($input['form'] ?? []) + $credentials;
                }
            }
            $downloads = [...ManagementOperationRegistry::SITE_DOWNLOADS, 'content.hosted-sites.permalinks.migration-map', 'content.link-pool.dashboard.export', 'content.workspace.media.download', 'content.workspace.attachments.download', 'content.articles.exports.download', 'content.manual-publications.export', 'content.url-changes.download'];
            $upload = $options['upload'] ?? null;
            if (isset($options['upload-list'])) {
                if (! in_array($action, ManagementOperationRegistry::MULTIPLE_UPLOADS, true) || $upload !== null || isset($input['upload'])) {
                    throw new CliException('请为支持批量上传的操作单独提供文件列表');
                }
                $manifest = $this->runtime->jsonBody('upload-list');
                $upload = $manifest['files'] ?? null;
                if (array_keys($manifest) !== ['files'] || ! is_array($upload) || ! array_is_list($upload) || ! $upload) {
                    throw new CliException('请提供非空 files 文件列表');
                }
                $input['upload'] = array_map(function ($path) {
                    if (! is_string($path) || str_contains($path, '://') || is_link($path) || ! is_file($path) || ! is_readable($path)) {
                        throw new CliException('上传文件必须是可读的本地普通文件');
                    }

                    return ['name' => basename($path), 'sha256' => hash_file('sha256', $path)];
                }, $upload);
            } elseif ($upload !== null) {
                if (! in_array($action, ManagementOperationRegistry::UPLOADS, true) || ! is_string($upload) || str_contains($upload, '://') || ! is_file($upload) || is_link($upload) || ! is_readable($upload) || isset($input['upload'])) {
                    throw new CliException('请为上传动作提供可读的普通文件');
                }
                $input['upload'] = ['name' => basename($upload), 'sha256' => hash_file('sha256', $upload)];
            }
            $private = in_array($action, ManagementOperationRegistry::PRIVATE_OUTPUT, true) && ! $this->runtime->flag('dry-run');
            if (isset($options['output']) !== ($private || in_array($action, $downloads, true))) {
                throw new CliException('下载或受保护操作须用 --output 指定新文件');
            }
            $preview = $this->runtime->flag('dry-run');
            $body = ['action' => $action, 'input' => $input];
            if ($entry === 'read' || $preview) {
                if (isset($options['plan']) || isset($options['client-request-id']) || ($entry === 'read' && $preview)) {
                    throw new CliException('查询和预演不能附带提交参数');
                }

                if (isset($options['output'])) {
                    return $this->download($api, $body);
                }
                if ($upload !== null) {
                    $this->runtime->writeJson($api->send('account.action', body: $body + ['mode' => 'preview'], uploadPath: $upload)->payload);

                    return 0;
                }

                return $this->runtime->send('account.action', body: $body + ['mode' => $preview ? 'preview' : 'read']);
            }
            $body += ['mode' => 'apply', 'plan' => $this->runtime->requiredOption('plan')];
            $id = $this->runtime->requiredOption('client-request-id');
            if ($private) {
                $file = $this->runtime->requiredOption('output');
                if (str_contains($file, '://') || file_exists($file) || is_link($file) || ! is_writable(dirname($file))) {
                    throw new CliException('请为受保护操作指定可写目录中的新文件');
                }
            }
            $prepared = OperationJournal::prepare($this->runtime->configuration, $session, $action, $body, $id);
            if ($prepared['repeated']) {
                return $this->lookup($session, $id);
            }
            if ($private) {
                return $this->protectedAction($api, $body, $id, $file, $session, $upload);
            }
            $response = $api->send('account.action', body: $body, clientRequestId: $id, uploadPath: $upload);

            return $this->output($session, $id, $response->payload);
        }
        if ($command === 'account.project.list') {
            return $this->runtime->send('account.projects');
        }
        if ($command === 'account.receipt') {
            return $this->lookup($session, $args[2]);
        }
        if ($command === 'account.region.search') {
            return $this->runtime->send('account.regions', query: [
                'project_id' => $this->runtime->positiveId($this->runtime->requiredOption('project'), '项目 ID'),
                'search' => $this->runtime->requiredOption('search'),
            ]);
        }
        if ($command === 'account.task.list') {
            $query = ['page' => $this->runtime->integerOption('page', 1)];
            if (isset($options['project'])) {
                $query['project_id'] = $this->runtime->positiveId($options['project'], '项目 ID');
            }

            return $this->runtime->send('account.tasks', query: $query);
        }
        $path = ['taskId' => $this->runtime->positiveId($command === 'account.auth.can-i' ? $this->runtime->requiredOption('task') : $args[3], '任务 ID')];
        $body = ['project_id' => $this->runtime->positiveId($this->runtime->requiredOption('project'), '项目 ID')];
        if ($command === 'account.task.get') {
            return $this->runtime->send('account.show', $path, $body);
        }
        if ($command === 'account.auth.can-i') {
            return $this->runtime->send('account.review', $path, body: $body + ['action' => $args[3]]);
        }
        $update = $command === 'account.task.update';
        if ($update) {
            $body['changes'] = $this->runtime->jsonBody('input');
            if ($this->runtime->flag('dry-run')) {
                if (isset($options['plan']) || isset($options['client-request-id'])) {
                    throw new CliException('预演不能提交执行计划');
                }

                return $this->runtime->send('account.preview', $path, body: $body);
            }
        }
        $body['plan'] = $this->runtime->requiredOption('plan');
        $requestId = $this->runtime->requiredOption('client-request-id');
        $action = $update ? 'tasks.update' : 'tasks.enqueue';
        $prepared = OperationJournal::prepare($this->runtime->configuration, $session, $action, ['path' => $path, 'body' => $body], $requestId);
        if ($prepared['repeated']) {
            return $this->lookup($session, $requestId);
        }
        $response = $api->send($update ? 'account.update' : 'account.enqueue', $path, body: $body, clientRequestId: $requestId);

        return $this->output($session, $requestId, $response->payload);
    }

    private function protectedAction(ApiClient $api, array $body, string $id, string $file, array $session, ?string $upload): int
    {
        $mask = umask(0077);
        try {
            $stream = @fopen($file, 'xb');
        } finally {
            umask($mask);
        }
        if (! $stream) {
            throw new CliException('无法创建私有文件，尚未提交操作');
        }
        $saved = false;
        try {
            $payload = $api->send('account.action', body: $body, clientRequestId: $id, uploadPath: $upload)->payload;
            $secret = $payload['data']['result']['one_time_secret'] ?? null;
            $encoded = $payload['data']['result']['one_time_file'] ?? null;
            unset($payload['data']['result']['one_time_secret'], $payload['data']['result']['one_time_file']);
            if ($encoded !== null) {
                $secret = base64_decode($encoded, true);
                if ($secret === false || strlen($secret) !== $payload['data']['result']['size'] || ! hash_equals($payload['data']['result']['sha256'], hash('sha256', $secret))) {
                    throw new CliException('交付文件校验失败，请核对回执');
                }
            }
            if (is_string($secret) && $secret !== '') {
                if (fwrite($stream, $secret) !== strlen($secret) || ! fflush($stream)) {
                    throw new CliException('操作已执行，私有文件保存失败，请核对回执并按需撤销密钥');
                }
                $saved = true;
                $payload['data']['result'][$encoded === null ? 'secret_file' : 'output_file'] = $file;
            }

            return $this->output($session, $id, $payload);
        } finally {
            fclose($stream);
            if (! $saved) {
                @unlink($file);
            }
        }
    }

    private function download(ApiClient $api, array $body): int
    {
        $file = $this->runtime->requiredOption('output');
        $dir = realpath(dirname($file));
        if (! $dir || ! is_writable($dir) || file_exists($file) || is_link($file) || str_contains($file, '://') || isset($body['input']['offset'])) {
            throw new CliException('请指定可写目录中的新文件，偏移由 CLI 管理');
        }
        $tmp = tempnam($dir, '.geoflow-');
        if (! $tmp) {
            throw new CliException('暂存失败');
        }
        $offset = 0;
        $hash = null;
        try {
            do {
                $body['input']['offset'] = $offset;
                $chunk = $api->send('account.action', body: $body + ['mode' => 'read'])->payload['data'] ?? [];
                $bytes = base64_decode($chunk['bytes'] ?? '', true);
                $hash ??= $chunk['sha256'] ?? '';
                if (! is_string($bytes) || $hash !== ($chunk['sha256'] ?? null) || file_put_contents($tmp, $bytes, FILE_APPEND) !== strlen($bytes)) {
                    throw new CliException('内容已变化或写入失败');
                }
                $offset += strlen($bytes);
                if (isset($chunk['next']) && ($bytes === '' || $offset !== $chunk['next'])) {
                    throw new CliException('下载位置不一致');
                }
            } while (isset($chunk['next']));
            if ($offset !== ($chunk['size'] ?? null) || ! hash_equals($hash, hash_file('sha256', $tmp)) || ! @link($tmp, $file)) {
                throw new CliException('下载校验失败或目标已存在');
            }
        } finally {
            unlink($tmp);
        }
        $this->runtime->writeJson(['file' => $file, 'size' => $offset, 'sha256' => $hash]);

        return 0;
    }

    private function exportLeads(ApiClient $api): int
    {
        $input = $this->runtime->jsonBody('input');
        $file = $this->runtime->requiredOption('output');
        $dir = realpath(dirname($file));
        if (! $dir || ! is_writable($dir) || file_exists($file) || is_link($file) || str_contains($file, '://') || array_key_exists('after_id', $input)) {
            throw new CliException('请指定可写目录下的新文件，分页由 CLI 管理');
        }
        $tmp = tempnam($dir, '.leads-');
        if (! $tmp) {
            throw new CliException('无法暂存导出结果');
        }
        $rows = 0;
        $cursor = 0;
        try {
            do {
                $body = ['action' => 'leads.export', 'mode' => 'read', 'input' => $input + ['after_id' => $cursor]];
                $chunk = $api->send('account.action', body: $body)->payload['data'] ?? [];
                $csv = base64_decode($chunk['csv_base64'] ?? '', true);
                $next = $chunk['next_id'] ?? null;
                if (! $csv || ! is_int($chunk['count'] ?? null) || ! array_key_exists('next_id', $chunk) ||
                   ($next !== null && (! is_int($next) || $next <= $cursor)) ||
                   file_put_contents($tmp, $csv, FILE_APPEND) !== strlen($csv)) {
                    throw new CliException('线索导出不完整');
                }
                $rows += $chunk['count'];
                $cursor = $next;
            } while ($cursor !== null);
            if (! @link($tmp, $file)) {
                throw new CliException('无法创建目标文件，请检查目录及文件名');
            }
        } finally {
            unlink($tmp);
        }
        $this->runtime->writeJson(['count' => $rows, 'file' => $file]);

        return 0;
    }

    private function lookup(array $session, string $requestId): int
    {
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{7,127}$/D', $requestId)) {
            throw new CliException('请求 ID 无效');
        }
        try {
            $response = $this->runtime->apiClient()->send('account.receipt', ['requestId' => $requestId]);
        } catch (ApiException $exception) {
            if ($exception->httpStatus === 404 && OperationJournal::isPrepared($this->runtime->configuration, $session, $requestId)) {
                throw new CliException('操作结果未知，请核对业务状态，未重新提交');
            }
            throw $exception;
        }

        return $this->output($session, $requestId, $response->payload);
    }

    private function output(array $session, string $requestId, array $payload): int
    {
        $receipt = $payload['data'] ?? [];
        OperationJournal::recordResponse($this->runtime->configuration, $session, $receipt, $requestId);
        $this->runtime->writeJson($payload);

        return in_array($receipt['state'], ['succeeded', 'queued', 'running'], true) ? 0 : 1;
    }
}
