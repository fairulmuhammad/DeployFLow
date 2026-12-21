<?php

declare(strict_types=1);

namespace App\Domain\Workers\Actions;

use App\Application\DTOs\Workers\CompleteJobData;
use App\Domain\Audit\Actions\AuditDeploymentFailed;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Enums\ReleaseSlot;
use App\Domain\Deployments\Enums\ReleaseStatus;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Deployments\Models\Release;
use App\Domain\Deployments\StateMachine\DeploymentStateMachine;
use App\Domain\Environments\Models\Environment;
use App\Domain\Notifications\Actions\NotifyDeploymentFailed;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Workers\Enums\WorkerFailureCode;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Exceptions\LeaseLost;
use App\Domain\Workers\Exceptions\StateConflict;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerJob;
use App\Domain\Workers\Support\LeaseGuard;
use App\Infrastructure\Audit\AuditRecorder;
use App\Infrastructure\Registry\Exceptions\ImageReferenceInvalid;
use App\Infrastructure\Registry\Exceptions\RegistryAuthFailed;
use App\Infrastructure\Registry\Exceptions\RegistryUnavailable;
use App\Infrastructure\Registry\RegistryGateway;
use App\Infrastructure\Registry\RegistryReference;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * POST /internal/jobs/{job}/complete (WORKER-CONTRACTS §5, DF-019 slice).
 *
 * Ordering (registry calls are never made for unauthenticated-lease
 * requests):
 *   (1) Parse/allow-list/uri-digest cross-checks — pure, no DB; 422s.
 *   (2) Short DB pre-check transaction: lockJob, completed-replay
 *       branch (same worker + same digest → no-op WITHOUT calling the
 *       registry; same worker different digest → STATE_CONFLICT;
 *       other worker → LEASE_LOST), Failed/Cancelled → LEASE_LOST,
 *       assertLiveLease, then payload binding (below). The row lock is
 *       released when this transaction ends.
 *   (3) Registry verification OUTSIDE any transaction, with a bounded
 *       retry (3 attempts total, 200ms/600ms backoff) for
 *       RegistryUnavailable only; auth failures and mismatches are
 *       never retried. Exhausting retries still fails terminally.
 *   (4) Main lease-validated transaction (full recheck): a verified
 *       report completes the job, persists image_uri/image_digest, and
 *       moves the deployment pushing -> deploying through
 *       DeploymentStateMachine, but only from `pushing` (an
 *       already-deploying deployment is STATE_CONFLICT, never silently
 *       overwritten); a mismatch, auth failure, or unavailable
 *       registry fails the job, the push step, and the deployment with
 *       the derived failure code.
 *
 * Payload binding: when the job payload carries image.registry /
 * image.repository as non-empty strings, the reported host/repository
 * must match them (host case-insensitively), else 422
 * IMAGE_REFERENCE_INVALID with no state change. Fields that are
 * absent or non-string are skipped; a payload without a usable image
 * entry skips binding entirely.
 *
 * Idempotent replay: a Completed job reported again by the same worker
 * with the same digest is a 204 no-op (the lease was cleared on
 * success); a different digest is 409 STATE_CONFLICT, another worker
 * 409 LEASE_LOST. A Failed/Cancelled job always yields LEASE_LOST here
 * (including a same-worker replay of /complete after /fail).
 *
 * DF-021: on verified completion the pushing -> deploying transition
 * writes its deployment_events row (through the state machine) and this
 * action inserts the `deployment.deploy_requested` outbox row in the
 * same transaction (I-7); the relay dispatches HandleDeploymentDeployRequested,
 * which creates the deploy job. /complete itself creates no worker job.
 * Verification failures write no outbox row, and an idempotent replay
 * writes no second one (the completed-job branches return first).
 */
final class CompleteJob
{
    private const MAX_VERIFY_ATTEMPTS = 3;

    /** @var list<int> microseconds slept before retry attempt 2 and 3 */
    private const RETRY_BACKOFF_MICROSECONDS = [200_000, 600_000];

    public function __construct(
        private readonly LeaseGuard $leaseGuard,
        private readonly DeploymentStateMachine $stateMachine,
        private readonly RegistryGateway $registry,
        private readonly AuditRecorder $auditRecorder,
        private readonly TenantContext $tenantContext,
        private readonly NotifyDeploymentFailed $notifyDeploymentFailed,
        private readonly AuditDeploymentFailed $auditDeploymentFailed,
    ) {}

    public function execute(Worker $worker, string $jobId, CompleteJobData $data): void
    {
        // Deploy/rollback reports carry a slot and no image fields
        // (deploy-complete.schema.json); build reports are unchanged.
        if ($data->slot !== null) {
            $this->completeDeploy($worker, $jobId, $data);

            return;
        }

        if ($data->imageUri === null || $data->imageDigest === null) {
            throw new StateConflict('A build completion requires an image uri and digest.');
        }

        // (1) Parse + allow-list + cross-checks needing no DB. Malformed
        // shape, non-allowlisted host, and uri-digest != image_digest are
        // 422s. A manifest_sha256 disagreeing with image_digest is NOT
        // here: it is a verification mismatch (step 4, DIGEST_MISMATCH).
        $parsed = RegistryReference::parse($data->imageUri, self::allowedHosts());

        if ($parsed->digest === null || $parsed->digest !== $data->imageDigest) {
            throw new ImageReferenceInvalid('The image URI digest does not match the reported image digest.');
        }

        // (2) Lease/job pre-check in a short transaction. A completed
        // replay returns without touching the registry at all.
        if (! $this->precheck($worker, $jobId, $data, $parsed)) {
            return;
        }

        // (3) Registry verification OUTSIDE any DB transaction, after
        // lease validation. No state changes happen before step (4).
        $outcome = $this->verify($data);

        // (4) Lease-validated transaction (full recheck).
        DB::transaction(function () use ($worker, $jobId, $data, $parsed, $outcome): void {
            $job = $this->leaseGuard->lockJob($jobId);

            if ($job->status === WorkerJobStatus::Completed) {
                if ($job->worker_id !== $worker->id) {
                    throw new LeaseLost;
                }

                $completedDeployment = $this->leaseGuard->lockDeployment($job);

                if ($completedDeployment->image_digest === $data->imageDigest) {
                    // Idempotent replay of a successful completion.
                    return;
                }

                throw new StateConflict('The job was already completed with a different image digest.');
            }

            if ($job->status === WorkerJobStatus::Failed || $job->status === WorkerJobStatus::Cancelled) {
                throw new LeaseLost;
            }

            $this->leaseGuard->assertLiveLease($worker, $job, $data->leaseToken);

            $this->guardPayloadBinding($job, $parsed);

            $deployment = $this->leaseGuard->lockDeployment($job);

            if ($deployment->isTerminal()) {
                throw new StateConflict('The deployment is terminal.');
            }

            if ($job->job_type !== WorkerJobType::Build) {
                throw new StateConflict('Completion is only supported for build jobs.');
            }

            if ($job->status !== WorkerJobStatus::Running) {
                throw new StateConflict('Only a running job may report completion.');
            }

            $this->guardReportedSteps($data);

            $steps = DeploymentStep::query()
                ->where('deployment_id', $deployment->id)
                ->where('attempt', $job->attempts)
                ->lockForUpdate()
                ->get();

            /** @var array<string, DeploymentStep> $byName */
            $byName = [];

            foreach ($steps as $step) {
                $byName[$step->name->value] = $step;
            }

            foreach ([DeploymentStepName::Clone, DeploymentStepName::Build] as $required) {
                $step = $byName[$required->value] ?? null;

                if (! $step instanceof DeploymentStep || $step->status !== DeploymentStepStatus::Succeeded) {
                    throw new StateConflict('The '.$required->value.' step has not succeeded.');
                }
            }

            $pushStep = $byName[DeploymentStepName::Push->value] ?? null;

            if (! $pushStep instanceof DeploymentStep
                || ($pushStep->status !== DeploymentStepStatus::Running && $pushStep->status !== DeploymentStepStatus::Succeeded)) {
                throw new StateConflict('The push step has not succeeded or is not running.');
            }

            $now = CarbonImmutable::now();

            if ($outcome !== 'verified') {
                $code = match ($outcome) {
                    'auth_failed' => WorkerFailureCode::RegistryAuthFailed,
                    'unavailable' => WorkerFailureCode::RegistryUnavailable,
                    default => WorkerFailureCode::DigestMismatch,
                };

                $job->status = WorkerJobStatus::Failed;
                $job->last_error_code = $code->value;
                $job->lease_token = null;
                $job->lease_expires_at = null;
                $job->save();

                // Verification failure invalidates the push step even if
                // the worker already reported it succeeded.
                $pushStep->status = DeploymentStepStatus::Failed;
                $pushStep->error_code = $code->value;
                $pushStep->finished_at = $now;
                $pushStep->save();

                $this->stateMachine->fail(
                    $deployment,
                    $code->value,
                    self::failureReason($outcome),
                    $now,
                );

                // DF-029: verification failures (mismatch/auth/
                // unavailable) notify every organization member inside
                // this transaction. The deploy-complete path has no
                // failure branch and never reaches this notify.
                $this->notifyDeploymentFailed->execute($deployment);

                // FT-02 (DF-031): one deployment.failed audit row.
                $this->auditDeploymentFailed->execute($deployment, $code->value, 'registry_verification', (string) $job->getKey());

                return;
            }

            // Verified completion may only persist the artifact onto a
            // pushing deployment: the same-state no-op in the state
            // machine must never silently overwrite the digest of an
            // already-deploying deployment.
            if ($deployment->status !== DeploymentStatus::Pushing) {
                throw new StateConflict('Only a pushing deployment may complete its build.');
            }

            $job->status = WorkerJobStatus::Completed;
            $job->lease_token = null;
            $job->lease_expires_at = null;
            $job->save();

            if ($pushStep->status === DeploymentStepStatus::Running) {
                $pushStep->status = DeploymentStepStatus::Succeeded;
                $pushStep->error_code = null;
                $pushStep->finished_at = $now;
                $pushStep->save();
            }

            // Persist the artifact BEFORE the transition: the deploying
            // guard requires a non-null image_digest (I-5).
            $deployment->image_uri = $data->imageUri;
            $deployment->image_digest = $data->imageDigest;
            $deployment->save();

            $this->stateMachine->transition($deployment, DeploymentStatus::Deploying, $now);

            // I-7: the deploy dispatch request shares this transaction
            // with the transition (and its deployment_events row).
            DB::table('outbox_messages')->insert([
                'id' => (string) Str::uuid7(),
                'aggregate_type' => 'Deployment',
                'aggregate_id' => $deployment->id,
                'event_type' => 'deployment.deploy_requested',
                'payload' => json_encode([
                    'deployment_id' => $deployment->id,
                    'organization_id' => $deployment->organization_id,
                    'image_uri' => $data->imageUri,
                    'image_digest' => $data->imageDigest,
                ], JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    /**
     * Deploy/rollback completion (DF-025, ADR-009): the agent has
     * pulled the digest, started the idle slot, passed health checks,
     * and verified the traffic switch. Activation is one transaction:
     * the previous active release (if any) goes inactive, the new
     * release becomes active on the opposite slot (green first),
     * the job completes, and the deployment moves
     * health_checking -> succeeded through the state machine (event +
     * finished_at), with a deployment.succeeded audit row. A payload
     * slot that is not the expected idle slot is STATE_CONFLICT with
     * no changes. Idempotent replay: a Completed job from the same
     * worker whose release exists with the same slot and container
     * (recorded in the audit metadata) is a 204 no-op; a mismatch is
     * STATE_CONFLICT, another worker LEASE_LOST.
     */
    private function completeDeploy(Worker $worker, string $jobId, CompleteJobData $data): void
    {
        $slot = $data->slot;
        $containerId = $data->containerId;

        if ($slot === null || $containerId === null || $containerId === '') {
            throw new StateConflict('A deploy completion requires a slot and container id.');
        }

        DB::transaction(function () use ($worker, $jobId, $data, $slot, $containerId): void {
            $job = $this->leaseGuard->lockJob($jobId);

            if ($job->status === WorkerJobStatus::Completed) {
                if ($job->worker_id !== $worker->id) {
                    throw new LeaseLost;
                }

                $completed = $this->leaseGuard->lockDeployment($job);

                $isReplay = $this->tenantContext->run($completed->organization_id, function () use ($completed, $slot, $containerId): bool {
                    $release = Release::query()
                        ->where('deployment_id', $completed->id)
                        ->first();

                    if ($release === null || $release->slot !== $slot) {
                        return false;
                    }

                    $rawMetadata = DB::table('audit_logs')
                        ->where('organization_id', $completed->organization_id)
                        ->where('action', AuditAction::DeploymentSucceeded->value)
                        ->where('resource_type', 'Deployment')
                        ->where('resource_id', $completed->id)
                        ->orderBy('created_at')
                        ->value('metadata');

                    $metadata = is_string($rawMetadata) ? json_decode($rawMetadata, true) : null;
                    $recordedContainer = is_array($metadata) ? ($metadata['container_id'] ?? null) : null;

                    // Activation writes the audit row in the same
                    // transaction, so a missing recorded container is
                    // corrupt/pruned evidence, never an honest replay.
                    return $recordedContainer === $containerId;
                });

                if ($isReplay === true) {
                    return;
                }

                throw new StateConflict('The job was already completed with a different slot or container.');
            }

            if ($job->status === WorkerJobStatus::Failed || $job->status === WorkerJobStatus::Cancelled) {
                throw new LeaseLost;
            }

            $this->leaseGuard->assertLiveLease($worker, $job, $data->leaseToken);

            if ($job->job_type !== WorkerJobType::Deploy && $job->job_type !== WorkerJobType::Rollback) {
                throw new StateConflict('Deploy completion is only supported for deploy or rollback jobs.');
            }

            $deployment = $this->leaseGuard->lockDeployment($job);

            if ($deployment->isTerminal()) {
                throw new StateConflict('The deployment is terminal.');
            }

            if ($job->status !== WorkerJobStatus::Running) {
                throw new StateConflict('Only a running job may report completion.');
            }

            if ($deployment->status !== DeploymentStatus::HealthChecking) {
                throw new StateConflict('Only a health_checking deployment may complete its deploy.');
            }

            if ($deployment->image_digest === null || $deployment->image_digest === ''
                || $deployment->image_uri === null || $deployment->image_uri === '') {
                throw new StateConflict('A deploy completion requires a persisted image uri and digest.');
            }

            $steps = DeploymentStep::query()
                ->where('deployment_id', $deployment->id)
                ->where('attempt', $job->attempts)
                ->lockForUpdate()
                ->get();

            /** @var array<string, DeploymentStep> $byName */
            $byName = [];

            foreach ($steps as $step) {
                $byName[$step->name->value] = $step;
            }

            foreach (DeploymentStepName::deploySequence() as $required) {
                $step = $byName[$required->value] ?? null;

                if (! $step instanceof DeploymentStep || $step->status !== DeploymentStepStatus::Succeeded) {
                    throw new StateConflict('The '.$required->value.' step has not succeeded.');
                }
            }

            $now = CarbonImmutable::now();

            // Activation writes tenant-owned rows: establish the
            // deployment's tenant (DF-022 pattern) instead of any
            // platform bypass; the LeaseGuard locks above remain the
            // allow-listed platform-scoped reads.
            $this->tenantContext->run($deployment->organization_id, function () use ($job, $deployment, $slot, $containerId, $data, $now): void {
                // Serialize concurrent activations per environment
                // even when no active release row exists to lock yet;
                // the partial-unique index remains the backstop, the
                // slot check below runs under this lock.
                $environment = Environment::query()
                    ->where('organization_id', $deployment->organization_id)
                    ->whereKey($deployment->environment_id)
                    ->lockForUpdate()
                    ->first();

                if ($environment === null) {
                    throw new StateConflict('The deployment environment no longer exists.');
                }

                $activeRelease = Release::query()
                    ->where('organization_id', $deployment->organization_id)
                    ->where('environment_id', $deployment->environment_id)
                    ->where('status', ReleaseStatus::Active->value)
                    ->lockForUpdate()
                    ->first();

                $expected = $activeRelease === null ? ReleaseSlot::Green : $activeRelease->slot->opposite();

                if ($slot !== $expected) {
                    throw new StateConflict('The reported slot is not the idle slot for this environment.');
                }

                if ($activeRelease !== null) {
                    $activeRelease->status = ReleaseStatus::Inactive;
                    $activeRelease->deactivated_at = $now;
                    $activeRelease->save();
                }

                Release::query()->create([
                    'organization_id' => $deployment->organization_id,
                    'deployment_id' => $deployment->id,
                    'environment_id' => $deployment->environment_id,
                    'image_uri' => $deployment->image_uri,
                    'image_digest' => $deployment->image_digest,
                    'slot' => $slot,
                    'status' => ReleaseStatus::Active,
                    'activated_at' => $now,
                    'deactivated_at' => null,
                ]);

                $job->status = WorkerJobStatus::Completed;
                $job->lease_token = null;
                $job->lease_expires_at = null;
                $job->save();

                $this->stateMachine->transition($deployment, DeploymentStatus::Succeeded, $now);

                $organization = Organization::query()->findOrFail($deployment->organization_id);
                $this->auditRecorder->record(
                    $organization,
                    null,
                    AuditAction::DeploymentSucceeded,
                    'Deployment',
                    $deployment->id,
                    [
                        'slot' => $slot->value,
                        'container_id' => $containerId,
                        'health_attempts' => $data->healthAttempts,
                        'job_type' => $job->job_type->value,
                    ],
                );
            });
        });
    }

    /**
     * Short lease/job pre-check (step 2). Returns false when the report
     * is an idempotent completed replay that must not reach the
     * registry; true when verification may proceed.
     */
    private function precheck(Worker $worker, string $jobId, CompleteJobData $data, RegistryReference $parsed): bool
    {
        $proceed = true;

        DB::transaction(function () use ($worker, $jobId, $data, $parsed, &$proceed): void {
            $job = $this->leaseGuard->lockJob($jobId);

            if ($job->status === WorkerJobStatus::Completed) {
                if ($job->worker_id !== $worker->id) {
                    throw new LeaseLost;
                }

                $completedDeployment = $this->leaseGuard->lockDeployment($job);

                if ($completedDeployment->image_digest === $data->imageDigest) {
                    $proceed = false;

                    return;
                }

                throw new StateConflict('The job was already completed with a different image digest.');
            }

            if ($job->status === WorkerJobStatus::Failed || $job->status === WorkerJobStatus::Cancelled) {
                throw new LeaseLost;
            }

            $this->leaseGuard->assertLiveLease($worker, $job, $data->leaseToken);

            $this->guardPayloadBinding($job, $parsed);
        });

        return $proceed;
    }

    /**
     * Bind the reported image to the job payload: payload
     * image.registry / image.repository, when present as non-empty
     * strings, must equal the parsed host (case-insensitive) and
     * repository. Absent/non-string payload fields are skipped.
     */
    private function guardPayloadBinding(WorkerJob $job, RegistryReference $parsed): void
    {
        $image = $job->payload['image'] ?? null;

        if (! is_array($image)) {
            return;
        }

        $registry = $image['registry'] ?? null;

        if (is_string($registry) && trim($registry) !== ''
            && strcasecmp($parsed->host, trim($registry)) !== 0) {
            throw new ImageReferenceInvalid('The image registry does not match the job payload.');
        }

        $repository = $image['repository'] ?? null;

        if (is_string($repository) && trim($repository) !== ''
            && $parsed->repository !== trim($repository)) {
            throw new ImageReferenceInvalid('The image repository does not match the job payload.');
        }
    }

    /**
     * @return 'verified'|'mismatch'|'auth_failed'|'unavailable'
     */
    private function verify(CompleteJobData $data): string
    {
        if ($data->imageUri === null || $data->imageDigest === null) {
            return 'mismatch';
        }

        for ($attempt = 1; $attempt <= self::MAX_VERIFY_ATTEMPTS; $attempt++) {
            try {
                $resolved = $this->registry->resolveDigest($data->imageUri);
            } catch (RegistryAuthFailed) {
                // Auth failures are deterministic: never retried.
                return 'auth_failed';
            } catch (RegistryUnavailable) {
                // Transient unavailability is retried a bounded number
                // of times; exhaustion still fails terminally.
                if ($attempt >= self::MAX_VERIFY_ATTEMPTS) {
                    return 'unavailable';
                }

                usleep(self::RETRY_BACKOFF_MICROSECONDS[$attempt - 1]);

                continue;
            }

            if ($resolved === $data->imageDigest
                && ($data->manifestSha256 === null || $data->manifestSha256 === $resolved)) {
                return 'verified';
            }

            // A resolved-but-different (or missing) manifest is a
            // deterministic mismatch: never retried.
            return 'mismatch';
        }

        return 'unavailable';
    }

    private function guardReportedSteps(CompleteJobData $data): void
    {
        $expected = ['clone', 'build', 'push'];
        $reported = $data->stepNames;
        sort($reported);
        sort($expected);

        if ($reported !== $expected) {
            throw new StateConflict('The completion report must list clone, build, and push as succeeded.');
        }
    }

    private static function failureReason(string $outcome): string
    {
        return match ($outcome) {
            'auth_failed' => 'Registry authentication failed while verifying the pushed image.',
            'unavailable' => 'Registry was unavailable while verifying the pushed image.',
            default => 'Registry digest verification failed for the pushed image.',
        };
    }

    /**
     * @return list<string>
     */
    private static function allowedHosts(): array
    {
        $value = config('deployflow.registry.allowed_hosts');

        if (! is_array($value)) {
            return [];
        }

        $hosts = [];

        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $hosts[] = trim($item);
            }
        }

        return $hosts;
    }
}
