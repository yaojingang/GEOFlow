<?php

namespace App\Services\Admin;

use App\Models\Admin;
use App\Models\AiModel;
use App\Models\Author;
use App\Models\Category;
use App\Models\DistributionChannel;
use App\Models\ImageLibrary;
use App\Models\KnowledgeBase;
use App\Models\Prompt;
use App\Models\Task;
use App\Models\Title;
use App\Models\TitleLibrary;
use App\Services\CitySubsites\CitySubsiteDeliveryService;
use App\Services\GeoFlow\AiQualityRetrievalReadinessService;
use App\Services\GeoFlow\DistributionOrchestrator;
use App\Services\GeoFlow\TaskDistributionChannelSelector;
use App\Services\GeoFlow\TaskLifecycleService;
use App\Services\Topics\TopicFreshnessService;
use App\Services\Topics\TopicImportRows;
use App\Support\GeoFlow\AiQualityRetrievalMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class TaskForms
{
    public function __construct(private readonly AdminAiModelAccessResolver $adminAiModelAccessResolver, private readonly AiQualityRetrievalReadinessService $aiQualityRetrievalReadinessService, private readonly TaskLifecycleService $taskLifecycleService, private readonly DistributionOrchestrator $distributionOrchestrator, private readonly TaskDeliveryEditor $deliveryEditor) {}

    /**
     * @param  list<array<string,mixed>>  $tasks
     * @return list<array<string,mixed>>
     */
    public function decorateTaskManageability(Admin $actor, array $tasks): array
    {
        if ($tasks === [] || $actor->isSuperAdmin() === true) {
            return array_map(static function (array $task): array {
                $task['can_manage'] = true;

                return $task;
            }, $tasks);
        }

        $taskIds = collect($tasks)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->filter()
            ->values();
        $hostedTaskIds = Task::query()
            ->whereIn('id', $taskIds)
            ->where(fn ($query) => $query->whereHas('distributionChannels', fn ($channels) => $channels->where(
                'channel_type', DistributionChannel::TYPE_HOSTED_SITE
            ))->orWhere(fn ($topics) => $topics->where('content_type', 'topic')->where('target_site_key', '!=', 'primary')))
            ->pluck('id')
            ->mapWithKeys(static fn ($id): array => [(int) $id => true]);

        return array_map(static function (array $task) use ($hostedTaskIds): array {
            $task['can_manage'] = ! $hostedTaskIds->has((int) ($task['id'] ?? 0));

            return $task;
        }, $tasks);
    }

    /**
     * @param  list<array<string,mixed>>  $tasks
     * @return list<array<string,mixed>>
     */
    public function decorateTaskTrashManageability(Admin $actor, array $tasks): array
    {
        $canManageProtectedTask = $actor->isSuperAdmin();

        return array_map(static function (array $task) use ($canManageProtectedTask): array {
            $task['can_restore'] = $canManageProtectedTask
                || ! (bool) ($task['requires_super_admin_restore'] ?? false);

            return $task;
        }, $tasks);
    }

    public function loadTaskFormOptions(Admin $actor, ?Task $task = null): array
    {
        // 直接附带标题总数与可用数，避免 Blade 层再次查询。
        $titleLibraries = TitleLibrary::query()
            ->select(['id', 'name'])
            ->selectRaw('(SELECT COUNT(*) FROM titles WHERE titles.library_id = title_libraries.id) AS title_count')
            ->selectRaw('(SELECT COUNT(*) FROM titles WHERE titles.library_id = title_libraries.id AND (titles.used_count IS NULL OR titles.used_count <= 0)) AS available_title_count')
            ->orderByDesc('id')
            ->get()
            ->map(static function (TitleLibrary $row): array {
                return [
                    'id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'count' => (int) ($row->title_count ?? 0),
                    'used' => max(0, (int) ($row->title_count ?? 0) - (int) ($row->available_title_count ?? 0)),
                    'available' => (int) ($row->available_title_count ?? 0),
                    'manage_url' => route('admin.title-libraries.detail', ['libraryId' => (int) $row->id]),
                ];
            })
            ->all();

        $prompts = Prompt::query()
            ->select(['id', 'name'])
            ->where('type', 'content')
            ->orderByDesc('id')
            ->get()
            ->map(static fn (Prompt $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();

        $qualityPrompts = Prompt::query()
            ->select(['id', 'name', 'system_key', 'system_version'])
            ->where('type', 'quality_check')
            ->orderByRaw('system_key IS NULL')
            ->orderByDesc('id')
            ->get()
            ->map(static fn (Prompt $row): array => [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'system_managed' => filled($row->system_key),
                'version' => (string) ($row->system_version ?? ''),
            ])
            ->all();

        $aiModels = $this->adminAiModelAccessResolver
            ->usableQuery($actor)
            ->where(function ($query): void {
                $query->whereNull('model_type')
                    ->orWhere('model_type', '')
                    ->orWhere('model_type', 'chat');
            })
            ->orderBy('failover_priority')
            ->get()
            ->map(static fn ($row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();
        $inaccessibleCurrentFields = collect([
            'ai_model_id' => (int) ($task?->ai_model_id ?? 0),
            'ai_quality_model_id' => (int) ($task?->ai_quality_model_id ?? 0),
        ])->filter(static fn (int $modelId): bool => $modelId > 0)
            ->reject(static fn (int $modelId): bool => collect($aiModels)->contains('id', $modelId))
            ->groupBy(static fn (int $modelId): int => $modelId);
        foreach ($inaccessibleCurrentFields->keys() as $modelId) {
            $currentModel = AiModel::query()->select(['id', 'name'])->find((int) $modelId);
            if (! $currentModel instanceof AiModel) {
                continue;
            }
            $fields = collect(['ai_model_id', 'ai_quality_model_id'])
                ->filter(static fn (string $field): bool => (int) ($task?->{$field} ?? 0) === (int) $modelId)
                ->values()
                ->all();
            $aiModels[] = [
                'id' => (int) $currentModel->id,
                'name' => (string) $currentModel->name,
                'disabled' => true,
                'current_inaccessible' => true,
                'current_inaccessible_for' => $fields,
            ];
        }

        // 兼容上游展示：图库名称 + 图片数量。
        $imageLibraries = ImageLibrary::query()
            ->select(['id', 'name'])
            ->selectRaw('(SELECT COUNT(*) FROM images WHERE images.library_id = image_libraries.id) AS image_count')
            ->orderBy('name')
            ->get()
            ->map(static function (ImageLibrary $row): array {
                return [
                    'id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'count' => (int) ($row->image_count ?? 0),
                ];
            })
            ->all();

        $knowledgeBases = KnowledgeBase::query()
            ->select(['id', 'name'])
            ->orderBy('name')
            ->get()
            ->map(static fn (KnowledgeBase $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();
        $retrievalReadiness = $this->aiQualityRetrievalReadinessService->inspect(
            array_column($knowledgeBases, 'id'),
        );
        $retrievalReadinessByKnowledgeBase = collect($retrievalReadiness['knowledge_bases'] ?? [])
            ->mapWithKeys(static fn (array $row): array => [(string) $row['id'] => $row])
            ->all();

        $authors = Author::query()
            ->select(['id', 'name'])
            ->orderBy('name')
            ->get()
            ->map(static fn (Author $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();

        $categories = Category::query()
            ->select(['id', 'name'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(static fn (Category $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();

        $distributionChannels = $this->deliveryEditor->channels($actor);

        return [
            'titleLibraries' => $titleLibraries,
            'prompts' => $prompts,
            'qualityPrompts' => $qualityPrompts,
            'aiModels' => $aiModels,
            'imageLibraries' => $imageLibraries,
            'knowledgeBases' => $knowledgeBases,
            'aiQualityRetrievalReadinessByKnowledgeBase' => $retrievalReadinessByKnowledgeBase,
            'configurationCapabilities' => $this->taskLifecycleService->taskConfigurationCapabilities([]),
            'authors' => $authors,
            'categories' => $categories,
            'distributionChannels' => $distributionChannels,
        ];
    }

    /** @param array<string,mixed> $report @return array<string,mixed> */
    public function presentTitleReadiness(array $report, Admin $actor): array
    {
        $report = $this->redactProtectedTitleReadinessConflicts($report, $actor);
        $library = is_array($report['library'] ?? null) ? $report['library'] : [];
        $task = is_array($report['task'] ?? null) ? $report['task'] : [];
        $replace = [
            'name' => (string) ($library['name'] ?? ''),
            'total' => (int) ($library['total'] ?? 0),
            'used' => (int) ($library['used'] ?? 0),
            'available' => (int) ($library['available'] ?? 0),
            'remaining' => (int) ($task['remaining'] ?? 0),
            'shortage' => (int) ($report['shortage'] ?? 0),
            'max' => (int) ($report['suggested_article_limit'] ?? 0),
        ];

        $report['issues'] = collect($report['issues'] ?? [])->map(
            static function (array $issue) use ($replace): array {
                $code = (string) ($issue['code'] ?? 'request_failed');
                $key = 'admin.task_create.readiness.issue.'.$code;
                $suggestionIndexes = [1, 2, 3];
                if ($replace['max'] < 1 && $code === 'title_library_exhausted') {
                    $suggestionIndexes = [1, 2];
                } elseif ($replace['max'] < 1 && $code === 'title_library_shortage') {
                    $suggestionIndexes = [1, 3];
                }

                return $issue + [
                    'title' => __($key.'.title', $replace),
                    'message' => __($key.'.message', $replace),
                    'impact' => __($key.'.impact', $replace),
                    'suggestions' => collect($suggestionIndexes)
                        ->map(static fn (int $index): string => __($key.'.suggestion_'.$index, $replace))
                        ->filter(static fn (string $value): bool => $value !== '' && ! str_contains($value, 'admin.task_create.readiness.'))
                        ->values()
                        ->all(),
                ];
            }
        )->values()->all();
        $libraryId = (int) ($library['id'] ?? 0);
        $taskId = (int) ($task['id'] ?? 0);
        $report['manage_url'] = $libraryId > 0
            ? route('admin.title-libraries.detail', ['libraryId' => $libraryId])
            : null;
        $report['edit_url'] = $taskId > 0
            ? route('admin.tasks.edit', ['taskId' => $taskId])
            : null;
        $report['summary'] = __('admin.task_create.readiness.summary', $replace);
        $report['recommendation'] = (int) ($report['suggested_article_limit'] ?? 0) >= 1
            ? __('admin.task_create.readiness.recommendation', $replace)
            : __('admin.task_create.readiness.recommendation_without_limit', $replace);
        $report['paused_hint'] = ($task['status'] ?? '') === 'paused'
            ? __('admin.task_create.readiness.paused_hint')
            : null;

        return $report;
    }

    /** @param array<string,mixed> $report @return array<string,mixed> */
    public function redactProtectedTitleReadinessConflicts(array $report, Admin $actor): array
    {
        $conflicts = is_array($report['conflicts'] ?? null) ? $report['conflicts'] : [];
        if ($conflicts === [] || $actor->isSuperAdmin() === true) {
            return $report;
        }

        $taskIds = collect($conflicts)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->filter()
            ->values();
        $protectedTaskIds = Task::query()
            ->whereIn('id', $taskIds)
            ->where(fn ($query) => $query->whereHas('distributionChannels', fn ($channels) => $channels->where(
                'channel_type', DistributionChannel::TYPE_HOSTED_SITE
            ))->orWhere(fn ($topics) => $topics->where('content_type', 'topic')->where('target_site_key', '!=', 'primary')))
            ->pluck('id')
            ->mapWithKeys(static fn ($id): array => [(int) $id => true]);

        if ($actor instanceof Admin && $actor->usesAssignedProjectScope()) {
            $scopedQuery = Task::query()->whereIn('id', $taskIds);
            app(ProjectScopedQueryService::class)->applyTasksScope(
                $scopedQuery,
                app(ProjectContextResolver::class)->fullAuthorizedScope($actor),
                'tasks',
            );
            $allowedTaskIds = $scopedQuery->pluck('id')->mapWithKeys(static fn ($id): array => [(int) $id => true]);
            foreach ($taskIds as $conflictTaskId) {
                if (! $allowedTaskIds->has((int) $conflictTaskId)) {
                    $protectedTaskIds->put((int) $conflictTaskId, true);
                }
            }
        }

        $report['conflicts'] = collect($conflicts)
            ->reject(static fn (array $conflict): bool => $protectedTaskIds->has((int) ($conflict['id'] ?? 0)))
            ->values()
            ->all();
        $report['redacted_conflict_count'] = $protectedTaskIds->count();

        return $report;
    }

    /**
     * @return array{
     *     task_name: string,
     *     title_library_id: int,
     *     prompt_id: int,
     *     ai_model_id: int,
     *     author_id: int|null,
     *     image_library_id: int|null,
     *     image_count: int|null,
     *     knowledge_base_id: int|null,
     *     knowledge_base_ids: list<int>,
     *     fixed_category_id: int|null,
     *     status: string,
     *     article_limit: int|null,
     *     draft_limit: int|null,
     *     publish_interval: int|null,
     *     category_mode: string|null,
     *     model_selection_mode: string|null,
     *     distribution_strategy: string|null
     * }
     */
    public function validateTaskForm(Request $request): array
    {
        return $request->validate($this->rules($request));
    }

    public function rules(Request $request): array
    {
        return [
            'task_name' => ['required', 'string', 'max:200'],
            'title_library_id' => ['required', 'integer', 'min:1'],
            'prompt_id' => ['required', 'integer', 'min:1'],
            'ai_model_id' => ['required', 'integer', 'min:1'],
            'author_id' => ['nullable', 'integer', 'min:0'],
            'image_library_id' => ['nullable', 'integer', 'min:1'],
            'image_count' => ['nullable', 'integer', 'min:0', 'max:5'],
            'knowledge_base_id' => ['nullable', 'integer', 'min:1', 'exists:knowledge_bases,id'],
            'knowledge_base_ids' => ['nullable', 'array', 'max:5'],
            'knowledge_base_ids.*' => ['integer', 'min:1', 'distinct', 'exists:knowledge_bases,id'],
            'fixed_category_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['required', 'string', 'in:active,paused'],
            'article_limit' => ['required', 'integer', 'min:1', 'max:99999'],
            'draft_limit' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'publish_interval' => ['nullable', 'integer', 'min:1'],
            'category_mode' => ['nullable', 'string', 'in:smart,fixed,random'],
            'model_selection_mode' => ['nullable', 'string', 'in:fixed,smart_failover'],
            'publish_scope' => ['nullable', 'string', 'in:'.implode(',', Task::publishScopes())],
            'distribution_strategy' => ['nullable', 'string', 'in:'.implode(',', TaskDistributionChannelSelector::strategies())],
            'distribution_channel_ids' => ['nullable', 'array'],
            'distribution_channel_ids.*' => ['integer', 'min:1'],
            'ai_quality_enabled' => ['nullable', 'boolean'],
            'ai_quality_retrieval_mode' => [
                Rule::requiredIf(fn (): bool => $request->boolean('ai_quality_enabled')
                    && $request->boolean('ai_quality_retrieval_mode_touched')),
                'nullable',
                'string',
                'in:'.implode(',', AiQualityRetrievalMode::values()),
            ],
            'ai_quality_retrieval_mode_touched' => ['nullable', 'boolean'],
            'ai_quality_timeout_sampling_enabled' => ['nullable', 'boolean'],
            'ai_quality_auto_optimize_enabled' => ['nullable', 'boolean'],
            'ai_quality_optimization_level' => ['nullable', 'string', 'in:pass,excellent_80,excellent_90'],
            'ai_quality_prompt_id' => ['nullable', 'integer', 'min:1', 'exists:prompts,id'],
            'ai_quality_model_id' => ['nullable', 'integer', 'min:1', 'exists:ai_models,id'],
            'ai_quality_pass_score' => ['nullable', 'integer', 'min:1', 'max:100'],
            'ai_quality_manual_override_min_score' => ['nullable', 'integer', 'min:0', 'max:99', 'lt:ai_quality_pass_score'],
            'edit_revision' => ['sometimes', 'required', 'string', 'size:64'],
            'task_revision' => [$request->routeIs('admin.tasks.update') ? 'required' : 'nullable', 'string', 'size:64'],
            'config_version' => [$request->routeIs('admin.tasks.update') ? 'required' : 'nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, int|string|null>
     */
    public function buildTaskPayload(Request $request, array $payload, bool $isUpdate = false): array
    {
        $categoryMode = (string) ($payload['category_mode'] ?? 'smart');

        $knowledgeBaseIds = $this->selectedKnowledgeBaseIds($payload);

        $data = [
            'name' => (string) $payload['task_name'],
            'title_library_id' => (int) $payload['title_library_id'],
            'image_library_id' => isset($payload['image_library_id']) ? (int) $payload['image_library_id'] : null,
            'image_count' => (int) ($payload['image_count'] ?? 0),
            'prompt_id' => (int) $payload['prompt_id'],
            'ai_model_id' => (int) $payload['ai_model_id'],
            'author_id' => isset($payload['author_id']) && (int) $payload['author_id'] > 0 ? (int) $payload['author_id'] : null,
            'knowledge_base_id' => $knowledgeBaseIds[0] ?? null,
            'knowledge_base_ids' => $knowledgeBaseIds,
            'fixed_category_id' => isset($payload['fixed_category_id']) ? (int) $payload['fixed_category_id'] : null,
            'status' => (string) $payload['status'],
            'publish_scope' => (string) ($payload['publish_scope'] ?? 'local_and_distribution'),
            'distribution_strategy' => (string) ($payload['distribution_strategy'] ?? TaskDistributionChannelSelector::STRATEGY_BROADCAST),
            'article_limit' => (int) ($payload['article_limit'] ?? 10),
            'draft_limit' => (int) ($payload['draft_limit'] ?? 10),
            'publish_interval' => max(1, (int) ($payload['publish_interval'] ?? 60)) * 60,
            'need_review' => $request->boolean('need_review') ? 1 : 0,
            'is_loop' => $request->boolean('is_loop') ? 1 : 0,
            'category_mode' => $categoryMode,
            'model_selection_mode' => (string) ($payload['model_selection_mode'] ?? 'fixed'),
            'auto_keywords' => $request->boolean('auto_keywords') ? 1 : 0,
            'auto_description' => $request->boolean('auto_description') ? 1 : 0,
            'ai_quality_enabled' => $request->boolean('ai_quality_enabled'),
            ...isset($payload['ai_quality_retrieval_mode'])
                ? ['ai_quality_retrieval_mode' => (string) $payload['ai_quality_retrieval_mode']]
                : [],
            'ai_quality_timeout_sampling_enabled' => $request->boolean('ai_quality_enabled')
                && $request->boolean('ai_quality_timeout_sampling_enabled'),
            'ai_quality_auto_optimize_enabled' => $request->boolean('ai_quality_enabled')
                && $request->boolean('ai_quality_auto_optimize_enabled'),
            'ai_quality_optimization_level' => (string) ($payload['ai_quality_optimization_level'] ?? 'excellent_80'),
            'ai_quality_prompt_id' => isset($payload['ai_quality_prompt_id']) ? (int) $payload['ai_quality_prompt_id'] : null,
            'ai_quality_model_id' => isset($payload['ai_quality_model_id']) ? (int) $payload['ai_quality_model_id'] : null,
            'ai_quality_pass_score' => (int) ($payload['ai_quality_pass_score'] ?? 85),
            'ai_quality_manual_override_min_score' => (int) ($payload['ai_quality_manual_override_min_score'] ?? 70),
            ...isset($payload['config_version']) ? ['config_version' => (int) $payload['config_version']] : [],
        ];

        if ($isUpdate) {
            foreach (['publish_interval', 'ai_quality_optimization_level', 'ai_quality_prompt_id', 'ai_quality_model_id', 'ai_quality_pass_score', 'ai_quality_manual_override_min_score'] as $field) {
                if (! array_key_exists($field, $payload)) {
                    unset($data[$field]);
                }
            }
        }

        return $data;
    }

    /**
     * @return list<int>
     */
    public function selectedKnowledgeBaseIds(array $payload): array
    {
        $ids = isset($payload['knowledge_base_ids']) && is_array($payload['knowledge_base_ids'])
            ? $payload['knowledge_base_ids']
            : [];

        if (empty($ids) && isset($payload['knowledge_base_id'])) {
            $ids = [(int) $payload['knowledge_base_id']];
        }

        return collect($ids)
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->take(5)
            ->values()
            ->all();
    }

    /**
     * @return list<int>
     */
    public function selectedDistributionChannelIds(Request $request): array
    {
        if (Task::disablesDistributionScope((string) $request->input('publish_scope', Task::PUBLISH_SCOPE_LOCAL_AND_DISTRIBUTION))) {
            return [];
        }

        return collect($request->input('distribution_channel_ids', []))
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    public function attachBatchTitles(array $input, array $snapshot): array
    {
        $library = ! empty($input['title_library_id']) ? TitleLibrary::query()->lockForUpdate()->findOrFail($input['title_library_id']) : TitleLibrary::query()->create(['name' => mb_substr($input['name'], 0, 170).' 标题库', 'description' => '从专题批量创建导入', 'title_count' => 0]);
        $overrides = [];
        $titleIds = [];
        foreach ($snapshot['rows'] as $row) {
            $binding = app(TopicImportRows::class)->taskTitle($row, $input['topic_settings'] ?? []);
            $title = ! empty($binding['overrides']['topic_title']) ? Title::query()->where('library_id', $library->id)->whereRaw('lower(title) = ?', [mb_strtolower(Title::normalizeText($binding['library_title']), 'UTF-8')])->orderBy('id')->first() : null;
            $title ??= Title::query()->firstOrCreate(['library_id' => $library->id, 'title_fingerprint' => Title::fingerprintFor($binding['library_title'])], ['title' => $binding['library_title'], 'is_ai_generated' => 0, 'used_count' => 0]);
            $titleIds[] = (int) $title->id;
            if (! empty($binding['overrides'])) {
                $overrides[$title->id] = $binding['overrides'];
            }
        }
        $library->update(['title_count' => $library->titles()->count()]);
        $input['title_library_id'] = $library->id;
        $input['topic_settings']['title_overrides'] = $overrides;
        $input['topic_settings']['title_ids'] = $titleIds;

        return $input;
    }

    public function topic(Request $request, ?Task $task): array
    {
        if (is_array($request->input('topic_settings', []))) {
            $settings = $request->input('topic_settings', []);
            foreach (['category_ids', 'bound_topic_ids', 'fallback_model_ids'] as $key) {
                $settings[$key] ??= [];
            }$request->merge(['topic_settings' => $settings]);
        }
        $data = $request->validate([
            'content_type' => ['required', 'in:topic'], 'name' => ['required', 'string', 'max:200'],
            'target_site_key' => ['required', 'string', 'max:80'], 'title_library_id' => ['nullable', 'integer', 'exists:title_libraries,id'],
            'ai_model_id' => ['nullable', 'integer', 'exists:ai_models,id'], 'topic_limit' => ['required', 'integer', 'between:1,99999'],
            'interval_value' => ['required', 'integer', 'min:1'], 'interval_unit' => ['required', 'in:second,minute,hour,day'],
            'topic_config_version' => [$task ? 'required' : 'nullable', 'integer', 'min:1'], 'status' => ['required', 'in:paused,active'],
            'topic_settings' => ['nullable', 'array:after,template_key,target_count,rules,category_ids,bound_topic_ids,update_existing,auto_maintain,protect_manual,fallback_model_ids,freshness,matching_rules,title_overrides,title_ids'],
            'request_key' => ['nullable', 'uuid'], 'batch_snapshot_key' => ['nullable', 'uuid'],
            'topic_settings.category_ids' => ['nullable', 'array', 'max:100'], 'topic_settings.category_ids.*' => ['integer', 'exists:categories,id'],
        ] + TopicFreshnessService::rules('topic_settings.freshness'));
        $data['publish_interval'] = $data['interval_value'] * ['second' => 1, 'minute' => 60, 'hour' => 3600, 'day' => 86400][$data['interval_unit']];
        foreach (['auto_maintain', 'protect_manual', 'update_existing'] as $flag) {
            $data['topic_settings'][$flag] = $request->boolean('topic_settings.'.$flag);
        }
        $data['topic_settings']['category_ids'] = $request->input('topic_settings.category_ids', []);
        $data['topic_settings']['bound_topic_ids'] = $request->input('topic_settings.bound_topic_ids', []);
        $data['topic_settings']['fallback_model_ids'] = $request->input('topic_settings.fallback_model_ids', []);

        return $data;
    }

    public function create(Admin $actor, array $taskData, array $channelIds, array $cityPolicyInput, ?int $targetProjectId): int
    {
        return DB::transaction(function () use ($taskData, $channelIds, $cityPolicyInput, $targetProjectId, $actor): int {
            $this->distributionOrchestrator->lockTaskChannelSelection(null, $channelIds);
            $createdTask = $this->taskLifecycleService->createTask(
                $taskData,
                (int) $actor->id,
            );
            $createdTaskId = (int) ($createdTask['id'] ?? 0);
            if ($createdTaskId) {
                $taskModel = Task::query()->whereKey($createdTaskId)->firstOrFail();
                if ($targetProjectId !== null && Schema::hasColumn('tasks', 'project_id')) {
                    $taskModel->forceFill(['project_id' => $targetProjectId])->save();
                }
                $this->distributionOrchestrator->syncTaskChannels($taskModel, $channelIds);
                if (Schema::hasTable('task_city_subsite_policies') && $cityPolicyInput['enabled']) {
                    app(CitySubsiteDeliveryService::class)->syncTaskPolicy($taskModel, $cityPolicyInput);
                }
            }

            return $createdTaskId;
        });
    }
}
