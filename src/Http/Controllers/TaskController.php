<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\TaskInbox;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Http\Resources\TaskResource;

final readonly class TaskController
{
    /**
     * The authenticated user's own tasks, so no gate is needed (ADR-078).
     */
    public function index(Request $request, TaskInbox $inbox): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;

        $input = $request->validate([
            'limit' => ['sometimes', 'integer', 'between:1,200'],
            'after' => ['sometimes', 'string'],
        ]);

        $limit = (int) ($input['limit'] ?? 50);

        try {
            $tasks = $inbox->openTasksFor(
                (string) $user->getAuthIdentifier(),
                $limit,
                isset($input['after']) ? PublicId::fromString($input['after']) : null,
            );
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['after' => 'The cursor does not exist.']);
        }

        $last = end($tasks);

        return TaskResource::collection($tasks)
            ->additional(['meta' => [
                'next_cursor' => count($tasks) === $limit && $last !== false ? $last->assignmentId()->toString() : null,
            ]])
            ->response();
    }
}
