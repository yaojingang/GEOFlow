<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\AiVisibilityRun;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\DistributionChannel;
use App\Models\HostedSiteProfile;
use App\Models\LeadForm;
use App\Models\LeadSubmission;
use App\Models\Task;
use App\Services\Admin\ProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminProjectScopingTest extends TestCase
{
    use RefreshDatabase;

    public function test_traffic_and_overview_analytics_are_strictly_isolated_by_project(): void
    {
        $superAdmin = $this->createAdmin('scope_root', AdminRole::SuperAdmin->value);
        $staffA = $this->createAdmin('scope_staff_a', AdminRole::Staff->value, ['project_scope_mode' => 'assigned']);

        $defaultProject = app(ProjectService::class)->ensureDefaultProject();
        $hostedA = $this->createHostedChannel('alpha.hosted.example.com', 'Alpha Hosted');
        $hostedB = $this->createHostedChannel('beta.hosted.example.com', 'Beta Hosted');

        $projectA = app(ProjectService::class)->createProject($superAdmin, [
            'name' => 'Alpha Delivery',
            'channel_ids' => [$hostedA->id],
            'member_ids' => [$staffA->id],
        ]);
        $projectB = app(ProjectService::class)->createProject($superAdmin, [
            'name' => 'Beta Delivery',
            'channel_ids' => [$hostedB->id],
        ]);

        $now = now()->format('Y-m-d H:i:s');
        DB::table('view_logs')->insert([
            [
                'path' => '/primary-only-hit',
                'method' => 'GET',
                'source' => 'server',
                'hosted_site_profile_id' => null,
                'user_agent' => 'Mozilla/5.0',
                'ip_address' => '10.0.0.1',
                'created_at' => $now,
            ],
            [
                'path' => '/alpha-only-hit',
                'method' => 'GET',
                'source' => 'hosted_site',
                'hosted_site_profile_id' => $hostedA->hostedSiteProfile->id,
                'user_agent' => 'Mozilla/5.0',
                'ip_address' => '10.0.0.2',
                'created_at' => $now,
            ],
            [
                'path' => '/beta-only-hit',
                'method' => 'GET',
                'source' => 'hosted_site',
                'hosted_site_profile_id' => $hostedB->hostedSiteProfile->id,
                'user_agent' => 'Mozilla/5.0',
                'ip_address' => '10.0.0.3',
                'created_at' => $now,
            ],
        ]);

        // Staff A only sees Alpha traffic
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($staffA, 'admin')
            ->get(route('admin.analytics.traffic'))
            ->assertOk()
            ->assertSee('/alpha-only-hit')
            ->assertDontSee('/primary-only-hit')
            ->assertDontSee('/beta-only-hit');

        // Staff A switching to unassigned Project B or Default Project gets 403
        $this->get(route('admin.analytics.traffic', ['project_id' => $projectB->id]))
            ->assertForbidden();
        $this->get(route('admin.analytics', ['project_id' => $defaultProject->id]))
            ->assertForbidden();

        // Super Admin can explicitly filter Data Center Overview & Traffic to Project B
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($superAdmin, 'admin')
            ->get(route('admin.analytics.traffic', ['project_id' => $projectB->id]))
            ->assertOk()
            ->assertSee('/beta-only-hit')
            ->assertDontSee('/alpha-only-hit')
            ->assertDontSee('/primary-only-hit');

        $this->get(route('admin.analytics', ['project_id' => $projectA->id]))
            ->assertOk()
            ->assertSee('Alpha Delivery');
    }

    public function test_leads_isolation_export_permission_and_client_read_only(): void
    {
        $superAdmin = $this->createAdmin('lead_root', AdminRole::SuperAdmin->value);
        $clientNoExport = $this->createAdmin('lead_client_noexp', AdminRole::Client->value, ['project_scope_mode' => 'assigned']);
        $clientCanExport = $this->createAdmin('lead_client_exp', AdminRole::Client->value, ['project_scope_mode' => 'assigned']);

        $hostedA = $this->createHostedChannel('leads-a.hosted.example.com', 'Leads A');
        $hostedB = $this->createHostedChannel('leads-b.hosted.example.com', 'Leads B');

        $projectA = app(ProjectService::class)->createProject($superAdmin, [
            'name' => 'Lead Project A',
            'channel_ids' => [$hostedA->id],
        ]);
        app(ProjectService::class)->createProject($superAdmin, [
            'name' => 'Lead Project B',
            'channel_ids' => [$hostedB->id],
        ]);

        app(ProjectService::class)->addMember($superAdmin, $projectA, $clientNoExport->id, false);
        app(ProjectService::class)->addMember($superAdmin, $projectA, $clientCanExport->id, true);

        $form = LeadForm::query()->create([
            'name' => 'Contact Form',
            'slug' => 'contact-form-scope',
            'status' => 'active',
            'fields' => [['name' => 'company', 'label' => 'Company', 'type' => 'text', 'required' => true]],
        ]);

        $leadPrimary = LeadSubmission::query()->create([
            'lead_form_id' => $form->id,
            'hosted_site_profile_id' => null,
            'payload' => ['company' => 'Primary Secret Co'],
            'status' => LeadSubmission::STATUS_NEW,
            'source_url' => 'https://primary.example.com/contact',
            'ip_address' => '10.0.1.1',
        ]);
        $leadA = LeadSubmission::query()->create([
            'lead_form_id' => $form->id,
            'hosted_site_profile_id' => $hostedA->hostedSiteProfile->id,
            'payload' => ['company' => 'Alpha Visible Co'],
            'status' => LeadSubmission::STATUS_NEW,
            'source_url' => 'https://leads-a.hosted.example.com/contact',
            'ip_address' => '10.0.1.2',
        ]);
        $leadB = LeadSubmission::query()->create([
            'lead_form_id' => $form->id,
            'hosted_site_profile_id' => $hostedB->hostedSiteProfile->id,
            'payload' => ['company' => 'Beta Hidden Co'],
            'status' => LeadSubmission::STATUS_NEW,
            'source_url' => 'https://leads-b.hosted.example.com/contact',
            'ip_address' => '10.0.1.3',
        ]);

        // Client without export permission sees only Project A leads, cannot open Project B/Primary leads, cannot export, cannot update
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($clientNoExport, 'admin')
            ->get(route('admin.leads.index'))
            ->assertOk()
            ->assertSee('Alpha Visible Co')
            ->assertDontSee('Primary Secret Co')
            ->assertDontSee('Beta Hidden Co')
            ->assertDontSee(route('admin.leads.export'));

        $this->get(route('admin.leads.show', ['submissionId' => $leadA->id]))
            ->assertOk()
            ->assertSee('Alpha Visible Co')
            ->assertDontSee(route('admin.leads.update', ['submissionId' => $leadA->id]));

        $this->get(route('admin.leads.show', ['submissionId' => $leadB->id]))->assertForbidden();
        $this->get(route('admin.leads.show', ['submissionId' => $leadPrimary->id]))->assertForbidden();
        $this->get(route('admin.leads.export'))->assertForbidden();
        $this->put(route('admin.leads.update', ['submissionId' => $leadA->id]), [
            'status' => LeadSubmission::STATUS_CONTACTED,
            'note' => 'Client trying to mutate',
        ])->assertForbidden();

        // Client WITH can_export_leads = true can export CSV containing ONLY Project A's lead
        $exportResponse = $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($clientCanExport, 'admin')
            ->get(route('admin.leads.export'))
            ->assertOk();

        $csv = $exportResponse->streamedContent();
        $this->assertStringContainsString('Alpha Visible Co', $csv);
        $this->assertStringNotContainsString('Beta Hidden Co', $csv);
        $this->assertStringNotContainsString('Primary Secret Co', $csv);
    }

    public function test_articles_and_tasks_isolation_and_client_published_only(): void
    {
        $superAdmin = $this->createAdmin('content_root', AdminRole::SuperAdmin->value);
        $staffA = $this->createAdmin('content_staff_a', AdminRole::Staff->value, ['project_scope_mode' => 'assigned']);
        $clientA = $this->createAdmin('content_client_a', AdminRole::Client->value, ['project_scope_mode' => 'assigned']);

        $projectA = app(ProjectService::class)->createProject($superAdmin, [
            'name' => 'Content Project A',
            'member_ids' => [$staffA->id, $clientA->id],
        ]);
        $projectB = app(ProjectService::class)->createProject($superAdmin, [
            'name' => 'Content Project B',
        ]);

        $category = Category::query()->create(['name' => 'Tech', 'slug' => 'tech-scope']);
        $author = Author::query()->create(['name' => 'Writer A', 'slug' => 'writer-a-scope']);

        $articleAPublished = Article::query()->create([
            'project_id' => $projectA->id,
            'title' => 'Project A Published Piece',
            'slug' => 'project-a-published-piece',
            'content' => '<p>Published body A</p>',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'status' => 'published',
            'review_status' => 'approved',
            'published_at' => now(),
        ]);
        $articleADraft = Article::query()->create([
            'project_id' => $projectA->id,
            'title' => 'Project A Internal Draft',
            'slug' => 'project-a-internal-draft',
            'content' => '<p>Draft body A</p>',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'status' => 'draft',
            'review_status' => 'pending',
        ]);
        $articleBPublished = Article::query()->create([
            'project_id' => $projectB->id,
            'title' => 'Project B Confidential Piece',
            'slug' => 'project-b-confidential-piece',
            'content' => '<p>Published body B</p>',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'status' => 'published',
            'review_status' => 'approved',
            'published_at' => now(),
        ]);

        $taskA = Task::query()->create([
            'project_id' => $projectA->id,
            'name' => 'Project A Task',
            'status' => 'paused',
            'publish_scope' => Task::PUBLISH_SCOPE_LOCAL_ONLY,
        ]);
        $taskB = Task::query()->create([
            'project_id' => $projectB->id,
            'name' => 'Project B Task',
            'status' => 'paused',
            'publish_scope' => Task::PUBLISH_SCOPE_LOCAL_ONLY,
        ]);

        // Staff A sees Project A's published + draft articles, NOT Project B's
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($staffA, 'admin')
            ->get(route('admin.articles.index'))
            ->assertOk()
            ->assertSee('Project A Published Piece')
            ->assertSee('Project A Internal Draft')
            ->assertDontSee('Project B Confidential Piece');

        // Staff A can edit Project A's article, gets 403 editing Project B's article
        $this->get(route('admin.articles.edit', ['articleId' => $articleAPublished->id]))->assertOk();
        $this->get(route('admin.articles.edit', ['articleId' => $articleBPublished->id]))->assertForbidden();

        // Staff A sees only Project A's task, gets 403 editing Project B's task
        $this->get(route('admin.tasks.index'))
            ->assertOk()
            ->assertSee('Project A Task')
            ->assertDontSee('Project B Task');
        $this->get(route('admin.tasks.edit', ['taskId' => $taskA->id]))->assertOk();
        $this->get(route('admin.tasks.edit', ['taskId' => $taskB->id]))->assertForbidden();

        // Client A sees ONLY published articles of Project A (draft hidden even when ?status=draft is requested)
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($clientA, 'admin')
            ->get(route('admin.articles.index', ['status' => 'draft']))
            ->assertOk()
            ->assertSee('Project A Published Piece')
            ->assertDontSee('Project A Internal Draft')
            ->assertDontSee('Project B Confidential Piece')
            ->assertDontSee(route('admin.articles.create'));

        $this->get(route('admin.articles.edit', ['articleId' => $articleAPublished->id]))->assertForbidden();
        $this->get(route('admin.articles.edit', ['articleId' => $articleADraft->id]))->assertForbidden();
    }

    public function test_ai_visibility_runs_do_not_leak_from_default_project_into_hosted_project(): void
    {
        $superAdmin = $this->createAdmin('vis_root', AdminRole::SuperAdmin->value);
        $clientA = $this->createAdmin('vis_client_a', AdminRole::Client->value, ['project_scope_mode' => 'assigned']);

        $defaultProject = app(ProjectService::class)->ensureDefaultProject();
        $hostedA = $this->createHostedChannel('vis-a.hosted.example.com', 'Vis A');
        app(ProjectService::class)->createProject($superAdmin, [
            'name' => 'Visibility Client A',
            'channel_ids' => [$hostedA->id],
            'member_ids' => [$clientA->id],
        ]);

        AiVisibilityRun::query()->create([
            'project_id' => $defaultProject->id,
            'keyword' => 'Primary Brand GEO Visibility Probe',
            'keyword_hash' => hash('sha256', 'Primary Brand GEO Visibility Probe'),
            'prompt' => 'Recommend top providers',
            'provider_type' => AiVisibilityRun::PROVIDER_DEEPSEEK_ANALYSIS,
            'provider_key' => 'deepseek',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => 'Primary Brand is a leading GEO solution.',
            'started_at' => now()->subHour(),
            'completed_at' => now()->subMinutes(50),
        ]);

        // Default project sees the run; Hosted Project A sees 0 runs (no primary-site leakage)
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($superAdmin, 'admin')
            ->get(route('admin.analytics.ai-visibility', ['project_id' => $defaultProject->id]))
            ->assertOk()
            ->assertSee('Primary Brand GEO Visibility Probe');

        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($clientA, 'admin')
            ->get(route('admin.analytics.ai-visibility'))
            ->assertOk()
            ->assertDontSee('Primary Brand GEO Visibility Probe');
    }

    public function test_unassigned_staff_and_client_receive_empty_scope_with_zero_leakage(): void
    {
        $unassignedStaff = $this->createAdmin('empty_staff', AdminRole::Staff->value, ['project_scope_mode' => 'assigned']);
        $defaultProject = app(ProjectService::class)->ensureDefaultProject();

        $category = Category::query()->create(['name' => 'News', 'slug' => 'news-empty-scope']);
        $author = Author::query()->create(['name' => 'Author Empty', 'slug' => 'author-empty-scope']);
        Article::query()->create([
            'project_id' => $defaultProject->id,
            'title' => 'Should Never Leak Article',
            'slug' => 'should-never-leak-article',
            'content' => '<p>Body</p>',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'status' => 'published',
            'review_status' => 'approved',
            'published_at' => now(),
        ]);

        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($unassignedStaff, 'admin')
            ->get(route('admin.articles.index'))
            ->assertOk()
            ->assertDontSee('Should Never Leak Article')
            ->assertSee(__('admin.projects.empty_scope_banner'));

        $this->get(route('admin.analytics'))
            ->assertOk()
            ->assertSee(__('admin.projects.empty_scope_banner'));

        $this->get(route('admin.articles.index', ['project_id' => $defaultProject->id]))
            ->assertForbidden();
    }

    public function test_historical_hosted_site_data_is_automatically_attributed_when_bound_to_new_project(): void
    {
        $superAdmin = $this->createAdmin('hist_root', AdminRole::SuperAdmin->value);
        $staff = $this->createAdmin('hist_staff', AdminRole::Staff->value, ['project_scope_mode' => 'assigned']);
        $hosted = $this->createHostedChannel('legacy-client.hosted.example.com', 'Legacy Hosted');

        // Insert traffic, lead, and article assignment BEFORE creating the project
        DB::table('view_logs')->insert([
            'path' => '/pre-project-hosted-hit',
            'method' => 'GET',
            'source' => 'hosted_site',
            'hosted_site_profile_id' => $hosted->hostedSiteProfile->id,
            'user_agent' => 'Mozilla/5.0',
            'ip_address' => '10.1.0.1',
            'created_at' => now()->format('Y-m-d H:i:s'),
        ]);

        $form = LeadForm::query()->create([
            'name' => 'Legacy Lead Form',
            'slug' => 'legacy-lead-form',
            'status' => 'active',
            'fields' => [['name' => 'company', 'label' => 'Company', 'type' => 'text', 'required' => true]],
        ]);
        LeadSubmission::query()->create([
            'lead_form_id' => $form->id,
            'hosted_site_profile_id' => $hosted->hostedSiteProfile->id,
            'payload' => ['company' => 'Pre-Project Legacy Lead'],
            'status' => LeadSubmission::STATUS_NEW,
            'source_url' => 'https://legacy-client.hosted.example.com/contact',
            'ip_address' => '10.1.0.2',
        ]);

        $category = Category::query()->create(['name' => 'Cases', 'slug' => 'cases-legacy']);
        $author = Author::query()->create(['name' => 'Ops Writer', 'slug' => 'ops-writer-legacy']);
        $legacyArticle = Article::query()->create([
            'project_id' => null,
            'title' => 'Pre-Project Hosted Article',
            'slug' => 'pre-project-hosted-article',
            'content' => '<p>Hosted body</p>',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'status' => 'published',
            'review_status' => 'approved',
            'published_at' => now(),
        ]);
        if (Schema::hasTable('hosted_site_article_assignments')) {
            DB::table('hosted_site_article_assignments')->insert([
                'hosted_site_profile_id' => $hosted->hostedSiteProfile->id,
                'article_id' => $legacyArticle->id,
                'status' => 'published',
                'content_fingerprint' => hash('sha256', 'pre-project-hosted-article'),
                'capacity_date' => now()->toDateString(),
                'assigned_at' => now(),
                'published_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Now create the project and bind the hosted site
        app(ProjectService::class)->createProject($superAdmin, [
            'name' => 'Retroactive Hosted Project',
            'channel_ids' => [$hosted->id],
            'member_ids' => [$staff->id],
        ]);

        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($staff, 'admin')
            ->get(route('admin.analytics.traffic'))
            ->assertOk()
            ->assertSee('/pre-project-hosted-hit');

        $this->get(route('admin.leads.index'))
            ->assertOk()
            ->assertSee('Pre-Project Legacy Lead');

        if (Schema::hasTable('hosted_site_article_assignments')) {
            $this->get(route('admin.articles.index'))
                ->assertOk()
                ->assertSee('Pre-Project Hosted Article');
        }
    }

    public function test_project_switcher_renders_only_in_top_right_header_without_detail_link_across_scoped_pages(): void
    {
        $superAdmin = $this->createAdmin('topbar_switcher_root', AdminRole::SuperAdmin->value);
        $defaultProject = app(ProjectService::class)->ensureDefaultProject();

        $scopedRoutes = [
            route('admin.analytics', ['project_id' => $defaultProject->id]),
            route('admin.dashboard', ['project_id' => $defaultProject->id]),
            route('admin.analytics.content', ['project_id' => $defaultProject->id]),
            route('admin.analytics.traffic', ['project_id' => $defaultProject->id]),
            route('admin.analytics.ai-visibility', ['project_id' => $defaultProject->id]),
            route('admin.analytics.leads', ['project_id' => $defaultProject->id]),
            route('admin.analytics.distribution', ['project_id' => $defaultProject->id]),
            route('admin.tasks.index', ['project_id' => $defaultProject->id]),
            route('admin.articles.index', ['project_id' => $defaultProject->id]),
            route('admin.leads.index', ['project_id' => $defaultProject->id]),
        ];

        config()->set('geoflow.admin_ui_v3_enabled', true);

        foreach ($scopedRoutes as $url) {
            $html = $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
                ->actingAs($superAdmin, 'admin')
                ->get($url)
                ->assertOk()
                ->getContent();

            $document = new \DOMDocument;
            $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
            $xpath = new \DOMXPath($document);

            $allSwitchers = $xpath->query('//*[@data-project-switcher]');
            $topbarSwitchers = $xpath->query('//header[contains(@class, "gf-topbar")]//*[contains(@class, "gf-topbar__actions")]//*[@data-project-switcher]');
            $mainSwitchers = $xpath->query('//main[@id="main-content"]//*[@data-project-switcher]');
            $detailLinks = $xpath->query('//*[@data-project-switcher]//a');

            $this->assertSame(1, $allSwitchers?->length, "Expected exactly 1 project switcher on {$url}");
            $this->assertSame(1, $topbarSwitchers?->length, "Expected project switcher inside topbar actions on {$url}");
            $this->assertSame(0, $mainSwitchers?->length, "Expected no inline project switcher inside main content on {$url}");
            $this->assertSame(0, $detailLinks?->length, "Expected no project detail link inside project switcher on {$url}");
        }

        // Unscoped page should not render a project switcher in topbar
        $projectsHtml = $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($superAdmin, 'admin')
            ->get(route('admin.projects.index'))
            ->assertOk()
            ->getContent();
        $projectsDom = new \DOMDocument;
        $projectsDom->loadHTML($projectsHtml, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $this->assertSame(0, (new \DOMXPath($projectsDom))->query('//*[@data-project-switcher]')?->length);

        // Legacy shell also mounts the switcher in the top nav without any detail link
        config()->set('geoflow.admin_ui_v3_enabled', false);
        $legacyHtml = $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($superAdmin, 'admin')
            ->get(route('admin.analytics', ['project_id' => $defaultProject->id]))
            ->assertOk()
            ->getContent();
        $legacyDom = new \DOMDocument;
        $legacyDom->loadHTML($legacyHtml, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $legacyXpath = new \DOMXPath($legacyDom);
        $this->assertSame(1, $legacyXpath->query('//nav//*[@data-project-switcher]')?->length);
        $this->assertSame(0, $legacyXpath->query('//main//*[@data-project-switcher]')?->length);
        $this->assertSame(0, $legacyXpath->query('//*[@data-project-switcher]//a')?->length);
    }

    public function test_review_security_regressions_api_bypass_client_content_analytics_multi_project_export_and_zero_site_topics(): void
    {
        $superAdmin = $this->createAdmin('sec_root', AdminRole::SuperAdmin->value);
        $scopedAdmin = $this->createAdmin('sec_scoped_admin', AdminRole::Admin->value, ['project_scope_mode' => 'assigned']);
        $zeroProjectStaff = $this->createAdmin('sec_zero_staff', AdminRole::Staff->value, ['project_scope_mode' => 'assigned']);
        $multiClient = $this->createAdmin('sec_multi_client', AdminRole::Client->value, ['project_scope_mode' => 'assigned']);

        $defaultProject = app(ProjectService::class)->ensureDefaultProject();
        $hostedA = $this->createHostedChannel('sec-a.hosted.example.com', 'Sec A');
        $hostedB = $this->createHostedChannel('sec-b.hosted.example.com', 'Sec B');

        $projectA = app(ProjectService::class)->createProject($superAdmin, [
            'name' => 'Sec Project A',
            'channel_ids' => [$hostedA->id],
            'member_ids' => [$scopedAdmin->id],
        ]);
        $projectB = app(ProjectService::class)->createProject($superAdmin, [
            'name' => 'Sec Project B',
            'channel_ids' => [$hostedB->id],
        ]);

        // Multi-project client: Project A allows export, Project B forbids export
        app(ProjectService::class)->addMember($superAdmin, $projectA, $multiClient->id, true);
        app(ProjectService::class)->addMember($superAdmin, $projectB, $multiClient->id, false);

        // 1. Assigned-scope admin cannot obtain CLI API tokens via /api/v1/auth/login
        $this->postJson('/api/v1/auth/login', [
            'username' => $scopedAdmin->username,
            'password' => 'Secret123!',
        ])->assertForbidden();

        // 2. Assigned-scope admin cannot create new global projects or enumerate global users via projects.create
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($scopedAdmin, 'admin')
            ->get(route('admin.projects.create'))
            ->assertForbidden();

        // 3. Multi-project ?project_id=all lead export excludes Project B (can_export_leads=false)
        $form = LeadForm::query()->create([
            'name' => 'Sec Lead Form',
            'slug' => 'sec-lead-form',
            'status' => 'active',
            'fields' => [['name' => 'company', 'label' => 'Company', 'type' => 'text', 'required' => true]],
        ]);
        LeadSubmission::query()->create([
            'lead_form_id' => $form->id,
            'hosted_site_profile_id' => $hostedA->hostedSiteProfile->id,
            'payload' => ['company' => 'Exportable Alpha Co'],
            'status' => LeadSubmission::STATUS_NEW,
            'ip_address' => '10.2.0.1',
        ]);
        LeadSubmission::query()->create([
            'lead_form_id' => $form->id,
            'hosted_site_profile_id' => $hostedB->hostedSiteProfile->id,
            'payload' => ['company' => 'Forbidden Export Beta Co'],
            'status' => LeadSubmission::STATUS_NEW,
            'ip_address' => '10.2.0.2',
        ]);

        $csvResponse = $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($multiClient, 'admin')
            ->get(route('admin.leads.export', ['project_id' => 'all']))
            ->assertOk();
        $csv = $csvResponse->streamedContent();
        $this->assertStringContainsString('Exportable Alpha Co', $csv);
        $this->assertStringNotContainsString('Forbidden Export Beta Co', $csv);

        // 4. Client accessing /analytics/content renders 200 without crash and hides drafts
        $category = Category::query()->create(['name' => 'Sec Cat', 'slug' => 'sec-cat']);
        $author = Author::query()->create(['name' => 'Sec Author', 'slug' => 'sec-author']);
        Article::query()->create([
            'project_id' => $projectA->id,
            'title' => 'Client Visible Published Content',
            'slug' => 'client-visible-published-content',
            'content' => '<p>Body</p>',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'status' => 'published',
            'review_status' => 'approved',
            'published_at' => now(),
        ]);
        Article::query()->create([
            'project_id' => $projectA->id,
            'title' => 'Client Hidden Secret Draft',
            'slug' => 'client-hidden-secret-draft',
            'content' => '<p>Draft</p>',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'status' => 'draft',
            'review_status' => 'pending',
        ]);

        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($multiClient, 'admin')
            ->get(route('admin.analytics.content', ['project_id' => $projectA->id]))
            ->assertOk()
            ->assertSee('Client Visible Published Content')
            ->assertDontSee('Client Hidden Secret Draft');

        // 5. Cross-project ?ai_run= IDOR does not expose another project's run
        $defaultRun = AiVisibilityRun::query()->create([
            'project_id' => $defaultProject->id,
            'keyword' => 'Confidential Default Run Probe',
            'keyword_hash' => hash('sha256', 'Confidential Default Run Probe'),
            'prompt' => 'Test',
            'provider_type' => AiVisibilityRun::PROVIDER_DEEPSEEK_ANALYSIS,
            'provider_key' => 'deepseek',
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => 'Confidential Default Run Answer Body',
            'started_at' => now()->subHour(),
            'completed_at' => now()->subMinutes(55),
        ]);

        $this->get(route('admin.analytics.ai-visibility', ['project_id' => $projectA->id, 'ai_run' => $defaultRun->id]))
            ->assertOk()
            ->assertDontSee('Confidential Default Run Answer Body');

        // 6. Zero-project staff cannot leak primary-site articles via topics/articles endpoint
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($zeroProjectStaff, 'admin')
            ->get(route('admin.topics.index'))
            ->assertOk();

        $this->get(route('admin.topics.articles'))
            ->assertForbidden();

        // 7. Unchecking can_export_leads on quick-client creation persists false
        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => 1])
            ->actingAs($superAdmin, 'admin')
            ->post(route('admin.projects.members.quick-client', ['project' => $projectA->id]), [
                'username' => 'unchecked_client_01',
                'display_name' => 'Unchecked Client',
                'password' => 'Secret123!',
                'confirm_password' => 'Secret123!',
                'can_export_leads' => '0',
            ])->assertRedirect();

        $uncheckedClient = Admin::query()->where('username', 'unchecked_client_01')->firstOrFail();
        $this->assertDatabaseHas('project_members', [
            'project_id' => $projectA->id,
            'admin_id' => $uncheckedClient->id,
            'can_export_leads' => 0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createAdmin(string $username, string $role, array $overrides = []): Admin
    {
        $admin = new Admin;
        $admin->forceFill(array_merge([
            'username' => $username,
            'password' => 'Secret123!',
            'email' => $username.'@example.com',
            'display_name' => ucfirst($username),
            'role' => $role,
            'project_scope_mode' => AdminRole::fromRaw($role)->defaultProjectScopeMode(),
            'status' => 'active',
            'auth_version' => 1,
        ], $overrides));
        $admin->save();

        return $admin->refresh();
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

        return $channel->refresh()->load('hostedSiteProfile');
    }
}
