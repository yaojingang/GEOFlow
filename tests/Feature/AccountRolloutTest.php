<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\Admin\ProjectService;
use App\Services\Api\AccountManagement;
use App\Services\Api\AccountRollout;
use App\Services\Api\AccountSession;
use App\Services\Api\ManagementInstance;
use App\Support\Api\AccountSurface;
use App\Support\Api\GovernanceCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AccountRolloutTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/management/account';

    private Admin $admin;

    private array $credentials = ['username' => 'rollout', 'password' => 'test-release', 'permission_set' => 'account'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = Admin::create(['username' => 'rollout', 'password' => 'test-release', 'role' => 'super_admin', 'status' => 'active']);
        app(ProjectService::class)->ensureDefaultProject();
        config(['geoflow.account_pilot_admin_ids' => [$this->admin->id], 'geoflow.account_rollout' => '', 'geoflow.admin_ui_v3_enabled' => true, 'geoflow.hosted_sites.enabled' => true, 'geoflow.update_center_enabled' => true]);
    }

    private function setPolicy(array $modes, int $revision = 1): void
    {
        config(['geoflow.account_rollout' => json_encode(['instance_id' => app(ManagementInstance::class)->id(), 'revision' => $revision, 'accounts' => [$this->admin->id => $modes]], JSON_THROW_ON_ERROR)]);
    }

    public function test_every_domain_intersects_the_role_and_read_package(): void
    {
        $service = app(AccountManagement::class);
        $all = $service->catalog($this->admin, 'account');
        $readonly = $service->catalog($this->admin, 'read');
        $byDomain = [];
        foreach ($all as $op => $mode) {
            $domain = AccountRollout::domain($op);
            $this->assertContains($domain, AccountRollout::DOMAINS);
            $byDomain[$domain][$op] = $mode;
        }
        $this->assertEqualsCanonicalizing(AccountRollout::DOMAINS, array_keys($byDomain));
        foreach (AccountRollout::DOMAINS as $domain) {
            $this->setPolicy([$domain => 'read']);
            $this->assertSame(array_intersect_key($readonly, $byDomain[$domain]), $service->catalog($this->admin, 'account'), $domain);
            $this->setPolicy([$domain => 'write']);
            $this->assertSame($byDomain[$domain], $service->catalog($this->admin, 'account'));
            $this->assertSame(array_intersect_key($readonly, $byDomain[$domain]), $service->catalog($this->admin, 'read'));
        }
        $this->setPolicy(array_fill_keys(AccountRollout::DOMAINS, 'write'));
        $this->assertSame($all, $service->catalog($this->admin, 'account'));
        $this->admin->update(['role' => 'client']);
        $this->assertArrayNotHasKey('content.admins.create', $service->catalog($this->admin, 'account'));
    }

    public function test_invalid_unauthorized_or_wrong_instance_policy_closes_login(): void
    {
        foreach (['bad', 'null', '{}', false, '{"instance_id":"foreign","accounts":{"1":{"tasks":"write"}},"revision":1}'] as $raw) {
            config(['geoflow.account_rollout' => $raw]);
            $this->postJson(self::BASE.'/sessions', $this->credentials)->assertForbidden();
        }
        foreach ([['task' => 'write'], ['tasks' => 'allow'], ['tasks' => ['write']], ['tasks' => 'off']] as $modes) {
            $this->setPolicy($modes);
            $this->postJson(self::BASE.'/sessions', $this->credentials)->assertForbidden();
        }
        $this->setPolicy(['tasks' => 'write']);
        config(['geoflow.account_pilot_admin_ids' => []]);
        $this->postJson(self::BASE.'/sessions', $this->credentials)->assertForbidden();
    }

    public function test_dedicated_endpoints_and_pending_claims_follow_rollout_changes(): void
    {
        $this->setPolicy(['tasks' => 'write']);
        $token = $this->postJson(self::BASE.'/sessions', $this->credentials)->assertOk()->json('data.token');
        $this->withToken($token);
        $id = $this->admin->tokens()->sole()->id;
        $sessions = app(AccountSession::class);
        $this->assertTrue($sessions->validForClaim($this->admin, $id, 'account'));
        $this->getJson(self::BASE.'/projects')->assertForbidden();
        $this->getJson(self::BASE.'/tasks')->assertOk();
        $this->setPolicy(['tasks' => 'read'], 2);
        $this->assertFalse($sessions->validForClaim($this->admin, $id, 'account'));
        $this->getJson(self::BASE.'/session')->assertUnauthorized();
        $this->withToken($this->postJson(self::BASE.'/sessions', $this->credentials)->assertOk()->json('data.token'));
        $session = $this->getJson(self::BASE.'/session')->assertOk()->assertJsonPath('data.editable_fields', []);
        $this->assertSame('denied', $session->json('data.actions')['tasks.update']);
        foreach (['preview', 'update', 'access-review', 'enqueue'] as $path) {
            $this->postJson(self::BASE.'/tasks/1/'.$path, [])->assertForbidden();
        }
        $this->setPolicy(['tasks' => 'write'], 3);
        $this->assertFalse($sessions->validForClaim($this->admin, $id, 'account'));
    }

    public function test_project_list_keeps_the_same_scope_and_bounds_counter_queries_across_chunks(): void
    {
        $projects = app(ProjectService::class);
        for ($i = 0; $i < 22; $i++) {
            $projects->createProject($this->admin, ['name' => "Chunk $i"]);
        }
        $visible = app(ProjectContextResolver::class)->visibleProjects($this->admin);
        $service = app(ProjectScopedQueryService::class);
        DB::enableQueryLog();
        try {
            [$list, $counters, $stats] = $service->projectIndex($visible, '', 'all');
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $this->assertCount(23, $list);
        $this->assertSame(23, $stats['total_projects']);
        $this->assertLessThan(20, count($queries));
        $this->assertSame($list->modelKeys(), array_keys($counters));
        foreach ($list as $project) {
            $this->assertSame($service->snapshotForProject($project), $counters[$project->id]);
        }
        [, $empty] = $service->projectIndex($visible, 'missing project', 'all');
        $this->assertSame([], $empty);
    }

    public function test_live_admin_route_and_installed_index_are_in_sync(): void
    {
        $mapping = AccountSurface::mapping();
        $index = AccountSurface::index($mapping);
        $this->assertSame(GovernanceCatalog::RETIRED, array_keys(array_filter($mapping, fn ($ops) => ! $ops)));
        $this->assertSame($index, json_decode(file_get_contents(base_path('.agents/skills/geoflow/references/account-index.json')), true, flags: JSON_THROW_ON_ERROR)['operations']);
        $this->assertSame(['tasks.enqueue', 'tasks.stop'], $mapping['tasks.batch']);
        $this->assertSame(['tasks.start', 'tasks.stop'], $mapping['tasks.toggle-status']);
        $this->assertCount(457, $mapping);
        $this->assertCount(511, $index);
    }
}
