<?php

namespace App\Services\AiWorkspace\Harness;

use App\Data\Admin\ProjectScope;
use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Models\Prompt;
use App\Models\SensitiveWord;
use App\Services\Admin\AdminAiModelAccessResolver;
use App\Services\Admin\AdminAuthorizationService;
use App\Services\Api\ApiTokenService;
use App\Services\Site\UrlChangeService;
use App\Services\SystemUpdater\RecoveryState;
use App\Services\SystemUpdater\RemoteUpdaterService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Phase 4 能力处理器：
 * 覆盖 geoflow_url_governance（URL 治理）与 geoflow_ai_governance_ops（AI 模型/提示词、敏感词、账号/Token、审计日志、系统更新与安全自愈）。
 */
final readonly class Phase4GovernanceOpsCapabilities
{
    public function __construct(
        private AdminAuthorizationService $authorization,
        private AdminAiModelAccessResolver $aiModelAccess,
        private ApiTokenService $apiTokens,
        private UrlChangeService $urlChanges,
        private RemoteUpdaterService $updater,
        private RecoveryState $recoveryState,
    ) {}

    public function supports(string $tool): bool
    {
        return in_array($tool, [
            'geoflow_url_governance',
            'geoflow_ai_governance_ops',
        ], true);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function invoke(
        Admin $admin,
        ProjectScope $projectScope,
        string $tool,
        string $action,
        array $arguments = [],
    ): array {
        return match ($tool) {
            'geoflow_url_governance' => $this->handleUrlGovernance($admin, $action, $arguments),
            'geoflow_ai_governance_ops' => $this->handleGovernanceOps($admin, $action, $arguments),
            default => throw new InvalidArgumentException("Unsupported Phase 4 tool: {$tool}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleUrlGovernance(Admin $admin, string $action, array $arguments): array
    {
        $this->requireSuperAdmin($admin, 'site_settings.manage');

        return match ($action) {
            'list_sites' => [
                'ok' => true,
                'tool' => 'geoflow_url_governance',
                'action' => 'list_sites',
                'untrusted_external' => false,
                'data' => [
                    'sites' => $this->urlChanges->sites(
                        (string) ($arguments['operation'] ?? 'permalink'),
                        isset($arguments['target_id']) ? (int) $arguments['target_id'] : null,
                        false,
                    ),
                ],
            ],
            default => throw new InvalidArgumentException("Unsupported geoflow_url_governance action: {$action}"),
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function handleGovernanceOps(Admin $admin, string $action, array $arguments): array
    {
        return match ($action) {
            'list_ai_models' => (function () use ($admin): array {
                $this->requirePermission($admin, 'ai_config.manage');

                return [
                    'ok' => true,
                    'tool' => 'geoflow_ai_governance_ops',
                    'action' => 'list_ai_models',
                    'untrusted_external' => false,
                    'data' => [
                        // Scoped to admin's visible models and never exposes api_key column
                        'models' => $this->aiModelAccess->visibleQuery($admin)
                            ->select(['id', 'name', 'model_id', 'model_type', 'api_url', 'status', 'failover_priority', 'daily_limit', 'used_today', 'total_used'])
                            ->orderBy('failover_priority')
                            ->limit(50)
                            ->get()
                            ->toArray(),
                    ],
                ];
            })(),
            'list_prompts' => (function () use ($admin, $arguments): array {
                $this->requirePermission($admin, 'ai_config.manage');
                $query = Prompt::query()->select(['id', 'name', 'type', 'system_key', 'system_version', 'updated_at']);
                if (isset($arguments['type']) && is_string($arguments['type']) && $arguments['type'] !== '') {
                    $query->where('type', $arguments['type']);
                }

                return [
                    'ok' => true,
                    'tool' => 'geoflow_ai_governance_ops',
                    'action' => 'list_prompts',
                    'untrusted_external' => false,
                    'data' => ['prompts' => $query->orderBy('id')->limit(50)->get()->toArray()],
                ];
            })(),
            'list_sensitive_words' => (function () use ($admin, $arguments): array {
                $this->requireSuperAdmin($admin, 'site_settings.manage');
                $limit = max(1, min(100, (int) ($arguments['limit'] ?? 50)));
                $query = SensitiveWord::query()->select(['id', 'word', 'severity', 'category', 'is_enabled', 'suggestion']);
                if (isset($arguments['category']) && is_string($arguments['category']) && $arguments['category'] !== '') {
                    $query->where('category', $arguments['category']);
                }

                return [
                    'ok' => true,
                    'tool' => 'geoflow_ai_governance_ops',
                    'action' => 'list_sensitive_words',
                    'untrusted_external' => false,
                    'data' => ['words' => $query->latest('id')->limit($limit)->get()->toArray()],
                ];
            })(),
            'upsert_sensitive_word' => (function () use ($admin, $arguments): array {
                $this->requireSuperAdmin($admin, 'site_settings.manage');
                $word = trim((string) ($arguments['word'] ?? ''));
                if ($word === '') {
                    throw new InvalidArgumentException('Sensitive word cannot be empty.');
                }
                $severity = (string) ($arguments['severity'] ?? 'warning');
                if (! in_array($severity, ['warning', 'block'], true)) {
                    $severity = 'warning';
                }
                $record = SensitiveWord::query()->updateOrCreate(
                    ['word' => $word],
                    [
                        'severity' => $severity,
                        'category' => trim((string) ($arguments['category'] ?? 'sensitive')) ?: 'sensitive',
                        'is_enabled' => (bool) ($arguments['is_enabled'] ?? true),
                        'suggestion' => isset($arguments['suggestion']) ? (string) $arguments['suggestion'] : null,
                    ],
                );

                return [
                    'ok' => true,
                    'tool' => 'geoflow_ai_governance_ops',
                    'action' => 'upsert_sensitive_word',
                    'untrusted_external' => false,
                    'data' => ['word' => $record->toArray()],
                ];
            })(),
            'list_admins' => (function () use ($admin): array {
                $this->requireSuperAdmin($admin, 'admin_users.manage');

                return [
                    'ok' => true,
                    'tool' => 'geoflow_ai_governance_ops',
                    'action' => 'list_admins',
                    'untrusted_external' => false,
                    'data' => [
                        'admins' => Admin::query()
                            ->select(['id', 'username', 'name', 'role', 'status', 'project_scope_mode', 'created_at'])
                            ->orderBy('id')
                            ->limit(100)
                            ->get()
                            ->toArray(),
                    ],
                ];
            })(),
            'list_api_tokens' => (function () use ($admin): array {
                $this->requireSuperAdmin($admin, 'api_tokens.manage');

                return [
                    'ok' => true,
                    'tool' => 'geoflow_ai_governance_ops',
                    'action' => 'list_api_tokens',
                    'untrusted_external' => false,
                    'data' => ['tokens' => $this->apiTokens->listTokens()],
                ];
            })(),
            'revoke_api_token' => (function () use ($admin, $arguments): array {
                $this->requireSuperAdmin($admin, 'api_tokens.manage');
                $tokenId = (int) ($arguments['token_id'] ?? 0);
                $this->apiTokens->revokeToken($tokenId);

                return [
                    'ok' => true,
                    'tool' => 'geoflow_ai_governance_ops',
                    'action' => 'revoke_api_token',
                    'untrusted_external' => false,
                    'data' => ['token_id' => $tokenId, 'revoked' => true],
                ];
            })(),
            'list_activity_logs' => (function () use ($admin, $arguments): array {
                $this->requireSuperAdmin($admin, 'activity_logs.view');
                if (! Schema::hasTable('admin_activity_logs')) {
                    return ['ok' => true, 'tool' => 'geoflow_ai_governance_ops', 'action' => 'list_activity_logs', 'untrusted_external' => false, 'data' => ['logs' => []]];
                }
                $limit = max(1, min(100, (int) ($arguments['limit'] ?? 30)));
                $query = AdminActivityLog::query()->select([
                    'id', 'admin_username', 'admin_role', 'action', 'request_method', 'page', 'ip_address', 'created_at',
                ]);
                if (isset($arguments['action_filter']) && is_string($arguments['action_filter']) && $arguments['action_filter'] !== '') {
                    $query->where('action', 'like', '%'.trim($arguments['action_filter']).'%');
                }

                return [
                    'ok' => true,
                    'tool' => 'geoflow_ai_governance_ops',
                    'action' => 'list_activity_logs',
                    'untrusted_external' => false,
                    'data' => ['logs' => $query->latest('id')->limit($limit)->get()->toArray()],
                ];
            })(),
            'updater_availability' => (function () use ($admin): array {
                $this->requireSuperAdmin($admin, 'system_updates.manage');

                return [
                    'ok' => true,
                    'tool' => 'geoflow_ai_governance_ops',
                    'action' => 'updater_availability',
                    'untrusted_external' => false,
                    'data' => [
                        'availability' => $this->updater->availability(),
                        'recovery_hold_active' => (($this->recoveryState->snapshot()['phase'] ?? 'ready') !== 'ready'),
                    ],
                ];
            })(),
            'safe_self_heal' => (function () use ($admin, $arguments): array {
                $this->requireSuperAdmin($admin, 'system_updates.manage');
                $command = (string) ($arguments['command'] ?? '');
                $whitelist = [
                    'prune_ai_workspace' => 'geoflow:prune-ai-workspace',
                    'clear_view_cache' => 'view:clear',
                    'clear_route_cache' => 'route:clear',
                ];
                if (! isset($whitelist[$command])) {
                    throw new InvalidArgumentException("Unsupported self-heal command: {$command}");
                }
                $exitCode = Artisan::call($whitelist[$command]);

                return [
                    'ok' => $exitCode === 0,
                    'tool' => 'geoflow_ai_governance_ops',
                    'action' => 'safe_self_heal',
                    'untrusted_external' => false,
                    'data' => [
                        'command' => $command,
                        'exit_code' => $exitCode,
                        'output' => trim(Artisan::output()),
                    ],
                ];
            })(),
            default => throw new InvalidArgumentException("Unsupported geoflow_ai_governance_ops action: {$action}"),
        };
    }

    private function requirePermission(Admin $admin, string $permission): void
    {
        if (! $this->authorization->allows($admin, $permission)) {
            throw new AuthorizationException("Missing required permission: {$permission}");
        }
    }

    private function requireSuperAdmin(Admin $admin, string $permission): void
    {
        if (! $admin->canManageProtectedWorkflows() || ! $this->authorization->allows($admin, $permission)) {
            throw new AuthorizationException("Super-admin permission required: {$permission}");
        }
    }
}
