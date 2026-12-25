<?php

namespace App\Services\Admin;

use App\Enums\AdminRole;
use App\Models\Admin;

final class AdminAuthorizationService
{
    /**
     * Role capability matrix. Every backend route guard and UI navigation filter
     * delegates here so permission boundaries stay consistent across V2/V3/API.
     *
     * @var array<string, list<AdminRole>>
     */
    private const PERMISSIONS = [
        'projects.view' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff, AdminRole::Client],
        'projects.manage' => [AdminRole::SuperAdmin, AdminRole::Admin],
        'projects.members.manage' => [AdminRole::SuperAdmin, AdminRole::Admin],
        'dashboard.view' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff],
        'analytics.view' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff, AdminRole::Client],
        'analytics.distribution.view' => [AdminRole::SuperAdmin],
        'analytics.ai_visibility.manage' => [AdminRole::SuperAdmin],
        'tasks.view' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff],
        'tasks.manage' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff],
        'tasks.purge' => [AdminRole::SuperAdmin, AdminRole::Admin],
        'articles.view' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff, AdminRole::Client],
        'articles.manage' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff],
        'articles.quality.force_release' => [AdminRole::SuperAdmin, AdminRole::Admin],
        'articles.quality.release_blocked' => [AdminRole::SuperAdmin],
        'topics.view' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff, AdminRole::Client],
        'topics.manage' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff],
        'manual_publications.access' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff],
        'materials.view' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff],
        'materials.manage' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff],
        'materials.delete_library' => [AdminRole::SuperAdmin, AdminRole::Admin],
        'distribution.manage' => [AdminRole::SuperAdmin],
        'link_pool.view' => [AdminRole::SuperAdmin, AdminRole::Admin],
        'ai_workspace.access' => [AdminRole::SuperAdmin, AdminRole::Admin],
        'ai_config.manage' => [AdminRole::SuperAdmin, AdminRole::Admin],
        'site_settings.manage' => [AdminRole::SuperAdmin, AdminRole::Admin],
        'lead_forms.manage' => [AdminRole::SuperAdmin, AdminRole::Admin],
        'leads.view' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff, AdminRole::Client],
        'leads.manage' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff],
        'browser_clients.manage' => [AdminRole::SuperAdmin, AdminRole::Admin, AdminRole::Staff],
        'admin_users.manage' => [AdminRole::SuperAdmin],
        'api_tokens.manage' => [AdminRole::SuperAdmin],
        'activity_logs.view' => [AdminRole::SuperAdmin],
        'system_updates.manage' => [AdminRole::SuperAdmin],
    ];

    /**
     * @var array<string, string>
     */
    private const MODULE_PERMISSIONS = [
        'ai-workspace' => 'ai_workspace.access',
        'ai_agents' => 'ai_workspace.access',
        'projects' => 'projects.view',
        'dashboard' => 'analytics.view',
        'tasks' => 'tasks.view',
        'articles' => 'articles.view',
        'materials' => 'materials.view',
        'distribution' => 'distribution.manage',
        'link_pool' => 'link_pool.view',
        'ai_config' => 'ai_config.manage',
        'site_settings' => 'site_settings.manage',
    ];

    /**
     * @var array<string, string>
     */
    private const SETTINGS_SECTION_PERMISSIONS = [
        'site' => 'site_settings.manage',
        'theme' => 'site_settings.manage',
        'forms' => 'lead_forms.manage',
        'users' => 'admin_users.manage',
        'security' => 'site_settings.manage',
        'updates' => 'system_updates.manage',
    ];

    public function permissionsFor(Admin $actor): array
    {
        return array_values(array_filter(array_keys(self::PERMISSIONS), fn ($key) => $this->allows($actor, $key)));
    }

    public function allows(?Admin $admin, string $permission): bool
    {
        if (! $admin instanceof Admin) {
            return false;
        }

        $status = $admin->status;
        if ($status !== null && (string) $status !== 'active') {
            return false;
        }

        $allowedRoles = self::PERMISSIONS[$permission] ?? null;
        if ($allowedRoles === null) {
            return false;
        }

        return in_array($admin->adminRole(), $allowedRoles, true);
    }

    public function canAccessModule(?Admin $admin, string $moduleKey): bool
    {
        if (! $admin instanceof Admin) {
            return false;
        }

        if ($moduleKey === 'link_pool' && $admin->canManageProtectedWorkflows()) {
            return false;
        }

        $permission = self::MODULE_PERMISSIONS[$moduleKey] ?? null;
        if ($permission === null) {
            return false;
        }

        return $this->allows($admin, $permission);
    }

    public function canAccessSettingsSection(?Admin $admin, string $sectionKey): bool
    {
        $permission = self::SETTINGS_SECTION_PERMISSIONS[$sectionKey] ?? null;
        if ($permission === null) {
            return false;
        }

        return $this->allows($admin, $permission);
    }

    public function canAccessAiConfiguratorSection(?Admin $admin, string $sectionKey): bool
    {
        if (! $this->allows($admin, 'ai_config.manage')) {
            return false;
        }

        if ($sectionKey === 'sources') {
            return $admin instanceof Admin && $admin->canManageProtectedWorkflows();
        }

        return true;
    }

    public function canAccessLeadsSubnav(?Admin $admin): bool
    {
        return $this->allows($admin, 'leads.view');
    }
}
