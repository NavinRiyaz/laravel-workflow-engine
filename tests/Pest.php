<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Tests\TestCase;

pest()
    ->extend(TestCase::class)
    ->in('Feature');

/**
 * A unique workflow key for tests that store definitions directly (ADR-077).
 */
function testWorkflowKey(): string
{
    static $sequence = 0;

    return 'test_workflow_'.++$sequence;
}

/**
 * A version number that no other stored test version uses.
 */
function testVersionNumber(): int
{
    static $sequence = 0;

    return ++$sequence;
}

/**
 * Start -> human task (approved/rejected) -> end, in the designer's JSON shape.
 *
 * @return array{nodes: list<array<string, mixed>>, transitions: list<array<string, mixed>>}
 */
function designerGraph(): array
{
    [$start, $task, $end] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];

    return [
        'nodes' => [
            ['id' => $start, 'type' => 'core.start'],
            ['id' => $task, 'type' => 'core.human_task', 'configuration' => [
                'outcomes' => ['approved', 'rejected'],
                'assignees' => [['type' => 'user', 'id' => '42']],
            ]],
            ['id' => $end, 'type' => 'core.end'],
        ],
        'transitions' => [
            ['id' => (string) Str::uuid7(), 'source' => $start, 'target' => $task, 'type' => 'exclusive'],
            ['id' => (string) Str::uuid7(), 'source' => $task, 'target' => $end, 'type' => 'exclusive', 'configuration' => ['outcome' => 'approved']],
            ['id' => (string) Str::uuid7(), 'source' => $task, 'target' => $end, 'type' => 'exclusive', 'configuration' => ['outcome' => 'rejected']],
        ],
    ];
}
