<?php

namespace App\Services\Api;

use App\Models\Admin;
use App\Models\Project;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectForms;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\Admin\ProjectService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AccountProjects
{
    public function __construct(private ProjectService $service, private ProjectForms $forms, private ProjectContextResolver $resolver, private AccountTaskPolicy $policy) {}

    private function target(Admin $actor, array $input, bool $lock = false): Project
    {
        $id = Validator::make($input, ['project_id' => 'required|integer|min:1'])->validate()['project_id'];
        $this->policy->scope($actor, $id, $lock);
        $project = Project::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
        abort_unless($this->resolver->canAccessProject($actor, $project), 403);

        return $project;
    }

    private function details(Admin $actor, Project $project): array
    {
        $members = $project->members()->with('admin:id,username,display_name,role')->orderBy('id')->get()->map(fn ($m) => $m->only('id', 'admin_id', 'can_export_leads') + ['admin' => $m->admin?->only('username', 'display_name', 'role')])->all();

        return $project->only('id', 'name', 'slug', 'client_name', 'description', 'status', 'is_default') + [
            'members' => $members, 'channel_ids' => $project->distributionChannelIds(),
            'primary_channel_id' => $project->siteBindings->firstWhere('is_primary_binding', true)?->distribution_channel_id,
            'can_export_leads' => $this->resolver->scopeForProject($actor, $project)->canExportLeads,
        ];
    }

    public function read(Admin $actor, string $op, array $input): array
    {
        if ($op === 'projects.index') {
            AccountManagement::fields($input, ['search', 'status']);
            $filters = Validator::make($input, ['search' => 'sometimes|string|max:255', 'status' => 'sometimes|in:all,active,archived'])->validate();
            [$projects,$snapshots,$stats] = app(ProjectScopedQueryService::class)->projectIndex(
                $this->policy->scope($actor)->availableProjects, trim($filters['search'] ?? ''), $filters['status'] ?? 'all'
            );

            return ['stats' => $stats, 'items' => $projects->map(fn (Project $project) => $project->only('id', 'name', 'slug', 'client_name', 'status', 'is_default') + [
                'site' => $project->primarySiteSummary()['label'] ?? null, 'snapshot' => $snapshots[$project->id],
            ])->values()->all()];
        }
        AccountManagement::fields($input, ['project_id']);
        if ($op === 'projects.options') {
            if (! isset($input['project_id'])) {
                $this->policy->scope($actor);
            }
            $project = isset($input['project_id']) ? $this->target($actor, $input) : null;
            abort_if(! $project && $actor->usesAssignedProjectScope(), 403);
            $options = $this->forms->bindableChannels($project?->id, $actor->usesAssignedProjectScope());
            $existing = $project?->members()->pluck('admin_id')->all() ?? [];

            return ['channels' => $options['hosted']->concat($options['external'])->map(fn ($c) => $c->only('id', 'name', 'domain', 'channel_type'))->values()->all(),
                'candidates' => $actor->usesAssignedProjectScope() ? [] : $this->forms->assignableMembers()->whereNotIn('id', $existing)->map(fn ($a) => $a->only('id', 'username', 'display_name', 'role'))->values()->all()];
        }
        $project = $this->target($actor, $input);
        $data = $this->details($actor, $project);
        if ($op === 'members.list') {
            return ['items' => $data['members']];
        }
        $queries = app(ProjectScopedQueryService::class);
        [$articles,$leads] = $queries->recentProjectActivity($actor, $this->resolver->scopeForProject($actor, $project));
        $project->load('siteBindings.channel', 'siteBindings.hostedSiteProfile');

        return $data + [
            'snapshot' => $queries->snapshotForProject($project),
            'bindings' => $project->siteBindings->map(fn ($binding) => [
                'type' => $binding->binding_type, 'primary' => $binding->is_primary_binding,
                'id' => $binding->distribution_channel_id, 'name' => $binding->channel?->name,
                'domain' => $binding->hostedSiteProfile?->hostname ?: $binding->channel?->domain,
            ])->all(),
            'recent_articles' => $articles->map(fn ($row) => ['title' => $row->title, 'date' => ($row->published_at ?? $row->created_at)?->format('Y-m-d')])->all(),
            'recent_leads' => $leads->map(fn ($row) => ['id' => $row->id, 'form' => $row->form?->name, 'date' => $row->created_at?->format('Y-m-d H:i')])->all(),
        ];
    }

    public function prepare(Admin $actor, string $set, string $op, array $input, bool $lock): array
    {
        abort_unless($set === 'account', 403);
        $creating = $op === 'projects.create';
        if ($creating) {
            $this->policy->scope($actor, null, $lock);
        }
        $project = $creating ? null : $this->target($actor, $input, $lock);
        if ($project) {
            abort_unless($this->resolver->canManageProject($actor, $project), 403);
        }
        $rules = match ($op) {
            'projects.create' => $this->forms->store(),
            'projects.update' => $this->forms->update(),
            'members.add' => $this->forms->storeMember(),
            'members.export' => $this->forms->updateMember(),
            'members.quick-client' => $this->forms->storeQuickClient(),
            default => [],
        };
        if (! $creating) {
            $rules['project_id'] = ['required', 'integer', 'min:1'];
        }
        if (in_array($op, ['members.export', 'members.remove'], true)) {
            $rules['member_id'] = ['required', 'integer', 'min:1'];
        }
        AccountManagement::fields($input, array_filter(array_keys($rules), fn ($key) => ! str_contains($key, '.')));
        $payload = Validator::make($input, $rules)->validate();
        $member = isset($payload['member_id']) ? $project->members()->when($lock, fn ($q) => $q->lockForUpdate())->find($payload['member_id']) : null;
        if (isset($payload['member_id'])) {
            abort_unless($member, 403);
        }
        $before = $project ? $this->details($actor, $project) : [];
        if ($op === 'projects.update') {
            $payload = $this->forms->updatePayload($actor, $project, $payload);
        }
        if ($project?->is_default && (in_array($op, ['projects.archive', 'projects.restore'], true) || ($payload['status'] ?? 'active') === 'archived')) {
            throw ValidationException::withMessages(['status' => '默认项目不能归档']);
        }
        $channels = array_map('intval', $payload['channel_ids'] ?? []);
        if (! empty($payload['primary_channel_id'])) {
            $channels[] = (int) $payload['primary_channel_id'];
        }
        if ($channels) {
            $allowed = $this->forms->bindableChannels($project?->id, $actor->usesAssignedProjectScope());
            if (array_diff($channels, $allowed['hosted']->concat($allowed['external'])->pluck('id')->all())) {
                throw ValidationException::withMessages(['channel_ids' => '渠道当前不可绑定']);
            }
        }
        $safe = array_diff_key($payload, array_flip(['password', 'confirm_password']));

        return ['revision' => [$before, $this->policy->channelRevisions(array_merge($channels, $before['channel_ids'] ?? []))], 'impact' => ['before' => $before, 'input' => $safe],
            'execute' => function () use ($actor, $project, $op, $payload, $member) {
                $export = (bool) ($payload['can_export_leads'] ?? false);
                if (str_starts_with($op, 'projects.')) {
                    $saved = match ($op) {
                        'projects.create' => $this->service->createProject($actor, $payload),
                        'projects.update' => $this->service->updateProject($actor, $project, $payload),
                        default => $this->service->toggleStatus($project, $op === 'projects.archive' ? 'archived' : 'active'),
                    };

                    return ['project_id' => $saved->id, 'status' => $saved->fresh()->status];
                }
                if ($op === 'members.remove') {
                    $this->service->removeMember($project, $member);

                    return ['project_id' => $project->id, 'member_id' => $member->id, 'removed' => ! $project->members()->whereKey($member->id)->exists()];
                }
                $saved = match ($op) {
                    'members.add' => $this->service->addMember($actor, $project, $payload['admin_id'], $export),
                    'members.export' => $this->service->updateMember($project, $member, $export),
                    'members.quick-client' => $this->service->createQuickClientAndAssign($actor, $project, $payload + ['can_export_leads' => $export]),
                };

                return ['project_id' => $project->id, 'member_id' => $saved->id] + $saved->fresh()->only('admin_id', 'can_export_leads');
            }];
    }
}
