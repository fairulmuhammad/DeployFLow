<?php

declare(strict_types=1);

namespace App\Application\DTOs\Deployments;

use App\Domain\Deployments\Models\Deployment;

/**
 * Outcome of CreateDeployment: the (possibly pre-existing) deployment
 * and whether this call was an idempotent replay of an earlier create
 * with the same (environment_id, Idempotency-Key) and commit_sha.
 */
final readonly class CreateDeploymentResult
{
    public function __construct(
        public Deployment $deployment,
        public bool $replayed = false,
    ) {}
}
