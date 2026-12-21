<?php

namespace App\Services\Admin;

use App\Models\Admin;
use App\Models\DistributionChannel;
use App\Models\Project;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class ProjectForms
{
    public function store(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_-]*$/'],
            'client_name' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'primary_channel_id' => ['nullable', 'integer', 'min:1'],
            'channel_ids' => ['nullable', 'array'],
            'channel_ids.*' => ['integer', 'min:1'],
            'member_ids' => ['nullable', 'array'],
            'member_ids.*' => ['integer', 'min:1'],
        ];
    }

    public function updatePayload(Admin $admin, Project $project, array $payload): array
    {
        $payload['channel_ids'] = $payload['channel_ids'] ?? [];
        if ($admin->usesAssignedProjectScope()) {
            $currentChannelIds = $project->distributionChannelIds();
            $submittedChannelIds = array_map('intval', $payload['channel_ids']);
            if (! empty($payload['primary_channel_id'])) {
                $submittedChannelIds[] = (int) $payload['primary_channel_id'];
            }
            if (array_diff($submittedChannelIds, $currentChannelIds) !== []) {
                abort(403, 'Forbidden');
            }
        }

        return $payload;
    }

    public function update(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_-]*$/'],
            'client_name' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', Rule::in([Project::STATUS_ACTIVE, Project::STATUS_ARCHIVED])],
            'primary_channel_id' => ['nullable', 'integer', 'min:1'],
            'channel_ids' => ['nullable', 'array'],
            'channel_ids.*' => ['integer', 'min:1'],
        ];
    }

    public function storeMember(): array
    {
        return [
            'admin_id' => ['required', 'integer', 'exists:admins,id'],
            'can_export_leads' => ['sometimes', 'boolean'],
        ];
    }

    public function storeQuickClient(): array
    {
        return [
            'username' => [
                'required',
                'string',
                'regex:/^[A-Za-z0-9_.-]{3,50}$/',
                Rule::unique((new Admin)->getTable(), 'username'),
            ],
            'display_name' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:191'],
            'password' => ['required', 'string', 'min:8', 'same:confirm_password'],
            'confirm_password' => ['required', 'string', 'min:8'],
            'can_export_leads' => ['sometimes', 'boolean'],
        ];
    }

    public function updateMember(): array
    {
        return [
            'can_export_leads' => ['required', 'boolean'],
        ];
    }

    public function bindableChannels(?int $editingProjectId = null, bool $onlyCurrentProject = false): array
    {
        if (! Schema::hasTable('distribution_channels')) {
            return ['hosted' => collect(), 'external' => collect()];
        }

        $channels = DistributionChannel::query()
            ->with(['hostedSiteProfile', 'projectBinding.project:id,name'])
            ->where('status', '!=', DistributionChannel::STATUS_DELETING)
            ->orderByDesc('id')
            ->get()
            ->filter(static function (DistributionChannel $channel) use ($editingProjectId, $onlyCurrentProject): bool {
                $boundProjectId = $channel->projectBinding?->project_id;
                if ($onlyCurrentProject) {
                    return $editingProjectId !== null && (int) $boundProjectId === $editingProjectId;
                }

                return $boundProjectId === null || ($editingProjectId !== null && (int) $boundProjectId === $editingProjectId);
            })
            ->values();

        return [
            'hosted' => $channels->filter(static fn (DistributionChannel $c): bool => $c->channel_type === DistributionChannel::TYPE_HOSTED_SITE)->values(),
            'external' => $channels->filter(static fn (DistributionChannel $c): bool => $c->channel_type !== DistributionChannel::TYPE_HOSTED_SITE)->values(),
        ];
    }

    /**
     * @return Collection<int, Admin>
     */
    public function assignableMembers(): Collection
    {
        return Admin::query()
            ->where('status', 'active')
            ->whereRaw("LOWER(COALESCE(role, 'admin')) NOT IN ('super_admin', 'superadmin')")
            ->orderByRaw("CASE LOWER(COALESCE(role, 'admin')) WHEN 'admin' THEN 0 WHEN 'staff' THEN 1 WHEN 'client' THEN 2 ELSE 3 END")
            ->orderBy('username')
            ->get(['id', 'username', 'display_name', 'email', 'role', 'project_scope_mode', 'status']);
    }
}
