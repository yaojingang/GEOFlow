<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\AiModelAccessException;
use App\Exceptions\AiModelRuntimeEligibilityException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RunAiAgentRequest;
use App\Models\Admin;
use App\Models\AiModel;
use App\Models\Article;
use App\Models\KnowledgeBase;
use App\Models\Task;
use App\Services\Admin\AdminAiModelAccessResolver;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\AiAgents\AiAgentCatalog;
use App\Services\AiAgents\AiAgentRunException;
use App\Services\AiAgents\AiAgentRunner;
use App\Support\AdminWeb;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

final class AiAgentController extends Controller
{
    public function __construct(
        private readonly AiAgentCatalog $catalog,
        private readonly AiAgentRunner $runner,
        private readonly AdminAiModelAccessResolver $models,
        private readonly ProjectContextResolver $projects,
        private readonly ProjectScopedQueryService $scopedQuery,
    ) {}

    public function index(Request $request): View
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $scope = $this->projects->resolveScope($admin, $request);

        $agents = collect($this->catalog->all())
            ->filter(fn (array $definition): bool => $this->catalog->allows($admin, $definition))
            ->map(fn (array $definition): array => $this->presentAgent($definition))
            ->values()
            ->all();

        [$models, $defaultModelId] = $this->modelOptions($admin);

        $articleQuery = Article::query()
            ->select(['id', 'title', 'status'])
            ->orderByDesc('id')
            ->limit(200);
        $this->scopedQuery->applyArticlesScope($articleQuery, $scope);

        $taskQuery = Task::query()
            ->select(['id', 'name', 'status'])
            ->orderByDesc('id')
            ->limit(200);
        $this->scopedQuery->applyTasksScope($taskQuery, $scope);

        return view('admin.ai-agents.index', [
            'pageTitle' => __('ai-agents.page.title'),
            'activeMenu' => 'ai_agents',
            'adminSiteName' => AdminWeb::siteName(),
            'agents' => $agents,
            'context' => [
                'knowledge_bases' => KnowledgeBase::query()
                    ->select(['id', 'name'])
                    ->whereHas('chunks')
                    ->orderBy('name')
                    ->orderBy('id')
                    ->limit(200)
                    ->get()
                    ->map(static fn (KnowledgeBase $knowledgeBase): array => [
                        'id' => (int) $knowledgeBase->id,
                        'name' => (string) $knowledgeBase->name,
                    ])
                    ->all(),
                'articles' => $articleQuery
                    ->get()
                    ->map(static fn (Article $article): array => [
                        'id' => (int) $article->id,
                        'title' => (string) $article->title,
                        'status' => (string) ($article->status ?? ''),
                    ])
                    ->all(),
                'tasks' => $taskQuery
                    ->get()
                    ->map(static fn (Task $task): array => [
                        'id' => (int) $task->id,
                        'name' => (string) $task->name,
                        'status' => (string) ($task->status ?? ''),
                    ])
                    ->all(),
                'models' => $models,
            ],
            'defaultModelId' => $defaultModelId,
        ]);
    }

    public function run(RunAiAgentRequest $request, string $agent): JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $definition = $this->catalog->find($agent);
        abort_if($definition === null, 404);
        abort_unless($this->catalog->allows($admin, $definition), 403);
        $scope = $this->projects->resolveScope($admin, $request);

        try {
            $data = $this->runner->run($admin, $definition, $request->validated(), $scope);
        } catch (AuthorizationException) {
            return response()->json([
                'message' => __('ai-agents.errors.forbidden'),
                'error_code' => 'forbidden',
            ], 403);
        } catch (AiModelAccessException) {
            return response()->json([
                'message' => __('ai-agents.errors.model_unavailable'),
                'error_code' => 'ai_model_unavailable',
            ], 422);
        } catch (AiModelRuntimeEligibilityException $exception) {
            return $this->runtimeFailureResponse($exception);
        } catch (AiAgentRunException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'error_code' => $exception->errorCode,
            ], 422);
        } catch (Throwable $exception) {
            Log::warning('AI agent run request failed safely.', [
                'agent' => $agent,
                'exception_type' => $exception::class,
            ]);

            return response()->json([
                'message' => __('ai-agents.errors.run_failed'),
            ], 500);
        }

        $data['agent_name'] = (string) __('ai-agents.agents.'.$agent.'.name');

        return response()->json(['data' => $data]);
    }

    private function runtimeFailureResponse(AiModelRuntimeEligibilityException $exception): JsonResponse
    {
        [$errorCode, $messageKey] = match ($exception->reason) {
            'quota_exhausted' => ['model_quota_exhausted', 'model_quota_exhausted'],
            'health_gate_open' => ['model_health_unavailable', 'model_health_unavailable'],
            default => ['ai_model_unavailable', 'model_unavailable'],
        };

        return response()->json([
            'message' => __('ai-agents.errors.'.$messageKey),
            'error_code' => $errorCode,
        ], 422);
    }

    /** @param array<string, mixed> $definition @return array<string, mixed> */
    private function presentAgent(array $definition): array
    {
        $key = (string) $definition['key'];

        return [
            'key' => $key,
            'name' => (string) __('ai-agents.agents.'.$key.'.name'),
            'description' => (string) __('ai-agents.agents.'.$key.'.description'),
            'category' => (string) __('ai-agents.categories.'.$definition['category']),
            'icon' => (string) $definition['icon'],
            'fields' => array_map(function (array $field): array {
                $name = (string) $field['name'];

                return [
                    'name' => $name,
                    'type' => (string) $field['type'],
                    'required' => (bool) $field['required'],
                    'source' => $field['source'] ?? null,
                    'options' => $field['options'] ?? null,
                    'default' => $field['default'] ?? null,
                    'maxlength' => $field['maxlength'] ?? null,
                    'label' => (string) __('ai-agents.fields.'.$name.'.label'),
                    'placeholder' => (string) __('ai-agents.fields.'.$name.'.placeholder'),
                    'hint' => (string) __('ai-agents.fields.'.$name.'.hint'),
                ];
            }, $definition['fields']),
        ];
    }

    /** @return array{0: list<array{id:int,name:string}>, 1: int|null} */
    private function modelOptions(Admin $admin): array
    {
        try {
            $models = $this->models->usableQuery($admin)
                ->where(fn ($query) => $query->whereNull('model_type')->orWhereIn('model_type', ['', 'chat']))
                ->get()
                ->map(static fn (AiModel $model): array => [
                    'id' => (int) $model->id,
                    'name' => (string) $model->name,
                ])
                ->values()
                ->all();
            $defaultModelId = $this->models->resolveCandidates($admin, 'chat')->first()?->id;
        } catch (AiModelAccessException) {
            return [[], null];
        }

        $defaultModelId = $defaultModelId === null ? null : (int) $defaultModelId;
        if ($defaultModelId !== null && ! in_array($defaultModelId, array_column($models, 'id'), true)) {
            $defaultModelId = null;
        }

        return [$models, $defaultModelId ?? ($models[0]['id'] ?? null)];
    }
}
