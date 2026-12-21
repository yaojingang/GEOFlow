<?php

namespace App\Console\GeoFlowCli;

use App\Support\Api\ManagementOperationRegistry;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

class ApiClient
{
    public const MAX_RESPONSE_BYTES = 5 * 1024 * 1024;

    private bool $responseLimitExceeded = false;

    private bool $unsupportedResponseEncoding = false;

    private bool $recoveryDiscovered = false;

    public function __construct(
        private readonly HttpFactory $httpFactory,
        private readonly string $baseUrl,
        private readonly ?string $token,
        private readonly int $timeout,
        private ?string $recoveryEpoch = null,
        private readonly bool $discoverRecoveryBeforeWrite = false,
    ) {}

    /**
     * @param  array<string,int|string>  $pathParameters
     * @param  array<string,mixed>  $query
     * @param  array<string,mixed>|null  $body
     */
    public function send(
        string $operationName,
        array $pathParameters = [],
        array $query = [],
        ?array $body = null,
        ?string $idempotencyKey = null,
        string|array|null $uploadPath = null,
        ?string $clientRequestId = null,
        ?float $timeoutSeconds = null,
    ): ApiResult {
        $this->responseLimitExceeded = false;
        $this->unsupportedResponseEncoding = false;
        $operation = ManagementOperationRegistry::account()[$operationName]
            ?? ManagementOperationRegistry::all()[$operationName]
            ?? OperationRegistry::get($operationName);
        $secrets = array_values(array_filter(array_merge(
            [$this->token],
            SecretRedactor::sensitiveValues($body ?? []),
        ), static fn (mixed $value): bool => is_string($value) && $value !== ''));
        $path = $this->interpolatePath($operation['path'], $pathParameters);
        $url = rtrim($this->baseUrl, '/').'/api/v1/'.$path;
        if ($uploadPath !== null) {
            if (is_array($uploadPath) && ($operationName !== 'account.action' || ! in_array($body['action'] ?? null, ManagementOperationRegistry::MULTIPLE_UPLOADS, true) || ! $uploadPath)) {
                throw new CliException('此操作不支持文件列表');
            }
            foreach ((array) $uploadPath as $file) {
                $this->assertUploadPath($file);
            }
        }
        if ($this->discoverRecoveryBeforeWrite && ! $this->recoveryDiscovered && $this->recoveryEpoch === null
            && $operation['auth'] && ! in_array($operation['method'], ['GET', 'HEAD'], true)) {
            try {
                $this->send('auth.session');
            } catch (ApiException $exception) {
                if ($exception->httpStatus !== 404) {
                    throw $exception;
                }
                // Older Core releases have no management session route. This read never submits business work.
            }
            $this->recoveryDiscovered = true;
        }
        // A knowledge form can contain two copies of an 8 MiB document, plus JSON escaping.
        $limit = $operationName === 'account.action' && (ManagementOperationRegistry::knowledgeDocument($body['action'] ?? '') || in_array($body['action'] ?? '', ManagementOperationRegistry::PRIVATE_FILES, true)) ? 40 * 1024 * 1024 : self::MAX_RESPONSE_BYTES;
        $pendingRequest = $this->pendingRequest($operation['auth'], $timeoutSeconds, $limit);

        if ($operation['auth'] && ! in_array($operation['method'], ['GET', 'HEAD'], true) && $this->recoveryEpoch !== null) {
            if (preg_match('/^[a-f0-9]{32}$/D', $this->recoveryEpoch) !== 1) {
                throw new CliException('配置中的恢复代次无效，请重新登录');
            }
            $pendingRequest->withHeader('X-GEOFlow-Recovery-Epoch', $this->recoveryEpoch);
        }

        if ($clientRequestId !== null) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{7,127}$/D', $clientRequestId) !== 1) {
                throw new CliException('客户端请求 ID 格式无效');
            }
            $pendingRequest->withHeader('X-Client-Request-Id', $clientRequestId);
        }

        if ($operation['idempotent'] && is_string($idempotencyKey) && trim($idempotencyKey) !== '') {
            $pendingRequest->withHeader('X-Idempotency-Key', trim($idempotencyKey));
        }

        try {
            $response = $uploadPath === null
                ? $this->sendJson($pendingRequest, $operation['method'], $url, $query, $body)
                : $this->sendUpload($pendingRequest, $operation['method'], $url, $uploadPath, $operationName === 'account.action' ? $body : null);
        } catch (ConnectionException $exception) {
            if ($this->unsupportedResponseEncoding) {
                throw new CliException('服务端返回了压缩响应；为保证 '.($limit / 1048576).' MiB 安全上限，CLI 只接受 identity 编码');
            }
            if ($this->causedByResponseLimit($exception)) {
                throw new CliException('服务端响应超过 '.($limit / 1048576).' MiB 安全上限');
            }
            throw new CliException('请求失败: '.SecretRedactor::text($exception->getMessage(), ...$secrets));
        } catch (Throwable $exception) {
            if ($this->unsupportedResponseEncoding) {
                throw new CliException('服务端返回了压缩响应；为保证 '.($limit / 1048576).' MiB 安全上限，CLI 只接受 identity 编码');
            }
            if ($this->causedByResponseLimit($exception)) {
                throw new CliException('服务端响应超过 '.($limit / 1048576).' MiB 安全上限');
            }

            throw $exception;
        }

        $result = $this->parseResponse($response, $secrets, $limit);
        if (in_array($operationName, ['capabilities', 'auth.session', 'account.session'], true)) {
            $this->recoveryEpoch = self::recoveryEpoch($result->payload['data'] ?? []);
            $this->recoveryDiscovered = true;
        }

        return $result;
    }

    public static function recoveryEpoch(array $identity): ?string
    {
        $recovery = $identity['recovery'] ?? null;
        if ($recovery === null || (is_array($recovery) && ($recovery['supported'] ?? null) === false)) {
            return null;
        }
        if (! is_array($recovery) || ($recovery['supported'] ?? null) !== true
            || ! is_string($recovery['epoch'] ?? null) || preg_match('/^[a-f0-9]{32}$/D', $recovery['epoch']) !== 1) {
            throw new CliException('目标未提供有效的恢复代次，请核对实例状态');
        }

        return $recovery['epoch'];
    }

    private function pendingRequest(bool $requiresAuth, ?float $timeoutSeconds = null, int $limit = self::MAX_RESPONSE_BYTES): PendingRequest
    {
        if ($timeoutSeconds !== null && (! is_finite($timeoutSeconds) || $timeoutSeconds <= 0)) {
            throw new CliException('请求等待时间必须大于零');
        }
        $timeout = $timeoutSeconds === null ? $this->timeout : min($this->timeout, $timeoutSeconds);
        $headers = [
            'X-Request-Id' => $this->requestId(),
            'Accept-Encoding' => 'identity',
        ];
        if ($requiresAuth) {
            if (! is_string($this->token) || trim($this->token) === '') {
                throw new CliException('当前请求需要认证，请先运行 geoflow login');
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $this->token) === 1) {
                throw new CliException('token 包含禁止的控制字符');
            }
            $headers['Authorization'] = 'Bearer '.$this->token;
        }

        return $this->httpFactory
            ->acceptJson()
            ->withHeaders($headers)
            ->timeout($timeout)
            ->connectTimeout(min(10, $timeout))
            ->withOptions([
                'verify' => true,
                'decode_content' => false,
                'on_headers' => function (ResponseInterface $response) use ($limit): void {
                    $contentEncoding = strtolower(trim($response->getHeaderLine('Content-Encoding')));
                    if ($contentEncoding !== '' && $contentEncoding !== 'identity') {
                        $this->unsupportedResponseEncoding = true;
                        throw new ResponseSizeLimitException('encoded responses are not accepted');
                    }
                    $contentLength = trim($response->getHeaderLine('Content-Length'));
                    if ($contentLength !== ''
                        && preg_match('/^\d+$/', $contentLength) === 1
                        && (float) $contentLength > $limit) {
                        $this->responseLimitExceeded = true;
                        throw new ResponseSizeLimitException('response content length exceeds limit');
                    }
                },
                'progress' => function (
                    int|float $downloadTotal,
                    int|float $downloadedBytes,
                    int|float $uploadTotal,
                    int|float $uploadedBytes,
                ) use ($limit): void {
                    if ($downloadTotal > $limit || $downloadedBytes > $limit) {
                        $this->responseLimitExceeded = true;
                        throw new ResponseSizeLimitException('downloaded response bytes exceed limit');
                    }
                },
            ])
            ->withoutRedirecting();
    }

    /** @param array<string,mixed> $query @param array<string,mixed>|null $body */
    private function sendJson(
        PendingRequest $request,
        string $method,
        string $url,
        array $query,
        ?array $body,
    ): Response {
        $query = array_filter($query, static fn (mixed $value): bool => $value !== null && $value !== '');

        return match ($method) {
            'GET' => $request->get($url, $query),
            'POST' => $request->post($this->urlWithQuery($url, $query), $body ?? []),
            'PATCH' => $request->patch($this->urlWithQuery($url, $query), $body ?? []),
            'DELETE' => $request->delete($this->urlWithQuery($url, $query), $body ?? []),
            default => throw new CliException("不支持的 HTTP 方法: {$method}"),
        };
    }

    private function sendUpload(PendingRequest $request, string $method, string $url, string|array $paths, ?array $envelope = null): Response
    {
        if ($method !== 'POST') {
            throw new CliException('文件上传仅支持 POST 操作');
        }
        $streams = [];
        try {
            foreach ((array) $paths as $index => $path) {
                $this->assertUploadPath($path);
                $stream = @fopen($path, 'rb');
                if ($stream === false) {
                    throw new CliException("无法打开上传文件: {$path}");
                }

                $streams[] = $stream;
                $handleStat = fstat($stream);
                $pathStat = @lstat($path);
                if ($handleStat === false
                    || $pathStat === false
                    || ($handleStat['mode'] & 0170000) !== 0100000
                    || ($pathStat['mode'] & 0170000) !== 0100000
                    || $handleStat['dev'] !== $pathStat['dev']
                    || $handleStat['ino'] !== $pathStat['ino']) {
                    throw new CliException("上传文件路径在打开时发生变化或不是普通文件: {$path}");
                }

                $request->attach(is_array($paths) ? 'image['.$index.']' : 'image', $stream, basename($path));
            }

            return $request->post($url, $envelope === null ? [] : ['envelope' => json_encode($envelope, JSON_THROW_ON_ERROR)]);
        } finally {
            foreach ($streams as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }
    }

    private function assertUploadPath(string $path): void
    {
        if (is_link($path)) {
            throw new CliException("上传文件不能是符号链接: {$path}");
        }
        if (! is_file($path) || ! is_readable($path)) {
            throw new CliException("上传文件不存在或不可读: {$path}");
        }
    }

    /** @param list<string> $secrets */
    private function parseResponse(Response $response, array $secrets, int $limit = self::MAX_RESPONSE_BYTES): ApiResult
    {
        $raw = $response->body();
        if (strlen($raw) > $limit) {
            throw new CliException('服务端响应超过 '.($limit / 1048576).' MiB 安全上限');
        }
        if (trim($raw) === '') {
            throw new CliException('服务端返回了空响应');
        }

        try {
            $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new CliException("服务端返回了非 JSON 响应（HTTP {$response->status()}）");
        }

        if (! is_array($payload) || ! str_starts_with(ltrim($raw), '{')) {
            throw new CliException("服务端返回的 JSON 不是对象（HTTP {$response->status()}）");
        }

        if ($response->successful() && ! array_key_exists('success', $payload)) {
            $payload['success'] = false;
            $payload['error'] = [
                'code' => 'invalid_api_envelope',
                'message' => 'API 2xx 响应缺少 success=true',
            ];
        }
        if ($response->successful() && ($payload['success'] ?? null) === false && ! isset($payload['error'])) {
            $payload['error'] = [
                'code' => 'invalid_api_envelope',
                'message' => 'API 2xx 响应包含 success=false 且缺少 error',
            ];
        }

        if (! $response->successful() || ($payload['success'] ?? null) !== true) {
            $payload = SecretRedactor::payload($payload, $secrets);
            $message = SecretRedactor::text(
                (string) ($payload['error']['message'] ?? "API 请求失败（HTTP {$response->status()}）"),
                ...$secrets,
            );
            $safeRaw = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $retryHeader = trim($response->header('Retry-After'));
            $retryAfter = ctype_digit($retryHeader) ? min(86400, (int) $retryHeader)
                : (($timestamp = strtotime($retryHeader)) !== false ? min(86400, max(0, $timestamp - time())) : null);
            throw new ApiException($message, $response->status(), $payload, $safeRaw, $retryAfter);
        }

        return new ApiResult($raw, $payload, $response->status());
    }

    /** @param array<string,int|string> $parameters */
    private function interpolatePath(string $path, array $parameters): string
    {
        foreach ($parameters as $name => $value) {
            $path = str_replace('{'.$name.'}', rawurlencode((string) $value), $path);
        }

        if (preg_match('/\{[^}]+\}/', $path) === 1) {
            throw new CliException("API 路径参数不完整: {$path}");
        }

        return $path;
    }

    /** @param array<string,mixed> $query */
    private function urlWithQuery(string $url, array $query): string
    {
        if ($query === []) {
            return $url;
        }

        return $url.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function requestId(): string
    {
        return 'cli_'.date('Ymd_His').'_'.bin2hex(random_bytes(4));
    }

    private function causedByResponseLimit(Throwable $exception): bool
    {
        if ($this->responseLimitExceeded) {
            return true;
        }

        do {
            if ($exception instanceof ResponseSizeLimitException) {
                return true;
            }
            $exception = $exception->getPrevious();
        } while ($exception instanceof Throwable);

        return false;
    }
}
