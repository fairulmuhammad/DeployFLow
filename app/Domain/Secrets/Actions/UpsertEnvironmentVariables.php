<?php

declare(strict_types=1);

namespace App\Domain\Secrets\Actions;

use App\Application\DTOs\Secrets\UpsertEnvironmentVariableData;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Environments\Models\Environment;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Secrets\Models\EnvironmentVariable;
use App\Domain\Secrets\ValueObjects\EnvironmentVariableKey;
use App\Infrastructure\Audit\AuditRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Upsert a batch of variables inside one transaction.
 *
 * Writes are audited by key only; values never enter audit metadata, logs, or
 * the response (I-4, docs/SECURITY.md §5).
 */
final class UpsertEnvironmentVariables
{
    public function __construct(
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * @param  array<int, UpsertEnvironmentVariableData>  $variables
     */
    public function execute(
        Environment $environment,
        array $variables,
        ?User $actor,
        ?Request $request = null,
    ): void {
        /** @var Organization $organization */
        $organization = $environment->organization()->firstOrFail();

        DB::transaction(function () use ($environment, $variables, $actor, $request, $organization): void {
            // Serialize writes per environment so two concurrent upserts cannot
            // race the (environment_id, key) unique index.
            Environment::query()
                ->whereKey($environment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            /** @var array<string, true> $seen */
            $seen = [];

            foreach ($variables as $index => $variable) {
                $key = EnvironmentVariableKey::validate($variable->key, "variables.$index.key");

                if (isset($seen[$key])) {
                    throw ValidationException::withMessages([
                        "variables.$index.key" => ['The key appears more than once in this request.'],
                    ]);
                }

                $seen[$key] = true;

                $existing = EnvironmentVariable::query()
                    ->where('environment_id', $environment->getKey())
                    ->where('key', $key)
                    ->first();

                if ($existing === null) {
                    $created = EnvironmentVariable::query()->create([
                        'organization_id' => $environment->organization_id,
                        'environment_id' => $environment->getKey(),
                        'key' => $key,
                        'encrypted_value' => $variable->value,
                        'is_secret' => $variable->isSecret,
                    ]);

                    $this->audit->record(
                        organization: $organization,
                        actor: $actor,
                        action: AuditAction::EnvironmentVariableCreated,
                        resourceType: 'environment_variable',
                        resourceId: (string) $created->getKey(),
                        metadata: ['key' => $key, 'is_secret' => $variable->isSecret],
                        request: $request,
                    );

                    continue;
                }

                if ($existing->plainValue() === $variable->value && $existing->is_secret === $variable->isSecret) {
                    continue;
                }

                $existing->fill([
                    'encrypted_value' => $variable->value,
                    'is_secret' => $variable->isSecret,
                ])->save();

                $this->audit->record(
                    organization: $organization,
                    actor: $actor,
                    action: AuditAction::EnvironmentVariableUpdated,
                    resourceType: 'environment_variable',
                    resourceId: (string) $existing->getKey(),
                    metadata: ['key' => $key, 'is_secret' => $variable->isSecret],
                    request: $request,
                );
            }
        });
    }
}
