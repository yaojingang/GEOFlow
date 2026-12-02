<?php

namespace App\Http\Controllers\Admin;

use App\Data\Admin\ProjectScope;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\LeadForm;
use App\Models\LeadSubmission;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectScopedQueryService;
use App\Support\AdminWeb;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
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
        $query = $this->filteredQuery($request, $projectScope);
        $submissions = (clone $query)
            ->with(['form:id,name,slug', 'handler:id,username'])
            ->orderByDesc('created_at')
            ->paginate(20)
            ->withQueryString();

        $statsBase = LeadSubmission::query();
        $this->projectScoped->applyLeadsScope($statsBase, $projectScope);

        return view('admin.leads.index', [
            'pageTitle' => __('admin.leads.page_title'),
            'activeMenu' => 'analytics',
            'adminSiteName' => AdminWeb::siteName(),
            'projectScope' => $projectScope,
            'canExportLeads' => $projectScope->canExportLeads,
            'canManageLeads' => $admin->hasPermission('leads.manage'),
            'submissions' => $submissions,
            'forms' => LeadForm::query()->orderBy('name')->get(['id', 'name']),
            'filters' => $request->only(['status', 'form_id', 'date_from', 'date_to', 'search', 'project_id']),
            'stats' => [
                'total' => (clone $statsBase)->count(),
                'new' => (clone $statsBase)->where('status', LeadSubmission::STATUS_NEW)->count(),
                'pending' => (clone $statsBase)->whereIn('status', [LeadSubmission::STATUS_NEW, LeadSubmission::STATUS_CONTACTED])->count(),
                'converted' => (clone $statsBase)->where('status', LeadSubmission::STATUS_CONVERTED)->count(),
            ],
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
        $payload = $request->validate([
            'status' => ['required', Rule::in(LeadSubmission::STATUSES)],
            'note' => ['nullable', 'string', 'max:5000'],
        ]);

        $submission->update([
            'status' => (string) $payload['status'],
            'note' => trim((string) ($payload['note'] ?? '')),
            'handled_by' => (int) (auth('admin')->id() ?? 0),
            'handled_at' => now(),
        ]);

        return redirect()->route('admin.leads.show', ['submissionId' => $submission->id])->with('message', __('admin.leads.message.updated'));
    }

    public function export(Request $request): StreamedResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $projectScope = $this->projectContext->resolveScope($admin, $request);
        if (! $projectScope->canExportLeads) {
            abort(403, __('admin.projects.error.lead_export_forbidden'));
        }

        $filename = 'geoflow-leads-'.now()->format('Ymd-His').'.csv';
        $query = $this->filteredQuery($request, $projectScope);

        return response()->streamDownload(function () use ($query): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, [
                __('admin.leads.export.id'),
                __('admin.leads.export.form'),
                __('admin.leads.export.status'),
                __('admin.leads.export.payload'),
                __('admin.leads.export.source_url'),
                __('admin.leads.export.note'),
                __('admin.leads.export.created_at'),
            ]);

            $query->chunkById(200, function ($rows) use ($handle): void {
                $rows->load('form:id,name');

                foreach ($rows as $row) {
                    if (! $row instanceof LeadSubmission) {
                        continue;
                    }

                    fputcsv($handle, [
                        $row->id,
                        $this->csvCell($row->form?->name ?? ''),
                        $this->csvCell(__('admin.leads.status.'.$row->status)),
                        $this->csvCell(json_encode($row->payload ?? [], JSON_UNESCAPED_UNICODE)),
                        $this->csvCell($row->source_url ?? ''),
                        $this->csvCell($row->note ?? ''),
                        $this->csvCell($row->created_at?->format('Y-m-d H:i:s') ?? ''),
                    ]);
                }
            });
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return Builder<LeadSubmission>
     */
    private function filteredQuery(Request $request, ?ProjectScope $projectScope = null): Builder
    {
        $query = LeadSubmission::query();
        if ($projectScope instanceof ProjectScope) {
            $this->projectScoped->applyLeadsScope($query, $projectScope);
        }

        $status = trim((string) $request->query('status', ''));
        if (in_array($status, LeadSubmission::STATUSES, true)) {
            $query->where('status', $status);
        }

        $formId = (int) $request->query('form_id', 0);
        if ($formId > 0) {
            $query->where('lead_form_id', $formId);
        }

        $dateFrom = $this->dateFilter($request->query('date_from'));
        if ($dateFrom !== null) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        $dateTo = $this->dateFilter($request->query('date_to'));
        if ($dateTo !== null) {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search)).'%';
            $payloadExpression = $this->payloadSearchExpression();
            $query->where(function (Builder $inner) use ($like, $payloadExpression): void {
                $inner->whereRaw('LOWER(COALESCE(source_url, ?)) LIKE ?', ['', $like])
                    ->orWhereRaw($payloadExpression.' LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(note, ?)) LIKE ?', ['', $like]);
            });
        }

        return $query;
    }

    private function csvCell(mixed $value): string
    {
        $cell = is_string($value) ? $value : (string) $value;

        if ($cell !== '' && preg_match('/^[=+\-@\t\r]/', $cell) === 1) {
            return "'".$cell;
        }

        return $cell;
    }

    private function dateFilter(mixed $value): ?string
    {
        $date = trim((string) $value);
        if ($date === '') {
            return null;
        }

        try {
            return Carbon::parse($date)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function payloadSearchExpression(): string
    {
        return match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => 'LOWER(CAST(payload AS CHAR))',
            'sqlsrv' => 'LOWER(CAST(payload AS NVARCHAR(MAX)))',
            default => 'LOWER(CAST(payload AS TEXT))',
        };
    }

    private function assertLeadAccessible(Admin $admin, Request $request, LeadSubmission $submission): void
    {
        if (! $admin->usesAssignedProjectScope()) {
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
