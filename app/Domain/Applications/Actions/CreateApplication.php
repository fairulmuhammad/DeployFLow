<?php

declare(strict_types=1);

namespace App\Domain\Applications\Actions;

use App\Application\DTOs\Applications\CreateApplicationData;
use App\Domain\Applications\Models\Application;
use App\Domain\Applications\ValueObjects\ApplicationBuildConfiguration;
use App\Domain\Applications\ValueObjects\HealthCheckPath;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\GitHub\Actions\RepositoryAvailability;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Infrastructure\Audit\AuditRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Create an organization-scoped application bound to an available repository.
 */
final class CreateApplication
{
    public function __construct(
        private readonly RepositoryAvailability $repositoryAvailability,
        private readonly AuditRecorder $audits,
    ) {}

    public function execute(Organization $organization, User $createdBy, CreateApplicationData $data, ?Request $request = null): Application
    {
        $name = trim($data->name);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['The name field is required.']]);
        }

        /** @var Repository|null $repository */
        $repository = Repository::query()
            ->whereKey($data->repositoryId)
            ->where('organization_id', $organization->getKey())
            ->first();

        if ($repository === null) {
            abort(404);
        }

        $this->repositoryAvailability->assertAvailable($repository);

        $requestedSlug = $data->slug === null ? null : trim($data->slug);

        if ($requestedSlug === '') {
            $requestedSlug = null;
        }

        $slug = $this->uniqueSlug(
            organization: $organization,
            name: $name,
            requestedSlug: $requestedSlug,
        );

        /** @var array<string, mixed> $buildConfiguration */
        $buildConfiguration = ApplicationBuildConfiguration::validate($data->buildConfiguration);
        $healthCheckPath = HealthCheckPath::validate($data->healthCheckPath);

        // DF-033 review: mutation + audit atomic in one transaction.
        return DB::transaction(function () use ($organization, $createdBy, $data, $repository, $name, $slug, $buildConfiguration, $healthCheckPath, $request): Application {
            $application = Application::query()->create([
                'organization_id' => $organization->getKey(),
                'repository_id' => $repository->getKey(),
                'name' => $name,
                'slug' => $slug,
                'description' => $data->description,
                'framework' => $data->framework,
                'build_configuration' => $buildConfiguration,
                'health_check_path' => $healthCheckPath,
                'health_check_port' => $data->healthCheckPort,
                'created_by' => $createdBy->getKey(),
            ]);

            $this->audits->record(
                organization: $organization,
                actor: $createdBy,
                action: AuditAction::ApplicationCreated,
                resourceType: 'application',
                resourceId: (string) $application->getKey(),
                metadata: ['slug' => $slug, 'repository_id' => (string) $repository->getKey()],
                request: $request,
            );

            return $application;
        });
    }

    private function uniqueSlug(Organization $organization, string $name, ?string $requestedSlug): string
    {
        $base = $requestedSlug ?? Str::slug($name);
        $base = trim($base, '-');

        if ($base === '') {
            $base = 'application';
        }

        $base = substr($base, 0, 80);

        if ($requestedSlug !== null) {
            $this->ensureSlugAvailable($organization, $base);

            return $base;
        }

        $candidate = $base;
        $suffix = 2;

        while ($this->slugExists($organization, $candidate)) {
            $ending = '-'.$suffix;
            $candidate = substr($base, 0, 80 - strlen($ending)).$ending;
            $suffix++;
        }

        return $candidate;
    }

    private function ensureSlugAvailable(Organization $organization, string $slug): void
    {
        if ($this->slugExists($organization, $slug)) {
            throw ValidationException::withMessages(['slug' => ['The slug has already been taken for this organization.']]);
        }
    }

    private function slugExists(Organization $organization, string $slug): bool
    {
        return Application::query()
            ->where('organization_id', $organization->getKey())
            ->where('slug', $slug)
            ->exists();
    }
}
