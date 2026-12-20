<?php

declare(strict_types=1);

namespace App\Application\DTOs\Deployments;

use App\Domain\Deployments\Enums\DeploymentTrigger;

/**
 * Input for creating a deployment (DF-021). Organization/application/
 * environment ids are tenant-scoped by the caller (I-2); the action
 * re-verifies their coherence before inserting anything.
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
        public ?string $rollbackOfDeploymentId = null,
    ) {}
}
