<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\ArticleAiOptimizationRun;
use App\Models\DistributionChannel;
use App\Models\LeadForm;
use App\Models\LeadSubmission;
use App\Models\ManagementOperation;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\TaskCitySubsitePolicy;
use App\Models\TaskRun;
use App\Models\Title;
use App\Models\TitleLibrary;
use App\Services\Admin\ProjectService;
use App\Services\Api\AccountManagement;
use App\Services\GeoFlow\ArticleAiOptimizationCoordinator;
use App\Services\GeoFlow\JobQueueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Browser\AccountOptimizationFixture;
use Tests\TestCase;

class AccountTaskPilotTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/management/account';

    private function fixture(): array
    {
        $owner = Admin::query()->create(['username' => 'owner', 'password' => 'pilot-test', 'role' => 'admin', 'status' => 'active']);
        $member = Admin::query()->create(['username' => 'member', 'password' => 'pilot-test', 'role' => 'admin', 'project_scope_mode' => 'assigned', 'status' => 'active']);
        $channel = DistributionChannel::query()->create(['name' => 'A', 'domain' => 'a.example.test', 'endpoint_url' => 'https://a.example.test', 'status' => 'active']);
        $projects = app(ProjectService::class);
        $projects->ensureDefaultProject();
        $a = $projects->createProject($owner, ['name' => 'A', 'channel_ids' => [$channel->id], 'member_ids' => [$member->id]]);
        $b = $projects->createProject($owner, ['name' => 'B']);
        $library = TitleLibrary::query()->create(['name' => 'Headlines', 'title_count' => 1]);
        Title::query()->create(['library_id' => $library->id, 'title' => 'Test headline', 'used_count' => 0, 'usage_count' => 0]);
        $task = Task::query()->create(['name' => 'Alpha', 'title_library_id' => $library->id, 'status' => 'active', 'schedule_enabled' => 1, 'project_id' => $a->id, 'article_limit' => 1, 'created_count' => 0, 'need_review' => true, 'publish_scope' => 'local_only']);
        $other = $task->replicate()->fill(['project_id' => $b->id, 'name' => 'Beta', 'status' => 'paused']);
        $other->save();
        config(['geoflow.account_pilot_admin_ids' => [$member->id, $owner->id]]);

        return [$member, $owner, $task, $other, $channel];
    }

    private function loginAs(Admin $actor, string $set = 'account'): string
    {
        return $this->postJson(self::API.'/sessions', ['username' => $actor->username, 'password' => 'pilot-test', 'permission_set' => $set])->assertOk()->json('data.token');
    }

    public function test_web_and_account_have_the_same_project_and_task_sets_and_isolate_tokens(): void
    {
        [$member,$owner,$task,$other] = $this->fixture();
        foreach ([$owner, $member] as $actor) {
            $web = $this->actingAs($actor, 'admin')->get(route('admin.tasks.index'))->assertOk();
            $token = $this->loginAs($actor);
            $this->withToken($token)->getJson('/api/v1/tasks')->assertUnauthorized();
            $actual = $this->getJson(self::API.'/tasks')->assertOk();
            $this->assertEqualsCanonicalizing(collect($web->viewData('tasks'))->pluck('id')->all(), collect($actual->json('data.items'))->pluck('id')->all());
            $this->getJson(self::API.'/tasks/'.$other->id)->assertStatus($actor->is($member) ? 403 : 200);
        }
        $this->getJson(self::API.'/projects')->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $task->project_id);
        $this->getJson(self::API.'/tasks?project_id='.$other->project_id)->assertForbidden();
        $this->withToken($owner->createToken('legacy', ['*'])->plainTextToken)->getJson(self::API.'/session')->assertUnauthorized();
    }

    public function test_preview_and_apply_persist_channels_and_city_together_and_reject_stale_plans(): void
    {
        [$member,,$task,,$channel] = $this->fixture();
        $url = self::API.'/tasks/'.$task->id;
        $this->withToken($this->loginAs($member));
        $input = ['project_id' => $task->project_id, 'changes' => ['name' => 'Updated', 'publish_scope' => 'local_and_distribution', 'distribution_channel_ids' => [$channel->id], 'city_subsite_enabled' => true]];
        $this->postJson($url.'/preview', ['changes' => ['unknown' => 42] + $input['changes']] + $input)->assertUnprocessable();
        $plan = $this->postJson($url.'/preview', $input)->assertOk()->json('data.plan');
        $this->assertSame('Alpha', $task->fresh()->name);
        $this->assertNull($task->citySubsitePolicy);
        $this->withHeader('X-Client-Request-Id', 'update-operation-1');
        $this->postJson($url.'/update', $input + ['plan' => $plan])->assertOk()->assertJsonPath('data.result.name', 'Updated');
        $this->assertTrue($task->fresh()->citySubsitePolicy->enabled);
        $this->assertSame([$channel->id], $task->fresh()->distributionChannels->modelKeys());
        $this->postJson($url.'/update', $input + ['plan' => $plan])->assertOk()->assertJsonPath('data.replayed', true);
        $this->withHeader('X-Client-Request-Id', 'update-operation-2')->postJson($url.'/update', $input + ['plan' => $plan])->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('data.city_subsite_enabled', true);
    }

    public function test_queued_work_and_receipts_recheck_membership_after_revocation(): void
    {
        Queue::fake();
        [$member,,$task] = $this->fixture();
        $url = self::API.'/tasks/'.$task->id;
        $this->withToken($this->loginAs($member));
        $input = ['project_id' => $task->project_id, 'action' => 'tasks.enqueue'];
        $plan = $this->postJson($url.'/access-review', $input)->assertOk()->assertJsonPath('data.allowed', true)->json('data.plan');
        $body = ['project_id' => $task->project_id, 'plan' => $plan];
        $this->withHeader('X-Client-Request-Id', 'enqueue-operation-1')->postJson($url.'/enqueue', $body)->assertOk()->assertJsonPath('data.state', 'queued');
        $this->postJson($url.'/enqueue', $body)->assertOk()->assertJsonPath('data.replayed', true);
        $run = TaskRun::query()->sole();
        ProjectMember::query()->where('admin_id', $member->id)->delete();
        $this->getJson(self::API.'/receipts/enqueue-operation-1')->assertForbidden();
        $this->assertNull(app(JobQueueService::class)->claimPendingJobById($run->id, 'test-worker'));
        $this->assertSame('cancelled', $run->fresh()->status);
    }

    public function test_pilot_switch_login_limits_and_admin_changes_invalidate_sessions(): void
    {
        [$member,$owner] = $this->fixture();
        $this->withToken($this->loginAs($member))->getJson(self::API.'/session')->assertOk();
        config(['geoflow.account_pilot_admin_ids' => []]);
        $this->getJson(self::API.'/session')->assertUnauthorized();
        $this->postJson(self::API.'/sessions', ['username' => 'owner', 'password' => 'pilot-test', 'permission_set' => 'account'])->assertForbidden();
        $this->assertSame(0, $owner->tokens()->count());
        config(['geoflow.account_pilot_admin_ids' => [$member->id, $owner->id]]);
        $this->withToken($this->loginAs($owner));
        $owner->increment('auth_version');
        $this->getJson(self::API.'/session')->assertUnauthorized();
        $this->withToken($this->loginAs($member));
        $this->travel(31)->minutes();
        $this->getJson(self::API.'/session')->assertUnauthorized();
    }

    public function test_restricted_sets_fail_closed_for_write_and_automatic_publication(): void
    {
        [$member,,$task] = $this->fixture();
        $url = self::API.'/tasks/'.$task->id;
        $base = ['project_id' => $task->project_id];
        $this->withToken($this->loginAs($member, 'read'));
        $this->getJson(self::API.'/session')->assertJsonPath('data.editable_fields', []);
        $this->getJson($url)->assertOk();
        $this->postJson($url.'/preview', $base + ['changes' => ['name' => 'X']])->assertForbidden();
        $this->postJson($url.'/access-review', $base + ['action' => 'tasks.enqueue'])->assertForbidden();
        $task->update(['need_review' => false]);
        $this->withToken($this->loginAs($member, 'tasks'));
        $this->postJson($url.'/access-review', $base + ['action' => 'tasks.enqueue'])->assertForbidden();
        $this->postJson($url.'/preview', $base + ['changes' => ['name' => 'X']])->assertForbidden();
        $this->withToken($this->loginAs($member));
        $this->postJson($url.'/access-review', $base + ['action' => 'tasks.enqueue'])->assertOk()->assertJsonPath('data.after.requires_publication', true);
        $this->assertDatabaseCount('task_runs', 0);
        $this->assertSame('Alpha', $task->fresh()->name);
    }

    public function test_unknown_nested_inputs_hidden_channels_and_incomplete_targets_never_change_state(): void
    {
        [$member,,$task,$other] = $this->fixture();
        $this->withToken($this->loginAs($member));
        $url = self::API.'/tasks/'.$task->id.'/preview';
        $base = ['project_id' => $task->project_id];
        $patch = ['publish_scope' => 'local_and_distribution', 'name' => 'X'];
        $this->postJson(self::API.'/tasks/'.$other->id.'/preview', $base + ['changes' => $patch])->assertForbidden();
        $this->postJson($url, ['project_id' => $other->project_id, 'changes' => $patch])->assertForbidden();
        foreach ([['city_subsite_enabld' => true], ['city_allowed_levels' => [['level' => 2]]],
            ['distribution_channel_ids' => ['channel' => 1]], ['city_subsite_enabled' => true, 'city_scope_mode' => 'selected_regions'],
            ['city_region_adcodes' => ['999999']], ['project_id' => $other->project_id]] as $bad) {
            $this->postJson($url, $base + ['changes' => $patch + $bad])->assertUnprocessable();
        }
        $this->postJson($url, $base + ['changes' => $patch + ['distribution_channel_ids' => [999]]])->assertForbidden();
        $this->assertDatabaseCount('management_operations', 0);
        $this->assertSame('Alpha', $task->fresh()->name);
        $this->assertDatabaseCount('task_city_subsite_policies', 0);
        $this->assertDatabaseCount('task_distribution_channels', 0);
    }

    public function test_update_plan_binds_actor_payload_expiry_revision_and_channel_state(): void
    {
        [$member,$owner,$task,,$channel] = $this->fixture();
        $token = $this->loginAs($member);
        $this->withToken($token);
        $url = self::API.'/tasks/'.$task->id;
        $body = ['project_id' => $task->project_id, 'changes' => ['name' => 'X', 'publish_scope' => 'local_and_distribution', 'distribution_channel_ids' => [$channel->id]]];
        $plan = $this->postJson($url.'/preview', $body)->assertOk()->json('data.plan');
        $this->withHeader('X-Client-Request-Id', 'update-stale-plan');
        $this->withToken($this->loginAs($owner))->postJson($url.'/update', $body + ['plan' => $plan])->assertConflict();
        $this->withToken($token)->postJson($url.'/update', ['changes' => ['name' => 'Y']] + $body + ['plan' => $plan])->assertConflict();
        $task->update(['name' => 'Edited in Web']);
        $this->postJson($url.'/update', $body + ['plan' => $plan])->assertConflict();
        $plan = $this->postJson($url.'/preview', $body)->assertOk()->json('data.plan');
        $channel->update(['domain' => 'replacement.example.test']);
        $this->postJson($url.'/update', $body + ['plan' => $plan])->assertConflict();
        $channel->update(['domain' => 'a.example.test']);
        $channel->update(['status' => 'deleting']);
        $this->postJson($url.'/update', $body + ['plan' => $plan])->assertConflict();
        $channel->update(['status' => 'active']);
        $this->travel(6)->minutes();
        $this->postJson($url.'/update', $body + ['plan' => $plan])->assertConflict();
        $this->assertSame('Edited in Web', $task->fresh()->name);
        $this->assertDatabaseCount('management_operations', 0);
        $this->assertDatabaseCount('task_distribution_channels', 0);
    }

    public function test_local_only_preview_and_result_remove_channels_and_disable_city(): void
    {
        [$member,,$task,,$channel] = $this->fixture();
        $task->update(['publish_scope' => 'local_and_distribution']);
        $task->distributionChannels()->sync([$channel->id]);
        $task->citySubsitePolicy()->create(['enabled' => true]);
        $this->withToken($this->loginAs($member));
        $url = self::API.'/tasks/'.$task->id;
        $body = ['project_id' => $task->project_id, 'changes' => ['publish_scope' => 'local_only']];
        $plan = $this->postJson($url.'/preview', $body)->assertOk()->assertJsonPath('data.after.city_subsite_enabled', false)->assertJsonPath('data.after.distribution_channel_ids', [])->json('data.plan');
        $this->assertTrue($task->fresh()->citySubsitePolicy->enabled);
        $this->withHeader('X-Client-Request-Id', 'pilot-local-only')->postJson($url.'/update', $body + ['plan' => $plan])->assertOk();
        $this->assertFalse($task->fresh()->citySubsitePolicy->enabled);
        $this->assertSame([], $task->fresh()->distributionChannels->modelKeys());
        $this->postJson($url.'/update', ['changes' => ['name' => 'Wrong']] + $body + ['plan' => $plan])->assertConflict();
        $this->withToken($this->loginAs($member))->getJson(self::API.'/receipts/pilot-local-only')->assertOk()->assertJsonPath('data.result.publish_scope', 'local_only');
    }

    public function test_title_readiness_errors_do_not_disclose_other_projects(): void
    {
        [$member,,$task,$other] = $this->fixture();
        $other->update(['status' => 'active']);
        $task->update(['article_limit' => 3]);
        $this->withToken($this->loginAs($member))->postJson(self::API.'/tasks/'.$task->id.'/preview', [
            'project_id' => $task->project_id, 'changes' => ['name' => 'X'],
        ])->assertUnprocessable()->assertDontSee('Beta')->assertJsonMissingPath('error.details.title_readiness');
    }

    public function test_failed_readback_rolls_back_task_pivot_city_and_receipt(): void
    {
        [$member,,$task,,$channel] = $this->fixture();
        $url = self::API.'/tasks/'.$task->id;
        $this->withToken($this->loginAs($member));
        $input = ['project_id' => $task->project_id, 'changes' => ['name' => 'Rollback', 'publish_scope' => 'local_and_distribution',
            'distribution_channel_ids' => [$channel->id], 'city_subsite_enabled' => true]];
        $plan = $this->postJson($url.'/preview', $input)->assertOk()->json('data.plan');
        // Simulate a persistence adapter returning success while dropping a requested field.
        TaskCitySubsitePolicy::created(static function ($policy): void {
            $policy->newQuery()->whereKey($policy->id)->update(['enabled' => false]);
        });
        $this->withHeader('X-Client-Request-Id', 'failed-readback-1')->postJson($url.'/update', $input + ['plan' => $plan])
            ->assertConflict()->assertJsonPath('error.code', 'readback_mismatch');
        $this->assertSame('Alpha', $task->fresh()->name);
        $this->assertSame('local_only', $task->fresh()->publish_scope);
        foreach (['task_distribution_channels', 'task_city_subsite_policies', 'management_operations', 'task_runs'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_logout_cancels_pending_job_and_same_account_can_reconcile_after_login(): void
    {
        Queue::fake();
        [$member,$owner,$task] = $this->fixture();
        $url = self::API.'/tasks/'.$task->id;
        $this->withToken($this->loginAs($member));
        $base = ['project_id' => $task->project_id];
        $plan = $this->postJson($url.'/access-review', $base + ['action' => 'tasks.enqueue'])->assertOk()->json('data.plan');
        $this->withHeader('X-Client-Request-Id', 'enqueue-logout-1')->postJson($url.'/enqueue', $base + ['plan' => $plan])->assertOk();
        $this->postJson(self::API.'/logout')->assertOk();
        $this->getJson(self::API.'/session')->assertUnauthorized();
        $this->assertNull(app(JobQueueService::class)->claimPendingJobById(TaskRun::query()->sole()->id, 'worker'));
        $this->withToken($this->loginAs($owner))->getJson(self::API.'/receipts/enqueue-logout-1')->assertNotFound();
        $this->withToken($this->loginAs($member))->getJson(self::API.'/receipts/enqueue-logout-1')->assertOk()->assertJsonPath('data.state', 'cancelled');
    }

    public function test_web_pilot_job_also_rechecks_membership_before_claim(): void
    {
        Queue::fake();
        [$member,,$task] = $this->fixture();
        $this->actingAs($member, 'admin')->postJson(route('admin.tasks.batch'), ['task_id' => $task->id, 'action' => 'start'])->assertOk();
        $run = TaskRun::query()->sole();
        ProjectMember::query()->where('admin_id', $member->id)->delete();
        $this->assertNull(app(JobQueueService::class)->claimPendingJobById($run->id, 'worker'));
        $this->assertSame('cancelled', $run->fresh()->status);
    }

    public function test_channel_deletion_between_enqueue_and_claim_cancels_work(): void
    {
        Queue::fake();
        [$member,,$task,,$channel] = $this->fixture();
        $task->update(['publish_scope' => 'local_and_distribution']);
        $task->distributionChannels()->sync([$channel->id]);
        $url = self::API.'/tasks/'.$task->id;
        $this->withToken($this->loginAs($member));
        $base = ['project_id' => $task->project_id];
        $plan = $this->postJson($url.'/access-review', $base + ['action' => 'tasks.enqueue'])->assertOk()->json('data.plan');
        $this->withHeader('X-Client-Request-Id', 'enqueue-delete-1')->postJson($url.'/enqueue', $base + ['plan' => $plan])->assertOk();
        $channel->update(['status' => 'deleting']);
        $this->assertNull(app(JobQueueService::class)->claimPendingJobById(TaskRun::query()->sole()->id, 'test-worker'));
        $this->getJson(self::API.'/receipts/enqueue-delete-1')->assertOk()->assertJsonPath('data.state', 'cancelled');
    }

    private function action(string $action, array $input, string $mode = 'preview', ?string $plan = null, string $id = 'batch-test-1'): TestResponse
    {
        $body = compact('action', 'mode', 'input');
        if ($plan !== null) {
            $body['plan'] = $plan;
        }

        return $this->postJson(self::API.'/actions', $body, $mode === 'apply' ? ['X-Client-Request-Id' => $id] : []);
    }

    public function test_account_contract_gates_personal_settings_devices_and_restricted_sessions(): void
    {
        [$member,$owner] = $this->fixture();
        $device = $owner->createToken('private', ['browser-operations:read'])->accessToken;
        config(['geoflow.admin_ui_v3_enabled' => false]);
        $this->withToken($this->loginAs($member));
        foreach (['account.show', 'account.recent.list', 'account.profile.update', 'account.password.update'] as $action) {
            $this->action($action, [], str_ends_with($action, 'update') ? 'preview' : 'read')->assertForbidden();
        }
        $this->action('browser-clients.list', [], 'read')->assertJsonCount(0, 'data.items');
        $this->action('browser-clients.revoke', ['token_id' => $device->id])->assertNotFound();
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $device->id]);
        config(['geoflow.admin_ui_v3_enabled' => true]);
        foreach (['read', 'tasks'] as $set) {
            $this->withToken($this->loginAs($owner, $set));
            foreach (['account.profile.update', 'account.password.update', 'account.locale.update', 'account.welcome.dismiss',
                'browser-clients.revoke', 'lead-forms.delete', 'leads.update', 'optimization.start', 'optimization.rollback'] as $action) {
                $this->action($action, [])->assertForbidden();
            }
            $this->action('leads.export', ['project_id' => 'all'], 'read')->assertForbidden();
        }
        foreach (['account.show', 'browser-clients.list', 'leads.list', 'lead-forms.list', 'optimization.candidate'] as $op) {
            $this->action($op, [], 'read')->assertForbidden();
        }
    }

    public function test_locale_is_isolated_between_active_sessions_of_one_actor(): void
    {
        [$member] = $this->fixture();
        $one = $this->loginAs($member);
        $two = $this->loginAs($member);
        $route = self::API.'/session';
        $default = $this->withToken($two)->getJson($route)->assertOk()->json('data.locale');
        $input = ['locale' => $default === 'en' ? 'zh_CN' : 'en'];
        $this->withToken($one);
        $plan = $this->action('account.locale.update', $input)->assertOk()->json('data.plan');
        $this->action('account.locale.update', $input, 'apply', $plan)->assertOk();
        $this->getJson($route)->assertJsonPath('data.locale', $input['locale']);
        $this->withToken($two)->getJson($route)->assertJsonPath('data.locale', $default);
    }

    public function test_all_roles_have_matching_home_route_and_server_enforced_action_catalog(): void
    {
        config(['geoflow.admin_ui_v3_enabled' => true]);
        foreach ([['super_admin', 'all'], ['admin', 'all'], ['admin', 'assigned'], ['staff', 'assigned'], ['client', 'assigned']] as [$role,$scope]) {
            $actor = Admin::query()->create(['username' => $role.'_'.$scope, 'role' => $role, 'project_scope_mode' => $scope, 'password' => 'pilot-test', 'status' => 'active']);
            config(['geoflow.account_pilot_admin_ids' => [$actor->id]]);
            $session = $this->withToken($this->loginAs($actor))->getJson(self::API.'/session')->assertOk()->json('data');
            $this->actingAs($actor, 'admin')->get(route('admin.login'))->assertRedirect(route($session['home_route']));
            $this->app['auth']->forgetGuards();
            foreach ([
                'lead-forms' => 'lead_forms.manage', 'browser-clients' => 'browser_clients.manage',
                'optimization' => 'articles.manage', 'leads' => 'leads.view', 'account' => null,
            ] as $group => $permission) {
                foreach ([AccountManagement::READS, AccountManagement::WRITES] as $index => $actions) {
                    foreach ($actions as $op) {
                        if (! str_starts_with($op, $group.'.')) {
                            continue;
                        }
                        $allowed = $permission === null || $actor->hasPermission($op === 'leads.update' ? 'leads.manage' : $permission);
                        $this->assertSame($allowed ? ($index ? 'preview_required' : 'read') : null, $session['catalog'][$op] ?? null, $role.' '.$op);
                        if (! $allowed) {
                            $this->action($op, [], $index ? 'preview' : 'read')->assertForbidden();
                        }
                    }
                }
            }
        }
    }

    public function test_sensitive_changes_bind_profile_version_and_revoke_without_recording_passwords(): void
    {
        [$member] = $this->fixture();
        config(['geoflow.admin_ui_v3_enabled' => true]);
        $this->withToken($this->loginAs($member));
        $version = $this->action('account.show', [], 'read')->assertOk()->json('data.profile_version');
        $data = ['profile_version' => $version, 'display_name' => 'Revised', 'email' => 'me@example.test'];
        $plan = $this->action('account.profile.update', $data)->assertOk()->json('data.plan');
        $member->update(['display_name' => 'Changed']);
        $this->action('account.profile.update', $data, 'apply', $plan)->assertUnprocessable();
        $this->assertSame('Changed', $member->refresh()->display_name);
        $secret = bin2hex(random_bytes(14));
        $password = ['password' => $secret, 'password_confirmation' => $secret];
        $this->action('account.password.update', $password + ['current_password' => 'wrong'])->assertUnprocessable();
        $password['current_password'] = 'pilot-test';
        $preview = $this->action('account.password.update', $password)->assertOk();
        $receipt = $this->action('account.password.update', $password, 'apply', $preview->json('data.plan'))->assertOk();
        $this->assertSame(0, $member->tokens()->count());
        $this->getJson(self::API.'/session')->assertUnauthorized();
        foreach ([$secret, 'pilot-test'] as $value) {
            $this->assertStringNotContainsString($value, $preview->getContent().$receipt->getContent().ManagementOperation::all()->toJson());
        }
    }

    public function test_export_pages_are_bounded_and_resume_without_gaps(): void
    {
        [$member] = $this->fixture();
        $project = app(ProjectService::class)->ensureDefaultProject();
        $membership = ProjectMember::query()->create(['admin_id' => $member->id, 'project_id' => $project->id, 'can_export_leads' => true]);
        $this->withToken($this->loginAs($member));
        $form = LeadForm::query()->create(['name' => 'Contact', 'slug' => 'contact', 'status' => 'active', 'fields' => []]);
        $input = ['project_id' => $project->id];
        $row = ['lead_form_id' => $form->id, 'payload' => '{}', 'status' => 'new'];
        foreach (range(1, 5) as $batch) {
            DB::table('lead_submissions')->insert(array_fill(0, 200, $row));
        }
        DB::table('lead_submissions')->insert(array_fill(0, 40, ['payload' => json_encode(['large' => str_repeat('a', 50000)])] + $row));
        $ids = LeadSubmission::query()->orderBy('id')->pluck('id')->all();
        $page = $this->action('leads.export', $input, 'read')->assertOk()->json('data');
        $this->assertSame(1000, $page['count']);
        $this->assertSame($ids[999], $page['next_id']);
        $csv = base64_decode($page['csv_base64'], true);
        $page = $this->action('leads.export', $input + ['after_id' => $page['next_id']], 'read')->assertOk()->json('data');
        $this->assertNotNull($page['next_id']);
        $this->assertLessThanOrEqual(1572864, strlen(base64_decode($page['csv_base64'], true)));
        $csv .= base64_decode($page['csv_base64'], true);
        $next = $input + ['after_id' => $page['next_id']];
        $last = $this->action('leads.export', $next, 'read')->assertOk()->json('data');
        $this->assertNull($last['next_id']);
        $csv .= base64_decode($last['csv_base64'], true);
        $this->assertSame(1, substr_count($csv, "\xEF\xBB\xBF"));
        $lines = array_slice(explode("\n", trim($csv)), 1);
        $this->assertSame($ids, array_map(fn (string $line): int => (int) $line, $lines));
        $membership->update(['can_export_leads' => false]);
        $this->action('leads.export', $next, 'read')->assertForbidden();
    }

    public function test_lead_stats_scope_followup_conflict_and_export_reauthorization(): void
    {
        [$member,$owner,, $other] = $this->fixture();
        $form = LeadForm::query()->create(['name' => 'Contact', 'slug' => 'contact', 'status' => 'active', 'fields' => []]);
        $lead = LeadSubmission::query()->create(['lead_form_id' => $form->id, 'payload' => ['name' => 'Person'], 'status' => 'new', 'note' => 'Original']);
        $project = app(ProjectService::class)->ensureDefaultProject();
        $membership = ProjectMember::query()->create(['admin_id' => $member->id, 'project_id' => $project->id, 'can_export_leads' => true]);
        $this->withToken($this->loginAs($owner));
        $this->action('leads.list', ['project_id' => $other->project_id], 'read')->assertOk()->assertJsonPath('data.stats.total', 0)->assertJsonCount(0, 'data.items');
        $this->withToken($this->loginAs($member));
        $filter = ['project_id' => $project->id];
        $this->action('leads.list', $filter + ['search' => 'absent'], 'read')->assertOk()->assertJsonPath('data.stats.total', 1)->assertJsonPath('data.total', 0);
        $this->action('leads.export', $filter, 'read')->assertOk()->assertJsonPath('data.count', 1);
        $membership->update(['can_export_leads' => false]);
        $this->action('leads.export', $filter + ['after_id' => 1], 'read')->assertForbidden();
        $input = $filter + ['submission_id' => $lead->id, 'note' => 'New', 'status' => 'contacted'];
        $plan = $this->action('leads.update', $input)->assertOk()->json('data.plan');
        $lead->update(['note' => 'Other']);
        $this->action('leads.update', $input, 'apply', $plan)->assertConflict();
        $this->assertSame('Other', $lead->refresh()->note);
        $plan = $this->action('leads.update', $input)->assertOk()->json('data.plan');
        $this->action('leads.update', $input, 'apply', $plan)->assertOk();
        $membership->delete();
        $this->action('leads.update', $input, 'apply', $plan)->assertForbidden();
        $this->getJson(self::API.'/receipts/batch-test-1')->assertForbidden();
    }

    public function test_form_plans_reject_nested_unknowns_and_new_submissions(): void
    {
        [, $owner] = $this->fixture();
        $this->withToken($this->loginAs($owner));
        $field = ['name' => 'phone', 'label' => 'Phone', 'type' => 'phone'];
        $form = ['name' => '咨询', 'status' => 'active', 'fields' => [$field]];
        foreach ([['options' => [[]]], ['unexpected' => true], ['type' => 'unknown']] as $invalid) {
            $this->action('lead-forms.create', ['form' => array_replace($form, ['fields' => [$invalid + $field]])])->assertUnprocessable();
        }
        $input = compact('form');
        $plan = $this->action('lead-forms.create', $input)->assertOk()->json('data.plan');
        $id = $this->action('lead-forms.create', $input, 'apply', $plan)->assertOk()->json('data.result.form_id');
        $target = ['form_id' => $id];
        $delete = $this->action('lead-forms.delete', $target)->assertOk()->json('data.plan');
        LeadSubmission::query()->create(['lead_form_id' => $id, 'payload' => [], 'status' => 'new']);
        $this->action('lead-forms.delete', $target, 'apply', $delete, 'delete-guard')->assertUnprocessable();
        $this->assertDatabaseHas('lead_forms', ['id' => $id]);
    }

    public function test_optimization_enforces_run_ownership_and_persists_stale_outcome_without_success_receipt(): void
    {
        [, $owner,$task] = $this->fixture();
        config(['geoflow.ai_quality_optimization_enabled' => true]);
        [$article,$model] = AccountOptimizationFixture::make($owner, $task->project_id);
        $this->withToken($this->loginAs($owner));
        $run = app(ArticleAiOptimizationCoordinator::class)->start($article, 'excellent_80', $model, ArticleAiOptimizationRun::TRIGGER_ADMIN_MANUAL, $owner->id, dispatch: false);
        $target = ['project_id' => $task->project_id, 'article_id' => $article->id];
        $this->action('optimization.candidate', $target + ['run_id' => $run->id + 1], 'read')->assertNotFound();
        $run->forceFill(['status' => 'candidate_ready', 'candidate_hash' => str_repeat('a', 64), 'base_article_hash' => str_repeat('f', 64)])->save();
        $target['run_id'] = $run->id;
        $this->action('optimization.apply', $target + ['candidate_hash' => str_repeat('b', 64)])->assertConflict();
        $target['candidate_hash'] = $run->candidate_hash;
        $plan = $this->action('optimization.apply', $target)->assertOk()->json('data.plan');
        $this->action('optimization.apply', $target, 'apply', $plan)->assertConflict();
        $this->assertSame('stale', $run->refresh()->status);
        $this->assertDatabaseMissing('management_operations', ['client_request_id' => 'batch-test-1']);
    }

    public function test_filtered_project_index_and_totals_match_the_web_for_archived_memberships(): void
    {
        [$member,$owner,$task] = $this->fixture();
        app(ProjectService::class)->toggleStatus(Project::findOrFail($task->project_id), 'archived');
        foreach ([$member, $owner] as $admin) {
            $filters = ['search' => 'A', 'status' => 'archived'];
            $web = $this->actingAs($admin, 'admin')->get(route('admin.projects.index', $filters))->assertOk();
            $cli = $this->withToken($this->loginAs($admin))->action('projects.index', $filters, 'read')->assertOk()->json('data');
            $this->assertSame($web->viewData('stats'), $cli['stats']);
            $this->assertSame([$task->project_id], array_column($cli['items'], 'id'));
            $this->assertSame($web->viewData('snapshots')[$task->project_id], $cli['items'][0]['snapshot']);
        }
    }

    public function test_project_and_task_permissions_are_enforced_without_the_cli_catalog(): void
    {
        [$member,$owner,$task,$other] = $this->fixture();
        $target = ['project_id' => $task->project_id, 'task_id' => $task->id];
        foreach (['staff', 'client'] as $role) {
            $member->forceFill(['role' => $role])->save();
            $this->withToken($this->loginAs($member));
            $this->action('projects.get', ['project_id' => $task->project_id], 'read')->assertOk();
            foreach (['projects.create', 'projects.update', 'projects.archive', 'projects.restore', 'members.quick-client', 'members.add', 'members.export', 'members.remove'] as $operation) {
                $this->action($operation, $target)->assertForbidden();
            }
            $this->action('tasks.stop', $target)->assertStatus($role === 'staff' ? 200 : 403);
            $this->action('tasks.delete', ['task_id' => $other->id] + $target)->assertForbidden();
            $this->action('tasks.health', ['project_id' => $other->project_id], 'read')->assertForbidden();
        }
        $this->getJson(self::API.'/tasks')->assertForbidden();
        $this->action('tasks.options', ['project_id' => $task->project_id], 'read')->assertForbidden();
        $this->action('topics.create', $target)->assertForbidden();
        $this->withToken($this->loginAs($owner, 'read'));
        $this->action('tasks.stop', $target)->assertForbidden();
        $this->action('leads.export', ['project_id' => 'all'], 'read')->assertForbidden();
        $this->withToken($this->loginAs($owner, 'tasks'));
        $this->action('projects.create', ['name' => 'New'])->assertForbidden();
        $this->assertDatabaseCount('management_operations', 0);
    }

    public function test_member_and_channel_targets_must_belong_to_the_selected_project(): void
    {
        [$member,$owner,$task,$other] = $this->fixture();
        $foreign = ProjectMember::query()->create(['admin_id' => $owner->id, 'project_id' => $other->project_id]);
        $channel = DistributionChannel::query()->create(['name' => 'Outside', 'domain' => 'c.example.test', 'endpoint_url' => 'https://c.example.test', 'status' => 'active']);
        $project = ['project_id' => $task->project_id];
        $this->withToken($this->loginAs($member));
        $this->action('members.remove', $project + ['member_id' => $foreign->id])->assertForbidden();
        $this->action('members.add', $project + ['admin_id' => $owner->id])->assertForbidden();
        $this->action('projects.create', ['name' => 'Hidden'])->assertForbidden();
        $update = ['name' => 'Changed', 'primary_channel_id' => $channel->id];
        $this->action('projects.update', $project + $update)->assertForbidden();
        $this->actingAs($member, 'admin')->put(route('admin.projects.update', $task->project_id), $update)->assertForbidden();
        $this->assertDatabaseHas('projects', ['id' => $task->project_id, 'name' => 'A']);
        $this->assertDatabaseHas('project_members', ['id' => $foreign->id]);
    }

    public function test_changed_membership_and_revocation_invalidate_preview_and_export(): void
    {
        [$member,,$task] = $this->fixture();
        $this->withToken($this->loginAs($member));
        $project = ['project_id' => $task->project_id];
        $membership = ProjectMember::query()->where('admin_id', $member->id)->firstOrFail();
        $membership->update(['can_export_leads' => true]);
        $this->action('leads.export', $project, 'read')->assertOk();
        $plan = $this->action('projects.archive', $project)->assertOk()->json('data.plan');
        $membership->update(['can_export_leads' => false]);
        $this->action('leads.export', $project + ['after_id' => 50], 'read')->assertForbidden();
        $this->action('projects.archive', $project, 'apply', $plan)->assertConflict();
        $target = $project + ['task_id' => $task->id];
        $plan = $this->action('tasks.stop', $target)->assertOk()->json('data.plan');
        $membership->delete();
        $this->action('tasks.stop', $target, 'apply', $plan)->assertForbidden();
        $this->getJson(self::API.'/projects')->assertJsonCount(0, 'data.items');
        $this->getJson(self::API.'/tasks')->assertJsonCount(0, 'data.items');
        $this->assertDatabaseCount('management_operations', 0);
        $this->assertSame('active', $task->fresh()->status);
    }

    public function test_actions_bind_plans_to_input_session_and_request_id_and_reauthorize_receipts(): void
    {
        [$member,$owner,$task] = $this->fixture();
        $this->withToken($this->loginAs($member));
        $target = ['project_id' => $task->project_id, 'task_id' => $task->id];
        $this->action('tasks.stop', $target + ['scope' => 'all'])->assertUnprocessable();
        $this->action('tasks.stop', $target, 'read')->assertUnprocessable();
        $plan = $this->action('tasks.stop', $target)->assertOk()->json('data.plan');
        $this->action('tasks.delete', $target, 'apply', $plan)->assertConflict();
        $this->withToken($this->loginAs($owner));
        $this->action('tasks.stop', $target, 'apply', $plan)->assertConflict();
        $this->withToken($this->loginAs($member));
        $plan = $this->action('tasks.stop', $target)->assertOk()->json('data.plan');
        $this->action('tasks.stop', $target, 'apply', $plan)->assertOk()->assertJsonPath('data.replayed', false);
        $this->action('tasks.stop', $target, 'apply', $plan)->assertOk()->assertJsonPath('data.replayed', true);
        $this->action('tasks.stop', $target, 'apply', $plan, 'batch-test-2')->assertConflict();
        $this->action('tasks.delete', $target, 'apply', $plan)->assertConflict();
        $this->getJson(self::API.'/receipts/batch-test-1')->assertOk()->assertJsonPath('data.result.status', 'paused');
        ProjectMember::query()->where('admin_id', $member->id)->delete();
        $this->getJson(self::API.'/receipts/batch-test-1')->assertForbidden();
        $this->assertDatabaseCount('management_operations', 1);
    }

    public function test_stale_trash_sequence_and_expired_action_plan_leave_state_intact(): void
    {
        [$member,,$task] = $this->fixture();
        $this->withToken($this->loginAs($member));
        $target = ['project_id' => $task->project_id, 'task_id' => $task->id];
        $plan = $this->action('tasks.delete', $target)->assertOk()->json('data.plan');
        $this->travel(6)->minutes();
        $this->action('tasks.delete', $target, 'apply', $plan)->assertConflict();
        $plan = $this->action('tasks.delete', $target)->assertOk()->json('data.plan');
        $seq = $this->action('tasks.delete', $target, 'apply', $plan)->assertOk()->json('data.result.trash_sequence');
        $this->action('tasks.restore', $target + ['trash_sequence' => $seq + 1])->assertConflict();
        $this->action('tasks.restore', $target + ['trash_sequence' => $seq])->assertOk();
        DB::table('task_trash_entries')->where('task_id', $task->id)->update(['requires_super_admin_restore' => true]);
        $this->action('tasks.restore', $target + ['trash_sequence' => $seq])->assertForbidden();
        $this->assertSoftDeleted($task);
    }

    public function test_explicit_project_wins_over_a_cross_bound_channel_and_legacy_tasks_remain_visible(): void
    {
        [$member, , $task, $other, $channel] = $this->fixture();
        $other->distributionChannels()->sync([$channel->id]);
        $legacy = $other->replicate()->fill(['project_id' => null, 'name' => 'Inherited']);
        $legacy->save();
        $legacy->distributionChannels()->sync([$channel->id]);
        $project = ['project_id' => $task->project_id];
        $this->actingAs($member, 'admin');
        $web = $this->getJson(route('admin.tasks.health', $project))->assertOk()->json('tasks');
        $this->get(route('admin.tasks.edit', $other->id))->assertForbidden();
        $this->withToken($this->loginAs($member));
        $cli = $this->action('tasks.health', $project, 'read')->assertOk()->json('data.tasks');
        $this->assertEqualsCanonicalizing([$task->id, $legacy->id], array_column($web, 'id'));
        $this->assertSame(array_column($web, 'id'), array_column($cli, 'id'));
        $this->action('tasks.stop', $project + ['task_id' => $other->id])->assertForbidden();
        $this->action('tasks.stop', $project + ['task_id' => $legacy->id])->assertOk();
    }

    public function test_quick_client_secrets_are_absent_from_preview_receipt_and_journal(): void
    {
        [$member, , $task] = $this->fixture();
        $this->withToken($this->loginAs($member));
        $secret = bin2hex(random_bytes(14));
        $data = ['project_id' => $task->project_id, 'username' => 'temp_client', 'password' => $secret, 'confirm_password' => $secret];
        $response = $this->action('members.quick-client', $data)->assertOk();
        $this->assertStringNotContainsString($secret, $response->getContent());
        $this->assertDatabaseMissing('admins', ['username' => 'temp_client']);
        $plan = $response->json('data.plan');
        $receipt = $this->action('members.quick-client', $data, 'apply', $plan)->assertOk();
        $this->assertStringNotContainsString($secret, $receipt->getContent());
        $this->assertStringNotContainsString($secret, json_encode(ManagementOperation::all(), JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('admins', ['username' => 'temp_client', 'role' => 'client']);
    }

    public function test_topic_edits_require_version_owner_project_and_explicit_publication_policy(): void
    {
        [$member,$owner,$task] = $this->fixture();
        $service = app(ProjectService::class);
        $project = $service->ensureDefaultProject();
        $service->addMember($owner, $project, $member->id, false);
        $form = ['name' => 'Topic', 'target_site_key' => 'primary', 'topic_limit' => 3, 'interval_unit' => 'hour', 'interval_value' => 1, 'status' => 'paused'];
        $input = ['project_id' => $project->id, 'form' => $form];
        $this->withToken($this->loginAs($member, 'tasks'));
        $this->action('topics.create', $input)->assertUnprocessable();
        $input['form']['topic_settings'] = ['after' => 'auto_publish'];
        $this->action('topics.create', $input)->assertForbidden();
        $input['form']['topic_settings']['after'] = 'draft_only';
        $this->action('topics.create', ['project_id' => $task->project_id] + $input)->assertForbidden();
        $plan = $this->action('topics.create', $input)->assertOk()->json('data.plan');
        $id = $this->action('topics.create', $input, 'apply', $plan)->assertOk()->json('data.result.task_id');
        $input['task_id'] = $id;
        $input['form']['topic_config_version'] = 1;
        $input['form']['name'] = 'Revised';
        $this->withToken($this->loginAs($owner));
        $this->action('topics.edit', $input)->assertForbidden();
        $this->withToken($this->loginAs($member));
        $plan = $this->action('topics.edit', $input)->assertOk()->json('data.plan');
        Task::query()->whereKey($id)->increment('topic_config_version');
        $this->action('topics.edit', $input, 'apply', $plan, 'topic-edit-1')->assertConflict();
        $this->assertDatabaseHas('tasks', ['id' => $id, 'name' => 'Topic', 'project_id' => $project->id]);
    }

    public function test_account_role_changes_require_fresh_authorization_even_when_membership_is_unchanged(): void
    {
        [$member,,$task] = $this->fixture();
        $this->withToken($this->loginAs($member));
        $target = ['project_id' => $task->project_id, 'task_id' => $task->id];
        $plan = $this->action('tasks.stop', $target)->assertOk()->json('data.plan');
        $member->forceFill(['role' => 'client'])->save();
        $this->action('tasks.stop', $target, 'apply', $plan)->assertUnauthorized();
        $this->withToken($this->loginAs($member));
        $this->action('tasks.stop', $target)->assertForbidden();
        $this->action('projects.get', ['project_id' => $task->project_id], 'read')->assertOk();
        $member->forceFill(['role' => 'admin'])->save();
        $this->getJson(self::API.'/session')->assertUnauthorized();
        $this->assertSame('active', $task->fresh()->status);
    }
}
