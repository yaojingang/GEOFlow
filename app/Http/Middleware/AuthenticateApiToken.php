<?php

namespace App\Http\Middleware;

use App\Exceptions\AiModelAccessException;
use App\Exceptions\ApiException;
use App\Http\ApiAuthContext;
use App\Models\Admin;
use App\Services\Api\AccountSession;
use App\Services\Api\ApiTokenService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiToken
{
    public function __construct(
        private ApiTokenService $tokenService
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $authorization = $request->header('Authorization');
        if (! is_string($authorization) || $authorization === '') {
            throw new ApiException('unauthorized', '缺少 Authorization 头', 401);
        }

        if (! preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)) {
            throw new ApiException('unauthorized', 'Authorization 格式无效', 401);
        }

        $tokenValue = trim($matches[1]);
        if ($tokenValue === '') {
            throw new ApiException('unauthorized', 'Token 不能为空', 401);
        }

        $token = $this->tokenService->getActiveTokenByPlaintext($tokenValue);
        if (! $token || in_array(AccountSession::MARKER, $token['scopes'], true)) {
            throw new ApiException('unauthorized', 'Token 无效或已过期', 401);
        }

        $auditAdminId = (int) ($token['created_by_admin_id'] ?? 0);
        if ($auditAdminId <= 0) {
            throw new ApiException('unauthorized', 'Token 所属管理员无效', 401);
        }

        $owner = Admin::query()->whereKey($auditAdminId)->first(['id', 'role', 'project_scope_mode', 'status']);
        if (! $owner instanceof Admin || (string) $owner->status !== 'active') {
            throw new ApiException('unauthorized', 'Token 所属管理员无效或已停用', 401);
        }

        $rawRole = strtolower(trim((string) ($owner->role ?? 'admin')));
        $isKnownRole = in_array($rawRole, ['super_admin', 'superadmin', 'admin', 'staff', 'client'], true);

        if (! $isKnownRole) {
            throw new ApiException(
                AiModelAccessException::AI_EXECUTION_ADMIN_INACTIVE,
                'Token 所属管理员当前不可用',
                403,
            );
        }

        if ($owner->isClient()) {
            throw new ApiException('forbidden', '当前角色无权访问 API', 403);
        }

        if (! $owner->canUseApiTokens()) {
            $scopes = array_values(array_filter(
                is_array($token['scopes'] ?? null) ? $token['scopes'] : [],
                static fn (mixed $scope): bool => is_string($scope) && $scope !== '',
            ));
            $browserOnly = $scopes !== [] && array_reduce(
                $scopes,
                static fn (bool $carry, string $scope): bool => $carry && str_starts_with($scope, 'browser-operations:'),
                true,
            );
            if (! $browserOnly) {
                throw new ApiException('forbidden', '当前角色无权使用该 API Token', 403);
            }
        }

        $this->tokenService->touchToken((int) $token['id']);
        $request->attributes->set('api_auth', new ApiAuthContext($token, $auditAdminId));

        return $next($request);
    }
}
