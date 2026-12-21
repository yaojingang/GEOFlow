<?php

namespace App\Services\Admin;

use App\Models\LeadForm;
use App\Models\LeadSubmission;
use App\Support\Lead\LeadFormFields;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class LeadForms
{
    public function index(int $page): array
    {
        return [
            'forms' => LeadForm::query()->withCount('submissions')->orderByDesc('created_at')->orderByDesc('id')->paginate(20, ['*'], 'page', max(1, $page)),
            'stats' => [
                'total' => LeadForm::query()->count(),
                'active' => LeadForm::query()->where('status', LeadForm::STATUS_ACTIVE)->count(),
                'submissions' => LeadSubmission::query()->count(),
            ],
        ];
    }

    public function delete(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $form = LeadForm::query()->lockForUpdate()->findOrFail($id);

            return ! $form->submissions()->exists() && $form->delete();
        });
    }

    public function payload(Request $request, ?LeadForm $form = null): array
    {
        $payload = $this->validatePayload($request, $form);
        $fields = LeadFormFields::normalizePosted($request->input('fields', []));
        if ($fields === []) {
            throw ValidationException::withMessages(['fields' => __('admin.lead_forms.error.fields_required')]);
        }

        $slug = $this->uniqueSlug((string) ($payload['slug'] ?? ''), (string) $payload['name'], $form);

        return [
            'name' => trim((string) $payload['name']),
            'slug' => $slug,
            'status' => (string) $payload['status'],
            'description' => trim((string) ($payload['description'] ?? '')),
            'submit_button_label' => trim((string) ($payload['submit_button_label'] ?? __('admin.lead_forms.default_submit_button'))),
            'success_message' => trim((string) ($payload['success_message'] ?? '')),
            'fields' => $fields,
        ];

    }

    /**
     * @return array{name:string,slug?:string,status:string,description?:string,submit_button_label?:string,success_message?:string}
     */
    public function validatePayload(Request $request, ?LeadForm $leadForm = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => [
                'nullable',
                'string',
                'max:120',
                'regex:/^[a-z0-9][a-z0-9_-]*[a-z0-9]$/',
                Rule::unique('lead_forms', 'slug')->ignore($leadForm?->id),
            ],
            'status' => ['required', Rule::in([LeadForm::STATUS_ACTIVE, LeadForm::STATUS_INACTIVE])],
            'description' => ['nullable', 'string', 'max:2000'],
            'submit_button_label' => ['nullable', 'string', 'max:80'],
            'success_message' => ['nullable', 'string', 'max:2000'],
        ], [
            'name.required' => __('admin.lead_forms.error.name_required'),
            'slug.regex' => __('admin.lead_forms.error.slug_invalid'),
            'slug.unique' => __('admin.lead_forms.error.slug_exists'),
        ]);
    }

    private function uniqueSlug(string $slug, string $name, ?LeadForm $leadForm = null): string
    {
        $base = trim($slug) !== '' ? trim($slug) : Str::slug($name);
        $base = Str::lower($base !== '' ? $base : 'form-'.substr(hash('sha256', $name), 0, 12));
        $candidate = $base;
        $index = 2;

        while (LeadForm::query()
            ->where('slug', $candidate)
            ->when($leadForm, fn ($query) => $query->whereKeyNot($leadForm->id))
            ->exists()) {
            $candidate = $base.'-'.$index;
            $index++;
        }

        return $candidate;
    }
}
