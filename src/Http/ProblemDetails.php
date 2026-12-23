<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ActionHandlerNotFound;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\DraftVersionAlreadyExists;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\HumanTaskNotSpecified;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\HumanTaskNotWaiting;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidHumanTaskOutcome;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowGraph;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowLayout;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\LoopLimitReached;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\NoPublishedVersion;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\NotAssignedToTask;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\SeparationOfDutiesViolation;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\TaskAssignmentConflict;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowDefinitionNotFound;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowDefinitionRetired;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowExecutionNotFound;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowFinished;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowKeyAlreadyExists;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowNotReturned;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionNotDraft;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionNotFound;
use NavinPrakash\LaravelWorkflow\Http\Middleware\AssignCorrelationId;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Render errors on the package's routes as RFC 9457 Problem Details with
 * a stable code (ADR-044). Messages of the package's own exceptions are
 * written for API clients; any other error gets a generic message.
 */
final class ProblemDetails
{
    /**
     * Exception class => [HTTP status, stable code].
     *
     * @var array<class-string<Throwable>, array{int, string}>
     */
    private const MAP = [
        WorkflowDefinitionNotFound::class => [404, 'workflow_not_found'],
        WorkflowVersionNotFound::class => [404, 'workflow_version_not_found'],
        WorkflowKeyAlreadyExists::class => [409, 'workflow_key_taken'],
        WorkflowDefinitionRetired::class => [409, 'workflow_retired'],
        DraftVersionAlreadyExists::class => [409, 'draft_already_exists'],
        WorkflowVersionNotDraft::class => [409, 'workflow_version_not_draft'],
        WorkflowVersionConcurrencyException::class => [409, 'workflow_version_conflict'],
        InvalidWorkflowGraph::class => [422, 'invalid_workflow_graph'],
        ActionHandlerNotFound::class => [422, 'unknown_action'],
        NotAssignedToTask::class => [403, 'not_assigned'],
        TaskAssignmentConflict::class => [409, 'assignment_conflict'],
        SeparationOfDutiesViolation::class => [403, 'separation_of_duties'],
        WorkflowExecutionNotFound::class => [404, 'workflow_instance_not_found'],
        NoPublishedVersion::class => [409, 'no_published_version'],
        HumanTaskNotWaiting::class => [409, 'task_not_waiting'],
        HumanTaskNotSpecified::class => [422, 'task_not_specified'],
        WorkflowNotReturned::class => [409, 'workflow_not_returned'],
        LoopLimitReached::class => [409, 'loop_limit_reached'],
        ExecutionConcurrencyException::class => [409, 'workflow_instance_conflict'],
        WorkflowFinished::class => [409, 'workflow_finished'],
        InvalidHumanTaskOutcome::class => [422, 'invalid_outcome'],
        InvalidWorkflowLayout::class => [422, 'invalid_layout'],
    ];

    /**
     * Whether the exception is one of the package's own, whose message is
     * written for the people using the workflow.
     */
    public static function handles(Throwable $exception): bool
    {
        foreach (array_keys(self::MAP) as $class) {
            if ($exception instanceof $class) {
                return true;
            }
        }

        return false;
    }

    public static function render(Throwable $exception, Request $request): ?JsonResponse
    {
        if (! str_starts_with((string) $request->route()?->getName(), 'laravel-workflow.')) {
            return null;
        }

        [$status, $code, $detail] = self::describe($exception);

        $body = [
            'type' => 'about:blank',
            'title' => Response::$statusTexts[$status] ?? 'Error',
            'status' => $status,
            'detail' => $detail,
            'code' => $code,
            'correlation_id' => $request->attributes->get(AssignCorrelationId::ATTRIBUTE),
        ];

        if ($exception instanceof ValidationException) {
            $body['errors'] = $exception->errors();
        }

        return new JsonResponse($body, $status, ['Content-Type' => 'application/problem+json']);
    }

    /**
     * @return array{int, string, string}
     */
    private static function describe(Throwable $exception): array
    {
        foreach (self::MAP as $class => [$status, $code]) {
            if ($exception instanceof $class) {
                return [$status, $code, $exception->getMessage()];
            }
        }

        if ($exception instanceof AuthenticationException) {
            return [401, 'unauthenticated', 'Authentication is required.'];
        }

        if ($exception instanceof ValidationException) {
            return [422, 'validation_failed', 'The request is not valid.'];
        }

        // Laravel turns authorization and not-found errors into HTTP
        // exceptions before render callbacks run.
        if ($exception instanceof HttpExceptionInterface) {
            return self::describeHttp($exception->getStatusCode());
        }

        return [500, 'internal_error', 'An unexpected error occurred.'];
    }

    /**
     * @return array{int, string, string}
     */
    private static function describeHttp(int $status): array
    {
        return match ($status) {
            403 => [403, 'forbidden', 'You are not allowed to perform this action.'],
            404 => [404, 'not_found', 'The resource was not found.'],
            405 => [405, 'method_not_allowed', 'The HTTP method is not allowed for this resource.'],
            429 => [429, 'too_many_requests', 'Too many requests. Try again later.'],
            default => [$status, 'http_error', Response::$statusTexts[$status] ?? 'The request failed.'],
        };
    }
}
