<?php

declare(strict_types=1);

namespace App\Domain\Environments\Actions;

use App\Application\DTOs\Environments\UpdateEnvironmentData;
use App\Domain\Applications\ValueObjects\HealthCheckPath;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Environments\Enums\EnvironmentStatus;
use App\Domain\Environments\Models\Environment;
use App\Domain\Environments\ValueObjects\EnvironmentBranch;
use App\Domain\Environments\ValueObjects\EnvironmentName;
use App\Domain\Environments\ValueObjects\PublicHost;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Infrastructure\Audit\AuditRecorder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Update mutable environment configuration.
 *
 * The deployment strategy stays fixed and `public_host` is kept when the
 * caller omits it or sends an empty value.
 */
final class UpdateEnvironment
{
    public function __construct(
        private readonly AuditRecorder $audits,
    ) {}

    public function execute(Environment $environment, UpdateEnvironmentData $data, ?User $actor, ?Request $request = null): Environment
    {
        $name = EnvironmentName::validate($data->name);
        $branch = EnvironmentBranch::validate($data->branch);

        if ($this->nameExists($environment, $name)) {
            throw ValidationException::withMessages([
                'name' => ['The name has already been taken for this application.'],
            ]);
        }

        $publicHost = $this->publicHost($environment, $data->publicHost);

        $healthCheckPath = $data->healthCheckPath === null || trim($data->healthCheckPath) === ''
            ? null
            : HealthCheckPath::validate($data->healthCheckPath);

        if ($data->status !== EnvironmentStatus::Active->value && $data->status !== EnvironmentStatus::Disabled->value) {
            throw ValidationException::withMessages(['status' => ['The status must be active or disabled.']]);
        }

        DB::transaction(function () use ($environment, $actor, $request, $name, $branch, $data, $healthCheckPath, $publicHost): void {
            try {
                $environment->update([
                    'name' => $name,
                    'branch' => $branch,
                    'is_auto_deploy' => $data->isAutoDeploy,
                    'status' => $data->status,
                    'health_check_path' => $healthCheckPath,
                    'health_check_port' => $data->healthCheckPort,
                    'public_host' => $publicHost,
                ]);
            } catch (QueryException $exception) {
                throw $this->mapUniqueViolation($exception);
            }

            $this->audits->record(
                organization: Organization::query()->findOrFail($environment->organization_id),
                actor: $actor,
                action: AuditAction::EnvironmentUpdated,
                resourceType: 'environment',
                resourceId: (string) $environment->getKey(),
                metadata: [
                    'name' => $name,
                    'branch' => $branch,
                    'status' => $data->status,
                    'public_host' => $publicHost,
                ],
                request: $request,
            );
        });

        return $environment->refresh();
    }

    private function publicHost(Environment $environment, ?string $requested): ?string
    {
        if ($requested === null || trim($requested) === '') {
            return $environment->public_host;
        }

        $host = PublicHost::validate($requested);

        if (
            Environment::query()
                ->where('public_host', $host)
                ->whereKeyNot($environment->getKey())
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'public_host' => ['The public host has already been taken.'],
            ]);
        }

        return $host;
    }

    private function nameExists(Environment $environment, string $name): bool
    {
        return Environment::query()
            ->where('application_id', $environment->application_id)
            ->where('name', $name)
            ->whereKeyNot($environment->getKey())
            ->exists();
    }

    private function mapUniqueViolation(QueryException $exception): QueryException|ValidationException
    {
        $errorInfo = $exception->errorInfo;
        $sqlState = is_array($errorInfo) ? (string) ($errorInfo[0] ?? '') : '';
        $detail = is_array($errorInfo) ? (string) ($errorInfo[2] ?? '') : '';

        if (in_array($sqlState, ['23505', '23000'], true)) {
            if (str_contains($detail, 'public_host')) {
                return ValidationException::withMessages([
                    'public_host' => ['The public host has already been taken.'],
                ]);
            }

            if (str_contains($detail, 'name')) {
                return ValidationException::withMessages([
                    'name' => ['The name has already been taken for this application.'],
                ]);
            }
        }

        return $exception;
    }
}
