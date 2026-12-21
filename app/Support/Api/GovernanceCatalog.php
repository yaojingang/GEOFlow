<?php

namespace App\Support\Api;

final class GovernanceCatalog
{
    // Only the Web recovery controls and reviewed reads may run with workers held.
    public const HELD_ACTIONS = [
        'content.dashboard.list', 'content.system-updates.list', 'content.system-updates.history.run.show',
        'content.system-updates.history.backup.show', 'content.updater.bootstrap.download', 'content.updater.bootstrap.prepare',
        'content.updater.bootstrap.verify', 'content.updater.status', 'content.updater.plan', 'content.updater.operations.create',
    ];

    public const RETIRED = [
        'system-updates.updater.backup',
        'system-updates.updater.plan',
        'system-updates.updater.rollback',
        'system-updates.updater.switch-back',
        'system-updates.updater.update',
    ];

    public const ROUTES = [
        'admin-activity-logs' => ['GET', 'AdminActivityLogController@index', '!', 'audit.list'],
        'admin-users.create' => ['GET', 'AdminUserController@create', '!', 'admins.create-schema'],
        'admin-users.delete' => ['POST', 'AdminUserController@destroy', '!', 'admins.delete'],
        'admin-users.edit' => ['GET', 'AdminUserController@edit', '!', 'admins.show admins.edit-schema'],
        'admin-users.index' => ['GET', 'AdminUserController@index', '!', 'admins.list'],
        'admin-users.store' => ['POST', 'AdminUserController@store', '!', 'admins.create'],
        'admin-users.toggle-status' => ['POST', 'AdminUserController@toggleStatus', '!', 'admins.status.update'],
        'admin-users.update' => ['POST', 'AdminUserController@update', '!', 'admins.update'],
        'api-tokens.index' => ['GET', 'ApiTokenController@index', '!', 'tokens.list'],
        'api-tokens.revoke' => ['POST', 'ApiTokenController@revoke', '!', 'tokens.revoke'],
        'api-tokens.store' => ['POST', 'ApiTokenController@store', '!', 'tokens.create'],
        'security-settings.index' => ['GET', 'Closure', 'site_settings.manage', 'security-settings.open'],
        'security-settings.password.update' => ['POST', 'SecuritySettingsController@updatePassword', '', 'security-settings.password.update'],
        'security-settings.words.delete' => ['POST', 'SecuritySettingsController@destroySensitiveWord', '!', 'security-settings.words.delete'],
        'security-settings.words.store' => ['POST', 'SecuritySettingsController@storeSensitiveWords', '!', 'security-settings.words.create'],
        'system-updates.backups.show' => ['GET', 'LegacySystemUpdateHistoryController@backup', '!', 'system-updates.history.backup.show'],
        'system-updates.check' => ['POST', 'SystemUpdateController@check', '!', 'system-updates.check'],
        'system-updates.index' => ['GET', 'SystemUpdateController@index', '!', 'system-updates.list'],
        'system-updates.runs.show' => ['GET', 'LegacySystemUpdateHistoryController@run', '!', 'system-updates.history.run.show'],
        'system-updates.updater.action-plan' => ['POST', 'CoordinatedUpdaterController@plan', '!', 'updater.plan'],
        'system-updates.updater.console' => ['GET', 'CoordinatedUpdaterController@index', '!', 'updater.status'],
        'system-updates.updater.download' => ['GET', 'SystemUpdaterOperationController@download', '!', 'updater.bootstrap.download'],
        'system-updates.updater.prepare' => ['POST', 'SystemUpdaterOperationController@prepare', '!', 'updater.bootstrap.prepare'],
        'system-updates.updater.submit' => ['POST', 'CoordinatedUpdaterController@submit', '!', 'updater.operations.create'],
        'system-updates.updater.verify' => ['POST', 'SystemUpdaterOperationController@verify', '!', 'updater.bootstrap.verify'],
    ];

    public static function inputs(string $op, array $spec): array
    {
        $name = $spec['name'];
        $fields = match ($name) {
            'admin-users.toggle-status' => 'next_status',
            'admin-users.store' => 'username display_name email role project_scope_mode project_ids ai_config_mode',
            'admin-users.update' => 'username display_name email role status project_scope_mode project_ids project_ids_submitted ai_config_mode expected_ai_config_access_version expected_shared_ai_config_owner_id switch_shared_provider',
            'api-tokens.store' => 'submission_token name scopes expires_at',
            'security-settings.words.store' => 'words severity category is_enabled suggestion applies_to',
            'system-updates.updater.action-plan' => 'instance_id action expected_epoch recovery_point_id',
            'system-updates.updater.submit' => 'instance_id action client_request_id plan_id plan_sha256 expected_epoch allow_maintenance confirm_host_access',
            default => '',
        };
        $query = match ($name) {
            'admin-activity-logs' => 'search admin_id page',
            'system-updates.index' => 'history runs_page backups_page',
            'system-updates.updater.console' => 'request',
            default => '',
        };
        $out = [];
        if ($spec['method'] !== 'GET') {
            $out['form_fields'] = $fields === '' ? [] : explode(' ', $fields);
        }
        if ($query !== '') {
            $out['query_fields'] = explode(' ', $query);
        }
        if (isset(ManagementOperationRegistry::CREDENTIALS[$op])) {
            $out['credentials_file'] = ManagementOperationRegistry::CREDENTIALS[$op];
            $out['credentials_optional'] = $name === 'admin-users.update';
            if ($name === 'system-updates.updater.submit' && ! config('geoflow.update_require_admin_password', true)) {
                $out['credentials_file'] = ['authorization_code'];
            }
        }
        if ($name === 'api-tokens.store') {
            $out['file'] = 'commit --output new_private_file';
        }
        if ($name === 'system-updates.updater.download') {
            $out['file'] = '--output new_file';
        }

        return $out;
    }
}
