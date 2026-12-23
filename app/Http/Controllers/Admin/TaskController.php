<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Exceptions\DistributionTaskRevisionMismatch;
use App\Exceptions\TaskTitleReadinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TaskTitleReadinessRequest;
use App\Models\Admin;
use App\Models\Article;
use App\Models\Category;
use App\Models\CitySubsite;
use App\Models\Project;
use App\Models\Task;
use App\Models\Topic;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\Admin\TaskDeliveryEditor;
use App\Services\Admin\TaskForms;
use App\Services\Api\AccountSession;
use App\Services\Api\AccountTaskOperations;
use App\Services\Api\IdempotencyService;
use App\Services\CitySubsites\CitySubsiteSyncTaskService;
use App\Services\GeoFlow\DistributionOrchestrator;
use App\Services\GeoFlow\TaskDistributionChannelSelector;
use App\Services\GeoFlow\TaskLifecycleService;
use App\Services\GeoFlow\TaskMonitoringQueryService;
use App\Services\GeoFlow\TaskTitleReadinessService;
use App\Services\Topics\TopicTaskProgress;
use App\Services\Topics\TopicTaskService;
use App\Support\AdminWeb;
use App\Support\TopicAdminContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * 任务管理页（按 bak/admin/tasks.php 行为迁移）：
 * - GET 展示任务列表与运行态信息
 * - POST 处理切换状态、删除任务
 * - JSON 接口提供批量启动/停止与状态轮询
 */
class TaskController extends Controller
{
    /**
     * @param  TaskLifecycleService  $taskLifecycleService  任务生命周期服务（创建/启动/停止任务）
     */
    public function __construct(
        private readonly TaskLifecycleService $taskLifecycleService,
        private readonly TaskDeliveryEditor $deliveryEditor,
        private readonly TaskMonitoringQueryService $taskMonitoringQueryService,
        private readonly DistributionOrchestrator $distributionOrchestrator,
        private readonly TaskTitleReadinessService $taskTitleReadinessService,
    ) {}

    public function titleReadiness(TaskTitleReadinessRequest $request): JsonResponse
    {
        $payload = $request->validated();
        $taskId = isset($payload['task_id']) ? (int) $payload['task_id'] : null;
        if ($taskId !== null) {
            $this->assertCanManageHostedTask($taskId);
        }

        $report = $this->taskTitleReadinessService->inspect(
            (int) $payload['title_library_id'],
            (int) $payload['article_limit'],
            (bool) $payload['is_loop'],
            (string) $payload['status'],
            $taskId,
        );

        return response()->json(app(TaskForms::class)->presentTitleReadiness($report, $this->authenticatedAdmin()));
    }

    /**
     * 任务管理首页：渲染列表与运行面板。
     */
    public function index(Request $request): View
    {
        $admin = $this->authenticatedAdmin();
        $projectScope = app(ProjectContextResolver::class)->resolveScope($admin, $request);
        $page = $this->positiveIntegerQuery($request, 'page');
        $trashPage = $this->positiveIntegerQuery($request, 'trash_page');
        $trashSnapshotId = $this->taskTrashSnapshotQuery($request);

        try {
            $overview = $this->taskMonitoringQueryService->buildAdminOverview(
                $page,
                50,
                $projectScope,
            );
            $tasks = app(TaskForms::class)->decorateTaskManageability($this->authenticatedAdmin(), $overview['tasks']);
            $workers = $overview['worker_overview'];
            $queueStats = $overview['queue_overview'];
            $recentJobs = $overview['recent_runs'];
            $pagination = $overview['pagination'];
            $taskSummary = $overview['task_summary'];
            $trashHistory = $this->taskMonitoringQueryService->trashedTaskHistory(
                $trashPage,
                50,
                $trashSnapshotId,
                $projectScope,
            );
            $trashedTasks = app(TaskForms::class)->decorateTaskTrashManageability($this->authenticatedAdmin(), $trashHistory['items']);
            $trashPagination = $trashHistory['pagination'];
            $error = null;
        } catch (Throwable $e) {
            $tasks = [];
            $workers = [];
            $queueStats = ['pending' => 0, 'running' => 0, 'failed' => 0, 'completed' => 0];
            $recentJobs = [];
            $pagination = ['page' => 1, 'per_page' => 50, 'total' => 0, 'total_pages' => 1];
            $taskSummary = ['total_tasks' => 0, 'enabled_tasks' => 0, 'total_articles' => 0, 'published_articles' => 0];
            $trashedTasks = [];
            $trashPagination = [
                'page' => 1,
                'per_page' => 50,
                'total' => 0,
                'total_pages' => 1,
                'snapshot_id' => 0,
            ];
            $error = __('admin.tasks.message.query_failed', ['message' => $e->getMessage()]);
        }

        return view('admin.tasks.index', [
            'pageTitle' => __('admin.tasks.page_title'),
            'activeMenu' => 'tasks',
            'adminSiteName' => AdminWeb::siteName(),
            'projectScope' => $projectScope,
            'tasks' => $tasks,
            'workers' => $workers,
            'queueStats' => $queueStats,
            'recentJobs' => $recentJobs,
            'pagination' => $pagination,
            'taskSummary' => $taskSummary,
            'trashedTasks' => $trashedTasks,
            'trashPagination' => $trashPagination,
            'taskTrashOpen' => $request->has('trash_page'),
            'taskTrashRetentionDays' => Task::TRASH_RETENTION_DAYS,
            'legacyError' => $error,
            'taskI18n' => $this->taskI18n(),
        ]);
    }

    public function workers(Request $request): View
    {
        $projectScope = app(ProjectContextResolver::class)->resolveScope($this->authenticatedAdmin(), $request);

        return view('admin.tasks.workers', [
            'pageTitle' => __('admin.tasks.worker.page_title'),
            'activeMenu' => 'tasks',
            'adminSiteName' => AdminWeb::siteName(),
            'workers' => $this->taskMonitoringQueryService->paginateWorkers(
                $this->positiveIntegerQuery($request, 'page'),
                10,
                $projectScope,
            ),
        ]);
    }

    public function jobs(Request $request): View
    {
        $projectScope = app(ProjectContextResolver::class)->resolveScope($this->authenticatedAdmin(), $request);
        $focusedRunId = $this->optionalPositiveIntegerQuery($request, 'run_id');

        return view('admin.tasks.jobs', [
            'pageTitle' => __('admin.tasks.jobs.page_title'),
            'activeMenu' => 'tasks',
            'adminSiteName' => AdminWeb::siteName(),
            'jobs' => $this->taskMonitoringQueryService->paginateRecentRuns(
                $this->positiveIntegerQuery($request, 'page'),
                10,
                $focusedRunId,
                $projectScope,
            ),
            'focusedRunId' => $focusedRunId,
        ]);
    }

    private function positiveIntegerQuery(Request $request, string $key): int
    {
        $value = $request->query($key, 1);
        if (! is_int($value) && ! is_string($value)) {
            return 1;
        }

        $validated = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        return $validated === false ? 1 : $validated;
    }

    private function optionalPositiveIntegerQuery(Request $request, string $key): ?int
    {
        if (! $request->has($key)) {
            return null;
        }

        $value = $request->query($key);
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $validated = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        return $validated === false ? null : $validated;
    }

    private function taskTrashSnapshotQuery(Request $request): ?int
    {
        $snapshotId = $request->query('trash_snapshot_id');
        if (! is_int($snapshotId) && ! is_string($snapshotId)) {
            return null;
        }

        $validatedId = filter_var($snapshotId, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        return $validatedId === false ? null : $validatedId;
    }

    private function taskTrashReturnUrl(Request $request): string
    {
        $parameters = [
            'page' => $this->positiveIntegerQuery($request, 'page'),
            'trash_page' => $this->positiveIntegerQuery($request, 'trash_page'),
        ];
        $snapshotId = $this->taskTrashSnapshotQuery($request);
        if ($snapshotId !== null) {
            $parameters['trash_snapshot_id'] = $snapshotId;
        }

        return route('admin.tasks.index', $parameters).'#task-trash';
    }

    /**
     * 切换任务启停状态（active -> stop，paused -> start）。
     */
    public function toggleStatus(Request $request, int $taskId): RedirectResponse
    {
        if ($taskId <= 0) {
            return back()->withErrors(__('admin.tasks.message.status_update_failed'));
        }
        $this->assertCanManageHostedTask($taskId);

        try {
            $currentStatus = (string) $request->input('status', 'paused');
            if ($currentStatus === 'active') {
                $this->taskLifecycleService->stopTask($taskId, $this->canManageHostedTask());

                return back()->with('message', __('admin.tasks.message.paused_stopped'));
            }

            $this->taskLifecycleService->startTask(
                $taskId,
                false,
                $this->canManageHostedTask(),
                $this->authenticatedAdmin(),
            );

            return back()->with('message', __('admin.tasks.message.activated'));
        } catch (TaskTitleReadinessException $e) {
            $report = $e->getDetails()['title_readiness'] ?? [];

            return back()
                ->with('title_readiness_report', app(TaskForms::class)->presentTitleReadiness($report, $this->authenticatedAdmin()))
                ->withErrors($e->getMessage());
        } catch (ApiException $e) {
            return back()->withInput()->withErrors($e->getDetails()['field_errors'] ?? $e->getMessage());
        } catch (Throwable $e) {
            return back()->withErrors(__('admin.tasks.message.status_update_failed'));
        }
    }

    /**
     * 删除单个任务（含关联数据级联清理）。
     */
    public function destroyTask(int $taskId): RedirectResponse
    {
        if ($taskId <= 0) {
            return back()->withErrors(__('admin.tasks.message.status_update_failed'));
        }
        $this->assertCanManageHostedTask($taskId);

        try {
            $this->taskLifecycleService->deleteTask(
                $taskId,
                $this->canManageHostedTask(),
                (int) auth('admin')->id(),
            );

            return back()->with('message', __('admin.tasks.message.delete_success'));
        } catch (Throwable $e) {
            return back()->withErrors(__('admin.tasks.message.delete_failed', ['message' => $e->getMessage()]));
        }
    }

    /**
     * 从垃圾箱恢复任务，并返回当前垃圾箱位置。
     */
    public function restoreTask(Request $request, int $taskId): RedirectResponse
    {
        $returnUrl = $this->taskTrashReturnUrl($request);
        $trashSequence = $this->optionalPositiveIntegerQuery($request, 'trash_sequence');
        if ($taskId <= 0 || $trashSequence === null) {
            return redirect()->to($returnUrl)->withErrors(__('admin.tasks.message.restore_failed'));
        }
        $this->assertTaskInProjectScope($taskId, trashed: true);

        try {
            $restoredTask = $this->taskLifecycleService->restoreTask(
                $taskId,
                $trashSequence,
                $this->canManageHostedTask(),
                (int) auth('admin')->id(),
            );

            return redirect()->to($returnUrl)->with('message', __('admin.tasks.message.restore_success', [
                'name' => $restoredTask['name'],
            ]));
        } catch (Throwable) {
            return redirect()->to($returnUrl)->withErrors(__('admin.tasks.message.restore_failed'));
        }
    }

    /**
     * 任务创建页（先接入可用创建链路，后续继续做 1:1 细节对齐）。
     */
    public function create(Request $request): View
    {
        if ($request->input('content_type') === 'topic' || old('content_type') === 'topic') {
            return $this->topicForm($request);
        }
        if ($request->input('content_type') === CitySubsiteSyncTaskService::CONTENT_TYPE
            || old('content_type') === CitySubsiteSyncTaskService::CONTENT_TYPE) {
            return $this->citySyncForm($request);
        }
        $formOptions = app(TaskForms::class)->loadTaskFormOptions($this->authenticatedAdmin());

        // 创建页选项与 tasks.php 数据口径一致（库/模型/作者/分类）。
        return view('admin.tasks.form', [
            'pageTitle' => __('admin.task_create.page_title'),
            'activeMenu' => 'tasks',
            'adminSiteName' => AdminWeb::siteName(),
            'formOptions' => $formOptions,
            'hasCategories' => ! empty($formOptions['categories']),
            'categoryCreateUrl' => route('admin.categories.create'),
            'isEdit' => false,
            'taskForm' => null,
            'taskId' => null,
            'canManageProtectedWorkflows' => auth('admin')->user()?->canManageProtectedWorkflows() === true,
            'citySubsitePolicyData' => $this->deliveryEditor->presentCitySubsitePolicy(null),
            'onlineCitySubsitesCount' => Schema::hasTable('city_subsites')
                ? CitySubsite::query()->onlineOrWarming()->count()
                : 0,
        ]);
    }

    /**
     * 创建任务（对应上游 task-create.php 的提交逻辑）。
     */
    public function store(Request $request): RedirectResponse
    {
        if ($request->input('content_type') === 'topic') {
            return $this->saveTopicTask($request);
        }
        if ($request->input('content_type') === CitySubsiteSyncTaskService::CONTENT_TYPE) {
            return $this->saveCitySyncTask($request);
        }
        if (! Category::query()->exists()) {
            return redirect()
                ->route('admin.categories.create')
                ->withErrors(__('admin.task_create.error.no_categories_configured'));
        }

        $payload = app(TaskForms::class)->validateTaskForm($request);
        $taskData = app(TaskForms::class)->buildTaskPayload($request, $payload);
        $channelIds = app(TaskForms::class)->selectedDistributionChannelIds($request);
        $cityPolicyInput = $this->deliveryEditor->extractCitySubsitePolicyInput($request, (string) $taskData['publish_scope']);
        $this->deliveryEditor->validateHostedChannelContract($this->authenticatedAdmin(), $taskData, $channelIds);
        $this->assertChannelsInProjectScope($channelIds);
        $targetProjectId = $this->resolveProjectIdForTaskCreation($request, $channelIds);

        try {
            app(TaskForms::class)->create($this->authenticatedAdmin(), $taskData, $channelIds, $cityPolicyInput, $targetProjectId);
        } catch (TaskTitleReadinessException $e) {
            $report = $e->getDetails()['title_readiness'] ?? [];

            return back()
                ->withInput()
                ->with('title_readiness_report', app(TaskForms::class)->presentTitleReadiness($report, $this->authenticatedAdmin()))
                ->withErrors($e->getMessage());
        } catch (ApiException $e) {
            return back()->withInput()->withErrors($e->getDetails()['field_errors'] ?? $e->getMessage());
        } catch (Throwable $e) {
            // 保留输入并回显服务层错误，便于在页面直接修正。
            return back()->withInput()->withErrors($e->getMessage());
        }

        return redirect()
            ->route('admin.tasks.index')
            ->with('message', __('admin.task_create.message.created'));
    }

    /**
     * 任务编辑页：与创建页共用同一 Blade 模板。
     */
    public function edit(int $taskId): View|RedirectResponse
    {
        $this->assertCanManageHostedTask($taskId);
        $topicTask = Task::query()->findOrFail($taskId);
        if ($topicTask->content_type === 'topic') {
            return $this->topicForm(request(), $topicTask);
        }
        if ($topicTask->content_type === CitySubsiteSyncTaskService::CONTENT_TYPE) {
            return $this->citySyncForm(request(), $topicTask);
        }

        try {
            $task = $this->taskLifecycleService->getTask($taskId);
        } catch (Throwable $e) {
            return redirect()->route('admin.tasks.index')->withErrors($e->getMessage());
        }

        $taskModel = Task::query()->whereKey($taskId)->firstOrFail();
        $formOptions = app(TaskForms::class)->loadTaskFormOptions($this->authenticatedAdmin(), $taskModel);

        return view('admin.tasks.form', [
            'pageTitle' => __('admin.task_edit.page_title'),
            'activeMenu' => 'tasks',
            'adminSiteName' => AdminWeb::siteName(),
            'formOptions' => $formOptions,
            'hasCategories' => ! empty($formOptions['categories']),
            'categoryCreateUrl' => route('admin.categories.create'),
            'isEdit' => true,
            'taskId' => $taskId,
            'canManageProtectedWorkflows' => auth('admin')->user()?->canManageProtectedWorkflows() === true,
            'citySubsitePolicyData' => $this->deliveryEditor->presentCitySubsitePolicy($taskModel),
            'onlineCitySubsitesCount' => Schema::hasTable('city_subsites')
                ? CitySubsite::query()->onlineOrWarming()->count()
                : 0,
            'taskForm' => [
                'task_name' => (string) ($task['name'] ?? ''),
                'title_library_id' => (string) ($task['title_library_id'] ?? ''),
                'prompt_id' => (string) ($task['prompt_id'] ?? ''),
                'ai_model_id' => (string) ($task['ai_model_id'] ?? ''),
                'author_id' => (string) (($task['author_id'] ?? 0) ?: 0),
                'image_library_id' => (string) (($task['image_library_id'] ?? '') ?: ''),
                'image_count' => (string) ($task['image_count'] ?? 0),
                'knowledge_base_id' => (string) (($task['knowledge_base_id'] ?? '') ?: ''),
                'knowledge_base_ids' => $this->taskKnowledgeBaseIds($taskId, isset($task['knowledge_base_id']) ? (int) $task['knowledge_base_id'] : null),
                'fixed_category_id' => (string) (($task['fixed_category_id'] ?? '') ?: ''),
                'status' => (string) $taskModel->status,
                'article_limit' => (string) ($task['article_limit'] ?? 10),
                'created_count' => (int) ($task['created_count'] ?? 0),
                'draft_limit' => (string) ($task['draft_limit'] ?? 10),
                'publish_interval' => (string) max(1, (int) (($task['publish_interval'] ?? 3600) / 60)),
                'category_mode' => (string) ($task['category_mode'] ?? 'smart'),
                'model_selection_mode' => (string) ($task['model_selection_mode'] ?? 'fixed'),
                'need_review' => (int) ($task['need_review'] ?? 0),
                'ai_quality_enabled' => (bool) ($task['ai_quality_enabled'] ?? false),
                'ai_quality_retrieval_mode' => (string) ($task['ai_quality_retrieval_mode'] ?? ''),
                'ai_quality_timeout_sampling_enabled' => (bool) ($task['ai_quality_timeout_sampling_enabled'] ?? false),
                'ai_quality_auto_optimize_enabled' => (bool) ($task['ai_quality_auto_optimize_enabled'] ?? false),
                'ai_quality_optimization_level' => (string) ($task['ai_quality_optimization_level'] ?? 'excellent_80'),
                'ai_quality_prompt_id' => (string) (($task['ai_quality_prompt_id'] ?? '') ?: ''),
                'ai_quality_model_id' => (string) (($task['ai_quality_model_id'] ?? '') ?: ''),
                'ai_quality_pass_score' => (string) ($task['ai_quality_pass_score'] ?? 85),
                'ai_quality_manual_override_min_score' => (string) ($task['ai_quality_manual_override_min_score'] ?? 70),
                'ai_quality_policy_version' => (int) ($task['ai_quality_policy_version'] ?? 1),
                'ai_quality_config_version' => (int) ($task['ai_quality_config_version'] ?? 1),
                'affected_unpublished_count' => Article::query()->where('task_id', $taskId)->where('status', '!=', 'published')->count(),
                'held_unpublished_count' => Article::query()->where('task_id', $taskId)->where('status', '!=', 'published')
                    ->where(fn ($query) => $query->where('publication_intent', 'hold')->orWhere('review_status', 'rejected'))->count(),
                'is_loop' => (int) ($task['is_loop'] ?? 1),
                'auto_keywords' => (int) ($task['auto_keywords'] ?? 1),
                'auto_description' => (int) ($task['auto_description'] ?? 1),
                'publish_scope' => (string) $taskModel->publish_scope,
                'distribution_strategy' => (string) ($task['distribution_strategy'] ?? TaskDistributionChannelSelector::STRATEGY_BROADCAST),
                'distribution_channel_ids' => $this->taskDistributionChannelIds($taskId),
                'task_revision' => $this->distributionOrchestrator->taskRevision($taskModel),
                'edit_revision' => $this->deliveryEditor->editRevision($taskModel),
            ],
        ]);
    }

    /**
     * 更新任务：与创建流程共享同一套字段校验与映射逻辑。
     */
    public function update(Request $request, int $taskId): RedirectResponse
    {
        $this->assertCanManageHostedTask($taskId);
        $existing = Task::query()->findOrFail($taskId);
        if ($request->filled('content_type') && $request->input('content_type') !== ($existing->content_type ?: 'article')) {
            throw ValidationException::withMessages(['content_type' => '任务类型保持不变，请创建新任务。']);
        }
        if ($existing->content_type === 'topic') {
            return $this->saveTopicTask($request, $existing);
        }
        if ($existing->content_type === CitySubsiteSyncTaskService::CONTENT_TYPE) {
            return $this->saveCitySyncTask($request, $existing);
        }

        if (! Category::query()->exists()) {
            return redirect()
                ->route('admin.categories.create')
                ->withErrors(__('admin.task_create.error.no_categories_configured'));
        }

        $payload = app(TaskForms::class)->validateTaskForm($request);
        $taskData = app(TaskForms::class)->buildTaskPayload($request, $payload, true);
        $channelIds = app(TaskForms::class)->selectedDistributionChannelIds($request);
        $cityPolicyInput = $this->deliveryEditor->extractCitySubsitePolicyInput($request, (string) $taskData['publish_scope']);
        $this->deliveryEditor->validateHostedChannelContract($this->authenticatedAdmin(), $taskData, $channelIds);
        $this->assertChannelsInProjectScope($channelIds);
        $taskRevision = (string) $payload['task_revision'];

        try {
            $this->deliveryEditor->save($this->authenticatedAdmin(), $taskId, $taskData, $channelIds, $taskRevision, $cityPolicyInput, $payload['edit_revision'] ?? null);
        } catch (DistributionTaskRevisionMismatch $e) {
            return redirect()
                ->route('admin.tasks.edit', ['taskId' => $taskId])
                ->withErrors($e->getMessage());
        } catch (TaskTitleReadinessException $e) {
            $report = $e->getDetails()['title_readiness'] ?? [];

            return back()
                ->withInput()
                ->with('title_readiness_report', app(TaskForms::class)->presentTitleReadiness($report, $this->authenticatedAdmin()))
                ->withErrors($e->getMessage());
        } catch (Throwable $e) {
            return back()->withInput()->withErrors($e->getMessage());
        }

        return redirect()
            ->route('admin.tasks.index')
            ->with('message', __('admin.task_edit.message.update_success'));
    }

    /**
     * 任务监控快照接口：返回任务状态与队列面板数据。
     */
    public function healthCheck(Request $request): JsonResponse
    {
        $projectScope = app(ProjectContextResolver::class)->resolveScope($this->authenticatedAdmin(), $request);

        try {
            $overview = $this->taskMonitoringQueryService->buildAdminOverview(
                max(1, $request->integer('page', 1)),
                50,
                $projectScope,
            );

            return response()->json([
                'success' => true,
                'tasks' => app(TaskForms::class)->decorateTaskManageability($this->authenticatedAdmin(), $overview['tasks']),
                'queue_overview' => $overview['queue_overview'],
                'worker_overview' => $overview['worker_overview'],
                'recent_runs' => $overview['recent_runs'],
                'worker_overview_html' => view('admin.tasks.partials.worker-overview', [
                    'workers' => $overview['worker_overview'],
                ])->render(),
                'recent_runs_html' => view('admin.tasks.partials.recent-runs', [
                    'recentJobs' => $overview['recent_runs'],
                ])->render(),
                'pagination' => $overview['pagination'],
                'task_summary' => $overview['task_summary'],
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => __('admin.tasks.message.status_update_failed'),
            ], 500);
        }
    }

    /**
     * 兼容旧接口：批量启动/停止单任务。
     */
    public function batchAction(Request $request): JsonResponse
    {
        // 批量接口仅允许 start/stop 两个动作，避免无效写入。
        $payload = $request->validate([
            'task_id' => ['required', 'integer', 'min:1'],
            'action' => ['required', 'string', 'in:start,stop'],
        ]);
        $this->assertCanManageHostedTask((int) $payload['task_id']);

        try {
            $taskId = (int) $payload['task_id'];
            $actor = $this->authenticatedAdmin();
            $result = match (true) {
                $payload['action'] === 'stop' => $this->taskLifecycleService->stopTask($taskId, $this->canManageHostedTask()),
                AccountSession::permitted($actor) => app(AccountTaskOperations::class)->startFromWeb($actor, $taskId),
                default => $this->taskLifecycleService->startTask($taskId, true, $this->canManageHostedTask(), $actor),
            };

            return response()->json([
                'success' => true,
                'message' => 'ok',
                'data' => $result,
            ]);
        } catch (TaskTitleReadinessException $e) {
            $details = $e->getDetails();
            if (is_array($details['title_readiness'] ?? null)) {
                $details['title_readiness'] = app(TaskForms::class)->presentTitleReadiness($details['title_readiness'], $this->authenticatedAdmin());
            }

            return response()->json([
                'success' => false,
                'error' => $e->getErrorCode(),
                'message' => $e->getMessage(),
                'details' => $details,
            ], 409);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => __('admin.tasks.message.status_update_failed'),
            ], 422);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadTasks(): array
    {
        return $this->taskMonitoringQueryService->buildTaskSnapshot();
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: array<string,int>, 2: list<array<string,mixed>>}
     */
    private function loadRuntimePanels(): array
    {
        $overview = $this->taskMonitoringQueryService->buildAdminOverview();

        return [
            $overview['worker_overview'],
            $overview['queue_overview'],
            $overview['recent_runs'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function taskI18n(): array
    {
        // 将页面所需文案统一下发给前端脚本，避免 JS 内硬编码文本。
        return [
            'stopBatch' => __('admin.tasks.action.stop_batch'),
            'startBatch' => __('admin.tasks.action.start_batch'),
            'createdOfLimitLabel' => __('admin.tasks.label.created_of_limit', ['created' => '__CREATED__', 'limit' => '__LIMIT__']),
            'draftArticlesLabel' => __('admin.tasks.label.draft_articles', ['count' => '__COUNT__']),
            'createdArticlesLabel' => __('admin.tasks.label.created_articles', ['count' => '__COUNT__']),
            'publishedArticlesLabel' => __('admin.tasks.label.published_articles', ['count' => '__COUNT__']),
            'loopTimesLabel' => __('admin.tasks.label.loop_times', ['count' => '__COUNT__']),
            'secondsSuffix' => __('admin.common.seconds'),
            'minutesSuffix' => __('admin.common.minutes'),
            'hoursSuffix' => __('admin.common.hours'),
            'daysSuffix' => __('admin.common.days'),
            'completed' => __('admin.tasks.status.completed'),
            'waiting' => __('admin.tasks.status.waiting'),
            'waitingPublish' => __('admin.tasks.status.waiting_publish'),
            'draftPoolFull' => __('admin.tasks.status.draft_pool_full'),
            'limitReached' => __('admin.tasks.status.limit_reached'),
            'topicLimitReached' => __('ai-task.topic_runtime.limit_reached'),
            'queued' => __('admin.tasks.status.pending'),
            'running' => __('admin.tasks.status.running'),
            'nextRunAt' => __('admin.tasks.label.next_run_at', ['time' => '__TIME__']),
            'publishIntervalMinutes' => __('admin.tasks.label.publish_interval_minutes', ['count' => '__COUNT__']),
            'publishScopeDraftOnly' => __('admin.tasks.label.publish_scope_draft_only'),
            'retryingWithAttempts' => __('admin.tasks.label.retrying_with_attempts', ['current' => '__CURRENT__', 'max' => '__MAX__']),
            'pendingRunning' => __('admin.tasks.label.pending_running', ['pending' => '__PENDING__', 'running' => '__RUNNING__']),
            'estimated' => __('admin.tasks.label.estimated', ['time' => '__TIME__']),
            'latestReason' => __('admin.tasks.label.latest_reason', ['message' => '__MESSAGE__']),
            'emptyContent' => __('admin.tasks.failure.empty_content'),
            'emptyContentDetail' => __('admin.tasks.failure.empty_content_detail'),
            'contentTooShort' => __('admin.tasks.failure.content_too_short'),
            'contentTooShortDetail' => __('admin.tasks.failure.content_too_short_detail'),
            'titleExhausted' => __('admin.tasks.failure.title_exhausted'),
            'titleExhaustedDetail' => __('admin.tasks.failure.title_exhausted_detail'),
            'taskPaused' => __('admin.tasks.failure.paused'),
            'taskPausedDetail' => __('admin.tasks.failure.paused_detail'),
            'modelTimeout' => __('admin.tasks.failure.model_timeout'),
            'modelTimeoutDetail' => __('admin.tasks.failure.model_timeout_detail', ['seconds' => '__SECONDS__']),
            'recentFailed' => __('admin.tasks.failure.recent_failed'),
            'syncFailed' => __('admin.tasks.message.status_update_failed'),
            'confirmStart' => __('admin.tasks.confirm.start', ['name' => '__NAME__']),
            'confirmStop' => __('admin.tasks.confirm.stop', ['name' => '__NAME__']),
            'starting' => __('admin.tasks.action.starting'),
            'stopping' => __('admin.tasks.action.stopping'),
            'startFailed' => __('admin.tasks.message.start_failed', ['message' => '__MESSAGE__']),
            'stopFailed' => __('admin.tasks.message.stop_failed', ['message' => '__MESSAGE__']),
            'requestFailed' => __('admin.tasks.message.request_failed', ['message' => '__MESSAGE__']),
            'taskQueued' => __('admin.tasks.message.task_queued', ['name' => '__NAME__']),
            'taskStopped' => __('admin.tasks.message.task_stopped', ['name' => '__NAME__']),
            'enabledStatus' => __('admin.tasks.status.enabled'),
            'disabledStatus' => __('admin.tasks.status.disabled'),
            'noRunnable' => __('admin.tasks.message.no_runnable'),
            'confirmRunAll' => __('admin.tasks.confirm.run_all'),
            'bulkSubmitted' => __('admin.tasks.message.bulk_submitted', ['success' => '__SUCCESS__', 'total' => '__TOTAL__']),
            'bulkSubmittedPartial' => __('admin.tasks.message.bulk_submitted_partial', ['success' => '__SUCCESS__', 'total' => '__TOTAL__']),
            'activating' => __('admin.tasks.action.activating'),
            'pausing' => __('admin.tasks.action.pausing'),
            'confirmActivate' => __('admin.tasks.confirm.activate'),
            'confirmPause' => __('admin.tasks.confirm.pause'),
        ];
    }

    /**
     * @return array{
     *     titleLibraries: list<array{id:int,name:string}>,
     *     prompts: list<array{id:int,name:string}>,
     *     aiModels: list<array{id:int,name:string,disabled?:bool,current_inaccessible?:bool,current_inaccessible_for?:list<string>}>,
     *     imageLibraries: list<array{id:int,name:string,count:int}>,
     *     knowledgeBases: list<array{id:int,name:string}>,
     *     authors: list<array{id:int,name:string}>,
     *     categories: list<array{id:int,name:string}>,
     *     distributionChannels: list<array{id:int,name:string,domain:string}>
     * }
     */
    private function topicForm(Request $request, ?Task $task = null): View
    {
        $site = TopicAdminContext::site($request, $task?->target_site_key);
        $batchKey = $request->input('fromBatch', old('batch_snapshot_key'));
        $batchTransfer = null;
        $batchTransferError = null;
        if (! $task && is_string($batchKey)) {
            $snapshot = $request->session()->get('topic_batch_transfer.'.$batchKey);
            if (is_array($snapshot)) {
                abort_unless((int) ($snapshot['owner_admin_id'] ?? 0) === (int) $this->authenticatedAdmin()->id && ($snapshot['site'] ?? null) === $site, 404);
                if (now()->lessThan(Carbon::parse($snapshot['expires_at'])) && ! empty($snapshot['rows'])) {
                    $batchTransfer = $snapshot + ['key' => $batchKey];
                }
            }
            if (! $batchTransfer) {
                $batchTransferError = '批量输入已过期或没有有效标题，请返回批量新建重新检查。';
            }
        }
        $formOptions = app(TaskForms::class)->loadTaskFormOptions($this->authenticatedAdmin(), $task);
        $boundTopics = Topic::query()->where('site_key', $site)->orderBy('title')->get(['id', 'title']);
        $fromTopic = $request->integer('fromTopic');
        if ($fromTopic) {
            abort_unless($boundTopics->contains('id', $fromTopic), 404);
        }

        return view('admin.tasks.topic', [
            'pageTitle' => $task ? '编辑专题任务' : '创建专题任务', 'activeMenu' => 'tasks', 'adminSiteName' => AdminWeb::siteName(),
            'formOptions' => $formOptions, 'task' => $task, 'topicProgress' => $task ? app(TopicTaskProgress::class)->forTasks([(int) $task->id])[$task->id] : [], 'sites' => TopicAdminContext::sites(), 'site' => $site,
            'boundTopics' => $boundTopics, 'fromTopic' => $fromTopic, 'batchTransfer' => $batchTransfer, 'batchTransferError' => $batchTransferError, 'requestKey' => (string) Str::uuid(),
        ]);
    }

    private function saveTopicTask(Request $request, ?Task $task = null): RedirectResponse
    {
        $data = app(TaskForms::class)->topic($request, $task);
        $actor = $this->authenticatedAdmin();
        if ($task) {
            app(TopicTaskService::class)->save($data, $actor, $task);
        } else {
            $snapshot = null;
            if (! empty($data['batch_snapshot_key'])) {
                $snapshot = $request->session()->get('topic_batch_transfer.'.$data['batch_snapshot_key']);
                if (! is_array($snapshot) || empty($snapshot['rows']) || now()->greaterThanOrEqualTo(Carbon::parse($snapshot['expires_at'] ?? '1970-01-01'))) {
                    throw ValidationException::withMessages(['batch_snapshot_key' => '批量标题已过期，请返回批量新建重新检查后保存。']);
                }
                abort_unless((int) ($snapshot['owner_admin_id'] ?? 0) === (int) $actor->id && ($snapshot['site'] ?? null) === $data['target_site_key'], 404);
            }
            $key = $data['request_key'] ?? (string) Str::uuid();
            $payload = array_diff_key($data, ['request_key' => true]);
            if ($request->filled('project_id')) {
                $payload['project_id'] = $request->integer('project_id');
            }
            $operationRequest = Request::create($request->url(), 'POST', $payload);
            $operationRequest->headers->set('X-Idempotency-Key', $key);
            IdempotencyService::executeJson($operationRequest, 'admin.topic_tasks.create:'.$actor->id, function () use ($payload, $actor, $snapshot): JsonResponse {
                $input = $payload;
                if ($snapshot) {
                    $input = app(TaskForms::class)->attachBatchTitles($input, $snapshot);
                }
                $created = app(TopicTaskService::class)->save($input, $actor, projectId: $payload['project_id'] ?? null);

                return response()->json(['task_id' => $created->id], 201);
            }, fingerprintContext: ['actor_id' => (int) $actor->id, 'batch_snapshot' => $snapshot]);
        }

        return redirect()->route('admin.tasks.index')->with('message', '专题任务已保存。')->with('topic_task_saved', true);
    }

    private function citySyncForm(Request $request, ?Task $task = null): View
    {
        $admin = $this->authenticatedAdmin();
        app(CitySubsiteSyncTaskService::class)->authorize($admin);
        $categories = Category::query()->orderBy('sort_order')->orderBy('id')->get(['id', 'name']);
        $sourceTaskQuery = Task::query();
        app(ProjectScopedQueryService::class)->applyTasksScope(
            $sourceTaskQuery,
            app(ProjectContextResolver::class)->fullAuthorizedScope($admin),
        );
        $sourceTasks = $sourceTaskQuery
            ->where(fn ($q) => $q->whereNull('content_type')->orWhere('content_type', 'article'))
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'name']);

        return view('admin.tasks.city-sync', [
            'pageTitle' => $task ? '编辑分站内容同步任务' : '创建分站内容同步任务',
            'activeMenu' => 'tasks',
            'adminSiteName' => AdminWeb::siteName(),
            'task' => $task,
            'categories' => $categories,
            'sourceTasks' => $sourceTasks,
            'policyData' => $this->deliveryEditor->presentCitySubsitePolicy($task),
            'onlineCitySubsitesCount' => Schema::hasTable('city_subsites')
                ? CitySubsite::query()->onlineOrWarming()->count()
                : 0,
        ]);
    }

    private function saveCitySyncTask(Request $request, ?Task $task = null): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'status' => ['required', 'in:active,paused'],
            'publish_interval_minutes' => ['required', 'integer', 'min:1', 'max:43200'],
            'article_limit' => ['required', 'integer', 'min:1', 'max:100000'],
            'batch_size' => ['required', 'integer', 'min:1', 'max:50'],
            'is_loop' => ['nullable', 'boolean'],
            'skip_already_synced' => ['nullable', 'boolean'],
            'source_category_ids' => ['nullable', 'array'],
            'source_category_ids.*' => ['integer', 'exists:categories,id'],
            'source_task_ids' => ['nullable', 'array'],
            'source_task_ids.*' => ['integer', 'exists:tasks,id'],
            'city_scope_mode' => ['required', 'in:all_online,by_level,selected_regions'],
            'city_allowed_levels' => ['nullable', 'array'],
            'city_allowed_levels.*' => ['integer', 'in:2,3'],
            'city_routing_strategy' => ['required', 'in:random_balanced,random,round_robin,city_matched,broadcast_selected'],
            'city_targets_per_article' => ['required', 'integer', 'min:1', 'max:50'],
            'city_localization_mode' => ['required', 'in:as_is,title_template,ai_localize'],
            'city_title_template' => ['nullable', 'string', 'max:255'],
            'city_daily_limit_per_subsite' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'city_region_adcodes' => ['nullable', 'array'],
            'city_region_adcodes.*' => ['string', 'max:12'],
        ]);

        $validated['is_loop'] = $request->boolean('is_loop');
        $validated['skip_already_synced'] = $request->boolean('skip_already_synced');

        app(CitySubsiteSyncTaskService::class)->save($validated, $this->authenticatedAdmin(), $task);

        return redirect()
            ->route('admin.tasks.index')
            ->with('message', $task ? '分站内容同步任务已更新。' : '分站内容同步任务已创建。');
    }

    private function assertCanManageHostedTask(int $taskId): void
    {
        $this->assertTaskInProjectScope($taskId);

        $this->deliveryEditor->assertManageable($this->authenticatedAdmin(), $taskId);
    }

    /**
     * @param  list<int>  $channelIds
     */
    private function assertChannelsInProjectScope(array $channelIds): void
    {
        if ($channelIds === []) {
            return;
        }

        $admin = $this->authenticatedAdmin();
        if (! $admin->usesAssignedProjectScope()) {
            return;
        }

        $allowedChannelIds = app(ProjectContextResolver::class)->fullAuthorizedScope($admin)->distributionChannelIds;
        if (array_diff($channelIds, $allowedChannelIds) !== []) {
            abort(403, 'Forbidden');
        }
    }

    private function assertTaskInProjectScope(int $taskId, bool $trashed = false): void
    {
        $admin = auth('admin')->user();
        if (! $admin instanceof Admin || ! $admin->usesAssignedProjectScope()) {
            return;
        }

        $baseQuery = $trashed ? Task::onlyTrashed() : Task::query();
        if (! (clone $baseQuery)->whereKey($taskId)->exists()) {
            return;
        }

        $scope = app(ProjectContextResolver::class)->fullAuthorizedScope($admin);
        $scopedQuery = $trashed ? Task::onlyTrashed() : Task::query();
        app(ProjectScopedQueryService::class)->applyTasksScope($scopedQuery, $scope, 'tasks');
        abort_unless($scopedQuery->whereKey($taskId)->exists(), 403, 'Forbidden');
    }

    /**
     * @param  list<int>  $channelIds
     */
    private function resolveProjectIdForTaskCreation(Request $request, array $channelIds): ?int
    {
        $admin = $this->authenticatedAdmin();
        $resolver = app(ProjectContextResolver::class);
        if (! $resolver->tablesReady()) {
            return null;
        }

        $requestedProjectId = (int) $request->input('project_id', 0);
        if ($requestedProjectId > 0) {
            abort_unless($resolver->canAccessProject($admin, $requestedProjectId), 403, 'Forbidden');

            return $requestedProjectId;
        }

        if ($channelIds !== [] && Schema::hasTable('project_site_bindings')) {
            $boundProjectId = DB::table('project_site_bindings')
                ->whereIn('distribution_channel_id', $channelIds)
                ->value('project_id');
            if ($boundProjectId) {
                $boundId = (int) $boundProjectId;
                if (! $admin->usesAssignedProjectScope() || $resolver->canAccessProject($admin, $boundId)) {
                    return $boundId;
                }
            }
        }

        $scope = $resolver->resolveScope($admin, $request, rememberInSession: false);
        if ($admin->usesAssignedProjectScope()) {
            abort_if($scope->isEmpty, 403, 'Forbidden');
        }

        if ($scope->selectedProject instanceof Project) {
            return (int) $scope->selectedProject->id;
        }

        if ($scope->projectIds !== []) {
            return (int) $scope->projectIds[0];
        }

        $defaultId = Project::query()->where('is_default', true)->value('id');

        return $defaultId ? (int) $defaultId : null;
    }

    private function canManageHostedTask(): bool
    {
        return auth('admin')->user()?->isSuperAdmin() === true;
    }

    private function authenticatedAdmin(): Admin
    {
        $admin = auth('admin')->user();
        abort_unless($admin instanceof Admin, 401);

        return $admin;
    }

    /**
     * @return list<int>
     */
    private function taskDistributionChannelIds(int $taskId): array
    {
        $task = Task::query()->whereKey($taskId)->first();
        if (! $task) {
            return [];
        }

        return $task->distributionChannels()
            ->pluck('distribution_channels.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @return list<int>
     */
    private function taskKnowledgeBaseIds(int $taskId, ?int $legacyKnowledgeBaseId = null): array
    {
        if (Schema::hasTable('task_knowledge_bases')) {
            $ids = Task::query()
                ->whereKey($taskId)
                ->first()
                ?->knowledgeBases()
                ->pluck('knowledge_bases.id')
                ->map(static fn ($id): int => (int) $id)
                ->all() ?? [];

            if (! empty($ids)) {
                return $ids;
            }
        }

        return $legacyKnowledgeBaseId && $legacyKnowledgeBaseId > 0
            ? [$legacyKnowledgeBaseId]
            : [];
    }
}
