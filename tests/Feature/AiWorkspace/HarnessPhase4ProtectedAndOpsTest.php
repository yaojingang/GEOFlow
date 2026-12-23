<?php

namespace Tests\Feature\AiWorkspace;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\AiButlerInteraction;
use App\Models\AiConversation;
use App\Models\SiteSetting;
use App\Services\AiWorkspace\Harness\AiButlerInteractionService;
use App\Services\AiWorkspace\Harness\HarnessRequestSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class HarnessPhase4ProtectedAndOpsTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'phase4-shared-secret-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('geoflow.admin_ui_v3_enabled', true);
        config()->set('ai-workspace.harness.enabled', true);
        config()->set('ai-workspace.harness.base_url', 'http://127.0.0.1:3081');
        config()->set('ai-workspace.harness.shared_secret', $this->secret);
        config()->set('geoflow.outbound_private_targets', ['127.0.0.1:3081']);
    }

    public function test_t3_create_api_token_keeps_plaintext_secret_out_of_db_and_harness(): void
    {
        $superAdmin = $this->createAdmin('p4_super', AdminRole::SuperAdmin);
        $conversation = AiConversation::query()->create([
            'id' => '01950000-0000-7000-8000-000000000040',
            'participant_type' => Admin::class,
            'participant_id' => $superAdmin->getKey(),
            'title' => 'T3 测试',
        ]);

        $interaction = app(AiButlerInteractionService::class)->createPending(
            $conversation->id,
            (int) $superAdmin->getKey(),
            AiButlerInteraction::KIND_PROTECTED_ACTION,
            '创建 API Token',
            ['protected_action' => 'create_api_token', 'arguments' => ['name' => 'CLI Token', 'scopes' => ['articles:read']]],
            'boot-p4',
            'request_protected_action',
            'create_api_token',
        );

        $sentToHarness = null;
        Http::fake([
            'http://127.0.0.1:3081/sessions/*/interactions/*/resolve' => function ($request) use (&$sentToHarness) {
                $sentToHarness = $request->body();

                return Http::response(['ok' => true, 'woken' => true], 200);
            },
        ]);

        // Wrong password rejected with 422
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($superAdmin, 'admin')
            ->postJson(route('admin.ai-workspace.protected-actions.execute', [
                'conversation' => $conversation->id,
                'interaction' => $interaction->id,
            ]), ['current_password' => 'wrong-password'])
            ->assertStatus(422);

        // Valid password creates token, returns one_time_secret ONLY to browser
        $res = $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($superAdmin, 'admin')
            ->postJson(route('admin.ai-workspace.protected-actions.execute', [
                'conversation' => $conversation->id,
                'interaction' => $interaction->id,
            ]), ['current_password' => 'secret-123']);

        $res->assertOk()
            ->assertJsonPath('data.executed', true)
            ->assertJsonPath('data.woken', true);
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));

        // Replay / duplicate execution returns 409
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($superAdmin, 'admin')
            ->postJson(route('admin.ai-workspace.protected-actions.execute', [
                'conversation' => $conversation->id,
                'interaction' => $interaction->id,
            ]), ['current_password' => 'secret-123'])
            ->assertStatus(409);

        $plaintext = (string) $res->json('data.one_time_secret');
        $this->assertNotSame('', $plaintext);

        // Verify zero plaintext secret leaked to DB decision_payload or Harness wake request
        $interaction->refresh();
        $this->assertSame(AiButlerInteraction::STATUS_APPROVED, $interaction->status);
        $this->assertStringNotContainsString($plaintext, json_encode($interaction->decision_payload));
        $this->assertStringNotContainsString('secret-123', json_encode($interaction->decision_payload));
        $this->assertNotNull($sentToHarness);
        $this->assertStringNotContainsString($plaintext, $sentToHarness);
        $this->assertStringNotContainsString('secret-123', $sentToHarness);
    }

    public function test_t3_emergency_disable_and_protected_site_setting(): void
    {
        $superAdmin = $this->createAdmin('p4_t3_super', AdminRole::SuperAdmin);
        $conversation = AiConversation::query()->create([
            'id' => '01950000-0000-7000-8000-000000000041',
            'participant_type' => Admin::class,
            'participant_id' => $superAdmin->getKey(),
            'title' => 'T3 设置测试',
        ]);

        Http::fake(['http://127.0.0.1:3081/*' => Http::response(['ok' => true, 'woken' => true], 200)]);

        $interaction = app(AiButlerInteractionService::class)->createPending(
            $conversation->id,
            (int) $superAdmin->getKey(),
            AiButlerInteraction::KIND_PROTECTED_ACTION,
            '内链池紧急熔断',
            ['protected_action' => 'toggle_link_pool_emergency_disable', 'arguments' => ['disabled' => true]],
        );

        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($superAdmin, 'admin')
            ->postJson(route('admin.ai-workspace.protected-actions.execute', [
                'conversation' => $conversation->id,
                'interaction' => $interaction->id,
            ]), ['current_password' => 'secret-123'])
            ->assertOk()
            ->assertJsonPath('data.link_pool_emergency_disabled', true);

        $this->assertSame('1', SiteSetting::query()->where('setting_key', 'link_pool_emergency_disabled')->value('setting_value'));
    }

    public function test_t3_password_change_revokes_every_other_credential(): void
    {
        Http::fake(['http://127.0.0.1:3081/*' => Http::response(['ok' => true, 'woken' => true], 200)]);
        $admin = $this->createAdmin('p4_password', AdminRole::SuperAdmin);
        $admin->forceFill(['remember_token' => 'old-remember-token'])->save();
        $token = $admin->createToken('existing-token', ['catalog:read']);
        $this->withToken($token->plainTextToken)->getJson('/api/v1/catalog')->assertOk();
        $this->flushHeaders();
        $conversation = AiConversation::query()->create([
            'id' => '01950000-0000-7000-8000-000000000042',
            'participant_type' => Admin::class,
            'participant_id' => $admin->getKey(),
            'title' => 'T3 改密',
        ]);
        $interaction = app(AiButlerInteractionService::class)->createPending(
            $conversation->id,
            (int) $admin->getKey(),
            AiButlerInteraction::KIND_PROTECTED_ACTION,
            '修改当前账号密码',
            ['protected_action' => 'change_admin_password', 'arguments' => []],
            'boot-p4',
            'request_protected_action',
            'change_admin_password',
        );

        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($admin, 'admin')
            ->postJson(route('admin.ai-workspace.protected-actions.execute', [
                'conversation' => $conversation->id,
                'interaction' => $interaction->id,
            ]), ['current_password' => 'secret-123', 'new_password' => 'New-password-456!'])
            ->assertOk()
            ->assertSessionHas(Admin::AUTH_VERSION_SESSION_KEY, 2);

        $admin->refresh();
        $this->assertTrue(Hash::check('New-password-456!', $admin->password));
        $this->assertSame(2, (int) $admin->auth_version);

        // 改密前签发的 API Token 与“记住我”凭据都不能继续使用。
        $this->app['auth']->forgetGuards();
        $this->withToken($token->plainTextToken)->getJson('/api/v1/catalog')->assertUnauthorized();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertNotSame('old-remember-token', $admin->remember_token);
    }

    public function test_phase4_governance_ops_capabilities_and_rbac(): void
    {
        $superAdmin = $this->createAdmin('p4_ops_super', AdminRole::SuperAdmin);
        $normalAdmin = $this->createAdmin('p4_ops_admin', AdminRole::Admin);

        $this->invokeTool($superAdmin, 'geoflow_ai_governance_ops', 'list_ai_models')->assertOk();
        $this->invokeTool($superAdmin, 'geoflow_ai_governance_ops', 'list_prompts')->assertOk();
        $this->invokeTool($superAdmin, 'geoflow_ai_governance_ops', 'upsert_sensitive_word', [
            'word' => '违禁测试词',
            'severity' => 'block',
        ])->assertOk()->assertJsonPath('data.word.word', '违禁测试词');
        $this->invokeTool($superAdmin, 'geoflow_ai_governance_ops', 'list_sensitive_words')->assertOk();
        $this->invokeTool($superAdmin, 'geoflow_ai_governance_ops', 'list_admins')->assertOk();
        $this->invokeTool($superAdmin, 'geoflow_ai_governance_ops', 'list_api_tokens')->assertOk();
        $this->invokeTool($superAdmin, 'geoflow_ai_governance_ops', 'list_activity_logs')->assertOk();
        $this->invokeTool($superAdmin, 'geoflow_url_governance', 'list_sites')->assertOk();

        // Normal admin blocked from super_admin-only governance actions
        $this->invokeTool($normalAdmin, 'geoflow_ai_governance_ops', 'list_admins')->assertStatus(403);
        $this->invokeTool($normalAdmin, 'geoflow_url_governance', 'list_sites')->assertStatus(403);
    }

    /** @param array<string, mixed> $arguments */
    private function invokeTool(Admin $admin, string $tool, string $action, array $arguments = []): TestResponse
    {
        $signer = app(HarnessRequestSigner::class);
        $body = json_encode([
            'actor' => [
                'admin_id' => (int) $admin->getKey(),
                'auth_version' => (int) $admin->auth_version,
            ],
            'tool' => $tool,
            'action' => $action,
            'arguments' => $arguments,
        ], JSON_THROW_ON_ERROR);
        $headers = $signer->signHeaders('POST', '/internal/ai-harness/capabilities/invoke', $body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->call('POST', '/internal/ai-harness/capabilities/invoke', [], [], [], $server, $body);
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
