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
 * POST /internal/jobs/{job}/start (DF-018 build worker start).
 *
 * Validates the live lease first (409 LEASE_LOST), transitions job
 * leased -> running and deployment queued -> cloning, then seeds the
 * build attempt's step rows (clone running, build/push queued). Repeats are
 * idempotent no-ops; illegal deployment transitions are 409 STATE_CONFLICT.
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

            if ($job->job_type !== WorkerJobType::Build) {
                throw new StateConflict('Job start is only supported for build jobs.');
            }

            $deployment = $this->leaseGuard->lockDeployment($job);
            $now = CarbonImmutable::now();

            // Handles queued -> cloning and retries where the deployment is
            // already cloning or ahead (no-op); terminal deployments and
            // out-of-slice states throw IllegalDeploymentTransition
            // (409 STATE_CONFLICT).
            $this->stateMachine->advanceTo($deployment, DeploymentStatus::Cloning, $now);

            if ($job->status === WorkerJobStatus::Leased) {
                $job->status = WorkerJobStatus::Running;
                $job->save();
            }

            $this->seedBuildSteps($deployment->id, $job->attempts, $now);
        });
    }

    private function seedBuildSteps(string $deploymentId, int $attempt, CarbonImmutable $now): void
    {
        $definitions = [
            [DeploymentStepName::Clone, DeploymentStepStatus::Running, $now],
            [DeploymentStepName::Build, DeploymentStepStatus::Queued, null],
            [DeploymentStepName::Push, DeploymentStepStatus::Queued, null],
        ];

        foreach ($definitions as [$name, $status, $startedAt]) {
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
            // starting the job promotes the still-queued clone step.
            if ($name === DeploymentStepName::Clone
                && $step->status === DeploymentStepStatus::Queued) {
                $step->status = DeploymentStepStatus::Running;
                $step->started_at ??= $startedAt;
                $step->save();
            }
        }
    }
}
