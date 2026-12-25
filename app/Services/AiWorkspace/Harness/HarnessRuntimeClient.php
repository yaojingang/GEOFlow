<?php

namespace App\Services\AiWorkspace\Harness;

use App\Models\Admin;
use App\Services\Outbound\SafeOutboundHttpClient;
use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Laravel -> DeepSeek Harness 运行时（Node 22）的 HMAC-SHA256 内部 HTTP/SSE 客户端。
 */
final readonly class HarnessRuntimeClient
{
    private const MAX_STREAM_BYTES = 16 * 1024 * 1024;

    private const MAX_CONTROL_BYTES = 256 * 1024;

    public function __construct(
        private HarnessRequestSigner $signer,
        private SafeOutboundHttpClient $outboundHttp,
    ) {}

    public function isConfigured(): bool
    {
        return (bool) config('ai-workspace.harness.enabled', false)
            && trim((string) config('ai-workspace.harness.base_url', '')) !== ''
            && trim((string) config('ai-workspace.harness.shared_secret', '')) !== '';
    }

    /**
     * @return array<string, mixed>|null
     */
    public function health(): ?array
    {
        $baseUrl = $this->baseUrl();
        if ($baseUrl === '') {
            return null;
        }

        try {
            $response = $this->outboundHttp->allowingPrivateTarget($baseUrl)->get(
                Http::timeout(3)->acceptJson(),
                $baseUrl.'/health',
                maxBytes: self::MAX_CONTROL_BYTES,
            );

            return $response->successful() && is_array($response->json()) ? $response->json() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    public function streamPrompt(
        Admin $admin,
        string $conversationId,
        string $prompt,
        ?int $activeProjectId = null,
        ?int $requestedModelId = null,
    ): Generator {
        $path = '/sessions/'.rawurlencode($conversationId).'/prompt';
        $payload = [
            'actor' => [
                'admin_id' => (int) $admin->getKey(),
                'auth_version' => (int) ($admin->auth_version ?? 1),
                'role' => $admin->adminRole()->value,
                'username' => (string) $admin->username,
                'display_name' => (string) ($admin->name ?: $admin->username),
                'active_project_id' => $activeProjectId,
            ],
            'prompt' => $prompt,
            'requested_model_id' => $requestedModelId,
        ];
        $pending = Http::accept('text/event-stream')
            ->connectTimeout((int) config('ai-workspace.harness.connect_timeout_seconds', 5))
            ->timeout((int) config('ai-workspace.harness.stream_timeout_seconds', 180))
            ->withOptions(['stream' => true]);

        $response = $this->post($pending, $path, $payload, self::MAX_STREAM_BYTES);

        if (! $response->successful()) {
            $errorBody = $response->json();
            $message = is_array($errorBody) && is_string($errorBody['error'] ?? null)
                ? $errorBody['error']
                : 'AI 管家运行时返回异常状态（HTTP '.$response->status().'）。';
            throw new RuntimeException($message);
        }

        $body = $response->toPsrResponse()->getBody();
        if ($body->isSeekable() && $body->eof()) {
            $body->rewind();
        }
        $buffer = '';

        while (! $body->eof()) {
            $chunk = $body->read(4096);
            if ($chunk === '') {
                continue;
            }

            $buffer .= $chunk;
            while (($newlinePos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $newlinePos));
                $buffer = substr($buffer, $newlinePos + 1);
                if (! str_starts_with($line, 'data:')) {
                    continue;
                }
                $jsonStr = trim(substr($line, 5));
                if ($jsonStr === '' || $jsonStr === '[DONE]') {
                    continue;
                }
                $decoded = json_decode($jsonStr, true);
                if (is_array($decoded)) {
                    yield $decoded;
                }
            }
        }

        $trailing = trim($buffer);
        if (str_starts_with($trailing, 'data:')) {
            $jsonStr = trim(substr($trailing, 5));
            $decoded = json_decode($jsonStr, true);
            if (is_array($decoded)) {
                yield $decoded;
            }
        }
    }

    public function cancel(string $conversationId): bool
    {
        $path = '/sessions/'.rawurlencode($conversationId).'/cancel';

        try {
            $response = $this->post(Http::acceptJson()->timeout(5), $path, [], self::MAX_CONTROL_BYTES);

            return $response->successful() && (bool) ($response->json('cancelled') ?? false);
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param array<string, mixed> $payload */
    public function resolveInteraction(
        string $conversationId,
        string $interactionId,
        string $decision,
        array $payload = [],
    ): bool {
        $path = '/sessions/'.rawurlencode($conversationId).'/interactions/'.rawurlencode($interactionId).'/resolve';
        $bodyPayload = [
            'decision' => $decision,
            'payload' => $payload,
        ];

        try {
            $response = $this->post(Http::acceptJson()->timeout(5), $path, $bodyPayload, self::MAX_CONTROL_BYTES);

            return $response->successful() && (bool) ($response->json('woken') ?? false);
        } catch (\Throwable) {
            return false;
        }
    }

    public function steer(string $conversationId, string $message): bool
    {
        $path = '/sessions/'.rawurlencode($conversationId).'/steer';
        $bodyPayload = ['message' => $message];

        try {
            $response = $this->post(Http::acceptJson()->timeout(5), $path, $bodyPayload, self::MAX_CONTROL_BYTES);

            return $response->successful() && (bool) ($response->json('ok') ?? false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 正文只编码一次，签名的内容就是实际发出的内容。
     *
     * @param  array<string, mixed>  $payload
     */
    private function post(PendingRequest $request, string $path, array $payload, int $maxBytes): Response
    {
        $baseUrl = $this->baseUrl();
        $rawBody = $payload === []
            ? '{}'
            : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->outboundHttp->allowingPrivateTarget($baseUrl)->post(
            $request
                ->withHeaders($this->signer->signHeaders('POST', $path, $rawBody))
                ->withBody($rawBody, 'application/json'),
            $baseUrl.$path,
            [],
            $maxBytes,
        );
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('ai-workspace.harness.base_url', 'http://127.0.0.1:3081'), '/');
    }
}
