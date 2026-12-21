<?php

declare(strict_types=1);

namespace App\Domain\Workers\Actions;

use App\Domain\Audit\Actions\AuditDeploymentFailed;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Deployments\StateMachine\DeploymentStateMachine;
use App\Domain\Notifications\Actions\NotifyDeploymentFailed;
use App\Domain\Tenancy\BelongsToOrganizationScope;
use App\Domain\Workers\Enums\WorkerFailureCode;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Models\WorkerJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Lease reaper (STATE-MACHINES §3/§8 lease slice): expired leased/running
 * jobs with attempts remaining requeue with backoff; exhausted jobs fail
 * with WORKER_LOST and fail their deployment through
 * DeploymentStateMachine (DF-021: `queued -> failed` is a legal machine
 * transition and the status_changed event is written in this
 * transaction). When cancellation was already requested, the exhausted
 * deployment is cancelled instead. Idempotent; batch-limited per run.
 * Full reconciliation (stuck deployments, releases) is later DF work.
 */
final class ReapExpiredLeases
{
    public function __construct(
        private readonly DeploymentStateMachine $stateMachine,
        private readonly NotifyDeploymentFailed $notifyDeploymentFailed,
        private readonly AuditDeploymentFailed $auditDeploymentFailed,
    ) {}

    public function execute(int $limit = 100): int
    {
        return DB::transaction(function () use ($limit): int {
            $now = CarbonImmutable::now();

            $jobs = WorkerJob::query()
                ->withoutGlobalScope(BelongsToOrganizationScope::class)
                ->whereIn('status', [WorkerJobStatus::Leased->value, WorkerJobStatus::Running->value])
                ->where('lease_expires_at', '<=', $now)
                ->orderBy('lease_expires_at')
                ->orderBy('id')
                ->limit($limit)
                ->lock('for update skip locked')
                ->get();

            $transitioned = 0;

            foreach ($jobs as $job) {
                if ($job->attempts < $job->max_attempts) {
                    // DF-021 review residual: a cancel-requested (or terminal)
                    // deployment must never be requeued — nobody would ever
                    // transition it again (ClaimJob would cancel the job row
                    // but leave the deployment stranded). Cancel through the
                    // machine instead.
                    if ($this->propagateCancellation($job, $now)) {
                        $job->status = WorkerJobStatus::Cancelled;
                        $job->lease_token = null;
                        $job->lease_expires_at = null;
                        $job->last_error_code = WorkerFailureCode::Cancelled->value;
                    } else {
                        $job->status = WorkerJobStatus::Queued;
                        $job->worker_id = null;
                        $job->lease_token = null;
                        $job->lease_expires_at = null;
                        $job->available_at = $now->addSeconds(WorkerJob::backoffSecondsFor($job->attempts));
                        $job->last_error_code = WorkerFailureCode::LeaseExpired->value;
                    }
                } else {
                    $job->status = WorkerJobStatus::Failed;
                    $job->lease_token = null;
                    $job->lease_expires_at = null;
                    $job->last_error_code = WorkerFailureCode::WorkerLost->value;

                    $this->propagateExhaustion($job, $now);
                }

                $job->save();
                $transitioned++;
            }

            return $transitioned;
        });
    }

    /**
     * Cancellation propagation for the requeue branch: when the job's
     * deployment has a cancellation request (or is already terminal),
     * transition it to cancelled through the machine (live steps skipped)
     * and report handled so the caller cancels the job row instead of
     * requeueing it. Returns false when the deployment is live and no
     * cancellation was requested (normal requeue proceeds).
     */
    private function propagateCancellation(WorkerJob $job, CarbonImmutable $now): bool
    {
        /** @var Deployment|null $deployment */
        $deployment = Deployment::query()
            ->withoutGlobalScope(BelongsToOrganizationScope::class)
            ->whereKey($job->deployment_id)
            ->lockForUpdate()
            ->first();

        if ($deployment === null || $deployment->isTerminal()) {
            return true;
        }

        if ($deployment->cancellation_requested_at === null) {
            return false;
        }

        DeploymentStep::skipLiveStepsForDeployment($deployment->id);
        $this->stateMachine->cancel(
            $deployment,
            WorkerFailureCode::Cancelled->value,
            'Worker lease expired following a cancellation request.',
            $now,
        );

        return true;
    }

    /**
     * Propagate an exhausted job to its deployment through the state
     * machine: cancelled when cancellation was requested, otherwise
     * failed with WORKER_LOST. Terminal deployments are untouched.
     */
    private function propagateExhaustion(WorkerJob $job, CarbonImmutable $now): void
    {
        /** @var Deployment|null $deployment */
        $deployment = Deployment::query()
            ->withoutGlobalScope(BelongsToOrganizationScope::class)
            ->whereKey($job->deployment_id)
            ->lockForUpdate()
            ->first();

        if ($deployment === null || $deployment->isTerminal()) {
            return;
        }

        if ($deployment->cancellation_requested_at !== null) {
            DeploymentStep::skipLiveStepsForDeployment($deployment->id);
            $this->stateMachine->cancel(
                $deployment,
                WorkerFailureCode::Cancelled->value,
                'Worker lease expired after maximum attempts following a cancellation request.',
                $now,
            );

            return;
        }

        // Rollback deployments always derive ROLLBACK_FAILED (FT-17,
        // mirroring FailJob); the lease-expiry cause stays in the reason.
        $isRollback = $job->job_type === WorkerJobType::Rollback;
        $failureCode = $isRollback ? WorkerFailureCode::RollbackFailed->value : WorkerFailureCode::WorkerLost->value;
        $this->stateMachine->fail(
            $deployment,
            $failureCode,
            $isRollback
                ? 'Rollback failed: worker lease expired after maximum attempts (WORKER_LOST).'
                : 'Worker lease expired after maximum attempts.',
            $now,
        );

        // DF-029: exhaustion failures notify every organization member
        // inside this transaction; the cancelled branch above returns
        // before this point and never notifies.
        $this->notifyDeploymentFailed->execute($deployment);

        // FT-02 (DF-031): one deployment.failed audit row, same tx.
        $this->auditDeploymentFailed->execute($deployment, $failureCode, 'lease_expired', (string) $job->getKey());
    }
}
