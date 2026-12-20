<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Workers\Actions\GetJobConfig;
use App\Domain\Workers\Exceptions\WorkerUnauthorized;
use App\Domain\Workers\Models\Worker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * GET /internal/jobs/{job}/config — runtime env fetch for deploy jobs
 * (WORKER-CONTRACTS §7). Lease ownership and audit are enforced in
 * GetJobConfig; the body (secret values) is never cached or logged.
 */
final class GetJobConfigController extends Controller
{
    public function show(Request $request, GetJobConfig $getJobConfig, string $job): JsonResponse
    {
        $worker = $request->attributes->get('worker');

        if (! $worker instanceof Worker) {
            throw new WorkerUnauthorized;
        }

        $config = $getJobConfig->execute($worker, $job);

        $requestId = $request->header('X-Request-Id');
        $requestId = is_string($requestId) && Str::isUuid($requestId) ? $requestId : (string) Str::uuid();

        return response()->json([
            'data' => $config,
            'meta' => ['request_id' => $requestId],
        ])->header('Cache-Control', 'no-store');
    }
}
