<?php

declare(strict_types=1);

use App\Domain\Applications\Exceptions\ApplicationArchived;
use App\Domain\Applications\Models\Application;
use App\Domain\Environments\Actions\EnvironmentDeploymentGate;
use App\Domain\Environments\Enums\EnvironmentStatus;
use App\Domain\Environments\Exceptions\EnvironmentDisabled;
use App\Domain\Environments\Models\Environment;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/**
 * @return array{0: User, 1: Organization, 2: Application}
 */
function environmentContext(string $role = 'owner', string $slug = 'acme'): array
{
    $user = User::factory()->create();

    $organization = Organization::factory()
        ->ownedBy($user)
        ->slug($slug)
        ->create();

    if ($role !== 'owner') {
        app(TenantContext::class)->for($organization->getKey());

        $organization->members()
            ->where('user_id', $user->getKey())
            ->update(['role' => $role]);

        app(TenantContext::class)->clear();
    }

    $installation = GitHubInstallation::query()->create([
        'organization_id' => $organization->getKey(),
        'installation_id' => 5151,
        'account_login' => 'acme-org',
        'account_type' => 'Organization',
        'status' => 'active',
    ]);

    $repository = Repository::query()->create([
        'organization_id' => $organization->getKey(),
        'github_installation_id' => $installation->getKey(),
        'external_id' => 9101,
        'full_name' => 'acme/api',
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ]);

    useTenant($organization);

    /** @var Application $application */
    $application = Application::query()->create([
        'organization_id' => $organization->getKey(),
        'repository_id' => $repository->getKey(),
        'name' => 'Acme API',
        'slug' => 'acme-api',
        'build_configuration' => ['dockerfile_path' => 'Dockerfile', 'context' => '.', 'container_port' => 8080],
        'health_check_path' => '/health',
        'created_by' => $user->getKey(),
    ]);

    return [$user, $organization, $application];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function validEnvironmentPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'staging',
        'branch' => 'main',
        'is_auto_deploy' => false,
    ], $overrides);
}

it('lists environments for organization members with safe metadata', function (): void {
    [$owner, $organization, $application] = environmentContext();

    Environment::query()->create([
        'organization_id' => $organization->getKey(),
        'application_id' => $application->getKey(),
        'name' => 'staging',
        'branch' => 'main',
        'is_auto_deploy' => true,
        'status' => EnvironmentStatus::Active,
        'public_host' => 'staging.acme-api.apps.deployflow.test',
    ]);

    $this->actingAs($owner)
        ->get(route('environments.index', ['application' => $application->getKey()]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Environments/Index')
            ->where('can_manage', true)
            ->has('environments', 1)
            ->where('environments.0.name', 'staging')
            ->where('environments.0.branch', 'main')
            ->where('environments.0.deployment_strategy', 'blue_green')
            ->where('environments.0.status', 'active')
            ->where('environments.0.public_host', 'staging.acme-api.apps.deployflow.test')
            ->etc());
});

it('creates an environment with derived host + fixed strategy', function (): void {
    [$owner, $organization, $application] = environmentContext();

    $this->actingAs($owner)
        ->postJson(route('environments.store', ['application' => $application->getKey()]), validEnvironmentPayload())
        ->assertRedirect();

    $environment = Environment::query()->sole();

    expect($environment->application_id)->toBe($application->getKey());
    expect($environment->organization_id)->toBe($organization->getKey());
    expect($environment->name)->toBe('staging');
    expect($environment->branch)->toBe('main');
    expect($environment->is_auto_deploy)->toBeFalse();
    expect($environment->status)->toBe(EnvironmentStatus::Active);
    expect($environment->deployment_strategy->value)->toBe('blue_green');
    expect($environment->public_host)->toBe('staging.acme-api.apps.deployflow.test');
});

it('rejects a duplicate environment name per application', function (): void {
    [$owner, , $application] = environmentContext();

    $this->actingAs($owner)
        ->postJson(route('environments.store', ['application' => $application->getKey()]), validEnvironmentPayload())
        ->assertRedirect();

    $this->actingAs($owner)
        ->postJson(route('environments.store', ['application' => $application->getKey()]), validEnvironmentPayload())
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonPath('error.details.name.0', fn (string $message): bool => str_contains($message, 'already'));

    expect(Environment::query()->count())->toBe(1);
});

it('rejects duplicate and out-of-domain public hosts', function (): void {
    [$owner, , $application] = environmentContext();

    $this->actingAs($owner)
        ->postJson(
            route('environments.store', ['application' => $application->getKey()]),
            validEnvironmentPayload(['name' => 'staging', 'public_host' => 'api.acme-api.apps.deployflow.test']),
        )
        ->assertRedirect();

    $this->actingAs($owner)
        ->postJson(
            route('environments.store', ['application' => $application->getKey()]),
            validEnvironmentPayload(['name' => 'production', 'public_host' => 'api.acme-api.apps.deployflow.test']),
        )
        ->assertUnprocessable()
        ->assertJsonPath('error.details.public_host.0', fn (string $message): bool => str_contains($message, 'already'));

    expect(Environment::query()->count())->toBe(1);
});

it('rejects invalid environment fields', function (array $mutation): void {
    [$owner, , $application] = environmentContext();

    $this->actingAs($owner)
        ->postJson(
            route('environments.store', ['application' => $application->getKey()]),
            array_merge(validEnvironmentPayload(), $mutation),
        )
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
})->with([
    'empty name' => [['name' => '']],
    'uppercase name' => [['name' => 'Staging']],
    'name with underscore' => [['name' => 'pre_prod']],
    'name too long' => [['name' => 'st'.str_repeat('a', 40)]],
    'empty branch' => [['branch' => '']],
    'branch with spaces' => [['branch' => 'feature branch']],
    'branch with traversal' => [['branch' => 'main..evil']],
    'branch ending in lock' => [['branch' => 'main.lock']],
    'branch starting with slash' => [['branch' => '/main']],
    'branch with refs/heads prefix' => [['branch' => 'refs/heads/main']],
    'branch with refs/tags prefix' => [['branch' => 'refs/tags/v1']],
    'host outside base domain' => [['public_host' => 'api.example.com']],
    'host equals base domain' => [['public_host' => 'apps.deployflow.test']],
    'host with uppercase' => [['public_host' => 'API.acme-api.apps.deployflow.test']],
    'host with underscore' => [['public_host' => 'api_x.acme-api.apps.deployflow.test']],
    'invalid health check path' => [['health_check_path' => 'health']],
    'invalid health check port' => [['health_check_port' => 0]],
    'health check port too high' => [['health_check_port' => 65536]],
    'status cannot be set on create' => [['status' => 'disabled']],
    'unknown deployment strategy' => [['deployment_strategy' => 'rolling']],
]);

it('updates an environment and can disable it', function (): void {
    [$owner, $organization, $application] = environmentContext();

    Environment::query()->create([
        'organization_id' => $organization->getKey(),
        'application_id' => $application->getKey(),
        'name' => 'staging',
        'branch' => 'main',
        'status' => EnvironmentStatus::Active,
        'public_host' => 'staging.acme-api.apps.deployflow.test',
    ]);

    $environment = Environment::query()->sole();

    $this->actingAs($owner)
        ->patchJson(route('environments.update', ['environment' => $environment->getKey()]), [
            'branch' => 'release',
            'is_auto_deploy' => true,
            'status' => 'disabled',
        ])
        ->assertRedirect();

    $environment->refresh();

    expect($environment->branch)->toBe('release');
    expect($environment->is_auto_deploy)->toBeTrue();
    expect($environment->status)->toBe(EnvironmentStatus::Disabled);
    expect($environment->public_host)->toBe('staging.acme-api.apps.deployflow.test');
    expect($environment->deployment_strategy->value)->toBe('blue_green');
});

it('rejects renaming to an existing environment name', function (): void {
    [$owner, $organization, $application] = environmentContext();

    foreach (['staging', 'production'] as $name) {
        Environment::query()->create([
            'organization_id' => $organization->getKey(),
            'application_id' => $application->getKey(),
            'name' => $name,
            'branch' => 'main',
            'status' => EnvironmentStatus::Active,
        ]);
    }

    $production = Environment::query()->where('name', 'production')->sole();

    $this->actingAs($owner)
        ->patchJson(route('environments.update', ['environment' => $production->getKey()]), ['name' => 'staging'])
        ->assertUnprocessable()
        ->assertJsonPath('error.details.name.0', fn (string $message): bool => str_contains($message, 'already'));
});

it('shows an environment with update permission for managers', function (): void {
    [$owner, $organization, $application] = environmentContext();

    Environment::query()->create([
        'organization_id' => $organization->getKey(),
        'application_id' => $application->getKey(),
        'name' => 'staging',
        'branch' => 'main',
        'status' => EnvironmentStatus::Disabled,
        'public_host' => 'staging.acme-api.apps.deployflow.test',
    ]);

    $environment = Environment::query()->sole();

    $this->actingAs($owner)
        ->get(route('environments.show', ['environment' => $environment->getKey()]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Environments/Show')
            ->where('environment.name', 'staging')
            ->where('environment.is_disabled', true)
            ->where('application.id', $application->getKey())
            ->where('can_update', true)
            ->etc());
});

it('enforces environment roles', function (string $role, int $expectedStatus): void {
    [$user, , $application] = environmentContext($role);

    $this->actingAs($user)
        ->postJson(route('environments.store', ['application' => $application->getKey()]), validEnvironmentPayload())
        ->assertStatus($expectedStatus);
})->with([
    'owner' => ['owner', 302],
    'admin' => ['admin', 302],
    'developer' => ['developer', 302],
    'viewer' => ['viewer', 403],
]);

it('returns 404 for environments and applications outside the tenant', function (): void {
    [$owner] = environmentContext();

    $foreignUser = User::factory()->create();
    $foreignOrganization = Organization::factory()->ownedBy($foreignUser)->slug('foreign')->create();

    app(TenantContext::class)->for($foreignOrganization->getKey());

    $foreignInstallation = GitHubInstallation::query()->create([
        'organization_id' => $foreignOrganization->getKey(),
        'installation_id' => 6161,
        'account_login' => 'foreign',
        'account_type' => 'Organization',
        'status' => 'active',
    ]);

    $foreignRepository = Repository::query()->create([
        'organization_id' => $foreignOrganization->getKey(),
        'github_installation_id' => $foreignInstallation->getKey(),
        'external_id' => 9102,
        'full_name' => 'foreign/api',
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ]);

    $foreignApplication = Application::query()->create([
        'organization_id' => $foreignOrganization->getKey(),
        'repository_id' => $foreignRepository->getKey(),
        'name' => 'Foreign API',
        'slug' => 'foreign-api',
        'build_configuration' => [],
        'health_check_path' => '/health',
        'created_by' => $foreignUser->getKey(),
    ]);

    $foreignEnvironment = Environment::query()->create([
        'organization_id' => $foreignOrganization->getKey(),
        'application_id' => $foreignApplication->getKey(),
        'name' => 'staging',
        'branch' => 'main',
        'status' => EnvironmentStatus::Active,
    ]);

    app(TenantContext::class)->clear();

    $this->actingAs($owner)
        ->get(route('environments.index', ['application' => $foreignApplication->getKey()]))
        ->assertNotFound();

    $this->actingAs($owner)
        ->get(route('environments.show', ['environment' => $foreignEnvironment->getKey()]))
        ->assertNotFound();

    $this->actingAs($owner)
        ->patchJson(route('environments.update', ['environment' => $foreignEnvironment->getKey()]), ['branch' => 'evil'])
        ->assertNotFound();

    $this->actingAs($owner)
        ->postJson(route('environments.store', ['application' => $foreignApplication->getKey()]), validEnvironmentPayload())
        ->assertNotFound();
});

it('blocks environment creation on archived applications', function (): void {
    [$owner, , $application] = environmentContext();

    $application->update(['archived_at' => now()]);

    $this->actingAs($owner)
        ->postJson(route('environments.store', ['application' => $application->getKey()]), validEnvironmentPayload())
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'APPLICATION_ARCHIVED');

    expect(Environment::query()->count())->toBe(0);
});

it('raises ENVIRONMENT_DISABLED from the deployment gate when disabled', function (): void {
    [, $organization, $application] = environmentContext();

    Environment::query()->create([
        'organization_id' => $organization->getKey(),
        'application_id' => $application->getKey(),
        'name' => 'staging',
        'branch' => 'main',
        'status' => EnvironmentStatus::Disabled,
    ]);

    $environment = Environment::query()->sole();

    expect(fn () => app(EnvironmentDeploymentGate::class)->assertCanCreateWork($environment))
        ->toThrow(EnvironmentDisabled::class);

    expect(EnvironmentDisabled::FAILURE_CODE)->toBe('ENVIRONMENT_DISABLED');
});

it('checks application availability before environment status in the gate', function (): void {
    [, $organization, $application] = environmentContext();

    Environment::query()->create([
        'organization_id' => $organization->getKey(),
        'application_id' => $application->getKey(),
        'name' => 'staging',
        'branch' => 'main',
        'status' => EnvironmentStatus::Disabled,
    ]);

    $environment = Environment::query()->sole();
    $application->update(['archived_at' => now()]);

    expect(fn () => app(EnvironmentDeploymentGate::class)->assertCanCreateWork($environment))
        ->toThrow(ApplicationArchived::class);
});

it('allows the deployment gate on an active environment', function (): void {
    [, $organization, $application] = environmentContext();

    Environment::query()->create([
        'organization_id' => $organization->getKey(),
        'application_id' => $application->getKey(),
        'name' => 'staging',
        'branch' => 'main',
        'status' => EnvironmentStatus::Active,
    ]);

    $environment = Environment::query()->sole();

    expect(fn () => app(EnvironmentDeploymentGate::class)->assertCanCreateWork($environment))
        ->not->toThrow(EnvironmentDisabled::class);
});
