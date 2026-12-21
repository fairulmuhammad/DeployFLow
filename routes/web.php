<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\ProfileController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\GitHubIntegrationController;
use App\Http\Controllers\GitHubWebhookController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Observability\MetricsController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ResolveOrganization;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', HomeController::class)->name('home');

// Infrastructure readiness (database + Redis). Liveness stays on the framework's `/up` route.
Route::get('/healthz', HealthController::class)->name('healthz');

// Prometheus metrics (DF-032). Gated inside the controller:
// deployflow.metrics.enabled + Bearer token (fail-closed). Kept out
// of the session/Inertia/tenant middleware: a scrape every 15s must
// not depend on (or pollute) the session store (DF-032 review).
Route::get('/metrics', MetricsController::class)
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        HandleInertiaRequests::class,
        ResolveOrganization::class,
    ])
    ->middleware('throttle:metrics')
    ->name('metrics');

// GitHub App webhooks (DF-010). Authentication is raw-body HMAC, not session/CSRF.
Route::post('/webhooks/github', GitHubWebhookController::class)->name('webhooks.github');

/*
|--------------------------------------------------------------------------
| Authentication (docs/API.md §2)
|--------------------------------------------------------------------------
|
| Rate limits mirror docs/API.md §6 and are registered in AppServiceProvider.
|
*/

Route::middleware('guest')->group(function (): void {
    Route::get('/register', [RegisteredUserController::class, 'create'])
        ->middleware('throttle:register')
        ->name('register');

    Route::post('/register', [RegisteredUserController::class, 'store'])
        ->middleware('throttle:register');

    Route::get('/login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:login');

    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');

    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])
        ->middleware('throttle:password-reset')
        ->name('password.email');

    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');

    Route::post('/reset-password', [NewPasswordController::class, 'store'])
        ->middleware('throttle:password-reset')
        ->name('password.store');
});

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

Route::middleware('auth')->group(function (): void {
    Route::get('/verify-email', EmailVerificationPromptController::class)
        ->name('verification.notice');

    Route::get('/verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::post('/email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:verification-send')
        ->name('verification.send');

    /*
    | GitHub App installation callback (DF-009, docs/API.md §4).
    |
    | Deliberately outside the `verified` group and outside the organization
    | route group: GitHub redirects here, no `{organization}` parameter is
    | available for a tenant binding, and the organization is selected by the
    | single-use, session-bound `state`. The controller starts the tenant
    | context explicitly before touching tenant-owned models (I-2).
    */
    Route::get('/integrations/github/callback', [GitHubIntegrationController::class, 'callback'])
        ->name('integrations.github.callback');
});

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('/settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});
