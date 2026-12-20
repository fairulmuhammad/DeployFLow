<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Workers\Actions\StartJob;
use App\Domain\Workers\Exceptions\WorkerUnauthorized;
use App\Domain\Workers\Models\Worker;
use App\Http\Requests\Workers\StartJobRequest;
use Illuminate\Http\Response;

/**
 * POST /internal/jobs/{job}/start — DF-018 build worker start. Identity and
 * lease ownership are enforced in StartJob; success is 204.
 */
final class StartJobController extends Controller
{
    public function store(StartJobRequest $request, StartJob $startJob, string $job): Response
    {
        $worker = $request->attributes->get('worker');

        if (! $worker instanceof Worker) {
            throw new WorkerUnauthorized;
        }

        $startJob->execute($worker, $job, $request->leaseToken());

        return response()->noContent();
    }
}
