<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Tests\Unit\Application\UseCases;

use DomainException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\ActionHandler;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionInput;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionResult;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ActionHandlerNotFound;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionNotFound;
use NavinPrakash\LaravelWorkflow\Application\Services\ActionHandlerRegistry;
use NavinPrakash\LaravelWorkflow\Application\UseCases\PublishWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\ValidateWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphValidator;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;
use RuntimeException;

final class PublishWorkflowVersionTest implements WorkflowVersionRepository
{
    public ?WorkflowVersion $version = null;

    public ?WorkflowVersion $savedVersion = null;

    public int $saveCalls = 0;

    public function findById(PublicId $id): ?WorkflowVersion
    {
        if ($this->version === null || ! $this->version->id()->equals($id)) {
            return null;
        }

        return $this->version;
    }

    public function findLatestForDefinition(PublicId $definitionId): ?WorkflowVersion
    {
        return null;
    }

    public function save(WorkflowVersion $version): WorkflowVersion
    {
        $this->savedVersion = $version;
        $this->saveCalls++;

        return $version;
    }
}

function createPublishTestVersion(): WorkflowVersion
{
    $version = new WorkflowVersion(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000010'),
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000011'),
    );

    $start = new WorkflowNode(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000020'),
        NodeType::start(),
        [],
    );

    $end = new WorkflowNode(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000021'),
        NodeType::end(),
        [],
    );

    $version->addNode($start);
    $version->addNode($end);

    $version->addTransition(
        new WorkflowTransition(
            PublicId::fromString('01933b5e-7b00-7000-8000-000000000022'),
            $start->id(),
            $end->id(),
            TransitionType::Exclusive,
            [],
        ),
    );

    return $version;
}

/**
 * @param  array<string, mixed>  $actionConfiguration
 */
function createPublishTestVersionWithAction(array $actionConfiguration): WorkflowVersion
{
    $version = new WorkflowVersion(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000010'),
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000011'),
    );

    $start = new WorkflowNode(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000020'),
        NodeType::start(),
        [],
    );

    $action = new WorkflowNode(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000023'),
        NodeType::action(),
        $actionConfiguration,
    );

    $end = new WorkflowNode(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000021'),
        NodeType::end(),
        [],
    );

    $version->addNode($start);
    $version->addNode($action);
    $version->addNode($end);

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000024'),
        $start->id(),
        $action->id(),
        TransitionType::Exclusive,
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000025'),
        $action->id(),
        $end->id(),
        TransitionType::Exclusive,
        [],
    ));

    return $version;
}

beforeEach(function (): void {
    $this->repository = new PublishWorkflowVersionTest;
    $this->validator = new GraphValidator;
    $this->actionHandlers = new ActionHandlerRegistry;

    $this->useCase = new PublishWorkflowVersion(
        $this->repository,
        new ValidateWorkflowVersion($this->repository, $this->validator, $this->actionHandlers),
    );
});

it('publishes a valid workflow version', function (): void {
    $version = createPublishTestVersion();

    $this->repository->version = $version;

    $this->useCase->execute($version->id());

    expect($version->status())->toBe(WorkflowVersionStatus::Published)
        ->and($this->repository->savedVersion)->toBe($version)
        ->and($this->repository->saveCalls)->toBe(1);
});

it('throws when the workflow version does not exist', function (): void {
    $versionId = PublicId::fromString(
        '01933b5e-7b00-7000-8000-000000000030',
    );

    expect(fn () => $this->useCase->execute($versionId))
        ->toThrow(WorkflowVersionNotFound::class);

    expect($this->repository->saveCalls)->toBe(0);
});

it('does not publish an invalid workflow graph', function (): void {
    $version = new WorkflowVersion(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000010'),
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000011'),
    );

    $this->repository->version = $version;

    expect(fn () => $this->useCase->execute($version->id()))
        ->toThrow(DomainException::class);

    expect($version->status())->toBe(WorkflowVersionStatus::Draft)
        ->and($this->repository->saveCalls)->toBe(0);
});

it('does not publish an already published workflow version again', function (): void {
    $version = createPublishTestVersion();

    $validationResult = $this->validator->validate($version);

    $version->publish($validationResult);

    $this->repository->version = $version;

    expect(fn () => $this->useCase->execute($version->id()))
        ->toThrow(DomainException::class);

    expect($version->status())->toBe(WorkflowVersionStatus::Published)
        ->and($this->repository->saveCalls)->toBe(0);
});

it('does not save when graph validation fails', function (): void {
    $version = new WorkflowVersion(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000010'),
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000011'),
    );

    $this->repository->version = $version;

    try {
        $this->useCase->execute($version->id());
    } catch (DomainException) {
        // Expected: the empty graph is invalid.
    }

    expect($this->repository->saveCalls)->toBe(0)
        ->and($version->status())->toBe(WorkflowVersionStatus::Draft);
});

it('propagates repository persistence failures', function (): void {
    $version = createPublishTestVersion();

    $repository = new class($version) implements WorkflowVersionRepository
    {
        public function __construct(
            private readonly WorkflowVersion $version,
        ) {}

        public function findById(PublicId $id): ?WorkflowVersion
        {
            return $this->version->id()->equals($id)
                ? $this->version
                : null;
        }

        public function findLatestForDefinition(PublicId $definitionId): ?WorkflowVersion
        {
            return null;
        }

        public function save(WorkflowVersion $version): WorkflowVersion
        {
            throw new RuntimeException('Persistence failed.');
        }
    };

    $useCase = new PublishWorkflowVersion(
        $repository,
        new ValidateWorkflowVersion($repository, new GraphValidator, new ActionHandlerRegistry),
    );

    expect(fn () => $useCase->execute($version->id()))
        ->toThrow(RuntimeException::class, 'Persistence failed.');

    expect($version->status())->toBe(WorkflowVersionStatus::Published);
});

it('publishes a workflow version whose action is registered', function (): void {
    $this->actionHandlers->register('documents.generate', new class implements ActionHandler
    {
        public function handle(ExecutionInput $input): ExecutionResult
        {
            return ExecutionResult::completed();
        }
    });

    $version = createPublishTestVersionWithAction(['action' => 'documents.generate']);

    $this->repository->version = $version;

    $this->useCase->execute($version->id());

    expect($version->status())->toBe(WorkflowVersionStatus::Published)
        ->and($this->repository->saveCalls)->toBe(1);
});

it('does not publish a workflow version whose action is not registered', function (): void {
    $version = createPublishTestVersionWithAction(['action' => 'documents.unknown']);

    $this->repository->version = $version;

    expect(fn () => $this->useCase->execute($version->id()))
        ->toThrow(ActionHandlerNotFound::class);

    expect($version->status())->toBe(WorkflowVersionStatus::Draft)
        ->and($this->repository->saveCalls)->toBe(0);
});

it('does not publish an action node without an action identifier', function (): void {
    $version = createPublishTestVersionWithAction([]);

    $this->repository->version = $version;

    expect(fn () => $this->useCase->execute($version->id()))
        ->toThrow(DomainException::class, 'A workflow action node must define an action identifier.');

    expect($version->status())->toBe(WorkflowVersionStatus::Draft)
        ->and($this->repository->saveCalls)->toBe(0);
});
