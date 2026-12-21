<?php

use App\Contracts\SystemUpdater\AgentClient;
use App\Contracts\SystemUpdater\CoordinatedAgentClient;
use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Models\SystemUpdateBackup;
use App\Models\SystemUpdateRun;
use App\Services\Admin\SystemUpdaterBootstrapService;
use App\Services\Api\ManagementInstance;
use App\Services\SystemUpdater\RemoteUpdaterService;
use App\Support\Api\ContentCatalog;
use App\Support\Api\GovernanceCatalog;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;

final class AccountGovernanceFixture
{
    public static function isolate(): void
    {
        Http::preventStrayRequests();
        $dir = storage_path('fake-host');
        if (! is_dir($dir)) {
            mkdir($dir, 0700);
        }
        // Observe the session error bag and the same data rendered by the Web views.
        Event::listen(RequestHandled::class, static function ($event) use ($dir) {
            if ($event->request->routeIs('admin.*') && $event->response->isRedirect() && $event->request->hasSession()) {
                file_put_contents($dir.'/redirect', $event->request->session()->has('errors') ? 'error' : 'ok');
            }
        });
        View::composer(['admin.admin-users.edit', 'admin.system-updates.operations'], static function ($view) use ($dir) {
            $data = $view->getData();
            file_put_contents($dir.'/view.json', json_encode(['projects' => $data['selectedProjectIds'] ?? null, 'state' => $data['receipt']['state'] ?? null], JSON_THROW_ON_ERROR));
        });
        $file = storage_path('control/test-agent.json');
        if (is_file($file)) {
            $settings = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            config(['geoflow.updater_socket' => $settings['socket'], 'geoflow.updater_control_token_file' => $settings['control_token_file'], 'geoflow.updater_instance_id' => 'primary']);

            return;
        }
        $bootstrap = Mockery::mock(SystemUpdaterBootstrapService::class);
        app()->instance(SystemUpdaterBootstrapService::class, $bootstrap);
        $bootstrap->shouldReceive('state')->andReturn(null);
        $bootstrap->shouldReceive('prepare')->andReturnUsing(function () {
            Storage::disk('local')->put('fixture.gz', gzencode('isolated updater'));

            return ['version' => '3.3.0'];
        });
        $bootstrap->shouldReceive('download')->andReturn(['path' => 'fixture.gz', 'filename' => 'test.gz']);
        $agent = Mockery::mock(CoordinatedAgentClient::class);
        app()->instance(AgentClient::class, $agent);
        $agent->shouldReceive('capabilities')->andReturn(['schema_version' => 2, 'instance_id' => 'primary', 'protocol_version' => 2, 'updater_protocol' => 5, 'actions' => ['update', 'backup', 'restore', 'switch-back'], 'features' => ['plans' => true, 'requests' => true, 'idempotency' => true, 'recovery_epoch' => true], 'recovery' => ['host_id' => str_repeat('b', 32), 'epoch' => str_repeat('a', 32), 'phase' => 'ready']]);
        $agent->shouldReceive('status')->andReturn(['checks' => [['id' => 'retired-update-worker', 'status' => 'pass']], 'status' => 'pass']);
        $agent->shouldReceive('recoveryPoints')->andReturn([['id' => '20260916T120000Z-abcdef12', 'reason' => 'update-to-3.3.0']]);
        $agent->shouldReceive('currentOperation')->andReturn(null);
        $agent->shouldReceive('startVerify')->andReturn(['id' => 'fixture-verify', 'status' => 'succeeded']);
        $agent->shouldReceive('createActionPlan')->andReturnUsing(function (array $input) use ($dir) {
            $plan = $input + ['schema_version' => 2, 'plan_id' => str_repeat('c', 32), 'plan_sha256' => hash('sha256', $input['action']), 'expires_at' => now()->addMinutes(10)->toIso8601String(), 'maintenance_required' => true, 'continuation' => ($input['action'] === 'switch-back' ? 'host_only' : 'remote'), 'details' => []];
            file_put_contents($dir.'/plan.json', json_encode($plan, JSON_THROW_ON_ERROR));

            return $plan;
        });
        $agent->shouldReceive('actionPlan')->andReturnUsing(fn () => json_decode(file_get_contents($dir.'/plan.json'), true, flags: JSON_THROW_ON_ERROR));
        $path = fn ($id) => $dir.'/'.hash('sha256', $id);
        $agent->shouldReceive('requestReceipt')->andReturnUsing(fn ($id) => is_file($path($id)) ? json_decode(file_get_contents($path($id)), true, flags: JSON_THROW_ON_ERROR) : null);
        $agent->shouldReceive('submitAction')->andReturnUsing(function (array $req, $code) use ($path, $dir) {
            if ($code !== '123456') {
                throw new RuntimeException('Invalid fixture code');
            }
            $id = '20260916T120000.000000001Z-'.substr(hash('sha256', $req['action']), 0, 16);
            $receipt = ['schema_version' => 2, 'instance_id' => 'primary', 'client_request_id' => $req['client_request_id'], 'business_sha256' => hash('sha256', json_encode(RemoteUpdaterService::business($req), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), 'operation_id' => $id, 'action' => $req['action'], 'plan_id' => $req['plan_id'], 'accepted_epoch' => str_repeat('a', 32), 'admission_status' => 'accepted', 'operation' => ['id' => $id, 'kind' => $req['action'], 'status' => 'succeeded'], 'background_status' => $req['action'] === 'restore' ? 'held' : 'ready'];
            file_put_contents($path($req['client_request_id']), json_encode($receipt, JSON_THROW_ON_ERROR));
            file_put_contents($dir.'/trace', json_encode([$req['action'], $req['actor']['admin_id'], $req['scope'], $receipt['business_sha256']], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
            if ($req['action'] === 'switch-back') {
                throw new RuntimeException('Lost host response');
            }

            return $receipt;
        });
    }

    public static function seed(): array
    {
        $routes = [];
        foreach (ContentCatalog::definitions() as $op => $spec) {
            if (! isset(GovernanceCatalog::ROUTES[$spec['name']])) {
                continue;
            }
            $route = ContentCatalog::route($spec);
            $routes[substr($op, 8)] = [$spec['method'], '/'.$route->uri(), $route->parameterNames(), $route->gatherMiddleware()];
        }
        $retired = [];
        foreach (GovernanceCatalog::RETIRED as $name) {
            $retired[$name] = '/'.app('router')->getRoutes()->getByName('admin.'.$name)->uri();
        }
        $run = SystemUpdateRun::create(['run_uuid' => 'phase-c-history-run', 'action' => 'apply', 'status' => 'succeeded', 'target_version' => '2.4.0', 'plan_json' => ['progress' => [['key' => 'complete', 'status' => 'succeeded', 'message' => 'FinishedPilotRun', 'hidden' => 'hidden-payload']]]]);
        SystemUpdateBackup::create(['backup_uuid' => 'phase-c-history-backup', 'run_id' => $run->id, 'from_version' => '2.3.0', 'to_version' => '2.4.0', 'backup_path' => '/var/lib/geoflow-updates/phase-c-history-backup', 'manifest_path' => '/var/lib/geoflow-updates/phase-c-history-backup/manifest.json', 'status' => 'available']);
        $guard = Admin::create(['username' => 'fixture_guard', 'role' => 'super_admin', 'status' => 'active', 'password' => bin2hex(random_bytes(16))]);

        foreach (['SearchHit', 'SearchMiss'] as $event) {
            AdminActivityLog::create(['admin_id' => $guard->id, 'admin_username' => $guard->username, 'admin_role' => 'super_admin', 'action' => 'Governance'.$event, 'request_method' => 'POST', 'page' => 'audit', 'details' => 'Fixture'.$event]);
        }

        return ['routes' => $routes, 'retired' => $retired, 'guard' => $guard->id, 'instance' => app(ManagementInstance::class)->id()];
    }
}
