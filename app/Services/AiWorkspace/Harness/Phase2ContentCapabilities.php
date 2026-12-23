<?php

namespace App\Services\AiWorkspace\Harness;

use App\Data\Admin\ProjectScope;
use App\Models\Admin;
use App\Models\Article;
use App\Models\ArticleAiOptimizationRun;
use App\Models\KnowledgeBase;
use App\Models\Project;
use App\Models\Task;
use App\Models\TitleLibrary;
use App\Models\Topic;
use App\Services\Admin\AdminAuthorizationService;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\Admin\ProjectService;
use App\Services\GeoFlow\ArticleAiOptimizationCoordinator;
use App\Services\GeoFlow\ArticleAiQualityReleaseLedger;
use App\Services\GeoFlow\ArticleGeoFlowService;
use App\Services\GeoFlow\KnowledgeChunkSyncCoordinator;
use App\Services\GeoFlow\MaterialLibraryService;
use App\Services\GeoFlow\TaskLifecycleService;
use App\Services\GeoFlow\TitleGenerationCoordinator;
use App\Services\Topics\TopicService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use ZipArchive;

/**
 * Phase 2 核心内容生产全链路能力处理器：
 * 覆盖 geoflow_projects / geoflow_tasks / geoflow_articles / geoflow_article_quality /
 * geoflow_topics / geoflow_materials / geoflow_knowledge。
 */
final readonly class Phase2ContentCapabilities
{
    public function __construct(
        private AdminAuthorizationService $authorization,
        private ProjectContextResolver $projectContext,
        private ProjectScopedQueryService $scopedQuery,
        private ProjectService $projects,
        private TaskLifecycleService $tasks,
        private ArticleGeoFlowService $articles,
        private ArticleAiOptimizationCoordinator $articleOptimizer,
        private TopicService $topics,
        private MaterialLibraryService $materials,
        private TitleGenerationCoordinator $titleGenerator,
        private KnowledgeChunkSyncCoordinator $knowledgeSync,
        private AiButlerAttachmentService $attachments,
    ) {}

    public function supports(string $tool): bool
    {
        return in_array($tool, [
            'geoflow_projects',
            'geoflow_tasks',
            'geoflow_articles',
            'geoflow_article_quality',
            'geoflow_topics',
            'geoflow_materials',
            'geoflow_knowledge',
        ], true);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function invoke(
        Admin $admin,
        ProjectScope $projectScope,
        string $tool,
        string $action,
        array $arguments = [],
        ?string $conversationId = null,
    ): array {
        return match ($tool) {
            'geoflow_projects' => $this->handleProjects($admin, $projectScope, $action, $arguments),
            'geoflow_tasks' => $this->handleTasks($admin, $projectScope, $action, $arguments),
            'geoflow_articles' => $this->handleArticles($admin, $projectScope, $action, $arguments, $conversationId),
            'geoflow_article_quality' => $this->handleArticleQuality($admin, $projectScope, $action, $arguments),
            'geoflow_topics' => $this->handleTopics($admin, $projectScope, $action, $arguments),
            'geoflow_materials' => $this->handleMaterials($admin, $action, $arguments),
            'geoflow_knowledge' => $this->handleKnowledge($admin, $action, $arguments, $conversationId),
            default => throw new InvalidArgumentException("Unsupported Phase 2 tool: {$tool}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleProjects(Admin $admin, ProjectScope $projectScope, string $action, array $arguments): array
    {
        return match ($action) {
            'list' => $this->projectsList($admin, $projectScope),
            'detail' => $this->projectDetail($admin, (int) ($arguments['project_id'] ?? 0)),
            'create' => $this->projectCreate($admin, $arguments),
            'update' => $this->projectUpdate($admin, $arguments),
            'toggle_status' => $this->projectToggleStatus($admin, $arguments),
            default => throw new InvalidArgumentException("Unsupported geoflow_projects action: {$action}"),
        };
    }

    /** @return array<string, mixed> */
    private function projectsList(Admin $admin, ProjectScope $projectScope): array
    {
        $this->requirePermission($admin, 'projects.view');
        $query = Project::query()->select(['id', 'name', 'slug', 'status', 'is_default', 'created_at']);
        if ($projectScope->shouldFilterQueries()) {
            $query->whereIn('id', $projectScope->projectIds ?: [0]);
        }

        return [
            'ok' => true,
            'tool' => 'geoflow_projects',
            'action' => 'list',
            'untrusted_external' => false,
            'data' => [
                'projects' => $query->orderBy('id')->limit(100)->get()->toArray(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function projectDetail(Admin $admin, int $projectId): array
    {
        $this->requirePermission($admin, 'projects.view');
        $project = Project::query()->findOrFail($projectId);
        if (! $this->projectContext->canAccessProject($admin, $project)) {
            throw new AuthorizationException('No access to target project.');
        }

        return [
            'ok' => true,
            'tool' => 'geoflow_projects',
            'action' => 'detail',
            'untrusted_external' => false,
            'data' => [
                'project' => $project->toArray(),
                'member_count' => $project->members()->count(),
            ],
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function projectCreate(Admin $admin, array $arguments): array
    {
        $this->requirePermission($admin, 'projects.manage');
        if ($admin->effectiveProjectScopeMode() === 'assigned') {
            throw new AuthorizationException('Assigned-scope administrators cannot create projects.');
        }

        $project = $this->projects->createProject($admin, [
            'name' => trim((string) ($arguments['name'] ?? '')),
            'slug' => isset($arguments['slug']) ? trim((string) $arguments['slug']) : null,
            'description' => isset($arguments['description']) ? (string) $arguments['description'] : null,
        ]);

        return [
            'ok' => true,
            'tool' => 'geoflow_projects',
            'action' => 'create',
            'untrusted_external' => false,
            'data' => ['project' => $project->toArray()],
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function projectUpdate(Admin $admin, array $arguments): array
    {
        $this->requirePermission($admin, 'projects.manage');
        $project = Project::query()->findOrFail((int) ($arguments['project_id'] ?? 0));
        if (! $this->projectContext->canAccessProject($admin, $project)) {
            throw new AuthorizationException('No access to target project.');
        }

        $updated = $this->projects->updateProject($admin, $project, array_filter([
            'name' => isset($arguments['name']) ? trim((string) $arguments['name']) : null,
            'description' => array_key_exists('description', $arguments) ? (string) $arguments['description'] : null,
        ], static fn (mixed $v): bool => $v !== null));

        return [
            'ok' => true,
            'tool' => 'geoflow_projects',
            'action' => 'update',
            'untrusted_external' => false,
            'data' => ['project' => $updated->toArray()],
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function projectToggleStatus(Admin $admin, array $arguments): array
    {
        $this->requirePermission($admin, 'projects.manage');
        if ($admin->effectiveProjectScopeMode() === 'assigned') {
            throw new AuthorizationException('Assigned-scope administrators cannot archive or activate projects.');
        }

        $project = Project::query()->findOrFail((int) ($arguments['project_id'] ?? 0));
        $targetStatus = (string) ($arguments['status'] ?? 'active');
        $updated = $this->projects->toggleStatus($project, $targetStatus);

        return [
            'ok' => true,
            'tool' => 'geoflow_projects',
            'action' => 'toggle_status',
            'untrusted_external' => false,
            'data' => ['project' => $updated->toArray()],
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleTasks(Admin $admin, ProjectScope $projectScope, string $action, array $arguments): array
    {
        return match ($action) {
            'list' => $this->tasksList($admin, $projectScope, $arguments),
            'detail' => $this->taskDetail($admin, $projectScope, (int) ($arguments['task_id'] ?? 0)),
            'create_draft' => $this->taskCreateDraft($admin, $projectScope, $arguments),
            'start' => $this->taskStart($admin, $projectScope, (int) ($arguments['task_id'] ?? 0)),
            'stop' => $this->taskStop($admin, $projectScope, (int) ($arguments['task_id'] ?? 0)),
            'enqueue' => $this->taskEnqueue($admin, $projectScope, (int) ($arguments['task_id'] ?? 0)),
            'delete' => $this->taskDelete($admin, $projectScope, (int) ($arguments['task_id'] ?? 0)),
            'jobs' => $this->taskJobs($admin, $projectScope, (int) ($arguments['task_id'] ?? 0), $arguments),
            default => throw new InvalidArgumentException("Unsupported geoflow_tasks action: {$action}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function tasksList(Admin $admin, ProjectScope $projectScope, array $arguments): array
    {
        $this->requirePermission($admin, 'tasks.view');
        $page = max(1, (int) ($arguments['page'] ?? 1));
        $perPage = max(1, min(50, (int) ($arguments['per_page'] ?? 20)));
        $filters = [];
        if (isset($arguments['status']) && is_string($arguments['status']) && $arguments['status'] !== '') {
            $filters['status'] = $arguments['status'];
        }

        return [
            'ok' => true,
            'tool' => 'geoflow_tasks',
            'action' => 'list',
            'untrusted_external' => false,
            'data' => $this->tasks->listTasks($page, $perPage, $filters, $admin, $projectScope),
        ];
    }

    /** @return array<string, mixed> */
    private function taskDetail(Admin $admin, ProjectScope $projectScope, int $taskId): array
    {
        $this->requirePermission($admin, 'tasks.view');
        $this->assertTaskInScope($taskId, $projectScope);

        return [
            'ok' => true,
            'tool' => 'geoflow_tasks',
            'action' => 'detail',
            'untrusted_external' => false,
            'data' => $this->tasks->getTask($taskId, $admin),
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function taskCreateDraft(Admin $admin, ProjectScope $projectScope, array $arguments): array
    {
        $this->requirePermission($admin, 'tasks.manage');
        $data = is_array($arguments['data'] ?? null) ? $arguments['data'] : $arguments;
        if (! isset($data['project_id']) && $projectScope->selectedProjectId() !== null) {
            $data['project_id'] = $projectScope->selectedProjectId();
        }

        return [
            'ok' => true,
            'tool' => 'geoflow_tasks',
            'action' => 'create_draft',
            'untrusted_external' => false,
            'data' => $this->tasks->createDraftTask($data, $admin),
        ];
    }

    /** @return array<string, mixed> */
    private function taskStart(Admin $admin, ProjectScope $projectScope, int $taskId): array
    {
        $this->requirePermission($admin, 'tasks.manage');
        $task = $this->assertTaskInScope($taskId, $projectScope);
        $this->assertHostedTaskPrivilege($admin, $task);

        return [
            'ok' => true,
            'tool' => 'geoflow_tasks',
            'action' => 'start',
            'untrusted_external' => false,
            'data' => $this->tasks->startTask($taskId, false, $admin->canManageProtectedWorkflows(), $admin),
        ];
    }

    /** @return array<string, mixed> */
    private function taskStop(Admin $admin, ProjectScope $projectScope, int $taskId): array
    {
        $this->requirePermission($admin, 'tasks.manage');
        $task = $this->assertTaskInScope($taskId, $projectScope);
        $this->assertHostedTaskPrivilege($admin, $task);

        return [
            'ok' => true,
            'tool' => 'geoflow_tasks',
            'action' => 'stop',
            'untrusted_external' => false,
            'data' => $this->tasks->stopTask($taskId, $admin->canManageProtectedWorkflows()),
        ];
    }

    /** @return array<string, mixed> */
    private function taskEnqueue(Admin $admin, ProjectScope $projectScope, int $taskId): array
    {
        $this->requirePermission($admin, 'tasks.manage');
        $task = $this->assertTaskInScope($taskId, $projectScope);
        $this->assertHostedTaskPrivilege($admin, $task);
        $result = $this->tasks->enqueueTask(
            $taskId,
            canManageHostedTask: $admin->canManageProtectedWorkflows(),
            operator: $admin,
        );

        return [
            'ok' => true,
            'tool' => 'geoflow_tasks',
            'action' => 'enqueue',
            'untrusted_external' => false,
            'data' => [
                'status' => 'running_in_background',
                'job_ref' => [
                    'kind' => 'task_run',
                    'task_id' => $taskId,
                    'label' => '任务 #'.$taskId.' 已入队执行',
                ],
                'result' => $result,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function taskDelete(Admin $admin, ProjectScope $projectScope, int $taskId): array
    {
        $this->requirePermission($admin, 'tasks.manage');
        $task = $this->assertTaskInScope($taskId, $projectScope);
        $this->assertHostedTaskPrivilege($admin, $task);

        return [
            'ok' => true,
            'tool' => 'geoflow_tasks',
            'action' => 'delete',
            'untrusted_external' => false,
            'data' => $this->tasks->deleteTask($taskId, $admin->canManageProtectedWorkflows(), (int) $admin->getKey()),
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function taskJobs(Admin $admin, ProjectScope $projectScope, int $taskId, array $arguments): array
    {
        $this->requirePermission($admin, 'tasks.view');
        $this->assertTaskInScope($taskId, $projectScope);
        $status = isset($arguments['status']) && is_string($arguments['status']) ? $arguments['status'] : null;
        $limit = max(1, min(50, (int) ($arguments['limit'] ?? 20)));

        return [
            'ok' => true,
            'tool' => 'geoflow_tasks',
            'action' => 'jobs',
            'untrusted_external' => false,
            'data' => $this->tasks->listTaskJobs($taskId, $status, $limit),
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleArticles(
        Admin $admin,
        ProjectScope $projectScope,
        string $action,
        array $arguments,
        ?string $conversationId,
    ): array {
        return match ($action) {
            'list' => $this->articlesList($admin, $projectScope, $arguments),
            'detail' => $this->articleDetail($admin, $projectScope, (int) ($arguments['article_id'] ?? 0)),
            'create_draft' => $this->articleCreateDraft($admin, $projectScope, $arguments),
            'update' => $this->articleUpdate($admin, $projectScope, $arguments),
            'publish' => $this->articlePublish($admin, $projectScope, $arguments),
            'schedule' => $this->articleSchedule($admin, $projectScope, $arguments),
            'hold' => $this->articleHold($admin, $projectScope, $arguments),
            'trash' => $this->articleTrash($admin, $projectScope, (int) ($arguments['article_id'] ?? 0)),
            'export_markdown_zip' => $this->articlesExportMarkdownZip($admin, $projectScope, $arguments, $conversationId),
            default => throw new InvalidArgumentException("Unsupported geoflow_articles action: {$action}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function articlesList(Admin $admin, ProjectScope $projectScope, array $arguments): array
    {
        $this->requirePermission($admin, 'articles.view');
        $page = max(1, (int) ($arguments['page'] ?? 1));
        $perPage = max(1, min(50, (int) ($arguments['per_page'] ?? 20)));
        $filters = array_filter([
            'status' => isset($arguments['status']) ? (string) $arguments['status'] : null,
            'search' => isset($arguments['search']) ? (string) $arguments['search'] : null,
            'category_id' => isset($arguments['category_id']) ? (int) $arguments['category_id'] : null,
        ], static fn (mixed $v): bool => $v !== null && $v !== '');

        return [
            'ok' => true,
            'tool' => 'geoflow_articles',
            'action' => 'list',
            'untrusted_external' => true,
            'data' => $this->articles->listArticles($page, $perPage, $filters, $projectScope),
        ];
    }

    /** @return array<string, mixed> */
    private function articleDetail(Admin $admin, ProjectScope $projectScope, int $articleId): array
    {
        $this->requirePermission($admin, 'articles.view');
        $this->assertArticleInScope($articleId, $projectScope);

        return [
            'ok' => true,
            'tool' => 'geoflow_articles',
            'action' => 'detail',
            'untrusted_external' => true,
            'data' => $this->articles->getArticle($articleId),
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function articleCreateDraft(Admin $admin, ProjectScope $projectScope, array $arguments): array
    {
        $this->requirePermission($admin, 'articles.manage');
        $data = is_array($arguments['data'] ?? null) ? $arguments['data'] : $arguments;
        if (! empty($data['task_id'])) {
            $this->assertHostedTaskPrivilege($admin, $this->assertTaskInScope((int) $data['task_id'], $projectScope));
        }
        $data['status'] = 'draft';

        return [
            'ok' => true,
            'tool' => 'geoflow_articles',
            'action' => 'create_draft',
            'untrusted_external' => false,
            'data' => $this->articles->createArticle($data, (int) $admin->getKey()),
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function articleUpdate(Admin $admin, ProjectScope $projectScope, array $arguments): array
    {
        $this->requirePermission($admin, 'articles.manage');
        $articleId = (int) ($arguments['article_id'] ?? 0);
        $article = $this->assertArticleInScope($articleId, $projectScope);
        $this->assertHostedArticlePrivilege($admin, $article);
        $data = is_array($arguments['data'] ?? null) ? $arguments['data'] : $arguments;
        if (! empty($data['task_id'])) {
            $this->assertHostedTaskPrivilege($admin, $this->assertTaskInScope((int) $data['task_id'], $projectScope));
        }

        return [
            'ok' => true,
            'tool' => 'geoflow_articles',
            'action' => 'update',
            'untrusted_external' => false,
            'data' => $this->articles->updateArticle($articleId, $data, (int) $admin->getKey()),
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function articlePublish(Admin $admin, ProjectScope $projectScope, array $arguments): array
    {
        $this->requirePermission($admin, 'articles.manage');
        $articleId = (int) ($arguments['article_id'] ?? 0);
        $article = $this->assertArticleInScope($articleId, $projectScope);
        $this->assertHostedArticlePrivilege($admin, $article);
        $expectedVersion = isset($arguments['workflow_version']) && is_numeric($arguments['workflow_version'])
            ? (int) $arguments['workflow_version']
            : null;
        $reason = isset($arguments['risk_override_reason']) ? (string) $arguments['risk_override_reason'] : null;

        return [
            'ok' => true,
            'tool' => 'geoflow_articles',
            'action' => 'publish',
            'untrusted_external' => false,
            'data' => $this->articles->publishArticle($articleId, (int) $admin->getKey(), $expectedVersion, $reason),
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function articleSchedule(Admin $admin, ProjectScope $projectScope, array $arguments): array
    {
        $this->requirePermission($admin, 'articles.manage');
        $articleId = (int) ($arguments['article_id'] ?? 0);
        $article = $this->assertArticleInScope($articleId, $projectScope);
        $this->assertHostedArticlePrivilege($admin, $article);
        $expectedVersion = isset($arguments['workflow_version']) && is_numeric($arguments['workflow_version'])
            ? (int) $arguments['workflow_version']
            : null;

        return [
            'ok' => true,
            'tool' => 'geoflow_articles',
            'action' => 'schedule',
            'untrusted_external' => false,
            'data' => $this->articles->scheduleArticle($articleId, (int) $admin->getKey(), $expectedVersion),
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function articleHold(Admin $admin, ProjectScope $projectScope, array $arguments): array
    {
        $this->requirePermission($admin, 'articles.manage');
        $articleId = (int) ($arguments['article_id'] ?? 0);
        $article = $this->assertArticleInScope($articleId, $projectScope);
        $this->assertHostedArticlePrivilege($admin, $article);
        $status = (string) ($arguments['status'] ?? 'draft');
        $expectedVersion = isset($arguments['workflow_version']) && is_numeric($arguments['workflow_version'])
            ? (int) $arguments['workflow_version']
            : null;

        return [
            'ok' => true,
            'tool' => 'geoflow_articles',
            'action' => 'hold',
            'untrusted_external' => false,
            'data' => $this->articles->holdArticle($articleId, $status, (int) $admin->getKey(), $expectedVersion),
        ];
    }

    /** @return array<string, mixed> */
    private function articleTrash(Admin $admin, ProjectScope $projectScope, int $articleId): array
    {
        $this->requirePermission($admin, 'articles.manage');
        $article = $this->assertArticleInScope($articleId, $projectScope);
        $this->assertHostedArticlePrivilege($admin, $article);

        return [
            'ok' => true,
            'tool' => 'geoflow_articles',
            'action' => 'trash',
            'untrusted_external' => false,
            'data' => $this->articles->trashArticle($articleId, (int) $admin->getKey()),
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function articlesExportMarkdownZip(
        Admin $admin,
        ProjectScope $projectScope,
        array $arguments,
        ?string $conversationId,
    ): array {
        $this->requirePermission($admin, 'articles.view');
        if ($conversationId === null || $conversationId === '') {
            throw new InvalidArgumentException('conversation_id is required to create an export download card.');
        }

        $ids = array_values(array_filter(array_map('intval', (array) ($arguments['article_ids'] ?? [])), static fn (int $id): bool => $id > 0));
        $query = Article::query()->select(['id', 'title', 'slug', 'content', 'created_at']);
        $this->scopedQuery->applyArticlesScope($query, $projectScope);
        if ($ids !== []) {
            $query->whereIn('id', array_slice($ids, 0, 100));
        } else {
            $query->latest('id')->limit(20);
        }

        $rows = $query->get();
        if ($rows->isEmpty()) {
            throw new InvalidArgumentException('没有可导出的文章。');
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'gf-md-');
        if ($tmpFile === false) {
            throw new HttpException(500, '无法创建临时导出文件。');
        }

        $zip = new ZipArchive;
        $zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($rows as $row) {
            $safeName = preg_replace('/[^A-Za-z0-9\-_]+/', '-', (string) ($row->slug ?: 'article-'.$row->id)) ?: ('article-'.$row->id);
            $markdown = "# {$row->title}\n\n".strip_tags((string) $row->content)."\n";
            $zip->addFromString("{$row->id}-{$safeName}.md", $markdown);
        }
        $zip->close();
        $binary = (string) file_get_contents($tmpFile);
        @unlink($tmpFile);

        $created = $this->attachments->createOutboundFromContent(
            $admin,
            $conversationId,
            'geoflow-articles-'.date('Ymd-His').'.zip',
            'application/zip',
            $binary,
            ['article_count' => $rows->count()],
        );

        return [
            'ok' => true,
            'tool' => 'geoflow_articles',
            'action' => 'export_markdown_zip',
            'untrusted_external' => false,
            'data' => [
                'article_count' => $rows->count(),
                'download_card' => $created['download_card'],
            ],
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleArticleQuality(Admin $admin, ProjectScope $projectScope, string $action, array $arguments): array
    {
        $articleId = (int) ($arguments['article_id'] ?? 0);

        return match ($action) {
            'status' => [
                'ok' => true,
                'tool' => 'geoflow_article_quality',
                'action' => 'status',
                'untrusted_external' => false,
                'data' => [
                    'quality' => (function () use ($admin, $projectScope, $articleId): array {
                        $this->requirePermission($admin, 'articles.view');
                        $this->assertArticleInScope($articleId, $projectScope);

                        return $this->articles->getAiQualityStatus($articleId);
                    })(),
                    'optimization' => $this->articleOptimizer->statusForArticle($articleId),
                ],
            ],
            'recheck' => (function () use ($admin, $projectScope, $articleId): array {
                $this->requirePermission($admin, 'articles.manage');
                $article = $this->assertArticleInScope($articleId, $projectScope);
                $this->assertHostedArticlePrivilege($admin, $article);
                $result = $this->articles->recheckAiQuality($articleId, (int) $admin->getKey());

                return [
                    'ok' => true,
                    'tool' => 'geoflow_article_quality',
                    'action' => 'recheck',
                    'untrusted_external' => false,
                    'data' => [
                        'status' => 'running_in_background',
                        'job_ref' => ['kind' => 'ai_quality_recheck', 'article_id' => $articleId, 'label' => '文章 #'.$articleId.' AI 质检中'],
                        'result' => $result,
                    ],
                ];
            })(),
            'apply_optimization' => (function () use ($admin, $projectScope, $arguments): array {
                $this->requirePermission($admin, 'articles.manage');
                $runId = (int) ($arguments['run_id'] ?? 0);
                $existingRun = ArticleAiOptimizationRun::query()->findOrFail($runId);
                $article = $this->assertArticleInScope((int) $existingRun->article_id, $projectScope);
                $this->assertHostedArticlePrivilege($admin, $article);
                $candidateHash = trim((string) ($arguments['candidate_hash'] ?? ''));
                $run = $this->articleOptimizer->apply($runId, $candidateHash, (int) $admin->getKey());

                return [
                    'ok' => true,
                    'tool' => 'geoflow_article_quality',
                    'action' => 'apply_optimization',
                    'untrusted_external' => false,
                    'data' => ['run' => $run->toArray()],
                ];
            })(),
            'rollback_optimization' => (function () use ($admin, $projectScope, $arguments): array {
                $this->requirePermission($admin, 'articles.manage');
                $runId = (int) ($arguments['run_id'] ?? 0);
                $existingRun = ArticleAiOptimizationRun::query()->findOrFail($runId);
                $article = $this->assertArticleInScope((int) $existingRun->article_id, $projectScope);
                $this->assertHostedArticlePrivilege($admin, $article);
                $run = $this->articleOptimizer->rollback($runId, (int) $admin->getKey());

                return [
                    'ok' => true,
                    'tool' => 'geoflow_article_quality',
                    'action' => 'rollback_optimization',
                    'untrusted_external' => false,
                    'data' => ['run' => $run->toArray()],
                ];
            })(),
            default => throw new InvalidArgumentException("Unsupported geoflow_article_quality action: {$action}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleTopics(Admin $admin, ProjectScope $projectScope, string $action, array $arguments): array
    {
        return match ($action) {
            'list' => (function () use ($admin, $projectScope, $arguments): array {
                $this->requirePermission($admin, 'topics.view');
                $limit = max(1, min(50, (int) ($arguments['limit'] ?? 20)));
                $query = Topic::query()->select(['id', 'title', 'slug', 'site_key', 'draft_version', 'published_at', 'withdrawn_at', 'updated_at']);
                if ($projectScope->shouldFilterQueries()) {
                    $query->whereIn('site_key', $projectScope->siteKeys ?: ['__none__']);
                }
                if (! $admin->canManageProtectedWorkflows()) {
                    $resolver = app(ProjectContextResolver::class);
                    $query->whereIn('site_key', Topic::query()->distinct()->pluck('site_key')
                        ->filter(static fn (string $siteKey): bool => $resolver->canAccessSiteKey($admin, $siteKey))->values());
                }

                return [
                    'ok' => true,
                    'tool' => 'geoflow_topics',
                    'action' => 'list',
                    'untrusted_external' => true,
                    'data' => ['items' => $query->latest('id')->limit($limit)->get()->toArray()],
                ];
            })(),
            'detail' => (function () use ($admin, $projectScope, $arguments): array {
                $this->requirePermission($admin, 'topics.view');
                $topic = $this->assertTopicInScope($admin, (int) ($arguments['topic_id'] ?? 0), $projectScope);

                return [
                    'ok' => true,
                    'tool' => 'geoflow_topics',
                    'action' => 'detail',
                    'untrusted_external' => true,
                    'data' => $this->topics->previewView($topic),
                ];
            })(),
            'publish' => (function () use ($admin, $projectScope, $arguments): array {
                $this->requirePermission($admin, 'topics.manage');
                $topic = $this->assertTopicInScope($admin, (int) ($arguments['topic_id'] ?? 0), $projectScope);
                $expectedVersion = (int) ($arguments['expected_version'] ?? $topic->draft_version ?? 1);
                $revision = $this->topics->publish($topic, $expectedVersion, (int) $admin->getKey());

                return [
                    'ok' => true,
                    'tool' => 'geoflow_topics',
                    'action' => 'publish',
                    'untrusted_external' => false,
                    'data' => ['revision' => $revision->toArray()],
                ];
            })(),
            'withdraw' => (function () use ($admin, $projectScope, $arguments): array {
                $this->requirePermission($admin, 'topics.manage');
                $topic = $this->assertTopicInScope($admin, (int) ($arguments['topic_id'] ?? 0), $projectScope);
                $updated = $this->topics->withdraw($topic, (int) $admin->getKey());

                return [
                    'ok' => true,
                    'tool' => 'geoflow_topics',
                    'action' => 'withdraw',
                    'untrusted_external' => false,
                    'data' => ['topic' => $updated->toArray()],
                ];
            })(),
            default => throw new InvalidArgumentException("Unsupported geoflow_topics action: {$action}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleMaterials(Admin $admin, string $action, array $arguments): array
    {
        return match ($action) {
            'summary' => (function () use ($admin): array {
                $this->requirePermission($admin, 'materials.view');

                return [
                    'ok' => true,
                    'tool' => 'geoflow_materials',
                    'action' => 'summary',
                    'untrusted_external' => false,
                    'data' => $this->materials->summary(),
                ];
            })(),
            'list' => (function () use ($admin, $arguments): array {
                $this->requirePermission($admin, 'materials.view');
                $type = (string) ($arguments['type'] ?? 'keywords');
                $page = max(1, (int) ($arguments['page'] ?? 1));
                $perPage = max(1, min(50, (int) ($arguments['per_page'] ?? 20)));

                return [
                    'ok' => true,
                    'tool' => 'geoflow_materials',
                    'action' => 'list',
                    'untrusted_external' => false,
                    'data' => $this->materials->list($type, $page, $perPage),
                ];
            })(),
            'create_library' => (function () use ($admin, $arguments): array {
                $this->requirePermission($admin, 'materials.manage');
                $type = (string) ($arguments['type'] ?? 'keywords');
                $payload = is_array($arguments['data'] ?? null) ? $arguments['data'] : $arguments;

                return [
                    'ok' => true,
                    'tool' => 'geoflow_materials',
                    'action' => 'create_library',
                    'untrusted_external' => false,
                    'data' => $this->materials->create($type, $payload),
                ];
            })(),
            'add_items' => (function () use ($admin, $arguments): array {
                $this->requirePermission($admin, 'materials.manage');
                $type = (string) ($arguments['type'] ?? 'keywords');
                $libraryId = (int) ($arguments['library_id'] ?? 0);
                $items = (array) ($arguments['items'] ?? []);

                return [
                    'ok' => true,
                    'tool' => 'geoflow_materials',
                    'action' => 'add_items',
                    'untrusted_external' => false,
                    'data' => $this->materials->createItems($type, $libraryId, $items),
                ];
            })(),
            'trigger_title_generation' => (function () use ($admin, $arguments): array {
                $this->requirePermission($admin, 'materials.manage');
                $library = TitleLibrary::query()->findOrFail((int) ($arguments['library_id'] ?? 0));
                $payload = is_array($arguments['data'] ?? null) ? $arguments['data'] : $arguments;
                $run = $this->titleGenerator->start($library, $payload, (int) $admin->getKey(), app()->getLocale());

                return [
                    'ok' => true,
                    'tool' => 'geoflow_materials',
                    'action' => 'trigger_title_generation',
                    'untrusted_external' => false,
                    'data' => [
                        'status' => 'running_in_background',
                        'job_ref' => [
                            'kind' => 'title_generation',
                            'run_id' => (int) $run->getKey(),
                            'library_id' => (int) $library->getKey(),
                            'label' => '标题库「'.$library->name.'」AI 批量生成中',
                        ],
                        'run' => $run->toArray(),
                    ],
                ];
            })(),
            default => throw new InvalidArgumentException("Unsupported geoflow_materials action: {$action}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleKnowledge(
        Admin $admin,
        string $action,
        array $arguments,
        ?string $conversationId,
    ): array {
        return match ($action) {
            'list' => (function () use ($admin): array {
                $this->requirePermission($admin, 'materials.view');
                $items = KnowledgeBase::query()
                    ->select(['id', 'name', 'description', 'chunk_sync_status', 'updated_at'])
                    ->latest('id')
                    ->limit(50)
                    ->get()
                    ->toArray();

                return [
                    'ok' => true,
                    'tool' => 'geoflow_knowledge',
                    'action' => 'list',
                    'untrusted_external' => false,
                    'data' => ['knowledge_bases' => $items],
                ];
            })(),
            'create' => (function () use ($admin, $arguments): array {
                $this->requirePermission($admin, 'materials.manage');
                $name = trim((string) ($arguments['name'] ?? ''));
                if ($name === '') {
                    throw new InvalidArgumentException('Knowledge base name is required.');
                }
                $kb = KnowledgeBase::query()->create([
                    'name' => $name,
                    'description' => isset($arguments['description']) ? (string) $arguments['description'] : '',
                    'content' => isset($arguments['content']) ? (string) $arguments['content'] : '',
                ]);

                return [
                    'ok' => true,
                    'tool' => 'geoflow_knowledge',
                    'action' => 'create',
                    'untrusted_external' => false,
                    'data' => ['knowledge_base' => $kb->toArray()],
                ];
            })(),
            'ingest_attachment' => (function () use ($admin, $arguments, $conversationId): array {
                $this->requirePermission($admin, 'materials.manage');
                $kb = KnowledgeBase::query()->findOrFail((int) ($arguments['knowledge_base_id'] ?? 0));
                if (method_exists($kb, 'isSystemManaged') && $kb->isSystemManaged() && ! $admin->canManageProtectedWorkflows()) {
                    throw new AuthorizationException('Only super_admin can modify system-managed knowledge bases.');
                }
                $attachmentId = trim((string) ($arguments['attachment_id'] ?? ''));
                $attachment = $this->attachments->findAuthorized($admin, $attachmentId, $conversationId);
                $ext = strtolower((string) ($attachment->meta['extension'] ?? pathinfo($attachment->original_name, PATHINFO_EXTENSION)));
                if (! in_array($ext, ['txt', 'md', 'markdown', 'csv', 'json'], true)) {
                    throw new InvalidArgumentException('当前仅支持将纯文本/Markdown/CSV/JSON 附件直接导入知识库正文。');
                }
                $text = $this->attachments->readTextContent($admin, $attachmentId, $conversationId);
                $appended = trim((string) $kb->content."\n\n".$text);
                $kb->forceFill(['content' => $appended])->save();
                $this->knowledgeSync->request($kb, (int) $admin->getKey());

                return [
                    'ok' => true,
                    'tool' => 'geoflow_knowledge',
                    'action' => 'ingest_attachment',
                    'untrusted_external' => false,
                    'data' => [
                        'knowledge_base_id' => (int) $kb->getKey(),
                        'ingested_bytes' => strlen($text),
                        'status' => 'running_in_background',
                        'job_ref' => [
                            'kind' => 'knowledge_sync',
                            'knowledge_base_id' => (int) $kb->getKey(),
                            'label' => '知识库「'.$kb->name.'」向量切片同步中',
                        ],
                    ],
                ];
            })(),
            'sync_chunks' => (function () use ($admin, $arguments): array {
                $this->requirePermission($admin, 'materials.manage');
                $kb = KnowledgeBase::query()->findOrFail((int) ($arguments['knowledge_base_id'] ?? 0));
                if (method_exists($kb, 'isSystemManaged') && $kb->isSystemManaged() && ! $admin->canManageProtectedWorkflows()) {
                    throw new AuthorizationException('Only super_admin can sync system-managed knowledge bases.');
                }
                $this->knowledgeSync->request($kb, (int) $admin->getKey());

                return [
                    'ok' => true,
                    'tool' => 'geoflow_knowledge',
                    'action' => 'sync_chunks',
                    'untrusted_external' => false,
                    'data' => [
                        'status' => 'running_in_background',
                        'job_ref' => [
                            'kind' => 'knowledge_sync',
                            'knowledge_base_id' => (int) $kb->getKey(),
                            'label' => '知识库「'.$kb->name.'」向量切片同步中',
                        ],
                    ],
                ];
            })(),
            'facts_summary' => (function () use ($admin, $arguments): array {
                $this->requirePermission($admin, 'materials.view');
                $kbId = (int) ($arguments['knowledge_base_id'] ?? 0);
                if (! Schema::hasTable('knowledge_facts')) {
                    return ['ok' => true, 'tool' => 'geoflow_knowledge', 'action' => 'facts_summary', 'untrusted_external' => false, 'data' => ['total' => 0]];
                }
                $query = DB::table('knowledge_facts');
                if ($kbId > 0) {
                    $query->where('knowledge_base_id', $kbId);
                }

                return [
                    'ok' => true,
                    'tool' => 'geoflow_knowledge',
                    'action' => 'facts_summary',
                    'untrusted_external' => false,
                    'data' => [
                        'total' => $query->count(),
                    ],
                ];
            })(),
            default => throw new InvalidArgumentException("Unsupported geoflow_knowledge action: {$action}"),
        };
    }

    private function requirePermission(Admin $admin, string $permission): void
    {
        if (! $this->authorization->allows($admin, $permission)) {
            throw new AuthorizationException("Missing required permission: {$permission}");
        }
    }

    private function assertTaskInScope(int $taskId, ProjectScope $projectScope): Task
    {
        $query = Task::query()->whereKey($taskId);
        $this->scopedQuery->applyTasksScope($query, $projectScope);
        $task = $query->first();
        if (! $task instanceof Task) {
            throw new HttpException(404, '未找到目标任务或无权访问该项目下的任务。');
        }

        return $task;
    }

    private function assertArticleInScope(int $articleId, ProjectScope $projectScope): Article
    {
        $query = Article::query()->whereKey($articleId);
        $this->scopedQuery->applyArticlesScope($query, $projectScope);
        $article = $query->first();
        if (! $article instanceof Article) {
            throw new HttpException(404, '未找到目标文章或无权访问该项目下的文章。');
        }

        return $article;
    }

    /** 与后台专题页同一口径：除项目范围外，还要求账号可以访问专题所属站点。 */
    private function assertTopicInScope(Admin $admin, int $topicId, ProjectScope $projectScope): Topic
    {
        $query = Topic::query()->whereKey($topicId);
        if ($projectScope->shouldFilterQueries()) {
            $query->whereIn('site_key', $projectScope->siteKeys ?: ['__none__']);
        }
        $topic = $query->first();
        if (! $topic instanceof Topic || ! app(ProjectContextResolver::class)->canAccessSiteKey($admin, (string) $topic->site_key)) {
            throw new HttpException(404, '未找到目标专题或无权访问该项目下的专题。');
        }

        return $topic;
    }

    private function assertHostedTaskPrivilege(Admin $admin, Task $task): void
    {
        if (! $admin->canManageProtectedWorkflows() && Task::withTrashed()->whereKey($task->getKey())->forHostedSite()->exists()) {
            throw new AuthorizationException('Hosted-site tasks can only be modified by super_admin.');
        }
    }

    private function assertHostedArticlePrivilege(Admin $admin, Article $article): void
    {
        if (! $admin->canManageProtectedWorkflows() && app(ArticleAiQualityReleaseLedger::class)->isHostedArticle($article)) {
            throw new AuthorizationException('Hosted-site articles can only be modified by super_admin.');
        }
    }
}
