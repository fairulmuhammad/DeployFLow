<?php

declare(strict_types=1);

namespace App\Domain\Workers\Actions;

use App\Application\DTOs\Workers\RenewLeaseResult;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Tenancy\BelongsToOrganizationScope;
use App\Domain\Workers\Exceptions\LeaseLost;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Renew a job lease (WORKER-CONTRACTS §10). Only the holding worker with
 * the current token and a still-live lease may renew; every other case is
 * the same 409 LEASE_LOST (SEC-10/SEC-12). Cancellation state comes from
 * the deployment row (STATE-MACHINES §3).
 */
final class RenewLease
{
    public function execute(Worker $worker, string $jobId, string $leaseToken): RenewLeaseResult
    {
        if (! Str::isUuid($jobId)) {
            throw new LeaseLost;
        }

        return DB::transaction(function () use ($worker, $jobId, $leaseToken): RenewLeaseResult {
            $job = WorkerJob::query()
                ->withoutGlobalScope(BelongsToOrganizationScope::class)
                ->whereKey($jobId)
                ->lockForUpdate()
                ->first();

            if ($job === null
                || ! $job->status->hasLiveLease()
                || $job->worker_id !== $worker->id
                || $job->lease_token === null
                || ! hash_equals($job->lease_token, $leaseToken)
                || $job->lease_expires_at === null
                || ! $job->lease_expires_at->isFuture()) {
                throw new LeaseLost;
            }

            $expiresAt = CarbonImmutable::now()
                ->addSeconds((int) config('deployflow.workers.lease_seconds', 90));

            $job->lease_expires_at = $expiresAt;
            $job->save();

            // Typed read through the model cast (fail-closed: any recorded
            // cancellation timestamp counts, no string parsing involved).
            $cancelledAt = Deployment::query()
                ->withoutGlobalScope(BelongsToOrganizationScope::class)
                ->find($job->deployment_id)?->cancellation_requested_at;

            $cancelRequested = $cancelledAt !== null;

            $cancelDeadline = $cancelRequested
                ? $cancelledAt->addSeconds((int) config('deployflow.workers.cancellation_ack_seconds', 120))
                : null;

            return new RenewLeaseResult($job, $expiresAt, $cancelRequested, $cancelDeadline);
        });
    }
}
