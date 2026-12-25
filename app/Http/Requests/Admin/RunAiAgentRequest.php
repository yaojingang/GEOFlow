<?php

namespace App\Http\Requests\Admin;

use App\Models\Admin;
use App\Services\AiAgents\AiAgentCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RunAiAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin') instanceof Admin;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $definition = app(AiAgentCatalog::class)->find((string) $this->route('agent'));
        $rules = ['ai_model_id' => ['nullable', 'integer', 'min:1']];

        if ($definition === null) {
            return $rules;
        }

        foreach ($definition['fields'] as $field) {
            $name = (string) $field['name'];
            $required = (bool) $field['required'];
            $requiredRule = $required ? 'required' : 'nullable';

            $rules[$name] = match ($field['type']) {
                'select' => $this->selectRules($field, $requiredRule),
                'textarea' => [$requiredRule, 'string', 'max:'.(int) ($field['maxlength'] ?? 1000)],
                default => [$requiredRule, 'string', 'max:'.(int) ($field['maxlength'] ?? 255)],
            };
        }

        return $rules;
    }

    /** @param array<string, mixed> $field @return list<mixed> */
    private function selectRules(array $field, string $requiredRule): array
    {
        return match ($field['source'] ?? null) {
            'knowledge_bases' => [$requiredRule, 'integer', Rule::exists('knowledge_bases', 'id')],
            'articles' => [$requiredRule, 'integer', Rule::exists('articles', 'id')->whereNull('deleted_at')],
            'tasks' => [$requiredRule, 'integer', Rule::exists('tasks', 'id')->whereNull('deleted_at')],
            default => [
                $requiredRule,
                'integer',
                Rule::in(array_map('intval', (array) ($field['options'] ?? []))),
            ],
        };
    }
}
