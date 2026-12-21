<?php

declare(strict_types=1);

namespace App\Domain\Workers\Actions;

use App\Application\DTOs\Workers\FailJobData;
use App\Domain\Audit\Actions\AuditDeploymentFailed;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Deployments\StateMachine\DeploymentStateMachine;
use App\Domain\Notifications\Actions\NotifyDeploymentFailed;
use App\Domain\Workers\Enums\WorkerFailureCode;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Exceptions\LeaseLost;
use App\Domain\Workers\Exceptions\StateConflict;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Support\LeaseGuard;
use App\Domain\Workers\Support\WorkerFailureCodeResolver;
use App\Infrastructure\Secrets\Redactor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * POST /internal/jobs/{job}/fail (WORKER-CONTRACTS §10).
 *
 * Lease-guarded failure report: fails the running job, the deployment via
 * DeploymentStateMachine, and the deployment steps. A reported CANCELLED
 * code maps to the cancelled state only when cancellation was actually
 * requested (cancellation_requested_at set, ADR-022) — then live steps
 * are skipped, not failed; an unrequested CANCELLED keeps the DF-018
 * semantics (deployment failed with failure_code CANCELLED, reported
 * step failed). Terminal jobs/deployments are immutable;
 * repeated fail callbacks from the holding worker return 204 unchanged.
 * Unknown or out-of-stage codes are replaced with INTERNAL_ERROR; the
 * worker's advisory `retriable` flag is ignored (retryability comes from
 * WorkerFailureCode::isRetryable()). Rollback jobs derive
 * ROLLBACK_FAILED as the deployment failure_code (FT-17, §10) while
 * job/step evidence keeps the step-specific code.
 */
final class FailJob
{
    public function __construct(
        private readonly LeaseGuard $leaseGuard,
        private readonly DeploymentStateMachine $stateMachine,
        private readonly WorkerFailureCodeResolver $failureCodes,
        private readonly Redactor $redactor,
        private readonly NotifyDeploymentFailed $notifyDeploymentFailed,
        private readonly AuditDeploymentFailed $auditDeploymentFailed,
    ) {}

    public function execute(Worker $worker, string $jobId, FailJobData $data): void
    {
        DB::transaction(function () use ($worker, $jobId, $data): void {
            $job = $this->leaseGuard->lockJob($jobId);

            if ($job->status === WorkerJobStatus::Failed || $job->status === WorkerJobStatus::Cancelled) {
                if ($job->worker_id === $worker->id) {
                    // Idempotent repeat of a terminal job: terminal states are
                    // immutable (I-6), change nothing.
                    return;
                }

                throw new LeaseLost;
            }

            $this->leaseGuard->assertLiveLease($worker, $job, $data->leaseToken);

            $deployment = $this->leaseGuard->lockDeployment($job);

            if ($deployment->isTerminal()) {
                // Terminal deployment is immutable; idempotent no-op.
                return;
            }

            if ($job->status !== WorkerJobStatus::Running) {
                throw new StateConflict('Only a running job may report failure.');
            }

            $sequence = self::sequenceFor($job->job_type);

            if (! in_array($data->step, $sequence, true)) {
                throw new StateConflict('The reported step is not part of the job sequence.');
            }

            $code = $this->failureCodes->resolveForStep($data->code, $data->step);
            $now = CarbonImmutable::now();

            $job->status = WorkerJobStatus::Failed;
            $job->last_error_code = $code->value;
            $job->lease_token = null;
            $job->lease_expires_at = null;
            $job->save();

            if ($code === WorkerFailureCode::Cancelled
                && $deployment->cancellation_requested_at !== null) {
                // Requested cancellation: deployment cancelled, live
                // steps skipped (review M2/M3). The job is still failed
                // with last_error_code=CANCELLED and failure_code is
                // recorded for continuity.
                $this->stateMachine->cancel(
                    $deployment,
                    $code->value,
                    $this->redactor->redact($data->message),
                    $now,
                );

                DeploymentStep::skipLiveStepsForDeployment($deployment->id);
            } else {
                // Includes an unrequested CANCELLED: DF-018 semantics
                // (failed deployment, reported step failed).
                //
                // FT-17 derivation (WORKER-CONTRACTS §10): rollback-stage
                // codes are control-plane-derived, never worker-reported,
                // so a rollback job's deployment failure_code is always
                // ROLLBACK_FAILED. The job's last_error_code and the step
                // rows keep the step-specific resolved code (evidence
                // preserved), and the reason prefixes it for operability.
                $isRollback = $job->job_type === WorkerJobType::Rollback;
                $deploymentFailureCode = $isRollback ? WorkerFailureCode::RollbackFailed->value : $code->value;
                $redactedMessage = $this->redactor->redact($data->message);
                $failureReason = $isRollback
                    ? mb_substr('Rollback failed at '.$data->step->value.' ('.$code->value.'): '.$redactedMessage, 0, 200)
                    : $redactedMessage;

                $this->stateMachine->fail(
                    $deployment,
                    $deploymentFailureCode,
                    $failureReason,
                    $now,
                );

                // DF-029: failed (non-cancelled) outcomes notify every
                // organization member inside this transaction, savepoint-
                // isolated per user so delivery cannot roll back the
                // failure. The cancelled branch above never notifies.
                $this->notifyDeploymentFailed->execute($deployment);

                // FT-02 (DF-031): one deployment.failed audit row in
                // the same transaction (ids + code only).
                $this->auditDeploymentFailed->execute($deployment, $deploymentFailureCode, 'worker_fail', (string) $job->getKey());

                $this->recordFailedSteps($deployment->id, $job->attempts, $data, $code, $now, $sequence);
            }
        });
    }

    /**
     * @return list<DeploymentStepName>
     */
    private static function sequenceFor(WorkerJobType $jobType): array
    {
        return match ($jobType) {
            WorkerJobType::Build => DeploymentStepName::buildSequence(),
            WorkerJobType::Deploy, WorkerJobType::Rollback => DeploymentStepName::deploySequence(),
        };
    }

    /**
     * @param  list<DeploymentStepName>  $sequence
     */
    private function recordFailedSteps(
        string $deploymentId,
        int $attempt,
        FailJobData $data,
        WorkerFailureCode $code,
        CarbonImmutable $now,
        array $sequence,
    ): void {
        $steps = DeploymentStep::query()
            ->where('deployment_id', $deploymentId)
            ->where('attempt', $attempt)
            ->lockForUpdate()
            ->get();

        $reported = $steps->first(
            static fn (DeploymentStep $step): bool => $step->name === $data->step,
        );

        $failedStep = null;

        if ($reported === null) {
            $failedStep = DeploymentStep::query()->create([
                'deployment_id' => $deploymentId,
                'name' => $data->step,
                'attempt' => $attempt,
                'status' => DeploymentStepStatus::Failed,
                'error_code' => $code->value,
                'finished_at' => $now,
                'metadata' => [],
            ]);
        } elseif ($reported->status === DeploymentStepStatus::Succeeded) {
            // Never downgrade a step that already succeeded (race with a
            // late failure/cancellation): fail the next non-succeeded step
            // in the build sequence instead, if any.
            $failedStep = $this->nextNonSucceededStep($steps, $data->step, $sequence);

            if ($failedStep instanceof DeploymentStep) {
                $failedStep->status = DeploymentStepStatus::Failed;
                $failedStep->error_code = $code->value;
                $failedStep->finished_at = $now;
                $failedStep->save();
            }
        } else {
            $reported->status = DeploymentStepStatus::Failed;
            $reported->error_code = $code->value;
            $reported->finished_at = $now;
            $reported->save();

            $failedStep = $reported;
            $steps->push($reported);
        }

        foreach ($steps as $step) {
            if ($failedStep !== null && $step->is($failedStep)) {
                continue;
            }

            if ($step->status === DeploymentStepStatus::Running || $step->status === DeploymentStepStatus::Queued) {
                $step->status = DeploymentStepStatus::Skipped;
                $step->finished_at = null;
                $step->save();
            }
        }
    }

    /**
     * Next step after the reported one in the job sequence that has not
     * succeeded: the first Running step, otherwise the first Queued step
     * (DATA-MODEL §7 / STATE-MACHINES §4 order).
     *
     * @param  Collection<int, DeploymentStep>  $steps
     * @param  list<DeploymentStepName>  $sequence
     */
    private function nextNonSucceededStep(Collection $steps, DeploymentStepName $reported, array $sequence): ?DeploymentStep
    {
        $reportedIndex = array_search($reported, $sequence, true);

        if (! is_int($reportedIndex)) {
            return null;
        }

        $byName = [];

        foreach ($steps as $step) {
            $byName[$step->name->value] = $step;
        }

        foreach ([DeploymentStepStatus::Running, DeploymentStepStatus::Queued] as $status) {
            for ($index = $reportedIndex + 1, $count = count($sequence); $index < $count; $index++) {
                $candidate = $byName[$sequence[$index]->value] ?? null;

                if ($candidate instanceof DeploymentStep && $candidate->status === $status) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
