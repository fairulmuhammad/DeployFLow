<?php

declare(strict_types=1);

namespace App\Application\DTOs\GitHub;

/**
 * One candidate environment outcome for a push auto-deploy trigger
 * (DF-035): either a deployment was created (or replayed) or the
 * environment was skipped for a known deployment-gate reason.
 */
final readonly class PushDeploymentOutcome
{
    private function __construct(
        public string $applicationId,
        public string $environmentId,
        public ?string $deploymentId,
        public bool $replayed,
        public ?string $skipReason,
        public ?string $skipDetail,
    ) {}

    public static function deployed(
        string $applicationId,
        string $environmentId,
        string $deploymentId,
        bool $replayed,
    ): self {
        return new self($applicationId, $environmentId, $deploymentId, $replayed, null, null);
    }

    public static function skipped(
        string $applicationId,
        string $environmentId,
        string $reason,
        ?string $detail = null,
    ): self {
        return new self($applicationId, $environmentId, null, false, $reason, $detail);
    }

    public function isSkipped(): bool
    {
        return $this->skipReason !== null;
    }
}
