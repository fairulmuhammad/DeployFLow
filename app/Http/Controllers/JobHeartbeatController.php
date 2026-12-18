<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Workers\Actions\RenewLease;
use App\Domain\Workers\Exceptions\WorkerUnauthorized;
use App\Domain\Workers\Models\Worker;
use App\Http\Requests\Workers\RenewLeaseRequest;
use Illuminate\Http\JsonResponse;

/**
 * POST /internal/jobs/{job}/heartbeat — lease renewal (WORKER-CONTRACTS
 * §10). Identity and lease ownership are enforced in RenewLease.
 */
final class JobHeartbeatController extends Controller
{
    public function store(RenewLeaseRequest $request, RenewLease $renewLease, string $job): JsonResponse
    {
        $worker = $request->attributes->get('worker');

        if (! $worker instanceof Worker) {
            throw new WorkerUnauthorized;
        }

        $result = $renewLease->execute($worker, $job, $request->leaseToken());

        return response()->json([
            'data' => [
                'lease_expires_at' => $result->leaseExpiresAt->toIso8601String(),
                'cancel_requested' => $result->cancelRequested,
                'cancel_deadline' => $result->cancelDeadline?->toIso8601String(),
            ],
            'meta' => ['request_id' => $request->header('X-Request-Id')],
        ]);
    }
}
