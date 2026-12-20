<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Workers\Actions\HeartbeatWorker;
use App\Domain\Workers\Exceptions\WorkerUnauthorized;
use App\Domain\Workers\Models\Worker;
use App\Http\Requests\Workers\HeartbeatWorkerRequest;
use Illuminate\Http\JsonResponse;

/**
 * POST /internal/workers/heartbeat — identity comes from the verified
 * X-Worker-Id header (attached by VerifyWorkerSignature), never the body.
 */
final class WorkerHeartbeatController extends Controller
{
    public function store(HeartbeatWorkerRequest $request, HeartbeatWorker $heartbeat): JsonResponse
    {
        $worker = $request->attributes->get('worker');

        if (! $worker instanceof Worker) {
            throw new WorkerUnauthorized;
        }

        $worker = $heartbeat->execute($worker, $request->toData());

        return response()->json([
            'data' => [
                'worker_id' => $worker->id,
                'status' => $worker->status->value,
                'last_heartbeat_at' => $worker->last_heartbeat_at?->toIso8601String(),
            ],
            'meta' => ['request_id' => $request->header('X-Request-Id')],
        ]);
    }
}
