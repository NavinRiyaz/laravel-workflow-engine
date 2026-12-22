<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowDefinitionStatus;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentWorkflowDefinitionRepository;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('persists and retrieves a workflow definition', function (): void {
    $publicId = PublicId::fromString((string) Str::uuid7());

    $definition = new WorkflowDefinition($publicId, testWorkflowKey(), 'Test workflow');

    $repository = new EloquentWorkflowDefinitionRepository;

    $repository->save($definition);

    $persistedDefinition = WorkflowDefinitionModel::query()
        ->where('public_id', $publicId->toString())
        ->first();

    expect($persistedDefinition)
        ->not->toBeNull()
        ->and($persistedDefinition->status)
        ->toBe(WorkflowDefinitionStatus::Active->value);

    $restoredDefinition = $repository->findById($publicId);

    expect($restoredDefinition)
        ->not->toBeNull()
        ->and($restoredDefinition->id()->toString())
        ->toBe($publicId->toString())
        ->and($restoredDefinition->status())
        ->toBe(WorkflowDefinitionStatus::Active);
});

it('returns null when the workflow definition does not exist', function (): void {
    $repository = new EloquentWorkflowDefinitionRepository;

    $result = $repository->findById(
        PublicId::fromString((string) Str::uuid7())
    );

    expect($result)->toBeNull();
});

it('rejects saving a workflow definition with an existing public identifier', function (): void {
    $publicId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $publicId->toString(),
        'status' => WorkflowDefinitionStatus::Active->value,
    ]);

    $duplicateDefinition = new WorkflowDefinition($publicId, testWorkflowKey(), 'Test workflow');

    $repository = new EloquentWorkflowDefinitionRepository;

    expect(fn () => $repository->save($duplicateDefinition))
        ->toThrow(
            LogicException::class,
            'The workflow definition has already been persisted.',
        );

    expect(WorkflowDefinitionModel::query()->count())->toBe(1);
});

it('rejects saving a retired workflow definition', function (): void {
    $publicId = PublicId::fromString((string) Str::uuid7());

    $retiredDefinition = WorkflowDefinition::reconstitute(
        $publicId,
        testWorkflowKey(),
        'Test workflow',
        WorkflowDefinitionStatus::Retired,
    );

    $repository = new EloquentWorkflowDefinitionRepository;

    expect(fn () => $repository->save($retiredDefinition))
        ->toThrow(
            LogicException::class,
            'Only an active workflow definition can be initially persisted.',
        );

    expect(WorkflowDefinitionModel::query()->count())->toBe(0);
});

it('participates in the caller transaction', function (): void {
    $publicId = PublicId::fromString((string) Str::uuid7());

    $definition = new WorkflowDefinition($publicId, testWorkflowKey(), 'Test workflow');

    $repository = new EloquentWorkflowDefinitionRepository;

    expect(fn () => DB::transaction(function () use ($repository, $definition): void {
        $repository->save($definition);

        expect(
            WorkflowDefinitionModel::query()
                ->where('public_id', $definition->id()->toString())
                ->exists()
        )->toBeTrue();

        throw new RuntimeException('Force transaction rollback.');
    }))->toThrow(RuntimeException::class, 'Force transaction rollback.');

    expect(
        WorkflowDefinitionModel::query()
            ->where('public_id', $publicId->toString())
            ->exists()
    )->toBeFalse();
});

it('does not persist a definition when database persistence fails', function (): void {
    $publicId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $publicId->toString(),
        'status' => WorkflowDefinitionStatus::Active->value,
    ]);

    $duplicateDefinition = WorkflowDefinition::reconstitute(
        $publicId,
        testWorkflowKey(),
        'Test workflow',
        WorkflowDefinitionStatus::Active,
    );

    $repository = new EloquentWorkflowDefinitionRepository;

    expect(fn () => $repository->save($duplicateDefinition))
        ->toThrow(LogicException::class);

    expect(WorkflowDefinitionModel::query()->count())->toBe(1);
});

it('persists retirement of an existing workflow definition', function (): void {
    $publicId = PublicId::fromString((string) Str::uuid7());

    $repository = new EloquentWorkflowDefinitionRepository;

    $repository->save(new WorkflowDefinition($publicId, testWorkflowKey(), 'Test workflow'));

    $definition = $repository->findById($publicId);

    expect($definition)->not->toBeNull();

    $definition->retire();

    $repository->save($definition);

    $persistedDefinition = WorkflowDefinitionModel::query()
        ->where('public_id', $publicId->toString())
        ->firstOrFail();

    expect($persistedDefinition->status)
        ->toBe(WorkflowDefinitionStatus::Retired->value);

    $restoredDefinition = $repository->findById($publicId);

    expect($restoredDefinition)
        ->not->toBeNull()
        ->and($restoredDefinition->status())
        ->toBe(WorkflowDefinitionStatus::Retired);
});
