<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Support\AdminWeb;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminLoginPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_login_layouts_load_shared_dropdown_styles(): void
    {
        foreach ([true, false] as $v3Enabled) {
            config()->set('geoflow.admin_ui_v3_enabled', $v3Enabled);

            $this->get(route('admin.login'))
                ->assertOk()
                ->assertSee('assets/css/admin-controls.css', false)
                ->assertSee('class="gf-admin-controls', false)
                ->assertSee('onchange="window.location.href=this.value"', false);
        }
    }

    public function test_language_switcher_label_is_translated_in_every_supported_locale(): void
    {
        foreach (array_keys(AdminWeb::supportedLocales()) as $locale) {
            $label = __('admin.login.language_label', [], $locale);
            $this->assertNotSame('admin.login.language_label', $label, $locale);

            $this->withSession(['locale' => $locale])
                ->get(route('admin.login'))
                ->assertOk()
                ->assertSee('<select aria-label="'.e($label).'"', false);
        }
    }

    public function test_login_page_never_exposes_configured_initial_admin_password(): void
    {
        $configuredSecret = 'initial-super-admin-secret';
        config([
            'geoflow.initial_admin_hint_enabled' => true,
            'geoflow.initial_admin_username' => 'admin',
            'geoflow.initial_admin_password' => $configuredSecret,
        ]);

        Admin::query()->create([
            'username' => 'admin',
            'password' => $configuredSecret,
            'email' => 'admin@example.com',
            'display_name' => 'Administrator',
            'role' => 'super_admin',
            'status' => 'active',
            'last_login' => null,
        ]);

        $this->get(route('admin.login'))
            ->assertOk()
            ->assertSee(__('admin.login.first_login_hint_title'))
            ->assertSee(__('admin.login.first_login_security'))
            ->assertSee(__('admin.login.first_login_password_from_log'))
            ->assertSee('admin')
            ->assertDontSee($configuredSecret)
            ->assertSee('id="initial-admin-hint"', false)
            ->assertSee('localStorage.setItem', false);
    }

    public function test_login_page_hides_initial_admin_hint_after_first_successful_login(): void
    {
        config([
            'geoflow.initial_admin_hint_enabled' => true,
            'geoflow.initial_admin_username' => 'admin',
            'geoflow.initial_admin_password' => 'password',
        ]);

        Admin::query()->create([
            'username' => 'admin',
            'password' => 'password',
            'email' => 'admin@example.com',
            'display_name' => 'Administrator',
            'role' => 'super_admin',
            'status' => 'active',
            'last_login' => now(),
        ]);

        $this->get(route('admin.login'))
            ->assertOk()
            ->assertDontSee(__('admin.login.first_login_hint_title'))
            ->assertDontSee('id="initial-admin-hint"', false);
    }

    public function test_login_page_uses_generic_initial_hint_when_configured_password_no_longer_matches(): void
    {
        config([
            'geoflow.initial_admin_hint_enabled' => true,
            'geoflow.initial_admin_username' => 'admin',
            'geoflow.initial_admin_password' => 'password',
        ]);

        Admin::query()->create([
            'username' => 'admin',
            'password' => 'changed-secret-123',
            'email' => 'admin@example.com',
            'display_name' => 'Administrator',
            'role' => 'super_admin',
            'status' => 'active',
            'last_login' => null,
        ]);

        $this->get(route('admin.login'))
            ->assertOk()
            ->assertSee(__('admin.login.first_login_hint_title'))
            ->assertSee(__('admin.login.first_login_password_from_log'))
            ->assertDontSee('changed-secret-123')
            ->assertSee('id="initial-admin-hint"', false);
    }

    public function test_login_page_points_to_init_log_when_production_password_was_generated(): void
    {
        config([
            'app.env' => 'production',
            'geoflow.initial_admin_hint_enabled' => true,
            'geoflow.initial_admin_username' => 'admin',
            'geoflow.initial_admin_password' => '',
        ]);

        Admin::query()->create([
            'username' => 'admin',
            'password' => 'random-generated-secret',
            'email' => 'admin@example.com',
            'display_name' => 'Administrator',
            'role' => 'super_admin',
            'status' => 'active',
            'last_login' => null,
        ]);

        $this->get(route('admin.login'))
            ->assertOk()
            ->assertSee(__('admin.login.first_login_hint_title'))
            ->assertSee(__('admin.login.first_login_password_from_log'))
            ->assertSee('geoflow-init')
            ->assertDontSee('random-generated-secret');
    }
}
