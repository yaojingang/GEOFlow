<?php

namespace App\Services\Admin;

use App\Ai\Workspace\AiPayloadDigest;
use App\Exceptions\DistributionTaskRevisionMismatch;
use App\Models\Admin;
use App\Models\ChinaRegion;
use App\Models\DistributionChannel;
use App\Models\Task;
use App\Models\TaskCitySubsitePolicy;
use App\Services\CitySubsites\CitySubsiteDeliveryService;
use App\Services\GeoFlow\DistributionOrchestrator;
use App\Services\GeoFlow\TaskLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class TaskDeliveryEditor
{
    public function __construct(private DistributionOrchestrator $distribution, private TaskLifecycleService $tasks) {}

    /** In addition to distribution safety, protect the editable form and city routing configuration. */
    public function editRevision(Task $task): string
    {
        $city = Schema::hasTable('task_city_subsite_policies') && Schema::hasTable('task_city_subsite_targets')
            ? $task->citySubsitePolicy()->first() : null;
        $payload = [
            'id' => (int) $task->id,
            'configuration' => $task->only(['project_id', 'name', 'distribution_strategy', 'need_review', 'title_library_id', 'prompt_id', 'ai_model_id', 'model_selection_mode', 'article_limit', 'draft_limit', 'publish_interval', 'author_id', 'category_mode', 'fixed_category_id']),
            'city' => $city?->only(['enabled', 'config_id', 'scope_mode', 'allowed_levels', 'routing_strategy', 'targets_per_article', 'localization_mode', 'title_template', 'daily_limit_per_subsite']),
            'targets' => $city?->targets()->orderBy('id')->get(['target_type', 'region_adcode', 'city_subsite_id', 'include_descendants'])->toArray(),
            'channels' => $task->distributionChannels()->pluck('distribution_channels.id')->all(),
        ];

        return AiPayloadDigest::make($payload);
    }

    public function channelIds(Admin $actor): array
    {
        return app(ProjectContextResolver::class)->visibleProjects($actor, true, false)->flatMap(fn ($project) => $project->distributionChannelIds())->unique()->values()->all();
    }

    public function channels(Admin $actor): array
    {
        $channelQuery = DistributionChannel::query()
            ->select(['id', 'name', 'domain'])
            ->where('status', 'active')
            ->when(
                $actor->isSuperAdmin() !== true,
                fn ($query) => $query->where('channel_type', '!=', DistributionChannel::TYPE_HOSTED_SITE)
            );
        if ($actor->usesAssignedProjectScope()) {
            $allowedChannelIds = $this->channelIds($actor);
            if ($allowedChannelIds === []) {
                $channelQuery->whereRaw('1 = 0');
            } else {
                $channelQuery->whereIn('id', $allowedChannelIds);
            }
        }

        return $channelQuery
            ->orderBy('name')
            ->get()
            ->map(static fn (DistributionChannel $row): array => [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'domain' => (string) $row->domain,
            ])
            ->all();
    }

    public function assertManageable(Admin $actor, int $taskId): void
    {
        if ($actor->isSuperAdmin() === true) {
            return;
        }

        $hasHostedChannel = Task::query()
            ->whereKey($taskId)
            ->where(fn ($query) => $query->whereHas('distributionChannels', fn ($channels) => $channels->where(
                'channel_type', DistributionChannel::TYPE_HOSTED_SITE
            ))->orWhere(fn ($topics) => $topics->where('content_type', 'topic')->where('target_site_key', '!=', 'primary')))
            ->exists();
        abort_if($hasHostedChannel, 403);
    }

    public function save(Admin $actor, int $taskId, array $data, array $channels, string $revision, array $city, ?string $editRevision = null): void
    {
        DB::transaction(function () use ($actor, $taskId, $data, $channels, $revision, $city, $editRevision): void {
            $this->distribution->lockTaskChannelSelection($taskId, $channels);
            $this->distribution->assertTaskRevision($taskId, $revision);
            if ($editRevision !== null && ! hash_equals($editRevision, $this->editRevision(Task::query()->findOrFail($taskId)))) {
                throw new DistributionTaskRevisionMismatch('任务配置已变化，请刷新后重新核对。');
            }
            $this->validateHostedChannelContract($actor, $data, $channels);
            if ($actor->usesAssignedProjectScope() && array_diff($channels, $this->channelIds($actor))) {
                abort(403);
            }
            $this->tasks->updateTask($taskId, $data, $actor->isSuperAdmin(), (int) $actor->id);
            $task = Task::query()->findOrFail($taskId);
            $this->distribution->syncTaskChannels($task, $channels);
            if (Schema::hasTable('task_city_subsite_policies')) {
                app(CitySubsiteDeliveryService::class)->syncTaskPolicy($task, $city);
            }
        });
    }

    public function validateHostedChannelContract(Admin $actor, array $taskData, array $channelIds): void
    {
        if ($channelIds === []) {
            return;
        }

        $hostedCount = DistributionChannel::query()
            ->whereIn('id', $channelIds)
            ->where('channel_type', DistributionChannel::TYPE_HOSTED_SITE)
            ->count();
        if ($hostedCount > 0 && $actor->isSuperAdmin() !== true) {
            throw ValidationException::withMessages([
                'distribution_channel_ids' => '托管站点只能由超级管理员绑定到任务。',
            ]);
        }
        if ($hostedCount > 1) {
            throw ValidationException::withMessages([
                'distribution_channel_ids' => '阶段一任务最多只能绑定一个托管站点。',
            ]);
        }
        if ($hostedCount === 1 && (string) ($taskData['publish_scope'] ?? '') !== 'distribution_only') {
            throw ValidationException::withMessages([
                'publish_scope' => '绑定托管站点的任务必须使用仅发布到渠道站点。',
            ]);
        }
    }

    public function extractCitySubsitePolicyInput(Request $request, string $publishScope): array
    {
        $enabled = ! Task::disablesDistributionScope($publishScope) && $request->boolean('city_subsite_enabled');
        $scopeMode = (string) $request->input('city_scope_mode', TaskCitySubsitePolicy::SCOPE_ALL_ONLINE);
        $adcodes = array_values(array_unique(array_filter(array_map('strval', (array) $request->input('city_region_adcodes', [])))));

        if ($enabled && $scopeMode === TaskCitySubsitePolicy::SCOPE_SELECTED_REGIONS && $adcodes === []) {
            throw ValidationException::withMessages([
                'city_region_adcodes' => '选择按省/市/县分发时，请至少勾选一个目标省、市或区县。',
            ]);
        }

        return [
            'enabled' => $enabled,
            'scope_mode' => $scopeMode,
            'allowed_levels' => array_map('intval', (array) $request->input('city_allowed_levels', [])),
            'routing_strategy' => (string) $request->input('city_routing_strategy', TaskCitySubsitePolicy::ROUTING_RANDOM_BALANCED),
            'targets_per_article' => max(1, min(50, $request->integer('city_targets_per_article', 1))),
            'localization_mode' => (string) $request->input('city_localization_mode', TaskCitySubsitePolicy::LOCALIZATION_AS_IS),
            'title_template' => trim((string) $request->input('city_title_template', '')) ?: null,
            'daily_limit_per_subsite' => $request->filled('city_daily_limit_per_subsite') ? max(1, $request->integer('city_daily_limit_per_subsite')) : null,
            'region_adcodes' => $adcodes,
        ];
    }

    public function presentCitySubsitePolicy(?Task $task): array
    {
        $policy = $task && Schema::hasTable('task_city_subsite_policies')
            ? $task->citySubsitePolicy()->with('targets')->first()
            : null;

        $selectedAdcodes = $policy
            ? $policy->targets->pluck('region_adcode')->filter()->map('strval')->values()->all()
            : [];
        $selectedLabels = [];
        if ($selectedAdcodes !== [] && Schema::hasTable('china_regions')) {
            foreach (ChinaRegion::query()->whereIn('adcode', $selectedAdcodes)->get(['adcode', 'name', 'level', 'province_short_name']) as $r) {
                $selectedLabels[$r->adcode] = $r->level === 1
                    ? $r->name.'（全省）'
                    : $r->province_short_name.' · '.$r->name;
            }
        }

        return [
            'enabled' => (bool) ($policy?->enabled ?? false),
            'scope_mode' => (string) ($policy?->scope_mode ?? TaskCitySubsitePolicy::SCOPE_ALL_ONLINE),
            'allowed_levels' => (array) ($policy?->allowed_levels ?? [2]),
            'routing_strategy' => (string) ($policy?->routing_strategy ?? TaskCitySubsitePolicy::ROUTING_RANDOM_BALANCED),
            'targets_per_article' => (int) ($policy?->targets_per_article ?? 1),
            'localization_mode' => (string) ($policy?->localization_mode ?? TaskCitySubsitePolicy::LOCALIZATION_AS_IS),
            'title_template' => (string) ($policy?->title_template ?? '{city_short}{title}'),
            'daily_limit_per_subsite' => $policy?->daily_limit_per_subsite,
            'region_adcodes' => $selectedAdcodes,
            'region_labels' => $selectedLabels,
            'sync_source_config' => is_array($policy?->sync_source_config) ? $policy->sync_source_config : [
                'category_ids' => [],
                'source_task_ids' => [],
                'batch_size' => 3,
                'skip_already_synced' => true,
            ],
        ];
    }
}
