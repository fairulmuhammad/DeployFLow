<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Workers\Actions\RegisterWorker;
use App\Http\Requests\Workers\RegisterWorkerRequest;
use Illuminate\Http\JsonResponse;

/**
 * POST /internal/workers/register — the plaintext secret is returned in
 * this response only (WORKER-CONTRACTS §2).
 */
final class WorkerRegistrationController extends Controller
{
    public function store(RegisterWorkerRequest $request, RegisterWorker $register): JsonResponse
    {
        $result = $register->execute($request->toData());

        return response()->json([
            'data' => [
                'worker_id' => $result->worker->id,
                'worker_secret' => $result->plainSecret,
                'expires_at' => $result->expiresAt->toIso8601String(),
            ],
            'meta' => ['request_id' => $request->header('X-Request-Id')],
        ], 201);
    }
}
