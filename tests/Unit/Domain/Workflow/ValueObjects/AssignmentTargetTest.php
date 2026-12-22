<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\AssignmentTarget;

it('reads a target from node configuration', function (): void {
    $target = AssignmentTarget::fromConfiguration(['type' => 'role', 'id' => 'junior_clerk']);

    expect($target->type())->toBe('role')
        ->and($target->id())->toBe('junior_clerk');
});

it('rejects a malformed target', function (mixed $configuration, string $message): void {
    expect(fn () => AssignmentTarget::fromConfiguration($configuration))
        ->toThrow(DomainException::class, $message);
})->with([
    'not an object' => ['role', 'An assignment target must contain a type and an id.'],
    'missing id' => [['type' => 'role'], 'An assignment target must contain a type and an id.'],
    'numeric id' => [['type' => 'user', 'id' => 42], 'An assignment target must contain a type and an id.'],
    'type not an identifier' => [['type' => 'Role', 'id' => 'clerk'], 'An assignment target type must be a lowercase identifier.'],
    'blank id' => [['type' => 'role', 'id' => ' '], 'An assignment target requires an identifier.'],
]);
