<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\ConditionEvaluator;

function conditionContext(): array
{
    return [
        'applicant' => ['category' => 'industrial', 'district' => null],
        'project' => ['cost' => 6000000],
        'documents_verified' => true,
    ];
}

it('evaluates comparisons against context paths', function (array $condition, bool $expected): void {
    expect((new ConditionEvaluator)->matches($condition, conditionContext()))->toBe($expected);
})->with([
    'nested equals' => [['field' => 'applicant.category', 'operator' => 'equals', 'value' => 'industrial'], true],
    'number comparison' => [['field' => 'project.cost', 'operator' => 'greater_than', 'value' => 5000000], true],
    'boolean equals' => [['field' => 'documents_verified', 'operator' => 'equals', 'value' => true], true],
    'missing field' => [['field' => 'project.area', 'operator' => 'less_than', 'value' => 10], false],
    'missing field with not_equals' => [['field' => 'project.area', 'operator' => 'not_equals', 'value' => 10], false],
    'path through a scalar' => [['field' => 'project.cost.amount', 'operator' => 'exists'], false],
    'exists for a null value' => [['field' => 'applicant.district', 'operator' => 'exists'], true],
    'exists for a missing value' => [['field' => 'applicant.phone', 'operator' => 'exists'], false],
]);

it('evaluates all, any and not groups', function (array $condition, bool $expected): void {
    expect((new ConditionEvaluator)->matches($condition, conditionContext()))->toBe($expected);
})->with([
    'all match' => [['all' => [
        ['field' => 'applicant.category', 'operator' => 'equals', 'value' => 'industrial'],
        ['field' => 'project.cost', 'operator' => 'greater_than', 'value' => 5000000],
    ]], true],
    'all with one mismatch' => [['all' => [
        ['field' => 'applicant.category', 'operator' => 'equals', 'value' => 'industrial'],
        ['field' => 'project.cost', 'operator' => 'less_than', 'value' => 5000000],
    ]], false],
    'any with one match' => [['any' => [
        ['field' => 'applicant.category', 'operator' => 'equals', 'value' => 'commercial'],
        ['field' => 'documents_verified', 'operator' => 'equals', 'value' => true],
    ]], true],
    'not' => [['not' => ['field' => 'applicant.category', 'operator' => 'in', 'value' => ['commercial']]], true],
]);

it('accepts a valid condition', function (): void {
    (new ConditionEvaluator)->assertValid(['any' => [
        ['field' => 'applicant.category', 'operator' => 'in', 'value' => ['industrial', 'mining']],
        ['not' => ['field' => 'documents_verified', 'operator' => 'exists']],
    ]]);
})->throwsNoExceptions();

it('rejects invalid conditions', function (array $condition, string $message): void {
    expect(fn () => (new ConditionEvaluator)->assertValid($condition))
        ->toThrow(DomainException::class, $message);
})->with([
    'empty rule' => [[], 'A workflow condition rule must be a non-empty object.'],
    'empty group' => [['all' => []], 'A workflow condition group must contain a list of rules.'],
    'unknown operator' => [['field' => 'a', 'operator' => 'matches_regex', 'value' => '.*'], 'A workflow condition uses an unsupported operator.'],
    'invalid field' => [['field' => 'a..b', 'operator' => 'exists'], 'A workflow condition field must be a dot-separated context path.'],
    'missing value' => [['field' => 'a', 'operator' => 'equals'], 'must contain exactly: field, operator, value.'],
    'exists with a value' => [['field' => 'a', 'operator' => 'exists', 'value' => 1], 'must contain exactly: field, operator.'],
    'unknown key' => [['field' => 'a', 'operator' => 'equals', 'value' => 1, 'php' => 'x'], 'must contain exactly: field, operator, value.'],
    'invalid value' => [['field' => 'a', 'operator' => 'greater_than', 'value' => '10'], 'invalid value for the "greater_than" operator'],
]);

it('rejects conditions nested too deeply', function (): void {
    $condition = ['field' => 'a', 'operator' => 'exists'];

    for ($level = 0; $level < 5; $level++) {
        $condition = ['not' => $condition];
    }

    expect(fn () => (new ConditionEvaluator)->assertValid($condition))
        ->toThrow(DomainException::class, 'cannot be nested more than 5 levels deep');
});

it('rejects conditions with too many comparisons', function (): void {
    $comparisons = array_fill(0, 51, ['field' => 'a', 'operator' => 'exists']);

    expect(fn () => (new ConditionEvaluator)->assertValid(['any' => $comparisons]))
        ->toThrow(DomainException::class, 'cannot contain more than 50 comparisons');
});
