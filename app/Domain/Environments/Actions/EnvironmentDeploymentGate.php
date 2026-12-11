<?php

declare(strict_types=1);

namespace App\Domain\Environments\Actions;

use App\Domain\Applications\Actions\ApplicationDeploymentGate;
use App\Domain\Environments\Exceptions\EnvironmentDisabled;
use App\Domain\Environments\Models\Environment;

/**
 * Shared guard for any future deployment caller.
 *
 * Application checks run first (`APPLICATION_ARCHIVED`, `REPOSITORY_UNAVAILABLE`),
 * then the environment's own status (`ENVIRONMENT_DISABLED`).
 */
final class EnvironmentDeploymentGate
{
    public function __construct(
        private readonly ApplicationDeploymentGate $applications,
    ) {}

    public function assertCanCreateWork(Environment $environment): void
    {
        $application = $environment->application()->firstOrFail();

        $this->applications->assertCanCreateWork($application);

        if ($environment->isDisabled()) {
            throw new EnvironmentDisabled;
        }
    }
}
