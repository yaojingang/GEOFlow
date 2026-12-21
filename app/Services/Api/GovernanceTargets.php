<?php

namespace App\Services\Api;

use App\Models\Admin;
use App\Models\ProjectMember;
use App\Models\SensitiveWord;
use App\Services\Admin\AdminAiDependencyInspector;
use App\Services\SystemUpdater\RecoveryState;
use App\Support\Api\GovernanceCatalog;
use Laravel\Sanctum\PersonalAccessToken;

final class GovernanceTargets
{
    public function revision(string $op, array $args, bool $lock): string
    {
        $target = $args['target'];
        $form = $args['form'];
        $spec = $args['spec'];
        $fields = GovernanceCatalog::inputs($op, $spec);
        AccountManagement::fields($form, [...$fields['form_fields'], ...($fields['credentials_file'] ?? [])]);
        $state = [];
        if (isset($target['adminId'])) {
            $admin = Admin::query()->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($target['adminId']);
            $state[] = $admin->only(['username', 'display_name', 'email', 'role', 'status', 'project_scope_mode', 'auth_version', 'ai_config_access_version', 'shared_ai_config_owner_id']);
            $state[] = ProjectMember::where('admin_id', $admin->id)->when($lock, fn ($query) => $query->lockForUpdate())->orderBy('project_id')->get(['project_id', 'can_export_leads'])->toArray();
            if ($op === 'content.admins.delete') {
                $state[] = app(AdminAiDependencyInspector::class)->deletionDependencies($admin)->counts();
            }
        }
        if (isset($target['tokenId'])) {
            $state[] = PersonalAccessToken::query()->where('tokenable_type', Admin::class)->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($target['tokenId'])->only(['id', 'name', 'abilities', 'tokenable_id', 'expires_at']);
        }
        if (isset($target['wordId'])) {
            $state[] = SensitiveWord::query()->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($target['wordId'])->getRawOriginal();
        }
        if (str_starts_with($op, 'content.updater.')) {
            $state[] = app(RecoveryState::class)->assertHttpReady();
        }
        if ($op === 'content.admins.status.update') {
            validator($form, ['next_status' => 'required|in:active,inactive'])->validate();
        }

        return hash('sha256', serialize($state));
    }
}
