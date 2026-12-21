<?php

namespace App\Services\Admin;

use App\Data\Admin\ProjectScope;
use App\Models\Admin;
use App\Models\LeadForm;
use App\Models\LeadSubmission;
use App\Services\Api\AccountManagement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class LeadExport
{
    private const PAGE_ROWS = 1000;

    private const PAGE_BYTES = 1536 * 1024;

    public function __construct(private ProjectScopedQueryService $projectScoped) {}

    public function listing(Request $request, ProjectScope $projectScope, int $page): array
    {
        $query = $this->filteredQuery($request, $projectScope);
        $submissions = (clone $query)
            ->with(['form:id,name,slug', 'handler:id,username'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')->paginate(20, ['*'], 'page', max(1, $page))
            ->withQueryString();

        $statsBase = LeadSubmission::query();
        $this->projectScoped->applyLeadsScope($statsBase, $projectScope);

        return [
            'submissions' => $submissions,
            'forms' => LeadForm::query()->orderBy('name')->get(['id', 'name']),
            'filters' => $request->only(['status', 'form_id', 'date_from', 'date_to', 'search', 'project_id']),
            'stats' => [
                'total' => (clone $statsBase)->count(),
                'new' => (clone $statsBase)->where('status', LeadSubmission::STATUS_NEW)->count(),
                'pending' => (clone $statsBase)->whereIn('status', [LeadSubmission::STATUS_NEW, LeadSubmission::STATUS_CONTACTED])->count(),
                'converted' => (clone $statsBase)->where('status', LeadSubmission::STATUS_CONVERTED)->count(),
            ],
        ];
    }

    public function followUpRules(): array
    {
        return [
            'status' => ['required', Rule::in(LeadSubmission::STATUSES)],
            'note' => ['nullable', 'string', 'max:5000'],
        ];

    }

    public function followUp(Admin $actor, LeadSubmission $submission, array $payload): void
    {
        $submission->update([
            'status' => (string) $payload['status'],
            'note' => trim((string) ($payload['note'] ?? '')),
            'handled_by' => $actor->id,
            'handled_at' => now(),
        ]);

    }

    public function filterRules(array $input): array
    {
        return [
            'project_id' => ($input['project_id'] ?? null) === 'all' ? 'required|in:all' : 'required|integer|min:1',
            'date_from' => 'sometimes|date_format:Y-m-d',
            'date_to' => 'sometimes|date_format:Y-m-d',
            'form_id' => 'sometimes|integer|min:1',
            'status' => ['sometimes', Rule::in(LeadSubmission::STATUSES)],
            'search' => 'sometimes|string|max:255',
        ];
    }

    public function page(Admin $actor, array $input): array
    {
        $rules = $this->filterRules($input) + ['after_id' => 'sometimes|integer|min:0'];
        AccountManagement::fields($input, array_keys($rules));
        $filters = validator($input, $rules)->validate();
        $cursor = (int) ($filters['after_id'] ?? 0);
        $request = Request::create('/', 'GET', $filters);
        $scope = app(ProjectContextResolver::class)->resolveExportableLeadsScope($actor, $request, false);
        $query = $this->filteredQuery($request, $scope)->where('id', '>', $cursor)
            ->select(['id', 'lead_form_id', 'status', 'payload', 'source_url', 'note', 'created_at'])
            ->limit(self::PAGE_ROWS + 1);
        $stream = fopen('php://temp', 'w+');
        try {
            if (! $cursor) {
                $this->writeHeader($stream);
            }
            $count = 0;
            $last = null;
            $complete = $query->chunkById(100, function ($rows) use ($stream, &$count, &$last): bool {
                $rows->load('form:id,name');
                foreach ($rows as $row) {
                    if ($count >= self::PAGE_ROWS) {
                        return false;
                    }
                    $offset = ftell($stream);
                    $this->writeRow($stream, $row);
                    if ($count > 0 && ftell($stream) > self::PAGE_BYTES) {
                        ftruncate($stream, $offset);

                        return false;
                    }
                    $last = $row->id;
                    $count++;
                }

                return true;
            });
            rewind($stream);

            return ['csv_base64' => base64_encode(stream_get_contents($stream)), 'count' => $count, 'next_id' => $complete ? null : $last];
        } finally {
            fclose($stream);
        }
    }

    public function writeHeader($handle): void
    {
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

    }

    public function writeRows($handle, $rows): void
    {
        $rows->load('form:id,name');

        foreach ($rows as $row) {
            if (! $row instanceof LeadSubmission) {
                continue;
            }

            $this->writeRow($handle, $row);
        }
    }

    private function writeRow($handle, LeadSubmission $row): void
    {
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

    /**
     * @return Builder<LeadSubmission>
     */
    public function filteredQuery(Request $request, ?ProjectScope $projectScope = null): Builder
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
}
