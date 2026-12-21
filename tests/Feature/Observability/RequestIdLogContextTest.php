<?php

declare(strict_types=1);

use App\Http\Middleware\AssignRequestId;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;

/**
 * @return array<string, mixed>|null
 */
function df032CapturedContext(array $captured, string $message): ?array
{
    foreach (array_reverse($captured) as $event) {
        if ($event instanceof MessageLogged && $event->message === $message) {
            return $event->context;
        }
    }

    return null;
}

it('binds the inbound request_id into the log context during handling (DF-032)', function (): void {
    $captured = [];

    Log::listen(function (MessageLogged $event) use (&$captured): void {
        $captured[] = $event;
    });

    // Log DURING handling: terminate() clears the shared context
    // after the response, so post-request probes correctly see none.
    $middleware = new AssignRequestId;
    $request = Request::create('/healthz', 'GET');
    $request->headers->set('X-Request-Id', 'req-correlation-1');

    $response = $middleware->handle($request, function () {
        Log::warning('df032-context-probe');

        return response('ok');
    });

    $context = df032CapturedContext($captured, 'df032-context-probe');

    expect($context)->not->toBeNull()
        ->and($context['request_id'] ?? null)->toBe('req-correlation-1')
        ->and($response->headers->get('X-Request-Id'))->toBe('req-correlation-1');

    $middleware->terminate($request, $response);
});

it('generates a request_id for log context when the header is absent', function (): void {
    $captured = [];

    Log::listen(function (MessageLogged $event) use (&$captured): void {
        $captured[] = $event;
    });

    $middleware = new AssignRequestId;
    $request = Request::create('/healthz', 'GET');

    $response = $middleware->handle($request, function () {
        Log::warning('df032-generated-probe');

        return response('ok');
    });

    $generated = $response->headers->get('X-Request-Id');
    $context = df032CapturedContext($captured, 'df032-generated-probe');

    expect($generated)->toBeString()
        ->and($context)->not->toBeNull()
        ->and($context['request_id'] ?? null)->toBe($generated);

    $middleware->terminate($request, $response);
});

it('clears the request_id log context on terminate (DF-032 review)', function (): void {
    $captured = [];

    Log::listen(function (MessageLogged $event) use (&$captured): void {
        $captured[] = $event;
    });

    $middleware = new AssignRequestId;
    $request = Request::create('/healthz', 'GET');
    $request->headers->set('X-Request-Id', 'req-terminate-1');

    $response = $middleware->handle($request, fn (): Response => response('ok'));

    Log::warning('df032-during-request');

    $during = df032CapturedContext($captured, 'df032-during-request');

    expect($during['request_id'] ?? null)->toBe('req-terminate-1');

    $middleware->terminate($request, $response);

    Log::warning('df032-after-terminate');

    $after = df032CapturedContext($captured, 'df032-after-terminate');

    expect($after)->not->toBeNull()
        ->and(array_key_exists('request_id', $after ?? []))->toBeFalse();
});
