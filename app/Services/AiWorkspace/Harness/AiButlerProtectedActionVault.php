<?php

namespace App\Services\AiWorkspace\Harness;

use App\Models\Admin;
use App\Models\AiButlerInteraction;
use App\Models\SiteSetting;
use App\Services\Admin\AdminAuthorizationService;
use App\Services\Api\ApiTokenService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * T3 零入模受保护安全操作执行保险库：
 *
 * 当前管理员密码、确认短语、新密码与一次性 API Token 明文只在浏览器 <-> Laravel 间流转，
 * 严禁写入 ai_butler_interactions.decision_payload、会话事件日志或回传给大模型/Harness。
 */
final readonly class AiButlerProtectedActionVault
{
    public function __construct(
        private AdminAuthorizationService $authorization,
        private ApiTokenService $apiTokens,
    ) {}

    /**
     * @param  array<string, mixed>  $sensitiveInput
     * @return array{browser_response: array<string, mixed>, harness_receipt: array<string, mixed>}
     */
    public function execute(
        Admin $admin,
        AiButlerInteraction $interaction,
        #[SensitiveParameter] array $sensitiveInput,
    ): array {
        $currentPassword = (string) ($sensitiveInput['current_password'] ?? '');
        if ($currentPassword === '' || ! Hash::check($currentPassword, (string) $admin->password)) {
            throw new HttpException(422, '当前管理员密码校验失败。');
        }

        $payload = is_array($interaction->payload) ? $interaction->payload : [];
        $actionType = (string) ($payload['protected_action'] ?? $interaction->action_name ?? '');

        return match ($actionType) {
            'create_api_token' => $this->createApiToken($admin, $payload, $sensitiveInput),
            'toggle_link_pool_emergency_disable' => $this->toggleLinkPoolEmergencyDisable($admin, $payload),
            'update_protected_site_setting' => $this->updateProtectedSiteSetting($admin, $payload, $sensitiveInput),
            'change_admin_password' => $this->changeAdminPassword($admin, $sensitiveInput),
            default => throw new InvalidArgumentException("Unsupported T3 protected action: {$actionType}"),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $sensitiveInput
     * @return array{browser_response: array<string, mixed>, harness_receipt: array<string, mixed>}
     */
    private function createApiToken(Admin $admin, array $payload, array $sensitiveInput): array
    {
        if (! $admin->canManageProtectedWorkflows() || ! $this->authorization->allows($admin, 'api_tokens.manage')) {
            throw new AuthorizationException('只有超级管理员可以创建 API Token。');
        }
        if ($admin->effectiveProjectScopeMode() === 'assigned') {
            throw new AuthorizationException('受限项目作用域账号不可创建全量 API Token。');
        }

        $name = trim((string) ($sensitiveInput['token_name'] ?? $payload['arguments']['name'] ?? 'AI Butler Token'));
        $scopes = array_values(array_filter(array_map('strval', (array) ($sensitiveInput['scopes'] ?? $payload['arguments']['scopes'] ?? ['articles:read']))));
        if ($scopes === []) {
            $scopes = ['articles:read'];
        }

        $created = $this->apiTokens->createToken($name, $scopes, (int) $admin->getKey());
        $plaintext = (string) ($created['token'] ?? '');
        $tokenId = (int) ($created['id'] ?? ($created['record']['id'] ?? 0));

        return [
            'browser_response' => [
                'executed' => true,
                'action' => 'create_api_token',
                'token_id' => $tokenId,
                'token_name' => $name,
                'scopes' => $scopes,
                'one_time_secret' => $plaintext,
                'notice' => '请立即复制保存该 Token，关闭后将无法再次查看，且不会写入 AI 对话历史。',
            ],
            'harness_receipt' => [
                'executed' => true,
                'action' => 'create_api_token',
                'token_id' => $tokenId,
                'token_name' => $name,
                'scopes' => $scopes,
                'secret_redacted' => true,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{browser_response: array<string, mixed>, harness_receipt: array<string, mixed>}
     */
    private function toggleLinkPoolEmergencyDisable(Admin $admin, array $payload): array
    {
        if (! $admin->canManageProtectedWorkflows()) {
            throw new AuthorizationException('只有超级管理员可以操作内链池全局紧急熔断。');
        }

        $enabled = (bool) ($payload['arguments']['disabled'] ?? true);
        SiteSetting::query()->updateOrCreate(
            ['setting_key' => 'link_pool_emergency_disabled'],
            ['setting_value' => $enabled ? '1' : '0'],
        );

        $receipt = [
            'executed' => true,
            'action' => 'toggle_link_pool_emergency_disable',
            'link_pool_emergency_disabled' => $enabled,
        ];

        return [
            'browser_response' => $receipt,
            'harness_receipt' => $receipt,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $sensitiveInput
     * @return array{browser_response: array<string, mixed>, harness_receipt: array<string, mixed>}
     */
    private function updateProtectedSiteSetting(Admin $admin, array $payload, array $sensitiveInput): array
    {
        if (! $admin->canManageProtectedWorkflows() || ! $this->authorization->allows($admin, 'site_settings.manage')) {
            throw new AuthorizationException('只有超级管理员可以修改受保护站点设置。');
        }

        $settingKey = (string) ($payload['arguments']['setting_key'] ?? '');
        if (! in_array($settingKey, ['analytics_code'], true)) {
            throw new InvalidArgumentException("Unsupported protected site setting key: {$settingKey}");
        }

        $confirmation = trim((string) ($sensitiveInput['confirmation'] ?? ''));
        if ($confirmation !== 'CONFIRM '.$settingKey) {
            throw new HttpException(422, "请输入精确确认短语：CONFIRM {$settingKey}");
        }

        $value = (string) ($sensitiveInput['value'] ?? $payload['arguments']['value'] ?? '');
        SiteSetting::query()->updateOrCreate(
            ['setting_key' => $settingKey],
            ['setting_value' => $value],
        );

        $receipt = [
            'executed' => true,
            'action' => 'update_protected_site_setting',
            'setting_key' => $settingKey,
            'value_length' => strlen($value),
        ];

        return [
            'browser_response' => $receipt,
            'harness_receipt' => $receipt,
        ];
    }

    /**
     * @param  array<string, mixed>  $sensitiveInput
     * @return array{browser_response: array<string, mixed>, harness_receipt: array<string, mixed>}
     */
    private function changeAdminPassword(Admin $admin, #[SensitiveParameter] array $sensitiveInput): array
    {
        $newPassword = (string) ($sensitiveInput['new_password'] ?? '');
        if (strlen($newPassword) < 8) {
            throw new HttpException(422, '新密码长度不得少于 8 位。');
        }

        // 与后台改密入口一致：其他会话、记住登录和 API Token 必须一并失效。
        DB::transaction(static function () use ($admin, $newPassword): void {
            $admin->forceFill(['password' => $newPassword])->save();
            $admin->revokeAuthenticationCredentials();
        });

        $receipt = [
            'executed' => true,
            'action' => 'change_admin_password',
            'auth_version' => (int) $admin->auth_version,
            'secret_redacted' => true,
        ];

        return [
            'browser_response' => $receipt,
            'harness_receipt' => $receipt,
        ];
    }
}
