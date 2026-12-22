<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AiButlerInteraction;
use App\Models\AiConversation;
use App\Models\KnowledgeBase;
use App\Models\ProjectMember;
use App\Services\Admin\ProjectService;
use App\Services\AiWorkspace\AiConversationRepository;
use App\Services\AiWorkspace\Harness\AiButlerInteractionService;
use App\Services\Api\ContentResult;
use App\Support\Api\ContentCatalog;
use App\Support\Api\IntelligenceCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class AccountIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/management/account';

    private function login(string $role = 'admin', string $scope = 'all', string $set = 'account'): Admin
    {
        $actor = Admin::query()->create(['username' => 'c_'.$role.'_'.$scope.'_'.$set, 'role' => $role, 'status' => 'active', 'password' => 'test-matrix', 'project_scope_mode' => $scope]);
        config(['geoflow.admin_ui_v3_enabled' => true, 'geoflow.account_pilot_admin_ids' => [$actor->id]]);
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

    public function test_protected_actions_throttle_guesses_of_the_personal_password(): void
    {
        $actor = $this->login('super_admin');
        $conversation = AiConversation::query()->create([
            'id' => '01950000-0000-7000-8000-000000000050',
            'participant_type' => Admin::class,
            'participant_id' => $actor->id,
            'title' => '口令限流',
        ]);
        $interaction = app(AiButlerInteractionService::class)->createPending(
            $conversation->id, (int) $actor->id, AiButlerInteraction::KIND_PROTECTED_ACTION, '创建 API Token',
            ['protected_action' => 'create_api_token', 'arguments' => ['name' => 'Guessed token', 'scopes' => ['articles:read']]],
            null, 'request_protected_action', 'create_api_token',
        );
        $guess = function (string $password, string $id) use ($conversation, $interaction): TestResponse {
            $input = [
                'target' => ['conversation' => $conversation->id, 'interaction' => $interaction->id],
                'form' => ['current_password' => $password],
            ];
            $plan = $this->op('workspace.protected-actions.execute', $input, 'preview')->assertOk()->json('data.plan');

            return $this->op('workspace.protected-actions.execute', $input, 'apply', $plan, $id);
        };

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $guess('wrong-'.$attempt, 'guess-number-'.$attempt)->assertStatus(422);
        }
        $guess('test-matrix', 'guess-number-6')->assertTooManyRequests();
        $this->assertDatabaseMissing('personal_access_tokens', ['name' => 'Guessed token']);
    }

    public function test_live_route_guards_and_five_role_catalog_match_every_operation(): void
    {
        $this->assertCount(94, IntelligenceCatalog::ROUTES);
        $defs = array_filter(ContentCatalog::definitions(), fn ($spec) => isset(IntelligenceCatalog::ROUTES[$spec['name']]));
        $this->assertCount(98, $defs);
        foreach ([['super_admin', 'all'], ['admin', 'all'], ['admin', 'assigned'], ['staff', 'assigned'], ['client', 'assigned']] as [$role,$scope]) {
            $actor = $this->login($role, $scope);
            $catalog = $this->getJson(self::API.'/session')->assertOk()->json('data.catalog');
            foreach ($defs as $op => $spec) {
                $route = ContentCatalog::route($spec);
                $guards = $route->gatherMiddleware();
                $this->assertContains('admin.auth', $guards);
                $allow = ! (str_starts_with($spec['name'], 'knowledge-bases.media.') || in_array($spec['name'], ['knowledge-bases.official.adopt', 'knowledge-bases.revisions.restore'], true)) || $actor->canManageProtectedWorkflows();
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

    public function test_form_hints_are_scoped_and_cover_the_approved_inputs(): void
    {
        $this->login('admin', 'assigned');
        $inputs = $this->getJson(self::API.'/session')->assertOk()->json('data.content_inputs');
        $this->assertContains('lock_version', $inputs['content.knowledge-facts.update']['form_fields']);
        $this->assertContains('request_id', $inputs['content.prompt-tests.create']['form_fields']);
        $this->assertSame(['conversation', 'interaction'], $inputs['content.workspace.protected-actions.execute']['target']);
        $this->assertArrayNotHasKey('content.ai-sources.create', $inputs);
        $this->assertArrayNotHasKey('content.knowledge-media.create', $inputs);
    }

    public function test_feature_switch_and_permission_sets_limit_discovery_and_invocation(): void
    {
        $this->login('super_admin', 'all', 'read');
        $this->op('knowledge-bases.list')->assertOk();
        $this->op('workspace.attachments.download')->assertForbidden();
        $this->op('workspace.conversations.create', [], 'preview')->assertForbidden();
        $this->op('ai-models.create', [], 'preview')->assertForbidden();
        config(['geoflow.admin_ui_v3_enabled' => false]);
        $catalog = $this->getJson(self::API.'/session')->assertOk()->json('data.catalog');
        $this->assertEmpty(array_filter(array_keys($catalog), fn ($id) => str_starts_with($id, 'content.workspace.')));
        $this->op('workspace.overview')->assertForbidden();
        $this->login('admin', 'assigned', 'tasks');
        $this->op('knowledge-bases.list')->assertForbidden();
        $this->op('ai-models.list')->assertForbidden();
    }

    public function test_project_and_conversation_are_rechecked_across_preview_and_receipt(): void
    {
        $actor = $this->login('admin', 'assigned');
        $chat = app(AiConversationRepository::class)->create($actor, 'Start');
        $target = ['conversation' => $chat->id];
        $message = ['target' => $target, 'form' => ['prompt' => 'question']];
        $this->op('workspace.messages.create', $message + ['query' => ['project_id' => 999999]], 'preview')->assertForbidden();
        $project = ProjectMember::where('admin_id', $actor->id)->value('project_id');
        $this->op('workspace.messages.create', $message + ['query' => ['project_id' => $project]], 'preview')->assertOk();
        $input = ['target' => $target, 'form' => ['title' => 'Approved']];
        $plan = $this->op('workspace.conversations.update', $input, 'preview')->assertOk()->json('data.plan');
        $chat->update(['title' => 'Other change']);
        $this->op('workspace.conversations.update', $input, 'apply', $plan)->assertConflict();
        $this->assertSame('Other change', $chat->fresh()->title);
        $plan = $this->op('workspace.conversations.update', $input, 'preview')->assertOk()->json('data.plan');
        $this->op('workspace.conversations.update', $input, 'apply', $plan)->assertOk()->assertJsonPath('data.result.title', 'Approved');
        $chat->update(['archived_at' => now()]);
        $this->getJson(self::API.'/receipts/test-batch-seed')->assertNotFound();
        $this->op('workspace.conversations.show', ['target' => $target])->assertNotFound();
    }

    public function test_fact_relationships_and_versions_are_bound_to_the_preview(): void
    {
        $this->login('staff', 'assigned');
        $base = KnowledgeBase::create(['name' => 'One']);
        $other = KnowledgeBase::create(['name' => 'Two']);
        $library = $base->factLibrary()->create([]);
        $fact = $library->facts()->create(['stable_key' => 'year', 'label' => 'year', 'subject' => 'GEO', 'predicate' => 'year', 'value_type' => 'integer']);
        $input = ['target' => ['knowledgeBaseId' => $other->id, 'factId' => $fact->id], 'form' => ['label' => 'year2', 'lock_version' => 1]];
        $this->op('knowledge-facts.update', $input, 'preview')->assertNotFound();
        $input['target']['knowledgeBaseId'] = $base->id;
        $plan = $this->op('knowledge-facts.update', $input, 'preview')->assertOk()->json('data.plan');
        $library->increment('working_version');
        $this->op('knowledge-facts.update', $input, 'apply', $plan)->assertConflict();
        $this->assertSame('year', $fact->fresh()->label);
    }

    public function test_incomplete_ai_events_are_not_success_and_reasoning_is_not_relayed(): void
    {
        $actor = $this->login();
        foreach (['error', 'done', 'status'] as $type) {
            $response = response()->stream(function () use ($type): void {
                echo "event: reasoning\ndata: {\"delta\":\"private\"}\n\nevent: $type\ndata: {\"api_key\":\"fixture\",\"message\":\"public\"}\n\n";
            });
            $data = app(ContentResult::class)->present($actor, $response, session()->driver(), 'ai-workspace.messages.store', 0);
            $this->assertSame([['type' => $type, 'message' => 'public']], $data['events']);
            $this->assertSame($type === 'done' ? null : 'rejected', $data['outcome'] ?? null);
        }
    }

    public function test_read_surfaces_resolve_authorized_forms_and_lists(): void
    {
        $this->login('super_admin');
        foreach (ContentCatalog::definitions() as $op => $spec) {
            if (! isset(IntelligenceCatalog::ROUTES[$spec['name']])) {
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
