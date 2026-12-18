<?php

declare(strict_types=1);

use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * @return array{0: Worker, 1: string, 2: WorkerJob}
 */
function stepTestStartedBuildJob(TestCase $test): array
{
    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create();

    workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/'.$job->id.'/start',
        (string) json_encode(['lease_token' => $job->lease_token]),
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    )->assertNoContent();

    return [$worker, $secret, $job];
}

function postJobStep(
    TestCase $test,
    Worker $worker,
    string $secret,
    string $jobId,
    array $payload,
): TestResponse {
    return workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/'.$jobId.'/step',
        (string) json_encode($payload),
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    );
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function stepTestPayload(WorkerJob $job, string $step, string $status, array $extra = []): array
{
    return array_merge([
        'lease_token' => $job->lease_token,
        'step' => $step,
        'status' => $status,
        'attempt' => $job->attempts,
    ], $extra);
}

function stepTestDeployment(WorkerJob $job): Deployment
{
    useTenant(Organization::query()->findOrFail($job->organization_id));

    return Deployment::query()->findOrFail($job->deployment_id);
}

function stepTestStep(WorkerJob $job, DeploymentStepName $name): DeploymentStep
{
    return DeploymentStep::query()
        ->where('deployment_id', $job->deployment_id)
        ->where('attempt', $job->attempts)
        ->where('name', $name->value)
        ->firstOrFail();
}

it('reports the full clone -> build -> push progression and advances the deployment', function (): void {
    [$worker, $secret, $job] = stepTestStartedBuildJob($this);

    // Idempotent repeat of the seeded clone running step.
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'running'))
        ->assertNoContent();

    // Clone succeeds.
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'succeeded'))
        ->assertNoContent();

    expect(stepTestStep($job, DeploymentStepName::Clone)->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(stepTestStep($job, DeploymentStepName::Clone)->finished_at)->not->toBeNull()
        ->and(stepTestDeployment($job)->status)->toBe(DeploymentStatus::Cloning);

    // Build starts: cloning -> building.
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'build', 'running'))
        ->assertNoContent();

    expect(stepTestStep($job, DeploymentStepName::Build)->status)->toBe(DeploymentStepStatus::Running)
        ->and(stepTestStep($job, DeploymentStepName::Build)->started_at)->not->toBeNull()
        ->and(stepTestDeployment($job)->status)->toBe(DeploymentStatus::Building);

    // Build succeeds.
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'build', 'succeeded'))
        ->assertNoContent();

    expect(stepTestStep($job, DeploymentStepName::Build)->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(stepTestStep($job, DeploymentStepName::Build)->finished_at)->not->toBeNull();

    // Push starts: building -> pushing.
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'push', 'running'))
        ->assertNoContent();

    expect(stepTestStep($job, DeploymentStepName::Push)->status)->toBe(DeploymentStepStatus::Running)
        ->and(stepTestStep($job, DeploymentStepName::Push)->started_at)->not->toBeNull()
        ->and(stepTestDeployment($job)->status)->toBe(DeploymentStatus::Pushing);

    // Push succeeds; deployment stays pushing until complete (DF-019).
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'push', 'succeeded'))
        ->assertNoContent();

    expect(stepTestStep($job, DeploymentStepName::Push)->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(stepTestStep($job, DeploymentStepName::Push)->finished_at)->not->toBeNull()
        ->and(stepTestDeployment($job)->status)->toBe(DeploymentStatus::Pushing);
});

it('treats exact repeated step reports as idempotent no-ops', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    [$worker, $secret, $job] = stepTestStartedBuildJob($this);

    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'succeeded'))
        ->assertNoContent();
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'build', 'running'))
        ->assertNoContent();

    $startedAt = stepTestStep($job, DeploymentStepName::Build)->started_at?->toIso8601String();

    $this->travel(20)->seconds();

    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'build', 'running'))
        ->assertNoContent();

    expect(stepTestStep($job, DeploymentStepName::Build)->started_at?->toIso8601String())->toBe($startedAt);

    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'build', 'succeeded'))
        ->assertNoContent();
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'build', 'succeeded'))
        ->assertNoContent();

    expect(stepTestStep($job, DeploymentStepName::Build)->finished_at?->toIso8601String())
        ->toBe('2026-12-18T12:00:20+00:00');
});

it('rejects out-of-order steps, invalid attempts, and non-build steps with STATE_CONFLICT', function (): void {
    [$worker, $secret, $job] = stepTestStartedBuildJob($this);

    // Build before clone succeeds.
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'build', 'running'))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    // Push before build.
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'push', 'running'))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    // Step outside the build sequence for a build job.
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'pull', 'running'))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    // Wrong attempt number.
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'succeeded', ['attempt' => 2]))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    // Skipping running: clone queued? it is running, so try build succeeded
    // after clone succeeded but without build running.
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'succeeded'))
        ->assertNoContent();

    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'build', 'succeeded'))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect(stepTestStep($job, DeploymentStepName::Build)->status)->toBe(DeploymentStepStatus::Queued);
});

it('rejects step reports for a job that has not started', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create();

    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'running'))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');
});

it('records failed step reports with validated error codes', function (): void {
    [$worker, $secret, $job] = stepTestStartedBuildJob($this);

    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'failed', [
        'error_code' => 'GIT_CLONE_FAILED',
    ]))->assertNoContent();

    $clone = stepTestStep($job, DeploymentStepName::Clone);

    useTenant(Organization::query()->findOrFail($job->organization_id));

    expect($clone->status)->toBe(DeploymentStepStatus::Failed)
        ->and($clone->error_code)->toBe('GIT_CLONE_FAILED')
        ->and($clone->finished_at)->not->toBeNull()
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Running);
});

it('replaces unknown or out-of-stage step error codes with INTERNAL_ERROR', function (): void {
    $logged = [];

    Log::listen(function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });

    [$worker, $secret, $job] = stepTestStartedBuildJob($this);

    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'failed', [
        'error_code' => 'NOPE_FAILED',
    ]))->assertNoContent();

    expect(stepTestStep($job, DeploymentStepName::Clone)->error_code)->toBe('INTERNAL_ERROR');

    $records = implode("\n", $logged);

    expect($records)->toContain('NOPE_FAILED')
        ->and($records)->toContain('clone');

    [$secondWorker, $secondSecret, $secondJob] = stepTestStartedBuildJob($this);

    // BUILD_FAILED is a valid code, but not for the clone step.
    postJobStep($this, $secondWorker, $secondSecret, $secondJob->id, stepTestPayload($secondJob, 'clone', 'failed', [
        'error_code' => 'BUILD_FAILED',
    ]))->assertNoContent();

    expect(stepTestStep($secondJob, DeploymentStepName::Clone)->error_code)->toBe('INTERNAL_ERROR');
});

it('requires error_code when reporting a failed step', function (): void {
    [$worker, $secret, $job] = stepTestStartedBuildJob($this);

    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'failed'))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');

    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'failed', [
        'error_code' => null,
    ]))->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
});

it('rejects step reports from the wrong worker, wrong token, or expired lease (SEC-10/SEC-12)', function (): void {
    [$worker, $secret, $job] = stepTestStartedBuildJob($this);
    [$other, $otherSecret] = workerWithCredential();

    postJobStep($this, $other, $otherSecret, $job->id, stepTestPayload($job, 'clone', 'succeeded'))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'succeeded', [
        'lease_token' => (string) Str::uuid(),
    ]))->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    // Expire the live lease.
    $organization = Organization::query()->findOrFail($job->organization_id);
    useTenant($organization);
    $job->update(['lease_expires_at' => now()->subMinute()]);

    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'succeeded'))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');
});

it('stores safe step metadata and rejects secret keys, paths, traversal, and oversize metadata', function (): void {
    [$worker, $secret, $job] = stepTestStartedBuildJob($this);

    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'succeeded', [
        'metadata' => ['digest_progress' => 0.4, 'context' => 'app/api'],
    ]))->assertNoContent();

    expect(stepTestStep($job, DeploymentStepName::Clone)->metadata)
        ->toEqual(['digest_progress' => 0.4, 'context' => 'app/api']);
});

it('rejects unsafe step metadata with 422', function (array $metadata): void {
    [$worker, $secret, $job] = stepTestStartedBuildJob($this);

    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'running', [
        'metadata' => $metadata,
    ]))->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
})->with([
    'secret key' => [['api_token' => 'ghp_example-value']],
    'nested secret key' => [['nested' => ['password' => 'hunter2']]],
    'credential key' => [['registry_credential' => 'abc']],
    'private key' => [['private-key' => 'abc']],
    'absolute unix path' => [['path' => '/etc/passwd']],
    'absolute windows path' => [['path' => 'C:\\Windows\\System32']],
    'parent traversal' => [['path' => '../secrets.json']],
    'inner traversal segment' => [['path' => 'a/../b']],
    'windows traversal segment' => [['path' => 'a\\..\\b']],
    'bare traversal segment' => [['path' => '..']],
    'trailing traversal segment' => [['path' => 'a/..']],
    'oversize' => [['blob' => str_repeat('a', 4097)]],
]);

it('accepts metadata values containing non-traversal double dots', function (): void {
    [$worker, $secret, $job] = stepTestStartedBuildJob($this);

    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'succeeded', [
        'metadata' => ['version' => '1..2'],
    ]))->assertNoContent();

    expect(stepTestStep($job, DeploymentStepName::Clone)->metadata)->toBe(['version' => '1..2']);
});

it('resumes a reclaimed attempt 2 while the deployment is already building without a 409', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    [$worker, $secret, $job] = stepTestStartedBuildJob($this);

    // Attempt 1 progresses clone succeeded + build running, so the deployment
    // is already building before the worker crashes.
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'clone', 'succeeded'))->assertNoContent();
    postJobStep($this, $worker, $secret, $job->id, stepTestPayload($job, 'build', 'running'))->assertNoContent();

    expect(stepTestDeployment($job)->status)->toBe(DeploymentStatus::Building);

    // Simulated requeue: the same job row is claimed as attempt 2 by a new worker.
    [$retryWorker, $retrySecret] = workerWithCredential();
    $retryToken = (string) Str::uuid();
    $this->travel(10)->seconds();

    useTenant(Organization::query()->findOrFail($job->organization_id));

    $job->update([
        'status' => WorkerJobStatus::Leased,
        'attempts' => 2,
        'worker_id' => $retryWorker->id,
        'lease_token' => $retryToken,
        'lease_expires_at' => now()->addSeconds(90),
    ]);

    workerSignedCall(
        $this,
        'POST',
        '/internal/jobs/'.$job->id.'/start',
        (string) json_encode(['lease_token' => $retryToken]),
        $retryWorker->id,
        $retrySecret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    )->assertNoContent();

    $retryJob = $job->fresh();

    expect($retryJob->status)->toBe(WorkerJobStatus::Running)
        ->and(stepTestDeployment($retryJob)->status)->toBe(DeploymentStatus::Building)
        ->and(DeploymentStep::query()->where('deployment_id', $retryJob->deployment_id)->where('attempt', 2)->count())->toBe(3)
        ->and(stepTestStep($retryJob, DeploymentStepName::Clone)->status)->toBe(DeploymentStepStatus::Running)
        ->and(stepTestStep($retryJob, DeploymentStepName::Clone)->started_at?->toIso8601String())->toBe('2026-12-18T12:00:10+00:00')
        ->and(stepTestStep($retryJob, DeploymentStepName::Build)->status)->toBe(DeploymentStepStatus::Queued);

    $retryPayload = static fn (string $step, string $status): array => [
        'lease_token' => $retryToken,
        'step' => $step,
        'status' => $status,
        'attempt' => 2,
    ];

    // Clone running is a seeded repeat; clone succeeds without moving the
    // deployment backwards to cloning.
    postJobStep($this, $retryWorker, $retrySecret, $retryJob->id, $retryPayload('clone', 'running'))->assertNoContent();
    postJobStep($this, $retryWorker, $retrySecret, $retryJob->id, $retryPayload('clone', 'succeeded'))->assertNoContent();

    expect(stepTestDeployment($retryJob)->status)->toBe(DeploymentStatus::Building);

    // Build running/succeeded on an already-building deployment must not 409.
    postJobStep($this, $retryWorker, $retrySecret, $retryJob->id, $retryPayload('build', 'running'))->assertNoContent();
    postJobStep($this, $retryWorker, $retrySecret, $retryJob->id, $retryPayload('build', 'succeeded'))->assertNoContent();

    expect(stepTestStep($retryJob, DeploymentStepName::Clone)->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(stepTestStep($retryJob, DeploymentStepName::Build)->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(stepTestStep($retryJob, DeploymentStepName::Push)->status)->toBe(DeploymentStepStatus::Queued)
        ->and(stepTestDeployment($retryJob)->status)->toBe(DeploymentStatus::Building);
});

it('validates the step report payload against the contract shape', function (): void {
    [$worker, $secret, $job] = stepTestStartedBuildJob($this);

    $invalidPayloads = [
        [],
        stepTestPayload($job, 'restart', 'running'),
        stepTestPayload($job, 'clone', 'queued'),
        stepTestPayload($job, 'clone', 'skipped'),
        stepTestPayload($job, 'clone', 'running', ['attempt' => 0]),
        stepTestPayload($job, 'clone', 'failed', ['error_code' => 'A'.str_repeat('B', 64)]),
        stepTestPayload($job, 'clone', 'running', ['unexpected' => true]),
    ];

    foreach ($invalidPayloads as $payload) {
        postJobStep($this, $worker, $secret, $job->id, $payload)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }
});
