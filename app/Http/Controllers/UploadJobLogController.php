<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Workers\Actions\UploadJobLog;
use App\Domain\Workers\Exceptions\WorkerUnauthorized;
use App\Domain\Workers\Models\Worker;
use App\Http\Requests\Workers\UploadJobLogRequest;
use Illuminate\Http\Response;

/**
 * POST /internal/jobs/{job}/logs — WORKER-CONTRACTS §9 log chunk upload.
 * Lease ownership, redaction, and idempotency are enforced in
 * UploadJobLog; success is 204 (consistent with start/step/fail/complete;
 * §9's duplicate 200 is noted for the lead's doc reconciliation).
 */
final class UploadJobLogController extends Controller
{
    public function store(UploadJobLogRequest $request, UploadJobLog $uploadJobLog, string $job): Response
    {
        $worker = $request->attributes->get('worker');

        if (! $worker instanceof Worker) {
            throw new WorkerUnauthorized;
        }

        $uploadJobLog->execute($worker, $job, $request->toData());

        return response()->noContent();
    }
}
