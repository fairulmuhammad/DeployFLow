<?php

declare(strict_types=1);

namespace App\Domain\Applications\Actions;

use App\Application\DTOs\Applications\UpdateApplicationData;
use App\Domain\Applications\Exceptions\ApplicationArchived;
use App\Domain\Applications\Models\Application;
use App\Domain\Applications\ValueObjects\ApplicationBuildConfiguration;
use App\Domain\Applications\ValueObjects\HealthCheckPath;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Infrastructure\Audit\AuditRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Update mutable application metadata + build + health configuration.
 */
final class UpdateApplication
{
    public function __construct(
        private readonly AuditRecorder $audits,
    ) {}

    public function execute(Application $application, UpdateApplicationData $data, ?User $actor, ?Request $request = null): Application
    {
        if ($application->isArchived()) {
            throw new ApplicationArchived;
        }

        $name = trim($data->name);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['The name field is required.']]);
        }

        $slug = trim($data->slug);

        if ($slug === '') {
            throw ValidationException::withMessages(['slug' => ['The slug field is required.']]);
        }

        /** @var Organization $organization */
        $organization = $application->organization()->firstOrFail();

        if (
            Application::query()
                ->where('organization_id', $organization->getKey())
                ->where('slug', $slug)
                ->whereKeyNot($application->getKey())
                ->exists()
        ) {
            throw ValidationException::withMessages(['slug' => ['The slug has already been taken for this organization.']]);
        }

        /** @var array<string, mixed> $buildConfiguration */
        $buildConfiguration = ApplicationBuildConfiguration::validate($data->buildConfiguration);
        $healthCheckPath = HealthCheckPath::validate($data->healthCheckPath);

        DB::transaction(function () use ($application, $organization, $actor, $request, $name, $slug, $data, $buildConfiguration, $healthCheckPath): void {
            $application->update([
                'name' => $name,
                'slug' => $slug,
                'description' => $data->description,
                'framework' => $data->framework,
                'build_configuration' => $buildConfiguration,
                'health_check_path' => $healthCheckPath,
                'health_check_port' => $data->healthCheckPort,
            ]);

            // DF-033 review: mutation + audit are atomic; actor is
            // required-positional (null = system) so no caller can
            // silently skip the audit row.
            $this->audits->record(
                organization: $organization,
                actor: $actor,
                action: AuditAction::ApplicationUpdated,
                resourceType: 'application',
                resourceId: (string) $application->getKey(),
                metadata: ['slug' => $slug],
                request: $request,
            );
        });

        return $application->refresh();
    }
}
