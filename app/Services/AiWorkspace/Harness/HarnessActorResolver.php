<?php

namespace App\Services\AiWorkspace\Harness;

use App\Data\Admin\ProjectScope;
use App\Models\Admin;
use App\Models\AiButlerSession;
use App\Models\Project;
use App\Services\Admin\AdminAuthorizationService;
use App\Services\Admin\ProjectContextResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 在每次内部网关调用前重新验证管理员状态、auth_version、ai_workspace.access 权限与 ProjectScope。
 */
final readonly class HarnessActorResolver
{
    public function __construct(
        private AdminAuthorizationService $authorization,
        private ProjectContextResolver $projectContext,
    ) {}

    /**
     * @param  array<string, mixed>  $actorPayload
     * @return array{admin: Admin, project_scope: ProjectScope}
     */
    public function resolve(array $actorPayload, ?string $conversationId = null): array
    {
        $adminId = (int) ($actorPayload['admin_id'] ?? 0);
        $authVersion = (int) ($actorPayload['auth_version'] ?? 0);
        if ($adminId <= 0 || $authVersion <= 0) {
            throw new AuthorizationException('Missing or invalid admin actor identity.');
        }

        $admin = Admin::query()->whereKey($adminId)->first();
        if (! $admin instanceof Admin || (string) $admin->status !== 'active') {
            throw new AuthorizationException('Administrator account is inactive or missing.');
        }

        if ((int) $admin->auth_version !== $authVersion) {
            throw new AuthorizationException('Administrator authorization version has been revoked.');
        }

        if (! $this->authorization->allows($admin, 'ai_workspace.access')) {
            throw new AuthorizationException('Administrator is not authorized to access AI Butler.');
        }

        $requestedProjectId = $this->resolveRequestedProjectId($actorPayload, $conversationId);
        $projectScope = $this->resolveProjectScope($admin, $requestedProjectId);

        return [
            'admin' => $admin,
            'project_scope' => $projectScope,
        ];
    }

    /** @param array<string, mixed> $actorPayload */
    private function resolveRequestedProjectId(array $actorPayload, ?string $conversationId): ?int
    {
        if (array_key_exists('active_project_id', $actorPayload)) {
            $raw = $actorPayload['active_project_id'];
            if ($raw === null || $raw === '' || $raw === 'all') {
                return null;
            }
            if (is_numeric($raw) && (int) $raw > 0) {
                return (int) $raw;
            }
        }

        if ($conversationId !== null && $conversationId !== '') {
            $sessionProjectId = AiButlerSession::query()
                ->where('conversation_id', $conversationId)
                ->value('active_project_id');
            if (is_numeric($sessionProjectId) && (int) $sessionProjectId > 0) {
                return (int) $sessionProjectId;
            }
        }

        return null;
    }

    private function resolveProjectScope(Admin $admin, ?int $projectId): ProjectScope
    {
        if (! $this->projectContext->tablesReady()) {
            return ProjectScope::unrestrictedAll(collect());
        }

        if ($projectId !== null) {
            $project = Project::query()->find($projectId);
            if (! $project instanceof Project || ! $this->projectContext->canAccessProject($admin, $project)) {
                throw new HttpException(403, 'Administrator does not have access to the requested project.');
            }

            return $this->projectContext->scopeForProject($admin, $project);
        }

        return $this->projectContext->fullAuthorizedScope($admin);
    }
}
