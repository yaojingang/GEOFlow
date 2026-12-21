<?php

declare(strict_types=1);

use App\Console\GeoFlowCli\OperationRegistry;
use App\Http\Controllers\Api\V1\AccountTaskController;
use App\Http\Middleware\AuthenticateAccountSession;
use App\Services\Api\AccountSession;
use App\Support\Api\AccountSurface;
use App\Support\Api\ManagementOperationRegistry;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$mapping = AccountSurface::mapping();
$index = AccountSurface::index($mapping);
$account = ManagementOperationRegistry::account();
$apiRoutes = [];
$routes = [];
foreach ($app['router']->getRoutes() as $route) {
    if (str_starts_with($route->uri(), 'api/v1/management/account/')) {
        $apiRoutes[$route->methods()[0].' '.substr($route->uri(), 7)] = $route;
    }
    if (str_starts_with((string) $route->getName(), 'admin.')) {
        $routes[] = ['methods' => array_values(array_diff($route->methods(), ['HEAD'])), 'uri' => $route->uri(), 'name' => $route->getName(), 'action' => $route->getActionName()] + AccountSurface::route($route, $mapping);
    }
}
usort($routes, static fn (array $a, array $b): int => strcmp($a['uri'].implode(',', $a['methods']), $b['uri'].implode(',', $b['methods'])));
if (count($routes) !== count($mapping) || count($apiRoutes) !== count($account) || count(array_unique(array_column($routes, 'name'))) !== count($routes)) {
    throw new LogicException('Account route set changed');
}
$legacy = OperationRegistry::all();
$management = ManagementOperationRegistry::all();
ksort($legacy);
ksort($management);
$coverage = [
    'schema_version' => 2,
    'account_contract' => ManagementOperationRegistry::ACCOUNT_CONTRACT,
    'account_endpoints' => array_values($account),
    'account_action_count' => count($index),
    'support_stage' => 'remote-management-preview',
    'admin_route_count' => count($routes),
    'legacy_cli_operations' => array_values($legacy),
    'management_operations' => array_values($management),
    'admin_routes' => $routes,
    'coverage_basis' => 'Route mapping only. Consult the account parity evidence for tested branches and environments.',
];
$openapi = ['openapi' => '3.1.0', 'info' => ['title' => 'GEOFlow remote management preview', 'version' => ManagementOperationRegistry::PROTOCOL_VERSION], 'servers' => [['url' => '/api/v1']], 'paths' => [], 'components' => ['securitySchemes' => ['bearerAuth' => ['type' => 'http', 'scheme' => 'bearer']]], 'x-schema-completeness' => 'partial: nested business schemas remain pending'];
foreach ($management as $name => $operation) {
    $entry = ['operationId' => $name, 'security' => [['bearerAuth' => []]], 'x-required-scope' => $operation['scope'], 'x-idempotent' => $operation['idempotent'], 'x-receipt' => $operation['receipt'] ?? false, 'responses' => ['200' => ['description' => 'Successful API envelope'], '401' => ['description' => 'Authentication required'], '403' => ['description' => 'Permission denied'], '409' => ['description' => 'Baseline or request identity conflict']]];
    preg_match_all('/\{([^}]+)\}/', $operation['path'], $matches);
    foreach ($matches[1] as $parameter) {
        $entry['parameters'][] = ['name' => $parameter, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']];
    }
    foreach ($operation['input_schema']['properties']['query']['required'] ?? [] as $parameter) {
        $entry['parameters'][] = ['name' => $parameter, 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string']];
    }
    if (isset($operation['input_schema']['properties']['body'])) {
        $entry['requestBody'] = ['required' => true, 'content' => ['application/json' => ['schema' => $operation['input_schema']['properties']['body']]]];
    }
    if ($operation['method'] === 'POST') {
        $entry['responses']['201'] = ['description' => 'Resource or receipt created'];
    }
    $openapi['paths']['/'.$operation['path']][strtolower($operation['method'])] = $entry;
}
$openapi['x-account-contract'] = ManagementOperationRegistry::ACCOUNT_CONTRACT;
foreach ($account as $id => $endpoint) {
    $method = $endpoint['method'];
    $path = $endpoint['path'];
    $route = $apiRoutes[$method.' '.$path] ?? null;
    $middleware = $route?->gatherMiddleware() ?? [];
    if ($route?->getActionName() !== AccountTaskController::class.'@'.substr($id, 8)
        || $endpoint['auth'] !== in_array(AuthenticateAccountSession::class, $middleware, true)
        || ! in_array($endpoint['auth'] ? 'api.recovery' : 'throttle:admin-login', $middleware, true)) {
        throw new LogicException("Account endpoint drift: $id");
    }
    $entry = ['operationId' => $id, 'security' => $endpoint['auth'] ? [['bearerAuth' => []]] : [],
        'x-account-session' => $endpoint['auth'], 'responses' => ['200' => ['description' => 'Inspect business state and any required host receipt.'],
            '401' => ['description' => 'Session invalid'], '403' => ['description' => 'Action unavailable or forbidden'], '409' => ['description' => 'Stale plan, epoch or request conflict'], '422' => ['description' => 'Invalid input'], '429' => ['description' => 'Rate limited']]];
    preg_match_all('/\{([^}]+)\}/', $path, $matches);
    foreach ($matches[1] as $key) {
        $entry['parameters'][] = ['name' => $key, 'in' => 'path', 'required' => true, 'schema' => ['type' => $key === 'taskId' ? 'integer' : 'string']];
    }
    $positive = ['type' => 'integer', 'minimum' => 1];
    $query = match ($id) {
        'account.regions' => ['project_id' => $positive, 'search' => ['type' => 'string', 'maxLength' => 80]],
        'account.tasks' => ['project_id' => $positive, 'page' => $positive],
        'account.show' => ['project_id' => $positive],
        default => [],
    };
    foreach ($query as $name => $schema) {
        $entry['parameters'][] = ['name' => $name, 'in' => 'query', 'required' => $id === 'account.regions', 'schema' => $schema];
    }
    $project = ['project_id' => $positive];
    $changes = ['changes' => ['type' => 'object', 'minProperties' => 1]];
    $plan = ['plan' => ['type' => 'string', 'maxLength' => 150]];
    $body = match ($id) {
        'account.login' => ['username' => ['type' => 'string', 'maxLength' => 50], 'password' => ['type' => 'string', 'writeOnly' => true], 'permission_set' => ['type' => 'string', 'enum' => AccountSession::SETS]],
        'account.review' => $project + ['action' => ['type' => 'string', 'enum' => ['tasks.update', 'tasks.enqueue']]],
        'account.preview' => $project + $changes,
        'account.update' => $project + $changes + $plan,
        'account.enqueue' => $project + $plan,
        default => [],
    };
    if ($body) {
        $entry['requestBody'] = ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => array_keys($body), 'additionalProperties' => false, 'properties' => $body]]]];
    }
    if (in_array($id, ['account.update', 'account.enqueue'], true)) {
        $entry['parameters'][] = ['name' => 'X-Client-Request-Id', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9][A-Za-z0-9._-]{7,127}$']];
    }
    if ($id === 'account.action') {
        $entry['parameters'][] = ['name' => 'X-Client-Request-Id', 'in' => 'header', 'description' => 'Required on apply', 'schema' => ['type' => 'string']];
        $entry['requestBody'] = ['required' => true, 'content' => [
            'application/json' => ['schema' => ['type' => 'object', 'required' => ['action', 'mode', 'input'], 'properties' => [
                'action' => ['type' => 'string', 'enum' => array_keys(array_filter($index, fn ($o) => str_starts_with($o['cli'], 'account manage ') || $o['cli'] === 'account leads export'))],
                'mode' => ['type' => 'string', 'enum' => ['read', 'preview', 'apply']], 'input' => ['type' => 'object'], 'plan' => ['type' => 'string', 'maxLength' => 160]],
                'if' => ['properties' => ['mode' => ['const' => 'apply']]], 'then' => ['required' => ['plan']], 'else' => ['not' => ['required' => ['plan']]]]],
            'multipart/form-data' => ['schema' => ['type' => 'object', 'required' => ['envelope', 'image'], 'properties' => ['envelope' => ['type' => 'string'], 'image' => ['type' => 'string', 'format' => 'binary']]]]]];
    }
    $openapi['paths']['/'.$path][strtolower($method)] = $entry;
}
$files = ['.agents/skills/geoflow/references/account-index.json' => ['contract' => ManagementOperationRegistry::ACCOUNT_CONTRACT, 'operations' => $index], 'docs/api/management-coverage.json' => $coverage, 'docs/api/management-openapi.json' => $openapi];
$checking = in_array('--check', $argv, true);
foreach ($files as $relative => $value) {
    $contents = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    $path = dirname(__DIR__).'/'.$relative;
    if ($checking) {
        if (! is_file($path) || file_get_contents($path) !== $contents) {
            fwrite(STDERR, "Management contract drift: {$relative}; regenerate the coverage artifacts.\n");
            exit(1);
        }
    } else {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $contents);
    }
}
fwrite(STDOUT, json_encode(['admin_routes' => count($routes), 'legacy_operations' => count($legacy), 'management_operations' => count($management), 'mode' => $checking ? 'checked' : 'generated'], JSON_THROW_ON_ERROR)."\n");
