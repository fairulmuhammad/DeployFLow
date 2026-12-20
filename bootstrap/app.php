<?php

declare(strict_types=1);

use App\Domain\Applications\Exceptions\ApplicationArchived;
use App\Domain\Deployments\Exceptions\CannotCancelAfterActivation;
use App\Domain\Deployments\Exceptions\DeploymentAlreadyRunning;
use App\Domain\Deployments\Exceptions\IdempotencyKeyMissing;
use App\Domain\Deployments\Exceptions\IdempotencyKeyReused;
use App\Domain\Deployments\Exceptions\IllegalDeploymentTransition;
use App\Domain\Environments\Exceptions\EnvironmentDisabled;
use App\Domain\GitHub\Exceptions\IntegrationNotConfigured;
use App\Domain\GitHub\Exceptions\RepositoryUnavailable;
use App\Domain\Workers\Exceptions\LeaseLost;
use App\Domain\Workers\Exceptions\LogSequenceConflict;
use App\Domain\Workers\Exceptions\StateConflict;
use App\Domain\Workers\Exceptions\WorkerNameTaken;
use App\Domain\Workers\Exceptions\WorkerUnauthorized;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ResolveOrganization;
use App\Http\Middleware\VerifyWorkerSignature;
use App\Infrastructure\Registry\Exceptions\ImageReferenceInvalid;
use App\Infrastructure\Registry\Exceptions\RegistryNotAllowed;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: [
            __DIR__.'/../routes/web.php',
            __DIR__.'/../routes/organizations.php',
            __DIR__.'/../routes/internal.php',
        ],
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignRequestId::class);

        $middleware->web(append: [
            HandleInertiaRequests::class,
            ResolveOrganization::class,
        ]);

        $middleware->preventRequestForgery(except: [
            'webhooks/github',
            'internal/*',
        ]);

        // Secret values are stored exactly as submitted (I-4). The global
        // TrimStrings middleware would strip meaningful leading/trailing
        // whitespace, e.g. a trailing newline on a PEM signing key.
        // `except` entries are input-key patterns matched with `Str::is`.
        // `content` (worker log chunks, DF-020) is likewise byte-for-byte:
        // leading indentation and trailing newlines are log data.
        $middleware->trimStrings(except: ['variables.*.value', 'content']);

        $middleware->alias([
            'ensure.role' => EnsureRole::class,
            'worker.auth' => VerifyWorkerSignature::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Environment variable values are write-only: never flash the submitted
        // payload into the session (Redis) when validation fails.
        // `content` (worker log chunks, DF-020) gets the same protection:
        // submitted log bytes must never be flashed into the session.
        $exceptions->dontFlash(['variables', 'content']);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('internal/*') || $request->expectsJson(),
        );

        $exceptions->render(function (ApplicationArchived $exception, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => [
                        'code' => $exception->failureCode(),
                        'message' => $exception->getMessage(),
                    ],
                    'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
                ], 409);
            }

            return back()->with('error', $exception->failureCode().' — '.$exception->getMessage());
        });

        $exceptions->render(function (RepositoryUnavailable $exception, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => [
                        'code' => $exception->failureCode(),
                        'message' => $exception->getMessage(),
                        'details' => ['reason' => $exception->reason],
                    ],
                    'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
                ], 422);
            }

            return back()->with('error', $exception->failureCode().' — '.$exception->getMessage());
        });

        $exceptions->render(function (EnvironmentDisabled $exception, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => [
                        'code' => $exception->failureCode(),
                        'message' => $exception->getMessage(),
                    ],
                    'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
                ], 409);
            }

            return back()->with('error', $exception->failureCode().' — '.$exception->getMessage());
        });

        $exceptions->render(function (IntegrationNotConfigured $exception, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => [
                        'code' => $exception->failureCode(),
                        'message' => $exception->getMessage(),
                    ],
                    'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
                ], 422);
            }

            return back()->with('error', $exception->failureCode().' — '.$exception->getMessage());
        });

        // Worker auth/conflict envelopes (WORKER-CONTRACTS §2–§3): internal
        // routes always render JSON — workers must never receive redirects
        // or HTML, and 401s never reveal which check failed.
        $exceptions->render(function (WorkerUnauthorized $exception, Request $request) {
            if (! $request->is('internal/*') && ! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => $exception->failureCode(),
                    'message' => $exception->getMessage(),
                ],
                'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
            ], 401);
        });

        $exceptions->render(function (WorkerNameTaken $exception, Request $request) {
            if (! $request->is('internal/*') && ! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => $exception->failureCode(),
                    'message' => $exception->getMessage(),
                ],
                'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
            ], 409);
        });

        $exceptions->render(function (LeaseLost $exception, Request $request) {
            if (! $request->is('internal/*') && ! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => $exception->failureCode(),
                    'message' => $exception->getMessage(),
                ],
                'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
            ], 409);
        });

        $exceptions->render(function (StateConflict $exception, Request $request) {
            if (! $request->is('internal/*') && ! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => $exception->failureCode(),
                    'message' => $exception->getMessage(),
                ],
                'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
            ], 409);
        });

        $exceptions->render(function (LogSequenceConflict $exception, Request $request) {
            if (! $request->is('internal/*') && ! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => $exception->failureCode(),
                    'message' => $exception->getMessage(),
                ],
                'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
            ], 409);
        });

        $exceptions->render(function (RegistryNotAllowed $exception, Request $request) {
            if (! $request->is('internal/*') && ! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => $exception->failureCode(),
                    'message' => $exception->getMessage(),
                ],
                'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
            ], 422);
        });

        $exceptions->render(function (ImageReferenceInvalid $exception, Request $request) {
            if (! $request->is('internal/*') && ! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => $exception->failureCode(),
                    'message' => $exception->getMessage(),
                ],
                'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
            ], 422);
        });

        $exceptions->render(function (IllegalDeploymentTransition $exception, Request $request) {
            if (! $request->is('internal/*') && ! $request->expectsJson()) {
                return null;
            }

            $details = [];

            if ($exception->from !== null) {
                $details['from'] = $exception->from;
            }

            if ($exception->to !== null) {
                $details['to'] = $exception->to;
            }

            return response()->json([
                'error' => [
                    'code' => $exception->failureCode(),
                    'message' => $exception->getMessage(),
                    'details' => $details,
                ],
                'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
            ], 409);
        });

        // DF-021 deployment lifecycle conflicts (409s, ERROR-CODES.md).
        // Mirrors the ApplicationArchived/EnvironmentDisabled shape:
        // JSON envelope for API callers, Inertia flash otherwise.
        $exceptions->render(function (DeploymentAlreadyRunning $exception, Request $request) {
            if ($request->expectsJson()) {
                $error = [
                    'code' => $exception->failureCode(),
                    'message' => $exception->getMessage(),
                ];

                if ($exception->deploymentId !== null) {
                    $error['details'] = ['deployment_id' => $exception->deploymentId];
                }

                return response()->json([
                    'error' => $error,
                    'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
                ], 409);
            }

            return back()->with('error', $exception->failureCode().' — '.$exception->getMessage());
        });

        $exceptions->render(function (IdempotencyKeyMissing $exception, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => [
                        'code' => $exception->failureCode(),
                        'message' => $exception->getMessage(),
                    ],
                    'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
                ], 422);
            }

            return back()->with('error', $exception->failureCode().' — '.$exception->getMessage());
        });

        $exceptions->render(function (CannotCancelAfterActivation $exception, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => [
                        'code' => $exception->failureCode(),
                        'message' => $exception->getMessage(),
                    ],
                    'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
                ], 409);
            }

            return back()->with('error', $exception->failureCode().' — '.$exception->getMessage());
        });

        $exceptions->render(function (IdempotencyKeyReused $exception, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => [
                        'code' => $exception->failureCode(),
                        'message' => $exception->getMessage(),
                    ],
                    'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
                ], 409);
            }

            return back()->with('error', $exception->failureCode().' — '.$exception->getMessage());
        });

        // JSON error envelope from docs/API.md §1 and docs/ERROR-CODES.md.
        $exceptions->render(function (ValidationException $exception, Request $request) {
            if (! $request->expectsJson() && ! $request->is('internal/*')) {
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => 'VALIDATION_FAILED',
                    'message' => 'The given data was invalid.',
                    'details' => $exception->errors(),
                ],
                'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
            ], 422);
        });

        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if (! $request->expectsJson() && ! $request->is('internal/*')) {
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => 'UNAUTHENTICATED',
                    'message' => 'Authentication is required.',
                ],
                'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
            ], 401);
        });

        $exceptions->render(function (ThrottleRequestsException $exception, Request $request) {
            if (! $request->expectsJson() && ! $request->is('internal/*')) {
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => 'RATE_LIMITED',
                    'message' => 'Too many requests. Try again shortly.',
                ],
                'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
            ], 429, $exception->getHeaders());
        });
    })->create();
