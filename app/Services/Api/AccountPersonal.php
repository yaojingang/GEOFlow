<?php

namespace App\Services\Api;

use App\Http\Requests\Admin\ListAdminRecentActivityRequest;
use App\Http\Requests\Admin\UpdateAdminAccountPasswordRequest;
use App\Http\Requests\Admin\UpdateAdminAccountProfileRequest;
use App\Models\Admin;
use App\Services\Admin\AccountSettings;
use App\Services\Admin\AdminRecentActivityService;
use App\Services\Admin\AdminWelcomeModalService;
use App\Support\AdminAccountProfileVersion;
use App\Support\AdminWeb;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class AccountPersonal
{
    public const V3 = ['account.show', 'account.profile.update', 'account.password.update', 'account.recent.list'];

    public function __construct(private AccountSettings $settings, private ApiTokenService $tokens) {}

    public static function localeKey(int $id): string
    {
        return 'geoflow:account:locale:'.$id;
    }

    private function devices(Admin $actor): array
    {
        return array_map(fn (array $row) => Arr::only($row, ['id', 'name', 'last_used_at', 'expires_at', ...($actor->isSuperAdmin() ? ['created_by_username'] : [])]), $this->tokens->listBrowserTokens($actor));
    }

    public function read(Admin $actor, string $op, array $input): array
    {
        if ($op === 'account.recent.list') {
            $rules = (new ListAdminRecentActivityRequest)->rules();
            AccountManagement::fields($input, array_keys($rules));
            $v = validator($input, $rules)->validate();

            return app(AdminRecentActivityService::class)->page($actor, $v['limit'] ?? 10, $v['cursor'] ?? null);
        }
        AccountManagement::fields($input, []);
        if ($op === 'browser-clients.list') {
            return ['items' => $this->devices($actor)];
        }

        return $actor->only('username', 'display_name', 'email', 'role') + ['profile_version' => AdminAccountProfileVersion::for($actor)];
    }

    public function prepare(Admin $actor, string $set, string $op, array $input, bool $lock): array
    {
        abort_unless($set === 'account', 403);
        $rules = match ($op) {
            'account.password.update' => (new UpdateAdminAccountPasswordRequest)->rules() + ['password_confirmation' => 'required|string'],
            'account.profile.update' => (new UpdateAdminAccountProfileRequest)->rules(),
            'account.locale.update' => ['locale' => 'required|string'],
            'account.welcome.dismiss' => [],
            'browser-clients.revoke' => ['token_id' => 'required|integer|min:1'],
        };
        AccountManagement::fields($input, array_keys($rules));
        $v = validator($input, $rules)->validate();
        $version = AdminAccountProfileVersion::for($actor);
        $impact = ['admin_id' => $actor->id];
        $revision = [$version, $actor->auth_version];
        switch ($op) {
            case 'account.password.update':
                if (! Hash::check($v['current_password'], $actor->password)) {
                    throw ValidationException::withMessages(['current_password' => __('admin.account.validation.current_password')]);
                }
                $impact['revokes_all_credentials'] = true;
                break;
            case 'account.profile.update':
                if (! hash_equals($version, $v['profile_version'])) {
                    throw ValidationException::withMessages(['profile_version' => __('admin.account.validation.profile_conflict')]);
                }
                $v['display_name'] = trim((string) ($v['display_name'] ?? ''));
                $v['email'] = trim((string) ($v['email'] ?? ''));
                $impact += Arr::only($v, ['display_name', 'email']);
                break;
            case 'account.locale.update':
                $revision[] = app()->getLocale();
                $impact['locale'] = AdminWeb::isSupportedLocale($v['locale']) ? $v['locale'] : 'zh_CN';
                break;
            case 'account.welcome.dismiss':
                $revision[] = $actor->welcome_seen_version;
                $revision[] = $impact['version'] = app(AdminWelcomeModalService::class)->currentWelcomeVersionKey();
                break;
            case 'browser-clients.revoke':
                $device = collect($this->devices($actor))->firstWhere('id', (int) $v['token_id']);
                abort_unless($device, 404);
                $revision[] = $impact['device'] = $device;
                break;
        }

        return ['revision' => $revision, 'impact' => $impact, 'execute' => function () use ($op, $actor, $v, $impact) {
            switch ($op) {
                case 'account.password.update':
                    $this->settings->updatePassword($actor, $v);

                    return ['reauthentication_required' => true];
                case 'account.profile.update':
                    $this->settings->updateProfile($actor, $v);

                    return ['profile_version' => AdminAccountProfileVersion::for($actor->refresh())];
                case 'account.welcome.dismiss':
                    $this->settings->dismiss($actor);

                    return ['version' => $actor->welcome_seen_version];
                case 'browser-clients.revoke':
                    $this->tokens->revokeBrowserToken((int) $v['token_id'], $actor);

                    return ['revoked' => true, 'token_id' => (int) $v['token_id']];
                case 'account.locale.update':
                    $key = self::localeKey(request()->attributes->get('api_auth')->token['id']);
                    Cache::put($key, $impact['locale'], now()->addHours(8));

                    return ['locale' => $impact['locale']];
            }
        }];
    }
}
