<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Actions;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Exceptions\CannotCancelAfterActivation;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Deployments\StateMachine\DeploymentStateMachine;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Models\WorkerJob;
use App\Infrastructure\Audit\AuditRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cancel a deployment (ADR-022, STATE-MACHINES §1 cancellation, DF-021).
 *
 * The tenant context is established from the deployment's organization
 * first; all queries below are tenant-scoped and the deployment row is
 * re-locked inside one transaction.
 *
 *  - succeeded: CannotCancelAfterActivation (409
 *    CANNOT_CANCEL_AFTER_ACTIVATION); rollback is the recovery path.
 *  - failed / cancelled: returned unchanged (idempotent).
 *  - queued: immediate transition to cancelled through the state
 *    machine (finished_at stamped, status_changed event written);
 *    queued AND leased worker jobs (build/deploy/rollback) are
 *    cancelled and live steps are skipped — the deployment can never
 *    strand waiting on a job that will never report.
 *  - cloning/building/pushing/deploying/health_checking: sets
 *    cancellation_requested_at (once), writes a
 *    `cancellation_requested` deployment event (metadata {status}) and
 *    the `deployment.cancel_requested` outbox row (payload carries
 *    organization_id so consumers can scope before querying) in the
 *    same transaction, with NO status change yet. The worker observes
 *    the request on heartbeat/step checks and reports CANCELLED;
 *    HandleDeploymentCancelRequested cancels not-yet-running jobs and,
 *    when no live job remains, completes the transition.
 *
 * Repeating a request on an already-requested running deployment is a
 * no-op (no second event/outbox row).
 */
final class CancelDeployment
{
    public function __construct(
        private readonly DeploymentStateMachine $stateMachine,
        private readonly TenantContext $tenant,
        private readonly AuditRecorder $audits,
    ) {}

    public function execute(Deployment $deployment, ?User $actor, ?Request $request = null): Deployment
    {
        $this->tenant->for($deployment->organization_id);

        return DB::transaction(function () use ($deployment, $actor, $request): Deployment {
            /** @var Deployment $locked */
            $locked = Deployment::query()
                ->whereKey($deployment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === DeploymentStatus::Succeeded) {
                throw new CannotCancelAfterActivation;
            }

            if ($locked->status === DeploymentStatus::Failed
                || $locked->status === DeploymentStatus::Cancelled) {
                return $locked;
            }

            $now = CarbonImmutable::now();

            if ($locked->status === DeploymentStatus::Queued) {
                $this->stateMachine->cancel($locked, 'CANCELLED', null, $now);

                $this->cancelJobs($locked->id);

                DeploymentStep::skipLiveStepsForDeployment($locked->id);

                $this->auditCancellation($locked, $actor, $request);

                return $locked;
            }

            if ($locked->cancellation_requested_at !== null) {
                return $locked;
            }

            $locked->cancellation_requested_at = $now;
            $locked->save();

            $this->stateMachine->recordEvent(
                $locked,
                'cancellation_requested',
                'Cancellation requested while status is '.$locked->status->value,
                ['status' => $locked->status->value],
                $now,
            );

            $this->auditCancellation($locked, $actor, $request);

            DB::table('outbox_messages')->insert([
                'id' => (string) Str::uuid7(),
                'aggregate_type' => 'Deployment',
                'aggregate_id' => $locked->id,
                'event_type' => 'deployment.cancel_requested',
                'payload' => json_encode([
                    'deployment_id' => $locked->id,
                    'organization_id' => $locked->organization_id,
                ], JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $locked;
        });
    }

    /**
     * DF-033: one deployment.cancellation_requested audit row when (and
     * only when) a new cancellation is recorded; idempotent repeats and
     * terminal no-ops write nothing. Actor comes from the HTTP layer.
     */
    private function auditCancellation(Deployment $deployment, ?User $actor, ?Request $request): void
    {
        // DF-033 review: actor is required-positional (null = system);
        // the audit is never silently skipped.
        $this->audits->record(
            organization: Organization::query()->findOrFail($deployment->organization_id),
            actor: $actor,
            action: AuditAction::DeploymentCancellationRequested,
            resourceType: 'Deployment',
            resourceId: (string) $deployment->getKey(),
            metadata: [
                'status' => $deployment->status->value,
                'environment_id' => (string) $deployment->environment_id,
                'application_id' => (string) $deployment->application_id,
            ],
            request: $request,
        );
    }

    /**
     * Cancel queued and leased jobs of every type for the deployment.
     * Running jobs are left alone: their worker reports CANCELLED.
     */
    private function cancelJobs(string $deploymentId): void
    {
        WorkerJob::query()
            ->where('deployment_id', $deploymentId)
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
    }
}
