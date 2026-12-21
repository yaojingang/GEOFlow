<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectForms;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\Admin\ProjectService;
use App\Support\AdminWeb;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProjectController extends Controller
{
    public function __construct(
        private readonly ProjectService $projectService,
        private readonly ProjectContextResolver $contextResolver,
        private readonly ProjectScopedQueryService $scopedQuery,
    ) {}

    public function index(Request $request): View
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');

        $search = trim((string) $request->query('search', ''));
        $statusFilter = trim((string) $request->query('status', 'all'));
        if (! in_array($statusFilter, ['all', Project::STATUS_ACTIVE, Project::STATUS_ARCHIVED], true)) {
            $statusFilter = 'all';
        }

        [$filtered, $snapshots, $stats] = $this->scopedQuery->projectIndex(
            $this->contextResolver->visibleProjects($admin, true), $search, $statusFilter,
        );

        return view('admin.projects.index', [
            'pageTitle' => __('admin.projects.page_title'),
            'activeMenu' => 'projects',
            'adminSiteName' => AdminWeb::siteName(),
            'projects' => $filtered,
            'snapshots' => $snapshots,
            'stats' => $stats,
            'filters' => [
                'search' => $search,
                'status' => $statusFilter,
            ],
            'canManageProjects' => $admin->hasPermission('projects.manage'),
            'canCreateProjects' => $admin->hasPermission('projects.manage') && ! $admin->usesAssignedProjectScope(),
            'isClient' => $admin->isClient(),
        ]);
    }

    public function create(Request $request): View
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        abort_if($admin->usesAssignedProjectScope(), 403, 'Forbidden');
        $channels = app(ProjectForms::class)->bindableChannels();
        $assignableAdmins = app(ProjectForms::class)->assignableMembers();

        return view('admin.projects.form', [
            'pageTitle' => __('admin.projects.create_title'),
            'activeMenu' => 'projects',
            'adminSiteName' => AdminWeb::siteName(),
            'project' => null,
            'hostedChannels' => $channels['hosted'],
            'externalChannels' => $channels['external'],
            'assignableAdmins' => $assignableAdmins,
            'selectedChannelIds' => [],
            'selectedPrimaryChannelId' => null,
            'canCreateHostedSite' => $admin->isSuperAdmin() && (bool) config('geoflow.hosted_sites.enabled', false),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        abort_if($admin->usesAssignedProjectScope(), 403, 'Forbidden');
        $payload = $request->validate(app(ProjectForms::class)->store());

        try {
            $project = $this->projectService->createProject($admin, $payload);

            return redirect()
                ->route('admin.projects.show', ['project' => $project->id])
                ->with('message', __('admin.projects.message.created'));
        } catch (DomainException $exception) {
            return back()->withErrors(['channel_ids' => $exception->getMessage()])->withInput();
        }
    }

    public function show(Request $request, Project $project): View
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        abort_unless($this->contextResolver->canAccessProject($admin, $project), 403);

        $project->load([
            'creator:id,username,display_name',
            'siteBindings.channel',
            'siteBindings.hostedSiteProfile',
            'members.admin:id,username,display_name,email,role,status',
            'members.assignedBy:id,username,display_name',
        ]);

        $scope = $this->contextResolver->scopeForProject($admin, $project);
        $snapshot = $this->scopedQuery->snapshotForProject($project);

        [$recentArticles, $recentLeads] = $this->scopedQuery->recentProjectActivity($admin, $scope);

        $existingMemberIds = $project->members->pluck('admin_id')->map(static fn ($id): int => (int) $id)->all();
        $canManageMembers = $this->contextResolver->canManageProject($admin, $project)
            && $admin->hasPermission('projects.members.manage');

        $candidateMembers = ($canManageMembers && ! $admin->usesAssignedProjectScope())
            ? app(ProjectForms::class)->assignableMembers()->reject(static fn (Admin $candidate): bool => in_array((int) $candidate->id, $existingMemberIds, true))->values()
            : collect();

        return view('admin.projects.show', [
            'pageTitle' => $project->name,
            'activeMenu' => 'projects',
            'adminSiteName' => AdminWeb::siteName(),
            'project' => $project,
            'snapshot' => $snapshot,
            'recentArticles' => $recentArticles,
            'recentLeads' => $recentLeads,
            'candidateMembers' => $candidateMembers,
            'canManageProject' => $this->contextResolver->canManageProject($admin, $project),
            'canManageMembers' => $canManageMembers,
            'isClient' => $admin->isClient(),
        ]);
    }

    public function edit(Request $request, Project $project): View
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        abort_unless($this->contextResolver->canManageProject($admin, $project), 403);

        $project->load(['siteBindings.channel', 'siteBindings.hostedSiteProfile']);
        $channels = app(ProjectForms::class)->bindableChannels((int) $project->id, $admin->usesAssignedProjectScope());
        $selectedChannelIds = $project->distributionChannelIds();
        $primaryBinding = $project->siteBindings->firstWhere('is_primary_binding', true);
        $selectedPrimaryChannelId = $primaryBinding?->distribution_channel_id !== null
            ? (int) $primaryBinding->distribution_channel_id
            : ($selectedChannelIds[0] ?? null);

        return view('admin.projects.form', [
            'pageTitle' => __('admin.projects.edit_title'),
            'activeMenu' => 'projects',
            'adminSiteName' => AdminWeb::siteName(),
            'project' => $project,
            'hostedChannels' => $channels['hosted'],
            'externalChannels' => $channels['external'],
            'assignableAdmins' => collect(),
            'selectedChannelIds' => $selectedChannelIds,
            'selectedPrimaryChannelId' => $selectedPrimaryChannelId,
            'canCreateHostedSite' => $admin->isSuperAdmin() && (bool) config('geoflow.hosted_sites.enabled', false),
        ]);
    }

    public function update(Request $request, Project $project): RedirectResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        abort_unless($this->contextResolver->canManageProject($admin, $project), 403);

        $payload = $request->validate(app(ProjectForms::class)->update());
        $payload = app(ProjectForms::class)->updatePayload($admin, $project, $payload);

        try {
            $this->projectService->updateProject($admin, $project, $payload);

            return redirect()
                ->route('admin.projects.show', ['project' => $project->id])
                ->with('message', __('admin.projects.message.updated'));
        } catch (DomainException $exception) {
            return back()->withErrors(['channel_ids' => $exception->getMessage()])->withInput();
        }
    }

    public function toggleStatus(Request $request, Project $project): RedirectResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        abort_unless($this->contextResolver->canManageProject($admin, $project), 403);

        $nextStatus = (string) $request->input('next_status', Project::STATUS_ARCHIVED);

        try {
            $updated = $this->projectService->toggleStatus($project, $nextStatus);
            $messageKey = $updated->status === Project::STATUS_ACTIVE
                ? 'admin.projects.message.restored'
                : 'admin.projects.message.archived';

            return redirect()
                ->route('admin.projects.index')
                ->with('message', __($messageKey));
        } catch (DomainException $exception) {
            return back()->withErrors(['project' => $exception->getMessage()]);
        }
    }

    public function storeMember(Request $request, Project $project): RedirectResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        abort_unless($this->contextResolver->canManageProject($admin, $project), 403);
        abort_if($admin->usesAssignedProjectScope(), 403, 'Forbidden');

        $payload = $request->validate(app(ProjectForms::class)->storeMember());

        try {
            $this->projectService->addMember(
                $admin,
                $project,
                (int) $payload['admin_id'],
                $request->boolean('can_export_leads'),
            );

            return redirect()
                ->route('admin.projects.show', ['project' => $project->id])
                ->with('message', __('admin.projects.message.member_added'));
        } catch (DomainException $exception) {
            return back()->withErrors(['member' => $exception->getMessage()]);
        }
    }

    public function storeQuickClient(Request $request, Project $project): RedirectResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        abort_unless($this->contextResolver->canManageProject($admin, $project), 403);

        $payload = $request->validate(app(ProjectForms::class)->storeQuickClient());

        $this->projectService->createQuickClientAndAssign($admin, $project, [
            'username' => (string) $payload['username'],
            'display_name' => (string) ($payload['display_name'] ?? ''),
            'email' => (string) ($payload['email'] ?? ''),
            'password' => (string) $payload['password'],
            'can_export_leads' => $request->boolean('can_export_leads'),
        ]);

        return redirect()
            ->route('admin.projects.show', ['project' => $project->id])
            ->with('message', __('admin.projects.message.quick_client_created'));
    }

    public function updateMember(Request $request, Project $project, ProjectMember $member): RedirectResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        abort_unless($this->contextResolver->canManageProject($admin, $project), 403);

        $payload = $request->validate(app(ProjectForms::class)->updateMember());

        try {
            $this->projectService->updateMember($project, $member, (bool) $payload['can_export_leads']);

            return redirect()
                ->route('admin.projects.show', ['project' => $project->id])
                ->with('message', __('admin.projects.message.member_updated'));
        } catch (DomainException $exception) {
            return back()->withErrors(['member' => $exception->getMessage()]);
        }
    }

    public function destroyMember(Request $request, Project $project, ProjectMember $member): RedirectResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        abort_unless($this->contextResolver->canManageProject($admin, $project), 403);

        try {
            $this->projectService->removeMember($project, $member);

            return redirect()
                ->route('admin.projects.show', ['project' => $project->id])
                ->with('message', __('admin.projects.message.member_removed'));
        } catch (DomainException $exception) {
            return back()->withErrors(['member' => $exception->getMessage()]);
        }
    }
}
