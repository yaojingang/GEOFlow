<?php

namespace App\Services\Api;

use App\Ai\Workspace\AiPayloadDigest;
use App\Ai\Workspace\AiWorkspaceChannelRevision;
use App\Data\Admin\ProjectScope;
use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\Article;
use App\Models\ArticleDistribution;
use App\Models\DistributionChannel;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\TaskCitySubsitePolicy;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\Admin\TaskDeliveryEditor;
use App\Services\GeoFlow\DistributionOrchestrator;
use App\Services\GeoFlow\TaskActivationGuard;
use App\Services\GeoFlow\TaskDistributionChannelSelector;
use App\Services\GeoFlow\TaskTitleReadinessService;
use App\Services\Topics\TopicTaskService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AccountTaskPolicy
{
    public function __construct(
        private ProjectContextResolver $projects,
        private ProjectScopedQueryService $queries,
        private TaskDeliveryEditor $editor,
        private DistributionOrchestrator $distribution,
    ) {}

    public function scope(Admin $actor, int|string|null $project = null, bool $lock = false): ProjectScope
    {
        if (! $this->projects->tablesReady() || ! Schema::hasColumn('tasks', 'project_id') || ! Schema::hasTable('task_distribution_channels')) {
            throw new ApiException('project_scope_unavailable', '项目范围暂不可用', 503);
        }
        if ($lock && $actor->usesAssignedProjectScope()) {
            ProjectMember::query()->where('admin_id', $actor->id)->orderBy('project_id')->lockForUpdate()->get(['id']);
        }
        $selection = Request::create('/', 'GET', $project === null ? [] : ['project_id' => $project]);

        return $this->projects->resolveScope($actor, $selection, false, false);
    }

    public function task(Admin $actor, int $id, ProjectScope $scope, bool $lock = false): Task
    {
        abort_unless($actor->hasPermission('tasks.manage'), 403);
        $query = $this->queries->applyTasksScope(Task::query(), $scope);
        $task = $query->whereKey($id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_unless($task, 403);
        if ($scope->selectedProjectId() && $task->project_id && (int) $task->project_id !== (int) $scope->selectedProjectId()) {
            abort(403);
        }
        $this->editor->assertManageable($actor, $id);
        if (! in_array($task->content_type ?: 'article', ['article', 'topic'], true)) {
            throw new ApiException('unsupported_task_type', '账号管理支持普通文章和专题任务', 409);
        }
        if (! Schema::hasTable('task_city_subsite_policies') || ! Schema::hasTable('task_city_subsite_targets')) {
            throw new ApiException('city_policy_unavailable', '城市策略表未就绪', 503);
        }

        return $task;
    }

    public function articleResult(Admin $actor, ProjectScope $scope, int $taskId, ?int $articleId): array
    {
        if (! $articleId || ! $actor->hasPermission('articles.view')) {
            return ['article_id' => null];
        }
        $article = $this->queries->applyArticlesScope(Article::query(), $scope)
            ->where('task_id', $taskId)->whereKey($articleId)->first(['id', 'status']);
        if (! $article) {
            return ['article_id' => null];
        }
        $deliveries = $this->queries->applyDistributionsScope(ArticleDistribution::query(), $scope)
            ->where('article_id', $articleId)->where('action', 'publish')->orderBy('id');
        $result = ['article_id' => $articleId, 'article_status' => $article->status];
        if ($actor->hasPermission('distribution.manage')) {
            $result['deliveries'] = $deliveries->get(['distribution_channel_id', 'status'])->toArray();
        }
        $result['delivery_counts'] = $deliveries->reorder()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($n) => (int) $n)->all();

        return $result;
    }

    public function checkChannels(Admin $actor, array $ids): void
    {
        if ($actor->usesAssignedProjectScope() && array_diff($ids, $this->editor->channelIds($actor))) {
            abort(403);
        }
        if (DistributionChannel::query()->whereKey($ids)->where('status', 'active')->count() !== count($ids)) {
            throw new ApiException('channel_unavailable', '渠道不可用', 409);
        }
    }

    public function channelRevisions(array $ids): array
    {
        return DistributionChannel::query()->whereKey($ids)->orderBy('id')->get()
            ->map(fn (DistributionChannel $channel) => AiWorkspaceChannelRevision::make($channel))
            ->all();
    }

    public function snapshot(Task $task): array
    {
        if ($task->content_type === 'topic') {
            return $task->only('id', 'project_id', 'name', 'content_type', 'status', 'schedule_enabled', 'target_site_key', 'topic_limit', 'topic_config_version', 'publish_interval') +
            ['after' => $task->topic_settings['after'] ?? 'auto_publish', 'distribution_channel_ids' => [], 'edit_revision' => AiPayloadDigest::make($task->only('topic_settings', 'title_library_id', 'ai_model_id', 'model_access_admin_id'))];
        }
        $policy = $this->editor->presentCitySubsitePolicy($task);
        $data = [
            'id' => (int) $task->id, 'project_id' => $task->project_id, 'name' => $task->name,
            'status' => $task->status, 'schedule_enabled' => (bool) $task->schedule_enabled,
            'need_review' => (bool) $task->need_review, 'publish_scope' => $task->publish_scope,
            'distribution_strategy' => $task->distribution_strategy ?: TaskDistributionChannelSelector::STRATEGY_BROADCAST,
            'distribution_channel_ids' => $task->distributionChannels()->pluck('distribution_channels.id')->map(fn ($id) => (int) $id)->all(),
            'task_revision' => $this->distribution->taskRevision($task),
            'edit_revision' => $this->editor->editRevision($task),
            'config_version' => max(1, (int) $task->ai_quality_policy_version, (int) $task->ai_quality_config_version),
            'city_subsite_enabled' => $policy['enabled'],
        ];
        foreach (Arr::except($policy, ['enabled', 'region_labels', 'sync_source_config']) as $field => $value) {
            $data['city_'.$field] = $value;
        }

        return $data;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:200'],
            'publish_scope' => ['required', Rule::in(Task::publishScopes())],
            'distribution_strategy' => ['required', Rule::in(TaskDistributionChannelSelector::strategies())],
            'distribution_channel_ids' => ['array', 'list'],
            'distribution_channel_ids.*' => ['integer', 'min:1', 'distinct'],
            'city_subsite_enabled' => ['boolean'],
            'city_scope_mode' => [Rule::in([TaskCitySubsitePolicy::SCOPE_ALL_ONLINE, TaskCitySubsitePolicy::SCOPE_BY_LEVEL, TaskCitySubsitePolicy::SCOPE_SELECTED_REGIONS])],
            'city_allowed_levels' => ['array', 'list'],
            'city_allowed_levels.*' => ['integer', 'in:2,3', 'distinct'],
            'city_region_adcodes' => ['array', 'list'],
            'city_region_adcodes.*' => ['string', 'regex:/^[0-9]{6}$/D', 'distinct', 'exists:china_regions,adcode'],
            'city_routing_strategy' => [Rule::in(TaskCitySubsitePolicy::ROUTING_STRATEGIES)],
            'city_targets_per_article' => ['integer', 'between:1,50'],
            'city_localization_mode' => [Rule::in([TaskCitySubsitePolicy::LOCALIZATION_AS_IS, TaskCitySubsitePolicy::LOCALIZATION_TITLE_TEMPLATE, TaskCitySubsitePolicy::LOCALIZATION_AI_LOCALIZE])],
            'city_title_template' => ['nullable', 'string', 'max:200'],
            'city_daily_limit_per_subsite' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function prepare(Admin $actor, Task $task, string $set, array $changes): array
    {
        if ($task->content_type === 'topic') {
            throw new ApiException('unsupported_task_type', '请使用 topics.edit', 409);
        }
        $this->authorizeWrite($actor, $set, $task);
        $before = $this->snapshot($task);
        $rules = $this->rules();
        $unknown = array_diff_key($changes, array_filter($rules, fn ($name) => ! str_contains($name, '.'), ARRAY_FILTER_USE_KEY));
        if ($unknown) {
            throw ValidationException::withMessages(array_fill_keys(array_keys($unknown), '不支持此字段'));
        }
        if ($task->status === 'active') {
            $titles = app(TaskTitleReadinessService::class);
            $titles->assertCanActivate($titles->inspectTask($task));
        }
        $input = array_replace($before, $changes);
        $validated = Validator::make($input, $rules)->validate();
        $fields = Arr::only($validated, ['name', 'publish_scope', 'distribution_strategy']);
        $fields['name'] = trim($fields['name']);
        $ids = array_map('intval', $validated['distribution_channel_ids']);
        $scope = $fields['publish_scope'];
        if (Task::disablesDistributionScope($scope)) {
            if (! empty($changes['city_subsite_enabled']) || ! empty($changes['distribution_channel_ids'])) {
                throw ValidationException::withMessages(['publish_scope' => '当前发布范围不允许分发']);
            }
            $ids = [];
        }
        $this->checkChannels($actor, $ids);
        $this->editor->validateHostedChannelContract($actor, $fields, $ids);
        $city = $this->editor->extractCitySubsitePolicyInput(Request::create('/', 'POST', $validated), $scope);
        $target = clone $task;
        $target->publish_scope = $scope;
        $this->authorizeWrite($actor, $set, $target);
        $city['allowed_levels'] = $city['allowed_levels'] ?: [2];
        $city['title_template'] ??= '{city_short}{title}';
        $after = $fields + ['distribution_channel_ids' => $ids];
        foreach ($city as $key => $value) {
            $after[$key === 'enabled' ? 'city_subsite_enabled' : 'city_'.$key] = $value;
        }

        return ['before' => $before, 'after' => $after, 'fields' => $fields + ['config_version' => $before['config_version']], 'channels' => $ids, 'city' => $city];
    }

    public function assertRunnable(Task $task, Admin $actor): void
    {
        if ($task->content_type === 'topic') {
            app(TopicTaskService::class)->assertStartable($task, $actor);

            return;
        }
        app(TaskActivationGuard::class)->assertCanActivate($task, $actor);
        $titles = app(TaskTitleReadinessService::class);
        $titles->assertCanActivate($titles->inspectTask($task), 409);
    }

    public function authorizeWrite(Admin $actor, string $set, Task $task): void
    {
        if (! $actor->hasPermission('tasks.manage') || $set === 'read') {
            throw new ApiException('forbidden_scope', '会话不允许任务写入', 403, ['required_scope' => 'tasks:write']);
        }
        if ($task->requiresPublicationScope() && ($set !== 'account' || ! $actor->hasPermission('articles.manage'))) {
            throw new ApiException('forbidden_scope', '任务自动发布需要发布权限', 403, ['required_scope' => 'articles:publish']);
        }
    }
}
