<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Deployments\StateMachine\DeploymentStateMachine;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Models\WorkerJob;
use App\Jobs\Concerns\ResolvesDeploymentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Outbox consumer for `deployment.cancel_requested` (ADR-011/ADR-022,
 * DF-021 review M1): completes a requested cancellation that would
 * otherwise strand.
 *
 * The tenant context is established from the outbox payload's
 * organization_id (passed by the relay) before any tenant-owned query.
 * In one transaction: the deployment row and its jobs are locked;
 * queued and leased jobs (build/deploy/rollback) are cancelled; if no
 * leased/running job remains, the deployment is transitioned to
 * cancelled through the state machine and its live steps are skipped.
 * A still-running job keeps the deployment untouched — its worker
 * observes the cancellation and reports CANCELLED (FailJob), and this
 * consumer is idempotent on redelivery.
 */
final class HandleDeploymentCancelRequested implements ShouldQueue
{
    use Queueable;
    use ResolvesDeploymentTenant;

    public int $tries = 5;

    public int $backoff = 30;

    public function __construct(
        public readonly string $deploymentId,
        public readonly ?string $outboxId = null,
        public readonly ?string $organizationId = null,
    ) {}

    public function handle(DeploymentStateMachine $stateMachine): void
    {
        if (! $this->establishDeploymentTenant()) {
            return;
        }

        DB::transaction(function () use ($stateMachine): void {
            $deployment = Deployment::query()
                ->whereKey($this->deploymentId)
                ->lockForUpdate()
                ->first();

            if ($deployment === null || $deployment->isTerminal()) {
                return;
            }

            WorkerJob::query()
                ->where('deployment_id', $deployment->id)
                ->whereIn('status', [WorkerJobStatus::Queued->value, WorkerJobStatus::Leased->value])
                ->whereIn('job_type', [WorkerJobType::Build->value, WorkerJobType::Deploy->value, WorkerJobType::Rollback->value])
                ->lockForUpdate()
                ->get()
                ->each(static function (WorkerJob $job): void {
                    $job->status = WorkerJobStatus::Cancelled;
                    $job->lease_token = null;
                    $job->lease_expires_at = null;
                    $job->save();
                });

            $liveRemaining = WorkerJob::query()
                ->where('deployment_id', $deployment->id)
                ->whereIn('status', [WorkerJobStatus::Leased->value, WorkerJobStatus::Running->value])
                ->lockForUpdate()
                ->exists();

            if ($liveRemaining) {
                return;
            }

            $stateMachine->cancel($deployment, 'CANCELLED', null, CarbonImmutable::now());

            DeploymentStep::skipLiveStepsForDeployment($deployment->id);
        });
    }
}
