<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Workers\Actions\ReportJobStep;
use App\Domain\Workers\Exceptions\WorkerUnauthorized;
use App\Domain\Workers\Models\Worker;
use App\Http\Requests\Workers\ReportStepRequest;
use Illuminate\Http\Response;

/**
 * POST /internal/jobs/{job}/step — WORKER-CONTRACTS §8 step reporting.
 * Ordering and lease ownership are enforced in ReportJobStep; success is 204.
 */
final class ReportJobStepController extends Controller
{
    public function store(ReportStepRequest $request, ReportJobStep $reportJobStep, string $job): Response
    {
        $worker = $request->attributes->get('worker');

        if (! $worker instanceof Worker) {
            throw new WorkerUnauthorized;
        }

        $reportJobStep->execute($worker, $job, $request->toData());

        return response()->noContent();
    }
}
