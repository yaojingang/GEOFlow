<?php

namespace Tests\Feature\AiWorkspace;

use App\Data\Admin\ProjectScope;
use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\AiButlerSession;
use App\Models\AiButlerSessionEvent;
use App\Models\AiConversation;
use App\Services\Admin\DashboardMetricsService;
use App\Services\AiWorkspace\Harness\AiButlerSessionStore;
use App\Services\AiWorkspace\Harness\HarnessRequestSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class HarnessPersistenceAndGatewayTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'test-harness-shared-secret-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('ai-workspace.harness.shared_secret', $this->secret);
    }

    public function test_dashboard_metrics_service_returns_overview_payload(): void
    {
        $service = app(DashboardMetricsService::class);
        $overview = $service->snapshot(ProjectScope::unrestrictedAll(collect()), true);

        $this->assertArrayHasKey('stats', $overview);
        $this->assertArrayHasKey('today_stats', $overview);
        $this->assertArrayHasKey('task_health', $overview);
        $this->assertArrayHasKey('ai_health', $overview);
    }

    public function test_butler_session_store_handles_monotonic_append_load_from_repair_and_prune(): void
    {
        $admin = $this->createAdmin('butler_store_admin', AdminRole::SuperAdmin);
        AiConversation::query()->create([
            'id' => 'conv-001',
            'participant_type' => Admin::class,
            'participant_id' => $admin->getKey(),
            'title' => '新对话',
        ]);
        $store = app(AiButlerSessionStore::class);

        $first = $store->appendBatch('conv-001', ['title' => '首次分析'], [
            ['seq' => 0, 'type' => 'user_message', 'ts' => now()->toIso8601String(), 'data' => ['content' => '你好']],
            ['seq' => 1, 'type' => 'assistant_message', 'ts' => now()->toIso8601String(), 'data' => ['content' => '您好']],
        ], (int) $admin->getKey(), 'boot-a');

        $this->assertSame(1, $first['last_seq']);
        $this->assertSame('pg:conv-001:1:1', $first['revision']);
        $this->assertSame('pg:conv-001:1:1', $store->readStoredRevision('conv-001'));

        $fromOne = $store->loadStoredFrom('conv-001', 1);
        $this->assertNotNull($fromOne);
        $this->assertCount(1, $fromOne['events']);
        $this->assertSame(1, $fromOne['events'][0]['seq']);

        $repaired = $store->commitRepair('conv-001', ['title' => '修复后'], 1, [], (int) $admin->getKey(), 'boot-b');
        $this->assertSame(0, $repaired['last_seq']);
        $this->assertSame('pg:conv-001:2:0', $repaired['revision']);

        // Prune expired sessions & events (> 90 days)
        $expired = Carbon::now()->subDays(100);
        AiButlerSessionEvent::query()->where('conversation_id', 'conv-001')->update(['occurred_at' => $expired]);
        AiButlerSession::query()->whereKey('conv-001')->update(['last_event_at' => $expired, 'updated_at' => $expired]);
        $this->artisan('geoflow:prune-ai-workspace')->assertSuccessful();
        $this->assertSame(0, AiButlerSession::query()->whereKey('conv-001')->count());
        $this->assertSame(0, AiButlerSessionEvent::query()->where('conversation_id', 'conv-001')->count());
    }

    public function test_internal_gateway_enforces_hmac_actor_auth_version_and_rbac(): void
    {
        $superAdmin = $this->createAdmin('gw_super', AdminRole::SuperAdmin);
        $normalAdmin = $this->createAdmin('gw_admin', AdminRole::Admin);
        $signer = app(HarnessRequestSigner::class);

        // 1. Unsigned request rejected
        $this->postJson('/internal/ai-harness/capabilities/invoke', [])->assertStatus(401);

        // 2. Signed capability call succeeds for super_admin
        $body = json_encode([
            'actor' => [
                'admin_id' => (int) $superAdmin->getKey(),
                'auth_version' => (int) $superAdmin->auth_version,
            ],
            'tool' => 'geoflow_context_help',
            'action' => 'whoami_and_context',
            'arguments' => [],
        ], JSON_THROW_ON_ERROR);
        $headers = $signer->signHeaders('POST', '/internal/ai-harness/capabilities/invoke', $body);

        $this->signedPost('/internal/ai-harness/capabilities/invoke', $body, $headers)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.admin.role', 'super_admin');

        // A valid signature does not open the callback through a public Nginx entrance
        $this->withServerVariables(['GEOFLOW_PUBLIC_ENTRY' => '1']);
        $this->signedPost('/internal/ai-harness/capabilities/invoke', $body, $headers)->assertNotFound();
        $this->withServerVariables([]);

        // 3. Normal admin is blocked from super_admin-only geoflow_ai_visibility
        $visBody = json_encode([
            'actor' => [
                'admin_id' => (int) $normalAdmin->getKey(),
                'auth_version' => (int) $normalAdmin->auth_version,
            ],
            'tool' => 'geoflow_ai_visibility',
            'action' => 'engine_summary',
            'arguments' => ['days' => 30],
        ], JSON_THROW_ON_ERROR);
        $visHeaders = $signer->signHeaders('POST', '/internal/ai-harness/capabilities/invoke', $visBody);

        $this->signedPost('/internal/ai-harness/capabilities/invoke', $visBody, $visHeaders)
            ->assertStatus(403);

        // 4. Stale auth_version rejected
        $staleBody = json_encode([
            'actor' => [
                'admin_id' => (int) $superAdmin->getKey(),
                'auth_version' => ((int) $superAdmin->auth_version) + 99,
            ],
            'binding' => 'dashboardOverview',
            'args' => ['days' => 7],
        ], JSON_THROW_ON_ERROR);
        $staleHeaders = $signer->signHeaders('POST', '/internal/ai-harness/sandbox/read', $staleBody);

        $this->signedPost('/internal/ai-harness/sandbox/read', $staleBody, $staleHeaders)
            ->assertStatus(403);

        // 5. Valid sandbox read succeeds
        $sbBody = json_encode([
            'actor' => [
                'admin_id' => (int) $superAdmin->getKey(),
                'auth_version' => (int) $superAdmin->auth_version,
            ],
            'binding' => 'dashboardOverview',
            'args' => ['days' => 7],
        ], JSON_THROW_ON_ERROR);
        $sbHeaders = $signer->signHeaders('POST', '/internal/ai-harness/sandbox/read', $sbBody);

        $this->signedPost('/internal/ai-harness/sandbox/read', $sbBody, $sbHeaders)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('binding', 'dashboardOverview');

        // 6. listTopics and listProjects sandbox bindings also succeed
        foreach (['listTopics', 'listProjects'] as $binding) {
            $body = json_encode([
                'actor' => [
                    'admin_id' => (int) $superAdmin->getKey(),
                    'auth_version' => (int) $superAdmin->auth_version,
                ],
                'binding' => $binding,
                'args' => ['limit' => 10],
            ], JSON_THROW_ON_ERROR);
            $headers = $signer->signHeaders('POST', '/internal/ai-harness/sandbox/read', $body);

            $this->signedPost('/internal/ai-harness/sandbox/read', $body, $headers)
                ->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('binding', $binding);
        }
    }

    /** @param array<string, string> $headers */
    private function signedPost(string $uri, string $rawBody, array $headers): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', $uri, [], [], [], $server, $rawBody);
    }

    private function createAdmin(string $username, AdminRole $role): Admin
    {
        return Admin::query()->create([
            'username' => $username,
            'name' => $username,
            'password' => Hash::make('secret-123'),
            'role' => $role->value,
            'status' => 'active',
            'auth_version' => 1,
            'project_scope_mode' => 'all',
        ]);
    }
}
