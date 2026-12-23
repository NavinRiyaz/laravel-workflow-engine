<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateDraftVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateWorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Application\UseCases\PublishWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\SaveDraftGraph;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Tests\TestCase;

/** The package API under its default prefix. */
const API = '/api/workflow/v1';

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
                'title' => 'Clerk review',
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

/**
 * Create a workflow and publish a first version with the designer graph.
 */
function publishFirstVersion(string $key): PublicId
{
    app(CreateWorkflowDefinition::class)->execute($key, 'Licence application');

    $draft = app(CreateDraftVersion::class)->execute($key);
    app(SaveDraftGraph::class)->execute($draft->id(), 0, designerGraph());
    app(PublishWorkflowVersion::class)->execute($draft->id());

    return $draft->id();
}

function allowWorkflowAbilities(string ...$abilities): void
{
    foreach ($abilities as $ability) {
        Gate::define($ability, fn (): bool => true);
    }
}
