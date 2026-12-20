<?php

declare(strict_types=1);

use App\Domain\Organizations\Models\Organization;
use App\Domain\Workers\Enums\WorkerStatus;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerJob;
use Database\Factories\WorkerJobFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Resolvers\SchemaResolver;
use Opis\JsonSchema\SchemaLoader;
use Opis\JsonSchema\Validator;
use Tests\TestCase;

uses(RefreshDatabase::class);

function claimJobCall(TestCase $test, Worker $worker, string $secret, array $types, int $capacity): TestResponse
{
    return workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/claim',
        (string) json_encode(['types' => $types, 'capacity' => $capacity]),
        $worker->id,
        $secret,
    );
}

function claimResponseValidates(array $envelope): bool
{
    $resolver = new SchemaResolver;
    $resolver->registerProtocolDir('https', 'deployflow.internal', base_path('workers'));
    $validator = new Validator(new SchemaLoader(new SchemaParser, $resolver));
    $schema = json_decode((string) file_get_contents(base_path('workers/contracts/claim-response.schema.json')), false);

    return $validator->validate(json_decode((string) json_encode($envelope), false), $schema)->isValid();
}

it('leases the oldest claimable build job with a contract-valid payload', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->create();

    $response = claimJobCall($this, $worker, $secret, ['build'], 1);

    $response->assertOk();

    expect(claimResponseValidates($response->json()))->toBeTrue();

    useTenant(Organization::query()->findOrFail($job->organization_id));
    $job->refresh();

    expect($response->json('data.job_id'))->toBe($job->id)
        ->and($response->json('data.job_type'))->toBe('build')
        ->and($response->json('data.contract_version'))->toBe(1)
        ->and($response->json('data.attempt'))->toBe(1)
        ->and($response->json('data.max_attempts'))->toBe(3)
        ->and($response->json('data.lease_token'))->toBe($job->lease_token)
        ->and($response->json('data.source.commit_sha'))->toBe('0123456789abcdef0123456789abcdef01234567')
        ->and($job->status->value)->toBe('leased')
        ->and($job->worker_id)->toBe($worker->id)
        ->and($job->lease_expires_at?->greaterThan(now()->addSeconds(80)))->toBeTrue()
        ->and($job->lease_expires_at?->lessThanOrEqualTo(now()->addSeconds(95)))->toBeTrue();
});

it('returns 204 when nothing is claimable', function (): void {
    [$worker, $secret] = workerWithCredential();

    claimJobCall($this, $worker, $secret, ['build'], 1)
        ->assertNoContent();

    $future = WorkerJob::factory()->create(['available_at' => now()->addMinute()]);

    claimJobCall($this, $worker, $secret, ['build'], 1)
        ->assertNoContent();

    useTenant(Organization::query()->findOrFail($future->organization_id));

    expect($future->fresh()->status->value)->toBe('queued');
});

it('never returns undeclared or worker-ineligible job types', function (): void {
    [$buildWorker, $secret] = workerWithCredential();
    WorkerJob::factory()->deployJob()->create();

    // Build worker declared only deploy: worker-type eligibility excludes it.
    claimJobCall($this, $buildWorker, $secret, ['deploy'], 1)->assertNoContent();

    [$deployWorker, $deploySecret] = workerWithCredential(['type' => 'deploy']);
    WorkerJob::factory()->create();

    // Deploy worker declared only build: ineligible for build jobs.
    claimJobCall($this, $deployWorker, $deploySecret, ['build'], 1)->assertNoContent();

    // Declared rollback by deploy worker: eligible.
    $rollback = WorkerJob::factory()->deployJob()->create([
        'job_type' => 'rollback',
        'payload' => array_merge(WorkerJobFactory::deployPayload(), [
            'rollback_of_deployment_id' => '0192f102-0004-4004-8004-000000000004',
        ]),
    ]);

    $rollbackResponse = claimJobCall($this, $deployWorker, $deploySecret, ['rollback'], 1);

    $rollbackResponse->assertOk()
        ->assertJsonPath('data.job_id', $rollback->id)
        ->assertJsonPath('data.job_type', 'rollback')
        ->assertJsonPath('data.rollback_of_deployment_id', '0192f102-0004-4004-8004-000000000004');

    expect(claimResponseValidates($rollbackResponse->json()))->toBeTrue();
});

it('respects capacity from claim request and worker max_concurrency', function (): void {
    [$worker, $secret] = workerWithCredential();

    $first = WorkerJob::factory()->create();

    claimJobCall($this, $worker, $secret, ['build'], 1)
        ->assertOk()
        ->assertJsonPath('data.job_id', $first->id);

    // max_concurrency is 1: a second claim returns nothing.
    $second = WorkerJob::factory()->create();
    claimJobCall($this, $worker, $secret, ['build'], 3)->assertNoContent();

    // Raising max_concurrency to 2 lets the worker hold two leases.
    $worker->update(['max_concurrency' => 2]);

    claimJobCall($this, $worker, $secret, ['build'], 2)
        ->assertOk()
        ->assertJsonPath('data.job_id', $second->id);
});

it('claims nothing while draining', function (): void {
    [$worker, $secret] = workerWithCredential(['status' => WorkerStatus::Draining]);
    WorkerJob::factory()->create();

    claimJobCall($this, $worker, $secret, ['build'], 1)->assertNoContent();
});

it('claims the oldest job first and increments attempts', function (): void {
    [$worker, $secret] = workerWithCredential();

    $older = WorkerJob::factory()->create(['attempts' => 1, 'created_at' => now()->subMinutes(10)]);
    $newer = WorkerJob::factory()->create(['created_at' => now()->subMinutes(1)]);

    $response = claimJobCall($this, $worker, $secret, ['build'], 1);

    $response->assertOk()
        ->assertJsonPath('data.job_id', $older->id)
        ->assertJsonPath('data.attempt', 2);

    useTenant(Organization::query()->findOrFail($newer->organization_id));

    expect($newer->fresh()->status->value)->toBe('queued');
});

it('validates the claim request', function (): void {
    [$worker, $secret] = workerWithCredential();

    workerSignedCall($this, 'POST', '/internal/jobs/claim', '{"types":[],"capacity":1}', $worker->id, $secret)
        ->assertUnprocessable();

    workerSignedCall($this, 'POST', '/internal/jobs/claim', '{"types":["restart"],"capacity":1}', $worker->id, $secret)
        ->assertUnprocessable();

    workerSignedCall($this, 'POST', '/internal/jobs/claim', '{"types":["build"],"capacity":0}', $worker->id, $secret)
        ->assertUnprocessable();
});
