<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Deployments\Enums\DeploymentTrigger;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\PayloadBuilders\BuildJobPayloadBuilder;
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
 * Outbox consumer for `deployment.queued` (ADR-011, DF-021; rollback
 * branch DF-028): creates the queued worker_job for a newly created
 * deployment.
 *
 * Normal/manual deployments get a build job. Rollback deployments
 * (ADR-014) never rebuild: they get a rollback job built by
 * DeployJobPayloadBuilder from the image_uri/image_digest persisted
 * on the deployment at creation (copied from the target release),
 * with previous_release resolved from the environment's currently
 * active release (DF-025).
 *
 * The tenant context is established from the outbox payload's
 * organization_id (passed by the relay) before any tenant-owned query.
 *
 * Idempotent on the outbox id: a redelivery whose payload outbox_id
 * matches the stored job of the same type is a no-op. The deployment
 * row is locked for the check+create so concurrent redeliveries
 * cannot duplicate. Missing/terminal deployments are graceful no-ops.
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

    public function handle(BuildJobPayloadBuilder $builder, ?DeployJobPayloadBuilder $deployBuilder = null): void
    {
        if (! $this->establishDeploymentTenant()) {
            return;
        }

        DB::transaction(function () use ($builder, $deployBuilder): void {
            $deployment = Deployment::query()
                ->whereKey($this->deploymentId)
                ->lockForUpdate()
                ->first();

            if ($deployment === null || $deployment->isTerminal()) {
                return;
            }

            $isRollback = $deployment->trigger_type === DeploymentTrigger::Rollback;
            $jobType = $isRollback ? WorkerJobType::Rollback : WorkerJobType::Build;

            // Dedupe on outbox id (DF-030): payload builders store
            // (string) cast of the id, so a null id is persisted as ''.
            // Normalize both sides; an empty id on either side matches
            // any existing job of this type — a deployment emits
            // deployment.queued exactly once, so every redelivery of
            // that event must be a no-op regardless of id presence.
            $incomingId = (string) ($this->outboxId ?? '');

            $exists = WorkerJob::query()
                ->where('deployment_id', $deployment->id)
                ->where('job_type', $jobType->value)
                ->get()
                ->contains(
                    fn (WorkerJob $job): bool => ($storedId = (string) ($job->payload['outbox_id'] ?? '')) === ''
                        || $incomingId === ''
                        || $storedId === $incomingId,
                );

            if ($exists) {
                return;
            }

            $payload = $isRollback
                ? ($deployBuilder ?? app(DeployJobPayloadBuilder::class))->build($deployment, (string) $this->outboxId)
                : $builder->build($deployment, (string) $this->outboxId);

            WorkerJob::query()->create([
                'organization_id' => $deployment->organization_id,
                'deployment_id' => $deployment->id,
                'worker_id' => null,
                'job_type' => $jobType,
                'status' => WorkerJobStatus::Queued,
                'payload' => $payload,
                'attempts' => 0,
                'max_attempts' => $jobType->defaultMaxAttempts(),
                'available_at' => CarbonImmutable::now(),
                'lease_expires_at' => null,
                'lease_token' => null,
                'last_error_code' => null,
            ]);
        });
    }
}
