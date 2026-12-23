<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NavinPrakash\LaravelWorkflow\Application\Contracts\AssigneeResolver;
use NavinPrakash\LaravelWorkflow\Application\Contracts\RoleDirectory;
use NavinPrakash\LaravelWorkflow\Application\Contracts\TaskInbox;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowGraph;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\UnresolvableAssignmentTarget;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateDraftVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateWorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Application\UseCases\PublishWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\SaveDraftGraph;
use NavinPrakash\LaravelWorkflow\Application\UseCases\StartWorkflow;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\AssignmentTarget;
use NavinPrakash\LaravelWorkflow\Infrastructure\Assignment\RoleTable;
use NavinPrakash\LaravelWorkflow\Infrastructure\Assignment\TableAssigneeResolver;
use NavinPrakash\LaravelWorkflow\Infrastructure\Assignment\UserAssigneeResolver;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    Schema::create('app_roles', function ($table): void {
        $table->id();
        $table->string('name');
    });
    Schema::create('app_role_user', function ($table): void {
        $table->unsignedBigInteger('user_id');
        $table->unsignedBigInteger('role_id');
    });

    DB::table('app_roles')->insert([['id' => 3, 'name' => 'SDLC Officer'], ['id' => 5, 'name' => 'DLC Officer']]);
    DB::table('app_role_user')->insert([
        ['user_id' => 11, 'role_id' => 3],
        ['user_id' => 12, 'role_id' => 3],
        ['user_id' => 13, 'role_id' => 5],
    ]);
});

function useRolesTable(bool $withMembers = true): void
{
    config(['laravel-workflow.roles' => [
        'table' => 'app_roles',
        'id_column' => 'id',
        'label_column' => 'name',
        'members_table' => $withMembers ? 'app_role_user' : null,
        'members_user_column' => 'user_id',
        'members_role_column' => 'role_id',
    ]]);
    app()->forgetInstance(AssigneeResolver::class);
}

/**
 * @param  list<array{type: string, id: string}>  $assignees
 */
function publishWithAssignees(array $assignees): PublicId
{
    $graph = designerGraph();
    $graph['nodes'][1]['configuration']['assignees'] = $assignees;

    app(CreateWorkflowDefinition::class)->execute('permit', 'Permit');
    $draft = app(CreateDraftVersion::class)->execute('permit');
    app(SaveDraftGraph::class)->execute($draft->id(), 0, $graph);
    app(PublishWorkflowVersion::class)->execute($draft->id());

    return $draft->id();
}

it('lists the host roles by name with their ids', function (): void {
    useRolesTable();

    $roles = app(RoleDirectory::class)->roles();

    expect(array_map(fn ($role): array => [$role->id, $role->label], $roles ?? []))
        ->toBe([['5', 'DLC Officer'], ['3', 'SDLC Officer']]);
});

it('reports no roles table when none is configured', function (): void {
    expect(app(RoleDirectory::class)->roles())->toBeNull();
});

it('serves the roles to the designer behind the edit gate', function (): void {
    useRolesTable();
    $this->actingAs((new User)->forceFill(['id' => 1]));

    $this->getJson(API.'/roles')->assertForbidden();

    allowWorkflowAbilities('workflow.edit');

    $this->getJson(API.'/roles')
        ->assertOk()
        ->assertExactJson([
            'data' => [['id' => '5', 'label' => 'DLC Officer'], ['id' => '3', 'label' => 'SDLC Officer']],
            'meta' => ['configured' => true],
        ]);
});

it('tells the designer when no roles table is configured', function (): void {
    allowWorkflowAbilities('workflow.edit');
    $this->actingAs((new User)->forceFill(['id' => 1]));

    $this->getJson(API.'/roles')->assertExactJson(['data' => [], 'meta' => ['configured' => false]]);
});

it('assigns a role task to every member of the role', function (): void {
    useRolesTable();
    publishWithAssignees([['type' => 'role', 'id' => '3']]);

    app(StartWorkflow::class)->execute('permit', 'application', '1001');

    expect(app(TaskInbox::class)->openTasksFor('11'))->toHaveCount(1)
        ->and(app(TaskInbox::class)->openTasksFor('12'))->toHaveCount(1)
        ->and(app(TaskInbox::class)->openTasksFor('13'))->toBe([]);
});

it('refuses to publish a role that is not in the roles table', function (): void {
    useRolesTable();

    expect(fn () => publishWithAssignees([['type' => 'role', 'id' => '99']]))
        ->toThrow(InvalidWorkflowGraph::class, 'A human task is assigned to role "99", which is not in the roles table.');
});

it('leaves roles to the host resolver without a members table', function (): void {
    useRolesTable(withMembers: false);
    publishWithAssignees([['type' => 'role', 'id' => '3']]);

    expect(app(AssigneeResolver::class))->toBeInstanceOf(UserAssigneeResolver::class)
        ->and(fn () => app(StartWorkflow::class)->execute('permit', 'application', '1001'))
        ->toThrow(UnresolvableAssignmentTarget::class);
});

it('resolves users to themselves and refuses other target types', function (): void {
    $resolver = new TableAssigneeResolver(new RoleTable('app_roles', 'id', 'name', 'app_role_user'));
    $instance = new WorkflowInstance(
        id: PublicId::fromString('019a0000-0000-7000-8000-000000000901'),
        workflowVersionId: PublicId::fromString('019a0000-0000-7000-8000-000000000902'),
        subjectType: 'application',
        subjectId: '1',
    );

    expect($resolver->resolve(new AssignmentTarget('user', '42'), $instance))->toBe(['42'])
        ->and($resolver->resolve(new AssignmentTarget('role', '5'), $instance))->toBe(['13'])
        ->and(fn () => $resolver->resolve(new AssignmentTarget('team', 'a'), $instance))->toThrow(UnresolvableAssignmentTarget::class);
});

it('rejects unsafe names in the roles config', function (string $table, string $column): void {
    new RoleTable($table, $column, 'name');
})->with([
    'SQL in the table' => ['roles; DROP TABLE users', 'id'],
    'two dots' => ['a.b.c', 'id'],
    'SQL in a column' => ['roles', 'id OR 1=1'],
])->throws(InvalidArgumentException::class);
