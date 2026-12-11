<?php

declare(strict_types=1);

namespace App\Domain\Applications\Actions;

use App\Domain\Applications\Exceptions\ApplicationArchived;
use App\Domain\Applications\Models\Application;
use App\Domain\GitHub\Actions\RepositoryAvailability;
use App\Domain\GitHub\Models\Repository;

/**
 * Shared guard for any future/new-work caller before creating a deployment.
 *
 * `APPLICATION_ARCHIVED` + `REPOSITORY_UNAVAILABLE` are both checked; callers
 * still apply authorization, environment checks, and commit pinning separately.
 */
final class ApplicationDeploymentGate
{
    public function __construct(
        private readonly RepositoryAvailability $repositoryAvailability,
    ) {}

    public function assertCanCreateWork(Application $application): void
    {
        if ($application->isArchived()) {
            throw new ApplicationArchived;
        }

        /** @var Repository $repository */
        $repository = $application->repository()->firstOrFail();

        $this->repositoryAvailability->assertAvailable($repository);
    }
}
