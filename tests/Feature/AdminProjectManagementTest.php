<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\DistributionChannel;
use App\Models\HostedSiteProfile;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectSiteBinding;
use App\Services\GeoFlow\DistributionChannelDeletionService;
use App\Support\AdminUiRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminProjectManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_projects_navigation_entry_is_placed_directly_above_data_center_in_data_group(): void
    {
        $registry = app(AdminUiRegistry::class);
        $superAdmin = new Admin(['role' => AdminRole::SuperAdmin->value]);

        $groups = collect($registry->navigation($superAdmin))->keyBy('id');
        $this->assertTrue($groups->has('data'));

        $dataItems = array_column($groups['data']['items'], 'key');
        $this->assertSame(['projects', 'dashboard'], $dataItems);
        $this->assertSame('admin.projects.index', $groups['data']['items'][0]['route']);
        $this->assertSame('admin.analytics', $groups['data']['items'][1]['route']);
    }

    public function test_default_project_is_seeded_bound_to_primary_and_cannot_be_archived(): void
    {
        $superAdmin = $this->createAdmin('proj_root', AdminRole::SuperAdmin->value);

        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($superAdmin, 'admin')
            ->get(route('admin.projects.index'))
            ->assertOk()
            ->assertSee(__('admin.projects.default_badge'));

        $defaultProject = Project::query()->where('is_default', true)->firstOrFail();
        $this->assertTrue($defaultProject->bindsPrimarySite());
        $this->assertSame(Project::DEFAULT_SLUG, $defaultProject->slug);

        $this->post(route('admin.projects.toggle-status', ['project' => $defaultProject->id]), [
            'next_status' => Project::STATUS_ARCHIVED,
        ])->assertSessionHasErrors('project');

        $this->assertSame(Project::STATUS_ACTIVE, $defaultProject->refresh()->status);
    }

    public function test_project_can_bind_hosted_site_exclusively_and_rejects_deleting_channels(): void
    {
        $superAdmin = $this->createAdmin('proj_binder', AdminRole::SuperAdmin->value);
        $hostedChannel = $this->createHostedChannel('client-a.hosted.example.com', 'Client A Site');
        $deletingChannel = DistributionChannel::query()->create([
            'name' => 'Deleting Channel',
            'domain' => 'deleting.example.com',
            'endpoint_url' => 'https://deleting.example.com/api',
            'channel_type' => DistributionChannel::TYPE_GEOFLOW_AGENT,
            'status' => DistributionChannel::STATUS_DELETING,
        ]);

        // Reject binding a deleting channel
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($superAdmin, 'admin')
            ->post(route('admin.projects.store'), [
                'name' => 'Blocked Project',
                'channel_ids' => [$deletingChannel->id],
            ])
            ->assertSessionHasErrors('channel_ids');

        // Bind hosted site cleanly
        $this->post(route('admin.projects.store'), [
            'name' => 'Acme GEO Project',
            'client_name' => 'Acme Corp',
            'channel_ids' => [$hostedChannel->id],
        ])->assertRedirect();

        $acmeProject = Project::query()->where('name', 'Acme GEO Project')->firstOrFail();
        $this->assertSame([(int) $hostedChannel->id], $acmeProject->distributionChannelIds());
        $this->assertSame([(int) $hostedChannel->hostedSiteProfile->id], $acmeProject->hostedSiteProfileIds());

        // Reject binding the same hosted channel to a second project
        $this->post(route('admin.projects.store'), [
            'name' => 'Duplicate Claim Project',
            'channel_ids' => [$hostedChannel->id],
        ])->assertSessionHasErrors('channel_ids');

        // Channel deletion inspection includes bound project metadata
        $impact = app(DistributionChannelDeletionService::class)->inspect($hostedChannel);
        $this->assertSame((int) $acmeProject->id, (int) ($impact['bound_project']['id'] ?? 0));
        $this->assertSame('Acme GEO Project', $impact['bound_project']['name'] ?? null);

        // Deleting channel removes binding but preserves the project row
        $hostedChannel->delete();
        $this->assertDatabaseHas('projects', ['id' => $acmeProject->id]);
        $this->assertSame(0, ProjectSiteBinding::query()->where('project_id', $acmeProject->id)->count());
    }

    public function test_admin_can_assign_members_and_quick_create_client_with_strict_project_visibility(): void
    {
        $admin = $this->createAdmin('proj_ops_admin', AdminRole::Admin->value);
        $staff = $this->createAdmin('proj_staff_01', AdminRole::Staff->value, ['project_scope_mode' => 'assigned']);

        $hostedA = $this->createHostedChannel('brand-a.hosted.example.com', 'Brand A');
        $hostedB = $this->createHostedChannel('brand-b.hosted.example.com', 'Brand B');

        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($admin, 'admin')
            ->post(route('admin.projects.store'), [
                'name' => 'Project Alpha',
                'client_name' => 'Alpha Inc',
                'channel_ids' => [$hostedA->id],
                'member_ids' => [$staff->id],
            ])
            ->assertRedirect();

        $this->post(route('admin.projects.store'), [
            'name' => 'Project Beta',
            'client_name' => 'Beta Inc',
            'channel_ids' => [$hostedB->id],
        ])->assertRedirect();

        $projectAlpha = Project::query()->where('name', 'Project Alpha')->firstOrFail();
        $projectBeta = Project::query()->where('name', 'Project Beta')->firstOrFail();

        // Admin quick-creates a client inside Project Alpha
        $this->post(route('admin.projects.members.quick-client', ['project' => $projectAlpha->id]), [
            'username' => 'alpha_client',
            'display_name' => 'Alpha Client Contact',
            'email' => 'alpha@example.com',
            'password' => 'ClientPass123!',
            'confirm_password' => 'ClientPass123!',
            'can_export_leads' => '1',
        ])->assertRedirect(route('admin.projects.show', ['project' => $projectAlpha->id]));

        $client = Admin::query()->where('username', 'alpha_client')->firstOrFail();
        $this->assertSame(AdminRole::Client, $client->adminRole());
        $this->assertNull($client->shared_ai_config_owner_id);
        $this->assertTrue(ProjectMember::query()->where('project_id', $projectAlpha->id)->where('admin_id', $client->id)->exists());

        // Staff sees only Project Alpha, blocked from Project Beta and project creation
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($staff, 'admin')
            ->get(route('admin.projects.index'))
            ->assertOk()
            ->assertSee('Project Alpha')
            ->assertDontSee('Project Beta');
        $this->get(route('admin.projects.show', ['project' => $projectAlpha->id]))->assertOk();
        $this->get(route('admin.projects.show', ['project' => $projectBeta->id]))->assertForbidden();
        $this->get(route('admin.projects.create'))->assertForbidden();

        // Client sees only Project Alpha, blocked from Project Beta and management actions
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($client, 'admin')
            ->get(route('admin.projects.index'))
            ->assertOk()
            ->assertSee('Project Alpha')
            ->assertDontSee('Project Beta');
        $this->get(route('admin.projects.show', ['project' => $projectAlpha->id]))->assertOk();
        $this->get(route('admin.projects.show', ['project' => $projectBeta->id]))->assertForbidden();
        $this->get(route('admin.projects.edit', ['project' => $projectAlpha->id]))->assertForbidden();
    }

    public function test_client_login_lands_on_projects_index(): void
    {
        $client = $this->createAdmin('landing_client', AdminRole::Client->value, ['project_scope_mode' => 'assigned']);

        $this->post(route('admin.login.attempt'), [
            'username' => $client->username,
            'password' => 'secret-123',
        ])->assertRedirect(route('admin.projects.index'));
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

    private function createHostedChannel(string $hostname, string $name): DistributionChannel
    {
        $channel = DistributionChannel::query()->create([
            'name' => $name,
            'domain' => $hostname,
            'endpoint_url' => 'https://'.$hostname,
            'channel_type' => DistributionChannel::TYPE_HOSTED_SITE,
            'status' => DistributionChannel::STATUS_ACTIVE,
        ]);

        HostedSiteProfile::query()->create([
            'distribution_channel_id' => $channel->id,
            'hostname' => $hostname,
            'root_domain' => 'hosted.example.com',
            'serving_status' => HostedSiteProfile::SERVING_ONLINE,
        ]);

        return $channel->load('hostedSiteProfile');
    }
}
