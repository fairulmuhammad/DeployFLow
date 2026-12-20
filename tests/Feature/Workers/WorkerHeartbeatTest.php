<?php

declare(strict_types=1);

use App\Domain\Workers\Actions\MarkOfflineWorkers;
use App\Domain\Workers\Enums\WorkerStatus;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerCredential;
use Carbon\CarbonImmutable;
use Database\Factories\WorkerCredentialFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * @return array{0: Worker, 1: string}
 */
function workerWithCredential(array $workerState = [], array $credentialState = []): array
{
    $worker = Worker::factory()->create($workerState);
    WorkerCredential::factory()->create(array_merge(
        ['worker_id' => $worker->id],
        $credentialState,
    ));

    return [$worker, WorkerCredentialFactory::FAKE_SECRET];
}

it('accepts a signed heartbeat and stamps liveness', function (): void {
    [$worker, $secret] = workerWithCredential([
        'last_heartbeat_at' => now()->subMinutes(10),
    ]);

    $response = workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, $secret);

    $response->assertOk()
        ->assertJsonPath('data.worker_id', $worker->id)
        ->assertJsonPath('data.status', 'online');

    $worker->refresh();

    expect($worker->last_heartbeat_at)->not->toBeNull()
        ->and($worker->last_heartbeat_at?->greaterThan(now()->subMinute()))->toBeTrue()
        ->and($worker->currentCredential()?->last_used_at)->not->toBeNull();
});

it('refreshes registration fields supplied in the heartbeat', function (): void {
    [$worker, $secret] = workerWithCredential();

    $body = (string) json_encode([
        'version' => '0.2.0',
        'capabilities' => ['buildkit' => 'rootless', 'platforms' => ['linux/arm64']],
        'labels' => ['host' => 'df-host-2'],
        'max_concurrency' => 3,
    ]);

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', $body, $worker->id, $secret)
        ->assertOk();

    $worker->refresh();

    expect($worker->version)->toBe('0.2.0')
        ->and($worker->capabilities)->toBe(['buildkit' => 'rootless', 'platforms' => ['linux/arm64']])
        ->and($worker->labels)->toBe(['host' => 'df-host-2'])
        ->and($worker->max_concurrency)->toBe(3);
});

it('pins the canonical string: a leading-slash path signature fails', function (): void {
    [$worker, $secret] = workerWithCredential();

    workerSignedCall(
        $this,
        'POST',
        '/internal/workers/heartbeat',
        '{}',
        $worker->id,
        $secret,
        leadingSlashInCanonical: true,
    )->assertUnauthorized()
        ->assertJsonPath('error.code', 'WORKER_UNAUTHORIZED');
});

it('rejects a bad signature with the generic 401 envelope', function (): void {
    [$worker] = workerWithCredential();

    $response = workerSignedCall(
        $this,
        'POST',
        '/internal/workers/heartbeat',
        '{}',
        $worker->id,
        'dfw_wrong-secret-value',
    );

    $response->assertUnauthorized()
        ->assertJsonPath('error.code', 'WORKER_UNAUTHORIZED')
        ->assertJsonPath('error.message', 'Worker authentication failed.')
        ->assertJsonMissingPath('error.details');
});

it('rejects a replayed request (nonce reuse, SEC-11)', function (): void {
    [$worker, $secret] = workerWithCredential();

    $nonce = (string) Str::uuid();
    $timestamp = (string) now()->timestamp;

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, $secret, $timestamp, $nonce)
        ->assertOk();

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, $secret, $timestamp, $nonce)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'WORKER_UNAUTHORIZED');
});

it('does not burn a nonce on a failed signature', function (): void {
    [$worker, $secret] = workerWithCredential();

    $nonce = (string) Str::uuid();
    $timestamp = (string) now()->timestamp;

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, 'dfw_wrong-secret-value', $timestamp, $nonce)
        ->assertUnauthorized();

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, $secret, $timestamp, $nonce)
        ->assertOk();
});

it('rejects timestamps outside the skew window', function (): void {
    // Frozen clock: real elapsed time would drift ±301s cases across the boundary.
    $this->travelTo(CarbonImmutable::now());

    [$worker, $secret] = workerWithCredential();

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, $secret, (string) (now()->timestamp - 301))
        ->assertUnauthorized();

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, $secret, (string) (now()->timestamp + 301))
        ->assertUnauthorized();
});

it('rejects unknown workers, missing headers, and dead credentials', function (): void {
    [$worker, $secret] = workerWithCredential();

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', (string) Str::uuid(), $secret)
        ->assertUnauthorized();

    $this->call('POST', '/internal/workers/heartbeat', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'WORKER_UNAUTHORIZED');

    [$revokedWorker, $revokedSecret] = workerWithCredential([], []);
    WorkerCredential::query()->where('worker_id', $revokedWorker->id)->update(['revoked_at' => now()]);

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $revokedWorker->id, $revokedSecret)
        ->assertUnauthorized();

    [$expiredWorker] = workerWithCredential([], []);
    WorkerCredential::query()->where('worker_id', $expiredWorker->id)->update(['expires_at' => now()->subDay()]);

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $expiredWorker->id, $secret)
        ->assertUnauthorized();
});

it('revives an offline worker via heartbeat but keeps draining workers draining', function (): void {
    [$offline, $secret] = workerWithCredential(['status' => WorkerStatus::Offline]);

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $offline->id, $secret)
        ->assertOk()
        ->assertJsonPath('data.status', 'online');

    [$draining] = workerWithCredential(['status' => WorkerStatus::Draining]);

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $draining->id, $secret)
        ->assertOk()
        ->assertJsonPath('data.status', 'draining');
});

it('validates heartbeat fields', function (): void {
    [$worker, $secret] = workerWithCredential();

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{"max_concurrency":0}', $worker->id, $secret)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{"version":"latest"}', $worker->id, $secret)
        ->assertUnprocessable();
});

it('marks stale online workers offline and leaves the rest alone', function (): void {
    $stale = Worker::factory()->staleHeartbeat()->create();
    $fresh = Worker::factory()->create();
    $drainingStale = Worker::factory()->draining()->staleHeartbeat()->create();
    $offlineStale = Worker::factory()->offline()->staleHeartbeat()->create();
    $neverHeartbeated = Worker::factory()->create([
        'last_heartbeat_at' => null,
        'created_at' => now()->subMinutes(5),
    ]);

    $count = app(MarkOfflineWorkers::class)->execute();

    expect($count)->toBe(2)
        ->and($stale->fresh()->status)->toBe(WorkerStatus::Offline)
        ->and($neverHeartbeated->fresh()->status)->toBe(WorkerStatus::Offline)
        ->and($fresh->fresh()->status)->toBe(WorkerStatus::Online)
        ->and($drainingStale->fresh()->status)->toBe(WorkerStatus::Draining)
        ->and($offlineStale->fresh()->status)->toBe(WorkerStatus::Offline);
});

it('rejects replay with an upper-cased worker UUID (canonical nonce key)', function (): void {
    [$worker, $secret] = workerWithCredential();

    $nonce = (string) Str::uuid();
    $timestamp = (string) now()->timestamp;

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, $secret, $timestamp, $nonce)
        ->assertOk();

    // Same captured request, UUID case flipped: PostgreSQL resolves the same
    // row and the signature still verifies (worker id is not signed), so the
    // nonce key must use the canonical id or this replay would succeed.
    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', Str::upper($worker->id), $secret, $timestamp, $nonce)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'WORKER_UNAUTHORIZED');
});

it('accepts the same nonce for different workers (per-worker namespace)', function (): void {
    [$first, $firstSecret] = workerWithCredential();
    [$second, $secondSecret] = workerWithCredential();

    $nonce = (string) Str::uuid();
    $timestamp = (string) now()->timestamp;

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $first->id, $firstSecret, $timestamp, $nonce)
        ->assertOk();

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $second->id, $secondSecret, $timestamp, $nonce)
        ->assertOk();
});

it('accepts timestamps exactly at the skew boundary', function (): void {
    $this->travelTo(CarbonImmutable::now());

    [$worker, $secret] = workerWithCredential();

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, $secret, (string) (now()->timestamp - 300))
        ->assertOk();

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, $secret, (string) (now()->timestamp + 300))
        ->assertOk();
});

it('clears capabilities when the heartbeat sends an empty map', function (): void {
    [$worker, $secret] = workerWithCredential();

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{"capabilities":{}}', $worker->id, $secret)
        ->assertOk();

    expect($worker->fresh()->capabilities)->toBe([]);
});

it('rejects unknown heartbeat fields and bad capability values', function (): void {
    [$worker, $secret] = workerWithCredential();

    $unknownField = workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{"statsu":"online"}', $worker->id, $secret);

    $unknownField->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');

    expect($unknownField->json('error.details.statsu'))->toBeArray()->not->toBeEmpty();

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{"capabilities":{"buildkit":42}}', $worker->id, $secret)
        ->assertUnprocessable();

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{"capabilities":{"platforms":["linux/amd64","linux/amd64"]}}', $worker->id, $secret)
        ->assertUnprocessable();
});

it('treats a credential expiring exactly now as expired', function (): void {
    [$worker, $secret] = workerWithCredential([], ['expires_at' => now()]);

    $credential = $worker->currentCredential();

    expect($credential)->toBeNull()
        ->and(WorkerCredential::query()->where('worker_id', $worker->id)->firstOrFail()->isExpired())->toBeTrue();

    workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, $secret)
        ->assertUnauthorized();
});

it('does not count successful calls toward the failed-auth bucket', function (): void {
    [$worker, $secret] = workerWithCredential();

    // 65 > the 60/min failed-auth cap: if successes consumed the bucket
    // the tail of this loop would 429. They must not (DF-020 residual).
    foreach (range(1, 65) as $index) {
        $response = workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, $secret);

        if ($index === 65) {
            $response->assertOk();
        }
    }
});

it('rate-limits failed authentication per IP', function (): void {
    [$worker] = workerWithCredential();

    $lastStatus = null;

    foreach (range(1, 61) as $index) {
        $response = workerSignedCall($this, 'POST', '/internal/workers/heartbeat', '{}', $worker->id, 'dfw_wrong-secret-value');
        $lastStatus = $response->getStatusCode();

        if ($index === 1) {
            $response->assertUnauthorized();
        }
    }

    expect($lastStatus)->toBe(429);
});
