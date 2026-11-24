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
