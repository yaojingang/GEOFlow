<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Author;
use App\Models\ManagementOperation;
use App\Models\ManualPublication;
use App\Models\ProjectMember;
use App\Services\Admin\ProjectService;
use App\Services\Api\ContentResult;
use App\Support\Api\ContentCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class AccountContentTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/management/account';

    private function login(string $role = 'admin', string $scope = 'all', string $set = 'account'): Admin
    {
        $actor = Admin::query()->create(['username' => 'b_'.$role.'_'.$scope.'_'.$set, 'role' => $role, 'status' => 'active', 'password' => 'test-matrix', 'project_scope_mode' => $scope]);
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

    public function test_author_plans_bind_state_and_return_an_encrypted_replayable_receipt(): void
    {
        $this->login();
        $this->op('authors.list')->assertOk();
        $input = ['form' => ['name' => 'Jane', 'email' => 'private@example.test']];
        $plan = $this->op('authors.create', $input, 'preview')->assertOk()->json('data.plan');
        $this->assertDatabaseMissing('authors', ['name' => 'Jane']);
        $this->op('authors.create', $input, 'apply', $plan)->assertOk();
        $this->op('authors.create', $input, 'apply', $plan)->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertSame(1, Author::query()->where('name', 'Jane')->count());
        $id = Author::query()->where('name', 'Jane')->value('id');
        $this->op('authors.show', ['target' => ['authorId' => $id]])->assertOk()->assertJsonPath('data.author.name', 'Jane');
        $this->assertStringNotContainsString('private@example.test', ManagementOperation::all()->toJson());
        $input = ['target' => ['authorId' => $id], 'form' => ['name' => 'Updated']];
        $plan = $this->op('authors.update', $input, 'preview')->assertOk()->json('data.plan');
        Author::query()->whereKey($id)->update(['name' => 'Newer']);
        $this->op('authors.update', $input, 'apply', $plan, 'test-batch-other')->assertConflict();
        $this->assertDatabaseHas('authors', ['id' => $id, 'name' => 'Newer']);
    }

    public function test_live_route_guards_and_five_role_catalog_match_every_operation(): void
    {
        $this->assertCount(136, ContentCatalog::ROUTES);
        $defs = array_filter(ContentCatalog::definitions(), fn ($spec) => isset(ContentCatalog::ROUTES[$spec['name']]));
        $this->assertCount(158, $defs);
        foreach ([['super_admin', 'all'], ['admin', 'all'], ['admin', 'assigned'], ['staff', 'assigned'], ['client', 'assigned']] as [$role,$scope]) {
            $actor = $this->login($role, $scope);
            $catalog = $this->getJson(self::API.'/session')->assertOk()->json('data.catalog');
            foreach ($defs as $op => $spec) {
                $route = ContentCatalog::route($spec);
                $guards = $route->gatherMiddleware();
                $this->assertContains('admin.auth', $guards);
                $allow = match ($spec['name']) {
                    'manual-publications.create','manual-publications.store','manual-publications.edit','manual-publications.update' => Gate::forUser($actor)->allows('create', ManualPublication::class),
                    'topics.settings.save','topics.settings.rollback' => $actor->canManageProtectedWorkflows(),
                    default => true,
                };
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

    public function test_reduced_sessions_and_changed_project_membership_fail_closed(): void
    {
        $this->login('super_admin', 'all', 'read');
        $this->op('articles.list')->assertOk();
        $this->op('authors.create', [], 'preview')->assertForbidden();
        $this->op('manual-publications.export')->assertForbidden();
        $this->op('url-changes.show')->assertForbidden();
        $this->login('admin', 'all', 'tasks');
        $this->op('topics.list')->assertForbidden();
        $actor = $this->login('staff', 'assigned');
        $this->op('topics.create', ['form' => ['site' => 'hosted:99999']], 'preview')->assertForbidden();
        $input = ['form' => ['name' => 'Private']];
        $plan = $this->op('authors.create', $input, 'preview')->assertOk()->json('data.plan');
        $this->op('authors.create', $input, 'apply', $plan)->assertOk();
        ProjectMember::query()->where('admin_id', $actor->id)->delete();
        $this->getJson(self::API.'/receipts/test-batch-seed')->assertForbidden();
        $this->op('authors.create', $input, 'apply', $plan)->assertForbidden();
    }

    public function test_rejected_bulk_items_stay_failed_on_replay_and_cannot_change_action(): void
    {
        $this->login();
        $input = ['form' => ['site' => 'primary', 'topic_ids' => [99999], 'versions' => [99999 => ['draft' => 1]], 'request_id' => (string) Str::uuid()]];
        $this->op('topics.batch.trash', ['form' => $input['form'] + ['action' => 'publish']], 'preview')->assertUnprocessable();
        $plan = $this->op('topics.batch.trash', $input, 'preview')->assertOk()->json('data.plan');
        foreach ([false, true] as $replayed) {
            $this->op('topics.batch.trash', $input, 'apply', $plan)->assertOk()->assertJsonPath('data.state', 'failed')
                ->assertJsonPath('data.replayed', $replayed)->assertJsonPath('data.result.failed_count', 1);
        }
    }

    public function test_generation_requires_the_final_replacement_and_a_completion_event(): void
    {
        $actor = $this->login();
        foreach ([true, false] as $done) {
            $response = response()->stream(function () use ($done) {
                yield "data: {\"type\":\"article_content_replacement\",\"content\":\"final\"}\n\n";
                if ($done) {
                    yield "data: [DONE]\n\n";
                }
            });
            $output = app(ContentResult::class)->present($actor, $response, session()->driver(), 'articles.editor.generate', 0);
            $this->assertSame($done ? ['content' => 'final'] : ['outcome' => 'rejected', 'error_code' => 'generation_incomplete'], $output);
        }
    }

    public function test_read_surfaces_resolve_authorized_forms_and_lists(): void
    {
        $this->login('super_admin');
        foreach (ContentCatalog::definitions() as $op => $spec) {
            if (! isset(ContentCatalog::ROUTES[$spec['name']])) {
                continue;
            }
            if ($spec['method'] !== 'GET' || ContentCatalog::route($spec)->parameterNames()) {
                continue;
            }
            $r = $this->op(substr($op, 8));
            $this->assertSame(200, $r->status(), $op.' '.substr($r->getContent(), 0, 250));
        }
    }
}
