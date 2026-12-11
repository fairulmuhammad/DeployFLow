<?php

declare(strict_types=1);

use App\Domain\GitHub\Actions\RepositoryAvailability;
use App\Domain\GitHub\Exceptions\RepositoryUnavailable;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use App\Infrastructure\GitHub\GitHubAppClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeGitHubAppClient;

uses(RefreshDatabase::class);

/**
 * @return array{0: User, 1: Organization, 2: GitHubInstallation, 3: FakeGitHubAppClient}
 */
function repositoryContext(string $role = 'owner', string $slug = 'acme'): array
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

    Repository::query()->create([
        'organization_id' => $organization->getKey(),
        'github_installation_id' => $installation->getKey(),
        'external_id' => 9001,
        'full_name' => 'acme/api',
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ]);

    $client = new FakeGitHubAppClient;
    app()->instance(GitHubAppClient::class, $client);

    return [$user, $organization, $installation, $client];
}

it('lists tenant repositories with availability and safe metadata', function (): void {
    [$owner, $organization] = repositoryContext();

    $this->actingAs($owner)
        ->get(route('repositories.index', ['organization' => $organization->slug]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Repositories/Index')
            ->where('organization.slug', $organization->slug)
            ->where('can_sync', true)
            ->has('repositories', 1)
            ->where('repositories.0.full_name', 'acme/api')
            ->where('repositories.0.external_id', 9001)
            ->where('repositories.0.default_branch', 'main')
            ->where('repositories.0.installation_status', 'active')
            ->where('repositories.0.available', true)
            ->where('repositories.0.failure_code', null)
            ->etc());
});

it('marks archived repositories unavailable with REPOSITORY_UNAVAILABLE', function (): void {
    [$owner, $organization] = repositoryContext();

    useTenant($organization);
    Repository::query()->where('external_id', 9001)->update(['is_archived' => true]);

    $this->actingAs($owner)
        ->get(route('repositories.index', ['organization' => $organization->slug]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('repositories.0.is_archived', true)
            ->where('repositories.0.available', false)
            ->where('repositories.0.failure_code', 'REPOSITORY_UNAVAILABLE')
            ->where('repositories.0.unavailable_reason', 'archived')
            ->etc());
});

it('marks revoked and suspended installations unavailable', function (string $status, string $reason): void {
    [$owner, $organization, $installation] = repositoryContext();

    $installation->update(['status' => $status]);

    $this->actingAs($owner)
        ->get(route('repositories.index', ['organization' => $organization->slug]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('repositories.0.installation_status', $status)
            ->where('repositories.0.available', false)
            ->where('repositories.0.failure_code', 'REPOSITORY_UNAVAILABLE')
            ->where('repositories.0.unavailable_reason', $reason)
            ->etc());
})->with([
    'revoked' => ['revoked', 'revoked'],
    'suspended' => ['suspended', 'suspended'],
]);

it('syncs repository metadata by numeric id, safe rename, and invalidates caches', function (): void {
    [$owner, $organization, $installation, $client] = repositoryContext();

    $client->withRepositories(4242, [[
        'external_id' => 9001,
        'full_name' => 'acme/renamed-api',
        'default_branch' => 'trunk',
        'is_private' => false,
        'is_archived' => true,
    ]]);

    Cache::put('github_installation_token_4242', 'cached-token', 300);
    Cache::put('github_installation_4242_repositories', [['id' => 9001]], 300);

    $this->actingAs($owner)
        ->post(route('repositories.sync', ['organization' => $organization->slug]))
        ->assertRedirect()
        ->assertSessionHas('status', 'Repositories synced.');

    useTenant($organization);

    /** @var Repository $repository */
    $repository = Repository::query()->where('github_installation_id', $installation->getKey())->sole();

    expect($repository->external_id)->toBe(9001);
    expect($repository->full_name)->toBe('acme/renamed-api');
    expect($repository->default_branch)->toBe('trunk');
    expect($repository->is_private)->toBeFalse();
    expect($repository->is_archived)->toBeTrue();
    expect(Repository::query()->count())->toBe(1);
    expect($client->listRepositoriesCalls)->toBe([4242]);
    expect(Cache::has('github_installation_token_4242'))->toBeFalse();
    expect(Cache::has('github_installation_4242_repositories'))->toBeFalse();
});

it('syncs only repositories matching numeric ids, not matching names', function (): void {
    [$owner, $organization, $installation, $client] = repositoryContext();

    $client->withRepositories(4242, [[
        'external_id' => 9002,
        'full_name' => 'acme/api',
        'default_branch' => 'trunk',
        'is_private' => false,
        'is_archived' => false,
    ]]);

    $this->actingAs($owner)
        ->post(route('repositories.sync', ['organization' => $organization->slug]))
        ->assertRedirect();

    useTenant($organization);

    expect(Repository::query()->where('github_installation_id', $installation->getKey())->count())->toBe(2);
    expect(Repository::query()->where('external_id', 9001)->value('full_name'))->toBe('acme/api');
    expect(Repository::query()->where('external_id', 9002)->value('full_name'))->toBe('acme/api');
});

it('does not call GitHub sync for revoked or suspended installations but invalidates cache', function (string $status): void {
    [$owner, $organization, $installation, $client] = repositoryContext();

    $installation->update(['status' => $status]);
    Cache::put('github_installation_token_4242', 'cached-token', 300);
    Cache::put('github_installation_4242_repositories', [['id' => 9001]], 300);

    $this->actingAs($owner)
        ->post(route('repositories.sync', ['organization' => $organization->slug]))
        ->assertRedirect();

    useTenant($organization);

    expect(Repository::query()->where('external_id', 9001)->value('full_name'))->toBe('acme/api');
    expect($client->listRepositoriesCalls)->toBe([]);
    expect(Cache::has('github_installation_token_4242'))->toBeFalse();
    expect(Cache::has('github_installation_4242_repositories'))->toBeFalse();
})->with(['revoked', 'suspended']);

it('enforces repository view + sync policy per role', function (string $role, bool $canSync): void {
    [$user, $organization] = repositoryContext($role);

    $this->actingAs($user)
        ->get(route('repositories.index', ['organization' => $organization->slug]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can_sync', $canSync)->etc());

    $sync = $this->actingAs($user)
        ->post(route('repositories.sync', ['organization' => $organization->slug]));

    if ($canSync) {
        $sync->assertRedirect();
    } else {
        $sync->assertForbidden();
    }
})->with([
    'owner' => ['owner', true],
    'admin' => ['admin', true],
    'developer' => ['developer', false],
    'viewer' => ['viewer', false],
]);

it('requires authentication', function (): void {
    [, $organization] = repositoryContext();

    $this->get(route('repositories.index', ['organization' => $organization->slug]))
        ->assertRedirect(route('login'));

    $this->post(route('repositories.sync', ['organization' => $organization->slug]))
        ->assertRedirect(route('login'));
});

it('denies non-members and hides other-tenant organizations', function (): void {
    [, $organization] = repositoryContext();
    $outsider = User::factory()->create();

    $this->actingAs($outsider)
        ->get(route('repositories.index', ['organization' => $organization->slug]))
        ->assertForbidden();

    $this->actingAs($outsider)
        ->post(route('repositories.sync', ['organization' => $organization->slug]))
        ->assertForbidden();
});

it('returns 404 for organizations owned by another tenant', function (): void {
    [$owner] = repositoryContext();
    $foreignOrganization = Organization::factory()
        ->ownedBy(User::factory()->create())
        ->slug('foreign-organization')
        ->create();

    $this->actingAs($owner)
        ->get(route('repositories.index', ['organization' => $foreignOrganization->slug]))
        ->assertNotFound();

    $this->actingAs($owner)
        ->post(route('repositories.sync', ['organization' => $foreignOrganization->slug]))
        ->assertNotFound();
});

it('validates optional sync installation id', function (): void {
    [$owner, $organization] = repositoryContext();

    $this->actingAs($owner)
        ->postJson(route('repositories.sync', ['organization' => $organization->slug]), [
            'github_installation_id' => 'not-a-uuid',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonPath('error.details.github_installation_id.0', fn (string $message): bool => $message !== '');
});

it('syncs a selected active installation when its UUID is provided', function (): void {
    [$owner, $organization, $installation, $client] = repositoryContext();

    $client->withRepositories(4242, [[
        'external_id' => 9001,
        'full_name' => 'acme/api-updated',
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ]]);

    $this->actingAs($owner)
        ->post(route('repositories.sync', ['organization' => $organization->slug]), [
            'github_installation_id' => $installation->getKey(),
        ])
        ->assertRedirect();

    useTenant($organization);

    expect(Repository::query()->where('external_id', 9001)->value('full_name'))->toBe('acme/api-updated');
});

it('does not return secrets in repository responses', function (): void {
    [$owner, $organization] = repositoryContext();

    Cache::put('github_installation_token_4242', 'cached-token', 300);

    $response = $this->actingAs($owner)
        ->get(route('repositories.index', ['organization' => $organization->slug]))
        ->assertOk();

    $body = (string) $response->getContent();

    expect($body)->not->toContain('cached-token');
    expect($body)->not->toContain('installation_token');
    expect($body)->not->toContain('private_key');
    expect($body)->not->toContain('Bearer ');
});

it('renders REPOSITORY_UNAVAILABLE for repository availability failures', function (): void {
    repositoryContext();

    Route::get('/_test-repository-unavailable', function (): never {
        throw new RepositoryUnavailable('archived');
    });

    $this->getJson('/_test-repository-unavailable')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'REPOSITORY_UNAVAILABLE')
        ->assertJsonPath('error.details.reason', 'archived')
        ->assertJsonPath('meta.request_id', fn (?string $requestId): bool => true);
});

it('throws REPOSITORY_UNAVAILABLE from reusable repository availability checks', function (string $status, string $reason): void {
    [, $organization, $installation] = repositoryContext();

    $installation->update(['status' => $status]);

    useTenant($organization);

    /** @var Repository $repository */
    $repository = Repository::query()->where('external_id', 9001)->firstOrFail();

    expect(app(RepositoryAvailability::class)->unavailableReason($repository))->toBe($reason);

    try {
        app(RepositoryAvailability::class)->assertAvailable($repository);
        $this->fail('RepositoryUnavailable was not thrown.');
    } catch (RepositoryUnavailable $exception) {
        expect($exception->failureCode())->toBe('REPOSITORY_UNAVAILABLE');
        expect($exception->reason)->toBe($reason);
    }
})->with([
    'revoked' => ['revoked', 'revoked'],
    'suspended' => ['suspended', 'suspended'],
]);
