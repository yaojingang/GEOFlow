<?php

namespace App\Services\AiWorkspace\Harness;

use Illuminate\Http\Request;

/**
 * Laravel <-> DeepSeek Harness 内部 HTTP 通信的 HMAC-SHA256 签名器。
 */
final class HarnessRequestSigner
{
    public const HEADER_TIMESTAMP = 'X-GEOFlow-Harness-Timestamp';

    public const HEADER_SIGNATURE = 'X-GEOFlow-Harness-Signature';

    public function secret(): string
    {
        $configured = trim((string) config('ai-workspace.harness.shared_secret', ''));
        if ($configured !== '') {
            return $configured;
        }

        $appKey = (string) config('app.key', '');
        if ($appKey === '') {
            return '';
        }

        return hash_hmac('sha256', 'geoflow-ai-harness-v1', $appKey);
    }

    /**
     * @return array<string, string>
     */
    public function signHeaders(string $method, string $path, string $rawBody = '', ?int $timestamp = null): array
    {
        $ts = $timestamp ?? time();
        $signature = $this->computeSignature($method, $path, $rawBody, $ts);

        return [
            self::HEADER_TIMESTAMP => (string) $ts,
            self::HEADER_SIGNATURE => $signature,
        ];
    }

    public function verifyRequest(Request $request): bool
    {
        $secret = $this->secret();
        if ($secret === '') {
            return false;
        }

        $timestampRaw = trim((string) $request->header(self::HEADER_TIMESTAMP, ''));
        $signature = trim((string) $request->header(self::HEADER_SIGNATURE, ''));
        if ($timestampRaw === '' || $signature === '' || ! ctype_digit($timestampRaw)) {
            return false;
        }

        $timestamp = (int) $timestampRaw;
        $maxSkew = max(10, (int) config('ai-workspace.harness.max_signature_skew_seconds', 60));
        if (abs(time() - $timestamp) > $maxSkew) {
            return false;
        }

        $path = '/'.ltrim($request->path(), '/');
        $expected = $this->computeSignature($request->method(), $path, (string) $request->getContent(), $timestamp);

        return hash_equals($expected, $signature);
    }

    public function computeSignature(string $method, string $path, string $rawBody, int $timestamp): string
    {
        $normalizedPath = '/'.ltrim($path, '/');
        $bodyHash = hash('sha256', $rawBody);
        $canonical = strtoupper($method)."\n".$normalizedPath."\n".$timestamp."\n".$bodyHash;

        return hash_hmac('sha256', $canonical, $this->secret());
    }
}
