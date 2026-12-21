<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Admin;
use App\Models\ChinaRegion;
use App\Services\Admin\AdminAuthorizationService;
use App\Services\Admin\TaskDeliveryEditor;
use App\Services\Admin\TaskForms;
use App\Services\Api\AccountManagement;
use App\Services\Api\AccountRollout;
use App\Services\Api\AccountSession;
use App\Services\Api\AccountTaskOperations;
use App\Services\Api\AccountTaskPolicy;
use App\Services\Api\ApiAdminAuthService;
use App\Services\Api\ApiTokenService;
use App\Services\Api\ManagementInstance;
use App\Services\CitySubsites\ChinaRegionImportService;
use App\Services\GeoFlow\TaskMonitoringQueryService;
use App\Services\SystemUpdater\RecoveryState;
use App\Support\Api\ContentCatalog;
use App\Support\Api\ManagementOperationRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AccountTaskController extends BaseApiController
{
    public function __construct(private AccountTaskPolicy $policy, private AccountTaskOperations $operations, private ManagementInstance $instance) {}

    public function login(Request $request, ApiAdminAuthService $login): JsonResponse
    {
        $input = $this->input($request, ['username' => ['required', 'string', 'max:50'], 'password' => ['required', 'string'], 'permission_set' => ['required', Rule::in(AccountSession::SETS)]]);
        $data = $login->login($input['username'], $input['password'], $request->ip() ?? '', accountSet: $input['permission_set']);

        return $this->success($request, $data + $this->instance->describe() + ['account_contract' => ManagementOperationRegistry::ACCOUNT_CONTRACT])->header('Cache-Control', 'private, no-store');
    }

    public function action(Request $request, AccountManagement $management): JsonResponse
    {
        return $this->success($request, $management->dispatch($request))->header('Cache-Control', 'private, no-store');
    }

    public function session(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $token = $this->auth($request)->token;
        $held = (app(RecoveryState::class)->snapshot()['phase'] ?? null) === 'http_ready';
        $modes = AccountRollout::modes($actor);
        $manage = ! $held && $modes['tasks'] !== 'off' && $actor->hasPermission('tasks.manage');
        $writable = $manage && $modes['tasks'] === 'write' && $token['scopes'][1] !== 'read';
        $basic = $held || $modes['projects'] === 'off' ? [] : ['projects.list' => 'allowed'];
        $actions = $basic + (! $manage ? [] : ['tasks.list' => 'allowed', 'tasks.show' => 'conditional', 'regions.search' => 'conditional', 'tasks.update' => $writable ? 'conditional' : 'denied', 'tasks.enqueue' => $writable ? 'conditional' : 'denied']);
        $catalog = app(AccountManagement::class)->catalog($actor, $token['scopes'][1]);

        return $this->success($request, $this->instance->describe() + [
            'admin' => $actor->only('id', 'username', 'role'), 'project_scope' => $actor->effectiveProjectScopeMode(), 'home_route' => $actor->homeRoute(), 'locale' => app()->getLocale(), 'welcome_seen_version' => $actor->welcome_seen_version,
            'rollout' => $modes,
            'catalog_sha256' => hash('sha256', json_encode([ManagementOperationRegistry::ACCOUNT_CONTRACT, $catalog, $actions, $modes], JSON_THROW_ON_ERROR)),
            'permission_set' => $token['scopes'][1], 'expires_at' => $token['expires_at'],
            'account_contract' => ManagementOperationRegistry::ACCOUNT_CONTRACT,
            'permissions' => app(AdminAuthorizationService::class)->permissionsFor($actor),
            'catalog' => $catalog, 'content_inputs' => ContentCatalog::inputs($catalog),
            'actions' => $actions,
            'editable_fields' => ! $writable ? [] : array_values(array_filter(array_keys($this->policy->rules()), fn ($name) => ! str_contains($name, '.'))),
        ]);
    }

    public function logout(Request $request, ApiTokenService $tokens): JsonResponse
    {
        $tokens->revokeToken($this->auth($request)->token['id']);

        return $this->success($request, ['revoked' => true]);
    }

    public function projects(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->hasPermission('projects.view'), 403);
        $scope = $this->policy->scope($actor);

        return $this->success($request, ['items' => $scope->availableProjects->map(fn ($p) => $p->only('id', 'name', 'status', 'is_default'))->values()->all()]);
    }

    public function regions(Request $request): JsonResponse
    {
        abort_unless($this->actor($request)->hasPermission('tasks.manage'), 403);
        $input = $this->input($request, ['project_id' => ['required', 'integer', 'min:1'], 'search' => ['required', 'string', 'max:80']]);
        $this->policy->scope($this->actor($request), $input['project_id']);
        app(ChinaRegionImportService::class)->ensureSeeded();
        $matches = ChinaRegion::query()->matchingSubsites($input['search'])
            ->orderBy('level')->orderBy('tier')->orderBy('sort_order')->limit(60)
            ->get(['adcode', 'name', 'province_short_name', 'level']);

        return $this->success($request, ['items' => $matches->toArray()]);
    }

    public function tasks(Request $request, TaskMonitoringQueryService $queries): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $this->input($request, ['project_id' => ['sometimes', 'integer', 'min:1'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $scope = $this->policy->scope($actor, $input['project_id'] ?? null);
        abort_unless($actor->hasPermission('tasks.manage'), 403);
        $page = $queries->listTasksPaginated($input['page'] ?? 1, 50, [], $actor, $scope);
        $rows = app(TaskForms::class)->decorateTaskManageability($actor, $page['items']);
        $page['items'] = array_map(fn ($row) => Arr::only($row, ['id', 'name', 'status', 'content_type', 'publish_scope', 'need_review', 'can_manage']), $rows);

        return $this->success($request, $page + ['project_id' => $scope->selectedProjectId()]);
    }

    public function show(Request $request, int $taskId, TaskDeliveryEditor $editor): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $this->input($request, ['project_id' => ['sometimes', 'integer', 'min:1']]);
        $task = $this->policy->task($actor, $taskId, $this->policy->scope($actor, $input['project_id'] ?? null));

        return $this->success($request, $this->policy->snapshot($task) + ['channels' => $editor->channels($actor)]);
    }

    public function review(Request $request, int $taskId): JsonResponse
    {
        $data = $this->input($request, ['project_id' => ['required', 'integer', 'min:1'], 'action' => ['required', 'in:tasks.update,tasks.enqueue']]);
        $actor = $this->actor($request);
        $task = $this->policy->task($actor, $taskId, $this->policy->scope($actor, $data['project_id']));
        if ($data['action'] === 'tasks.update') {
            $this->policy->authorizeWrite($actor, $this->auth($request)->token['scopes'][1], $task);

            return $this->success($request, ['allowed' => true, 'requires_preview' => true]);
        }

        return $this->success($request, $this->operations->preview($request, $task, 'tasks.enqueue', Arr::only($data, 'project_id')));
    }

    public function preview(Request $request, int $taskId): JsonResponse
    {
        $data = $this->input($request, ['project_id' => ['required', 'integer', 'min:1'], 'changes' => ['required', 'array']]);
        $actor = $this->actor($request);
        $task = $this->policy->task($actor, $taskId, $this->policy->scope($actor, $data['project_id']));

        return $this->success($request, $this->operations->preview($request, $task, 'tasks.update', $data));
    }

    public function update(Request $request, int $taskId): JsonResponse
    {
        $data = $this->input($request, ['project_id' => ['required', 'integer', 'min:1'], 'changes' => ['required', 'array'], 'plan' => ['required', 'string', 'max:150']]);

        return $this->success($request, $this->operations->execute($request, $taskId, 'tasks.update', $data));
    }

    public function enqueue(Request $request, int $taskId): JsonResponse
    {
        $data = $this->input($request, ['project_id' => ['required', 'integer', 'min:1'], 'plan' => ['required', 'string', 'max:150']]);

        return $this->success($request, $this->operations->execute($request, $taskId, 'tasks.enqueue', $data));
    }

    public function receipt(Request $request, string $requestId): JsonResponse
    {
        return $this->success($request, $this->operations->receipt($this->actor($request), $this->auth($request)->token['scopes'][1], $requestId));
    }

    private function actor(Request $request): Admin
    {
        return $request->attributes->get('account_actor');
    }

    private function input(Request $request, array $rules): array
    {
        $unknown = array_diff_key($request->all(), $rules);
        if ($unknown || ($request->isMethod('POST') && count($request->query()) > 0)) {
            throw ValidationException::withMessages(['input' => '存在不支持的参数或查询字符串', ...array_fill_keys(array_keys($unknown), '不支持此字段')]);
        }

        return $request->validate($rules);
    }
}
