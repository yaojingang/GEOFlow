<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\ProjectMember;
use App\Models\SiteSetting;
use App\Services\Admin\ProjectService;
use App\Support\Api\ContentCatalog;
use App\Support\Api\SiteCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\ThemePackageFixture;
use Tests\TestCase;

final class AccountSiteTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/management/account';

    private function login(string $role = 'admin', string $scope = 'all', string $set = 'account'): Admin
    {
        $actor = Admin::query()->create(['username' => 'e_'.$role.'_'.$scope.'_'.$set, 'role' => $role, 'status' => 'active', 'password' => 'test-matrix', 'project_scope_mode' => $scope]);
        config(['geoflow.account_pilot_admin_ids' => [$actor->id]]);
        $project = app(ProjectService::class)->ensureDefaultProject();
        if ($actor->usesAssignedProjectScope()) {
            ProjectMember::query()->create(['project_id' => $project->id, 'admin_id' => $actor->id]);
        }
        $login = $this->postJson(self::API.'/sessions', ['username' => $actor->username, 'password' => 'test-matrix', 'permission_set' => $set])->assertOk();
        $this->withToken($login->json('data.token'));

        return $actor;
    }

    private function op(string $id, array $input = [], string $mode = 'read', ?string $plan = null, string $key = 'test-batch-seed'): TestResponse
    {
        $body = ['action' => 'content.'.$id, 'input' => $input, 'mode' => $mode];
        if ($plan) {
            $body['plan'] = $plan;
        }

        return $this->postJson(self::API.'/actions', $body, ['X-Client-Request-Id' => $key]);
    }

    public function test_live_route_guards_and_five_role_catalog_match_every_operation(): void
    {
        $this->assertCount(57, SiteCatalog::ROUTES);
        $defs = array_filter(ContentCatalog::definitions(), fn ($spec) => isset(SiteCatalog::ROUTES[$spec['name']]));
        $this->assertCount(58, $defs);
        foreach ([['super_admin', 'all'], ['admin', 'all'], ['admin', 'assigned'], ['staff', 'assigned'], ['client', 'assigned']] as [$role,$scope]) {
            $actor = $this->login($role, $scope);
            $catalog = $this->getJson(self::API.'/session')->assertOk()->json('data.catalog');
            foreach ($defs as $op => $spec) {
                $route = ContentCatalog::route($spec);
                $guards = $route->gatherMiddleware();
                $this->assertContains('admin.auth', $guards);
                $allow = true;
                foreach ($guards as $guard) {
                    if (str_starts_with($guard, 'admin.permission:')) {
                        $allow = $allow && $actor->hasPermission(explode(':', $guard)[1]);
                    }
                    if ($guard === 'admin.super') {
                        $allow = $allow && $actor->canManageProtectedWorkflows();
                    }
                }
                $read = $spec['method'] === 'GET';
                $this->assertSame($allow ? ($read ? 'read' : 'preview_required') : null, $catalog[$op] ?? null, $op);
                $response = $this->op(substr($op, 8), [], $read ? 'read' : 'preview');
                if (! $allow) {
                    $response->assertForbidden();
                } else {
                    $this->assertContains($response->status(), [200, 422], $op.' '.$response->status());
                }
            }
        }
    }

    public function test_site_library_verb_is_fixed_and_package_handles_are_scoped(): void
    {
        $this->login('super_admin');
        $this->op('site.themes.archive', ['form' => ['library_action' => 'restore']], 'preview')->assertStatus(422);
        $this->op('theme-packages.imports.inspect', ['target' => ['token' => str_repeat('a', 40)]])->assertStatus(422);
        $this->op('theme-packages.imports.inspect', ['target' => ['request_id' => 'unknown-request']])->assertNotFound();
        $this->op('themes.installed.preview-frame', ['target' => ['themeId' => 'abc', 'sitePath' => '../foo']])->assertStatus(422);
        $this->login('super_admin', 'all', 'read');
        $this->op('theme-packages.exports.download')->assertForbidden();
        $this->op('site.permalinks.migration-map')->assertForbidden();
        $this->op('site.settings.update', [], 'preview')->assertForbidden();
    }

    public function test_appearance_plan_cannot_overwrite_a_concurrent_web_edit(): void
    {
        $this->login();
        $catalog = $this->getJson(self::API.'/session')->json('data.content_inputs');
        $this->assertNotContains('analytics_code', $catalog['content.site.settings.update']['form_fields']);
        $form = ['form' => ['site_name' => 'Proposed']];
        $plan = $this->op('site.settings.update', $form, 'preview')->assertOk()->json('data.plan');
        SiteSetting::updateOrCreate(['setting_key' => 'site_name'], ['setting_value' => 'Changed elsewhere']);
        $this->op('site.settings.update', $form, 'apply', $plan)->assertStatus(409);
        $this->assertDatabaseHas('site_settings', ['setting_key' => 'site_name', 'setting_value' => 'Changed elsewhere']);
    }

    public function test_package_inspection_is_bound_to_one_admin_and_does_not_disclose_the_web_handle(): void
    {
        Storage::fake('local');
        $this->login('super_admin');
        $file = ThemePackageFixture::archive(ThemePackageFixture::files());
        $body = ['action' => 'content.theme-packages.imports.create', 'mode' => 'preview', 'input' => ['upload' => ['name' => $file->getClientOriginalName(), 'sha256' => hash_file('sha256', $file->getRealPath())]]];
        $upload = fn (array $body) => $this->post(self::API.'/actions', ['envelope' => json_encode($body, JSON_THROW_ON_ERROR), 'image' => $file], ['Accept' => 'application/json', 'X-Client-Request-Id' => 'package-inspection']);
        $body['plan'] = $upload($body)->assertOk()->json('data.plan');
        $body['mode'] = 'apply';
        $receipt = $upload($body)->assertOk()->assertJsonPath('data.state', 'succeeded')->json('data');
        $this->assertArrayNotHasKey('package_handle', $receipt['result']);
        $this->assertArrayNotHasKey('location', $receipt['result']);
        $input = ['target' => ['request_id' => 'package-inspection']];
        $this->op('theme-packages.imports.inspect', $input)->assertOk()->assertJsonMissingPath('data.inspection.token');
        $this->op('theme-packages.exports.download', $input)->assertNotFound();
        $this->login('super_admin', 'assigned');
        $this->op('theme-packages.imports.inspect', $input)->assertNotFound();
        $this->op('theme-packages.imports.install', $input + ['form' => ['trusted_source' => 1]], 'preview')->assertNotFound();
    }
}
