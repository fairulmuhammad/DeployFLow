<?php

declare(strict_types=1);

namespace App\Domain\Workers\Actions;

use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Deployments\StateMachine\DeploymentStateMachine;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Exceptions\StateConflict;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Support\LeaseGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * POST /internal/jobs/{job}/start (DF-018 build, DF-022 deploy/rollback).
 *
 * Validates the live lease first (409 LEASE_LOST), transitions the job
 * leased -> running, advances the deployment to the job's entry phase,
 * then seeds the attempt's step rows (first step running, the rest
 * queued). Repeats are idempotent no-ops; illegal deployment transitions
 * are 409 STATE_CONFLICT.
 *
 * Build jobs enter at cloning with clone/build/push. Deploy/rollback
 * jobs enter at deploying with pull/deploy/health_check/activate: a
 * normal deploy deployment is already deploying (advanceTo no-ops, the
 * digest guard passed at build completion), while a rollback deployment
 * moves queued -> deploying here (new machine edge, DF-022; the same
 * digest guard applies, so a digest-less deployment is STATE_CONFLICT
 * and nothing changes).
 */
final class StartJob
{
    public function __construct(
        private readonly LeaseGuard $leaseGuard,
        private readonly DeploymentStateMachine $stateMachine,
    ) {}

    public function execute(Worker $worker, string $jobId, string $leaseToken): void
    {
        DB::transaction(function () use ($worker, $jobId, $leaseToken): void {
            $job = $this->leaseGuard->lockLiveLease($worker, $jobId, $leaseToken);

            [$target, $sequence] = match ($job->job_type) {
                WorkerJobType::Build => [DeploymentStatus::Cloning, DeploymentStepName::buildSequence()],
                WorkerJobType::Deploy, WorkerJobType::Rollback => [DeploymentStatus::Deploying, DeploymentStepName::deploySequence()],
            };

            $deployment = $this->leaseGuard->lockDeployment($job);

            // queued -> deploying is the rollback entry path only: a plain
            // deploy job on a still-queued deployment would skip the whole
            // build pipeline (and its digest verification).
            if ($job->job_type === WorkerJobType::Deploy
                && $deployment->status === DeploymentStatus::Queued) {
                throw new StateConflict('Deploy jobs require a deploying deployment; queued entry is rollback-only.');
            }

            $now = CarbonImmutable::now();

            // Handles queued -> entry phase and retries where the
            // deployment is already at or ahead of it (no-op); terminal
            // deployments, out-of-slice states, and a missing image
            // digest on the deploying guard throw
            // IllegalDeploymentTransition (409 STATE_CONFLICT) before any
            // job/step change below.
            $this->stateMachine->advanceTo($deployment, $target, $now);

            if ($job->status === WorkerJobStatus::Leased) {
                $job->status = WorkerJobStatus::Running;
                $job->save();
            }

            $this->seedSteps($deployment->id, $job->attempts, $sequence, $now);
        });
    }

    /**
     * @param  list<DeploymentStepName>  $sequence
     */
    private function seedSteps(string $deploymentId, int $attempt, array $sequence, CarbonImmutable $now): void
    {
        foreach ($sequence as $index => $name) {
            $isFirst = $index === 0;
            $status = $isFirst ? DeploymentStepStatus::Running : DeploymentStepStatus::Queued;
            $startedAt = $isFirst ? $now : null;

            $step = DeploymentStep::query()->firstOrCreate(
                [
                    'deployment_id' => $deploymentId,
                    'name' => $name->value,
                    'attempt' => $attempt,
                ],
                [
                    'status' => $status->value,
                    'started_at' => $startedAt,
                ],
            );

            // DF-021 creates the attempt's steps queued at creation;
            // starting the job promotes the still-queued first step
            // (clone for builds, pull for deploy/rollback).
            if ($isFirst && $step->status === DeploymentStepStatus::Queued) {
                $step->status = DeploymentStepStatus::Running;
                $step->started_at ??= $startedAt;
                $step->save();
            }
        }
    }
}
