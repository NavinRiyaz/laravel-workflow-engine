<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\ConditionOperator;

it('compares values strictly', function (ConditionOperator $operator, mixed $actual, mixed $expected, bool $result): void {
    expect($operator->compare($actual, $expected))->toBe($result);
})->with([
    'equals same value' => [ConditionOperator::Equals, 'industrial', 'industrial', true],
    'equals different type' => [ConditionOperator::Equals, '5', 5, false],
    'not equals' => [ConditionOperator::NotEquals, 'commercial', 'industrial', true],
    'not equals same value' => [ConditionOperator::NotEquals, 5, 5, false],
    'greater than' => [ConditionOperator::GreaterThan, 10, 5, true],
    'greater than equal value' => [ConditionOperator::GreaterThan, 5, 5, false],
    'greater than with a numeric string' => [ConditionOperator::GreaterThan, '10', 5, false],
    'greater than or equal' => [ConditionOperator::GreaterThanOrEqual, 5, 5, true],
    'less than with floats' => [ConditionOperator::LessThan, 4.5, 5, true],
    'less than or equal' => [ConditionOperator::LessThanOrEqual, 6, 5, false],
    'in' => [ConditionOperator::In, 'b', ['a', 'b'], true],
    'in different type' => [ConditionOperator::In, '1', [1, 2], false],
    'not in' => [ConditionOperator::NotIn, 'c', ['a', 'b'], true],
    'not in present value' => [ConditionOperator::NotIn, 'a', ['a', 'b'], false],
]);

it('accepts only values that suit the operator', function (ConditionOperator $operator, mixed $value, bool $accepted): void {
    expect($operator->acceptsValue($value))->toBe($accepted);
})->with([
    'equals a string' => [ConditionOperator::Equals, 'approved', true],
    'equals null' => [ConditionOperator::Equals, null, true],
    'equals a list' => [ConditionOperator::Equals, ['approved'], false],
    'greater than a number' => [ConditionOperator::GreaterThan, 5000000, true],
    'greater than a string' => [ConditionOperator::GreaterThan, '5000000', false],
    'in a list' => [ConditionOperator::In, ['a', 'b'], true],
    'in an empty list' => [ConditionOperator::In, [], false],
    'in a map' => [ConditionOperator::NotIn, ['a' => 'b'], false],
]);

it('requires a value for every operator except exists', function (): void {
    expect(ConditionOperator::Exists->requiresValue())->toBeFalse()
        ->and(ConditionOperator::Equals->requiresValue())->toBeTrue()
        ->and(ConditionOperator::In->requiresValue())->toBeTrue();
});
