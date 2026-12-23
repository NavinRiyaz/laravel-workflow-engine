<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use NavinPrakash\LaravelWorkflow\Application\Contracts\AssigneeResolver;
use NavinPrakash\LaravelWorkflow\Application\Contracts\Clock;
use NavinPrakash\LaravelWorkflow\Application\Contracts\ExecutionRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\IdentifierGenerator;
use NavinPrakash\LaravelWorkflow\Application\Contracts\RoleDirectory;
use NavinPrakash\LaravelWorkflow\Application\Contracts\TaskInbox;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowCatalog;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowDefinitionRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowInstanceReader;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowLayoutRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\Services\ActionHandlerRegistry;
use NavinPrakash\LaravelWorkflow\Http\Middleware\AssignCorrelationId;
use NavinPrakash\LaravelWorkflow\Http\ProblemDetails;
use NavinPrakash\LaravelWorkflow\Infrastructure\Assignment\RoleTable;
use NavinPrakash\LaravelWorkflow\Infrastructure\Assignment\TableAssigneeResolver;
use NavinPrakash\LaravelWorkflow\Infrastructure\Assignment\TableRoleDirectory;
use NavinPrakash\LaravelWorkflow\Infrastructure\Assignment\UserAssigneeResolver;
use NavinPrakash\LaravelWorkflow\Infrastructure\Console\CheckDeadlinesCommand;
use NavinPrakash\LaravelWorkflow\Infrastructure\Console\DispatchOutboxCommand;
use NavinPrakash\LaravelWorkflow\Infrastructure\Console\InstallCommand;
use NavinPrakash\LaravelWorkflow\Infrastructure\Console\PruneOutboxCommand;
use NavinPrakash\LaravelWorkflow\Infrastructure\Identifiers\SymfonyUuidV7Generator;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentExecutionRepository;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentTaskInbox;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentWorkflowCatalog;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentWorkflowDefinitionRepository;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentWorkflowInstanceReader;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentWorkflowLayoutRepository;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentWorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Infrastructure\Time\SystemClock;

final class LaravelWorkflowServiceProvider extends ServiceProvider
{
    /**
     * Register package services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/laravel-workflow.php',
            'laravel-workflow',
        );

        $this->app->singleton(
            IdentifierGenerator::class,
            SymfonyUuidV7Generator::class,
        );

        $this->app->singleton(
            WorkflowDefinitionRepository::class,
            EloquentWorkflowDefinitionRepository::class,
        );

        $this->app->singleton(
            WorkflowVersionRepository::class,
            EloquentWorkflowVersionRepository::class,
        );

        $this->app->singleton(
            ExecutionRepository::class,
            EloquentExecutionRepository::class,
        );

        $this->app->singleton(
            ActionHandlerRegistry::class,
        );

        $this->app->singleton(
            TaskInbox::class,
            EloquentTaskInbox::class,
        );

        $this->app->singleton(
            WorkflowCatalog::class,
            EloquentWorkflowCatalog::class,
        );

        $this->app->singleton(
            WorkflowInstanceReader::class,
            EloquentWorkflowInstanceReader::class,
        );

        $this->app->singleton(
            WorkflowLayoutRepository::class,
            EloquentWorkflowLayoutRepository::class,
        );

        // Roles resolve through the configured members table (ADR-088); hosts
        // bind their own resolver for anything else, e.g. jurisdiction (ADR-074).
        $this->app->singleton(AssigneeResolver::class, function (): AssigneeResolver {
            $roles = RoleTable::fromConfig();

            return $roles?->membersTable === null ? new UserAssigneeResolver : new TableAssigneeResolver($roles);
        });

        $this->app->singleton(RoleDirectory::class, TableRoleDirectory::class);

        $this->app->singleton(
            Clock::class,
            SystemClock::class
        );
    }

    /**
     * Bootstrap package resources.
     */
    public function boot(): void
    {
        $this->loadMigrationsFrom(
            __DIR__.'/../database/migrations',
        );

        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class, DispatchOutboxCommand::class, CheckDeadlinesCommand::class, PruneOutboxCommand::class]);
        }

        $this->registerRoutes();
        $this->registerWebRoutes();

        // Blade components: <x-workflow::task-inbox /> and <x-workflow::instance /> (ADR-085).
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'workflow');
        Blade::componentNamespace('NavinPrakash\\LaravelWorkflow\\View\\Components', 'workflow');

        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/workflow'),
        ], 'laravel-workflow-views');

        $this->publishes([
            __DIR__.'/../resources/css/workflow.css' => public_path('vendor/laravel-workflow/workflow.css'),
        ], 'laravel-workflow-assets');

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'laravel-workflow-migrations');

        $this->publishes([
            __DIR__.'/../config/laravel-workflow.php' => config_path('laravel-workflow.php'),
        ], 'laravel-workflow-config');
    }

    private function registerWebRoutes(): void
    {
        if (config('laravel-workflow.web.enabled') !== true || $this->app->routesAreCached()) {
            return;
        }

        /** @var list<string> $middleware */
        $middleware = config('laravel-workflow.web.middleware', []);

        // A different name prefix keeps these routes out of the API's Problem Details.
        Route::prefix((string) config('laravel-workflow.web.prefix'))
            ->middleware($middleware)
            ->name('laravel-workflow-web.')
            ->group(__DIR__.'/../routes/web.php');
    }

    private function registerRoutes(): void
    {
        if (config('laravel-workflow.routes.enabled') !== true) {
            return;
        }

        // Errors on the package's routes become Problem Details (ADR-044).
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                $handler->renderable(ProblemDetails::render(...));
            }
        });

        if ($this->app->routesAreCached()) {
            return;
        }

        /** @var list<string> $middleware */
        $middleware = config('laravel-workflow.routes.middleware', []);

        Route::prefix((string) config('laravel-workflow.routes.prefix'))
            ->middleware([AssignCorrelationId::class, ...$middleware])
            ->name('laravel-workflow.')
            ->group(__DIR__.'/../routes/api.php');
    }
}
