<?php

declare(strict_types=1);

namespace App\Domain\Environments\Actions;

use App\Application\DTOs\Environments\CreateEnvironmentData;
use App\Domain\Applications\Exceptions\ApplicationArchived;
use App\Domain\Applications\Models\Application;
use App\Domain\Applications\ValueObjects\HealthCheckPath;
use App\Domain\Environments\Enums\DeploymentStrategy;
use App\Domain\Environments\Enums\EnvironmentStatus;
use App\Domain\Environments\Models\Environment;
use App\Domain\Environments\ValueObjects\EnvironmentBranch;
use App\Domain\Environments\ValueObjects\EnvironmentName;
use App\Domain\Environments\ValueObjects\PublicHost;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * Create an environment for an application.
 *
 * `deployment_strategy` is not caller-controlled in v1; it is always
 * `blue_green` (docs/DATA-MODEL.md §6).
 */
final class CreateEnvironment
{
    public function execute(Application $application, CreateEnvironmentData $data): Environment
    {
        if ($application->isArchived()) {
            throw new ApplicationArchived;
        }

        $name = EnvironmentName::validate($data->name);
        $branch = EnvironmentBranch::validate($data->branch);

        if ($this->nameExists($application, $name)) {
            throw ValidationException::withMessages([
                'name' => ['The name has already been taken for this application.'],
            ]);
        }

        $publicHost = $this->publicHost($application, $name, $data->publicHost);

        $healthCheckPath = $data->healthCheckPath === null || trim($data->healthCheckPath) === ''
            ? null
            : HealthCheckPath::validate($data->healthCheckPath);

        try {
            return Environment::query()->create([
                'organization_id' => $application->organization_id,
                'application_id' => $application->getKey(),
                'name' => $name,
                'branch' => $branch,
                'is_auto_deploy' => $data->isAutoDeploy,
                'status' => EnvironmentStatus::Active,
                'deployment_strategy' => DeploymentStrategy::BlueGreen,
                'health_check_path' => $healthCheckPath,
                'health_check_port' => $data->healthCheckPort,
                'public_host' => $publicHost,
            ]);
        } catch (QueryException $exception) {
            throw $this->mapUniqueViolation($exception);
        }
    }

    private function publicHost(Application $application, string $name, ?string $requested): string
    {
        $host = $requested === null || trim($requested) === ''
            ? PublicHost::suggest($application, $name)
            : PublicHost::validate($requested);

        if (Environment::query()->where('public_host', $host)->exists()) {
            throw ValidationException::withMessages([
                'public_host' => ['The public host has already been taken.'],
            ]);
        }

        return $host;
    }

    private function nameExists(Application $application, string $name): bool
    {
        return Environment::query()
            ->where('application_id', $application->getKey())
            ->where('name', $name)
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
