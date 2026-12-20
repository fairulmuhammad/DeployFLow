<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Deployments\Enums\DeploymentTrigger;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\PayloadBuilders\BuildJobPayloadBuilder;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Models\WorkerJob;
use App\Jobs\Concerns\ResolvesDeploymentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Outbox consumer for `deployment.queued` (ADR-011, DF-021): creates the
 * queued build worker_job for a newly created deployment.
 *
 * The tenant context is established from the outbox payload's
 * organization_id (passed by the relay) before any tenant-owned query.
 *
 * Idempotent on the outbox id: a redelivery whose payload outbox_id
 * matches the stored build job is a no-op. The deployment row is locked
 * for the check+create so concurrent redeliveries cannot duplicate.
 * Missing/terminal/rollback-trigger deployments are graceful no-ops
 * (rollback jobs are created by the DF-023/DF-025 slice, not here).
 */
final class HandleDeploymentQueued implements ShouldQueue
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

    public function handle(BuildJobPayloadBuilder $builder): void
    {
        if (! $this->establishDeploymentTenant()) {
            return;
        }

        DB::transaction(function () use ($builder): void {
            $deployment = Deployment::query()
                ->whereKey($this->deploymentId)
                ->lockForUpdate()
                ->first();

            if ($deployment === null || $deployment->isTerminal()
                || $deployment->trigger_type === DeploymentTrigger::Rollback) {
                return;
            }

            $exists = WorkerJob::query()
                ->where('deployment_id', $deployment->id)
                ->where('job_type', WorkerJobType::Build->value)
                ->get()
                ->contains(
                    fn (WorkerJob $job): bool => ($job->payload['outbox_id'] ?? null) === $this->outboxId,
                );

            if ($exists) {
                return;
            }

            WorkerJob::query()->create([
                'organization_id' => $deployment->organization_id,
                'deployment_id' => $deployment->id,
                'worker_id' => null,
                'job_type' => WorkerJobType::Build,
                'status' => WorkerJobStatus::Queued,
                'payload' => $builder->build($deployment, (string) $this->outboxId),
                'attempts' => 0,
                'max_attempts' => WorkerJobType::Build->defaultMaxAttempts(),
                'available_at' => CarbonImmutable::now(),
                'lease_expires_at' => null,
                'lease_token' => null,
                'last_error_code' => null,
            ]);
        });
    }
}
