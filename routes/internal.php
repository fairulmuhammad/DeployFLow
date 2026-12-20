<?php

declare(strict_types=1);

use App\Http\Controllers\ClaimJobController;
use App\Http\Controllers\CompleteJobController;
use App\Http\Controllers\FailJobController;
use App\Http\Controllers\GetJobConfigController;
use App\Http\Controllers\JobHeartbeatController;
use App\Http\Controllers\ReportJobStepController;
use App\Http\Controllers\StartJobController;
use App\Http\Controllers\UploadJobLogController;
use App\Http\Controllers\WorkerHeartbeatController;
use App\Http\Controllers\WorkerRegistrationController;
use Illuminate\Support\Facades\Route;

/*
 * Internal worker endpoints (docs/WORKER-CONTRACTS.md, docs/API.md §7).
 * Stateless JSON only: CSRF-exempt (bootstrap/app.php), never redirects,
 * never renders HTML. Registration is bootstrap-token + IP-throttled;
 * everything else requires per-worker HMAC (worker.auth), with a pre-auth
 * IP flood guard (throttle:worker-auth-fail) and a post-auth
 * per-worker throttle (throttle:worker-api).
 */
Route::prefix('internal')->group(function (): void {
    Route::post('/workers/register', [WorkerRegistrationController::class, 'store'])
        ->middleware('throttle:worker-register')
        ->name('workers.register');

    Route::post('/workers/heartbeat', [WorkerHeartbeatController::class, 'store'])
        ->middleware(['throttle:worker-auth-fail', 'worker.auth', 'throttle:worker-api'])
        ->name('workers.heartbeat');

    Route::post('/jobs/claim', [ClaimJobController::class, 'store'])
        ->middleware(['throttle:worker-auth-fail', 'worker.auth', 'throttle:worker-api'])
        ->name('jobs.claim');

    Route::post('/jobs/{job}/heartbeat', [JobHeartbeatController::class, 'store'])
        ->middleware(['throttle:worker-auth-fail', 'worker.auth', 'throttle:worker-api'])
        ->name('jobs.heartbeat');

    Route::post('/jobs/{job}/start', [StartJobController::class, 'store'])
        ->middleware(['throttle:worker-auth-fail', 'worker.auth', 'throttle:worker-api'])
        ->name('jobs.start');

    Route::post('/jobs/{job}/step', [ReportJobStepController::class, 'store'])
        ->middleware(['throttle:worker-auth-fail', 'worker.auth', 'throttle:worker-api'])
        ->name('jobs.step');

    Route::post('/jobs/{job}/fail', [FailJobController::class, 'store'])
        ->middleware(['throttle:worker-auth-fail', 'worker.auth', 'throttle:worker-api'])
        ->name('jobs.fail');

    Route::get('/jobs/{job}/config', [GetJobConfigController::class, 'show'])
        ->middleware(['throttle:worker-auth-fail', 'worker.auth', 'throttle:worker-api'])
        ->name('jobs.config');

    Route::post('/jobs/{job}/complete', [CompleteJobController::class, 'store'])
        ->middleware(['throttle:worker-auth-fail', 'worker.auth', 'throttle:worker-api'])
        ->name('jobs.complete');

    // Separate 3600/min log budget (worker-logs limiter): log chunks must
    // not share the 600/min worker-api budget with heartbeat/claim/step.
    Route::post('/jobs/{job}/logs', [UploadJobLogController::class, 'store'])
        ->middleware(['throttle:worker-auth-fail', 'worker.auth', 'throttle:worker-logs'])
        ->name('jobs.logs');
});
