<?php

declare(strict_types=1);

use App\Domain\Applications\Models\Application;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentLog;
use App\Domain\Environments\Models\Environment;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Secrets\Models\EnvironmentVariable;
use App\Infrastructure\Storage\FakeLogStore;
use App\Infrastructure\Storage\LogStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Throwable;

uses(RefreshDatabase::class);

/**
 * @return array{0: User, 1: Organization, 2: Application, 3: Environment}
 */
function secretExposureContext(): array
{
    $user = User::factory()->create();

    $organization = Organization::factory()
        ->ownedBy($user)
        ->slug('acme-secrets')
        ->create();

    $installation = GitHubInstallation::query()->create([
        'organization_id' => $organization->getKey(),
        'installation_id' => 7171,
        'account_login' => 'acme-secrets',
        'account_type' => 'Organization',
        'status' => 'active',
    ]);

    $repository = Repository::query()->create([
        'organization_id' => $organization->getKey(),
        'github_installation_id' => $installation->getKey(),
        'external_id' => 9301,
        'full_name' => 'acme/secrets',
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ]);

    useTenant($organization);

    /** @var Application $application */
    $application = Application::query()->create([
        'organization_id' => $organization->getKey(),
        'repository_id' => $repository->getKey(),
        'name' => 'Acme Secrets',
        'slug' => 'acme-secrets',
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
        'public_host' => 'staging.acme-secrets.apps.deployflow.test',
    ]);

    return [$user, $organization, $application, $environment];
}

/**
 * Flatten a log-context payload into searchable text.
 *
 * `json_encode()` renders `Throwable` values as `{}`, so an exception message
 * or trace carrying a secret would be invisible to a naive assertion. This
 * walks arrays and exceptions (including previous ones) so those leaks fail
 * the test instead of passing vacuously.
 */
function secretLogText(mixed $value): string
{
    if ($value instanceof Throwable) {
        $text = $value->getMessage()."\n".$value->getTraceAsString();

        for ($previous = $value->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
            $text .= "\n".$previous->getMessage()."\n".$previous->getTraceAsString();
        }

        return $text;
    }

    if (is_array($value)) {
        $text = '';

        foreach ($value as $key => $item) {
            $text .= (string) $key.'='.secretLogText($item).' ';
        }

        return $text;
    }

    if (is_object($value)) {
        return $value::class.' '.(json_encode($value) ?: '');
    }

    return json_encode($value) ?: (string) $value;
}

it('keeps secret values out of responses logs and model serialization (SEC-13)', function (): void {
    [$user, , , $environment] = secretExposureContext();

    $secret = 's3cr3t-value-never-returned-9f3a';

    $logged = [];

    Log::listen(function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context).' '.secretLogText($event->context);
    });

    Log::info('secret-exposure-sentinel-before');

    $response = $this->actingAs($user)->putJson(
        route('variables.upsert', ['environment' => $environment->getKey()]),
        ['variables' => [['key' => 'DATABASE_PASSWORD', 'value' => $secret, 'is_secret' => true]]],
    );

    Log::info('secret-exposure-sentinel-after');

    $response->assertOk()->assertDontSee($secret);

    $index = $this->actingAs($user)->getJson(
        route('variables.index', ['environment' => $environment->getKey()]),
    );

    $index->assertOk()
        ->assertJsonPath('data.0.key', 'DATABASE_PASSWORD')
        ->assertDontSee($secret);

    $page = $this->actingAs($user)->get(
        route('environments.show', ['environment' => $environment->getKey()]),
    );

    $page->assertOk()
        ->assertDontSee($secret)
        ->assertInertia(fn (Assert $assert) => $assert
            ->component('Environments/Show')
            ->where('variables.0.key', 'DATABASE_PASSWORD')
            ->missing('variables.0.value')
            ->missing('variables.0.encrypted_value')
            ->etc());

    /** @var EnvironmentVariable $variable */
    $variable = EnvironmentVariable::query()->where('key', 'DATABASE_PASSWORD')->firstOrFail();

    expect($variable->toArray())->not->toHaveKey('encrypted_value')
        ->and($variable->toArray())->not->toHaveKey('value')
        ->and($variable->toJson())->not->toContain($secret)
        ->and((string) json_encode($variable->getAttributes()))->not->toContain($secret)
        ->and($variable->plainValue())->toBe($secret);

    $audit = (string) json_encode(AuditLog::query()->pluck('metadata')->all());

    expect($audit)->toContain('DATABASE_PASSWORD')
        ->and($audit)->not->toContain($secret);

    $records = implode("\n", $logged);

    expect($records)->toContain('secret-exposure-sentinel-before')
        ->and($records)->toContain('secret-exposure-sentinel-after')
        ->and($records)->not->toContain($secret);
});

it('does not echo secret values in validation errors (SEC-13)', function (): void {
    [$user, , , $environment] = secretExposureContext();

    $secret = 'validation-error-secret-5b8e';

    $this->actingAs($user)->putJson(
        route('variables.upsert', ['environment' => $environment->getKey()]),
        ['variables' => [['key' => 'DATABASE_URL', 'value' => $secret, 'is_secret' => 'not-a-flag']]],
    )
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertDontSee($secret);
});

it('does not leak the value when the write path fails with a server error (SEC-13)', function (): void {
    [$user, , , $environment] = secretExposureContext();

    $secret = 'failed-upsert-secret-never-logged-6d1c';

    $logged = [];

    Log::listen(function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context).' '.secretLogText($event->context);
    });

    // Force a genuine 5xx inside the write path after the plaintext is in
    // memory but before it is persisted, so the exception handler (and the
    // logger that records it) sees a request that carried a secret.
    EnvironmentVariable::creating(function (): void {
        throw new RuntimeException('forced failure inside the variable write path');
    });

    try {
        Log::info('secret-exposure-sentinel-before');

        $response = $this->actingAs($user)->putJson(
            route('variables.upsert', ['environment' => $environment->getKey()]),
            ['variables' => [['key' => 'FAILING_SECRET', 'value' => $secret, 'is_secret' => true]]],
        );

        Log::info('secret-exposure-sentinel-after');
    } finally {
        EnvironmentVariable::flushEventListeners();
    }

    $response->assertStatus(500)->assertDontSee($secret);

    expect(EnvironmentVariable::query()->where('key', 'FAILING_SECRET')->exists())->toBeFalse();

    $records = implode("\n", $logged);

    expect($records)->toContain('secret-exposure-sentinel-before')
        ->and($records)->toContain('secret-exposure-sentinel-after')
        ->and($records)->toContain('forced failure inside the variable write path')
        ->and($records)->not->toContain($secret);
});

it('rejects environment-derived build args at configuration time (SEC-14)', function (): void {
    [$user, , $application, $environment] = secretExposureContext();

    $secret = 'build-arg-secret-should-never-leave-4a2b';

    $this->actingAs($user)->putJson(
        route('variables.upsert', ['environment' => $environment->getKey()]),
        ['variables' => [['key' => 'DATABASE_URL', 'value' => $secret, 'is_secret' => true]]],
    )->assertOk();

    $response = $this->actingAs($user)->patchJson(
        route('applications.update', ['application' => $application->getKey()]),
        ['build_configuration' => ['build_args' => ['DATABASE_URL' => $secret]]],
    );

    $response->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertDontSee($secret);

    // Prove the rejection is about build_args, not an unrelated validation error.
    expect((string) json_encode($response->json('error.details')))
        ->toContain('build_args');

    $application->refresh();

    expect($application->build_configuration)->not->toHaveKey('build_args');
});

it('rejects environment-derived build args when creating an application (SEC-14)', function (): void {
    [$user, $organization, $application, $environment] = secretExposureContext();

    $secret = 'create-build-arg-secret-7c3d';

    $this->actingAs($user)->putJson(
        route('variables.upsert', ['environment' => $environment->getKey()]),
        ['variables' => [['key' => 'NPM_TOKEN', 'value' => $secret, 'is_secret' => true]]],
    )->assertOk()->assertDontSee($secret);

    $response = $this->actingAs($user)->postJson(
        route('applications.store', ['organization' => $organization->slug]),
        [
            'repository_id' => $application->repository_id,
            'name' => 'Acme Secrets Two',
            'slug' => 'acme-secrets-two',
            'build_configuration' => [
                'dockerfile_path' => 'Dockerfile',
                'context' => '.',
                'container_port' => 8080,
                'build_args' => ['NPM_TOKEN' => $secret],
            ],
            'health_check_path' => '/health',
        ],
    );

    $response->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertDontSee($secret);

    expect((string) json_encode($response->json('error.details')))
        ->toContain('build_args')
        ->and(Application::query()->where('slug', 'acme-secrets-two')->exists())->toBeFalse();
});

it('keeps planted secrets out of deployment and application surfaces (SEC-13 sweep, DF-033)', function (): void {
    [$user, $organization, $application, $environment] = secretExposureContext();

    $secret = 'sweep-secret-value-a1b2c3-never-rendered';

    $this->actingAs($user)->putJson(
        route('variables.upsert', ['environment' => $environment->getKey()]),
        ['variables' => [['key' => 'DATABASE_PASSWORD', 'value' => $secret, 'is_secret' => true]]],
    )->assertOk()->assertDontSee($secret);

    // Deployment creation response (202 JSON) never carries env values.
    $created = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'sec13-sweep-1')
        ->postJson(route('deployments.store', ['environment' => $environment->getKey()]), [
            'commit_sha' => str_repeat('a', 40),
        ]);

    $created->assertStatus(202)->assertDontSee($secret);

    $deploymentId = (string) $created->json('data.id');

    // Inertia surfaces: history, detail, application, home.
    $this->actingAs($user)->get(
        route('deployments.index', ['application' => $application->getKey()]),
    )->assertOk()->assertDontSee($secret);

    $this->actingAs($user)->get(
        route('deployments.show', ['deployment' => $deploymentId]),
    )->assertOk()->assertDontSee($secret);

    $this->actingAs($user)->get(
        route('applications.show', ['application' => $application->getKey()]),
    )->assertOk()->assertDontSee($secret);

    $this->actingAs($user)->get('/')->assertOk()->assertDontSee($secret);

    // Logs list metadata endpoint (cursor API) also carries no values.
    // (A deployment with zero chunks 404s by design, so seed one chunk.)
    $fake = new FakeLogStore;
    app()->instance(LogStore::class, $fake);

    useTenant($organization);

    $deployment = Deployment::query()->findOrFail($deploymentId);
    $cloneStep = $deployment->steps()->where('name', 'clone')->firstOrFail();
    $key = 'org/'.$organization->getKey().'/deployments/'.$deploymentId.'/clone/1.log';
    $fake->put($key, 'sweep chunk body');

    DeploymentLog::query()->create([
        'deployment_id' => $deploymentId,
        'step_id' => $cloneStep->id,
        'sequence' => 1,
        'storage_key' => $key,
        'size_bytes' => strlen('sweep chunk body'),
    ]);

    $this->actingAs($user)->getJson(
        route('deployments.logs', ['deployment' => $deploymentId]).'?limit=2',
    )->assertOk()->assertDontSee($secret);

    // Content endpoint serves stored bytes verbatim (redaction happens
    // at upload, proven in JobLogUploadTest); this asserts serving does
    // not inject environment values into log responses.
    $this->actingAs($user)->get(
        route('deployments.logs.content', ['deployment' => $deploymentId]).'?sequence=1',
    )->assertOk()->assertDontSee($secret);
});
