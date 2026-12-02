<?php

namespace App\Services\Admin;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\DistributionChannel;
use App\Models\HostedSiteProfile;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectSiteBinding;
use App\Support\AdminWeb;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class ProjectService
{
    public function ensureDefaultProject(): Project
    {
        $existing = Project::query()
            ->with(['siteBindings.channel', 'siteBindings.hostedSiteProfile'])
            ->where('is_default', true)
            ->first();

        if ($existing instanceof Project) {
            $this->ensurePrimaryBinding($existing);

            return $existing->refresh()->load(['siteBindings.channel', 'siteBindings.hostedSiteProfile']);
        }

        try {
            return DB::transaction(function (): Project {
                $locked = Project::query()->where('is_default', true)->lockForUpdate()->first();
                if ($locked instanceof Project) {
                    $this->ensurePrimaryBinding($locked);

                    return $locked->load(['siteBindings.channel', 'siteBindings.hostedSiteProfile']);
                }

                $siteName = trim(AdminWeb::siteName()) ?: (trim((string) config('geoflow.site_name', 'GEOFlow')) ?: 'GEOFlow');
                $project = Project::query()->create([
                    'name' => $siteName,
                    'slug' => Project::DEFAULT_SLUG,
                    'client_name' => null,
                    'description' => null,
                    'status' => Project::STATUS_ACTIVE,
                    'is_default' => true,
                    'created_by_admin_id' => null,
                ]);

                $this->ensurePrimaryBinding($project);

                return $project->load(['siteBindings.channel', 'siteBindings.hostedSiteProfile']);
            });
        } catch (UniqueConstraintViolationException) {
            $project = Project::query()->where('is_default', true)->firstOrFail();
            $this->ensurePrimaryBinding($project);

            return $project->load(['siteBindings.channel', 'siteBindings.hostedSiteProfile']);
        }
    }

    /**
     * @param  array{name:string,slug?:?string,client_name?:?string,description?:?string,channel_ids?:list<int>,primary_channel_id?:?int,member_ids?:list<int>}  $payload
     */
    public function createProject(Admin $actor, array $payload): Project
    {
        return DB::transaction(function () use ($actor, $payload): Project {
            $slug = $this->resolveUniqueSlug((string) ($payload['slug'] ?? ''), (string) $payload['name']);

            $project = Project::query()->create([
                'name' => trim((string) $payload['name']),
                'slug' => $slug,
                'client_name' => $this->nullableTrim($payload['client_name'] ?? null),
                'description' => $this->nullableTrim($payload['description'] ?? null),
                'status' => Project::STATUS_ACTIVE,
                'is_default' => false,
                'created_by_admin_id' => (int) $actor->getKey(),
            ]);

            $channelIds = $this->normalizeIds($payload['channel_ids'] ?? []);
            $primaryChannelId = isset($payload['primary_channel_id']) && is_numeric($payload['primary_channel_id'])
                ? (int) $payload['primary_channel_id']
                : null;
            if ($primaryChannelId !== null && $primaryChannelId > 0 && ! in_array($primaryChannelId, $channelIds, true)) {
                array_unshift($channelIds, $primaryChannelId);
            }

            $this->syncChannelBindings($project, $channelIds, $primaryChannelId);

            if ($actor->usesAssignedProjectScope()) {
                ProjectMember::query()->firstOrCreate(
                    ['project_id' => (int) $project->id, 'admin_id' => (int) $actor->id],
                    ['can_export_leads' => true, 'assigned_by_admin_id' => (int) $actor->id],
                );
            }

            if (array_key_exists('member_ids', $payload)) {
                $this->assignInitialMembers($actor, $project, $this->normalizeIds($payload['member_ids'] ?? []));
            }

            return $project->load(['siteBindings.channel', 'siteBindings.hostedSiteProfile', 'members.admin']);
        });
    }

    /**
     * @param  array{name:string,slug?:?string,client_name?:?string,description?:?string,status?:?string,channel_ids?:list<int>,primary_channel_id?:?int}  $payload
     */
    public function updateProject(Admin $actor, Project $project, array $payload): Project
    {
        return DB::transaction(function () use ($project, $payload): Project {
            /** @var Project $locked */
            $locked = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();

            $nextStatus = $locked->is_default
                ? Project::STATUS_ACTIVE
                : (in_array((string) ($payload['status'] ?? $locked->status), [Project::STATUS_ACTIVE, Project::STATUS_ARCHIVED], true)
                    ? (string) ($payload['status'] ?? $locked->status)
                    : Project::STATUS_ACTIVE);

            $nextSlug = $locked->is_default
                ? (string) $locked->slug
                : $this->resolveUniqueSlug((string) ($payload['slug'] ?? $locked->slug), (string) $payload['name'], (int) $locked->id);

            $locked->forceFill([
                'name' => trim((string) $payload['name']),
                'slug' => $nextSlug,
                'client_name' => $this->nullableTrim($payload['client_name'] ?? null),
                'description' => $this->nullableTrim($payload['description'] ?? null),
                'status' => $nextStatus,
            ])->save();

            if (array_key_exists('channel_ids', $payload)) {
                $channelIds = $this->normalizeIds($payload['channel_ids'] ?? []);
                $primaryChannelId = isset($payload['primary_channel_id']) && is_numeric($payload['primary_channel_id'])
                    ? (int) $payload['primary_channel_id']
                    : null;
                if ($primaryChannelId !== null && $primaryChannelId > 0 && ! in_array($primaryChannelId, $channelIds, true)) {
                    array_unshift($channelIds, $primaryChannelId);
                }
                $this->syncChannelBindings($locked, $channelIds, $primaryChannelId);
            }

            if ($locked->is_default) {
                $this->ensurePrimaryBinding($locked);
            }

            return $locked->load(['siteBindings.channel', 'siteBindings.hostedSiteProfile', 'members.admin']);
        });
    }

    public function toggleStatus(Project $project, string $targetStatus): Project
    {
        return DB::transaction(function () use ($project, $targetStatus): Project {
            /** @var Project $locked */
            $locked = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->is_default) {
                throw new DomainException(__('admin.projects.error.cannot_archive_default'));
            }

            $status = $targetStatus === Project::STATUS_ARCHIVED
                ? Project::STATUS_ARCHIVED
                : Project::STATUS_ACTIVE;

            $locked->forceFill(['status' => $status])->save();

            return $locked->refresh();
        });
    }

    public function addMember(Admin $actor, Project $project, int $targetAdminId, bool $canExportLeads = true): ProjectMember
    {
        return DB::transaction(function () use ($actor, $project, $targetAdminId, $canExportLeads): ProjectMember {
            /** @var Admin $target */
            $target = Admin::query()->whereKey($targetAdminId)->firstOrFail();
            if ($target->isSuperAdmin()) {
                throw new DomainException(__('admin.projects.error.super_admin_implicit'));
            }

            return ProjectMember::query()->updateOrCreate(
                [
                    'project_id' => (int) $project->id,
                    'admin_id' => (int) $target->id,
                ],
                [
                    'can_export_leads' => $canExportLeads,
                    'assigned_by_admin_id' => (int) $actor->id,
                ],
            );
        });
    }

    /**
     * Quick-create a client account directly inside a project and attach membership.
     * Clients have zero AI execution/API token access, so both super_admin and admin can safely onboard them.
     *
     * @param  array{username:string,display_name?:?string,email?:?string,password:string,can_export_leads?:bool}  $payload
     */
    public function createQuickClientAndAssign(Admin $actor, Project $project, array $payload): ProjectMember
    {
        return DB::transaction(function () use ($actor, $project, $payload): ProjectMember {
            $client = new Admin;
            $client->forceFill([
                'username' => trim((string) $payload['username']),
                'display_name' => trim((string) ($payload['display_name'] ?? '')),
                'email' => trim((string) ($payload['email'] ?? '')),
                'password' => (string) $payload['password'],
                'role' => AdminRole::Client->value,
                'project_scope_mode' => 'assigned',
                'status' => 'active',
                'created_by' => (int) $actor->id,
                'shared_ai_config_owner_id' => null,
                'ai_config_access_version' => 1,
            ])->save();

            return ProjectMember::query()->create([
                'project_id' => (int) $project->id,
                'admin_id' => (int) $client->id,
                'can_export_leads' => (bool) ($payload['can_export_leads'] ?? true),
                'assigned_by_admin_id' => (int) $actor->id,
            ]);
        });
    }

    public function updateMember(Project $project, ProjectMember $member, bool $canExportLeads): ProjectMember
    {
        if ((int) $member->project_id !== (int) $project->id) {
            throw new DomainException(__('admin.projects.error.member_not_found'));
        }

        $member->forceFill(['can_export_leads' => $canExportLeads])->save();

        return $member->refresh();
    }

    public function removeMember(Project $project, ProjectMember $member): void
    {
        if ((int) $member->project_id !== (int) $project->id) {
            throw new DomainException(__('admin.projects.error.member_not_found'));
        }

        $member->delete();
    }

    /** @param list<int> $projectIds */
    public function syncUserProjects(Admin $actor, Admin $target, array $projectIds): void
    {
        if ($target->isSuperAdmin() || ! Schema::hasTable('project_members')) {
            return;
        }

        $validProjectIds = Project::query()
            ->whereIn('id', $this->normalizeIds($projectIds))
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        DB::transaction(function () use ($actor, $target, $validProjectIds): void {
            ProjectMember::query()
                ->where('admin_id', (int) $target->id)
                ->whereNotIn('project_id', $validProjectIds === [] ? [-1] : $validProjectIds)
                ->delete();

            foreach ($validProjectIds as $projectId) {
                ProjectMember::query()->firstOrCreate(
                    [
                        'project_id' => $projectId,
                        'admin_id' => (int) $target->id,
                    ],
                    [
                        'can_export_leads' => true,
                        'assigned_by_admin_id' => (int) $actor->id,
                    ],
                );
            }
        });
    }

    /**
     * Sync channel bindings inside the active transaction while honoring DistributionChannel Deletion Safety:
     * lock every touched channel row and reject channels in `deleting` state or owned by another project.
     *
     * @param  list<int>  $channelIds
     */
    private function syncChannelBindings(Project $project, array $channelIds, ?int $primaryChannelId): void
    {
        $existingChannelIds = ProjectSiteBinding::query()
            ->where('project_id', (int) $project->id)
            ->whereNotNull('distribution_channel_id')
            ->pluck('distribution_channel_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $allTouchedChannelIds = array_values(array_unique(array_merge($existingChannelIds, $channelIds)));
        sort($allTouchedChannelIds);

        $lockedChannels = $allTouchedChannelIds === []
            ? collect()
            : DistributionChannel::query()
                ->with('hostedSiteProfile')
                ->whereIn('id', $allTouchedChannelIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

        foreach ($channelIds as $channelId) {
            /** @var DistributionChannel|null $channel */
            $channel = $lockedChannels->get($channelId);
            if (! $channel instanceof DistributionChannel) {
                throw new DomainException(__('admin.projects.error.channel_not_found'));
            }
            if ((string) $channel->status === DistributionChannel::STATUS_DELETING) {
                throw new DomainException(__('admin.projects.error.channel_deleting', ['name' => $channel->name]));
            }

            $existingOwnerBinding = ProjectSiteBinding::query()
                ->where('distribution_channel_id', $channelId)
                ->where('project_id', '!=', (int) $project->id)
                ->lockForUpdate()
                ->first();
            if ($existingOwnerBinding instanceof ProjectSiteBinding) {
                throw new DomainException(__('admin.projects.error.channel_already_bound', ['name' => $channel->name]));
            }
        }

        // Remove unbound channel rows (never remove the primary site binding on default project).
        ProjectSiteBinding::query()
            ->where('project_id', (int) $project->id)
            ->where('binding_type', '!=', ProjectSiteBinding::TYPE_PRIMARY)
            ->whereNotIn('distribution_channel_id', $channelIds === [] ? [-1] : $channelIds)
            ->delete();

        $effectivePrimaryChannelId = null;
        if (! $project->is_default && $channelIds !== []) {
            $effectivePrimaryChannelId = ($primaryChannelId !== null && in_array($primaryChannelId, $channelIds, true))
                ? $primaryChannelId
                : $channelIds[0];
        }

        foreach ($channelIds as $channelId) {
            /** @var DistributionChannel $channel */
            $channel = $lockedChannels->get($channelId);
            $hostedProfile = $channel->hostedSiteProfile;
            $isHosted = $channel->channel_type === DistributionChannel::TYPE_HOSTED_SITE
                && $hostedProfile instanceof HostedSiteProfile;

            $bindingType = $isHosted
                ? ProjectSiteBinding::TYPE_HOSTED_SITE
                : ProjectSiteBinding::TYPE_DISTRIBUTION_CHANNEL;
            $bindingKey = $isHosted
                ? ProjectSiteBinding::bindingKeyForHostedSite((int) $hostedProfile->id)
                : ProjectSiteBinding::bindingKeyForChannel($channelId);

            try {
                ProjectSiteBinding::query()->updateOrCreate(
                    [
                        'project_id' => (int) $project->id,
                        'distribution_channel_id' => $channelId,
                    ],
                    [
                        'binding_type' => $bindingType,
                        'binding_key' => $bindingKey,
                        'hosted_site_profile_id' => $isHosted ? (int) $hostedProfile->id : null,
                        'is_primary_binding' => $effectivePrimaryChannelId === $channelId,
                    ],
                );
            } catch (UniqueConstraintViolationException) {
                throw new DomainException(__('admin.projects.error.channel_already_bound', ['name' => $channel->name]));
            }
        }
    }

    private function ensurePrimaryBinding(Project $project): void
    {
        ProjectSiteBinding::query()->firstOrCreate(
            ['binding_key' => ProjectSiteBinding::bindingKeyForPrimary()],
            [
                'project_id' => (int) $project->id,
                'binding_type' => ProjectSiteBinding::TYPE_PRIMARY,
                'distribution_channel_id' => null,
                'hosted_site_profile_id' => null,
                'is_primary_binding' => true,
            ],
        );
    }

    /** @param list<int> $memberIds */
    private function assignInitialMembers(Admin $actor, Project $project, array $memberIds): void
    {
        if ($memberIds === []) {
            return;
        }

        $admins = Admin::query()
            ->whereIn('id', $memberIds)
            ->get(['id', 'role']);

        foreach ($admins as $target) {
            if ($target->isSuperAdmin()) {
                continue;
            }
            ProjectMember::query()->firstOrCreate(
                ['project_id' => (int) $project->id, 'admin_id' => (int) $target->id],
                ['can_export_leads' => true, 'assigned_by_admin_id' => (int) $actor->id],
            );
        }
    }

    private function resolveUniqueSlug(string $requestedSlug, string $name, ?int $ignoreProjectId = null): string
    {
        $base = Str::slug(trim($requestedSlug) !== '' ? $requestedSlug : $name);
        if ($base === '') {
            $base = 'project-'.strtolower(Str::random(6));
        }
        $base = Str::limit($base, 68, '');

        $candidate = $base;
        $suffix = 2;
        while (Project::query()
            ->where('slug', $candidate)
            ->when($ignoreProjectId !== null, static fn ($query) => $query->whereKeyNot($ignoreProjectId))
            ->exists()) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function nullableTrim(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<int>
     */
    private function normalizeIds(array $ids): array
    {
        $normalized = [];
        foreach ($ids as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $normalized[] = (int) $id;
            }
        }

        return array_values(array_unique($normalized));
    }
}
