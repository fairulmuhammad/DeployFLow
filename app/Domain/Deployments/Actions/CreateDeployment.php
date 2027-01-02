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
use App\Domain\Deployments\Exceptions\IdempotencyKeyMissing;
use App\Domain\Deployments\Exceptions\IdempotencyKeyReused;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Deployments\Models\Release;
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
 * DeploymentAlreadyRunning (409).
 *
 * Rollback (ADR-014, DF-028): trigger_type=rollback requires
 * sourceDeploymentId = the SOURCE deployment, coherent with the
 * same organization/application/environment. The target release is
 * pinned by targetReleaseId (scoped org+environment, else 404) or
 * defaults to the most recent release excluding the source's own.
 * The STORED rollback_of_deployment_id is the TARGET deployment id
 * (whose release is restored, ADR-014). The new
 * deployment reuses the target deployment's commit_sha and the
 * release's image_uri/image_digest (persisted at creation, so no
 * rebuild ever happens — FT-16); the DTO commit_sha is ignored and
 * the branch is the DTO branch, falling back to the environment
 * branch. The resolved target release id is returned on the result.
 *
 * Idempotency (ADR-016, DF-030): the partial unique index on
 * (environment_id, idempotency_key) is DF-017's. Creation stores a
 * sha256 `request_hash` over the canonical request identity
 * (organization, application, environment, commit_sha, branch,
 * trigger_type, rollback target, image digest) in the same
 * transaction; a replay must reproduce that hash, else
 * IdempotencyKeyReused (409 IDEMPOTENCY_KEY_REUSED). The actor
 * (triggered_by) is deliberately NOT part of the identity: the same
 * key + same body from another member is the same logical request.
 * Likewise source_event_id and the webhook delivery id are excluded
 * (DF-035): a webhook caller derives the key from the unique delivery
 * id, its payload/body is immutable, the source_event_id FK is
 * nullOnDelete, and changing the v1 hash would invalidate every stored
 * hash from existing manual/rollback deployments. The branch in the
 * DTO is the RESOLVED branch (callers default it from the environment),
 * so a retry after the environment's default branch changed resolves
 * to a different body and correctly conflicts (409) rather than
 * replaying.
 * Rows predating the hash column (null) fall back to the legacy
 * field-equality guard over the same identity fields.
 * Concurrent-create races on the unique index are caught and re-read;
 * under the per-environment lock the in-transaction raced re-check is
 * the reachable path — the catch is defense-in-depth.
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

        // Defense-in-depth (DF-030 review): the HTTP boundary enforces
        // the 128-char column limit; internal callers get the same
        // coded rejection instead of a varchar-overflow 500.
        if ($data->idempotencyKey !== null && $data->idempotencyKey !== ''
            && mb_strlen($data->idempotencyKey) > 128) {
            throw new IdempotencyKeyMissing;
        }

        $isRollback = $data->triggerType === DeploymentTrigger::Rollback;

        if ($isRollback && ($data->sourceDeploymentId === null || $data->sourceDeploymentId === '')) {
            throw new StateConflict('Rollback deployments require a source deployment.');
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

        // Rollback resolution (ADR-014, DF-028 review): the DTO's
        // sourceDeploymentId is the SOURCE deployment; the target
        // release is either pinned by targetReleaseId (scoped by
        // org+environment — cross-environment ids are ModelNotFound,
        // rendering 404) or selected as the most recent release in
        // the environment excluding the source's own release. The
        // source must be coherent with the DTO organization/
        // application/environment. The new deployment reuses the
        // target release's digest; the DTO commit_sha is ignored.
        $targetRelease = null;
        $commitSha = $data->commitSha;
        $branch = $data->branch;
        $imageUri = null;
        $imageDigest = null;
        // Stored rollback_of_deployment_id (ADR-014): the deployment whose
        // release is restored (TARGET). The DTO's sourceDeploymentId is
        // only the resolution input (source for default exclusion).
        $rollbackOfId = $data->sourceDeploymentId;

        if ($isRollback) {
            /** @var Deployment|null $source */
            $source = Deployment::query()
                ->whereKey($data->sourceDeploymentId)
                ->where('organization_id', $data->organizationId)
                ->first();

            if ($source === null
                || $source->organization_id !== $data->organizationId
                || $source->environment_id !== $data->environmentId
                || $source->application_id !== $data->applicationId) {
                throw new StateConflict('The rollback source does not belong to this environment.');
            }

            // Unpinned + keyed rollback replay (DF-030 review): the
            // default target must NOT be re-resolved at replay time —
            // after the original rollback activates, the most recent
            // release excluding the source is the rollback's own, so
            // re-resolution would break replay identity (ADR-016:
            // resend the same body). Look the stored row up by key
            // first and compare against ITS pinned target instead.
            $unpinned = $data->targetReleaseId === null || $data->targetReleaseId === '';

            if ($unpinned && $data->idempotencyKey !== null && $data->idempotencyKey !== '') {
                $stored = $this->findByIdempotencyKey($data);

                if ($stored !== null) {
                    return $this->replayStoredRollback($stored, $data, $environment);
                }
            }

            if ($data->targetReleaseId !== null && $data->targetReleaseId !== '') {
                /** @var Release $targetRelease */
                $targetRelease = Release::query()
                    ->whereKey($data->targetReleaseId)
                    ->where('organization_id', $data->organizationId)
                    ->where('environment_id', $data->environmentId)
                    ->firstOrFail();
            } else {
                $targetRelease = Release::query()
                    ->where('organization_id', $data->organizationId)
                    ->where('environment_id', $data->environmentId)
                    ->where('deployment_id', '!=', $source->id)
                    ->orderByRaw('activated_at DESC NULLS LAST')
                    ->orderByDesc('created_at')
                    ->first();

                if ($targetRelease === null) {
                    throw new StateConflict('No rollback target available.');
                }
            }

            /** @var Deployment|null $target */
            $target = Deployment::query()
                ->whereKey($targetRelease->deployment_id)
                ->where('organization_id', $data->organizationId)
                ->first();

            if ($target === null) {
                throw new StateConflict('Rollback target has no release.');
            }

            $commitSha = $target->commit_sha;
            $branch = $data->branch !== '' ? $data->branch : $environment->branch;
            $imageUri = $targetRelease->image_uri;
            $imageDigest = $targetRelease->image_digest;
            $rollbackOfId = $target->id;
        }

        // Effective identity for replay comparison and creation:
        // rollback rows store the target's commit (and release image),
        // never the caller-supplied commit.
        $effective = new CreateDeploymentData(
            organizationId: $data->organizationId,
            applicationId: $data->applicationId,
            environmentId: $data->environmentId,
            commitSha: $commitSha,
            branch: $branch,
            triggerType: $data->triggerType,
            triggeredBy: $data->triggeredBy,
            idempotencyKey: $data->idempotencyKey,
            sourceEventId: $data->sourceEventId,
            // Effective identity carries the TARGET deployment id in the
            // source slot for rollback replay comparison/persistence.
            sourceDeploymentId: $rollbackOfId,
            targetReleaseId: $targetRelease?->id,
            sourceEventDeliveryId: $data->sourceEventDeliveryId,
        );

        // Idempotent replay short-circuit (after coherence, before the
        // active-deployment guard whose "conflict" would be this very
        // deployment).
        $existing = $this->findByIdempotencyKey($effective);

        if ($existing !== null) {
            return $this->replayOrThrow($existing, $effective, $imageDigest, $targetRelease?->id);
        }

        try {
            return DB::transaction(function () use ($data, $effective, $organization, $application, $environment, $targetRelease, $imageUri, $imageDigest, $rollbackOfId): CreateDeploymentResult {
                // Serialize creates per environment so the
                // already-running check cannot race a concurrent create,
                // and lock the application row before the gate reads it.
                // Lock order is always application -> environment: a push
                // fan-out holds several environments of one application in a
                // single transaction, so a concurrent manual create on a
                // sibling environment must not hold that environment while
                // waiting for the shared application row (DF-035 review).
                Application::query()
                    ->whereKey($application->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                /** @var Environment $lockedEnvironment */
                $lockedEnvironment = Environment::query()
                    ->whereKey($environment->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Archived application / unavailable repository /
                // disabled env — inside the transaction, after locks.
                $this->gate->assertCanCreateWork($lockedEnvironment);

                $raced = $this->findByIdempotencyKey($effective);

                if ($raced !== null) {
                    return $this->replayOrThrow($raced, $effective, $imageDigest, $targetRelease?->id);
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
                    'rollback_of_deployment_id' => $rollbackOfId,
                    'commit_sha' => $effective->commitSha,
                    'branch' => $effective->branch,
                    'image_uri' => $imageUri,
                    'image_digest' => $imageDigest,
                    'status' => DeploymentStatus::Queued,
                    'idempotency_key' => $data->idempotencyKey,
                    'request_hash' => $data->idempotencyKey === null || $data->idempotencyKey === ''
                        ? null
                        : self::requestHash($effective, $imageDigest),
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
                        'commit_sha' => $effective->commitSha,
                        'branch' => $effective->branch,
                        'trigger_type' => $data->triggerType->value,
                    ], JSON_THROW_ON_ERROR),
                    'status' => 'pending',
                    'attempts' => 0,
                    'available_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $auditMetadata = [
                    'environment_id' => $lockedEnvironment->id,
                    'application_id' => $application->id,
                    'commit_sha' => $effective->commitSha,
                    'trigger_type' => $data->triggerType->value,
                ];

                if ($targetRelease !== null) {
                    $auditMetadata['rollback_of_deployment_id'] = $rollbackOfId;
                    $auditMetadata['target_release_id'] = $targetRelease->id;
                }

                if ($data->sourceEventId !== null && $data->sourceEventId !== '') {
                    $auditMetadata['source_event_id'] = $data->sourceEventId;
                }

                if ($data->sourceEventDeliveryId !== null && $data->sourceEventDeliveryId !== '') {
                    $auditMetadata['webhook_delivery_id'] = $data->sourceEventDeliveryId;
                }

                $this->audits->record(
                    $organization,
                    $this->resolveActor($data),
                    AuditAction::DeploymentCreated,
                    'Deployment',
                    $deployment->id,
                    $auditMetadata,
                );

                return new CreateDeploymentResult($deployment, false, $targetRelease?->id);
            });
        } catch (QueryException $exception) {
            // Unique-index race on (environment_id, idempotency_key):
            // a concurrent create won; re-read (still org-scoped) and
            // replay/throw.
            $winner = $this->findByIdempotencyKey($effective);

            if ($winner === null) {
                throw $exception;
            }

            return $this->replayOrThrow($winner, $effective, $imageDigest, $targetRelease?->id);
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

    /**
     * Replay an unpinned keyed rollback against its STORED target
     * (DF-030 review): default-target re-resolution at replay time
     * would pick the rollback's own release once it activates and
     * break identity. The candidate identity is rebuilt from the
     * stored row's target so replayOrThrow compares like with like.
     */
    private function replayStoredRollback(Deployment $stored, CreateDeploymentData $data, Environment $environment): CreateDeploymentResult
    {
        $targetId = $stored->rollback_of_deployment_id;

        /** @var Deployment|null $target */
        $target = $targetId !== null && $targetId !== ''
            ? Deployment::query()
                ->whereKey($targetId)
                ->where('organization_id', $data->organizationId)
                ->first()
            : null;

        /** @var Release|null $targetRelease */
        $targetRelease = $target !== null
            ? Release::query()
                ->where('organization_id', $data->organizationId)
                ->where('environment_id', $data->environmentId)
                ->where('deployment_id', $target->id)
                ->first()
            : null;

        if ($target === null || $targetRelease === null) {
            throw new IdempotencyKeyReused;
        }

        $candidate = new CreateDeploymentData(
            organizationId: $data->organizationId,
            applicationId: $data->applicationId,
            environmentId: $data->environmentId,
            commitSha: $target->commit_sha,
            branch: $data->branch !== '' ? $data->branch : $environment->branch,
            triggerType: $data->triggerType,
            triggeredBy: $data->triggeredBy,
            idempotencyKey: $data->idempotencyKey,
            sourceEventId: $data->sourceEventId,
            sourceDeploymentId: $target->id,
            targetReleaseId: $targetRelease->id,
            sourceEventDeliveryId: $data->sourceEventDeliveryId,
        );

        return $this->replayOrThrow($stored, $candidate, $targetRelease->image_digest, $targetRelease->id);
    }

    private function replayOrThrow(Deployment $existing, CreateDeploymentData $data, ?string $expectedImageDigest = null, ?string $targetReleaseId = null): CreateDeploymentResult
    {
        $storedHash = $existing->request_hash;

        if ($storedHash !== null && $storedHash !== '') {
            // ADR-016/DF-030: the stored request hash is authoritative.
            if (! hash_equals($storedHash, self::requestHash($data, $expectedImageDigest))) {
                throw new IdempotencyKeyReused;
            }

            return new CreateDeploymentResult($existing, true, $targetReleaseId);
        }

        // Legacy rows (created before DF-030): field-equality guard
        // over the same identity. Rollback replay additionally pins
        // the resolved target digest: same key + same source but a
        // different target release is a reuse conflict, not a replay.
        $matches = $existing->commit_sha === $data->commitSha
            && $existing->branch === $data->branch
            && $existing->trigger_type === $data->triggerType
            && $existing->rollback_of_deployment_id === $data->sourceDeploymentId
            && $existing->application_id === $data->applicationId
            && $existing->environment_id === $data->environmentId
            && ($expectedImageDigest === null || $existing->image_digest === $expectedImageDigest);

        if (! $matches) {
            throw new IdempotencyKeyReused;
        }

        return new CreateDeploymentResult($existing, true, $targetReleaseId);
    }

    /**
     * Canonical request identity hash (ADR-016). Identity fields only:
     * organization/application/environment scope the key; commit,
     * branch, trigger, rollback target and target digest are the body.
     * The actor is excluded on purpose (see class docblock).
     */
    private static function requestHash(CreateDeploymentData $data, ?string $imageDigest): string
    {
        return hash('sha256', (string) json_encode([
            'v' => 1,
            'organization_id' => $data->organizationId,
            'application_id' => $data->applicationId,
            'environment_id' => $data->environmentId,
            'commit_sha' => $data->commitSha,
            'branch' => $data->branch,
            'trigger_type' => $data->triggerType->value,
            'rollback_of_deployment_id' => $data->sourceDeploymentId,
            'image_digest' => $imageDigest,
        ], JSON_THROW_ON_ERROR));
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
