<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Workers\Actions\CompleteJob;
use App\Domain\Workers\Exceptions\WorkerUnauthorized;
use App\Domain\Workers\Models\Worker;
use App\Http\Requests\Workers\CompleteJobRequest;
use Illuminate\Http\Response;

/**
 * POST /internal/jobs/{job}/complete — WORKER-CONTRACTS §5. Lease
 * ownership, registry verification, and state transitions are enforced
 * in CompleteJob; success is 204.
 */
final class CompleteJobController extends Controller
{
    public function store(CompleteJobRequest $request, CompleteJob $completeJob, string $job): Response
    {
        $worker = $request->attributes->get('worker');

        if (! $worker instanceof Worker) {
            throw new WorkerUnauthorized;
        }

        $completeJob->execute($worker, $job, $request->toData());

        return response()->noContent();
    }
}
