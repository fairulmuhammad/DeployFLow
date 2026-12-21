<?php

declare(strict_types=1);

namespace App\Domain\Applications\Actions;

use App\Domain\Applications\Models\Application;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Identity\Models\User;
use App\Infrastructure\Audit\AuditRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Archive an application. Archived applications block new work; history is
 * retained and can be restored. Idempotent.
 */
final class ArchiveApplication
{
    public function __construct(
        private readonly AuditRecorder $audits,
    ) {}

    public function execute(Application $application, ?User $actor, ?Request $request = null): Application
    {
        if (! $application->isArchived()) {
            DB::transaction(function () use ($application, $actor, $request): void {
                $application->update(['archived_at' => now()]);

                $this->audits->record(
                    organization: $application->organization()->firstOrFail(),
                    actor: $actor,
                    action: AuditAction::ApplicationArchived,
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
