<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Services;

use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\ConditionOperator;

/**
 * Validates and evaluates transition conditions (ADR-069).
 *
 * A rule is a comparison { field, operator, value } or a group:
 * { all: [rules] }, { any: [rules] } or { not: rule }.
 */
final class ConditionEvaluator
{
    private const MAX_DEPTH = 5;

    private const MAX_COMPARISONS = 50;

    /**
     * @param  array<array-key, mixed>  $condition
     */
    public function assertValid(array $condition): void
    {
        $comparisons = 0;

        $this->validateRule($condition, 1, $comparisons);
    }

    /**
     * Evaluate a condition that passed assertValid() against execution context data.
     *
     * @param  array<array-key, mixed>  $condition
     * @param  array<array-key, mixed>  $data
     */
    public function matches(array $condition, array $data): bool
    {
        if (isset($condition['all']) && is_array($condition['all'])) {
            foreach ($condition['all'] as $rule) {
                if (! is_array($rule) || ! $this->matches($rule, $data)) {
                    return false;
                }
            }

            return true;
        }

        if (isset($condition['any']) && is_array($condition['any'])) {
            foreach ($condition['any'] as $rule) {
                if (is_array($rule) && $this->matches($rule, $data)) {
                    return true;
                }
            }

            return false;
        }

        if (isset($condition['not']) && is_array($condition['not'])) {
            return ! $this->matches($condition['not'], $data);
        }

        $operator = ConditionOperator::from((string) $condition['operator']);
        [$found, $actual] = $this->readField($data, (string) $condition['field']);

        if ($operator === ConditionOperator::Exists) {
            return $found;
        }

        // A missing field makes every comparison false (ADR-069).
        return $found && $operator->compare($actual, $condition['value'] ?? null);
    }

    private function validateRule(mixed $rule, int $depth, int &$comparisons): void
    {
        if (! is_array($rule) || $rule === []) {
            throw new DomainException('A workflow condition rule must be a non-empty object.');
        }

        if ($depth > self::MAX_DEPTH) {
            throw new DomainException(sprintf(
                'A workflow condition cannot be nested more than %d levels deep.',
                self::MAX_DEPTH,
            ));
        }

        $keys = array_keys($rule);

        if ($keys === ['all'] || $keys === ['any']) {
            $rules = $rule[$keys[0]];

            if (! is_array($rules) || ! array_is_list($rules) || $rules === []) {
                throw new DomainException('A workflow condition group must contain a list of rules.');
            }

            foreach ($rules as $childRule) {
                $this->validateRule($childRule, $depth + 1, $comparisons);
            }

            return;
        }

        if ($keys === ['not']) {
            $this->validateRule($rule['not'], $depth + 1, $comparisons);

            return;
        }

        $this->validateComparison($rule);

        $comparisons++;

        if ($comparisons > self::MAX_COMPARISONS) {
            throw new DomainException(sprintf(
                'A workflow condition cannot contain more than %d comparisons.',
                self::MAX_COMPARISONS,
            ));
        }
    }

    /**
     * @param  array<array-key, mixed>  $rule
     */
    private function validateComparison(array $rule): void
    {
        $field = $rule['field'] ?? null;

        if (! is_string($field) || preg_match('/^[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)*$/D', $field) !== 1) {
            throw new DomainException('A workflow condition field must be a dot-separated context path.');
        }

        $operator = is_string($rule['operator'] ?? null)
            ? ConditionOperator::tryFrom($rule['operator'])
            : null;

        if ($operator === null) {
            throw new DomainException('A workflow condition uses an unsupported operator.');
        }

        $allowedKeys = $operator->requiresValue()
            ? ['field', 'operator', 'value']
            : ['field', 'operator'];

        $keys = array_keys($rule);
        sort($keys);
        sort($allowedKeys);

        if ($keys !== $allowedKeys) {
            throw new DomainException(sprintf(
                'A workflow condition using "%s" must contain exactly: %s.',
                $operator->value,
                implode(', ', $allowedKeys),
            ));
        }

        if ($operator->requiresValue() && ! $operator->acceptsValue($rule['value'])) {
            throw new DomainException(sprintf(
                'A workflow condition has an invalid value for the "%s" operator.',
                $operator->value,
            ));
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array{0: bool, 1: mixed}
     */
    private function readField(array $data, string $path): array
    {
        $value = $data;

        foreach (explode('.', $path) as $key) {
            if (! is_array($value) || ! array_key_exists($key, $value)) {
                return [false, null];
            }

            $value = $value[$key];
        }

        return [true, $value];
    }
}
