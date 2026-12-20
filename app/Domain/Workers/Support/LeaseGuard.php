<?php

declare(strict_types=1);

namespace App\Domain\Workers\Support;

use App\Domain\Deployments\Models\Deployment;
use App\Domain\Tenancy\BelongsToOrganizationScope;
use App\Domain\Workers\Exceptions\LeaseLost;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerJob;
use Illuminate\Support\Str;

/**
 * Shared lease guard for worker job callbacks (WORKER-CONTRACTS §3/§10,
 * I-12, SEC-10/SEC-12). Must be called inside a transaction: locks the job
 * row for update and gives every failure the same 409 LEASE_LOST.
 *
 * Platform-scoped by design (SECURITY §3 allow-list): ownership is enforced
 * by worker id + live lease token, never by tenant context.
 */
final class LeaseGuard
{
    public function lockJob(string $jobId): WorkerJob
    {
        if (! Str::isUuid($jobId)) {
            throw new LeaseLost;
        }

        $job = WorkerJob::query()
            ->withoutGlobalScope(BelongsToOrganizationScope::class)
            ->whereKey($jobId)
            ->lockForUpdate()
            ->first();

        if ($job === null) {
            throw new LeaseLost;
        }

        return $job;
    }

    /**
     * Same rules as RenewLease: live status (leased|running), holding worker,
     * matching token, unexpired lease. Any mismatch is LeaseLost.
     */
    public function assertLiveLease(Worker $worker, WorkerJob $job, string $leaseToken): void
    {
        if (! $job->status->hasLiveLease()
            || $job->worker_id !== $worker->id
            || $job->lease_token === null
            || ! hash_equals($job->lease_token, $leaseToken)
            || $job->lease_expires_at === null
            || ! $job->lease_expires_at->isFuture()) {
            throw new LeaseLost;
        }
    }

    public function lockLiveLease(Worker $worker, string $jobId, string $leaseToken): WorkerJob
    {
        $job = $this->lockJob($jobId);

        $this->assertLiveLease($worker, $job, $leaseToken);

        return $job;
    }

    /**
     * Holder check for token-less GET callbacks (job config fetch,
     * DF-022): the signature-authenticated worker must be the job's
     * current lease holder with an unexpired lease. Same uniform
     * LeaseLost failure as assertLiveLease.
     */
    public function assertLiveLeaseHolder(Worker $worker, WorkerJob $job): void
    {
        if (! $job->status->hasLiveLease()
            || $job->worker_id !== $worker->id
            || $job->lease_expires_at === null
            || ! $job->lease_expires_at->isFuture()) {
            throw new LeaseLost;
        }
    }

    /**
     * Lock the job's deployment row for update. Platform-scoped like the job
     * lock; the job's ownership was already verified by the lease guard.
     */
    public function lockDeployment(WorkerJob $job): Deployment
    {
        $deployment = Deployment::query()
            ->withoutGlobalScope(BelongsToOrganizationScope::class)
            ->whereKey($job->deployment_id)
            ->lockForUpdate()
            ->first();

        if ($deployment === null) {
            throw new LeaseLost;
        }

        return $deployment;
    }
}
