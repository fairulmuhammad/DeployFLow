<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentTrigger;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Environments\Models\Environment;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Deployment>
 */
class DeploymentFactory extends Factory
{
    /**
     * The model this factory builds.
     *
     * @var class-string<Deployment>
     */
    protected $model = Deployment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'triggered_by' => null,
            'trigger_type' => DeploymentTrigger::Manual,
            'source_event_id' => null,
            'rollback_of_deployment_id' => null,
            'commit_sha' => fake()->sha1(),
            'branch' => 'main',
            'image_uri' => null,
            'image_digest' => null,
            'status' => DeploymentStatus::Queued,
            'failure_code' => null,
            'failure_reason' => null,
            'idempotency_key' => null,
            'cancellation_requested_at' => null,
            'started_at' => null,
            'finished_at' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Deployment $deployment): void {
            $organization = Organization::query()->findOrFail($deployment->organization_id);
            $suffix = Str::lower(Str::random(8));

            // Tenant-scoped models below require an active tenant context.
            app(TenantContext::class)->for($organization->id);

            $installation = GitHubInstallation::query()->create([
                'organization_id' => $organization->id,
                'installation_id' => fake()->unique()->numberBetween(10000000, 99999999),
                'account_login' => 'acme-'.$suffix,
                'account_type' => 'Organization',
                'status' => 'active',
            ]);

            $repository = Repository::query()->create([
                'organization_id' => $organization->id,
                'github_installation_id' => $installation->id,
                'external_id' => fake()->unique()->numberBetween(10000000, 99999999),
                'full_name' => 'acme/app-'.$suffix,
                'default_branch' => 'main',
                'is_private' => true,
                'is_archived' => false,
            ]);

            $application = Application::query()->create([
                'organization_id' => $organization->id,
                'repository_id' => $repository->id,
                'name' => 'App '.$suffix,
                'slug' => 'app-'.$suffix,
                'build_configuration' => ['dockerfile_path' => 'Dockerfile', 'context' => '.', 'container_port' => 8080],
                'health_check_path' => '/health',
                'created_by' => $organization->owner_id,
            ]);

            $environment = Environment::query()->create([
                'organization_id' => $organization->id,
                'application_id' => $application->id,
                'name' => 'staging',
                'branch' => 'main',
                'public_host' => 'staging.app-'.$suffix.'.apps.deployflow.test',
            ]);

            $deployment->application_id = $application->id;
            $deployment->environment_id = $environment->id;

            app(TenantContext::class)->clear();
        });
    }
}
