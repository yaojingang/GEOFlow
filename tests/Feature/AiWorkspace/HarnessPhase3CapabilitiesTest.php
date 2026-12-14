<?php

namespace Tests\Feature\AiWorkspace;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\AiConversation;
use App\Models\LeadForm;
use App\Models\LeadSubmission;
use App\Services\AiWorkspace\Harness\AiButlerAttachmentService;
use App\Services\AiWorkspace\Harness\HarnessRequestSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class HarnessPhase3CapabilitiesTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'phase3-shared-secret-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config()->set('ai-workspace.harness.shared_secret', $this->secret);
    }

    public function test_distribution_and_subsite_super_admin_boundaries(): void
    {
        $superAdmin = $this->createAdmin('p3_super', AdminRole::SuperAdmin);
        $normalAdmin = $this->createAdmin('p3_admin', AdminRole::Admin);

        // Distribution: super_admin allowed, admin forbidden
        $this->invokeTool($superAdmin, 'geoflow_distribution', 'list_channels')->assertOk()->assertJsonPath('ok', true);
        $this->invokeTool($superAdmin, 'geoflow_distribution', 'list_distributions')->assertOk()->assertJsonPath('ok', true);
        $this->invokeTool($normalAdmin, 'geoflow_distribution', 'list_channels')->assertStatus(403);

        // Regions: both allowed; subsites: super_admin only
        $this->invokeTool($normalAdmin, 'geoflow_subsites_hosted', 'list_regions')->assertOk();
        $this->invokeTool($normalAdmin, 'geoflow_subsites_hosted', 'list_subsites')->assertStatus(403);
        $this->invokeTool($superAdmin, 'geoflow_subsites_hosted', 'list_subsites')->assertOk();

        // Hosted sites gated by feature flag
        config()->set('geoflow.hosted_sites.enabled', false);
        $this->invokeTool($superAdmin, 'geoflow_subsites_hosted', 'list_hosted_sites')->assertStatus(403);
        config()->set('geoflow.hosted_sites.enabled', true);
        $this->invokeTool($superAdmin, 'geoflow_subsites_hosted', 'list_hosted_sites')->assertOk();
    }

    public function test_link_pool_allows_super_admin_and_site_settings_blocks_protected_keys(): void
    {
        $superAdmin = $this->createAdmin('p3_lp_super', AdminRole::SuperAdmin);

        // Super admin can read link_pool via allows('link_pool.view')
        $this->invokeTool($superAdmin, 'geoflow_link_pool', 'overview')->assertOk()->assertJsonPath('ok', true);
        $this->invokeTool($superAdmin, 'geoflow_link_pool', 'list_targets')->assertOk()->assertJsonPath('ok', true);
        $this->invokeTool($superAdmin, 'geoflow_subsite_contents', 'list_articles')->assertOk();
        $this->invokeTool($superAdmin, 'geoflow_manual_pub', 'list')->assertOk();

        // Site settings allows basic keys and rejects admin_base_path (reserved for T3)
        $this->invokeTool($superAdmin, 'geoflow_site_themes', 'update_basic_settings', [
            'settings' => ['site_name' => 'GEOFlow Demo'],
        ])->assertOk()->assertJsonPath('data.updated.site_name', 'GEOFlow Demo');

        $this->invokeTool($superAdmin, 'geoflow_site_themes', 'update_basic_settings', [
            'settings' => ['admin_base_path' => '/evil'],
        ])->assertStatus(422);
    }

    public function test_leads_masks_pii_by_default_and_exports_relative_csv_download_card(): void
    {
        $superAdmin = $this->createAdmin('p3_lead_super', AdminRole::SuperAdmin);
        $conversation = AiConversation::query()->create([
            'id' => '01950000-0000-7000-8000-000000000030',
            'participant_type' => Admin::class,
            'participant_id' => $superAdmin->getKey(),
            'title' => '线索分析',
        ]);

        $form = LeadForm::query()->create([
            'name' => '官网咨询',
            'slug' => 'contact',
            'status' => 'active',
            'fields' => [],
        ]);
        LeadSubmission::query()->create([
            'lead_form_id' => $form->id,
            'status' => 'new',
            'payload' => ['name' => '张三', 'phone' => '13812345678', 'email' => 'zhangsan@example.com'],
            'source_url' => 'https://example.com/contact',
            'note' => '=CMD|\' /C calc\'!A0',
        ]);

        // Default list masks phone & email
        $list = $this->invokeTool($superAdmin, 'geoflow_leads', 'list_leads');
        $list->assertOk()
            ->assertJsonPath('data.masked', true)
            ->assertJsonPath('data.items.0.payload.phone', '138****5678')
            ->assertJsonPath('data.items.0.payload.email', 'zh***@example.com');

        // Export CSV produces a relative download_url card
        $export = $this->invokeTool($superAdmin, 'geoflow_leads', 'export_leads_csv', [], $conversation->id);
        $export->assertOk()
            ->assertJsonPath('data.row_count', 1);
        $downloadUrl = (string) $export->json('data.download_card.download_url');
        $this->assertStringStartsWith('/', $downloadUrl);
        $this->assertStringContainsString('/ai-workspace/attachments/', $downloadUrl);

        // Verify CSV formula injection is neutralized with leading apostrophe
        $attachmentId = (string) $export->json('data.download_card.attachment_id');
        $csvBody = app(AiButlerAttachmentService::class)->readTextContent($superAdmin, $attachmentId);
        $this->assertStringContainsString("'=CMD|", $csvBody);
    }

    /** @param array<string, mixed> $arguments */
    private function invokeTool(
        Admin $admin,
        string $tool,
        string $action,
        array $arguments = [],
        ?string $conversationId = null,
    ): TestResponse {
        $signer = app(HarnessRequestSigner::class);
        $body = json_encode([
            'actor' => [
                'admin_id' => (int) $admin->getKey(),
                'auth_version' => (int) $admin->auth_version,
            ],
            'conversation_id' => $conversationId,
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
