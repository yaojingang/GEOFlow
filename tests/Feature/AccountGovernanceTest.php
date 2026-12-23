<?php

namespace Tests\Feature;

use App\Contracts\SystemUpdater\AgentClient;
use App\Contracts\SystemUpdater\CoordinatedAgentClient;
use App\Models\Admin;
use App\Models\ProjectMember;
use App\Services\Admin\ProjectService;
use App\Services\Api\ManagementInstance;
use App\Support\Api\ContentCatalog;
use App\Support\Api\GovernanceCatalog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

final class AccountGovernanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The application's minimal SQLite test schema omits the PostgreSQL audit table.
        if (! Schema::hasTable('admin_activity_logs')) {
            Schema::create('admin_activity_logs', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('admin_id')->nullable();
                $table->string('admin_username', 50);
                $table->string('admin_role', 20)->default('admin');
                $table->string('action', 120);
                $table->string('request_method', 10)->default('POST');
                $table->string('page')->default('');
                $table->string('target_type', 50)->default('');
                $table->unsignedBigInteger('target_id')->nullable();
                $table->string('ip_address', 64)->default('');
                $table->text('details')->default('');
                $table->timestamp('created_at')->useCurrent();
            });
        }
    }

    private const API = '/api/v1/management/account';

    private function login(string $role = 'admin', string $scope = 'all', string $set = 'account'): Admin
    {
        $actor = Admin::query()->create(['username' => 'f_'.$role.'_'.$scope.'_'.$set, 'role' => $role, 'status' => 'active', 'password' => 'test-matrix', 'project_scope_mode' => $scope]);
        config(['geoflow.account_pilot_admin_ids' => [$actor->id]]);
        $project = app(ProjectService::class)->ensureDefaultProject();
        if ($actor->usesAssignedProjectScope()) {
            ProjectMember::query()->create(['project_id' => $project->id, 'admin_id' => $actor->id]);
        }
        $login = $this->postJson(self::API.'/sessions', ['username' => $actor->username, 'password' => 'test-matrix', 'permission_set' => $set])->assertOk();
        $this->withToken($login->json('data.token'));

        return $actor;
    }

    private function op(string $id, array $input = [], string $mode = 'read', ?string $plan = null, string $key = 'test-batch-seed'): TestResponse
    {
        $body = ['action' => 'content.'.$id, 'input' => $input, 'mode' => $mode];
        if ($plan) {
            $body['plan'] = $plan;
        }

        return $this->postJson(self::API.'/actions', $body, ['X-Client-Request-Id' => $key]);
    }

    public function test_live_route_guards_and_five_role_catalog_match_every_operation(): void
    {
        Http::preventStrayRequests();
        $this->assertCount(25, GovernanceCatalog::ROUTES);
        $defs = array_filter(ContentCatalog::definitions(), fn ($spec) => isset(GovernanceCatalog::ROUTES[$spec['name']]));
        $this->assertCount(26, $defs);
        foreach ([['super_admin', 'all'], ['admin', 'all'], ['admin', 'assigned'], ['staff', 'assigned'], ['client', 'assigned']] as [$role,$scope]) {
            $actor = $this->login($role, $scope);
            $catalog = $this->getJson(self::API.'/session')->assertOk()->json('data.catalog');
            foreach ($defs as $op => $spec) {
                $route = ContentCatalog::route($spec);
                $guards = $route->gatherMiddleware();
                $this->assertContains('admin.auth', $guards);
                $allow = true;
                foreach ($guards as $guard) {
                    if (str_starts_with($guard, 'admin.permission:')) {
                        $allow = $allow && $actor->hasPermission(explode(':', $guard)[1]);
                    }
                    if ($guard === 'admin.super') {
                        $allow = $allow && $actor->canManageProtectedWorkflows();
                    }
                }
                $read = $spec['method'] === 'GET';
                $this->assertSame($allow ? ($read ? 'read' : 'preview_required') : null, $catalog[$op] ?? null, $op);
                $response = $this->op(substr($op, 8), [], $read ? 'read' : 'preview');
                if (! $allow) {
                    $response->assertForbidden();
                } else {
                    $this->assertContains($response->status(), [200, 422, 404], $op.' '.$response->status());
                }
            }
        }
    }

    public function test_token_creation_requires_an_account_session_and_personal_reauthentication(): void
    {
        $this->login('super_admin', 'all', 'read');
        $this->op('tokens.create', [], 'preview')->assertForbidden();
        $this->op('tokens.list')->assertForbidden();
        $this->login('super_admin');
        $form = ['submission_token' => (string) Str::uuid(), 'name' => 'F scoped token', 'scopes' => ['articles:read']];
        $apply = function (array $form, string $id) {
            $input = ['form' => $form];
            $plan = $this->op('tokens.create', $input, 'preview')->assertOk()->json('data.plan');

            return $this->op('tokens.create', $input, 'apply', $plan, $id);
        };
        $apply($form, 'missing-auth')->assertForbidden();
        $apply($form + ['current_password' => 'wrong'], 'invalid-auth')->assertForbidden();
        $this->assertDatabaseMissing('personal_access_tokens', ['name' => $form['name']]);
        $form['current_password'] = 'test-matrix';
        $input = ['form' => $form];
        $plan = $this->op('tokens.create', $input, 'preview')->assertOk()->json('data.plan');
        $secret = $this->op('tokens.create', $input, 'apply', $plan, 'first-grant')->assertOk()->json('data.result.one_time_secret');
        $this->assertNotEmpty($secret);
        $this->op('tokens.create', $input, 'apply', $plan, 'first-grant')->assertOk()->assertJsonMissingPath('data.result.one_time_secret');
        $this->getJson(self::API.'/receipts/first-grant')->assertOk()->assertDontSee($secret, false);
        $apply($form, 'same-submission')->assertOk();
        $this->assertSame(1, PersonalAccessToken::where('name', $form['name'])->count());
        $this->op('tokens.list')->assertOk()->assertDontSee($secret, false)->assertDontSee('token_hash');
    }

    public function test_token_creation_throttles_guesses_of_the_personal_password(): void
    {
        $this->login('super_admin');
        $form = ['submission_token' => (string) Str::uuid(), 'name' => 'Guessed token', 'scopes' => ['articles:read']];
        $guess = function (string $password, string $id) use ($form): TestResponse {
            $input = ['form' => $form + ['current_password' => $password]];
            $plan = $this->op('tokens.create', $input, 'preview')->assertOk()->json('data.plan');

            return $this->op('tokens.create', $input, 'apply', $plan, $id);
        };

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $guess('wrong-'.$attempt, 'guess-number-'.$attempt)->assertForbidden();
        }
        $guess('test-matrix', 'guess-number-6')->assertTooManyRequests();
        $this->assertDatabaseMissing('personal_access_tokens', ['name' => 'Guessed token']);
    }

    public function test_security_settings_password_change_throttles_guesses_of_the_current_password(): void
    {
        $actor = $this->login('super_admin');
        $change = function (string $password, string $id): TestResponse {
            $input = ['form' => ['current_password' => $password, 'new_password' => 'changed-matrix', 'confirm_password' => 'changed-matrix']];
            $plan = $this->op('security-settings.password.update', $input, 'preview')->assertOk()->json('data.plan');

            return $this->op('security-settings.password.update', $input, 'apply', $plan, $id);
        };

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->assertNotSame(429, $change('wrong-'.$attempt, 'change-number-'.$attempt)->status());
        }
        $change('test-matrix', 'change-number-6')->assertTooManyRequests();
        $this->assertTrue(Hash::check('test-matrix', (string) $actor->fresh()->password));
    }

    public function test_revoked_host_session_cannot_dispatch_after_the_last_capability_read(): void
    {
        Storage::fake('local');
        $dir = Storage::disk('local')->path('');
        config(['geoflow.recovery_contract_required' => true, 'geoflow.recovery_control_directory' => $dir]);
        $state = ['schema_version' => 1, 'instance_id' => 'primary', 'host_id' => str_repeat('b', 32), 'epoch' => str_repeat('a', 32), 'transaction_id' => null, 'phase' => 'ready', 'minimum_updater_protocol' => 5];
        file_put_contents($dir.'/state.json', json_encode($state, JSON_THROW_ON_ERROR));
        $agent = \Mockery::mock(CoordinatedAgentClient::class);
        app()->instance(AgentClient::class, $agent);
        $actor = $this->login('super_admin');
        $this->withHeader('X-GEOFlow-Recovery-Epoch', $state['epoch']);
        $agent->shouldReceive('capabilities')->once()->andReturnUsing(function () use ($actor, $state) {
            $actor->tokens()->delete();

            return ['recovery' => $state, 'actions' => ['backup']];
        });
        $agent->shouldNotReceive('createActionPlan');
        $input = ['form' => ['instance_id' => app(ManagementInstance::class)->id(), 'expected_epoch' => $state['epoch'], 'action' => 'backup']];
        $plan = $this->op('updater.plan', $input, 'preview')->assertOk()->json('data.plan');
        $this->op('updater.plan', $input, 'apply', $plan)->assertOk()->assertJsonPath('data.state', 'failed');
        $this->getJson(self::API.'/session')->assertUnauthorized();
    }

    public function test_changed_project_membership_invalidates_a_pending_admin_change(): void
    {
        $this->login('super_admin');
        $target = Admin::create(['username' => 'pending_user', 'role' => 'staff', 'status' => 'active', 'password' => 'initial-password', 'project_scope_mode' => 'assigned']);
        $input = ['target' => ['adminId' => $target->id], 'form' => ['next_status' => 'inactive']];
        $plan = $this->op('admins.status.update', $input, 'preview')->assertOk()->json('data.plan');
        ProjectMember::create(['project_id' => app(ProjectService::class)->ensureDefaultProject()->id, 'admin_id' => $target->id]);
        $this->op('admins.status.update', $input, 'apply', $plan)->assertConflict();
        $this->assertSame('active', $target->refresh()->status);
    }

    public function test_retired_routes_are_not_dispatchable_and_update_center_flag_is_respected(): void
    {
        $this->login('super_admin');
        foreach (GovernanceCatalog::RETIRED as $name) {
            $this->assertStringEndsWith('@retired', app('router')->getRoutes()->getByName('admin.'.$name)->getActionName());
            $this->op($name, [], 'preview')->assertForbidden();
        }
        config(['geoflow.update_center_enabled' => false]);
        $this->op('updater.status')->assertForbidden();
        $this->op('system-updates.check', [], 'preview')->assertForbidden();
    }

    public function test_recovery_hold_admits_only_reviewed_account_actions_and_rechecks_epoch(): void
    {
        Storage::fake('local');
        $dir = Storage::disk('local')->path('');
        config(['geoflow.recovery_contract_required' => true, 'geoflow.recovery_control_directory' => $dir]);
        $state = ['schema_version' => 1, 'instance_id' => 'primary', 'host_id' => str_repeat('b', 32), 'epoch' => str_repeat('a', 32), 'transaction_id' => 'restore-200', 'phase' => 'http_ready', 'minimum_updater_protocol' => 5];
        file_put_contents($dir.'/state.json', json_encode($state, JSON_THROW_ON_ERROR));
        $this->login('super_admin');
        $catalog = $this->getJson(self::API.'/session')->assertOk()->json('data.catalog');
        $this->assertArrayHasKey('content.updater.status', $catalog);
        $this->assertArrayNotHasKey('content.admins.create', $catalog);
        $this->op('updater.plan', [], 'preview')->assertConflict();
        $this->withHeader('X-GEOFlow-Recovery-Epoch', $state['epoch']);
        $this->op('updater.plan', [], 'preview')->assertOk();
        $this->op('admins.create', [], 'preview')->assertServiceUnavailable();
        $this->op('system-updates.check', [], 'preview')->assertServiceUnavailable();
        $state['epoch'] = str_repeat('c', 32);
        file_put_contents($dir.'/state.json', json_encode($state, JSON_THROW_ON_ERROR));
        $this->getJson(self::API.'/session')->assertUnauthorized();
    }
}
