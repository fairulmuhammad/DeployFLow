<?php

declare(strict_types=1);

use App\Domain\Audit\Models\AuditLog;
use App\Domain\GitHub\Actions\InstallationActions;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Infrastructure\GitHub\GitHubAppClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FakeGitHubAppClient;

uses(RefreshDatabase::class);

/**
 * @return array{0: User, 1: Organization, 2: FakeGitHubAppClient}
 */
function githubContext(string $slug = 'acme'): array
{
    $owner = User::factory()->create();

    $organization = Organization::factory()
        ->ownedBy($owner)
        ->slug($slug)
        ->create();

    $client = (new FakeGitHubAppClient)
        ->withInstallation([
            'installation_id' => 4242,
            'account_login' => 'acme-org',
            'account_type' => 'Organization',
        ])
        ->withRepositories(4242, [
            [
                'external_id' => 9001,
                'full_name' => 'acme/api',
                'default_branch' => 'main',
                'is_private' => true,
                'is_archived' => false,
            ],
            [
                'external_id' => 9002,
                'full_name' => 'acme/web',
                'default_branch' => 'main',
                'is_private' => true,
                'is_archived' => false,
            ],
        ]);

    app()->instance(GitHubAppClient::class, $client);

    return [$owner, $organization, $client];
}

it('redirects to the GitHub App installation page with a single-use state', function (): void {
    config(['deployflow.github.slug' => 'deployflow-test']);

    [$owner, $organization, $client] = githubContext();

    $response = $this->actingAs($owner)
        ->get("/organizations/{$organization->slug}/integrations/github/install");

    $response->assertRedirect();

    expect($response->headers->get('Location'))
        ->toStartWith('https://github.com/apps/deployflow-test/installations/new')
        ->toContain('state='.$client->state);

    expect(session('github_installation_state'))->toBe($client->state);
    expect(session('github_installation_organization'))->toBe($organization->slug);
});

it('requires authentication to start the installation', function (): void {
    [, $organization] = githubContext();

    $this->get("/organizations/{$organization->slug}/integrations/github/install")
        ->assertRedirect(route('login'));
});

it('forbids a non-member from starting the installation', function (): void {
    [, $organization] = githubContext();
    $outsider = User::factory()->create();

    $this->actingAs($outsider)
        ->get("/organizations/{$organization->slug}/integrations/github/install")
        ->assertForbidden();

    expect(session('github_installation_state'))->toBeNull();
});

it('forbids a viewer from starting the installation', function (): void {
    [, $organization] = githubContext();
    $viewer = User::factory()->create();

    $organization->members()->create([
        'user_id' => $viewer->getKey(),
        'role' => 'viewer',
    ]);

    $this->actingAs($viewer)
        ->get("/organizations/{$organization->slug}/integrations/github/install")
        ->assertForbidden();
});

it('registers the installation and syncs repositories on a valid callback', function (): void {
    [$owner, $organization, $client] = githubContext();

    $this->actingAs($owner)
        ->withSession([
            'github_installation_state' => $client->state,
            'github_installation_organization' => $organization->slug,
        ])
        ->get('/integrations/github/callback?state='.$client->state.'&installation_id=4242')
        ->assertRedirect(route('organizations.show', ['organization' => $organization->slug]));

    useTenant($organization);

    $installation = GitHubInstallation::query()->firstOrFail();

    expect($installation->installation_id)->toBe(4242);
    expect($installation->status)->toBe('active');
    expect($installation->organization_id)->toBe($organization->getKey());

    expect(Repository::query()->count())->toBe(2);
    expect(Repository::query()->where('full_name', 'acme/api')->exists())->toBeTrue();
});

it('rejects a callback with an invalid state and creates nothing', function (): void {
    [$owner, $organization, $client] = githubContext();

    $this->actingAs($owner)
        ->withSession([
            'github_installation_state' => $client->state,
            'github_installation_organization' => $organization->slug,
        ])
        ->get('/integrations/github/callback?state=tampered&installation_id=4242')
        ->assertRedirect(route('organizations.index'))
        ->assertSessionHas('error');

    useTenant($organization);

    expect(GitHubInstallation::query()->count())->toBe(0);
    expect(Repository::query()->count())->toBe(0);
});

it('rejects a callback with no state in the session', function (): void {
    [$owner, $organization] = githubContext();

    $this->actingAs($owner)
        ->get('/integrations/github/callback?state=anything&installation_id=4242')
        ->assertRedirect(route('organizations.index'))
        ->assertSessionHas('error');

    useTenant($organization);

    expect(GitHubInstallation::query()->count())->toBe(0);
});

it('consumes the state so a replayed callback is rejected', function (): void {
    [$owner, $organization, $client] = githubContext();
    $url = '/integrations/github/callback?state='.$client->state.'&installation_id=4242';

    $this->actingAs($owner)
        ->withSession([
            'github_installation_state' => $client->state,
            'github_installation_organization' => $organization->slug,
        ])
        ->get($url)
        ->assertRedirect(route('organizations.show', ['organization' => $organization->slug]));

    expect(session('github_installation_state'))->toBeNull();

    $this->get($url)
        ->assertRedirect(route('organizations.index'))
        ->assertSessionHas('error');
});

it('rejects a callback whose organization slug points at another organization', function (): void {
    [$owner, , $client] = githubContext();

    $foreign = Organization::factory()
        ->ownedBy(User::factory()->create())
        ->slug('foreign-organization')
        ->create();

    $this->actingAs($owner)
        ->withSession([
            'github_installation_state' => $client->state,
            'github_installation_organization' => $foreign->slug,
        ])
        ->get('/integrations/github/callback?state='.$client->state.'&installation_id=4242')
        ->assertRedirect(route('organizations.index'))
        ->assertSessionHas('error', 'Organization context lost');

    useTenant($foreign);

    expect(GitHubInstallation::query()->count())->toBe(0);
});

it('rejects a callback whose organization slug no longer resolves', function (): void {
    [$owner, $organization, $client] = githubContext();

    $this->actingAs($owner)
        ->withSession([
            'github_installation_state' => $client->state,
            'github_installation_organization' => 'ghost-organization',
        ])
        ->get('/integrations/github/callback?state='.$client->state.'&installation_id=4242')
        ->assertRedirect(route('organizations.index'))
        ->assertSessionHas('error', 'Organization context lost');

    useTenant($organization);

    expect(GitHubInstallation::query()->count())->toBe(0);
});

it('rejects an installation GitHub cannot resolve', function (): void {
    [$owner, $organization, $client] = githubContext();

    $this->actingAs($owner)
        ->withSession([
            'github_installation_state' => $client->state,
            'github_installation_organization' => $organization->slug,
        ])
        ->get('/integrations/github/callback?state='.$client->state.'&installation_id=9999')
        ->assertRedirect(route('organizations.show', ['organization' => $organization->slug]))
        ->assertSessionHas('error');

    useTenant($organization);

    expect(GitHubInstallation::query()->count())->toBe(0);
});

it('never exposes an installation token in the callback response', function (): void {
    [$owner, $organization, $client] = githubContext();

    $response = $this->actingAs($owner)
        ->withSession([
            'github_installation_state' => $client->state,
            'github_installation_organization' => $organization->slug,
        ])
        ->get('/integrations/github/callback?state='.$client->state.'&installation_id=4242');

    $body = (string) $response->getContent();

    expect($body)->not->toContain('installation_token');
    expect($body)->not->toContain('Bearer ');
    expect($body)->not->toContain('private_key');
});

it('revokes an installation, audits it, and drops the cached token', function (): void {
    [, $organization] = githubContext();

    useTenant($organization);

    $actions = app(InstallationActions::class);
    $installation = $actions->install($organization, 4242);

    Cache::put('github_installation_token_4242', 'cached-token', 300);
    expect(Cache::has('github_installation_token_4242'))->toBeTrue();

    $actions->revoke($installation);

    $fresh = $installation->fresh();

    expect($fresh)->not->toBeNull();
    expect($fresh->status)->toBe('revoked');
    expect($fresh->revoked_at)->not->toBeNull();
    expect(Cache::has('github_installation_token_4242'))->toBeFalse();
    expect(AuditLog::query()->where('action', 'github_installation.revoked')->count())->toBe(1);
});

it('suspends an installation and drops the cached token', function (): void {
    [, $organization] = githubContext();

    useTenant($organization);

    $actions = app(InstallationActions::class);
    $installation = $actions->install($organization, 4242);

    Cache::put('github_installation_token_4242', 'cached-token', 300);

    $actions->suspend($installation);

    $fresh = $installation->fresh();

    expect($fresh)->not->toBeNull();
    expect($fresh->status)->toBe('suspended');
    expect($fresh->suspended_at)->not->toBeNull();
    expect(Cache::has('github_installation_token_4242'))->toBeFalse();
});
