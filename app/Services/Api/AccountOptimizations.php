<?php

namespace App\Services\Api;

use App\Exceptions\AiModelAccessException;
use App\Exceptions\ApiException;
use App\Http\Requests\Admin\StartArticleAiOptimizationRequest;
use App\Models\Admin;
use App\Models\AiModel;
use App\Models\Article;
use App\Models\ArticleAiOptimizationRun;
use App\Models\ArticleAiQualityRollout;
use App\Models\Task;
use App\Services\Admin\AdminAiModelAccessResolver;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\GeoFlow\ArticleAiOptimizationCoordinator;
use App\Services\GeoFlow\ArticleAiOptimizationException;

final class AccountOptimizations
{
    public function __construct(private ProjectScopedQueryService $queries, private AccountTaskPolicy $policy, private ArticleAiOptimizationCoordinator $coordinator) {}

    private function targetRules(array $input): array
    {
        return ['project_id' => ($input['project_id'] ?? null) === 'all' ? 'required|in:all' : 'required|integer|min:1', 'article_id' => 'required|integer|min:1'];
    }

    public function article(Admin $actor, array $input, bool $lock = false): Article
    {
        $scope = $this->policy->scope($actor, $input['project_id'], $lock);
        $query = $this->queries->applyArticlesScope(Article::query(), $scope);
        $taskId = null;
        if ($lock) {
            $taskId = (clone $query)->whereKey($input['article_id'])->value('task_id');
            if ($taskId) {
                Task::withTrashed()->whereKey($taskId)->lockForUpdate()->first();
            }
        }
        $article = $query->when($lock, fn ($q) => $q->lockForUpdate())->find($input['article_id']);
        if ($lock && $article && (int) $article->task_id !== (int) $taskId) {
            throw new ApiException('stale_plan', '文章所属任务已变化', 409);
        }
        abort_unless($article, 403);

        return $article;
    }

    private function run(Article $article, int $id, bool $lock = false): ArticleAiOptimizationRun
    {
        return ArticleAiOptimizationRun::query()->where('article_id', $article->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
    }

    public function read(Admin $actor, string $op, array $input): array
    {
        $rules = $this->targetRules($input) + ($op === 'optimization.candidate' ? ['run_id' => 'required|integer|min:1'] : []);
        AccountManagement::fields($input, array_keys($rules));
        $v = validator($input, $rules)->validate();
        $article = $this->article($actor, $v);
        if ($op === 'optimization.status') {
            return ['optimization' => $this->coordinator->statusForArticle($article)];
        }

        return $this->coordinator->candidate($this->run($article, $v['run_id'])->id);
    }

    public function prepare(Admin $actor, string $set, string $op, array $input, bool $lock): array
    {
        abort_unless($set === 'account', 403);
        $start = $op === 'optimization.start';
        $rules = $this->targetRules($input) + ($start ? (new StartArticleAiOptimizationRequest)->rules() : ['run_id' => 'required|integer|min:1']);
        if ($op === 'optimization.apply') {
            $rules['candidate_hash'] = ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/D'];
        }
        AccountManagement::fields($input, array_keys($rules));
        $v = validator($input, $rules)->validate();
        // Keep the coordinator's lock order for apply and rollback.
        if ($lock && $op === 'optimization.apply') {
            ArticleAiQualityRollout::query()->whereKey(1)->lockForUpdate()->value('epoch');
        }
        $article = $this->article($actor, $v, $lock);
        $model = null;
        $run = null;
        if ($start) {
            if (! config('geoflow.ai_quality_optimization_enabled')) {
                throw new ArticleAiOptimizationException('article_ai_optimization_disabled');
            }
            $model = isset($v['optimization_model_id']) ? AiModel::query()->find($v['optimization_model_id']) : $article->task?->aiModel;
            if (! $model) {
                throw new ArticleAiOptimizationException('article_ai_optimization_model_required', httpStatus: 422);
            }
            try {
                app(AdminAiModelAccessResolver::class)->assertUsable($actor, $model);
            } catch (AiModelAccessException $error) {
                throw new ApiException($error->getErrorCode(), '模型不可用', 404);
            }
        } else {
            $run = $this->run($article, $v['run_id'], $lock);
            if ($op === 'optimization.apply' && ! hash_equals((string) $run->candidate_hash, $v['candidate_hash'])) {
                throw new ApiException('article_ai_optimization_candidate_mismatch', '候选已变化', 409);
            }
        }
        $revision = [$article->getRawOriginal(), $run?->getRawOriginal(), $model?->only('id', 'status', 'updated_at'), $this->coordinator->statusForArticle($article)];

        return ['revision' => $revision, 'impact' => ['article_id' => $article->id, 'run_id' => $run?->id, 'model_id' => $model?->id, 'strategy' => $v['strategy'] ?? null, 'status' => $run?->status, 'may_incur_cost' => $start],
            'execute' => function () use ($actor, $op, $article, $model, $v, $run) {
                $result = match ($op) {
                    'optimization.start' => $this->coordinator->start($article, $v['strategy'], $model, ArticleAiOptimizationRun::TRIGGER_ADMIN_MANUAL, $actor->id, requestKey: $v['request_key']),
                    'optimization.apply' => $this->coordinator->apply($run->id, $v['candidate_hash'], $actor->id),
                    'optimization.cancel' => $this->coordinator->cancel($run->id, adminId: $actor->id),
                    'optimization.rollback' => $this->coordinator->rollback($run->id, $actor->id),
                };

                return ['project_id' => $v['project_id'], 'article_id' => $article->id, 'run_id' => $result->id, 'status' => $result->status, 'rolled_back' => (bool) data_get($result->execution_meta, 'rolled_back_at')];
            }];
    }
}
