<?php

declare(strict_types=1);

use App\Domain\GitHub\Exceptions\IntegrationNotConfigured;
use App\Domain\GitHub\Exceptions\RepositoryUnavailable;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Infrastructure\GitHub\InstallationTokenProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * Tenant with one active installation and no GitHub App credentials.
 *
 * @return array{0: User, 1: Organization}
 */
function githubGuardContext(): array
{
    $owner = User::factory()->create();

    $organization = Organization::factory()
        ->ownedBy($owner)
        ->slug('acme')
        ->create();

    GitHubInstallation::query()->create([
        'organization_id' => $organization->getKey(),
        'installation_id' => 4242,
        'account_login' => 'acme-org',
        'account_type' => 'Organization',
        'status' => 'active',
    ]);

    config([
        'deployflow.github.app_id' => '',
        'deployflow.github.slug' => '',
        'deployflow.github.private_key_path' => '/nonexistent/github_app.pem',
    ]);

    return [$owner, $organization];
}

it('redirects with INTEGRATION_NOT_CONFIGURED instead of a 500 on sync', function (): void {
    [$owner, $organization] = githubGuardContext();

    $response = $this->actingAs($owner)
        ->post(route('repositories.sync', ['organization' => $organization->slug]));

    $response->assertStatus(302);
    $response->assertSessionHas('error', function (string $message): bool {
        expect($message)->toContain('INTEGRATION_NOT_CONFIGURED');
        expect($message)->not->toContain('/nonexistent');
        expect($message)->not->toContain('/run/secrets');

        return true;
    });
});

it('returns the INTEGRATION_NOT_CONFIGURED JSON envelope for API clients', function (): void {
    [$owner, $organization] = githubGuardContext();

    $this->actingAs($owner)
        ->postJson(route('repositories.sync', ['organization' => $organization->slug]))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'INTEGRATION_NOT_CONFIGURED')
        ->assertJsonPath('error.message', fn (string $message): bool => ! str_contains($message, 'github_app.pem'))
        ->assertJsonPath('meta.request_id', fn (?string $requestId): bool => true);
});

it('refuses to build an install URL when the App slug is missing', function (): void {
    [$owner, $organization] = githubGuardContext();

    $response = $this->actingAs($owner)
        ->get("/organizations/{$organization->slug}/integrations/github/install");

    $response->assertStatus(302);
    $response->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'INTEGRATION_NOT_CONFIGURED'));

    expect($response->headers->get('Location'))->not->toContain('github.com');
    expect(session('github_installation_state'))->toBeNull();
});

it('fails closed when GitHub App credentials are incomplete', function (string $appId, string $keyPath): void {
    config([
        'deployflow.github.app_id' => $appId,
        'deployflow.github.private_key_path' => $keyPath,
    ]);

    try {
        app(InstallationTokenProvider::class)->appJwt();
        $this->fail('IntegrationNotConfigured was not thrown.');
    } catch (IntegrationNotConfigured $exception) {
        expect($exception->failureCode())->toBe('INTEGRATION_NOT_CONFIGURED');
        expect($exception->getMessage())
            ->not->toContain('/nonexistent')
            ->not->toContain('/run/secrets');
    }
})->with([
    'missing app id' => ['', __FILE__],
    'missing private key' => ['123', '/nonexistent/github_app.pem'],
]);

it('maps installation token request failures to REPOSITORY_UNAVAILABLE', function (): void {
    $key = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);

    if ($key === false) {
        $this->fail('Could not generate a test private key.');
    }

    $pem = '';

    if (openssl_pkey_export($key, $pem) !== true) {
        $this->fail('Could not export the test private key.');
    }

    $keyPath = tempnam(sys_get_temp_dir(), 'df_gh_key_');

    if ($keyPath === false) {
        $this->fail('Could not create a temporary key file.');
    }

    file_put_contents($keyPath, $pem);

    config([
        'deployflow.github.app_id' => '123',
        'deployflow.github.private_key_path' => $keyPath,
    ]);

    Http::fake([
        'api.github.com/*' => Http::response(['message' => 'Bad credentials'], 401),
    ]);

    try {
        app(InstallationTokenProvider::class)->tokenFor(987654);
        $this->fail('RepositoryUnavailable was not thrown.');
    } catch (RepositoryUnavailable $exception) {
        expect($exception->failureCode())->toBe('REPOSITORY_UNAVAILABLE');
        expect($exception->reason)->toBe('installation_token_failed');
    } finally {
        @unlink($keyPath);
    }
});
