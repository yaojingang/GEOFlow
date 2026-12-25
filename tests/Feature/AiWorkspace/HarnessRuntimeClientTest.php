<?php

namespace Tests\Feature\AiWorkspace;

use App\Models\Admin;
use App\Services\AiWorkspace\Harness\HarnessRequestSigner;
use App\Services\AiWorkspace\Harness\HarnessRuntimeClient;
use App\Services\Outbound\OutboundRequestBlockedException;
use App\Services\Outbound\SafeOutboundHttpClient;
use GuzzleHttp\Psr7\PumpStream;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class HarnessRuntimeClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('ai-workspace.harness.enabled', true);
        config()->set('ai-workspace.harness.base_url', 'http://127.0.0.1:3081');
        config()->set('ai-workspace.harness.shared_secret', 'client-secret-0123456789');
        config()->set('geoflow.outbound_private_targets', []);
        Http::preventStrayRequests();
    }

    public function test_every_request_signs_the_body_that_is_actually_sent(): void
    {
        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = $request;

            return Http::response('{"ok":true,"cancelled":true,"woken":true}');
        });
        $admin = (new Admin)->forceFill(['id' => 7, 'username' => 'root', 'name' => '管理员', 'role' => 'super_admin', 'auth_version' => 1]);
        $client = app(HarnessRuntimeClient::class);

        iterator_to_array($client->streamPrompt($admin, 'conv-1', '统计 https://example.com/a 的访问量'));
        $this->assertTrue($client->steer('conv-1', '改为最近 30 天'));
        $this->assertTrue($client->resolveInteraction('conv-1', 'inter-1', 'answered', ['text' => '继续/停止']));
        $this->assertTrue($client->cancel('conv-1'));

        $this->assertCount(4, $sent);
        $signer = app(HarnessRequestSigner::class);
        foreach ($sent as $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $timestamp = (int) $request->header(HarnessRequestSigner::HEADER_TIMESTAMP)[0];
            $this->assertSame(
                $signer->computeSignature('POST', $path, $request->body(), $timestamp),
                $request->header(HarnessRequestSigner::HEADER_SIGNATURE)[0],
                $path,
            );
            $this->assertSame(['application/json'], $request->header('Content-Type'), $path);
            $this->assertIsArray(json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR), $path);
        }
        $this->assertSame('统计 https://example.com/a 的访问量', json_decode($sent[0]->body(), true)['prompt']);
    }

    public function test_a_streamed_answer_is_read_event_by_event(): void
    {
        $blocks = [
            "event: delta\ndata: {\"type\":\"delta\",\"delta\":\"第一段\"}\n\n",
            // 客户端每次读 4096 字节，注释行补足长度，让第一次读取只包含第一个事件。
            ': '.str_repeat('.', 4096)."\n\n",
            "event: done\ndata: {\"type\":\"done\",\"content\":\"第一段\"}\n\n",
        ];
        Http::fake(['*' => Http::response(new PumpStream(static function () use (&$blocks): string|false {
            return array_shift($blocks) ?? false;
        }))]);
        $admin = (new Admin)->forceFill(['id' => 7, 'username' => 'root', 'role' => 'super_admin', 'auth_version' => 1]);

        $events = app(HarnessRuntimeClient::class)->streamPrompt($admin, 'conv-1', 'hello');

        $this->assertSame(['type' => 'delta', 'delta' => '第一段'], $events->current());
        $this->assertNotEmpty($blocks, 'The first event must arrive before the answer is complete.');
        $events->next();
        $this->assertSame('done', $events->current()['type']);
    }

    public function test_the_configured_runtime_is_reachable_without_opening_it_to_other_requests(): void
    {
        config()->set('ai-workspace.harness.base_url', 'http://127.0.0.1:3081/');
        $payload = ['ok' => true, 'service' => 'geoflow-harness', 'tools' => ['geoflow_dashboard_analytics']];
        Http::fake(['http://127.0.0.1:3081/health' => Http::response($payload)]);

        $this->assertSame($payload, app(HarnessRuntimeClient::class)->health());
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'http://127.0.0.1:3081/health');

        $this->expectException(OutboundRequestBlockedException::class);
        app(SafeOutboundHttpClient::class)->get(Http::timeout(2), 'http://127.0.0.1:3081/health', 1024);
    }

    public function test_health_returns_null_when_harness_is_unavailable(): void
    {
        Http::fake(['http://127.0.0.1:3081/health' => Http::response(['ok' => false], 503)]);

        $this->assertNull(app(HarnessRuntimeClient::class)->health());
        Http::assertSentCount(1);
    }

    public function test_health_rejects_responses_larger_than_256_kib(): void
    {
        Http::fake(['http://127.0.0.1:3081/health' => Http::response(['data' => str_repeat('a', 256 * 1024)])]);

        $this->assertNull(app(HarnessRuntimeClient::class)->health());
        Http::assertSentCount(1);
    }
}
