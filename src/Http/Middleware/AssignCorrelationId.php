<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Give every API request a correlation ID (ADR-044): the caller's
 * X-Request-Id when it is safe to echo, otherwise a new one.
 */
final class AssignCorrelationId
{
    public const ATTRIBUTE = 'laravel-workflow.correlation_id';

    public function handle(Request $request, Closure $next): Response
    {
        $header = $request->header('X-Request-Id');

        $correlationId = is_string($header) && preg_match('/\A[A-Za-z0-9._-]{1,100}\z/', $header) === 1
            ? $header
            : (string) Str::uuid7();

        $request->attributes->set(self::ATTRIBUTE, $correlationId);

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('X-Request-Id', $correlationId);

        return $response;
    }
}
