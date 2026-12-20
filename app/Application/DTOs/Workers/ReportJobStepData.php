<?php

declare(strict_types=1);

namespace App\Application\DTOs\Workers;

use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;

final readonly class ReportJobStepData
{
    /**
     * @param  array<string, mixed>|null  $metadata  null when the worker omitted metadata
     */
    public function __construct(
        public string $leaseToken,
        public DeploymentStepName $step,
        public DeploymentStepStatus $status,
        public int $attempt,
        public ?string $errorCode,
        public ?array $metadata,
    ) {}
}
