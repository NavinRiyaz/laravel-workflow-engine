<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums;

/**
 * The operators of the condition language (ADR-069).
 *
 * To add an operator: add a case, describe its value in acceptsValue()
 * and its comparison in compare(). Never change or remove an existing
 * operator, because published workflow versions depend on it.
 */
enum ConditionOperator: string
{
    case Equals = 'equals';
    case NotEquals = 'not_equals';
    case GreaterThan = 'greater_than';
    case GreaterThanOrEqual = 'greater_than_or_equal';
    case LessThan = 'less_than';
    case LessThanOrEqual = 'less_than_or_equal';
    case In = 'in';
    case NotIn = 'not_in';
    case Exists = 'exists';

    /**
     * Whether a rule using this operator must provide a "value".
     */
    public function requiresValue(): bool
    {
        return $this !== self::Exists;
    }

    /**
     * Whether the rule's configured value is valid for this operator.
     */
    public function acceptsValue(mixed $value): bool
    {
        return match ($this) {
            self::Equals, self::NotEquals => $value === null || is_scalar($value),
            self::GreaterThan, self::GreaterThanOrEqual,
            self::LessThan, self::LessThanOrEqual => is_int($value) || is_float($value),
            self::In, self::NotIn => is_array($value) && array_is_list($value) && $value !== [],
            self::Exists => true,
        };
    }

    /**
     * Compare a value read from the execution context with the rule's value.
     *
     * Comparisons are strict: "5" never equals 5, and ordering only applies to numbers.
     */
    public function compare(mixed $actual, mixed $expected): bool
    {
        $bothNumbers = (is_int($actual) || is_float($actual))
            && (is_int($expected) || is_float($expected));

        return match ($this) {
            self::Equals => $actual === $expected,
            self::NotEquals => $actual !== $expected,
            self::GreaterThan => $bothNumbers && $actual > $expected,
            self::GreaterThanOrEqual => $bothNumbers && $actual >= $expected,
            self::LessThan => $bothNumbers && $actual < $expected,
            self::LessThanOrEqual => $bothNumbers && $actual <= $expected,
            self::In => is_array($expected) && in_array($actual, $expected, true),
            self::NotIn => is_array($expected) && ! in_array($actual, $expected, true),
            self::Exists => true,
        };
    }
}
