<?php

declare(strict_types=1);

namespace App\Domain\Applications\Actions;

use App\Domain\Applications\Models\Application;

/**
 * Archive an application. Archived applications block new work; history is
 * retained and can be restored. Idempotent.
 */
final class ArchiveApplication
{
    public function execute(Application $application): Application
    {
        if (! $application->isArchived()) {
            $application->update(['archived_at' => now()]);
        }

        return $application->refresh();
    }
}
