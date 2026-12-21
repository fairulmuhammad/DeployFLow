<?php

declare(strict_types=1);

use App\Domain\Workers\Enums\WorkerStatus;
use App\Domain\Workers\Enums\WorkerType;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerCredential;
use Carbon\CarbonImmutable;
use Database\Factories\WorkerCredentialFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['deployflow.workers.bootstrap_token' => 'test-bootstrap-token']);
});

function registerWorkerCall(
    TestCase $test,
    array $payload,
    ?string $bootstrapToken = 'test-bootstrap-token',
): TestResponse {
    $server = ['CONTENT_TYPE' => 'application/json'];

    if ($bootstrapToken !== null) {
        $server['HTTP_X_BOOTSTRAP_TOKEN'] = $bootstrapToken;
    }

    return $test->call(
        'POST',
        '/internal/workers/register',
        [],
        [],
        [],
        $server,
        (string) json_encode($payload),
    );
}

function validRegistrationPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'build-01',
        'type' => 'build',
        'version' => '0.1.0',
        'capabilities' => ['buildkit' => 'rootless', 'platforms' => ['linux/amd64']],
        'labels' => ['host' => 'df-host-1'],
        'max_concurrency' => 2,
    ], $overrides);
}

it('registers a worker and returns the secret exactly once', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    $response = registerWorkerCall($this, validRegistrationPayload());

    $response->assertCreated()
        ->assertJsonStructure(['data' => ['worker_id', 'worker_secret', 'expires_at'], 'meta' => ['request_id']]);

    expect($response->json('data.worker_id'))->toBeString()->not->toBeEmpty();

    $secret = $response->json('data.worker_secret');

    expect($secret)->toBeString()
        ->and($secret)->toMatch('/^dfw_[A-Za-z0-9_-]+$/')
        ->and(strlen((string) $secret))->toBe(47)
        ->and($response->json('data.expires_at'))->toBe('2027-06-16T12:00:00+00:00');

    $worker = Worker::query()->where('name', 'build-01')->firstOrFail();

    expect($worker->type)->toBe(WorkerType::Build)
        ->and($worker->status)->toBe(WorkerStatus::Online)
        ->and($worker->version)->toBe('0.1.0')
        ->and($worker->capabilities)->toBe(['buildkit' => 'rootless', 'platforms' => ['linux/amd64']])
        ->and($worker->labels)->toBe(['host' => 'df-host-1'])
        ->and($worker->max_concurrency)->toBe(2)
        ->and($worker->last_heartbeat_at)->not->toBeNull();

    $credential = $worker->currentCredential();

    expect($credential)->not->toBeNull()
        ->and($credential->prefix)->toBe(substr((string) $secret, 0, 12))
        ->and($credential->secret_encrypted)->toBe($secret)
        ->and($credential->isActive())->toBeTrue();

    $raw = DB::table('worker_credentials')->where('id', $credential->id)->value('secret_encrypted');

    expect((string) $raw)->not->toBe($secret)
        ->and((string) $raw)->not->toContain((string) $secret);
});

it('rejects a duplicate active name with 409 and never echoes the secret', function (): void {
    $secret = (string) registerWorkerCall($this, validRegistrationPayload())
        ->assertCreated()
        ->json('data.worker_secret');

    $duplicate = registerWorkerCall($this, validRegistrationPayload());

    $duplicate->assertStatus(409)
        ->assertJsonPath('error.code', 'WORKER_NAME_TAKEN')
        ->assertDontSee($secret);

    expect(Worker::query()->where('name', 'build-01')->count())->toBe(1)
        ->and(WorkerCredential::query()->count())->toBe(1);
});

it('rotates the credential when re-registering a revoked worker', function (): void {
    $worker = Worker::factory()->create([
        'name' => 'build-01',
        'type' => WorkerType::Build,
        'status' => WorkerStatus::Offline,
    ]);
    WorkerCredential::factory()->revoked()->create(['worker_id' => $worker->id]);

    $response = registerWorkerCall($this, validRegistrationPayload(['version' => '0.2.0']));

    $response->assertCreated()
        ->assertJsonPath('data.worker_id', $worker->id);

    $worker->refresh();

    expect($worker->status)->toBe(WorkerStatus::Online)
        ->and($worker->version)->toBe('0.2.0')
        ->and(WorkerCredential::query()->where('worker_id', $worker->id)->count())->toBe(2)
        ->and($worker->currentCredential())->not->toBeNull();

    // The rotated secret authenticates; the revoked factory secret does not.
    $newSecret = (string) $response->json('data.worker_secret');

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, $newSecret)
        ->assertOk();

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, WorkerCredentialFactory::FAKE_SECRET)
        ->assertUnauthorized();
});

it('rotates after natural expiry and preserves draining status', function (): void {
    $worker = Worker::factory()->draining()->create(['name' => 'build-01']);
    WorkerCredential::factory()->expired()->create(['worker_id' => $worker->id]);

    registerWorkerCall($this, validRegistrationPayload())
        ->assertCreated()
        ->assertJsonPath('data.worker_id', $worker->id);

    expect($worker->fresh()->status)->toBe(WorkerStatus::Draining)
        ->and($worker->currentCredential())->not->toBeNull();
});

it('keeps type immutable across rotation', function (): void {
    $worker = Worker::factory()->create([
        'name' => 'build-01',
        'type' => WorkerType::Build,
    ]);
    WorkerCredential::factory()->revoked()->create(['worker_id' => $worker->id]);

    registerWorkerCall($this, validRegistrationPayload(['type' => 'deploy']))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'WORKER_NAME_TAKEN');
});

it('rejects bad or missing bootstrap tokens with the generic 401', function (mixed $token, mixed $configured): void {
    config(['deployflow.workers.bootstrap_token' => $configured]);

    registerWorkerCall($this, validRegistrationPayload(), is_string($token) ? $token : null)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'WORKER_UNAUTHORIZED')
        ->assertJsonPath('error.message', 'Worker authentication failed.');
})->with([
    'wrong token' => ['wrong-token', 'test-bootstrap-token'],
    'missing header' => [null, 'test-bootstrap-token'],
    'unconfigured server token' => ['test-bootstrap-token', null],
    'empty server token' => ['test-bootstrap-token', ''],
]);

it('validates the registration payload', function (array $payload): void {
    registerWorkerCall($this, $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
})->with([
    'missing name' => [validRegistrationPayload(['name' => null])],
    'empty name' => [validRegistrationPayload(['name' => ''])],
    'name too long' => [validRegistrationPayload(['name' => str_repeat('a', 121)])],
    'name with spaces' => [validRegistrationPayload(['name' => 'bad name'])],
    'unknown type' => [validRegistrationPayload(['type' => 'restart'])],
    'bad version' => [validRegistrationPayload(['version' => 'latest'])],
    'non-string label' => [validRegistrationPayload(['labels' => ['host' => 42]])],
    'zero concurrency' => [validRegistrationPayload(['max_concurrency' => 0])],
    'missing capabilities' => [array_diff_key(validRegistrationPayload(), ['capabilities' => true])],
    'unknown field' => [validRegistrationPayload(['statsu' => 'online'])],
    'bad capability value' => [validRegistrationPayload(['capabilities' => ['buildkit' => 42]])],
    'duplicate capability entries' => [validRegistrationPayload(['capabilities' => ['platforms' => ['linux/amd64', 'linux/amd64']]])],
]);

it('rate-limits registration to 5 per minute per IP', function (): void {
    foreach (range(1, 5) as $index) {
        registerWorkerCall($this, validRegistrationPayload(['name' => 'build-0'.$index]))
            ->assertCreated();
    }

    registerWorkerCall($this, validRegistrationPayload(['name' => 'build-06']))
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'RATE_LIMITED');
});

it('audits worker registration at platform level without secret material (DF-033)', function (): void {
    $response = registerWorkerCall($this, validRegistrationPayload(['name' => 'audit-worker-1']));

    $response->assertCreated();

    $secret = (string) $response->json('data.worker_secret');
    $workerId = (string) $response->json('data.worker_id');

    $audit = DB::table('audit_logs')
        ->where('action', 'worker.registered')
        ->where('resource_id', $workerId)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->organization_id)->toBeNull()
        ->and($audit->actor_type)->toBe('system')
        ->and(json_decode((string) $audit->metadata, true))->toMatchArray([
            'worker_name' => 'audit-worker-1',
            'worker_type' => 'build',
            'rotated' => false,
        ])
        ->and((string) $audit->metadata)->not->toContain($secret);
});
