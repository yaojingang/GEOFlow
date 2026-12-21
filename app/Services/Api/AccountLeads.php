<?php

namespace App\Services\Api;

use App\Models\Admin;
use App\Models\LeadForm;
use App\Models\LeadSubmission;
use App\Services\Admin\LeadExport;
use App\Services\Admin\LeadForms;
use App\Services\Admin\ProjectScopedQueryService;
use App\Support\Lead\LeadFormFields;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AccountLeads
{
    private const FORM_FIELDS = ['name', 'slug', 'description', 'status', 'submit_button_label', 'success_message', 'fields'];

    public function __construct(private AccountTaskPolicy $policy, private ProjectScopedQueryService $queries, private LeadExport $leads, private LeadForms $forms) {}

    public function submission(Admin $actor, array $input, bool $lock = false): LeadSubmission
    {
        $v = validator($input, ['project_id' => ($input['project_id'] ?? null) === 'all' ? 'required|in:all' : 'required|integer|min:1', 'submission_id' => 'required|integer|min:1'])->validate();
        $scope = $this->policy->scope($actor, $v['project_id'], $lock);
        $query = $this->queries->applyLeadsScope(LeadSubmission::query(), $scope);
        $row = $query->when($lock, fn ($q) => $q->lockForUpdate())->find($v['submission_id']);
        abort_unless($row, 403);

        return $row;
    }

    public function read(Admin $actor, string $op, array $input): array
    {
        if ($op === 'leads.export') {
            $this->policy->scope($actor);

            return $this->leads->page($actor, $input);
        }
        if ($op === 'leads.show') {
            AccountManagement::fields($input, ['project_id', 'submission_id']);
            $row = $this->submission($actor, $input);

            return $row->only('id', 'status', 'payload', 'source_url', 'ip_address', 'user_agent', 'created_at') + [
                'form' => $row->form?->name, 'handler' => $row->handler?->username,
            ] + ($actor->hasPermission('leads.manage') ? $row->only('note') : []);
        }
        if ($op === 'leads.list') {
            $rules = $this->leads->filterRules($input) + ['page' => 'sometimes|integer|min:1'];
            AccountManagement::fields($input, array_keys($rules));
            $v = validator($input, $rules)->validate();
            $scope = $this->policy->scope($actor, $v['project_id']);
            $result = $this->leads->listing(Request::create('/', 'GET', $v), $scope, $v['page'] ?? 1);
            $page = $result['submissions'];
            $items = $page->getCollection()->map(fn ($row) => $row->only('id', 'status', 'source_url', 'created_at') + [
                'form' => $row->form?->name, 'payload' => array_slice($row->payload ?? [], 0, 3, true),
            ]);

            return ['items' => $items, 'stats' => $result['stats'], 'forms' => $result['forms'], 'total' => $page->total(),
                'page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'can_export_leads' => $scope->canExportLeads,
                'can_manage_leads' => $actor->hasPermission('leads.manage')];
        }
        if ($op === 'lead-forms.list') {
            AccountManagement::fields($input, ['page']);
            $v = validator($input, ['page' => 'sometimes|integer|min:1'])->validate();
            $result = $this->forms->index($v['page'] ?? 1);
            $page = $result['forms'];

            return ['items' => $page->getCollection()->map(fn ($form) => $form->only('id', 'name', 'slug', 'status', 'submissions_count', 'created_at')),
                'stats' => $result['stats'], 'page' => $page->currentPage(), 'total_pages' => $page->lastPage()];
        }
        $schema = ['field_types' => LeadForm::FIELD_TYPES, 'statuses' => [LeadForm::STATUS_ACTIVE, LeadForm::STATUS_INACTIVE], 'properties' => self::FORM_FIELDS];
        if ($op === 'lead-forms.create-schema') {
            AccountManagement::fields($input, []);

            return $schema + ['fields' => LeadFormFields::defaultFields()];
        }
        AccountManagement::fields($input, ['form_id']);
        $form = $this->form($input, false);

        return ['form_id' => $form->id, 'form' => ['fields' => $form->normalizedFields()] + $form->only(self::FORM_FIELDS)] +
            ($op === 'lead-forms.edit-schema' ? $schema : []);
    }

    private function form(array $input, bool $lock): LeadForm
    {
        $id = validator($input, ['form_id' => 'required|integer|min:1'])->validate()['form_id'];

        return LeadForm::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
    }

    public function prepare(Admin $actor, string $set, string $op, array $input, bool $lock): array
    {
        abort_unless($set === 'account', 403);
        if ($op === 'leads.update') {
            $rules = $this->leads->followUpRules();
            AccountManagement::fields($input, ['project_id', 'submission_id', ...array_keys($rules)]);
            $row = $this->submission($actor, $input, $lock);
            $payload = validator($input, $rules)->validate();

            return ['revision' => $row->getRawOriginal(), 'impact' => ['submission_id' => $row->id, 'from' => $row->status, 'to' => $payload['status'], 'note_changed' => trim((string) ($payload['note'] ?? '')) !== $row->note],
                'execute' => function () use ($actor, $row, $payload, $input) {
                    $this->leads->followUp($actor, $row, $payload);

                    return ['project_id' => $input['project_id'], 'submission_id' => $row->id, 'status' => $row->refresh()->status];
                }];
        }
        $create = $op === 'lead-forms.create';
        $editing = $create || $op === 'lead-forms.update';
        AccountManagement::fields($input, $create ? ['form'] : ['form_id', ...($editing ? ['form'] : [])]);
        $form = $create ? null : $this->form($input, $lock);
        $count = $form?->submissions()->count() ?? 0;
        $payload = [];
        if ($editing) {
            validator($input, [
                'form' => ['required', 'array:'.implode(',', self::FORM_FIELDS)],
                'form.fields' => 'required|array|list', 'form.fields.*' => 'array:name,label,type,required,options',
                'form.fields.*.label' => 'required|string', 'form.fields.*.name' => 'nullable|string',
                'form.fields.*.type' => ['sometimes', Rule::in(LeadForm::FIELD_TYPES)],
                'form.fields.*.required' => 'sometimes|boolean', 'form.fields.*.options' => 'sometimes|array|list', 'form.fields.*.options.*' => 'string',
            ])->validate();
            $payload = $this->forms->payload(Request::create('/', 'POST', $input['form']), $form);
        } elseif ($op === 'lead-forms.status.update') {
            $payload = ['status' => $form->isActive() ? LeadForm::STATUS_INACTIVE : LeadForm::STATUS_ACTIVE];
        } elseif ($count > 0) {
            throw ValidationException::withMessages(['form_id' => __('admin.lead_forms.error.delete_with_submissions')]);
        }

        return ['revision' => [$form?->getRawOriginal(), $count, $payload], 'impact' => ['form_id' => $form?->id, 'before' => $form?->only(self::FORM_FIELDS), 'after' => $payload, 'submissions' => $count],
            'execute' => function () use ($form, $create, $op, $payload) {
                if ($op === 'lead-forms.delete') {
                    abort_unless($this->forms->delete($form->id), 409);

                    return ['form_id' => $form->id, 'deleted' => true];
                }
                $saved = $create ? LeadForm::query()->create($payload) : $form->fill($payload);
                if (! $create) {
                    $saved->save();
                }

                return ['form_id' => $saved->id] + $saved->refresh()->only('status', 'slug');
            }];
    }
}
