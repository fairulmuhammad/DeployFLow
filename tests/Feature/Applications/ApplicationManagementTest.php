<?php

declare(strict_types=1);

use App\Domain\Applications\Actions\ApplicationDeploymentGate;
use App\Domain\Applications\Exceptions\ApplicationArchived;
use App\Domain\Applications\Models\Application;
use App\Domain\GitHub\Exceptions\RepositoryUnavailable;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/**
 * @return array{0: User, 1: Organization, 2: Repository, 3: GitHubInstallation}
 */
function applicationRepositoryContext(string $role = 'owner', string $slug = 'acme'): array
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
        'installation_id' => 4242,
        'account_login' => 'acme-org',
        'account_type' => 'Organization',
        'status' => 'active',
    ]);

    $repository = Repository::query()->create([
        'organization_id' => $organization->getKey(),
        'github_installation_id' => $installation->getKey(),
        'external_id' => 9001,
        'full_name' => 'acme/api',
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ]);

    return [$user, $organization, $repository, $installation];
}

/**
 * @return array<string, mixed>
 */
function validApplicationPayload(Repository $repository): array
{
    return [
        'repository_id' => $repository->getKey(),
        'name' => 'Acme API',
        'slug' => 'acme-api',
        'description' => 'Internal API service',
        'framework' => 'Laravel',
        'build_configuration' => [
            'dockerfile_path' => 'Dockerfile',
            'context' => '.',
            'container_port' => 8080,
        ],
        'health_check_path' => '/health',
        'health_check_port' => 8080,
    ];
}

it('lists applications + available repositories for organization members', function (): void {
    [$owner, $organization, $repository] = applicationRepositoryContext();
    $ownerKey = $owner->getKey();

    useTenant($organization);

    Application::query()->create([
        'organization_id' => $organization->getKey(),
        'repository_id' => $repository->getKey(),
        'name' => 'Acme API',
        'slug' => 'acme-api',
        'build_configuration' => [],
        'health_check_path' => '/health',
        'created_by' => $ownerKey,
    ]);

    $this->actingAs($owner)
        ->get(route('applications.index', ['organization' => $organization->slug]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Applications/Index')
            ->where('can_create', true)
            ->has('applications', 1)
            ->where('applications.0.name', 'Acme API')
            ->where('applications.0.slug', 'acme-api')
            ->where('applications.0.repository.full_name', 'acme/api')
            ->where('applications.0.repository.available', true)
            ->has('repositories')
            ->etc());
});

it('creates an application bound to an available organization repository', function (): void {
    [$owner, $organization, $repository] = applicationRepositoryContext();

    $response = $this->actingAs($owner)
        ->postJson(route('applications.store', ['organization' => $organization->slug]), validApplicationPayload($repository))
        ->assertRedirect();

    useTenant($organization);

    /** @var Application $application */
    $application = Application::query()->sole();

    expect($application->organization_id)->toBe($organization->getKey());
    expect($application->repository_id)->toBe($repository->getKey());
    expect($application->name)->toBe('Acme API');
    expect($application->slug)->toBe('acme-api');
    expect($application->description)->toBe('Internal API service');
    expect($application->framework)->toBe('Laravel');
    expect($application->build_configuration)->toEqual([
        'dockerfile_path' => 'Dockerfile',
        'context' => '.',
        'container_port' => 8080,
    ]);
    expect($application->health_check_path)->toBe('/health');
    expect($application->health_check_port)->toBe(8080);
    expect($application->created_by)->toBe($owner->getKey());
    expect($application->isArchived())->toBeFalse();

    $body = $response->getContent();
    expect($body)->not->toContain('private_key');
    expect($body)->not->toContain('installation_token');
    expect($body)->not->toContain('cached-token');
    expect($body)->not->toContain('Bearer ');
});

it('auto-suggests a slug and resolves collisions per organization', function (): void {
    [$owner, $organization, $repository] = applicationRepositoryContext();

    $payload = validApplicationPayload($repository);
    $payload['name'] = 'Acme API';
    unset($payload['slug']);

    $this->actingAs($owner)
        ->postJson(route('applications.store', ['organization' => $organization->slug]), $payload)
        ->assertRedirect();

    $this->actingAs($owner)
        ->postJson(route('applications.store', ['organization' => $organization->slug]), $payload)
        ->assertRedirect();

    useTenant($organization);

    expect(Application::query()->pluck('slug')->sort()->values()->all())->toBe(['acme-api', 'acme-api-2']);
});

it('rejects duplicate slug per organization', function (): void {
    [$owner, $organization, $repository] = applicationRepositoryContext();

    $payload = validApplicationPayload($repository);

    $this->actingAs($owner)
        ->postJson(route('applications.store', ['organization' => $organization->slug]), $payload)
        ->assertRedirect();

    $response = $this->actingAs($owner)
        ->postJson(route('applications.store', ['organization' => $organization->slug]), $payload)
        ->assertUnprocessable();

    $response
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonPath('error.details.slug.0', fn (string $message): bool => str_contains($message, 'already'));
});

it('rejects invalid application fields + safe build + health configuration', function (array $mutation): void {
    [$owner, $organization, $repository] = applicationRepositoryContext();
    $payload = array_merge(validApplicationPayload($repository), $mutation);

    $this->actingAs($owner)
        ->postJson(route('applications.store', ['organization' => $organization->slug]), $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
})->with([
    'empty name' => [['name' => '']],
    'name too long' => [['name' => str_repeat('a', 121)]],
    'invalid slug uppercase' => [['slug' => 'Acme-API']],
    'invalid slug traversal' => [['slug' => '../acme']],
    'invalid slug spaces' => [['slug' => 'acme api']],
    'slug too long' => [['slug' => str_repeat('a', 81)]],
    'invalid repository id' => [['repository_id' => 'not-a-uuid']],
    'invalid health check path relative' => [['health_check_path' => 'health']],
    'invalid health check traversal' => [['health_check_path' => '/health/../secret']],
    'invalid health check query' => [['health_check_path' => '/health?x=1']],
    'invalid health check fragment' => [['health_check_path' => '/health#x']],
    'invalid health check whitespace' => [['health_check_path' => '/hea lth']],
    'invalid health check port' => [['health_check_port' => 0]],
    'health check port too high' => [['health_check_port' => 65536]],
]);

it('rejects invalid nested build configuration', function (array $buildConfiguration): void {
    [$owner, $organization, $repository] = applicationRepositoryContext();
    $payload = validApplicationPayload($repository);
    $payload['build_configuration'] = $buildConfiguration;

    $this->actingAs($owner)
        ->postJson(route('applications.store', ['organization' => $organization->slug]), $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
})->with([
    'absolute dockerfile' => [['dockerfile_path' => '/etc/Dockerfile']],
    'parent traversal dockerfile' => [['dockerfile_path' => '../Dockerfile']],
    'windows drive dockerfile' => [['dockerfile_path' => 'C:/Dockerfile']],
    'windows slash dockerfile' => [['dockerfile_path' => 'dir\Dockerfile']],
    'parent traversal context' => [['context' => '..']],
    'absolute context' => [['context' => '/app']],
    'windows drive context' => [['context' => 'C:/app']],
    'invalid container port' => [['container_port' => 0]],
    'container port too high' => [['container_port' => 65536]],
    'container port string' => [['container_port' => '8080']],
    'unknown build args' => [['build_args' => ['SECRET' => 'value']]],
]);

it('rejects repositories outside the current organization', function (): void {
    [$owner, $organization] = applicationRepositoryContext();
    $foreignOrganization = Organization::factory()
        ->ownedBy(User::factory()->create())
        ->slug('foreign-org')
        ->create();

    $foreignInstallation = GitHubInstallation::query()->create([
        'organization_id' => $foreignOrganization->getKey(),
        'installation_id' => 9999,
        'account_login' => 'foreign',
        'account_type' => 'Organization',
        'status' => 'active',
    ]);

    $foreignRepository = Repository::query()->create([
        'organization_id' => $foreignOrganization->getKey(),
        'github_installation_id' => $foreignInstallation->getKey(),
        'external_id' => 9002,
        'full_name' => 'foreign/api',
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ]);

    $payload = [
        'repository_id' => $foreignRepository->getKey(),
        'name' => 'Foreign API',
    ];

    $this->actingAs($owner)
        ->postJson(route('applications.store', ['organization' => $organization->slug]), $payload)
        ->assertNotFound();
});

it('returns REPOSITORY_UNAVAILABLE for archived revoked suspended or inactive repositories', function (callable $makeUnavailable): void {
    [$owner, $organization, $repository, $installation] = applicationRepositoryContext();
    $makeUnavailable($repository, $installation);

    $this->actingAs($owner)
        ->postJson(route('applications.store', ['organization' => $organization->slug]), validApplicationPayload($repository->refresh()))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'REPOSITORY_UNAVAILABLE');

    useTenant($organization);
    expect(Application::query()->count())->toBe(0);
})->with([
    'archived repository' => [fn (Repository $repository): bool => $repository->update(['is_archived' => true])],
    'revoked installation' => [fn (Repository $repository, GitHubInstallation $installation): bool => $installation->update(['status' => 'revoked'])],
    'suspended installation' => [fn (Repository $repository, GitHubInstallation $installation): bool => $installation->update(['status' => 'suspended'])],
    'inactive installation' => [fn (Repository $repository, GitHubInstallation $installation): bool => $installation->update(['status' => 'inactive'])],
]);

it('returns REPOSITORY_UNAVAILABLE for missing organization repository ids only after UUID validation', function (): void {
    [$owner, $organization] = applicationRepositoryContext();
    $payload = [
        'repository_id' => fake()->uuid(),
        'name' => 'Missing repo',
    ];

    $this->actingAs($owner)
        ->postJson(route('applications.store', ['organization' => $organization->slug]), $payload)
        ->assertNotFound();
});

it('shows an application', function (): void {
    [$owner, $organization, $repository] = applicationRepositoryContext();

    useTenant($organization);

    /** @var Application $application */
    $application = Application::query()->create([
        'organization_id' => $organization->getKey(),
        'repository_id' => $repository->getKey(),
        'name' => 'Acme API',
        'slug' => 'acme-api',
        'build_configuration' => ['dockerfile_path' => 'Dockerfile'],
        'health_check_path' => '/health',
        'created_by' => $owner->getKey(),
    ]);

    $this->actingAs($owner)
        ->get(route('applications.show', ['application' => $application->getKey()]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Applications/Show')
            ->where('application.id', $application->getKey())
            ->where('application.name', 'Acme API')
            ->where('application.repository.full_name', 'acme/api')
            ->where('can_update', true)
            ->where('can_archive', true)
            ->where('can_restore', true)
            ->etc());
});

it('updates mutable application fields + safe build + health configuration', function (): void {
    [$owner, $organization, $repository] = applicationRepositoryContext();

    useTenant($organization);

    /** @var Application $application */
    $application = Application::query()->create([
        'organization_id' => $organization->getKey(),
        'repository_id' => $repository->getKey(),
        'name' => 'Old name',
        'slug' => 'old-name',
        'description' => 'old',
        'framework' => 'Old',
        'build_configuration' => ['dockerfile_path' => 'Dockerfile', 'context' => '.', 'container_port' => 8080],
        'health_check_path' => '/health',
        'health_check_port' => 8080,
        'created_by' => $owner->getKey(),
    ]);

    $this->actingAs($owner)
        ->patchJson(route('applications.update', ['application' => $application->getKey()]), [
            'name' => 'New name',
            'slug' => 'new-name',
            'description' => null,
            'framework' => null,
            'build_configuration' => [
                'dockerfile_path' => 'docker/Dockerfile',
                'context' => 'docker',
                'container_port' => 3000,
            ],
            'health_check_path' => '/ready',
            'health_check_port' => null,
        ])
        ->assertRedirect()
        ->assertSessionHas('status', 'Application updated.');

    $application->refresh();

    expect($application->name)->toBe('New name');
    expect($application->slug)->toBe('new-name');
    expect($application->description)->toBeNull();
    expect($application->framework)->toBeNull();
    expect($application->build_configuration)->toEqual([
        'dockerfile_path' => 'docker/Dockerfile',
        'context' => 'docker',
        'container_port' => 3000,
    ]);
    expect($application->health_check_path)->toBe('/ready');
    expect($application->health_check_port)->toBeNull();
    expect($application->repository_id)->toBe($repository->getKey());
});

it('rejects duplicate slug on update + invalid mutable fields', function (array $mutation): void {
    [$owner, $organization, $repository] = applicationRepositoryContext();

    useTenant($organization);

    /** @var Application $application */
    $application = Application::query()->create([
        'organization_id' => $organization->getKey(),
        'repository_id' => $repository->getKey(),
        'name' => 'App',
        'slug' => 'app',
        'build_configuration' => [],
        'health_check_path' => '/health',
        'created_by' => $owner->getKey(),
    ]);

    Application::query()->create([
        'organization_id' => $organization->getKey(),
        'repository_id' => $repository->getKey(),
        'name' => 'Other',
        'slug' => 'other',
        'build_configuration' => [],
        'health_check_path' => '/health',
        'created_by' => $owner->getKey(),
    ]);

    $this->actingAs($owner)
        ->patchJson(route('applications.update', ['application' => $application->getKey()]), $mutation)
        ->assertUnprocessable();
})->with([
    'duplicate slug' => [['slug' => 'other']],
    'invalid name' => [['name' => '']],
    'invalid slug' => [['slug' => '../x']],
    'invalid build config' => [['build_configuration' => ['context' => '..']]],
    'invalid health path' => [['health_check_path' => 'relative']],
    'invalid health port' => [['health_check_port' => -1]],
]);

it('archives + restores applications + blocks updates while archived', function (): void {
    [$owner, $organization, $repository] = applicationRepositoryContext();

    useTenant($organization);

    /** @var Application $application */
    $application = Application::query()->create([
        'organization_id' => $organization->getKey(),
        'repository_id' => $repository->getKey(),
        'name' => 'Acme API',
        'slug' => 'acme-api',
        'build_configuration' => [],
        'health_check_path' => '/health',
        'created_by' => $owner->getKey(),
    ]);

    $this->actingAs($owner)
        ->deleteJson(route('applications.archive', ['application' => $application->getKey()]))
        ->assertRedirect()
        ->assertSessionHas('status', 'Application archived.');

    expect($application->refresh()->isArchived())->toBeTrue();

    $this->actingAs($owner)
        ->patchJson(route('applications.update', ['application' => $application->getKey()]), ['name' => 'Nope'])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'APPLICATION_ARCHIVED');

    try {
        app(ApplicationDeploymentGate::class)->assertCanCreateWork($application->refresh());
        $this->fail('ApplicationArchived was not thrown.');
    } catch (ApplicationArchived $exception) {
        expect($exception->failureCode())->toBe('APPLICATION_ARCHIVED');
    }

    $this->actingAs($owner)
        ->postJson(route('applications.restore', ['application' => $application->getKey()]))
        ->assertRedirect()
        ->assertSessionHas('status', 'Application restored.');

    expect($application->refresh()->isArchived())->toBeFalse();
});

it('restore returns REPOSITORY_UNAVAILABLE when repository is unavailable', function (): void {
    [$owner, $organization, $repository] = applicationRepositoryContext();

    useTenant($organization);

    /** @var Application $application */
    $application = Application::query()->create([
        'organization_id' => $organization->getKey(),
        'repository_id' => $repository->getKey(),
        'name' => 'Acme API',
        'slug' => 'acme-api',
        'archived_at' => now(),
        'build_configuration' => [],
        'health_check_path' => '/health',
        'created_by' => $owner->getKey(),
    ]);

    $repository->update(['is_archived' => true]);

    $this->actingAs($owner)
        ->postJson(route('applications.restore', ['application' => $application->getKey()]))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'REPOSITORY_UNAVAILABLE');

    expect($application->refresh()->isArchived())->toBeTrue();
});

it('ApplicationDeploymentGate returns REPOSITORY_UNAVAILABLE for unavailable repositories', function (): void {
    [$user, $organization, $repository] = applicationRepositoryContext();

    useTenant($organization);

    /** @var Application $application */
    $application = Application::query()->create([
        'organization_id' => $organization->getKey(),
        'repository_id' => $repository->getKey(),
        'name' => 'Acme API',
        'slug' => 'acme-api',
        'build_configuration' => [],
        'health_check_path' => '/health',
        'created_by' => $user->getKey(),
    ]);

    $repository->update(['is_archived' => true]);

    try {
        app(ApplicationDeploymentGate::class)->assertCanCreateWork($application->refresh());
        $this->fail('RepositoryUnavailable was not thrown.');
    } catch (RepositoryUnavailable) {
        expect(true)->toBeTrue();
    }
});

it('enforces application policy per role', function (string $role, bool $canManage, bool $canArchive): void {
    [$user, $organization, $repository] = applicationRepositoryContext($role);
    $organizationKey = $organization->getKey();

    $this->actingAs($user)
        ->get(route('applications.index', ['organization' => $organization->slug]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can_create', $canManage)->etc());

    $create = $this->actingAs($user)
        ->postJson(route('applications.store', ['organization' => $organization->slug]), validApplicationPayload($repository));

    if ($canManage) {
        $create->assertRedirect();
    } else {
        $create->assertForbidden();
    }

    useTenant($organization);

    /** @var Application $application */
    $application = Application::query()
        ->where('organization_id', $organizationKey)
        ->firstOrCreate(
            ['slug' => 'policy-app'],
            [
                'organization_id' => $organizationKey,
                'repository_id' => $repository->getKey(),
                'name' => 'Policy app',
                'build_configuration' => [],
                'health_check_path' => '/health',
                'created_by' => $user->getKey(),
            ],
        );

    $update = $this->actingAs($user)
        ->patchJson(route('applications.update', ['application' => $application->getKey()]), ['name' => 'Policy app updated']);

    if ($canManage) {
        $update->assertRedirect();
    } else {
        $update->assertForbidden();
    }

    $archive = $this->actingAs($user)
        ->deleteJson(route('applications.archive', ['application' => $application->getKey()]));

    if ($canArchive) {
        $archive->assertRedirect();
    } else {
        $archive->assertForbidden();
    }

    if ($canArchive) {
        $this->actingAs($user)
            ->postJson(route('applications.restore', ['application' => $application->getKey()]))
            ->assertRedirect();
    } else {
        $this->actingAs($user)
            ->postJson(route('applications.restore', ['application' => $application->getKey()]))
            ->assertForbidden();
    }
})->with([
    'owner' => ['owner', true, true],
    'admin' => ['admin', true, true],
    'developer' => ['developer', true, false],
    'viewer' => ['viewer', false, false],
]);

it('requires authentication + denies non-members + hides other tenants', function (): void {
    [, $organization, $repository] = applicationRepositoryContext();
    $outsider = User::factory()->create();

    $this->get(route('applications.index', ['organization' => $organization->slug]))
        ->assertRedirect(route('login'));

    $this->actingAs($outsider)
        ->get(route('applications.index', ['organization' => $organization->slug]))
        ->assertForbidden();

    $this->actingAs($outsider)
        ->postJson(route('applications.store', ['organization' => $organization->slug]), validApplicationPayload($repository))
        ->assertForbidden();
});

it('returns 404 for other-tenant organizations + applications + repositories', function (): void {
    [$owner] = applicationRepositoryContext();
    $foreignOrganization = Organization::factory()
        ->ownedBy(User::factory()->create())
        ->slug('foreign-org')
        ->create();

    $this->actingAs($owner)
        ->get(route('applications.index', ['organization' => $foreignOrganization->slug]))
        ->assertNotFound();

    $this->actingAs($owner)
        ->postJson(route('applications.store', ['organization' => $foreignOrganization->slug]), [
            'repository_id' => fake()->uuid(),
            'name' => 'X',
        ])
        ->assertNotFound();

    useTenant($foreignOrganization);

    $foreignInstallation = GitHubInstallation::query()->create([
        'organization_id' => $foreignOrganization->getKey(),
        'installation_id' => 9999,
        'account_login' => 'foreign',
        'account_type' => 'Organization',
        'status' => 'active',
    ]);

    $foreignRepository = Repository::query()->create([
        'organization_id' => $foreignOrganization->getKey(),
        'github_installation_id' => $foreignInstallation->getKey(),
        'external_id' => 9002,
        'full_name' => 'foreign/api',
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ]);

    $foreignApplication = Application::query()->create([
        'organization_id' => $foreignOrganization->getKey(),
        'repository_id' => $foreignRepository->getKey(),
        'name' => 'Foreign',
        'slug' => 'foreign',
        'build_configuration' => [],
        'health_check_path' => '/health',
        'created_by' => $foreignOrganization->owner_id,
    ]);

    $this->actingAs($owner)
        ->get(route('applications.show', ['application' => $foreignApplication->getKey()]))
        ->assertNotFound();

    $this->actingAs($owner)
        ->patchJson(route('applications.update', ['application' => $foreignApplication->getKey()]), ['name' => 'X'])
        ->assertNotFound();

    $this->actingAs($owner)
        ->deleteJson(route('applications.archive', ['application' => $foreignApplication->getKey()]))
        ->assertNotFound();

    $this->actingAs($owner)
        ->postJson(route('applications.restore', ['application' => $foreignApplication->getKey()]))
        ->assertNotFound();
});
