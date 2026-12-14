<?php

namespace Tests\Feature\AiWorkspace;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\AiConversation;
use App\Models\AiConversationMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class HarnessButlerStreamTest extends TestCase
{
    use RefreshDatabase;

    public function test_send_message_streams_and_persists_harness_events_when_enabled(): void
    {
        config()->set('geoflow.admin_ui_v3_enabled', true);
        config()->set('ai-workspace.runtime_enabled', true);
        config()->set('ai-workspace.force_disabled', false);
        config()->set('ai-workspace.harness.enabled', true);
        config()->set('ai-workspace.harness.base_url', 'http://127.0.0.1:3081');
        config()->set('ai-workspace.harness.shared_secret', 'stream-secret-0123456789');
        config()->set('geoflow.outbound_private_targets', ['127.0.0.1:3081']);

        $admin = Admin::query()->create([
            'username' => 'harness_stream_admin',
            'name' => 'Harness Admin',
            'password' => Hash::make('secret-123'),
            'role' => AdminRole::SuperAdmin->value,
            'status' => 'active',
            'auth_version' => 1,
            'project_scope_mode' => 'all',
        ]);

        $conversation = AiConversation::query()->create([
            'id' => '01950000-0000-7000-8000-000000000001',
            'participant_type' => Admin::class,
            'participant_id' => $admin->getKey(),
            'title' => '新对话',
        ]);

        $ssePayload = implode("\n\n", [
            'event: reasoning'."\n".'data: '.json_encode(['type' => 'reasoning', 'delta' => '先拉取仪表盘指标'], JSON_UNESCAPED_UNICODE),
            'event: tool_call'."\n".'data: '.json_encode(['type' => 'tool_call', 'call_id' => 'c1', 'tool' => 'geoflow_dashboard_analytics', 'label' => '仪表盘与数据分析', 'summary' => '读取仪表盘总览'], JSON_UNESCAPED_UNICODE),
            'event: tool_result'."\n".'data: '.json_encode(['type' => 'tool_result', 'call_id' => 'c1', 'tool' => 'geoflow_dashboard_analytics', 'ok' => true, 'label' => '仪表盘与数据分析', 'summary' => '已获取统计数据'], JSON_UNESCAPED_UNICODE),
            'event: chart'."\n".'data: '.json_encode(['type' => 'chart', 'chart' => ['type' => 'bar', 'title' => '近7天概览', 'labels' => ['文章'], 'series' => [['name' => '数量', 'values' => [12]]]]], JSON_UNESCAPED_UNICODE),
            'event: delta'."\n".'data: '.json_encode(['type' => 'delta', 'delta' => '过去 7 天共发布 12 篇文章。'], JSON_UNESCAPED_UNICODE),
            'event: done'."\n".'data: '.json_encode(['type' => 'done', 'content' => '过去 7 天共发布 12 篇文章。'], JSON_UNESCAPED_UNICODE),
        ])."\n\n";

        Http::fake([
            'http://127.0.0.1:3081/sessions/*/prompt' => Http::response($ssePayload, 200, [
                'Content-Type' => 'text/event-stream',
            ]),
        ]);

        $response = $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($admin, 'admin')
            ->post(route('admin.ai-workspace.messages.store', ['conversation' => $conversation->id]), [
                'prompt' => '统计一下最近7天文章发布情况',
            ]);

        $response->assertOk();
        $streamed = $response->streamedContent();

        $this->assertStringContainsString('event: reasoning', $streamed);
        $this->assertStringContainsString('event: tool_call', $streamed);
        $this->assertStringContainsString('event: chart', $streamed);
        $this->assertStringContainsString('event: delta', $streamed);
        $this->assertStringContainsString('event: done', $streamed);

        $assistantMessage = AiConversationMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('role', 'assistant')
            ->latest('created_at')
            ->first();

        $this->assertNotNull($assistantMessage);
        $this->assertSame('过去 7 天共发布 12 篇文章。', $assistantMessage->content);
        $this->assertSame('deepseek_harness', $assistantMessage->meta['engine'] ?? null);
        $this->assertSame('先拉取仪表盘指标', $assistantMessage->meta['reasoning'] ?? null);
        $this->assertCount(1, $assistantMessage->meta['charts'] ?? []);
    }
}
