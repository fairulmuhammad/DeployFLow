<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Actions;

use App\Application\DTOs\Deployments\CreateDeploymentData;
use App\Application\DTOs\Deployments\CreateDeploymentResult;
use App\Domain\Applications\Models\Application;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Enums\DeploymentTrigger;
use App\Domain\Deployments\Exceptions\DeploymentAlreadyRunning;
use App\Domain\Deployments\Exceptions\IdempotencyKeyReused;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Deployments\StateMachine\DeploymentStateMachine;
use App\Domain\Environments\Actions\EnvironmentDeploymentGate;
use App\Domain\Environments\Models\Environment;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Organizations\Models\OrganizationMember;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Workers\Exceptions\StateConflict;
use App\Infrastructure\Audit\AuditRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Create a deployment (STATE-MACHINES §1/§4/§9, DF-021).
 *
 * Tenant handling (I-2): the tenant context is established FIRST from
 * the DTO organization id, then application/environment coherence with
 * that organization is validated, and only then is the idempotency
 * replay lookup performed — org-scoped, so a key known under another
 * organization can never replay here. All queries are tenant-scoped.
 *
 * Guards: archived application / unavailable repository / disabled
 * environment throw through EnvironmentDeploymentGate, evaluated
 * INSIDE the creation transaction after the environment and
 * application rows are locked (M5, no TOCTOU window); a non-terminal
 * deployment already running for the environment throws
 * DeploymentAlreadyRunning (409). Rollback-trigger creations are
 * rejected until DF-028.
 *
 * Idempotency: the partial unique index on (environment_id,
 * idempotency_key) is DF-017's. A replay matches only when commit_sha,
 * branch, trigger_type, rollback_of_deployment_id, application_id and
 * environment_id all match the stored row; any mismatch throws
 * IdempotencyKeyReused (409 IDEMPOTENCY_KEY_REUSED). Concurrent-create
 * races on the unique index are caught and re-read.
 *
 * Effects, in ONE transaction (I-7): the deployment row (queued), its
 * attempt-1 step rows for the trigger (STATE-MACHINES §4), the seq-1
 * deployment_events row (type=status_changed, metadata {from:null,
 * to:queued}, message "none → queued"), the pending
 * `deployment.queued` outbox row, and a deployment.created audit row
 * (actor resolved through organization membership; non-members audit
 * as system).
 */
final class CreateDeployment
{
    public function __construct(
        private readonly EnvironmentDeploymentGate $gate,
        private readonly DeploymentStateMachine $stateMachine,
        private readonly AuditRecorder $audits,
        private readonly TenantContext $tenant,
    ) {}

    public function execute(CreateDeploymentData $data): CreateDeploymentResult
    {
        // Establish the tenant context before any tenant-owned query.
        $this->tenant->for($data->organizationId);

        if ($data->triggerType === DeploymentTrigger::Rollback) {
            throw new StateConflict('Rollback deployments are not yet supported.');
        }

        $organization = Organization::query()->findOrFail($data->organizationId);

        /** @var Application|null $application */
        $application = Application::query()
            ->whereKey($data->applicationId)
            ->where('organization_id', $data->organizationId)
            ->first();

        /** @var Environment|null $environment */
        $environment = Environment::query()
            ->whereKey($data->environmentId)
            ->where('organization_id', $data->organizationId)
            ->first();

        if ($application === null || $environment === null
            || $application->organization_id !== $data->organizationId
            || $environment->organization_id !== $data->organizationId
            || $environment->application_id !== $application->id) {
            throw new StateConflict('The application or environment does not belong to the organization.');
        }

        // Idempotent replay short-circuit (after coherence, before the
        // active-deployment guard whose "conflict" would be this very
        // deployment).
        $existing = $this->findByIdempotencyKey($data);

        if ($existing !== null) {
            return $this->replayOrThrow($existing, $data);
        }

        try {
            return DB::transaction(function () use ($data, $organization, $application, $environment): CreateDeploymentResult {
                // Serialize creates per environment so the
                // already-running check cannot race a concurrent create,
                // and lock the application row before the gate reads it.
                /** @var Environment $lockedEnvironment */
                $lockedEnvironment = Environment::query()
                    ->whereKey($environment->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                Application::query()
                    ->whereKey($application->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Archived application / unavailable repository /
                // disabled env — inside the transaction, after locks.
                $this->gate->assertCanCreateWork($lockedEnvironment);

                $raced = $this->findByIdempotencyKey($data);

                if ($raced !== null) {
                    return $this->replayOrThrow($raced, $data);
                }

                $running = Deployment::query()
                    ->where('organization_id', $data->organizationId)
                    ->where('environment_id', $lockedEnvironment->id)
                    ->whereNotIn('status', [
                        DeploymentStatus::Succeeded->value,
                        DeploymentStatus::Failed->value,
                        DeploymentStatus::Cancelled->value,
                    ])
                    ->orderBy('created_at')
                    ->first();

                if ($running !== null) {
                    throw new DeploymentAlreadyRunning((string) $running->getKey());
                }

                $now = CarbonImmutable::now();

                $deployment = Deployment::query()->create([
                    'organization_id' => $data->organizationId,
                    'application_id' => $application->id,
                    'environment_id' => $lockedEnvironment->id,
                    'triggered_by' => $data->triggeredBy,
                    'trigger_type' => $data->triggerType,
                    'source_event_id' => $data->sourceEventId,
                    'rollback_of_deployment_id' => $data->rollbackOfDeploymentId,
                    'commit_sha' => $data->commitSha,
                    'branch' => $data->branch,
                    'status' => DeploymentStatus::Queued,
                    'idempotency_key' => $data->idempotencyKey,
                ]);

                foreach (DeploymentStepName::forTrigger($data->triggerType) as $name) {
                    DeploymentStep::query()->create([
                        'deployment_id' => $deployment->id,
                        'name' => $name,
                        'attempt' => 1,
                        'status' => DeploymentStepStatus::Queued,
                        'metadata' => [],
                    ]);
                }

                $this->stateMachine->recordEvent(
                    $deployment,
                    'status_changed',
                    DeploymentStateMachine::statusChangedMessage(null, DeploymentStatus::Queued),
                    ['from' => null, 'to' => DeploymentStatus::Queued->value],
                    $now,
                );

                DB::table('outbox_messages')->insert([
                    'id' => (string) Str::uuid7(),
                    'aggregate_type' => 'Deployment',
                    'aggregate_id' => $deployment->id,
                    'event_type' => 'deployment.queued',
                    'payload' => json_encode([
                        'deployment_id' => $deployment->id,
                        'organization_id' => $data->organizationId,
                        'application_id' => $application->id,
                        'environment_id' => $lockedEnvironment->id,
                        'commit_sha' => $data->commitSha,
                        'branch' => $data->branch,
                        'trigger_type' => $data->triggerType->value,
                    ], JSON_THROW_ON_ERROR),
                    'status' => 'pending',
                    'attempts' => 0,
                    'available_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->audits->record(
                    $organization,
                    $this->resolveActor($data),
                    AuditAction::DeploymentCreated,
                    'Deployment',
                    $deployment->id,
                    [
                        'environment_id' => $lockedEnvironment->id,
                        'application_id' => $application->id,
                        'commit_sha' => $data->commitSha,
                        'trigger_type' => $data->triggerType->value,
                    ],
                );

                return new CreateDeploymentResult($deployment, false);
            });
        } catch (QueryException $exception) {
            // Unique-index race on (environment_id, idempotency_key):
            // a concurrent create won; re-read (still org-scoped) and
            // replay/throw.
            $winner = $this->findByIdempotencyKey($data);

            if ($winner === null) {
                throw $exception;
            }

            return $this->replayOrThrow($winner, $data);
        }
    }

    private function findByIdempotencyKey(CreateDeploymentData $data): ?Deployment
    {
        if ($data->idempotencyKey === null || $data->idempotencyKey === '') {
            return null;
        }

        return Deployment::query()
            ->where('organization_id', $data->organizationId)
            ->where('environment_id', $data->environmentId)
            ->where('idempotency_key', $data->idempotencyKey)
            ->first();
    }

    private function replayOrThrow(Deployment $existing, CreateDeploymentData $data): CreateDeploymentResult
    {
        $matches = $existing->commit_sha === $data->commitSha
            && $existing->branch === $data->branch
            && $existing->trigger_type === $data->triggerType
            && $existing->rollback_of_deployment_id === $data->rollbackOfDeploymentId
            && $existing->application_id === $data->applicationId
            && $existing->environment_id === $data->environmentId;

        if (! $matches) {
            throw new IdempotencyKeyReused;
        }

        return new CreateDeploymentResult($existing, true);
    }

    /**
     * Resolve the audit actor through organization membership: a
     * triggered_by user who is not a member of this organization
     * audits as system (null), never as that user.
     */
    private function resolveActor(CreateDeploymentData $data): ?User
    {
        if ($data->triggeredBy === null || $data->triggeredBy === '') {
            return null;
        }

        $isMember = OrganizationMember::query()
            ->where('organization_id', $data->organizationId)
            ->where('user_id', $data->triggeredBy)
            ->exists();

        if (! $isMember) {
            return null;
        }

        return User::query()->find($data->triggeredBy);
    }
}
