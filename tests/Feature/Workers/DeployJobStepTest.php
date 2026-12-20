<?php

declare(strict_types=1);

use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Enums\WorkerType;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

function deployStepCall(TestCase $test, WorkerJob $job, Worker $worker, string $secret, string $path, array $payload): TestResponse
{
    return workerSignedCall($test, 'POST', '/internal/jobs/'.$job->id.$path, (string) json_encode($payload), $worker->id, $secret);
}

function deployStepStart(TestCase $test, WorkerJob $job, Worker $worker, string $secret): TestResponse
{
    return deployStepCall($test, $job, $worker, $secret, '/start', ['lease_token' => $job->lease_token]);
}

function deployStepReport(TestCase $test, WorkerJob $job, Worker $worker, string $secret, string $step, string $status, array $extra = []): TestResponse
{
    return deployStepCall($test, $job, $worker, $secret, '/step', array_merge([
        'lease_token' => $job->lease_token,
        'step' => $step,
        'status' => $status,
        'attempt' => $job->attempts,
    ], $extra));
}

function deployStepJob($worker, WorkerJobType $type, DeploymentStatus $deploymentStatus): WorkerJob
{
    $digest = 'sha256:'.str_repeat('a', 64);
    $job = WorkerJob::factory()->leasedBy($worker)->create([
        'job_type' => $type,
        'payload' => ['outbox_id' => 'test'],
    ]);

    useTenant(Organization::query()->findOrFail($job->organization_id));
    $job->deployment->fresh()->update([
        'status' => $deploymentStatus,
        'image_uri' => 'registry.local:5000/deployflow/app@'.$digest,
        'image_digest' => $digest,
    ]);

    return $job;
}

function deployStepDeployment(WorkerJob $job): Deployment
{
    useTenant(Organization::query()->findOrFail($job->organization_id));

    return Deployment::query()->findOrFail($job->deployment_id);
}

function deployStepRow(WorkerJob $job, DeploymentStepName $name, ?int $attempt = null): ?DeploymentStep
{
    return DeploymentStep::query()
        ->where('deployment_id', $job->deployment_id)
        ->where('name', $name->value)
        ->where('attempt', $attempt ?? $job->attempts)
        ->first();
}

it('starts a deploy job: promotes pull to running and keeps deployment deploying', function (): void {
    [$worker, $secret] = workerWithCredential(['type' => WorkerType::Deploy]);
    $job = deployStepJob($worker, WorkerJobType::Deploy, DeploymentStatus::Deploying);

    deployStepStart($this, $job, $worker, $secret)->assertNoContent();

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Running)
        ->and(deployStepDeployment($job)->status)->toBe(DeploymentStatus::Deploying)
        ->and(deployStepRow($job, DeploymentStepName::Pull)?->status)->toBe(DeploymentStepStatus::Running)
        ->and(deployStepRow($job, DeploymentStepName::Deploy)?->status)->toBe(DeploymentStepStatus::Queued);
});

it('advances a queued rollback deployment straight to deploying on start', function (): void {
    [$worker, $secret] = workerWithCredential(['type' => WorkerType::Deploy]);
    $job = deployStepJob($worker, WorkerJobType::Rollback, DeploymentStatus::Queued);

    deployStepStart($this, $job, $worker, $secret)->assertNoContent();

    expect(deployStepDeployment($job)->status)->toBe(DeploymentStatus::Deploying);
});

it('reports deploy steps in order and moves the deployment to health_checking', function (): void {
    [$worker, $secret] = workerWithCredential(['type' => WorkerType::Deploy]);
    $job = deployStepJob($worker, WorkerJobType::Deploy, DeploymentStatus::Deploying);
    deployStepStart($this, $job, $worker, $secret)->assertNoContent();

    // Out of order: health_check before deploy succeeded -> 409.
    deployStepReport($this, $job, $worker, $secret, 'health_check', 'running')
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    deployStepReport($this, $job, $worker, $secret, 'pull', 'succeeded')->assertNoContent();
    deployStepReport($this, $job, $worker, $secret, 'deploy', 'running')->assertNoContent();
    deployStepReport($this, $job, $worker, $secret, 'deploy', 'succeeded')->assertNoContent();

    deployStepReport($this, $job, $worker, $secret, 'health_check', 'running')->assertNoContent();

    expect(deployStepDeployment($job)->status)->toBe(DeploymentStatus::HealthChecking);

    // Idempotent repeat is a no-op.
    deployStepReport($this, $job, $worker, $secret, 'health_check', 'running')->assertNoContent();
});

it('rejects build steps on deploy jobs and attempt mismatches', function (): void {
    [$worker, $secret] = workerWithCredential(['type' => WorkerType::Deploy]);
    $job = deployStepJob($worker, WorkerJobType::Deploy, DeploymentStatus::Deploying);
    deployStepStart($this, $job, $worker, $secret)->assertNoContent();

    deployStepReport($this, $job, $worker, $secret, 'clone', 'running')
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    deployStepReport($this, $job, $worker, $secret, 'pull', 'running', ['attempt' => 99])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');
});

it('fails a running deploy job at the deploy step and fails the deployment', function (): void {
    [$worker, $secret] = workerWithCredential(['type' => WorkerType::Deploy]);
    $job = deployStepJob($worker, WorkerJobType::Deploy, DeploymentStatus::Deploying);
    deployStepStart($this, $job, $worker, $secret)->assertNoContent();
    deployStepReport($this, $job, $worker, $secret, 'pull', 'succeeded')->assertNoContent();
    deployStepReport($this, $job, $worker, $secret, 'deploy', 'running')->assertNoContent();

    deployStepCall($this, $job, $worker, $secret, '/fail', [
        'lease_token' => $job->lease_token,
        'code' => 'CONTAINER_START_FAILED',
        'message' => 'Container failed to start.',
        'step' => 'deploy',
        'retriable' => false,
    ])->assertNoContent();

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Failed)
        ->and($job->fresh()->last_error_code)->toBe('CONTAINER_START_FAILED')
        ->and(deployStepDeployment($job)->status)->toBe(DeploymentStatus::Failed)
        ->and(deployStepRow($job, DeploymentStepName::Deploy)?->status)->toBe(DeploymentStepStatus::Failed);
});

it('rejects starting a plain deploy job on a still-queued deployment (rollback-only entry)', function (): void {
    [$worker, $secret] = workerWithCredential(['type' => WorkerType::Deploy]);
    $job = deployStepJob($worker, WorkerJobType::Deploy, DeploymentStatus::Queued);

    deployStepStart($this, $job, $worker, $secret)
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Leased);
});

it('is idempotent on a second start call and rejects step reports before start', function (): void {
    [$worker, $secret] = workerWithCredential(['type' => WorkerType::Deploy]);
    $job = deployStepJob($worker, WorkerJobType::Deploy, DeploymentStatus::Deploying);

    // Step report before start: job is leased, not running -> 409.
    deployStepReport($this, $job, $worker, $secret, 'pull', 'running')
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    deployStepStart($this, $job, $worker, $secret)->assertNoContent();
    deployStepStart($this, $job, $worker, $secret)->assertNoContent();

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Running)
        ->and(deployStepRow($job, DeploymentStepName::Pull)?->status)->toBe(DeploymentStepStatus::Running);
});

it('fails the next non-succeeded step when a late failure lands on a succeeded step', function (): void {
    [$worker, $secret] = workerWithCredential(['type' => WorkerType::Deploy]);
    $job = deployStepJob($worker, WorkerJobType::Deploy, DeploymentStatus::Deploying);
    deployStepStart($this, $job, $worker, $secret)->assertNoContent();
    deployStepReport($this, $job, $worker, $secret, 'pull', 'succeeded')->assertNoContent();

    // Late failure reported against the already-succeeded pull step must
    // attach to the next live step (deploy), never downgrade pull.
    deployStepCall($this, $job, $worker, $secret, '/fail', [
        'lease_token' => $job->lease_token,
        'code' => 'CONTAINER_START_FAILED',
        'message' => 'Container failed to start.',
        'step' => 'pull',
        'retriable' => false,
    ])->assertNoContent();

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Failed)
        ->and(deployStepRow($job, DeploymentStepName::Pull)?->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(deployStepRow($job, DeploymentStepName::Deploy)?->status)->toBe(DeploymentStepStatus::Failed)
        ->and(deployStepDeployment($job)->status)->toBe(DeploymentStatus::Failed);
});

it('seeds a fresh attempt of deploy steps when a retried job starts again', function (): void {
    [$worker, $secret] = workerWithCredential(['type' => WorkerType::Deploy]);
    $job = deployStepJob($worker, WorkerJobType::Deploy, DeploymentStatus::Deploying);
    deployStepStart($this, $job, $worker, $secret)->assertNoContent();

    // Simulate attempt 2 reclaim (reaper requeue increments at claim).
    $job->update(['status' => WorkerJobStatus::Leased, 'attempts' => 2]);
    $job = $job->fresh();

    deployStepStart($this, $job, $worker, $secret)->assertNoContent();

    expect(deployStepRow($job, DeploymentStepName::Pull, 2)?->status)->toBe(DeploymentStepStatus::Running)
        ->and(deployStepRow($job, DeploymentStepName::Activate, 2)?->status)->toBe(DeploymentStepStatus::Queued);
});

it('keeps the deployment health_checking while activate runs and succeeds', function (): void {
    [$worker, $secret] = workerWithCredential(['type' => WorkerType::Deploy]);
    $job = deployStepJob($worker, WorkerJobType::Deploy, DeploymentStatus::Deploying);
    deployStepStart($this, $job, $worker, $secret)->assertNoContent();

    deployStepReport($this, $job, $worker, $secret, 'pull', 'succeeded')->assertNoContent();
    deployStepReport($this, $job, $worker, $secret, 'deploy', 'running')->assertNoContent();
    deployStepReport($this, $job, $worker, $secret, 'deploy', 'succeeded')->assertNoContent();
    deployStepReport($this, $job, $worker, $secret, 'health_check', 'running')->assertNoContent();
    deployStepReport($this, $job, $worker, $secret, 'health_check', 'succeeded')->assertNoContent();

    expect(deployStepDeployment($job)->status)->toBe(DeploymentStatus::HealthChecking);

    deployStepReport($this, $job, $worker, $secret, 'activate', 'running')->assertNoContent();

    expect(deployStepDeployment($job)->status)->toBe(DeploymentStatus::HealthChecking);

    deployStepReport($this, $job, $worker, $secret, 'activate', 'succeeded')->assertNoContent();

    expect(deployStepRow($job, DeploymentStepName::Activate)?->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(deployStepDeployment($job)->status)->toBe(DeploymentStatus::HealthChecking);
});

it('rejects start of a queued deploy job whose deployment has no image digest', function (): void {
    [$worker, $secret] = workerWithCredential(['type' => WorkerType::Deploy]);
    $job = deployStepJob($worker, WorkerJobType::Deploy, DeploymentStatus::Queued);

    // Drop the digest the helper persisted: the deploying guard must now
    // refuse queued -> deploying, leaving job and steps untouched.
    deployStepDeployment($job)->update([
        'image_digest' => null,
        'image_uri' => null,
    ]);

    deployStepStart($this, $job, $worker, $secret)
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Leased)
        ->and(deployStepDeployment($job)->status)->toBe(DeploymentStatus::Queued)
        ->and(DeploymentStep::query()->where('deployment_id', $job->deployment_id)->count())->toBe(0);
});

it('maps a requested CANCELLED deploy failure to cancelled with live steps skipped', function (): void {
    [$worker, $secret] = workerWithCredential(['type' => WorkerType::Deploy]);
    $job = deployStepJob($worker, WorkerJobType::Deploy, DeploymentStatus::Deploying);
    deployStepStart($this, $job, $worker, $secret)->assertNoContent();

    DB::table('deployments')->where('id', $job->deployment_id)->update([
        'cancellation_requested_at' => now(),
    ]);

    deployStepCall($this, $job, $worker, $secret, '/fail', [
        'lease_token' => $job->lease_token,
        'code' => 'CANCELLED',
        'message' => 'Deployment cancelled by user.',
        'step' => 'pull',
        'retriable' => false,
    ])->assertNoContent();

    expect(deployStepDeployment($job)->status)->toBe(DeploymentStatus::Cancelled)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Failed)
        ->and(deployStepRow($job, DeploymentStepName::Pull)?->status)->toBe(DeploymentStepStatus::Skipped)
        ->and(deployStepRow($job, DeploymentStepName::Deploy)?->status)->toBe(DeploymentStepStatus::Skipped)
        ->and(deployStepRow($job, DeploymentStepName::HealthCheck)?->status)->toBe(DeploymentStepStatus::Skipped)
        ->and(deployStepRow($job, DeploymentStepName::Activate)?->status)->toBe(DeploymentStepStatus::Skipped);
});
