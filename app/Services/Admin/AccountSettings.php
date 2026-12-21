<?php

namespace App\Services\Admin;

use App\Models\Admin;
use App\Support\AdminAccountProfileVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class AccountSettings
{
    public function updateProfile(Admin $admin, array $payload): void
    {
        DB::transaction(function () use ($admin, $payload): void {
            $lockedAdmin = Admin::query()->whereKey($admin->getKey())->lockForUpdate()->firstOrFail();
            $currentVersion = AdminAccountProfileVersion::for($lockedAdmin);
            if (! hash_equals($currentVersion, (string) $payload['profile_version'])) {
                throw ValidationException::withMessages([
                    'profile_version' => __('admin.account.validation.profile_conflict'),
                ]);
            }

            $lockedAdmin->update([
                'display_name' => $payload['display_name'] ?? null,
                'email' => $payload['email'] ?? null,
            ]);
        });
    }

    public function updatePassword(Admin $admin, array $payload): void
    {
        DB::transaction(function () use ($admin, $payload): void {
            $lockedAdmin = Admin::query()->whereKey($admin->getKey())->lockForUpdate()->firstOrFail();
            if (! Hash::check((string) $payload['current_password'], (string) $lockedAdmin->password)) {
                throw ValidationException::withMessages([
                    'current_password' => __('admin.account.validation.current_password'),
                ]);
            }

            $lockedAdmin->forceFill(['password' => (string) $payload['password']])->save();
            $lockedAdmin->revokeAuthenticationCredentials();
        });
    }

    public function dismiss(Admin $admin): void
    {
        $admin->forceFill([
            'welcome_dismissed_at' => now(),
            'welcome_seen_version' => app(AdminWelcomeModalService::class)->currentWelcomeVersionKey(),
        ])->save();

    }
}
