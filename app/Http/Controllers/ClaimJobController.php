<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Workers\Actions\ClaimJob;
use App\Domain\Workers\Exceptions\WorkerUnauthorized;
use App\Domain\Workers\Models\Worker;
use App\Http\Requests\Workers\ClaimJobRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * POST /internal/jobs/claim — 200 with the composed job payload, or 204
 * with no body when nothing is claimable (WORKER-CONTRACTS §4).
 */
final class ClaimJobController extends Controller
{
    public function store(ClaimJobRequest $request, ClaimJob $claimJob): JsonResponse|Response
    {
        $worker = $request->attributes->get('worker');

        if (! $worker instanceof Worker) {
            throw new WorkerUnauthorized;
        }

        $payload = $claimJob->execute($worker, $request->toData());

        if ($payload === null) {
            return response()->noContent();
        }

        // The claim schema requires meta.request_id to be a UUID; a client-
        // supplied correlation id that is not one must not leak into the
        // contract payload.
        $requestId = $request->header('X-Request-Id');
        $requestId = is_string($requestId) && Str::isUuid($requestId) ? $requestId : (string) Str::uuid();

        return response()->json([
            'data' => $payload,
            'meta' => ['request_id' => $requestId],
        ]);
    }
}
