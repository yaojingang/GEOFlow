<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AiModel;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\Task;
use App\Support\GeoFlow\ApiKeyCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiAgentPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('geoflow.admin_ui_v3_enabled', true);
    }

    public function test_super_admin_sees_all_agents_and_context_options(): void
    {
        $admin = $this->createAdmin('super_admin', 'agent_page_super');
        $model = $this->createModel($admin);
        $knowledgeBase = $this->createKnowledgeBase();
        $article = $this->createArticle();
        $task = Task::query()->create(['name' => '页面诊断任务', 'status' => 'active']);

        $response = $this->actingAs($admin, 'admin')->get(route('admin.ai-agents'));

        $response->assertOk()
            ->assertSee('data-ai-agents', false)
            ->assertSee('data-ai-agent-model', false)
            ->assertSee('data-ai-agents-labels', false)
            ->assertSee('data-agent-key="content-planner"', false)
            ->assertSee('data-agent-key="fact-checker"', false)
            ->assertSee('data-agent-key="knowledge-qa"', false)
            ->assertSee('data-agent-key="distribution-advisor"', false)
            ->assertSee('data-agent-key="analytics-insight"', false)
            ->assertSee('data-agent-key="task-triage"', false)
            ->assertSee(route('admin.ai-agents.run', ['agent' => 'content-planner']), false)
            ->assertSee(__('ai-agents.agents.content-planner.name'))
            ->assertSee(__('ai-agents.agents.distribution-advisor.name'))
            ->assertSee($knowledgeBase->name)
            ->assertSee($article->title)
            ->assertSee($task->name)
            ->assertSee($model->name)
            ->assertSee('value="'.$model->id.'"', false);

        $document = new \DOMDocument;
        @$document->loadHTML((string) $response->getContent());
        $xpath = new \DOMXPath($document);

        $this->assertSame(1, $xpath->query('//main[@id="main-content"]//h1')?->length);
        $topbarIdentity = $xpath->query('//*[@data-gf-topbar-identity]');
        $this->assertSame(1, $topbarIdentity?->length);
        $this->assertSame(
            'bot',
            $topbarIdentity?->item(0)?->attributes?->getNamedItem('data-page-icon')?->nodeValue,
        );
        $pageHeading = $xpath->query('//main[@id="main-content"]//*[@data-gf-page-heading]')?->item(0);
        $this->assertSame(
            'content',
            $pageHeading?->attributes?->getNamedItem('data-gf-page-heading')?->nodeValue,
        );
    }

    public function test_regular_admin_does_not_see_the_distribution_advisor(): void
    {
        $admin = $this->createAdmin('admin', 'agent_page_regular');
        $this->createModel($admin);

        $response = $this->actingAs($admin, 'admin')->get(route('admin.ai-agents'));

        $response->assertOk()
            ->assertSee('data-agent-key="content-planner"', false)
            ->assertSee('data-agent-key="knowledge-qa"', false)
            ->assertSee('data-agent-key="task-triage"', false)
            ->assertDontSee('data-agent-key="distribution-advisor"', false)
            ->assertDontSee(route('admin.ai-agents.run', ['agent' => 'distribution-advisor']), false);
    }

    public function test_page_without_models_renders_a_setup_hint(): void
    {
        $admin = $this->createAdmin('admin', 'agent_page_no_models');

        $response = $this->actingAs($admin, 'admin')->get(route('admin.ai-agents'));

        $response->assertOk()
            ->assertSee(__('ai-agents.page.no_models'))
            ->assertSee(route('admin.ai-models.index'), false)
            ->assertSee('data-agent-key="content-planner"', false);
    }

    public function test_guests_are_redirected_to_the_admin_login(): void
    {
        $this->get(route('admin.ai-agents'))->assertRedirect(route('admin.login'));
    }

    public function test_staff_and_client_roles_cannot_access_the_ai_agents_page(): void
    {
        foreach (['staff', 'client'] as $role) {
            $admin = $this->createAdmin($role, 'agent_page_'.$role);

            $this->actingAs($admin, 'admin')
                ->get(route('admin.ai-agents'))
                ->assertForbidden();
        }
    }

    public function test_assigned_scope_admin_does_not_see_articles_or_tasks_outside_their_projects(): void
    {
        $admin = $this->createAdmin('admin', 'agent_page_assigned');
        $admin->forceFill(['project_scope_mode' => 'assigned'])->save();
        $this->createModel($admin);
        $article = $this->createArticle();
        $task = Task::query()->create(['name' => '范围外诊断任务', 'status' => 'active']);

        $response = $this->actingAs($admin, 'admin')->get(route('admin.ai-agents'));

        $response->assertOk()
            ->assertSee('data-agent-key="content-planner"', false)
            ->assertDontSee($article->title)
            ->assertDontSee($task->name);
    }

    private function createAdmin(string $role, string $username): Admin
    {
        return Admin::query()->create([
            'username' => $username,
            'password' => 'secret-123',
            'email' => $username.'@example.com',
            'display_name' => 'AI Agent Admin',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function createModel(Admin $owner): AiModel
    {
        $model = AiModel::query()->create([
            'name' => '智能体测试模型',
            'version' => 'test',
            'api_key' => app(ApiKeyCrypto::class)->encrypt('test-api-key'),
            'model_id' => 'test-chat-model',
            'model_type' => 'chat',
            'api_url' => 'https://ai.test',
            'failover_priority' => 100,
            'daily_limit' => 0,
            'used_today' => 0,
            'total_used' => 0,
            'status' => 'active',
        ]);
        $model->forceFill([
            'owner_admin_id' => $owner->id,
            'access_scope' => AiModel::ACCESS_SCOPE_USER_CONTENT,
        ])->save();

        return $model;
    }

    private function createKnowledgeBase(): KnowledgeBase
    {
        $knowledgeBase = KnowledgeBase::query()->create([
            'name' => '智能体页面知识库',
            'content' => 'GEOFlow 知识库提供经过审核的产品资料。',
            'usage_count' => 0,
            'risk_level' => 'low',
            'review_status' => 'reviewed',
        ]);
        KnowledgeChunk::query()->create([
            'knowledge_base_id' => $knowledgeBase->id,
            'chunk_index' => 0,
            'content' => 'GEOFlow 知识库提供经过审核的产品资料。',
            'chunk_title' => '产品资料',
        ]);

        return $knowledgeBase;
    }

    private function createArticle(): Article
    {
        $category = Category::query()->create([
            'name' => '智能体页面分类',
            'slug' => 'ai-agent-page-category',
        ]);
        $author = Author::query()->create(['name' => '智能体页面作者']);

        return Article::query()->create([
            'title' => '智能体页面文章',
            'slug' => 'ai-agent-page-article',
            'content' => '这是一篇用于智能体页面测试的文章。',
            'category_id' => $category->id,
            'author_id' => $author->id,
            'status' => 'draft',
            'review_status' => 'pending',
        ]);
    }
}
