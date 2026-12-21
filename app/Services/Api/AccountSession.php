<?php

namespace App\Services\Api;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Services\SystemUpdater\RecoveryState;
use App\Support\Api\ManagementOperationRegistry;
use Illuminate\Support\Carbon;

final class AccountSession
{
    public const MARKER = 'account-pilot:v1';

    public const SETS = ['account', 'tasks', 'read'];

    public static function permitted(Admin $actor): bool
    {
        return $actor->status === 'active'
            && in_array((int) $actor->id, config('geoflow.account_pilot_admin_ids', []), true)
            && in_array($actor->role, ['admin', 'super_admin', 'superadmin', 'staff', 'client'], true)
            && $actor->hasPermission('projects.view');
    }

    private static function enabled(Admin $actor): bool
    {
        return self::permitted($actor) && array_diff(AccountRollout::modes($actor), ['off']) !== [];
    }

    public static function signature(Admin $actor): string
    {
        return implode(':', [ManagementOperationRegistry::ACCOUNT_CONTRACT, $actor->role, $actor->effectiveProjectScopeMode(), $actor->auth_version]);
    }

    public function issue(Admin $actor, string $set): array
    {
        if (! self::enabled($actor) || ! in_array($set, self::SETS, true)) {
            throw new ApiException('pilot_unavailable', '此账号尚未启用账号管理', 403);
        }
        $state = app(RecoveryState::class)->assertHttpReady();
        $expires = now()->addHours(8);
        $issued = $actor->createToken('CLI account pilot', [self::MARKER, $set, AccountRollout::grant($actor)], $expires);
        if ($state !== null) {
            $issued->accessToken->forceFill(['recovery_epoch' => $state['epoch']])->save();
        }

        return ['token' => $issued->plainTextToken, 'record' => ['scopes' => [$set], 'expires_at' => $expires->toIso8601String()]];
    }

    private function idle(mixed $lastUsed): bool
    {
        return Carbon::parse($lastUsed)->addMinutes(30)->lessThanOrEqualTo(now());
    }

    public function validForClaim(Admin $actor, int $id, string $set, bool $updaterControl = false): bool
    {
        $token = $actor->tokens()->whereKey($id)->lockForUpdate()->first();
        $state = app(RecoveryState::class)->snapshot();

        return $token && self::enabled($actor) && AccountRollout::permits($actor, $updaterControl ? 'updates' : 'tasks', ! $updaterControl)
            && $token->abilities === [self::MARKER, $set, AccountRollout::grant($actor)]
            && $token->expires_at?->isFuture()
            && ! $this->idle($token->last_used_at ?? $token->created_at)
            && (! $state || (($state['phase'] === 'ready' || ($updaterControl && $state['phase'] === 'http_ready' && $actor->isSuperAdmin() && $set === 'account')) && $token->getAttribute('recovery_epoch') === $state['epoch']));
    }

    public function authenticate(?string $bearer, bool $lock = false): array
    {
        $tokens = app(ApiTokenService::class);
        $token = $bearer ? $tokens->getActiveTokenByPlaintext($bearer) : null;
        $abilities = $token['scopes'] ?? [];
        if (($abilities[0] ?? null) !== self::MARKER || ! in_array($abilities[1] ?? null, self::SETS, true)) {
            throw new ApiException('unauthorized', '需要独立的账号管理会话', 401);
        }
        $actor = Admin::query()->when($lock, fn ($q) => $q->lockForUpdate())->find($token['created_by_admin_id']);
        if (! $actor || ! self::enabled($actor) || $abilities !== [self::MARKER, $abilities[1], AccountRollout::grant($actor)]
            || $this->idle($token['last_used_at'] ?? $token['created_at'])
            || ($lock && ! $actor->tokens()->whereKey($token['id'])->lockForUpdate()->exists())) {
            throw new ApiException('session_expired', '会话已失效，请重新登录', 401);
        }
        if (! $lock) {
            $tokens->touchToken($token['id']);
        }

        return [$actor, $token];
    }
}
