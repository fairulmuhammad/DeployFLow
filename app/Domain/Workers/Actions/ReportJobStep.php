<?php

declare(strict_types=1);

namespace App\Domain\Workers\Actions;

use App\Application\DTOs\Workers\ReportJobStepData;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Deployments\StateMachine\DeploymentStateMachine;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Exceptions\StateConflict;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Support\LeaseGuard;
use App\Domain\Workers\Support\WorkerFailureCodeResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * POST /internal/jobs/{job}/step (WORKER-CONTRACTS §8; DF-018 build
 * sequence, DF-022 deploy/rollback sequence pull/deploy/health_check/
 * activate).
 *
 * The step must belong to the job type's sequence and be the current one
 * in order; every report requires the previous step to be succeeded, and
 * exact repeats are idempotent no-ops. Everything else is 409
 * STATE_CONFLICT. Deployment status follows the step progression through
 * DeploymentStateMachine (build: cloning -> building -> pushing;
 * deploy: deploying -> health_checking).
 */
final class ReportJobStep
{
    public function __construct(
        private readonly LeaseGuard $leaseGuard,
        private readonly DeploymentStateMachine $stateMachine,
        private readonly WorkerFailureCodeResolver $failureCodes,
    ) {}

    public function execute(Worker $worker, string $jobId, ReportJobStepData $data): void
    {
        DB::transaction(function () use ($worker, $jobId, $data): void {
            $job = $this->leaseGuard->lockLiveLease($worker, $jobId, $data->leaseToken);

            if ($job->status !== WorkerJobStatus::Running) {
                throw new StateConflict('The job has not been started.');
            }

            $sequence = self::sequenceFor($job->job_type);

            if (! in_array($data->step, $sequence, true)) {
                throw new StateConflict('The step is not part of the job sequence.');
            }

            if ($data->attempt !== $job->attempts) {
                throw new StateConflict('The reported attempt does not match the active job attempt.');
            }

            $deployment = $this->leaseGuard->lockDeployment($job);

            $steps = DeploymentStep::query()
                ->where('deployment_id', $deployment->id)
                ->where('attempt', $job->attempts)
                ->whereIn('name', self::sequenceValues($sequence))
                ->lockForUpdate()
                ->get();

            $step = $steps->first(
                static fn (DeploymentStep $candidate): bool => $candidate->name === $data->step,
            );

            if (! $step instanceof DeploymentStep) {
                throw new StateConflict('The step has not been initialized for this attempt.');
            }

            // Exact repeat of the same (step, status, attempt): idempotent no-op.
            if ($step->status === $data->status) {
                return;
            }

            $this->guardPreviousStepSucceeded($steps, $data->step, $sequence);

            $now = CarbonImmutable::now();

            match ($data->status) {
                DeploymentStepStatus::Running => $this->markRunning($step, $deployment, $job->job_type, $now),
                DeploymentStepStatus::Succeeded => $this->markSucceeded($step, $now),
                DeploymentStepStatus::Failed => $this->markFailed($step, $data->errorCode, $now),
                default => throw new StateConflict('Unsupported step status report.'),
            };

            if ($data->metadata !== null) {
                $step->metadata = $data->metadata;
            }

            $step->save();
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
     * @return list<string>
     */
    private static function sequenceValues(array $sequence): array
    {
        return array_map(
            static fn (DeploymentStepName $name): string => $name->value,
            $sequence,
        );
    }

    /**
     * @param  Collection<int, DeploymentStep>  $steps
     * @param  list<DeploymentStepName>  $sequence
     */
    private function guardPreviousStepSucceeded(Collection $steps, DeploymentStepName $step, array $sequence): void
    {
        $index = array_search($step, $sequence, true);

        if (! is_int($index) || $index === 0) {
            return;
        }

        $previousName = $sequence[$index - 1];
        $previous = $steps->first(
            static fn (DeploymentStep $candidate): bool => $candidate->name === $previousName,
        );

        if (! $previous instanceof DeploymentStep || $previous->status !== DeploymentStepStatus::Succeeded) {
            throw new StateConflict('The previous step has not succeeded.');
        }
    }

    private function markRunning(DeploymentStep $step, Deployment $deployment, WorkerJobType $jobType, CarbonImmutable $now): void
    {
        if ($step->status !== DeploymentStepStatus::Queued) {
            throw new StateConflict('Only a queued step can be started.');
        }

        // queued -> deploying via a step report is rollback-only (mirrors
        // the StartJob guard; defense in depth if start was bypassed).
        if ($jobType === WorkerJobType::Deploy
            && $deployment->status === DeploymentStatus::Queued
            && in_array($step->name, [DeploymentStepName::Pull, DeploymentStepName::Deploy], true)) {
            throw new StateConflict('Deploy jobs require a deploying deployment; queued entry is rollback-only.');
        }

        $target = match ($step->name) {
            DeploymentStepName::Clone => DeploymentStatus::Cloning,
            DeploymentStepName::Build => DeploymentStatus::Building,
            DeploymentStepName::Push => DeploymentStatus::Pushing,
            DeploymentStepName::Pull, DeploymentStepName::Deploy => DeploymentStatus::Deploying,
            DeploymentStepName::HealthCheck, DeploymentStepName::Activate => DeploymentStatus::HealthChecking,
            default => throw new StateConflict('The step is not part of the job sequence.'),
        };

        // Resume-aware: no-op when the deployment is already at or ahead of
        // the target phase (e.g. retry attempt >= 2); illegal transitions
        // throw IllegalDeploymentTransition (409 STATE_CONFLICT).
        $this->stateMachine->advanceTo($deployment, $target, $now);

        $step->status = DeploymentStepStatus::Running;
        $step->started_at ??= $now;
        $step->finished_at = null;
        $step->error_code = null;
    }

    private function markSucceeded(DeploymentStep $step, CarbonImmutable $now): void
    {
        if ($step->status !== DeploymentStepStatus::Running) {
            throw new StateConflict('Only a running step can succeed.');
        }

        $step->status = DeploymentStepStatus::Succeeded;
        $step->finished_at = $now;
        $step->error_code = null;
    }

    private function markFailed(DeploymentStep $step, ?string $errorCode, CarbonImmutable $now): void
    {
        if ($step->status !== DeploymentStepStatus::Running) {
            throw new StateConflict('Only a running step can fail.');
        }

        $code = $this->failureCodes->resolveForStep($errorCode, $step->name);

        $step->status = DeploymentStepStatus::Failed;
        $step->error_code = $code->value;
        $step->finished_at = $now;
    }
}
