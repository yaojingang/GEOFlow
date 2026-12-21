<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\LeadSubmission;
use App\Services\Admin\LeadExport;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectScopedQueryService;
use App\Support\AdminWeb;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeadController extends Controller
{
    public function __construct(
        private readonly ProjectContextResolver $projectContext,
        private readonly ProjectScopedQueryService $projectScoped,
    ) {}

    public function index(Request $request): View
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $projectScope = $this->projectContext->resolveScope($admin, $request);

        return view('admin.leads.index', [
            'pageTitle' => __('admin.leads.page_title'),
            'activeMenu' => 'analytics',
            'adminSiteName' => AdminWeb::siteName(),
            'projectScope' => $projectScope,
            'canExportLeads' => $projectScope->canExportLeads,
            'canManageLeads' => $admin->hasPermission('leads.manage'),
            ...app(LeadExport::class)->listing($request, $projectScope, $request->integer('page', 1)),
        ]);
    }

    public function show(Request $request, int $submissionId): View
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $submission = LeadSubmission::query()
            ->with(['form:id,name,slug,fields', 'handler:id,username'])
            ->whereKey($submissionId)
            ->firstOrFail();

        $this->assertLeadAccessible($admin, $request, $submission);

        return view('admin.leads.show', [
            'pageTitle' => __('admin.leads.detail_title'),
            'activeMenu' => 'analytics',
            'adminSiteName' => AdminWeb::siteName(),
            'submission' => $submission,
            'canManageLeads' => $admin->hasPermission('leads.manage'),
        ]);
    }

    public function update(int $submissionId, Request $request): RedirectResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $submission = LeadSubmission::query()->whereKey($submissionId)->firstOrFail();
        $this->assertLeadAccessible($admin, $request, $submission);
        $leads = app(LeadExport::class);
        $leads->followUp($admin, $submission, $request->validate($leads->followUpRules()));

        return redirect()->route('admin.leads.show', ['submissionId' => $submission->id])->with('message', __('admin.leads.message.updated'));
    }

    public function export(Request $request): StreamedResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $projectScope = $this->projectContext->resolveExportableLeadsScope($admin, $request);

        $filename = 'geoflow-leads-'.now()->format('Ymd-His').'.csv';
        $query = app(LeadExport::class)->filteredQuery($request, $projectScope);

        return response()->streamDownload(function () use ($query): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            $export = app(LeadExport::class);
            $export->writeHeader($handle);
            $query->chunkById(200, function ($rows) use ($handle, $export): void {
                $export->writeRows($handle, $rows);
            });
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function assertLeadAccessible(Admin $admin, Request $request, LeadSubmission $submission): void
    {
        if (! $admin->usesAssignedProjectScope() && ! $request->query->has('project_id')) {
            return;
        }

        $scope = $request->query->has('project_id')
            ? $this->projectContext->resolveScope($admin, $request, rememberInSession: false)
            : $this->projectContext->fullAuthorizedScope($admin);
        $allowed = LeadSubmission::query()->whereKey($submission->getKey());
        $this->projectScoped->applyLeadsScope($allowed, $scope);
        abort_unless($allowed->exists(), 403);
    }
}
