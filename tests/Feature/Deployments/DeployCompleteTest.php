<?php

declare(strict_types=1);

use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Enums\ReleaseSlot;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Deployments\Models\Release;
use App\Domain\Deployments\PayloadBuilders\DeployJobPayloadBuilder;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerCredential;
use App\Domain\Workers\Models\WorkerJob;
use Carbon\CarbonImmutable;
use Database\Factories\WorkerCredentialFactory;
use Database\Factories\WorkerJobFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

function dc025Digest(string $char = 'a'): string
{
    return 'sha256:'.str_repeat($char, 64);
}

function dc025ImageUri(string $digest): string
{
    return 'registry.local:5000/deployflow/app@'.$digest;
}

/**
 * @return array{0: Worker, 1: string}
 */
function dc025WorkerWithCredential(): array
{
    $worker = Worker::factory()->create();
    WorkerCredential::factory()->create(['worker_id' => $worker->id]);

    return [$worker, WorkerCredentialFactory::FAKE_SECRET];
}

function dc025Deployment(array $attributes = []): Deployment
{
    $digest = dc025Digest('a');

    $deployment = Deployment::factory()->create(array_merge([
        'status' => DeploymentStatus::HealthChecking,
        'image_uri' => dc025ImageUri($digest),
        'image_digest' => $digest,
    ], $attributes));

    useTenant(Organization::query()->findOrFail($deployment->organization_id));

    return $deployment;
}

/**
 * A further deployment in the same environment (the factory always
 * provisions a fresh organization/application/environment).
 */
function dc025NextDeployment(Deployment $previous, array $attributes = []): Deployment
{
    $digest = dc025Digest('b');

    $deployment = Deployment::query()->create(array_merge([
        'organization_id' => $previous->organization_id,
        'application_id' => $previous->application_id,
        'environment_id' => $previous->environment_id,
        'trigger_type' => 'manual',
        'commit_sha' => sha1((string) Str::uuid()),
        'branch' => 'main',
        'status' => DeploymentStatus::HealthChecking,
        'image_uri' => dc025ImageUri($digest),
        'image_digest' => $digest,
    ], $attributes));

    useTenant(Organization::query()->findOrFail($deployment->organization_id));

    return $deployment;
}

/**
 * @param  array<string, DeploymentStepStatus>  $statusByName
 */
function dc025DeploySteps(Deployment $deployment, array $statusByName = [], int $attempt = 1): void
{
    foreach (['pull', 'deploy', 'health_check', 'activate'] as $name) {
        $status = $statusByName[$name] ?? DeploymentStepStatus::Succeeded;

        DeploymentStep::query()->create([
            'deployment_id' => $deployment->id,
            'name' => $name,
            'attempt' => $attempt,
            'status' => $status,
            'started_at' => CarbonImmutable::now(),
            'finished_at' => $status === DeploymentStepStatus::Succeeded ? CarbonImmutable::now() : null,
            'error_code' => null,
            'metadata' => [],
        ]);
    }
}

function dc025RunningJob(Worker $worker, Deployment $deployment, WorkerJobType $jobType = WorkerJobType::Deploy): WorkerJob
{
    return WorkerJob::factory()->leasedBy($worker)->create([
        'deployment_id' => $deployment->id,
        'job_type' => $jobType,
        'payload' => WorkerJobFactory::deployPayload(),
        'status' => WorkerJobStatus::Running,
        'max_attempts' => 2,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function dc025Payload(WorkerJob $job, array $overrides = []): array
{
    return array_merge([
        'lease_token' => $job->lease_token,
        'slot' => 'green',
        'container_id' => 'container-abc123',
        'health' => ['status' => 'succeeded', 'attempts' => 3],
    ], $overrides);
}

function dc025PostComplete(TestCase $test, Worker $worker, string $secret, string $jobId, array $payload): TestResponse
{
    $response = workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/'.$jobId.'/complete',
        (string) json_encode($payload),
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    );

    // The HTTP kernel flushes the scoped TenantContext between
    // requests; restore the job's tenant so post-call scoped
    // assertions (Release/Deployment) work.
    $organizationId = DB::table('worker_jobs')->where('id', $jobId)->value('organization_id');

    if (is_string($organizationId)) {
        app(TenantContext::class)->for($organizationId);
    }

    return $response;
}

/**
 * @return array{0: Worker, 1: string, 2: Deployment, 3: WorkerJob}
 */
function dc025ReadyDeploy(WorkerJobType $jobType = WorkerJobType::Deploy): array
{
    [$worker, $secret] = dc025WorkerWithCredential();
    $deployment = dc025Deployment();
    dc025DeploySteps($deployment);
    $job = dc025RunningJob($worker, $deployment, $jobType);

    return [$worker, $secret, $deployment, $job];
}

it('activates the first release on green and succeeds the deployment', function (): void {
    [$worker, $secret, $deployment, $job] = dc025ReadyDeploy();

    dc025PostComplete($this, $worker, $secret, $job->id, dc025Payload($job))->assertNoContent();

    $release = Release::query()->where('deployment_id', $deployment->id)->firstOrFail();
    $fresh = $deployment->fresh();
    $job->refresh();

    expect($release->slot)->toBe(ReleaseSlot::Green)
        ->and($release->status->value)->toBe('active')
        ->and($release->image_digest)->toBe(dc025Digest('a'))
        ->and($release->image_uri)->toBe(dc025ImageUri(dc025Digest('a')))
        ->and($release->environment_id)->toBe($deployment->environment_id)
        ->and($release->organization_id)->toBe($deployment->organization_id)
        ->and($release->activated_at)->not->toBeNull()
        ->and($release->deactivated_at)->toBeNull()
        ->and($fresh->status)->toBe(DeploymentStatus::Succeeded)
        ->and($fresh->finished_at)->not->toBeNull()
        ->and($job->status)->toBe(WorkerJobStatus::Completed)
        ->and($job->lease_token)->toBeNull()
        ->and($job->lease_expires_at)->toBeNull();

    // State-machine event (I-7).
    $event = DB::table('deployment_events')
        ->where('deployment_id', $deployment->id)
        ->where('message', 'health_checking → succeeded')
        ->first();

    expect($event)->not->toBeNull()
        ->and($event->type)->toBe('status_changed');

    // Audit row carries keys only — no secret material anywhere.
    $audit = DB::table('audit_logs')
        ->where('action', 'deployment.succeeded')
        ->where('resource_type', 'Deployment')
        ->where('resource_id', $deployment->id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->organization_id)->toBe($deployment->organization_id)
        ->and($audit->actor_id)->toBeNull();

    $metadata = json_decode((string) $audit->metadata, true);

    expect(array_keys($metadata))->toEqualCanonicalizing(['slot', 'container_id', 'health_attempts', 'job_type'])
        ->and($metadata['slot'])->toBe('green')
        ->and($metadata['container_id'])->toBe('container-abc123')
        ->and($metadata['health_attempts'])->toBe(3)
        ->and($metadata['job_type'])->toBe('deploy');

    // FT-02 funnel (DF-031 review): the success path never writes a
    // deployment.failed audit row.
    expect(DB::table('audit_logs')->where('action', 'deployment.failed')->where('resource_id', $deployment->id)->count())->toBe(0);
});

it('flips to the idle slot and deactivates the previous active release', function (): void {
    [$worker, $secret, $deployment, $job] = dc025ReadyDeploy();
    dc025PostComplete($this, $worker, $secret, $job->id, dc025Payload($job))->assertNoContent();

    $next = dc025NextDeployment($deployment);
    dc025DeploySteps($next);
    $nextJob = dc025RunningJob($worker, $next);

    dc025PostComplete($this, $worker, $secret, $nextJob->id, dc025Payload($nextJob, [
        'slot' => 'blue',
        'container_id' => 'container-next',
    ]))->assertNoContent();

    $previous = Release::query()->where('deployment_id', $deployment->id)->firstOrFail();
    $current = Release::query()->where('deployment_id', $next->id)->firstOrFail();

    expect($current->slot)->toBe(ReleaseSlot::Blue)
        ->and($current->status->value)->toBe('active')
        ->and($current->activated_at)->not->toBeNull()
        ->and($previous->status->value)->toBe('inactive')
        ->and($previous->deactivated_at)->not->toBeNull()
        ->and($next->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and(Release::query()->where('environment_id', $deployment->environment_id)
            ->where('status', 'active')->count())->toBe(1);
});

it('rejects repeating the active slot with STATE_CONFLICT and no release changes', function (): void {
    [$worker, $secret, $deployment, $job] = dc025ReadyDeploy();
    dc025PostComplete($this, $worker, $secret, $job->id, dc025Payload($job))->assertNoContent();

    $next = dc025NextDeployment($deployment);
    dc025DeploySteps($next);
    $nextJob = dc025RunningJob($worker, $next);

    // Green is active; a green report is not the idle slot.
    dc025PostComplete($this, $worker, $secret, $nextJob->id, dc025Payload($nextJob, [
        'slot' => 'green',
    ]))->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect(Release::query()->where('environment_id', $deployment->environment_id)->count())->toBe(1)
        ->and(Release::query()->where('status', 'active')->firstOrFail()->deployment_id)->toBe($deployment->id)
        ->and($next->fresh()->status)->toBe(DeploymentStatus::HealthChecking)
        ->and($nextJob->fresh()->status)->toBe(WorkerJobStatus::Running);
});

it('rejects completion when the activate step has not succeeded', function (): void {
    [$worker, $secret] = dc025WorkerWithCredential();
    $deployment = dc025Deployment();
    dc025DeploySteps($deployment, ['activate' => DeploymentStepStatus::Running]);
    $job = dc025RunningJob($worker, $deployment);

    dc025PostComplete($this, $worker, $secret, $job->id, dc025Payload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::HealthChecking)
        ->and(Release::query()->where('deployment_id', $deployment->id)->count())->toBe(0);
});

it('rejects completion when the health_check step has not succeeded', function (): void {
    [$worker, $secret] = dc025WorkerWithCredential();
    $deployment = dc025Deployment();
    dc025DeploySteps($deployment, ['health_check' => DeploymentStepStatus::Running]);
    $job = dc025RunningJob($worker, $deployment);

    dc025PostComplete($this, $worker, $secret, $job->id, dc025Payload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::HealthChecking)
        ->and(Release::query()->where('deployment_id', $deployment->id)->count())->toBe(0);
});

it('rejects completion when the deployment is not health_checking', function (): void {
    [$worker, $secret] = dc025WorkerWithCredential();
    $deployment = dc025Deployment(['status' => DeploymentStatus::Deploying]);
    dc025DeploySteps($deployment);
    $job = dc025RunningJob($worker, $deployment);

    dc025PostComplete($this, $worker, $secret, $job->id, dc025Payload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Deploying)
        ->and(Release::query()->where('deployment_id', $deployment->id)->count())->toBe(0);
});

it('rejects completion for a wrong worker and for an expired lease', function (): void {
    [$worker, $secret, $deployment, $job] = dc025ReadyDeploy();
    [$other, $otherSecret] = dc025WorkerWithCredential();

    dc025PostComplete($this, $other, $otherSecret, $job->id, dc025Payload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    useTenant(Organization::query()->findOrFail($job->organization_id));
    DB::table('worker_jobs')->where('id', $job->id)
        ->update(['lease_expires_at' => CarbonImmutable::now()->subMinute()]);

    dc025PostComplete($this, $worker, $secret, $job->id, dc025Payload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::HealthChecking)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Running)
        ->and(Release::query()->where('deployment_id', $deployment->id)->count())->toBe(0);
});

it('replays an identical completion as a no-op and rejects a different container', function (): void {
    [$worker, $secret, $deployment, $job] = dc025ReadyDeploy();
    $leaseToken = $job->lease_token;

    dc025PostComplete($this, $worker, $secret, $job->id, dc025Payload($job))->assertNoContent();

    // Identical replay (the lease was cleared, so the original
    // token is reused, as a retrying agent would).
    dc025PostComplete($this, $worker, $secret, $job->id, dc025Payload($job, [
        'lease_token' => $leaseToken,
    ]))->assertNoContent();

    expect(Release::query()->where('deployment_id', $deployment->id)->count())->toBe(1)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded);

    dc025PostComplete($this, $worker, $secret, $job->id, dc025Payload($job, [
        'lease_token' => $leaseToken,
        'container_id' => 'a-different-container',
    ]))->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect(Release::query()->where('deployment_id', $deployment->id)->count())->toBe(1);
});

it('rejects a replay when the succeeded audit evidence is missing (L1)', function (): void {
    [$worker, $secret, $deployment, $job] = dc025ReadyDeploy();
    $leaseToken = $job->lease_token;

    dc025PostComplete($this, $worker, $secret, $job->id, dc025Payload($job))->assertNoContent();

    // Activation writes the audit row atomically with the release,
    // so its absence means corrupt/pruned evidence: the replay is
    // an honest mismatch, not a silent no-op.
    DB::table('audit_logs')
        ->where('action', 'deployment.succeeded')
        ->where('resource_id', $deployment->id)
        ->delete();

    dc025PostComplete($this, $worker, $secret, $job->id, dc025Payload($job, [
        'lease_token' => $leaseToken,
    ]))->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect(Release::query()->where('deployment_id', $deployment->id)->count())->toBe(1)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded);
});

it('completes a rollback job identically', function (): void {
    [$worker, $secret, $deployment, $job] = dc025ReadyDeploy(WorkerJobType::Rollback);

    expect($job->job_type)->toBe(WorkerJobType::Rollback);

    dc025PostComplete($this, $worker, $secret, $job->id, dc025Payload($job))->assertNoContent();

    $release = Release::query()->where('deployment_id', $deployment->id)->firstOrFail();

    expect($release->status->value)->toBe('active')
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Completed);

    $metadata = json_decode((string) DB::table('audit_logs')
        ->where('action', 'deployment.succeeded')
        ->where('resource_id', $deployment->id)
        ->value('metadata'), true);

    expect($metadata['job_type'])->toBe('rollback');
});

it('validates the deploy completion shape as a union with the build shape', function (): void {
    [$worker, $secret, $deployment, $job] = dc025ReadyDeploy();

    $bothShapes = dc025Payload($job, [
        'image_uri' => dc025ImageUri(dc025Digest('a')),
        'image_digest' => dc025Digest('a'),
        'steps' => [['name' => 'clone', 'status' => 'succeeded']],
    ]);

    $deployWithSteps = dc025Payload($job, [
        'steps' => [['name' => 'clone', 'status' => 'succeeded']],
    ]);

    $deployWithImageDigest = dc025Payload($job, [
        'image_digest' => dc025Digest('a'),
    ]);

    $missingContainer = dc025Payload($job);
    unset($missingContainer['container_id']);

    $badHealthStatus = dc025Payload($job, [
        'health' => ['status' => 'failed', 'attempts' => 3],
    ]);

    $neitherShape = ['lease_token' => $job->lease_token];

    // Null values count as absent (L2): they claim no shape.
    $nullSlot = dc025Payload($job, ['slot' => null]);

    $nullContainer = dc025Payload($job, ['container_id' => null]);

    $nullImageUri = [
        'lease_token' => $job->lease_token,
        'image_uri' => null,
        'image_digest' => dc025Digest('a'),
        'steps' => [
            ['name' => 'clone', 'status' => 'succeeded'],
            ['name' => 'build', 'status' => 'succeeded'],
            ['name' => 'push', 'status' => 'succeeded'],
        ],
    ];

    $nullImageDigest = [
        'lease_token' => $job->lease_token,
        'image_uri' => dc025ImageUri(dc025Digest('a')),
        'image_digest' => null,
        'steps' => [
            ['name' => 'clone', 'status' => 'succeeded'],
            ['name' => 'build', 'status' => 'succeeded'],
            ['name' => 'push', 'status' => 'succeeded'],
        ],
    ];

    foreach ([$bothShapes, $deployWithSteps, $deployWithImageDigest, $missingContainer, $badHealthStatus, $neitherShape, $nullSlot, $nullContainer, $nullImageUri, $nullImageDigest] as $payload) {
        dc025PostComplete($this, $worker, $secret, $job->id, $payload)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::HealthChecking)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Running)
        ->and(Release::query()->where('deployment_id', $deployment->id)->count())->toBe(0);
});

it('emits the active release as previous_release for the next deploy payload', function (): void {
    [$worker, $secret, $deployment, $job] = dc025ReadyDeploy();

    $before = app(DeployJobPayloadBuilder::class)->build($deployment, (string) Str::uuid7());

    expect($before['strategy']['previous_release'])->toBeNull();

    dc025PostComplete($this, $worker, $secret, $job->id, dc025Payload($job))->assertNoContent();

    $release = Release::query()->where('deployment_id', $deployment->id)->firstOrFail();
    $next = dc025NextDeployment($deployment);

    $payload = app(DeployJobPayloadBuilder::class)->build($next, (string) Str::uuid7());

    expect($payload['strategy']['previous_release'])->toBe([
        'release_id' => $release->id,
        'slot' => 'green',
        'image_uri' => dc025ImageUri(dc025Digest('a')),
    ]);
});
