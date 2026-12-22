<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AiModelAccessException;
use App\Exceptions\ApiException;
use App\Http\Requests\Api\ArticleAiOptimizationActionRequest;
use App\Http\Requests\Api\StartArticleAiOptimizationRequest;
use App\Http\Requests\Api\UpdateArticleRequest;
use App\Models\Admin;
use App\Models\AiModel;
use App\Models\Article;
use App\Models\ArticleAiOptimizationRun;
use App\Models\Task;
use App\Services\Admin\AdminAiModelAccessResolver;
use App\Services\Api\ApiTokenService;
use App\Services\Api\IdempotencyService;
use App\Services\GeoFlow\AiQualityAuditService;
use App\Services\GeoFlow\ArticleAiOptimizationCoordinator;
use App\Services\GeoFlow\ArticleAiOptimizationException;
use App\Services\GeoFlow\ArticleGeoFlowService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * API v1 文章（articles）管理：列表、创建、详情、更新、审核、发布、软删除。
 *
 * 读：articles:read；写：articles:write；审核/发布：articles:publish。
 * 部分写操作支持幂等键，与遗留路由键一致。
 */
class ArticleController extends BaseApiController
{
    /**
     * 分页列表，支持多维筛选。
     *
     * 查询参数：page、per_page、task_id、status、review_status、author_id、search（标题/正文模糊）。
     */
    public function index(Request $request, ArticleGeoFlowService $articles): JsonResponse
    {
        $taskId = $request->integer('task_id', 0);
        $authorId = $request->integer('author_id', 0);

        $filters = [];
        if ($taskId > 0) {
            $filters['task_id'] = $taskId;
        }
        if ($authorId > 0) {
            $filters['author_id'] = $authorId;
        }
        $status = $request->query('status');
        if (is_string($status) && trim($status) !== '') {
            $filters['status'] = trim($status);
        }
        $reviewStatus = $request->query('review_status');
        if (is_string($reviewStatus) && trim($reviewStatus) !== '') {
            $filters['review_status'] = trim($reviewStatus);
        }
        $aiQualityStatus = $request->query('ai_quality_status');
        if (is_string($aiQualityStatus) && trim($aiQualityStatus) !== '') {
            $filters['ai_quality_status'] = trim($aiQualityStatus);
        }
        $search = $request->query('search');
        if (is_string($search) && trim($search) !== '') {
            $filters['search'] = trim($search);
        }

        return $this->success($request, $articles->listArticles(
            $request->integer('page', 1),
            $request->integer('per_page', 20),
            $filters
        ));
    }

    /**
     * 创建文章；成功 HTTP 201。幂等键：POST /articles。
     */
    public function store(Request $request, ArticleGeoFlowService $articles, ApiTokenService $tokens): JsonResponse
    {
        $body = $request->all();
        $requestsPublication = in_array(trim((string) ($body['status'] ?? 'draft')), ['published', 'private'], true)
            || in_array(trim((string) ($body['review_status'] ?? 'pending')), ['approved', 'auto_approved'], true)
            || trim((string) ($body['risk_override_reason'] ?? '')) !== '';
        if ($requestsPublication && ! $tokens->tokenHasScope($this->auth($request)->token, 'articles:publish')) {
            throw new ApiException('forbidden', '当前 Token 没有发布或风险放行权限', 403, [
                'required_scope' => 'articles:publish',
            ]);
        }

        return IdempotencyService::executeJson($request, 'POST /articles', function () use ($request, $articles): JsonResponse {
            try {
                return $this->success($request, $articles->createArticle(
                    $request->all(),
                    $this->auth($request)->auditAdminId
                ), 201);
            } catch (ApiException $exception) {
                return $this->riskBlockedResponse($request, $exception);
            }
        });
    }

    /**
     * 单篇详情（含关联任务名、作者名、分类名与配图列表）。
     */
    public function show(Request $request, int $article, ArticleGeoFlowService $articles): JsonResponse
    {
        return $this->success($request, $articles->getArticle($article));
    }

    /**
     * 返回轻量 AI 质检进度，不包含文章正文、证据正文或供应商错误。
     */
    public function aiQualityStatus(Request $request, int $article, ArticleGeoFlowService $articles): JsonResponse
    {
        return $this->success($request, $articles->getAiQualityStatus($article));
    }

    /**
     * 部分更新文章。幂等键：PATCH /articles/{id}。
     */
    public function update(
        UpdateArticleRequest $request,
        int $article,
        ArticleGeoFlowService $articles,
        ApiTokenService $tokens,
        AiQualityAuditService $audit,
    ): JsonResponse {
        $this->requestedWorkflowVersion($request);
        $qualityConfigurationFields = [
            'ai_quality_retrieval_mode_override',
            'ai_quality_knowledge_base_ids',
        ];
        $hasQualityConfiguration = collect($qualityConfigurationFields)
            ->contains(static fn (string $field): bool => $request->exists($field));
        $hasProtectedQualityPolicyChange = $hasQualityConfiguration || $request->exists('task_id');
        $auth = $this->auth($request);
        $canUpdatePublished = $tokens->tokenHasScope($auth->token, 'articles:publish');
        if ($hasProtectedQualityPolicyChange && ! $canUpdatePublished) {
            $audit->record('article_quality_configuration_authorization_denied', [
                'article_id' => $article,
                'admin_id' => $auth->auditAdminId,
                'api_token_id' => (int) ($auth->token['id'] ?? 0) ?: null,
                'authorization_result' => 'denied',
                'reason_code' => 'articles_publish_scope_required',
            ]);

            throw new ApiException('forbidden', '当前 Token 没有修改 AI 质检配置的权限', 403, [
                'required_scope' => 'articles:publish',
            ]);
        }

        try {
            return IdempotencyService::executeJson($request, 'PATCH /articles/{id}', function () use (
                $request,
                $article,
                $articles,
                $auth,
                $canUpdatePublished,
                $hasQualityConfiguration,
                $hasProtectedQualityPolicyChange,
                $qualityConfigurationFields,
            ): JsonResponse {
                $result = DB::transaction(function () use (
                    $request,
                    $article,
                    $articles,
                    $auth,
                    $canUpdatePublished,
                    $hasQualityConfiguration,
                    $hasProtectedQualityPolicyChange,
                    $qualityConfigurationFields,
                ): array {
                    $expectedWorkflowVersion = $this->requestedWorkflowVersion($request);
                    if ($expectedWorkflowVersion !== null) {
                        $taskId = Article::query()->whereKey($article)->value('task_id');
                        Task::withTrashed()->whereKey(array_filter([$taskId, $request->input('task_id')]))->orderBy('id')->lockForUpdate()->get(['id']);
                        $currentArticle = Article::query()->whereKey($article)->lockForUpdate()->firstOrFail();
                        if ((int) $currentArticle->workflow_version !== $expectedWorkflowVersion) {
                            throw new ApiException('workflow_version_conflict', __('article_workflow.reason.workflow_version_conflict'), 409);
                        }
                    }
                    $configurationVersion = null;
                    if ($hasProtectedQualityPolicyChange) {
                        $expectedVersion = $this->requestedConfigurationVersion($request);
                        Task::withTrashed()->whereKey(array_filter([Article::query()->whereKey($article)->value('task_id'), $request->input('task_id')]))
                            ->orderBy('id')->lockForUpdate()->get(['id']);
                        $lockedArticle = Article::query()
                            ->whereKey($article)
                            ->lockForUpdate()
                            ->first();
                        $articles->assertAiQualityConfigurationVersion($lockedArticle ?? $article, $expectedVersion);
                        $articles->assertCanManageArticleQualityPolicy(
                            $lockedArticle ?? $article,
                            $auth->auditAdminId,
                            $request->input('task_id'),
                            $request->exists('task_id'),
                        );
                        $configurationVersion = $expectedVersion;
                    }

                    $articleFields = Arr::except($request->all(), [...$qualityConfigurationFields, 'config_version', 'workflow_version']);
                    if ($articleFields !== []) {
                        $articles->updateArticle(
                            $article,
                            $articleFields + ($expectedWorkflowVersion !== null ? ['workflow_version' => $expectedWorkflowVersion] : []),
                            $auth->auditAdminId,
                            canUpdatePublished: $canUpdatePublished,
                        );
                    }

                    if ($hasQualityConfiguration) {
                        $configurationVersion = max(1, (int) Article::query()
                            ->whereKey($article)
                            ->value('ai_quality_policy_version'));

                        return $articles->updateAiQualityConfiguration(
                            articleId: $article,
                            requestedMode: $request->exists('ai_quality_retrieval_mode_override')
                                ? $request->input('ai_quality_retrieval_mode_override')
                                : null,
                            modeProvided: $request->exists('ai_quality_retrieval_mode_override'),
                            knowledgeBaseIds: $request->exists('ai_quality_knowledge_base_ids')
                                ? (array) $request->input('ai_quality_knowledge_base_ids', [])
                                : null,
                            expectedVersion: $configurationVersion,
                            auditAdminId: $auth->auditAdminId,
                            apiTokenId: (int) ($auth->token['id'] ?? 0),
                        );
                    }

                    if ($articleFields === []) {
                        throw new ApiException('validation_failed', '没有可更新的字段', 422);
                    }

                    return $articles->getArticle($article);
                });

                return $this->success($request, $result);
            });
        } catch (ApiException $exception) {
            if ($exception->getErrorCode() === 'forbidden' && $hasProtectedQualityPolicyChange) {
                $audit->record('article_quality_configuration_authorization_denied', [
                    'article_id' => $article,
                    'admin_id' => $auth->auditAdminId,
                    'api_token_id' => (int) ($auth->token['id'] ?? 0) ?: null,
                    'authorization_result' => 'denied',
                    'reason_code' => (string) ($exception->getDetails()['reason_code'] ?? 'quality_policy_permission_required'),
                ]);
            }

            throw $exception;
        }
    }

    /**
     * 记录人工审核结果并保留发布安排；已有立即发布请求在其余门禁通过后继续执行。
     * 请求体：review_status、review_note、workflow_version。
     *
     * audit 管理员 ID 来自 Token 解析的 auditAdminId。幂等键：POST /articles/{id}/review。
     */
    public function review(Request $request, int $article, ArticleGeoFlowService $articles): JsonResponse
    {
        $body = $request->all();
        $expectedVersion = $this->requestedWorkflowVersion($request);

        return IdempotencyService::executeJson($request, 'POST /articles/{id}/review', function () use ($request, $article, $articles, $body, $expectedVersion): JsonResponse {
            try {
                return $this->success($request, $articles->reviewArticle(
                    $article,
                    trim((string) ($body['review_status'] ?? '')),
                    trim((string) ($body['review_note'] ?? '')),
                    trim((string) ($body['risk_override_reason'] ?? '')),
                    $this->auth($request)->auditAdminId,
                    $expectedVersion,
                ));
            } catch (ApiException $exception) {
                return $this->riskBlockedResponse($request, $exception);
            }
        });
    }

    /**
     * 在审核已通过的前提下将文章置为发布状态。幂等键：POST /articles/{id}/publish。
     */
    public function publish(Request $request, int $article, ArticleGeoFlowService $articles): JsonResponse
    {
        $expectedVersion = $this->requestedWorkflowVersion($request);
        $validated = $request->validate(['risk_override_reason' => ['nullable', 'string', 'max:1000']]);
        $riskOverrideReason = $validated['risk_override_reason'] ?? null;

        return IdempotencyService::executeJson($request, 'POST /articles/{id}/publish', function () use ($request, $article, $articles, $expectedVersion, $riskOverrideReason): JsonResponse {
            try {
                return $this->success($request, $articles->publishArticle(
                    $article,
                    $this->auth($request)->auditAdminId,
                    $expectedVersion,
                    $riskOverrideReason,
                ));
            } catch (ApiException $exception) {
                return $this->riskBlockedResponse($request, $exception);
            }
        });
    }

    public function schedule(Request $request, int $article, ArticleGeoFlowService $articles): JsonResponse
    {
        $expectedVersion = $this->requestedWorkflowVersion($request);

        return IdempotencyService::executeJson($request, 'POST /articles/{id}/schedule', fn (): JsonResponse => $this->success(
            $request, $articles->scheduleArticle($article, $this->auth($request)->auditAdminId, $expectedVersion),
        ));
    }

    public function hold(Request $request, int $article, ArticleGeoFlowService $articles): JsonResponse
    {
        $validated = $request->validate(['status' => ['required', 'in:draft,private']]);
        $expectedVersion = $this->requestedWorkflowVersion($request);

        return IdempotencyService::executeJson($request, 'POST /articles/{id}/hold', fn (): JsonResponse => $this->success(
            $request, $articles->holdArticle($article, $validated['status'], $this->auth($request)->auditAdminId, $expectedVersion),
        ));
    }

    private function requestedWorkflowVersion(Request $request): ?int
    {
        $validated = $request->validate(['workflow_version' => ['sometimes', 'integer', 'min:0']]);

        return isset($validated['workflow_version']) ? (int) $validated['workflow_version'] : null;
    }

    /**
     * 按最新文章、知识库、提示词、模型和规则重新执行 AI 质检。
     */
    public function recheckAiQuality(Request $request, int $article, ArticleGeoFlowService $articles): JsonResponse
    {
        $auth = $this->auth($request);
        $expectedVersion = $this->requestedConfigurationVersion($request);

        return IdempotencyService::executeJson(
            $request,
            'POST /articles/{id}/ai-quality/recheck',
            function () use ($request, $article, $articles, $auth, $expectedVersion): JsonResponse {
                return $this->success($request, $articles->recheckAiQuality(
                    $article,
                    $auth->auditAdminId,
                    (int) ($auth->token['id'] ?? 0),
                    $expectedVersion,
                ));
            },
            fingerprintContext: fn (): array => $articles->aiQualityIdempotencyContext(
                $article,
                $auth->auditAdminId,
            ),
        );
    }

    private function requestedConfigurationVersion(Request $request): int
    {
        $value = $request->input('config_version');
        if ($value === null) {
            $ifMatch = trim((string) $request->header('If-Match', ''));
            if (preg_match('/\A(?:W\/)?"?(\d+)"?\z/', $ifMatch, $matches) === 1) {
                $value = $matches[1];
            }
        }
        if (! is_numeric($value) || (int) $value < 1) {
            throw new ApiException(
                'article_ai_quality_config_version_required',
                '请提供当前 AI 质检配置版本',
                409,
                ['required_field' => 'config_version'],
            );
        }

        return (int) $value;
    }

    /**
     * 对达到人工审核最低分的 needs_review 结果记录依据并放行。
     */
    public function overrideAiQuality(
        Request $request,
        int $article,
        ArticleGeoFlowService $articles,
        AiQualityAuditService $audit,
    ): JsonResponse {
        $auth = $this->auth($request);
        try {
            return IdempotencyService::executeJson(
                $request,
                'POST /articles/{id}/ai-quality/override',
                fn (): JsonResponse => $this->success($request, $articles->overrideAiQuality(
                    $article,
                    trim((string) $request->input('reason', '')),
                    $auth->auditAdminId,
                    (int) ($auth->token['id'] ?? 0),
                    $this->elevatedQualityRelease($request),
                    $request->boolean('publish'),
                    $request->filled('workflow_version') ? $request->integer('workflow_version') : null,
                    $request->filled('check_id') ? $request->integer('check_id') : null,
                )),
                fingerprintContext: fn (): array => $articles->aiQualityIdempotencyContext(
                    $article,
                    $auth->auditAdminId,
                ),
            );
        } catch (ApiException $exception) {
            if ($exception->getErrorCode() === 'forbidden') {
                $audit->record('article_quality_decision_authorization_denied', [
                    'article_id' => $article,
                    'admin_id' => $auth->auditAdminId,
                    'api_token_id' => (int) ($auth->token['id'] ?? 0) ?: null,
                    'authorization_result' => 'denied',
                    'reason_code' => (string) ($exception->getDetails()['reason_code'] ?? 'quality_decision_permission_required'),
                ]);
            }

            throw $exception;
        }
    }

    /** 更高权限放行必须同时明确确认风险，避免自动化脚本误用。 */
    private function elevatedQualityRelease(Request $request): bool
    {
        if (! $request->boolean('elevated')) {
            return false;
        }
        if (! $request->boolean('acknowledge_risk')) {
            throw new ApiException('validation_failed', __('article_quality_flow.errors.acknowledge_required'), 422, [
                'field_errors' => ['acknowledge_risk' => __('article_quality_flow.errors.acknowledge_required')],
            ]);
        }

        return true;
    }

    public function startAiOptimization(
        StartArticleAiOptimizationRequest $request,
        int $article,
        ArticleAiOptimizationCoordinator $coordinator,
        AdminAiModelAccessResolver $modelAccessResolver,
    ): JsonResponse {
        return IdempotencyService::executeJson($request, 'POST /articles/{id}/ai-quality/optimization', function () use ($request, $article, $coordinator, $modelAccessResolver): JsonResponse {
            $modelArticle = Article::query()->with('task.aiModel')->find($article);
            if (! $modelArticle) {
                throw new ApiException('article_not_found', '文章不存在', 404);
            }
            $model = $request->integer('optimization_model_id') > 0
                ? AiModel::query()->find($request->integer('optimization_model_id'))
                : $modelArticle->task?->aiModel;
            if (! $model instanceof AiModel) {
                throw new ApiException('article_ai_optimization_model_required', '请选择有效的内容模型', 422);
            }
            $actor = Admin::query()->find($this->auth($request)->auditAdminId);
            if (! $actor instanceof Admin) {
                throw new ApiException('unauthorized', '未认证', 401);
            }
            try {
                $modelAccessResolver->assertUsable($actor, $model);
            } catch (AiModelAccessException $exception) {
                $status = $exception->getErrorCode() === AiModelAccessException::AI_MODEL_NOT_ACCESSIBLE
                    ? 404
                    : 409;

                throw new ApiException($exception->getErrorCode(), '选择的 AI 模型当前不可用', $status);
            }
            try {
                $coordinator->start(
                    $modelArticle,
                    (string) $request->validated('strategy'),
                    $model,
                    ArticleAiOptimizationRun::TRIGGER_API_MANUAL,
                    $this->auth($request)->auditAdminId,
                );
            } catch (ArticleAiOptimizationException $exception) {
                throw $this->optimizationException($exception);
            }

            return $this->success($request, (array) $coordinator->statusForArticle($article), 202);
        });
    }

    public function aiOptimizationCandidate(
        Request $request,
        int $article,
        int $run,
        ArticleAiOptimizationCoordinator $coordinator,
    ): JsonResponse {
        $this->assertOwnedOptimizationRun($article, $run);
        try {
            return $this->success($request, $coordinator->candidate($run));
        } catch (ArticleAiOptimizationException $exception) {
            throw $this->optimizationException($exception);
        }
    }

    public function latestAiOptimizationCandidate(
        Request $request,
        int $article,
        ArticleAiOptimizationCoordinator $coordinator,
    ): JsonResponse {
        $run = ArticleAiOptimizationRun::query()
            ->where('article_id', $article)
            ->whereNotNull('best_check_id')
            ->latest('id')
            ->first();
        if (! $run) {
            throw new ApiException('article_ai_optimization_not_found', 'AI 优化候选不存在', 404);
        }
        try {
            return $this->success($request, $coordinator->candidate((int) $run->id));
        } catch (ArticleAiOptimizationException $exception) {
            throw $this->optimizationException($exception);
        }
    }

    public function applyAiOptimization(
        ArticleAiOptimizationActionRequest $request,
        int $article,
        int $run,
        ArticleAiOptimizationCoordinator $coordinator,
    ): JsonResponse {
        return IdempotencyService::executeJson($request, 'POST /articles/{id}/ai-quality/optimization/{run}/apply', function () use ($request, $article, $run, $coordinator): JsonResponse {
            $this->assertOwnedOptimizationRun($article, $run);
            try {
                $coordinator->apply($run, (string) $request->validated('candidate_hash'), $this->auth($request)->auditAdminId);
            } catch (ArticleAiOptimizationException $exception) {
                throw $this->optimizationException($exception);
            }

            return $this->success($request, (array) $coordinator->statusForArticle($article));
        });
    }

    public function cancelAiOptimization(
        ArticleAiOptimizationActionRequest $request,
        int $article,
        int $run,
        ArticleAiOptimizationCoordinator $coordinator,
    ): JsonResponse {
        return IdempotencyService::executeJson($request, 'POST /articles/{id}/ai-quality/optimization/{run}/cancel', function () use ($request, $article, $run, $coordinator): JsonResponse {
            $this->assertOwnedOptimizationRun($article, $run);
            $coordinator->cancel(
                $run,
                adminId: $this->auth($request)->auditAdminId,
            );

            return $this->success($request, (array) $coordinator->statusForArticle($article));
        });
    }

    public function rollbackAiOptimization(
        ArticleAiOptimizationActionRequest $request,
        int $article,
        int $run,
        ArticleAiOptimizationCoordinator $coordinator,
    ): JsonResponse {
        return IdempotencyService::executeJson($request, 'POST /articles/{id}/ai-quality/optimization/{run}/rollback', function () use ($request, $article, $run, $coordinator): JsonResponse {
            $this->assertOwnedOptimizationRun($article, $run);
            try {
                $coordinator->rollback($run, $this->auth($request)->auditAdminId);
            } catch (ArticleAiOptimizationException $exception) {
                throw $this->optimizationException($exception);
            }

            return $this->success($request, (array) $coordinator->statusForArticle($article));
        });
    }

    /**
     * 软删除文章（写入 deleted_at）。幂等键：POST /articles/{id}/trash。
     */
    public function trash(Request $request, int $article, ArticleGeoFlowService $articles): JsonResponse
    {
        $auth = $this->auth($request);

        return IdempotencyService::executeJson(
            $request,
            'POST /articles/{id}/trash',
            fn (): JsonResponse => $this->success($request, $articles->trashArticle(
                $article,
                $auth->auditAdminId,
                (int) ($auth->token['id'] ?? 0),
            )),
        );
    }

    private function riskBlockedResponse(Request $request, ApiException $exception): JsonResponse
    {
        if ($exception->getErrorCode() !== 'article_risk_blocked'
            && ! str_starts_with($exception->getErrorCode(), 'article_ai_quality_')) {
            throw $exception;
        }

        $requestId = $this->requestId($request);
        $response = ApiResponse::error(
            $exception->getErrorCode(),
            $exception->getMessage(),
            $requestId,
            $exception->getHttpStatus(),
            $exception->getDetails(),
        )->withHeaders(['X-Request-Id' => $requestId]);

        return $response;
    }

    private function assertOwnedOptimizationRun(int $articleId, int $runId): ArticleAiOptimizationRun
    {
        $run = ArticleAiOptimizationRun::query()
            ->whereKey($runId)
            ->where('article_id', $articleId)
            ->first();
        if (! $run) {
            throw new ApiException('article_ai_optimization_not_found', 'AI 优化运行不存在', 404);
        }

        return $run;
    }

    private function optimizationException(ArticleAiOptimizationException $exception): ApiException
    {
        return new ApiException(
            $exception->errorCode(),
            $exception->getMessage(),
            $exception->httpStatus(),
        );
    }
}
