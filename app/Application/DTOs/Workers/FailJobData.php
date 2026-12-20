<?php

declare(strict_types=1);

namespace App\Application\DTOs\Workers;

use App\Domain\Deployments\Enums\DeploymentStepName;

final readonly class FailJobData
{
    public function __construct(
        public string $leaseToken,
        public string $code,
        public string $message,
        public DeploymentStepName $step,
        public bool $retriable,
    ) {}
}
