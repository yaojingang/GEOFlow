@extends('admin.layouts.app')

@section('content')
<div class="gf-page-header">
    <div class="gf-page-header__copy">
        <span class="gf-eyebrow">{{ __('admin.nav.site_settings') }}</span>
        <h1>{{ __('admin.account.page_title') }}</h1>
        <p>{{ __('admin.account.page_description') }}</p>
    </div>
</div>

<div class="gf-account-page">
    <div class="gf-account-page__main">
        <section class="gf-settings-panel" aria-labelledby="account-profile-title">
            <header class="gf-settings-panel__header">
                <div>
                    <h2 id="account-profile-title">{{ __('admin.account.profile_title') }}</h2>
                    <p>{{ __('admin.account.profile_description') }}</p>
                </div>
            </header>
            <form method="POST" action="{{ \App\Support\AdminWeb::routePath('admin.account.profile.update') }}" data-admin-unsaved>
                @csrf
                @method('PUT')
                <input type="hidden" name="profile_version" value="{{ \App\Support\AdminAccountProfileVersion::for($admin) }}">
                <div class="gf-account-page__fields">
                    <label class="gf-field gf-account-page__field--full">
                        <span>{{ __('admin.account.username') }}</span>
                        <input type="text" value="{{ $admin->username }}" disabled>
                    </label>
                    <label class="gf-field">
                        <span>{{ __('admin.account.display_name') }}</span>
                        <input type="text" name="display_name" value="{{ old('display_name', $admin->display_name) }}" maxlength="100" autocomplete="name">
                    </label>
                    <label class="gf-field">
                        <span>{{ __('admin.account.email') }}</span>
                        <input type="email" name="email" value="{{ old('email', $admin->email) }}" maxlength="100" autocomplete="email">
                    </label>
                </div>
                <footer class="gf-settings-actions">
                    <span>{{ __('admin.account.last_login') }} · {{ $admin->last_login?->format('Y-m-d H:i') ?: __('admin.account.never') }}</span>
                    <button class="gf-button gf-button--primary" type="submit"><i data-lucide="save"></i>{{ __('admin.account.save_profile') }}</button>
                </footer>
            </form>
        </section>

        <section class="gf-settings-panel" aria-labelledby="account-password-title">
            <header class="gf-settings-panel__header">
                <div>
                    <h2 id="account-password-title">{{ __('admin.account.password_title') }}</h2>
                    <p>{{ __('admin.account.password_description') }}</p>
                </div>
            </header>
            <form method="POST" action="{{ \App\Support\AdminWeb::routePath('admin.account.password.update') }}" data-admin-unsaved>
                @csrf
                @method('PUT')
                <div class="gf-account-page__fields">
                    <label class="gf-field gf-account-page__field--full">
                        <span>{{ __('admin.account.current_password') }}</span>
                        <input type="password" name="current_password" required autocomplete="current-password">
                    </label>
                    <label class="gf-field">
                        <span>{{ __('admin.account.new_password') }}</span>
                        <input type="password" name="password" required minlength="8" autocomplete="new-password">
                    </label>
                    <label class="gf-field">
                        <span>{{ __('admin.account.confirm_password') }}</span>
                        <input type="password" name="password_confirmation" required minlength="8" autocomplete="new-password">
                    </label>
                </div>
                <footer class="gf-settings-actions">
                    <span>{{ __('admin.account.security_hint') }}</span>
                    <button class="gf-button" type="submit"><i data-lucide="key-round"></i>{{ __('admin.account.update_password') }}</button>
                </footer>
            </form>
        </section>
    </div>

    <aside class="gf-account-page__aside">
        <section class="gf-settings-panel" aria-labelledby="account-permissions-title">
            <header class="gf-settings-panel__header">
                <div>
                    <h2 id="account-permissions-title">{{ __('admin.account.permissions_title') }}</h2>
                    <p>{{ __('admin.account.role') }} · {{ $admin->roleLabel() }}</p>
                </div>
            </header>
            <ul class="gf-permission-list">
                <li><span><i data-lucide="circle-check"></i></span>{{ __($admin->adminRole()->descriptionKey()) }}</li>
                @if ($admin->hasPermission('site_settings.manage'))
                    <li><span><i data-lucide="circle-check"></i></span>{{ __('admin.account.permission_settings') }}</li>
                @endif
                @if ($admin->isSuperAdmin())
                    <li><span><i data-lucide="circle-check"></i></span>{{ __('admin.account.permission_protected') }}</li>
                @endif
            </ul>
            @if ($admin->hasPermission('browser_clients.manage'))
                <footer class="gf-settings-actions">
                    <span>{{ __('admin.browser_operations.clients.account_hint') }}</span>
                    <a class="gf-button" href="{{ route('admin.account.browser-clients.index') }}"><i data-lucide="monitor-smartphone"></i>{{ __('admin.browser_operations.clients.manage') }}</a>
                </footer>
            @endif
        </section>
    </aside>
</div>
@endsection
