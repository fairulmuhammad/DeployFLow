<?php

declare(strict_types=1);

namespace App\Domain\Applications\Actions;

use App\Domain\Applications\Models\Application;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\GitHub\Actions\RepositoryAvailability;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Infrastructure\Audit\AuditRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Restore an archived application only when its repository can create work.
 */
final class RestoreApplication
{
    public function __construct(
        private readonly RepositoryAvailability $repositoryAvailability,
        private readonly AuditRecorder $audits,
    ) {}

    public function execute(Application $application, ?User $actor, ?Request $request = null): Application
    {
        /** @var Repository $repository */
        $repository = $application->repository()->firstOrFail();

        $this->repositoryAvailability->assertAvailable($repository);

        if ($application->isArchived()) {
            DB::transaction(function () use ($application, $actor, $request): void {
                $application->update(['archived_at' => null]);

                $this->audits->record(
                    organization: $application->organization()->firstOrFail(),
                    actor: $actor,
                    action: AuditAction::ApplicationRestored,
                    resourceType: 'application',
                    resourceId: (string) $application->getKey(),
                    metadata: ['slug' => $application->slug],
                    request: $request,
                );
            });
        }

        return $application->refresh();
    }
}
