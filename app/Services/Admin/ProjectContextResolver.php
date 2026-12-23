<?php

namespace App\Services\Admin;

use App\Data\Admin\ProjectScope;
use App\Models\Admin;
use App\Models\Project;
use App\Models\ProjectMember;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class ProjectContextResolver
{
    public const SESSION_KEY_PREFIX = 'geoflow.admin.active_project_id.';

    public function __construct(
        private readonly ProjectService $projectService,
        private readonly AdminAuthorizationService $authorization,
    ) {}

    public function tablesReady(): bool
    {
        return Schema::hasTable('projects')
            && Schema::hasTable('project_site_bindings')
            && Schema::hasTable('project_members');
    }

    /**
     * @return Collection<int, Project>
     */
    public function visibleProjects(Admin $admin, bool $includeArchived = false, bool $initialize = true): Collection
    {
        if (! $this->tablesReady()) {
            return collect();
        }

        if ($initialize) {
            $this->projectService->ensureDefaultProject();
        }

        $query = Project::query()
            ->with(['siteBindings.channel', 'siteBindings.hostedSiteProfile'])
            ->orderByDesc('is_default')
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderBy('id');

        if (! $includeArchived) {
            $query->active();
        }

        if ($admin->usesAssignedProjectScope()) {
            $query->whereHas('members', static fn ($memberQuery) => $memberQuery->where('admin_id', (int) $admin->id));
        }

        return $query->get();
    }

    public function canAccessProject(Admin $admin, Project|int $project): bool
    {
        if (! $this->tablesReady() || ! $this->authorization->allows($admin, 'projects.view')) {
            return false;
        }

        if (! $admin->usesAssignedProjectScope()) {
            return true;
        }

        $projectId = $project instanceof Project ? (int) $project->id : $project;

        return ProjectMember::query()
            ->where('project_id', $projectId)
            ->where('admin_id', (int) $admin->id)
            ->exists();
    }

    public function canManageProject(Admin $admin, Project|int $project): bool
    {
        return $this->authorization->allows($admin, 'projects.manage')
            && $this->canAccessProject($admin, $project);
    }

    public function canAccessSiteKey(Admin $admin, string $siteKey): bool
    {
        $normalized = trim($siteKey);
        if ($normalized === '') {
            return false;
        }

        if ($admin->canManageProtectedWorkflows()) {
            return true;
        }

        return in_array($normalized, $this->accessibleSiteKeys($admin), true);
    }

    /** @return list<string> 账号可见项目绑定的站点；不受项目限制的超级管理员应由调用方直接放行 */
    public function accessibleSiteKeys(Admin $admin): array
    {
        if (! $this->tablesReady()) {
            return ['primary'];
        }

        return $this->visibleProjects($admin, true)
            ->flatMap(static fn (Project $project): array => $project->siteKeys())
            ->unique()->values()->all();
    }

    /**
     * Resolve the active ProjectScope for the current request, strictly enforcing authorization.
     * A tampered `?project_id=` outside the actor's visible projects always aborts with 403.
     */
    public function resolveScope(Admin $admin, Request $request, bool $rememberInSession = true, bool $initialize = true): ProjectScope
    {
        if (! $this->tablesReady()) {
            return ProjectScope::unrestrictedAll(collect());
        }

        $visibleProjects = $this->visibleProjects($admin, true, $initialize);
        $canSelectAllOption = ! $admin->usesAssignedProjectScope();

        $rawQueryProject = $request->query('project_id');
        $hasExplicitQuery = $request->query->has('project_id') && trim((string) $rawQueryProject) !== '';
        $sessionKey = self::SESSION_KEY_PREFIX.(int) $admin->id;

        $requestedToken = $hasExplicitQuery
            ? trim((string) $rawQueryProject)
            : ($request->hasSession() ? (string) $request->session()->get($sessionKey, '') : '');

        if ($visibleProjects->isEmpty()) {
            if ($hasExplicitQuery && $requestedToken !== 'all') {
                abort(403, 'Forbidden');
            }

            return ProjectScope::empty($visibleProjects, $canSelectAllOption);
        }

        if ($requestedToken === 'all') {
            if ($rememberInSession && $request->hasSession()) {
                $request->session()->put($sessionKey, 'all');
            }

            return $canSelectAllOption
                ? ProjectScope::unrestrictedAll($visibleProjects)
                : $this->buildMultiProjectScope($admin, $visibleProjects, false);
        }

        if ($requestedToken !== '' && ctype_digit($requestedToken)) {
            $requestedId = (int) $requestedToken;
            $matched = $visibleProjects->firstWhere('id', $requestedId);
            if (! $matched instanceof Project) {
                if ($hasExplicitQuery) {
                    abort(403, 'Forbidden');
                }
                if ($request->hasSession()) {
                    $request->session()->forget($sessionKey);
                }
            } else {
                if ($rememberInSession && $request->hasSession()) {
                    $request->session()->put($sessionKey, (string) $matched->id);
                }

                return $this->buildSingleProjectScope($admin, $matched, $visibleProjects, $canSelectAllOption);
            }
        } elseif ($hasExplicitQuery) {
            abort(403, 'Forbidden');
        }

        if ($canSelectAllOption) {
            return ProjectScope::unrestrictedAll($visibleProjects);
        }

        if ($visibleProjects->count() === 1) {
            /** @var Project $onlyProject */
            $onlyProject = $visibleProjects->first();

            return $this->buildSingleProjectScope($admin, $onlyProject, $visibleProjects, false);
        }

        return $this->buildMultiProjectScope($admin, $visibleProjects, false);
    }

    public function scopeForProject(Admin $admin, Project $project): ProjectScope
    {
        if (! $this->canAccessProject($admin, $project)) {
            abort(403, 'Forbidden');
        }

        $project->loadMissing(['siteBindings.channel', 'siteBindings.hostedSiteProfile']);
        $visible = $this->visibleProjects($admin, true);

        return $this->buildSingleProjectScope($admin, $project, $visible, ! $admin->usesAssignedProjectScope());
    }

    /**
     * Resolve the union scope across all projects this admin is authorized to access.
     * Useful for single-record authorization guards independent of the currently selected dropdown tab.
     */
    public function fullAuthorizedScope(Admin $admin): ProjectScope
    {
        if (! $this->tablesReady()) {
            return ProjectScope::unrestrictedAll(collect());
        }

        $visibleProjects = $this->visibleProjects($admin, true);
        if (! $admin->usesAssignedProjectScope()) {
            return ProjectScope::unrestrictedAll($visibleProjects);
        }

        if ($visibleProjects->isEmpty()) {
            return ProjectScope::empty($visibleProjects, false);
        }

        if ($visibleProjects->count() === 1) {
            /** @var Project $onlyProject */
            $onlyProject = $visibleProjects->first();

            return $this->buildSingleProjectScope($admin, $onlyProject, $visibleProjects, false);
        }

        return $this->buildMultiProjectScope($admin, $visibleProjects, false);
    }

    /**
     * Resolve the project scope strictly permitted for CSV lead exports.
     * For multi-project assigned users, excludes projects where `can_export_leads = false`.
     */
    public function resolveExportableLeadsScope(Admin $admin, Request $request, bool $initialize = true): ProjectScope
    {
        $scope = $this->resolveScope($admin, $request, $initialize, $initialize);
        if (! $admin->usesAssignedProjectScope()) {
            return $scope;
        }

        if ($scope->isEmpty) {
            abort(403, __('admin.projects.error.lead_export_forbidden'));
        }

        if ($scope->selectedProject instanceof Project) {
            if (! $scope->canExportLeads) {
                abort(403, __('admin.projects.error.lead_export_forbidden'));
            }

            return $scope;
        }

        $exportableIds = ProjectMember::query()
            ->where('admin_id', (int) $admin->id)
            ->whereIn('project_id', $scope->projectIds)
            ->where('can_export_leads', true)
            ->pluck('project_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($exportableIds === []) {
            abort(403, __('admin.projects.error.lead_export_forbidden'));
        }

        $exportableProjects = $scope->availableProjects
            ->filter(static fn (Project $project): bool => in_array((int) $project->id, $exportableIds, true))
            ->values();

        return $this->buildMultiProjectScope($admin, $exportableProjects, false);
    }

    /**
     * @param  Collection<int, Project>  $availableProjects
     */
    private function buildSingleProjectScope(
        Admin $admin,
        Project $project,
        Collection $availableProjects,
        bool $canSelectAllOption,
    ): ProjectScope {
        $canExportLeads = true;
        if ($admin->usesAssignedProjectScope()) {
            $member = ProjectMember::query()
                ->where('project_id', (int) $project->id)
                ->where('admin_id', (int) $admin->id)
                ->first(['can_export_leads']);
            $canExportLeads = (bool) ($member?->can_export_leads ?? false);
        }

        return new ProjectScope(
            isUnrestrictedAll: false,
            isEmpty: false,
            selectedProject: $project,
            projectIds: [(int) $project->id],
            includesPrimarySite: $project->bindsPrimarySite(),
            hostedSiteProfileIds: $project->hostedSiteProfileIds(),
            distributionChannelIds: $project->distributionChannelIds(),
            siteKeys: $project->siteKeys(),
            availableProjects: $availableProjects,
            canSelectAllOption: $canSelectAllOption,
            canExportLeads: $canExportLeads,
        );
    }

    /**
     * @param  Collection<int, Project>  $projects
     */
    private function buildMultiProjectScope(Admin $admin, Collection $projects, bool $canSelectAllOption): ProjectScope
    {
        $projectIds = [];
        $includesPrimary = false;
        $hostedIds = [];
        $channelIds = [];
        $siteKeys = [];

        foreach ($projects as $project) {
            if (! $project instanceof Project) {
                continue;
            }
            $projectIds[] = (int) $project->id;
            if ($project->bindsPrimarySite()) {
                $includesPrimary = true;
            }
            $hostedIds = array_merge($hostedIds, $project->hostedSiteProfileIds());
            $channelIds = array_merge($channelIds, $project->distributionChannelIds());
            $siteKeys = array_merge($siteKeys, $project->siteKeys());
        }

        $canExportLeads = true;
        if ($admin->usesAssignedProjectScope() && $projectIds !== []) {
            $canExportLeads = ProjectMember::query()
                ->where('admin_id', (int) $admin->id)
                ->whereIn('project_id', $projectIds)
                ->where('can_export_leads', true)
                ->exists();
        }

        return new ProjectScope(
            isUnrestrictedAll: false,
            isEmpty: $projectIds === [],
            selectedProject: null,
            projectIds: array_values(array_unique($projectIds)),
            includesPrimarySite: $includesPrimary,
            hostedSiteProfileIds: array_values(array_unique($hostedIds)),
            distributionChannelIds: array_values(array_unique($channelIds)),
            siteKeys: array_values(array_unique($siteKeys)),
            availableProjects: $projects,
            canSelectAllOption: $canSelectAllOption,
            canExportLeads: $canExportLeads,
        );
    }
}
