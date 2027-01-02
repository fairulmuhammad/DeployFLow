<?php

declare(strict_types=1);

namespace App\Application\DTOs\Deployments;

use App\Domain\Deployments\Enums\DeploymentTrigger;

/**
 * Input for creating a deployment (DF-021). Organization/application/
 * environment ids are tenant-scoped by the caller (I-2); the action
 * re-verifies their coherence before inserting anything.
 *
 * Rollback semantics (DF-028 review): for trigger_type=rollback,
 * `sourceDeploymentId` carries the SOURCE deployment (the one
 * the rollback is initiated from) and `targetReleaseId` optionally
 * pins the release to restore; when omitted the action selects the
 * most recent release in the environment excluding the source's own.
 * The STORED `rollback_of_deployment_id` is the TARGET deployment
 * (whose release is restored, ADR-014), never the source.
 *
 * `sourceEventDeliveryId` (DF-035) is the GitHub `X-GitHub-Delivery`
 * id recorded alongside `sourceEventId` for audit metadata only. It
 * does not join the request identity hash.
 */
final readonly class CreateDeploymentData
{
    public function __construct(
        public string $organizationId,
        public string $applicationId,
        public string $environmentId,
        public string $commitSha,
        public string $branch,
        public DeploymentTrigger $triggerType,
        public ?string $triggeredBy = null,
        public ?string $idempotencyKey = null,
        public ?string $sourceEventId = null,
        public ?string $sourceDeploymentId = null,
        public ?string $targetReleaseId = null,
        public ?string $sourceEventDeliveryId = null,
    ) {}
}
