<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateAdminAccountPasswordRequest;
use App\Http\Requests\Admin\UpdateAdminAccountProfileRequest;
use App\Models\Admin;
use App\Services\Admin\AccountSettings;
use App\Support\AdminWeb;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

final class AdminAccountController extends Controller
{
    public function show(): View
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin')->user();

        return view('admin.account.show', [
            'pageTitle' => __('admin.account.page_title'),
            'activeMenu' => 'site_settings',
            'adminSiteName' => AdminWeb::siteName(),
            'admin' => $admin,
        ]);
    }

    public function updateProfile(UpdateAdminAccountProfileRequest $request): RedirectResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $payload = $request->validated();

        app(AccountSettings::class)->updateProfile($admin, $payload);

        return back()->with('message', __('admin.account.message.profile_updated'));
    }

    public function updatePassword(UpdateAdminAccountPasswordRequest $request): RedirectResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $payload = $request->validated();

        app(AccountSettings::class)->updatePassword($admin, $payload);

        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login')->with('message', __('admin.account.message.password_updated'));
    }
}
