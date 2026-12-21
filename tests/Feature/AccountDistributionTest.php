<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\DistributionChannel;
use App\Models\ManagementOperation;
use App\Models\ProjectMember;
use App\Services\Admin\ProjectService;
use App\Services\GeoFlow\DistributionChannelOperationLeaseService;
use App\Support\Api\ContentCatalog;
use App\Support\Api\DistributionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class AccountDistributionTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/management/account';

    private function login(string $role = 'admin', string $scope = 'all', string $set = 'account'): Admin
    {
        $actor = Admin::query()->create(['username' => 'd_'.$role.'_'.$scope.'_'.$set, 'role' => $role, 'status' => 'active', 'password' => 'test-matrix', 'project_scope_mode' => $scope]);
        config(['geoflow.hosted_sites.enabled' => true, 'geoflow.account_pilot_admin_ids' => [$actor->id]]);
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
        $this->assertCount(88, DistributionCatalog::ROUTES);
        $defs = array_filter(ContentCatalog::definitions(), fn ($spec) => isset(DistributionCatalog::ROUTES[$spec['name']]));
        $this->assertCount(108, $defs);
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
                    $this->assertContains($response->status(), [200, 422], $op.' '.$response->status());
                }
            }
        }
    }

    public function test_channel_revision_lease_and_deletion_protect_mutations(): void
    {
        $this->login('super_admin');
        $channel = DistributionChannel::create(['name' => 'Agent', 'domain' => 'agent.test', 'endpoint_url' => 'https://agent.test', 'status' => 'active']);
        $input = ['target' => ['channelId' => $channel->id]];
        $plan = $this->op('channels.pause', $input, 'preview')->assertOk()->json('data.plan');
        $channel->update(['description' => 'changed after approval']);
        $this->op('channels.pause', $input, 'apply', $plan)->assertStatus(409);
        app(DistributionChannelOperationLeaseService::class)->run($channel, 'health', function () use ($input) {
            $this->op('channels.deletion.preview', $input)->assertOk()->assertJsonPath('data.impact.fresh_operation_count', 1);
            $plan = $this->op('channels.pause', $input, 'preview')->assertOk()->json('data.plan');
            $this->op('channels.pause', $input, 'apply', $plan, 'busy-channel')->assertOk()->assertJsonPath('data.state', 'failed');
        });
        $this->assertSame('active', $channel->refresh()->status);
        $channel->update(['status' => 'deleting']);
        $plan = $this->op('channels.activate', $input, 'preview')->assertOk()->json('data.plan');
        $this->op('channels.activate', $input, 'apply', $plan, 'deleting-channel')->assertOk()->assertJsonPath('data.state', 'failed');
        $this->assertSame('deleting', $channel->refresh()->status);
    }

    public function test_only_first_response_can_deliver_the_new_secret(): void
    {
        $this->login('super_admin');
        $input = ['form' => ['name' => 'Agent', 'domain' => 'https://agent.test', 'endpoint_url' => 'https://agent.test', 'status' => 'active', 'template_key' => 'default']];
        $plan = $this->op('channels.create', $input, 'preview')->assertOk()->json('data.plan');
        $response = $this->op('channels.create', $input, 'apply', $plan)->assertOk()->assertJsonPath('data.state', 'succeeded');
        $secret = $response->json('data.result.one_time_secret');
        $this->assertNotEmpty($secret);
        $operation = ManagementOperation::findOrFail($response->json('data.operation_id'));
        $this->assertArrayNotHasKey('one_time_secret', Crypt::decrypt($operation->result['protected']));
        $replay = $this->op('channels.create', $input, 'apply', $plan)->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertStringNotContainsString($secret, $replay->getContent());
        $this->assertStringNotContainsString($secret, $this->op('channels.list')->assertOk()->getContent());
        $this->assertDatabaseCount('distribution_channels', 1);
    }

    public function test_switch_read_only_and_fixed_batch_verbs(): void
    {
        $this->login('super_admin');
        $this->op('city-subsites.batch.launch', ['form' => ['action' => 'remove']], 'preview')->assertStatus(422);
        config(['geoflow.hosted_sites.enabled' => false]);
        $this->op('hosted-sites.list')->assertForbidden();
        $this->login('super_admin', 'all', 'read');
        $this->op('channels.list')->assertOk();
        $this->op('channels.create', [], 'preview')->assertForbidden();
        $this->op('link-pool.dashboard.export')->assertForbidden();
    }
}
