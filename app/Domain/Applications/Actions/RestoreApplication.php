<?php

declare(strict_types=1);

namespace App\Domain\Applications\Actions;

use App\Domain\Applications\Models\Application;
use App\Domain\GitHub\Actions\RepositoryAvailability;
use App\Domain\GitHub\Models\Repository;

/**
 * Restore an archived application only when its repository can create work.
 */
final class RestoreApplication
{
    public function __construct(
        private readonly RepositoryAvailability $repositoryAvailability,
    ) {}

    public function execute(Application $application): Application
    {
        /** @var Repository $repository */
        $repository = $application->repository()->firstOrFail();

        $this->repositoryAvailability->assertAvailable($repository);

        if ($application->isArchived()) {
            $application->update(['archived_at' => null]);
        }

        return $application->refresh();
    }
}
