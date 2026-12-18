<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Workers\Enums\WorkerStatus;
use App\Domain\Workers\Exceptions\WorkerUnauthorized;
use App\Domain\Workers\Models\Worker;
use App\Infrastructure\Execution\WorkerRequestVerifier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates worker calls (WORKER-CONTRACTS §3): per-worker HMAC-SHA256
 * over METHOD/PATH/TIMESTAMP/NONCE/body-hash, ±skew window, single-use
 * nonce, live credential, and (except for the heartbeat that revives it)
 * not-offline status. Every failure is the same generic 401.
 *
 * Verification order is signature before nonce consumption (a bad actor
 * must not be able to burn a victim worker's nonces), then the status
 * check (WORKER-CONTRACTS §3).
 */
final class VerifyWorkerSignature
{
    public function __construct(
        private readonly WorkerRequestVerifier $verifier,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $workerId = $request->header('X-Worker-Id');
        $timestamp = $request->header('X-Worker-Timestamp');
        $nonce = $request->header('X-Worker-Nonce');
        $signature = $request->header('X-Worker-Signature');

        if (! is_string($workerId) || ! Str::isUuid($workerId)
            || ! is_string($timestamp) || preg_match('/^\d{1,19}$/', $timestamp) !== 1
            || ! is_string($nonce) || ! Str::isUuid($nonce)
            || ! is_string($signature) || preg_match('/^[0-9a-f]{64}$/', $signature) !== 1) {
            throw new WorkerUnauthorized;
        }

        $skew = (int) config('deployflow.workers.request_max_skew_seconds', 300);

        if (abs(now()->getTimestamp() - (int) $timestamp) > $skew) {
            throw new WorkerUnauthorized;
        }

        $worker = Worker::query()->find($workerId);

        if ($worker === null) {
            throw new WorkerUnauthorized;
        }

        $credential = $worker->currentCredential();
        $secret = $credential?->secret_encrypted;

        if ($credential === null || ! is_string($secret) || $secret === '') {
            throw new WorkerUnauthorized;
        }

        if (! $this->verifier->hasValidSignature($request, $secret, $timestamp, $nonce, $signature)) {
            throw new WorkerUnauthorized;
        }

        $nonceTtl = (int) config('deployflow.workers.nonce_ttl_seconds', 600);

        // Key by the canonical DB id, never the raw header: UUID case must
        // not mint a fresh nonce namespace for a replayed request.
        if (! Cache::add('worker-nonce:'.$worker->id.':'.$nonce, true, $nonceTtl)) {
            throw new WorkerUnauthorized;
        }

        if ($worker->status === WorkerStatus::Offline && ! $request->routeIs('workers.heartbeat')) {
            throw new WorkerUnauthorized;
        }

        if ($credential->last_used_at === null || $credential->last_used_at->diffInSeconds(now()) > 60) {
            $credential->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->attributes->set('worker', $worker);
        $request->attributes->set('worker_credential', $credential);

        return $next($request);
    }
}
