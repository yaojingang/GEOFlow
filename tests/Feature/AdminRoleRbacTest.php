<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Exceptions\AiModelAccessException;
use App\Models\Admin;
use App\Services\Admin\AdminAiModelAccessResolver;
use App\Services\Api\ApiTokenService;
use App\Support\AdminUiRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminRoleRbacTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_create_staff_and_client_accounts_with_expected_defaults(): void
    {
        $superAdmin = $this->createAdmin('root_rbac', AdminRole::SuperAdmin->value);

        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($superAdmin, 'admin')
            ->post(route('admin.admin-users.store'), [
                'username' => 'staff_ops_01',
                'display_name' => 'Ops Staff',
                'email' => 'staff01@example.com',
                'role' => AdminRole::Staff->value,
                'project_scope_mode' => 'all',
                'password' => 'SecretPass123!',
                'confirm_password' => 'SecretPass123!',
                'ai_config_mode' => 'shared_current_super',
            ])
            ->assertRedirect(route('admin.admin-users.index'));

        $staff = Admin::query()->where('username', 'staff_ops_01')->firstOrFail();
        $this->assertSame(AdminRole::Staff, $staff->adminRole());
        $this->assertSame('assigned', $staff->project_scope_mode);
        $this->assertSame((int) $superAdmin->id, (int) $staff->shared_ai_config_owner_id);

        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($superAdmin, 'admin')
            ->post(route('admin.admin-users.store'), [
                'username' => 'client_acme_01',
                'display_name' => 'Acme Client',
                'email' => 'client01@example.com',
                'role' => AdminRole::Client->value,
                'project_scope_mode' => 'all',
                'password' => 'SecretPass123!',
                'confirm_password' => 'SecretPass123!',
                'ai_config_mode' => 'shared_current_super',
            ])
            ->assertRedirect(route('admin.admin-users.index'));

        $client = Admin::query()->where('username', 'client_acme_01')->firstOrFail();
        $this->assertSame(AdminRole::Client, $client->adminRole());
        $this->assertSame('assigned', $client->project_scope_mode);
        $this->assertNull($client->shared_ai_config_owner_id);
    }

    public function test_role_downgrade_to_client_clears_shared_ai_provider_and_revokes_credentials(): void
    {
        $superAdmin = $this->createAdmin('root_downgrade', AdminRole::SuperAdmin->value);
        $staff = $this->createAdmin('staff_downgrade', AdminRole::Staff->value, [
            'project_scope_mode' => 'assigned',
            'shared_ai_config_owner_id' => $superAdmin->id,
        ]);

        $tokenService = app(ApiTokenService::class);
        $tokenService->createToken('Browser Client', ['browser-operations:read'], (int) $staff->id);
        $this->assertSame(1, $staff->tokens()->count());
        $initialAuthVersion = (int) $staff->auth_version;

        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($superAdmin, 'admin')
            ->post(route('admin.admin-users.update', ['adminId' => $staff->id]), [
                'username' => $staff->username,
                'display_name' => 'Downgraded Client',
                'email' => $staff->email,
                'role' => AdminRole::Client->value,
                'project_scope_mode' => 'assigned',
                'status' => 'active',
                'ai_config_mode' => 'none',
                'expected_ai_config_access_version' => (int) $staff->ai_config_access_version,
                'expected_shared_ai_config_owner_id' => (int) $superAdmin->id,
            ])
            ->assertRedirect(route('admin.admin-users.index'));

        $staff->refresh();
        $this->assertSame(AdminRole::Client, $staff->adminRole());
        $this->assertNull($staff->shared_ai_config_owner_id);
        $this->assertGreaterThan($initialAuthVersion, (int) $staff->auth_version);
        $this->assertSame(0, $staff->tokens()->count());
    }

    public function test_staff_and_client_route_authorization_boundaries(): void
    {
        config()->set('geoflow.admin_ui_v3_enabled', true);

        $staff = $this->createAdmin('rbac_staff', AdminRole::Staff->value, ['project_scope_mode' => 'assigned']);
        $client = $this->createAdmin('rbac_client', AdminRole::Client->value, ['project_scope_mode' => 'assigned']);

        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($staff, 'admin')
            ->get(route('admin.dashboard'))
            ->assertOk();
        $this->get(route('admin.analytics'))->assertOk();
        $this->get(route('admin.tasks.index'))->assertOk();
        $this->get(route('admin.articles.index'))->assertOk();
        $this->get(route('admin.materials.index'))->assertOk();
        $this->get(route('admin.leads.index'))->assertOk();

        foreach ([
            route('admin.ai-workspace'),
            route('admin.ai.configurator'),
            route('admin.ai-models.index'),
            route('admin.site-settings.index'),
            route('admin.lead-forms.index'),
            route('admin.link-pool.overview'),
            route('admin.distribution.index'),
            route('admin.admin-users.index'),
        ] as $forbiddenForStaff) {
            $this->get($forbiddenForStaff)->assertForbidden();
        }

        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($client, 'admin')
            ->get(route('admin.analytics'))
            ->assertOk();
        $this->get(route('admin.articles.index'))->assertOk();
        $this->get(route('admin.topics.index'))->assertOk();
        $this->get(route('admin.leads.index'))->assertOk();
        $this->get(route('admin.account.show'))->assertOk();

        foreach ([
            route('admin.dashboard'),
            route('admin.tasks.index'),
            route('admin.articles.create'),
            route('admin.topics.create'),
            route('admin.materials.index'),
            route('admin.manual-publications.index'),
            route('admin.ai-workspace'),
            route('admin.ai.configurator'),
            route('admin.site-settings.index'),
            route('admin.lead-forms.index'),
            route('admin.account.browser-clients.index'),
            route('admin.distribution.index'),
            route('admin.admin-users.index'),
        ] as $forbiddenForClient) {
            $this->get($forbiddenForClient)->assertForbidden();
        }
    }

    public function test_navigation_registry_filters_modules_by_role(): void
    {
        $registry = app(AdminUiRegistry::class);

        $staffKeys = collect($registry->navigation(new Admin(['role' => AdminRole::Staff->value])))
            ->flatMap(static fn (array $group): array => array_column($group['items'], 'key'))
            ->all();
        $this->assertSame(['projects', 'dashboard', 'tasks', 'articles', 'materials'], $staffKeys);

        $clientKeys = collect($registry->navigation(new Admin(['role' => AdminRole::Client->value])))
            ->flatMap(static fn (array $group): array => array_column($group['items'], 'key'))
            ->all();
        $this->assertSame(['projects', 'dashboard', 'articles'], $clientKeys);
    }

    public function test_api_login_and_token_middleware_block_staff_and_client_privilege_bypass(): void
    {
        $staff = $this->createAdmin('api_staff', AdminRole::Staff->value, ['project_scope_mode' => 'assigned']);
        $client = $this->createAdmin('api_client', AdminRole::Client->value, ['project_scope_mode' => 'assigned']);

        $this->postJson('/api/v1/auth/login', [
            'username' => $staff->username,
            'password' => 'secret-123',
        ])->assertForbidden();

        $this->postJson('/api/v1/auth/login', [
            'username' => $client->username,
            'password' => 'secret-123',
        ])->assertForbidden();

        $tokenService = app(ApiTokenService::class);
        $clientToken = $tokenService->createToken('Forged Client Token', ['articles:read'], (int) $client->id)['token'];
        $this->withHeader('Authorization', 'Bearer '.$clientToken)
            ->getJson('/api/v1/articles')
            ->assertForbidden();

        $staffFullToken = $tokenService->createToken('Forged Staff CLI Token', ['articles:read'], (int) $staff->id)['token'];
        $this->withHeader('Authorization', 'Bearer '.$staffFullToken)
            ->getJson('/api/v1/articles')
            ->assertForbidden();

        $staffBrowserToken = $tokenService->createToken('Staff Browser Token', ['browser-operations:read'], (int) $staff->id)['token'];
        $this->withHeader('Authorization', 'Bearer '.$staffBrowserToken)
            ->withHeader('X-GEOFlow-Browser-Protocol', '1')
            ->withHeader('X-GEOFlow-Client-Version', '1.0.0')
            ->getJson('/api/v1/browser-operations/session')
            ->assertOk();
    }

    public function test_client_is_blocked_from_ai_model_access_resolver(): void
    {
        $client = $this->createAdmin('ai_blocked_client', AdminRole::Client->value, ['project_scope_mode' => 'assigned']);

        $this->expectException(AiModelAccessException::class);
        app(AdminAiModelAccessResolver::class)->visibleQuery($client);
    }

    /** @param array<string, mixed> $overrides */
    private function createAdmin(string $username, string $role, array $overrides = []): Admin
    {
        $admin = new Admin;
        $admin->forceFill(array_merge([
            'username' => $username,
            'password' => 'secret-123',
            'email' => $username.'@example.com',
            'display_name' => ucfirst($username),
            'role' => $role,
            'project_scope_mode' => AdminRole::fromRaw($role)->defaultProjectScopeMode(),
            'status' => 'active',
        ], $overrides));
        $admin->save();

        return $admin;
    }
}
