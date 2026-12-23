<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowInstanceReader;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowGraph;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateDraftVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateWorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Application\UseCases\PublishWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\SaveDraftGraph;
use NavinPrakash\LaravelWorkflow\Application\UseCases\StartWorkflow;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);
});

/**
 * Start -> SDLC -> Decision -[wsa_hectares > 5]-> DLC -> Level 1 -> End
 *                           \-[fallback]-------------> Level 1
 *
 * @param  list<array<string, mixed>>|null  $decisionTransitions  replaces the decision's outgoing transitions
 * @return array{nodes: list<array<string, mixed>>, transitions: list<array<string, mixed>>}
 */
function wsaGraph(?array $decisionTransitions = null): array
{
    [$start, $sdlc, $decision, $dlc, $level1, $end] = array_map(fn (): string => (string) Str::uuid7(), range(1, 6));
    $task = fn (string $id, string $title): array => ['id' => $id, 'type' => 'core.human_task', 'configuration' => [
        'title' => $title,
        'outcomes' => ['forward'],
        'assignees' => [['type' => 'user', 'id' => '42']],
    ]];
    $link = fn (string $source, string $target, string $type = 'exclusive', array $configuration = []): array => [
        'id' => (string) Str::uuid7(), 'source' => $source, 'target' => $target, 'type' => $type, 'configuration' => $configuration,
    ];

    return [
        'nodes' => [
            ['id' => $start, 'type' => 'core.start', 'configuration' => []],
            $task($sdlc, 'SDLC'),
            ['id' => $decision, 'type' => 'core.decision', 'configuration' => []],
            $task($dlc, 'DLC'),
            $task($level1, 'Level 1'),
            ['id' => $end, 'type' => 'core.end', 'configuration' => []],
        ],
        'transitions' => [
            $link($start, $sdlc),
            $link($sdlc, $decision, configuration: ['outcome' => 'forward']),
            ...($decisionTransitions === null ? [
                $link($decision, $dlc, configuration: ['condition' => ['field' => 'wsa_hectares', 'operator' => 'greater_than', 'value' => 5]]),
                $link($decision, $level1, 'default'),
            ] : array_map(fn (array $transition): array => $link($decision, $transition['to'] === 'dlc' ? $dlc : $level1, ...$transition['as']), $decisionTransitions)),
            $link($dlc, $level1, configuration: ['outcome' => 'forward']),
            $link($level1, $end, configuration: ['outcome' => 'forward']),
        ],
    ];
}

/**
 * @param  array<string, mixed>  $graph
 */
function publishWsa(array $graph): void
{
    app(CreateWorkflowDefinition::class)->execute('caa_form_1', 'CAA Form I');
    $draft = app(CreateDraftVersion::class)->execute('caa_form_1');
    app(SaveDraftGraph::class)->execute($draft->id(), 0, $graph);
    app(PublishWorkflowVersion::class)->execute($draft->id());
}

function waitingTitle(PublicId $instanceId): ?string
{
    return app(WorkflowInstanceReader::class)->find($instanceId)?->waitingTasks()[0]->title ?? null;
}

it('routes by water spread area after SDLC', function (float $wsa, array $expectedPath): void {
    publishWsa(wsaGraph());
    $service = app(WorkflowExecutionService::class);
    $instanceId = app(StartWorkflow::class)->execute('caa_form_1', 'application', '1001', ['wsa_hectares' => $wsa])->instance()->id();

    $path = [];
    while (($title = waitingTitle($instanceId)) !== null) {
        $path[] = $title;
        $service->completeHumanTask($instanceId, 'forward', '42');
    }

    expect($path)->toBe($expectedPath)
        ->and(app(WorkflowInstanceReader::class)->find($instanceId)?->status()->value)->toBe('completed');
})->with([
    'above 5 hectares' => [18.4, ['SDLC', 'DLC', 'Level 1']],
    'below 5 hectares' => [3.0, ['SDLC', 'Level 1']],
    'exactly 5 hectares takes the fallback' => [5.0, ['SDLC', 'Level 1']],
]);

it('records the conditions the decision evaluated', function (): void {
    publishWsa(wsaGraph());
    $instanceId = app(StartWorkflow::class)->execute('caa_form_1', 'application', '1001', ['wsa_hectares' => 18.4])->instance()->id();
    app(WorkflowExecutionService::class)->completeHumanTask($instanceId, 'forward', '42');

    $followed = array_values(array_filter(
        app(WorkflowInstanceReader::class)->history($instanceId),
        fn ($entry): bool => $entry->type()->value === 'transition.followed' && ($entry->data()['evaluated_conditions'] ?? []) !== [],
    ));

    // Transition ID => whether its condition matched: the one condition matched.
    expect($followed)->toHaveCount(1)
        ->and(array_values($followed[0]->data()['evaluated_conditions']))->toBe([true]);
});

it('rejects a decision without a condition and exactly one fallback', function (array $transitions): void {
    expect(fn () => publishWsa(wsaGraph($transitions)))
        ->toThrow(InvalidWorkflowGraph::class, 'A decision needs at least one conditional transition and exactly one fallback transition.');
})->with([
    'no fallback' => [[
        ['to' => 'dlc', 'as' => ['exclusive', ['condition' => ['field' => 'wsa_hectares', 'operator' => 'greater_than', 'value' => 5]]]],
        ['to' => 'level1', 'as' => ['exclusive', ['condition' => ['field' => 'wsa_hectares', 'operator' => 'less_than_or_equal', 'value' => 5]]]],
    ]],
    'only a fallback' => [[
        ['to' => 'dlc', 'as' => ['default', []]],
    ]],
]);
