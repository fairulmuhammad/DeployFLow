<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every request a stable correlation id.
 *
 * The id is echoed on the response and is available to error envelopes via
 * `X-Request-Id`, per docs/API.md §1. DF-032: it is also bound into the
 * log context (`Log::withContext`) so every application log line emitted
 * while handling the request carries `request_id` (JSON stderr channel
 * in production, docs/OPERATIONS.md §5 correlation). Terminable
 * middleware (DF-032 review; Laravel detects `terminate()` by
 * duck-typing): `terminate()` clears the shared log context AFTER
 * the response (and any exception rendering, which also logs) is
 * done, so long-running runtimes (Octane) cannot misattribute
 * later work to this request.
 */
final class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $request->headers->get('X-Request-Id');

        if ($requestId === null || preg_match('/^[A-Za-z0-9._-]{1,100}$/', $requestId) !== 1) {
            $requestId = (string) Str::uuid7();
        }

        $request->headers->set('X-Request-Id', $requestId);

        Log::withContext(['request_id' => $requestId]);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $requestId);

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        Log::withoutContext(['request_id']);
    }
}
