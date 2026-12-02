<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Article;
use App\Models\DistributionChannel;
use App\Models\LeadSubmission;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\Admin\ProjectService;
use App\Support\AdminWeb;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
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

        $allVisible = $this->contextResolver->visibleProjects($admin, true);
        $allVisible->load(['members.admin:id,username,display_name,role,status']);

        $filtered = $allVisible->filter(static function (Project $project) use ($search, $statusFilter): bool {
            if ($statusFilter !== 'all' && (string) $project->status !== $statusFilter) {
                return false;
            }
            if ($search !== '') {
                $haystack = strtolower(implode(' ', array_filter([
                    (string) $project->name,
                    (string) ($project->client_name ?? ''),
                    (string) $project->slug,
                    (string) ($project->primarySiteSummary()['label'] ?? ''),
                ])));

                return str_contains($haystack, strtolower($search));
            }

            return true;
        })->values();

        $snapshots = [];
        foreach ($filtered as $project) {
            $snapshots[(int) $project->id] = $this->scopedQuery->snapshotForProject($project);
        }

        $stats = [
            'total_projects' => $allVisible->count(),
            'active_projects' => $allVisible->where('status', Project::STATUS_ACTIVE)->count(),
            'bound_sites' => $allVisible->sum(static fn (Project $p): int => $p->siteBindings->count()),
            'assigned_members' => $allVisible->pluck('members')->flatten()->pluck('admin_id')->unique()->count(),
        ];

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
        $channels = $this->bindableChannels();
        $assignableAdmins = $this->assignableMembers();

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
        $payload = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_-]*$/'],
            'client_name' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'primary_channel_id' => ['nullable', 'integer', 'min:1'],
            'channel_ids' => ['nullable', 'array'],
            'channel_ids.*' => ['integer', 'min:1'],
            'member_ids' => ['nullable', 'array'],
            'member_ids.*' => ['integer', 'min:1'],
        ]);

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

        $recentArticles = collect();
        if (Schema::hasTable('articles')) {
            $articleQuery = Article::query()
                ->whereNull('deleted_at')
                ->when($admin->isClient(), static fn ($q) => $q->where('status', 'published'))
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->limit(6);
            $this->scopedQuery->applyArticlesScope($articleQuery, $scope);
            $recentArticles = $articleQuery->get(['id', 'title', 'slug', 'status', 'published_at', 'created_at']);
        }

        $recentLeads = collect();
        if (Schema::hasTable('lead_submissions')) {
            $leadQuery = LeadSubmission::query()
                ->with('form:id,name')
                ->orderByDesc('created_at')
                ->limit(5);
            $this->scopedQuery->applyLeadsScope($leadQuery, $scope);
            $recentLeads = $leadQuery->get(['id', 'lead_form_id', 'status', 'source_url', 'created_at']);
        }

        $existingMemberIds = $project->members->pluck('admin_id')->map(static fn ($id): int => (int) $id)->all();
        $canManageMembers = $this->contextResolver->canManageProject($admin, $project)
            && $admin->hasPermission('projects.members.manage');

        $candidateMembers = ($canManageMembers && ! $admin->usesAssignedProjectScope())
            ? $this->assignableMembers()->reject(static fn (Admin $candidate): bool => in_array((int) $candidate->id, $existingMemberIds, true))->values()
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
        $channels = $this->bindableChannels((int) $project->id, $admin->usesAssignedProjectScope());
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

        $payload = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_-]*$/'],
            'client_name' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', Rule::in([Project::STATUS_ACTIVE, Project::STATUS_ARCHIVED])],
            'primary_channel_id' => ['nullable', 'integer', 'min:1'],
            'channel_ids' => ['nullable', 'array'],
            'channel_ids.*' => ['integer', 'min:1'],
        ]);
        $payload['channel_ids'] = $payload['channel_ids'] ?? [];
        if ($admin->usesAssignedProjectScope()) {
            $currentChannelIds = $project->distributionChannelIds();
            $submittedChannelIds = array_map('intval', $payload['channel_ids']);
            if (array_diff($submittedChannelIds, $currentChannelIds) !== []) {
                abort(403, 'Forbidden');
            }
        }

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

        $payload = $request->validate([
            'admin_id' => ['required', 'integer', 'exists:admins,id'],
            'can_export_leads' => ['sometimes', 'boolean'],
        ]);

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

        $payload = $request->validate([
            'username' => [
                'required',
                'string',
                'regex:/^[A-Za-z0-9_.-]{3,50}$/',
                Rule::unique((new Admin)->getTable(), 'username'),
            ],
            'display_name' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:191'],
            'password' => ['required', 'string', 'min:8', 'same:confirm_password'],
            'confirm_password' => ['required', 'string', 'min:8'],
            'can_export_leads' => ['sometimes', 'boolean'],
        ]);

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

        $payload = $request->validate([
            'can_export_leads' => ['required', 'boolean'],
        ]);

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

    /**
     * @return array{hosted: Collection<int, DistributionChannel>, external: Collection<int, DistributionChannel>}
     */
    private function bindableChannels(?int $editingProjectId = null, bool $onlyCurrentProject = false): array
    {
        if (! Schema::hasTable('distribution_channels')) {
            return ['hosted' => collect(), 'external' => collect()];
        }

        $channels = DistributionChannel::query()
            ->with(['hostedSiteProfile', 'projectBinding.project:id,name'])
            ->where('status', '!=', DistributionChannel::STATUS_DELETING)
            ->orderByDesc('id')
            ->get()
            ->filter(static function (DistributionChannel $channel) use ($editingProjectId, $onlyCurrentProject): bool {
                $boundProjectId = $channel->projectBinding?->project_id;
                if ($onlyCurrentProject) {
                    return $editingProjectId !== null && (int) $boundProjectId === $editingProjectId;
                }

                return $boundProjectId === null || ($editingProjectId !== null && (int) $boundProjectId === $editingProjectId);
            })
            ->values();

        return [
            'hosted' => $channels->filter(static fn (DistributionChannel $c): bool => $c->channel_type === DistributionChannel::TYPE_HOSTED_SITE)->values(),
            'external' => $channels->filter(static fn (DistributionChannel $c): bool => $c->channel_type !== DistributionChannel::TYPE_HOSTED_SITE)->values(),
        ];
    }

    /**
     * @return Collection<int, Admin>
     */
    private function assignableMembers(): Collection
    {
        return Admin::query()
            ->where('status', 'active')
            ->whereRaw("LOWER(COALESCE(role, 'admin')) NOT IN ('super_admin', 'superadmin')")
            ->orderByRaw("CASE LOWER(COALESCE(role, 'admin')) WHEN 'admin' THEN 0 WHEN 'staff' THEN 1 WHEN 'client' THEN 2 ELSE 3 END")
            ->orderBy('username')
            ->get(['id', 'username', 'display_name', 'email', 'role', 'project_scope_mode', 'status']);
    }
}
