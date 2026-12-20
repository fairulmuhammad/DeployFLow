<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\PayloadBuilders\DeployJobPayloadBuilder;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Models\WorkerJob;
use App\Jobs\Concerns\ResolvesDeploymentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Outbox consumer for `deployment.deploy_requested` (ADR-011, DF-021):
 * creates the queued deploy worker_job once the build has verified an
 * image digest.
 *
 * The tenant context is established from the outbox payload's
 * organization_id (passed by the relay) before any tenant-owned query.
 *
 * Idempotent: skipped when the deployment has no image digest yet, is
 * terminal/missing, or a deploy job already exists for it. The
 * deployment row is locked for the check+create.
 */
final class HandleDeploymentDeployRequested implements ShouldQueue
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

    public function handle(DeployJobPayloadBuilder $builder): void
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
                || $deployment->image_digest === null || $deployment->image_digest === ''
                || $deployment->image_uri === null || $deployment->image_uri === '') {
                return;
            }

            $exists = WorkerJob::query()
                ->where('deployment_id', $deployment->id)
                ->where('job_type', WorkerJobType::Deploy->value)
                ->exists();

            if ($exists) {
                return;
            }

            WorkerJob::query()->create([
                'organization_id' => $deployment->organization_id,
                'deployment_id' => $deployment->id,
                'worker_id' => null,
                'job_type' => WorkerJobType::Deploy,
                'status' => WorkerJobStatus::Queued,
                'payload' => $builder->build($deployment, (string) $this->outboxId),
                'attempts' => 0,
                'max_attempts' => WorkerJobType::Deploy->defaultMaxAttempts(),
                'available_at' => CarbonImmutable::now(),
                'lease_expires_at' => null,
                'lease_token' => null,
                'last_error_code' => null,
            ]);
        });
    }
}
