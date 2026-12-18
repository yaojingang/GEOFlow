<?php

namespace App\Services\AiAgents;

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Contracts\Agent;
use Throwable;

/**
 * 运行时校验模型的结构化输出是否符合智能体的 JSON Schema。
 *
 * Laravel AI 的某些 provider 只把模型返回的 JSON 解码后交给上层，并不再次执行
 * schema 校验；这里按各智能体的 schema() 递归检查类型、必填字段和枚举，避免
 * 错误类型或非法枚举被当作成功结果展示。
 */
final class AiAgentResultValidator
{
    /** @param array<string, mixed> $definition */
    public function isValid(array $definition, mixed $result): bool
    {
        if (! is_array($result)) {
            return false;
        }

        try {
            $agentClass = (string) ($definition['agent'] ?? '');
            if ($agentClass === '' || ! is_a($agentClass, Agent::class, true)) {
                return false;
            }

            $schema = (new $agentClass)->schema(new JsonSchemaTypeFactory);
            $properties = [];
            foreach ($schema as $name => $type) {
                $properties[(string) $name] = method_exists($type, 'toArray') ? $type->toArray() : [];
            }

            return $this->matches([
                'type' => 'object',
                'properties' => $properties,
                'required' => array_keys($properties),
            ], $result);
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array<string, mixed> $schema */
    private function matches(array $schema, mixed $value): bool
    {
        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            return false;
        }
        if (isset($schema['enum']) && is_array($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            return false;
        }

        $types = $schema['type'] ?? [];
        if (is_string($types)) {
            $types = [$types];
        }
        if (! is_array($types) || $types === []) {
            if (isset($schema['properties'])) {
                $types = ['object'];
            } elseif (isset($schema['items'])) {
                $types = ['array'];
            } else {
                return true;
            }
        }

        foreach ($types as $type) {
            if (is_string($type) && $this->matchesType($type, $schema, $value)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $schema */
    private function matchesType(string $type, array $schema, mixed $value): bool
    {
        if ($type === 'null') {
            return $value === null;
        }
        if ($value === null) {
            return false;
        }

        return match ($type) {
            'object' => $this->matchesObject($schema, $value),
            'array' => $this->matchesArray($schema, $value),
            'string' => is_string($value)
                && $this->withinLength($schema, $value),
            'integer' => is_int($value)
                && $this->withinRange($schema, $value),
            'number' => (is_int($value) || is_float($value))
                && $this->withinRange($schema, $value),
            'boolean' => is_bool($value),
            default => false,
        };
    }

    /** @param array<string, mixed> $schema */
    private function matchesObject(array $schema, mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }
        if ($value !== [] && array_is_list($value)) {
            return false;
        }

        foreach ((array) ($schema['required'] ?? []) as $required) {
            if (! is_string($required) || ! array_key_exists($required, $value)) {
                return false;
            }
        }

        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach ($properties as $name => $propertySchema) {
            if (array_key_exists($name, $value) && is_array($propertySchema) && ! $this->matches($propertySchema, $value[$name])) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $schema */
    private function matchesArray(array $schema, mixed $value): bool
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return false;
        }

        $count = count($value);
        if (isset($schema['minItems']) && is_int($schema['minItems']) && $count < $schema['minItems']) {
            return false;
        }
        if (isset($schema['maxItems']) && is_int($schema['maxItems']) && $count > $schema['maxItems']) {
            return false;
        }

        $items = $schema['items'] ?? null;
        if (is_array($items)) {
            foreach ($value as $item) {
                if (! $this->matches($items, $item)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @param array<string, mixed> $schema */
    private function withinLength(array $schema, string $value): bool
    {
        $length = mb_strlen($value, 'UTF-8');
        if (isset($schema['minLength']) && is_int($schema['minLength']) && $length < $schema['minLength']) {
            return false;
        }
        if (isset($schema['maxLength']) && is_int($schema['maxLength']) && $length > $schema['maxLength']) {
            return false;
        }

        return true;
    }

    /** @param array<string, mixed> $schema */
    private function withinRange(array $schema, int|float $value): bool
    {
        if (isset($schema['minimum']) && is_numeric($schema['minimum']) && $value < $schema['minimum']) {
            return false;
        }
        if (isset($schema['maximum']) && is_numeric($schema['maximum']) && $value > $schema['maximum']) {
            return false;
        }

        return true;
    }
}
