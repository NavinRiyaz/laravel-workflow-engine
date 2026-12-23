<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Infrastructure\Database\TablePrefix;

it('accepts a valid table prefix', function (string $prefix): void {
    $tablePrefix = new TablePrefix($prefix);

    expect($tablePrefix->value)->toBe($prefix);
})->with([
    'default prefix' => 'workflow_',
    'custom prefix' => 'iam_',
    'underscore prefix' => '_workflow_',
    'prefix with numbers' => 'workflow123_',
]);

it('rejects an empty prefix', function (): void {
    new TablePrefix('');
})->throws(
    InvalidArgumentException::class,
    'The workflow table prefix cannot be empty.'
);

it('rejects a prefix exceeding the maximum length', function (): void {
    new TablePrefix('this_prefix_is_far_too_long');
})->throws(
    InvalidArgumentException::class,
    'The workflow table prefix cannot exceed 20 characters.'
);

it('rejects unsafe characters in the prefix', function (string $prefix): void {
    new TablePrefix($prefix);
})->with([
    'SQL separator' => 'workflow;',
    'whitespace' => 'workflow prefix',
    'hyphen' => 'workflow-',
    'SQL injection attempt' => 'workflow_; DROP TABLE users;--',
    'starts with a number' => '123workflow_',
])->throws(InvalidArgumentException::class);

it('puts the schema in front of the prefix', function (string $prefix, string $expected): void {
    expect((new TablePrefix($prefix, 'workflow'))->value)->toBe($expected);
})->with([
    'no prefix' => ['', 'workflow.'],
    'with a prefix' => ['wf_', 'workflow.wf_'],
]);

it('allows an empty prefix only with a schema', function (): void {
    expect((new TablePrefix('', 'workflow'))->prefix)->toBe('');

    new TablePrefix('');
})->throws(InvalidArgumentException::class, 'The workflow table prefix cannot be empty.');

it('rejects unsafe schema names', function (string $schema): void {
    new TablePrefix('', $schema);
})->with([
    'dot' => 'workflow.public',
    'quote' => 'workflow"',
    'SQL injection attempt' => 'workflow; DROP SCHEMA public',
    'starts with a number' => '1workflow',
    'too long' => str_repeat('s', 64),
])->throws(InvalidArgumentException::class, 'The workflow database schema may contain only letters');
