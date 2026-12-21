<?php

namespace App\Services\Api;

use App\Data\Admin\ProjectScope;
use App\Exceptions\ApiException;
use App\Http\Requests\Admin\TaskTitleReadinessRequest;
use App\Models\Admin;
use App\Models\Category;
use App\Models\Task;
use App\Models\Topic;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\Admin\TaskDeliveryEditor;
use App\Services\Admin\TaskForms;
use App\Services\GeoFlow\DistributionOrchestrator;
use App\Services\GeoFlow\TaskLifecycleService;
use App\Services\GeoFlow\TaskMonitoringQueryService;
use App\Services\GeoFlow\TaskTitleReadinessService;
use App\Services\Topics\TopicTaskService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AccountTasks
{
    public function __construct(private AccountTaskPolicy $policy, private TaskForms $forms, private TaskDeliveryEditor $editor, private TaskLifecycleService $tasks, private TopicTaskService $topics, private TaskMonitoringQueryService $monitor) {}

    public function target(Admin $actor, ProjectScope $scope, int $id, bool $trash, bool $lock): Task
    {
        if (! $trash) {
            return $this->policy->task($actor, $id, $scope, $lock);
        }
        $query = app(ProjectScopedQueryService::class)->applyTasksScope(Task::onlyTrashed(), $scope);
        $task = $query->when($lock, fn ($q) => $q->lockForUpdate())->find($id);
        abort_unless($task && (! $task->project_id || $task->project_id === $scope->selectedProjectId()), 403);
        abort_unless(in_array($task->content_type, ['article', 'topic'], true), 422);

        return $task;
    }

    public function read(Admin $actor, string $op, array $input): array
    {
        $rules = ['project_id' => 'required|integer|min:1'] + match ($op) {
            'tasks.readiness' => (new TaskTitleReadinessRequest)->rules(),
            'tasks.options' => ['task_id' => 'sometimes|integer|min:1'],
            'tasks.form' => ['task_id' => 'required|integer|min:1'],
            default => ['page' => 'sometimes|integer|min:1'] + match ($op) {
                'tasks.jobs' => ['run_id' => 'sometimes|integer|min:1'],
                'tasks.trash' => ['snapshot_id' => 'sometimes|integer|min:1'],
                default => [],
            }
        };
        AccountManagement::fields($input, array_keys($rules));
        $v = Validator::make($input, $rules)->validate();
        $scope = $this->policy->scope($actor, $v['project_id']);
        $task = isset($v['task_id']) ? $this->policy->task($actor, $v['task_id'], $scope) : null;
        $page = $v['page'] ?? 1;
        if ($op === 'tasks.readiness') {
            $report = app(TaskTitleReadinessService::class)->inspect($v['title_library_id'], $v['article_limit'], (bool) $v['is_loop'], $v['status'], $v['task_id'] ?? null);

            return $this->forms->presentTitleReadiness($report, $actor);
        }
        if ($op === 'tasks.form') {
            if ($task->content_type === 'topic') {
                return $task->only('name', 'target_site_key', 'title_library_id', 'ai_model_id', 'topic_limit', 'topic_config_version', 'topic_settings', 'status') +
                    ['interval_value' => $task->publish_interval, 'interval_unit' => 'second'];
            }
            $keys = array_keys($this->forms->rules(Request::create('/')));
            $fields = Arr::only($task->attributesToArray(), [...$keys, 'need_review', 'is_loop', 'auto_description', 'auto_keywords']);

            return Arr::only($this->policy->snapshot($task), [...array_keys($this->policy->rules()), 'task_revision', 'config_version', 'edit_revision']) + ['publish_interval' => max(1, (int) ceil($task->publish_interval / 60)), 'knowledge_base_ids' => $task->knowledgeBases()->pluck('knowledge_bases.id')->all()] + $fields;
        }
        if ($op === 'tasks.health') {
            $overview = $this->monitor->buildAdminOverview($page, 50, $scope);
            $overview['tasks'] = $this->forms->decorateTaskManageability($actor, $overview['tasks']);

            return $overview;
        }
        if ($op === 'tasks.trash') {
            $history = $this->monitor->trashedTaskHistory($page, 50, $v['snapshot_id'] ?? null, $scope);
            $history['items'] = $this->forms->decorateTaskTrashManageability($actor, $history['items']);

            return $history;
        }

        return match ($op) {
            'tasks.options' => $this->forms->loadTaskFormOptions($actor, $task) + [
                'sites' => $scope->siteKeys,
                'bound_topics' => Topic::query()->whereIn('site_key', $scope->siteKeys)->orderBy('title')->get(['id', 'title', 'site_key']),
            ],
            'tasks.workers' => $this->page($this->monitor->paginateWorkers($page, 10, $scope)),
            'tasks.jobs' => $this->page($this->monitor->paginateRecentRuns($page, 10, $v['run_id'] ?? null, $scope)),
        };
    }

    private function page(LengthAwarePaginator $page): array
    {
        return ['items' => $page->items(), 'pagination' => ['page' => $page->currentPage(), 'total' => $page->total(), 'total_pages' => $page->lastPage()]];
    }

    public function prepare(Admin $actor, string $set, string $op, array $input, bool $lock): array
    {
        $create = str_ends_with($op, '.create');
        $form = $create || str_ends_with($op, '.edit');
        $rules = ['project_id' => 'required|integer|min:1'];
        if (! $create) {
            $rules['task_id'] = 'required|integer|min:1';
        }
        if ($form) {
            $rules['form'] = 'required|array';
        }
        if ($op === 'tasks.restore') {
            $rules['trash_sequence'] = 'required|integer|min:1';
        }
        AccountManagement::fields($input, array_keys($rules));
        $v = Validator::make($input, $rules)->validate();
        $project = (int) $v['project_id'];
        $scope = $this->policy->scope($actor, $project, $lock);
        $trash = $op === 'tasks.restore';
        $channels = $v['form']['distribution_channel_ids'] ?? [];
        if (! is_array($channels)) {
            abort(422);
        }
        Validator::make(['ids' => $channels], ['ids' => 'array|list', 'ids.*' => 'integer|min:1|distinct'])->validate();
        $task = $create ? null : $this->target($actor, $scope, $v['task_id'], $trash, false);
        if ($lock) {
            try {
                app(DistributionOrchestrator::class)->lockTaskChannelSelection($task?->id, $channels);
            } catch (QueryException $e) {
                throw $e;
            } catch (\RuntimeException) {
                throw new ApiException('channel_unavailable', '渠道状态已变化', 409);
            }
            if ($task) {
                $task = $this->target($actor, $scope, $task->id, $trash, true);
            }
        }
        if ($task) {
            $this->policy->authorizeWrite($actor, $set, $task);
        }
        $before = $task ? $this->policy->snapshot($task) : [];
        $revision = [$before, $scope->siteKeys, $this->policy->channelRevisions(array_merge($channels, $before['distribution_channel_ids'] ?? []))];
        if ($form) {
            $topic = str_starts_with($op, 'topics.');
            if ($task && ($task->content_type === 'topic') !== $topic) {
                abort(422);
            }
            $save = $topic ? $this->topic($actor, $set, $scope, $task, $v['form']) : $this->article($actor, $set, $project, $task, $v['form'], $before);
        } else {
            if ($trash) {
                $this->tasks->assertRestorable($task->id, (int) $v['trash_sequence'], $actor->isSuperAdmin(), $lock);
            }
            if ($op === 'tasks.start') {
                $this->policy->assertRunnable($task, $actor);
            }
            $save = function () use ($op, $task, $actor, $v) {
                match ($op) {
                    'tasks.start' => $this->tasks->startTask($task->id, false, $actor->isSuperAdmin(), $actor, $actor),
                    'tasks.stop' => $this->tasks->stopTask($task->id, $actor->isSuperAdmin()),
                    'tasks.delete' => $this->tasks->deleteTask($task->id, $actor->isSuperAdmin(), $actor->id),
                    'tasks.restore' => $this->tasks->restoreTask($task->id, $v['trash_sequence'], $actor->isSuperAdmin(), $actor->id),
                };

                return $task->id;
            };
        }

        return ['revision' => $revision, 'impact' => ['before' => $before, 'input' => $v], 'execute' => function () use ($save, $actor, $scope, $project, $op) {
            $id = $save();
            $saved = $this->target($actor, $scope, $id, $op === 'tasks.delete', true);
            $out = ['project_id' => $project, 'task_id' => $id, 'status' => $saved->status, 'deleted' => $saved->trashed(), 'content_type' => $saved->content_type];
            if ($saved->trashed()) {
                $out['trash_sequence'] = DB::table('task_trash_entries')->where('task_id', $id)->value('sequence');
            }

            return $out;
        }];
    }

    private function topic(Admin $actor, string $set, ProjectScope $scope, ?Task $task, array $form): \Closure
    {
        AccountManagement::fields($form, ['name', 'title_library_id', 'target_site_key', 'ai_model_id', 'topic_limit', 'interval_value', 'interval_unit', 'topic_config_version', 'status', 'topic_settings', 'batch_request_id']);
        $snapshot = null;
        if (array_key_exists('batch_request_id', $form)) {
            abort_unless(! $task && $set === 'account' && is_string($form['batch_request_id']), 422);
            $snapshot = app(AccountContent::class)->batchTransfer($actor, $form['batch_request_id'], $form['target_site_key'] ?? null);
            unset($form['batch_request_id']);
        }
        validator($form, ['topic_settings.after' => 'required|in:auto_publish,draft_only,review_then_publish'])->validate();
        $request = Request::create('/', 'POST', ['content_type' => 'topic'] + $form);
        $data = $this->forms->topic($request, $task);
        abort_unless(in_array($data['target_site_key'], $scope->siteKeys, true), 403);
        if ($task && (int) $task->topic_config_version !== (int) $data['topic_config_version']) {
            throw new ApiException('topic_changed', '专题版本已变化', 409);
        }
        $validated = $this->topics->validateSave($data, $actor, $task);
        if (($validated['topic_settings']['after'] ?? 'auto_publish') === 'auto_publish' && $set !== 'account') {
            abort(403);
        }

        return fn () => $this->topics->save($snapshot ? $this->forms->attachBatchTitles($data, $snapshot) : $data, $actor, $task, $scope->selectedProjectId())->id;
    }

    private function article(Admin $actor, string $set, int $project, ?Task $task, array $form, array $before): \Closure
    {
        if (! Category::query()->exists()) {
            throw ValidationException::withMessages(['category' => '请先创建分类']);
        }
        $request = Request::create('/', 'POST', ['task_name' => $form['name'] ?? null] + $form);
        $rules = $this->forms->rules($request);
        $extra = ['need_review' => 'required|boolean', 'is_loop' => 'sometimes|boolean', 'auto_keywords' => 'sometimes|boolean', 'auto_description' => 'sometimes|boolean', 'draft_limit' => 'required|integer|between:1,9999', 'publish_scope' => 'required|string'];
        $city = array_filter($this->policy->rules(), fn ($key) => str_starts_with($key, 'city_'), ARRAY_FILTER_USE_KEY);
        $allowed = array_diff(array_keys($rules), ['task_name']);
        foreach (['task_revision', 'edit_revision', 'config_version'] as $version) {
            if ($task && (! is_scalar($form[$version] ?? null) || (string) $before[$version] !== (string) $form[$version])) {
                throw new ApiException('task_changed', '请从 tasks.form 读取最新版本', 409);
            }
            if (! $task && array_key_exists($version, $form)) {
                abort(422);
            }
        }
        AccountManagement::fields($form, array_filter([...$allowed, ...array_keys($extra), ...array_keys($city), 'name'], fn ($k) => ! str_contains($k, '.')));
        Validator::make($form, $extra + $city)->validate();
        $payload = $this->forms->validateTaskForm($request);
        $data = $this->forms->buildTaskPayload($request, $payload, $task !== null);
        $ids = $this->forms->selectedDistributionChannelIds($request);
        if (Task::disablesDistributionScope($data['publish_scope']) && ($request->boolean('city_subsite_enabled') || ! empty($form['distribution_channel_ids']))) {
            abort(422);
        }
        $this->policy->checkChannels($actor, $ids);
        $this->editor->validateHostedChannelContract($actor, $data, $ids);
        $config = $this->editor->extractCitySubsitePolicyInput($request, $data['publish_scope']);
        $this->policy->authorizeWrite($actor, $set, new Task($data));

        return function () use ($task, $actor, $data, $ids, $config, $before, $project) {
            if (! $task) {
                return $this->forms->create($actor, $data, $ids, $config, $project);
            }
            $this->editor->save($actor, $task->id, $data, $ids, $before['task_revision'], $config, $before['edit_revision']);

            return $task->id;
        };
    }
}
