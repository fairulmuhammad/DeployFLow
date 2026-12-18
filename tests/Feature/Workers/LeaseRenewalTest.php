<?php

declare(strict_types=1);

use App\Domain\Organizations\Models\Organization;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

function renewLeaseCall(TestCase $test, Worker $worker, string $secret, string $jobId, string $body): TestResponse
{
    return workerSignedCall($test, 'POST', '/internal/jobs/'.$jobId.'/heartbeat', $body, $worker->id, $secret);
}

it('renews a live lease and extends its expiry', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create();

    $response = renewLeaseCall($this, $worker, $secret, $job->id, (string) json_encode(['lease_token' => $job->lease_token]));

    $response->assertOk()
        ->assertJsonPath('data.cancel_requested', false)
        ->assertJsonPath('data.cancel_deadline', null);

    useTenant(Organization::query()->findOrFail($job->organization_id));
    $job->refresh();

    expect($response->json('data.lease_expires_at'))->toBe($job->lease_expires_at?->toIso8601String())
        ->and($job->lease_expires_at?->greaterThan(now()->addSeconds(80)))->toBeTrue();
});

it('renews a running job lease as well as a leased one', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create(['status' => WorkerJobStatus::Running]);

    renewLeaseCall($this, $worker, $secret, $job->id, (string) json_encode(['lease_token' => $job->lease_token]))
        ->assertOk()
        ->assertJsonPath('data.cancel_requested', false);
});

it('rejects renewal by another worker holding a stolen token (SEC-12)', function (): void {
    [$worker, $secret] = workerWithCredential();
    [$other, $otherSecret] = workerWithCredential();

    $job = WorkerJob::factory()->leasedBy($worker)->create();

    renewLeaseCall($this, $other, $otherSecret, $job->id, (string) json_encode(['lease_token' => $job->lease_token]))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');
});

it('rejects renewal with a wrong token from the holding worker (SEC-12)', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create();

    renewLeaseCall($this, $worker, $secret, $job->id, (string) json_encode(['lease_token' => (string) Str::uuid()]))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');
});

it('rejects renewal after the lease expired (SEC-10)', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->expiredLease()->create();

    renewLeaseCall($this, $worker, $secret, $job->id, (string) json_encode(['lease_token' => $job->lease_token]))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');
});

it('rejects renewal for unknown and malformed job ids with 409, not 500', function (): void {
    [$worker, $secret] = workerWithCredential();

    renewLeaseCall($this, $worker, $secret, (string) Str::uuid(), (string) json_encode(['lease_token' => (string) Str::uuid()]))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    renewLeaseCall($this, $worker, $secret, 'not-a-uuid', (string) json_encode(['lease_token' => (string) Str::uuid()]))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');
});

it('reports cancellation requested on the deployment with a deadline', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create();

    useTenant(Organization::query()->findOrFail($job->organization_id));

    $requestedAt = now();
    $job->deployment->update(['cancellation_requested_at' => $requestedAt]);

    $response = renewLeaseCall($this, $worker, $secret, $job->id, (string) json_encode(['lease_token' => $job->lease_token]));

    $response->assertOk()
        ->assertJsonPath('data.cancel_requested', true)
        ->assertJsonPath('data.cancel_deadline', $requestedAt->addSeconds(120)->toIso8601String());
});

it('validates the renewal payload', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create();

    renewLeaseCall($this, $worker, $secret, $job->id, '{}')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');

    renewLeaseCall($this, $worker, $secret, $job->id, '{"lease_token":"not-a-uuid"}')
        ->assertUnprocessable();

    renewLeaseCall($this, $worker, $secret, $job->id, (string) json_encode([
        'lease_token' => $job->lease_token,
        'progress' => ['step' => 'restart', 'percent' => 30],
    ]))->assertUnprocessable();
});
