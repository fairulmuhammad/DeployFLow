<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Workers\Actions\FailJob;
use App\Domain\Workers\Exceptions\WorkerUnauthorized;
use App\Domain\Workers\Models\Worker;
use App\Http\Requests\Workers\FailJobRequest;
use Illuminate\Http\Response;

/**
 * POST /internal/jobs/{job}/fail — WORKER-CONTRACTS §10. Lease ownership and
 * terminal immutability are enforced in FailJob; success is 204.
 */
final class FailJobController extends Controller
{
    public function store(FailJobRequest $request, FailJob $failJob, string $job): Response
    {
        $worker = $request->attributes->get('worker');

        if (! $worker instanceof Worker) {
            throw new WorkerUnauthorized;
        }

        $failJob->execute($worker, $job, $request->toData());

        return response()->noContent();
    }
}
