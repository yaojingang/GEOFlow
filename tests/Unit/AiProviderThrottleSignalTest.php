<?php

namespace Tests\Unit;

use App\Support\GeoFlow\AiProviderThrottleSignal;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AiProviderThrottleSignalTest extends TestCase
{
    /** @return array<string,array{int,bool}> */
    public static function statuses(): array
    {
        return [
            '429' => [429, true],
            '529' => [529, true],
            '503 without Retry-After is an outage' => [503, false],
            '500 is an outage' => [500, false],
            '401 is permanent' => [401, false],
        ];
    }

    #[DataProvider('statuses')]
    public function test_only_slow_down_responses_are_throttle_signals(int $status, bool $expected): void
    {
        $signal = AiProviderThrottleSignal::fromThrowable(
            new RuntimeException('AI 生成失败', 0, $this->requestException($status)),
        );

        $this->assertSame($expected, $signal !== null);
        $this->assertNull($signal?->retryAfterSeconds);
    }

    public function test_retry_after_accepts_seconds_and_http_dates_and_is_capped(): void
    {
        $this->travelTo(now()->startOfSecond());

        $this->assertSame(42, $this->retryAfter('42'));
        $this->assertSame(90, $this->retryAfter(now()->addSeconds(90)->utc()->format('D, d M Y H:i:s').' GMT'));
        $this->assertSame(3600, $this->retryAfter('999999'));
        $this->assertNull($this->retryAfter('0'));
        $this->assertNull($this->retryAfter('soon-ish'));
    }

    public function test_a_503_with_retry_after_is_a_throttle_signal(): void
    {
        $signal = AiProviderThrottleSignal::fromThrowable($this->requestException(503, ['Retry-After' => '30']));

        $this->assertSame(30, $signal?->retryAfterSeconds);
    }

    public function test_connection_failures_are_not_throttle_signals(): void
    {
        $this->assertNull(AiProviderThrottleSignal::fromThrowable(new ConnectionException('timed out')));
    }

    private function retryAfter(string $value): ?int
    {
        return AiProviderThrottleSignal::fromThrowable($this->requestException(429, ['Retry-After' => $value]))?->retryAfterSeconds;
    }

    /** @param array<string,string> $headers */
    private function requestException(int $status, array $headers = []): RequestException
    {
        return new RequestException(new Response(new PsrResponse($status, $headers, '{}')));
    }
}
