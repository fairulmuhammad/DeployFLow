<?php

declare(strict_types=1);

namespace App\Domain\Secrets\Actions;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Environments\Models\Environment;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Secrets\Models\EnvironmentVariable;
use App\Domain\Secrets\ValueObjects\EnvironmentVariableKey;
use App\Infrastructure\Audit\AuditRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Delete one variable. The audit entry records the key only, never the value.
 */
final class DeleteEnvironmentVariable
{
    public function __construct(
        private readonly AuditRecorder $audit,
    ) {}

    public function execute(
        Environment $environment,
        string $key,
        ?User $actor,
        ?Request $request = null,
    ): void {
        $key = EnvironmentVariableKey::validate($key);

        /** @var Organization $organization */
        $organization = $environment->organization()->firstOrFail();

        DB::transaction(function () use ($environment, $key, $actor, $request, $organization): void {
            // Take the same environment lock as the upsert so a delete cannot
            // commit between an upsert's read and write (which would leave an
            // audit row for an update that matched no rows).
            Environment::query()
                ->whereKey($environment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $variable = EnvironmentVariable::query()
                ->where('environment_id', $environment->getKey())
                ->where('key', $key)
                ->first();

            if ($variable === null) {
                abort(404);
            }

            $resourceId = (string) $variable->getKey();

            $variable->delete();

            $this->audit->record(
                organization: $organization,
                actor: $actor,
                action: AuditAction::EnvironmentVariableDeleted,
                resourceType: 'environment_variable',
                resourceId: $resourceId,
                metadata: ['key' => $key],
                request: $request,
            );
        });
    }
}
