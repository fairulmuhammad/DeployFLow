<?php

declare(strict_types=1);

use App\Domain\Applications\Models\Application;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Environments\Models\Environment;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Secrets\Models\EnvironmentVariable;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * @return array{0: User, 1: Organization, 2: Environment}
 */
function variableContext(string $role = 'owner', string $slug = 'acme-vars'): array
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
        'installation_id' => 6161,
        'account_login' => 'acme-vars',
        'account_type' => 'Organization',
        'status' => 'active',
    ]);

    $repository = Repository::query()->create([
        'organization_id' => $organization->getKey(),
        'github_installation_id' => $installation->getKey(),
        'external_id' => 9201,
        'full_name' => 'acme/vars',
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ]);

    useTenant($organization);

    /** @var Application $application */
    $application = Application::query()->create([
        'organization_id' => $organization->getKey(),
        'repository_id' => $repository->getKey(),
        'name' => 'Acme Vars',
        'slug' => 'acme-vars',
        'build_configuration' => ['dockerfile_path' => 'Dockerfile', 'context' => '.', 'container_port' => 8080],
        'health_check_path' => '/health',
        'created_by' => $user->getKey(),
    ]);

    /** @var Environment $environment */
    $environment = Environment::query()->create([
        'organization_id' => $organization->getKey(),
        'application_id' => $application->getKey(),
        'name' => 'staging',
        'branch' => 'main',
        'public_host' => 'staging.acme-vars.apps.deployflow.test',
    ]);

    return [$user, $organization, $environment];
}

/**
 * @param  array<int, array<string, mixed>>  $variables
 */
function upsertVariables(TestCase $test, User $user, Environment $environment, array $variables): TestResponse
{
    return $test->actingAs($user)->putJson(
        route('variables.upsert', ['environment' => $environment->getKey()]),
        ['variables' => $variables],
    );
}

it('stores encrypted values and never returns them', function (): void {
    [$user, , $environment] = variableContext();

    $secret = 'postgres://acme:super-secret-123@db/acme';

    $response = upsertVariables($this, $user, $environment, [
        ['key' => 'APP_ENV', 'value' => 'staging', 'is_secret' => false],
        ['key' => 'DATABASE_URL', 'value' => $secret, 'is_secret' => true],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.0.key', 'APP_ENV')
        ->assertJsonPath('data.0.is_secret', false)
        ->assertJsonPath('data.1.key', 'DATABASE_URL')
        ->assertJsonPath('data.1.is_secret', true)
        ->assertDontSee($secret);

    // The raw body escapes slashes; compare the decoded payload too.
    expect((string) json_encode($response->json(), JSON_UNESCAPED_SLASHES))->not->toContain($secret);

    foreach ($response->json('data') as $row) {
        expect($row)->not->toHaveKey('value');
        expect($row)->not->toHaveKey('encrypted_value');
    }

    $raw = DB::table('environment_variables')->where('key', 'DATABASE_URL')->value('encrypted_value');

    expect($raw)->toBeString()
        ->and($raw)->not->toBe($secret)
        ->and(str_contains((string) $raw, $secret))->toBeFalse();

    /** @var EnvironmentVariable $stored */
    $stored = EnvironmentVariable::query()->where('key', 'DATABASE_URL')->firstOrFail();

    expect($stored->plainValue())->toBe($secret);
});

it('stores the value exactly as submitted', function (): void {
    [$user, , $environment] = variableContext();

    // A PEM key or token may carry meaningful leading spaces or a trailing
    // newline; the global TrimStrings middleware must not rewrite the secret.
    $secret = "  -----BEGIN TOKEN-----\nline-two\n-----END TOKEN-----\n";

    upsertVariables($this, $user, $environment, [
        ['key' => 'SIGNING_KEY', 'value' => $secret, 'is_secret' => true],
    ])->assertOk();

    /** @var EnvironmentVariable $stored */
    $stored = EnvironmentVariable::query()->where('key', 'SIGNING_KEY')->firstOrFail();

    expect($stored->plainValue())->toBe($secret);
});

it('lists names and flags only for organization members', function (): void {
    [$viewer, , $environment] = variableContext('viewer');

    EnvironmentVariable::query()->create([
        'organization_id' => $environment->organization_id,
        'environment_id' => $environment->getKey(),
        'key' => 'API_TOKEN',
        'encrypted_value' => 'name-only-secret',
        'is_secret' => true,
    ]);

    $response = $this->actingAs($viewer)->getJson(
        route('variables.index', ['environment' => $environment->getKey()]),
    );

    $response->assertOk()
        ->assertJsonPath('data.0.key', 'API_TOKEN')
        ->assertJsonPath('data.0.is_secret', true)
        ->assertDontSee('name-only-secret');

    expect($response->json('data.0'))->not->toHaveKey('value')
        ->and($response->json('data.0'))->not->toHaveKey('encrypted_value');
});

it('updates a value and records audit entries without the value', function (): void {
    [$user, , $environment] = variableContext();

    upsertVariables($this, $user, $environment, [
        ['key' => 'APP_ENV', 'value' => 'staging', 'is_secret' => false],
    ]);

    $originalId = EnvironmentVariable::query()->where('key', 'APP_ENV')->value('id');

    $this->actingAs($user)->putJson(
        route('variables.upsert', ['environment' => $environment->getKey()]),
        ['variables' => [['key' => 'APP_ENV', 'value' => 'production', 'is_secret' => true]]],
    )->assertOk();

    /** @var EnvironmentVariable $variable */
    $variable = EnvironmentVariable::query()->where('key', 'APP_ENV')->firstOrFail();

    expect($variable->getKey())->toBe($originalId)
        ->and($variable->plainValue())->toBe('production')
        ->and($variable->is_secret)->toBeTrue();

    expect(AuditLog::query()->where('action', 'environment_variable.created')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'environment_variable.updated')->count())->toBe(1);

    $metadata = (string) json_encode(AuditLog::query()->pluck('metadata')->all());

    expect($metadata)->toContain('APP_ENV')
        ->and($metadata)->not->toContain('staging')
        ->and($metadata)->not->toContain('production');
});

it('does not audit or rewrite an unchanged value', function (): void {
    [$user, , $environment] = variableContext();

    upsertVariables($this, $user, $environment, [
        ['key' => 'LOG_LEVEL', 'value' => 'info', 'is_secret' => false],
    ])->assertOk();

    $before = DB::table('environment_variables')->where('key', 'LOG_LEVEL')->value('encrypted_value');

    upsertVariables($this, $user, $environment, [
        ['key' => 'LOG_LEVEL', 'value' => 'info', 'is_secret' => false],
    ])->assertOk();

    $after = DB::table('environment_variables')->where('key', 'LOG_LEVEL')->value('encrypted_value');

    expect(AuditLog::query()->where('action', 'environment_variable.created')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'environment_variable.updated')->count())->toBe(0)
        ->and($after)->toBe($before);
});

it('audits a flag change even when the value is unchanged', function (): void {
    [$user, , $environment] = variableContext();

    upsertVariables($this, $user, $environment, [
        ['key' => 'FEATURE_TOKEN', 'value' => 'same-value-4f2a', 'is_secret' => false],
    ])->assertOk();

    upsertVariables($this, $user, $environment, [
        ['key' => 'FEATURE_TOKEN', 'value' => 'same-value-4f2a', 'is_secret' => true],
    ])->assertOk();

    /** @var EnvironmentVariable $variable */
    $variable = EnvironmentVariable::query()->where('key', 'FEATURE_TOKEN')->firstOrFail();

    expect($variable->is_secret)->toBeTrue()
        ->and($variable->plainValue())->toBe('same-value-4f2a')
        ->and(AuditLog::query()->where('action', 'environment_variable.created')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'environment_variable.updated')->count())->toBe(1);

    $metadata = (string) json_encode(AuditLog::query()->pluck('metadata')->all());

    expect($metadata)->toContain('FEATURE_TOKEN')
        ->and($metadata)->not->toContain('same-value-4f2a');
});

it('rejects invalid and reserved keys', function (string $key): void {
    [$user, , $environment] = variableContext();

    $submittedValue = 'value-must-never-be-echoed-8c1f';

    $response = upsertVariables($this, $user, $environment, [
        ['key' => $key, 'value' => $submittedValue, 'is_secret' => true],
    ]);

    $response->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertDontSee($submittedValue);

    /** @var array<string, mixed> $details */
    $details = $response->json('error.details');

    $messages = $details['variables.0.key'] ?? null;

    expect($messages)->toBeArray()->not->toBeEmpty();

    /** @var array<int, mixed> $messages */
    $message = (string) ($messages[0] ?? '');

    expect($message)->not->toBe('')
        ->and($message)->not->toContain($submittedValue);

    if ($key !== '') {
        expect($message)->not->toContain($key);
    }

    expect(EnvironmentVariable::query()->count())->toBe(0);
})->with([
    'lowercase' => ['app_env'],
    'mixed case' => ['App_Env'],
    'starts with digit' => ['1APP_ENV'],
    'contains dash' => ['APP-ENV'],
    'contains dot' => ['APP.ENV'],
    'contains space' => ['APP ENV'],
    'empty' => [''],
    'reserved path' => ['PATH'],
    'reserved port' => ['PORT'],
    'reserved home' => ['HOME'],
    'reserved hostname' => ['HOSTNAME'],
    'reserved loader prefix' => ['LD_PRELOAD'],
    'reserved loader library path' => ['LD_LIBRARY_PATH'],
    'reserved dyld prefix' => ['DYLD_INSERT_LIBRARIES'],
    'reserved dyld library path' => ['DYLD_LIBRARY_PATH'],
    'too long' => [str_repeat('A', 256)],
]);

it('rejects duplicate keys inside one request', function (): void {
    [$user, , $environment] = variableContext();

    $response = upsertVariables($this, $user, $environment, [
        ['key' => 'APP_ENV', 'value' => 'staging', 'is_secret' => false],
        ['key' => 'APP_ENV', 'value' => 'production', 'is_secret' => false],
    ]);

    $response->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertDontSee('staging')
        ->assertDontSee('production');

    /** @var array<string, mixed> $details */
    $details = $response->json('error.details');

    expect($details['variables.1.key'] ?? null)->toBeArray()->not->toBeEmpty()
        ->and(EnvironmentVariable::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'like', 'environment_variable.%')->count())->toBe(0);
});

it('rejects malformed payloads', function (array $payload): void {
    [$user, , $environment] = variableContext();

    $this->actingAs($user)
        ->putJson(route('variables.upsert', ['environment' => $environment->getKey()]), $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');

    expect(EnvironmentVariable::query()->count())->toBe(0);
})->with([
    'missing variables' => [[]],
    'variables not an array' => [['variables' => 'not-an-array']],
    'empty variables' => [['variables' => []]],
    'variable entry not an array' => [['variables' => ['APP_ENV']]],
    'missing key' => [['variables' => [['value' => 'x']]]],
    'key not a string' => [['variables' => [['key' => ['APP_ENV'], 'value' => 'x']]]],
    'missing value' => [['variables' => [['key' => 'APP_ENV']]]],
    'value null' => [['variables' => [['key' => 'APP_ENV', 'value' => null]]]],
    'value not a string' => [['variables' => [['key' => 'APP_ENV', 'value' => ['nested']]]]],
    'value too long' => [['variables' => [['key' => 'APP_ENV', 'value' => str_repeat('x', 65536)]]]],
    'is_secret not boolean' => [['variables' => [['key' => 'APP_ENV', 'value' => 'x', 'is_secret' => 'nope']]]],
    'too many variables' => [['variables' => array_map(
        static fn (int $index): array => ['key' => 'KEY_'.$index, 'value' => 'x'],
        range(1, 101),
    )]],
]);

it('accepts a value at the maximum length', function (): void {
    [$user, , $environment] = variableContext();

    $value = str_repeat('x', 65535);

    upsertVariables($this, $user, $environment, [
        ['key' => 'LONG_VALUE', 'value' => $value, 'is_secret' => true],
    ])->assertOk();

    /** @var EnvironmentVariable $stored */
    $stored = EnvironmentVariable::query()->where('key', 'LONG_VALUE')->firstOrFail();

    expect($stored->plainValue())->toBe($value);
});

it('deletes a variable and audits the key only', function (): void {
    [$user, , $environment] = variableContext();

    upsertVariables($this, $user, $environment, [
        ['key' => 'OLD_TOKEN', 'value' => 'delete-me-secret', 'is_secret' => true],
    ]);

    $this->actingAs($user)
        ->deleteJson(route('variables.destroy', ['environment' => $environment->getKey(), 'key' => 'OLD_TOKEN']))
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertDontSee('delete-me-secret');

    expect(EnvironmentVariable::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'environment_variable.deleted')->count())->toBe(1);

    $metadata = (string) json_encode(AuditLog::query()->where('action', 'environment_variable.deleted')->value('metadata'));

    expect($metadata)->toContain('OLD_TOKEN')
        ->and($metadata)->not->toContain('delete-me-secret');
});

it('rejects missing, malformed, and reserved keys on delete', function (string $key, int $status): void {
    [$user, , $environment] = variableContext();

    $this->actingAs($user)
        ->deleteJson(route('variables.destroy', ['environment' => $environment->getKey(), 'key' => $key]))
        ->assertStatus($status);
})->with([
    'missing key' => ['MISSING_KEY', 404],
    'malformed key' => ['bad-key', 422],
    'reserved key' => ['PATH', 422],
]);

it('redirects Inertia writes instead of returning the JSON envelope', function (): void {
    [$user, , $environment] = variableContext();

    $this->actingAs($user)
        ->put(
            route('variables.upsert', ['environment' => $environment->getKey()]),
            ['variables' => [['key' => 'APP_ENV', 'value' => 'staging', 'is_secret' => false]]],
            [
                'X-Inertia' => 'true',
                'X-Requested-With' => 'XMLHttpRequest',
                'Accept' => 'text/html, application/xhtml+xml',
            ],
        )
        ->assertRedirect();

    expect(EnvironmentVariable::query()->where('key', 'APP_ENV')->value('is_secret'))->toBeFalse();
});

it('redirects Inertia deletes instead of returning the JSON envelope', function (): void {
    [$user, , $environment] = variableContext();

    EnvironmentVariable::query()->create([
        'organization_id' => $environment->organization_id,
        'environment_id' => $environment->getKey(),
        'key' => 'APP_ENV',
        'encrypted_value' => 'staging',
        'is_secret' => false,
    ]);

    $this->actingAs($user)
        ->delete(
            route('variables.destroy', ['environment' => $environment->getKey(), 'key' => 'APP_ENV']),
            [],
            [
                'X-Inertia' => 'true',
                'X-Requested-With' => 'XMLHttpRequest',
                'Accept' => 'text/html, application/xhtml+xml',
            ],
        )
        ->assertRedirect();

    expect(EnvironmentVariable::query()->where('key', 'APP_ENV')->exists())->toBeFalse();
});

it('flashes Inertia validation errors instead of the JSON envelope', function (): void {
    [$user, , $environment] = variableContext();

    $response = $this->actingAs($user)
        ->put(
            route('variables.upsert', ['environment' => $environment->getKey()]),
            ['variables' => [['key' => 'app_env', 'value' => 'staging']], 'note' => 'keep-me'],
            [
                'X-Inertia' => 'true',
                'X-Requested-With' => 'XMLHttpRequest',
                'Accept' => 'text/html, application/xhtml+xml',
            ],
        );

    $response->assertRedirect()->assertSessionHasErrors();

    /** @var array<string, mixed> $oldInput */
    $oldInput = session('_old_input', []);

    expect(session('errors')->getBag('default')->get('variables.0.key'))->not->toBeEmpty()
        ->and($oldInput['note'] ?? null)->toBe('keep-me')
        ->and($oldInput)->not->toHaveKey('variables')
        ->and((string) json_encode($oldInput))->not->toContain('staging')
        ->and(EnvironmentVariable::query()->count())->toBe(0);
});

it('denies a viewer before validating the write payload', function (): void {
    [$viewer, , $environment] = variableContext('viewer');

    $this->actingAs($viewer)
        ->putJson(route('variables.upsert', ['environment' => $environment->getKey()]), [
            'variables' => [['key' => 'not-a-valid-key', 'value' => 'x']],
        ])
        ->assertForbidden();
});

it('requires authentication for variable endpoints', function (): void {
    [, , $environment] = variableContext();

    $this->getJson(route('variables.index', ['environment' => $environment->getKey()]))
        ->assertUnauthorized();

    $this->putJson(route('variables.upsert', ['environment' => $environment->getKey()]), [
        'variables' => [['key' => 'APP_ENV', 'value' => 'staging']],
    ])->assertUnauthorized();

    $this->deleteJson(route('variables.destroy', ['environment' => $environment->getKey(), 'key' => 'APP_ENV']))
        ->assertUnauthorized();
});

it('enforces the role matrix for variable reads and writes', function (string $role, int $readStatus, int $writeStatus): void {
    [$user, , $environment] = variableContext($role);

    EnvironmentVariable::query()->create([
        'organization_id' => $environment->organization_id,
        'environment_id' => $environment->getKey(),
        'key' => 'EXISTING_KEY',
        'encrypted_value' => 'existing-secret-value',
        'is_secret' => true,
    ]);

    $read = $this->actingAs($user)
        ->getJson(route('variables.index', ['environment' => $environment->getKey()]))
        ->assertStatus($readStatus)
        ->assertDontSee('existing-secret-value');

    if ($readStatus === 200) {
        $read->assertJsonPath('data.0.key', 'EXISTING_KEY');
    }

    $this->actingAs($user)
        ->putJson(route('variables.upsert', ['environment' => $environment->getKey()]), [
            'variables' => [['key' => 'APP_ENV', 'value' => 'staging-secret-value']],
        ])
        ->assertStatus($writeStatus)
        ->assertDontSee('staging-secret-value');

    $this->actingAs($user)
        ->deleteJson(route('variables.destroy', ['environment' => $environment->getKey(), 'key' => 'EXISTING_KEY']))
        ->assertStatus($writeStatus);

    $remaining = EnvironmentVariable::query()
        ->where('environment_id', $environment->getKey())
        ->orderBy('key')
        ->pluck('key')
        ->all();

    if ($writeStatus === 200) {
        expect($remaining)->toBe(['APP_ENV'])
            ->and(EnvironmentVariable::query()->where('key', 'APP_ENV')->value('is_secret'))->toBeTrue();
    } else {
        expect($remaining)->toBe(['EXISTING_KEY']);
    }
})->with([
    'owner' => ['owner', 200, 200],
    'admin' => ['admin', 200, 200],
    'developer' => ['developer', 200, 200],
    'viewer' => ['viewer', 200, 403],
]);

it('hides variables from other tenants', function (): void {
    [$owner, $organization, $environment] = variableContext();

    upsertVariables($this, $owner, $environment, [
        ['key' => 'APP_ENV', 'value' => 'staging'],
    ])->assertOk();

    $outsider = User::factory()->create();
    $outsiderOrganization = Organization::factory()->ownedBy($outsider)->slug('other-org')->create();

    $this->actingAs($outsider)
        ->getJson(route('variables.index', ['environment' => $environment->getKey()]))
        ->assertNotFound()
        ->assertDontSee('staging');

    $this->actingAs($outsider)
        ->putJson(route('variables.upsert', ['environment' => $environment->getKey()]), [
            'variables' => [['key' => 'APP_ENV', 'value' => 'hacked']],
        ])
        ->assertNotFound()
        ->assertDontSee('hacked');

    $this->actingAs($outsider)
        ->deleteJson(route('variables.destroy', ['environment' => $environment->getKey(), 'key' => 'APP_ENV']))
        ->assertNotFound();

    useTenant($organization);

    $variables = EnvironmentVariable::query()
        ->where('environment_id', $environment->getKey())
        ->get();

    expect($variables)->toHaveCount(1)
        ->and($variables->first()?->key)->toBe('APP_ENV')
        ->and($variables->first()?->plainValue())->toBe('staging');

    app(TenantContext::class)->for($outsiderOrganization->getKey());

    expect(EnvironmentVariable::query()->count())->toBe(0);
});

it('renders variable names on the environment page without values', function (): void {
    [$user, , $environment] = variableContext('viewer');

    EnvironmentVariable::query()->create([
        'organization_id' => $environment->organization_id,
        'environment_id' => $environment->getKey(),
        'key' => 'DATABASE_URL',
        'encrypted_value' => 'page-secret-value',
        'is_secret' => true,
    ]);

    $this->actingAs($user)
        ->get(route('environments.show', ['environment' => $environment->getKey()]))
        ->assertOk()
        ->assertDontSee('page-secret-value')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Environments/Show')
            ->where('variables.0.key', 'DATABASE_URL')
            ->where('variables.0.is_secret', true)
            ->where('can_manage_variables', false)
            ->missing('variables.0.value')
            ->missing('variables.0.encrypted_value')
            ->etc());
});

it('shows variable management controls to a developer', function (): void {
    [$developer, , $environment] = variableContext('developer');

    EnvironmentVariable::query()->create([
        'organization_id' => $environment->organization_id,
        'environment_id' => $environment->getKey(),
        'key' => 'DATABASE_URL',
        'encrypted_value' => 'developer-page-secret',
        'is_secret' => true,
    ]);

    $this->actingAs($developer)
        ->get(route('environments.show', ['environment' => $environment->getKey()]))
        ->assertOk()
        ->assertDontSee('developer-page-secret')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Environments/Show')
            ->where('variables.0.key', 'DATABASE_URL')
            ->where('can_manage_variables', true)
            ->missing('variables.0.value')
            ->missing('variables.0.encrypted_value')
            ->etc());
});
