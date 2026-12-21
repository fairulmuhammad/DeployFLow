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
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerCredential;
use App\Domain\Workers\Models\WorkerJob;
use App\Infrastructure\Registry\FakeRegistryGateway;
use App\Infrastructure\Registry\RegistryGateway;
use Carbon\CarbonImmutable;
use Database\Factories\WorkerCredentialFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

function completeTestDigest(string $char = 'a'): string
{
    return 'sha256:'.str_repeat($char, 64);
}

function completeTestImageUri(string $digest, string $host = 'registry.local:5000', string $repository = 'acme/api'): string
{
    // Default repository matches WorkerJobFactory::buildPayload()'s
    // image.repository so payload binding passes.
    return $host.'/'.$repository.'@'.$digest;
}

/**
 * @return array{0: Worker, 1: string}
 */
function completeTestWorkerWithCredential(): array
{
    $worker = Worker::factory()->create();
    WorkerCredential::factory()->create(['worker_id' => $worker->id]);

    return [$worker, WorkerCredentialFactory::FAKE_SECRET];
}

function completeTestBindFake(?FakeRegistryGateway $fake = null): FakeRegistryGateway
{
    config(['deployflow.registry.allowed_hosts' => ['registry.local:5000', 'ghcr.io']]);

    $fake ??= new FakeRegistryGateway;
    app()->instance(RegistryGateway::class, $fake);

    return $fake;
}

function postJobComplete(
    TestCase $test,
    Worker $worker,
    string $secret,
    string $jobId,
    array $payload,
): TestResponse {
    return workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/'.$jobId.'/complete',
        (string) json_encode($payload),
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    );
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function completeTestPayload(WorkerJob $job, array $overrides = []): array
{
    $digest = completeTestDigest('a');

    return array_merge([
        'lease_token' => $job->lease_token,
        'image_uri' => completeTestImageUri($digest),
        'image_digest' => $digest,
        'steps' => [
            ['name' => 'clone', 'status' => 'succeeded'],
            ['name' => 'build', 'status' => 'succeeded'],
            ['name' => 'push', 'status' => 'succeeded'],
        ],
    ], $overrides);
}

function completeTestReportStep(
    TestCase $test,
    WorkerJob $job,
    Worker $worker,
    string $secret,
    string $step,
    string $status,
): TestResponse {
    return workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/'.$job->id.'/step',
        (string) json_encode([
            'lease_token' => $job->lease_token,
            'step' => $step,
            'status' => $status,
            'attempt' => $job->attempts,
        ]),
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    );
}

/**
 * Started job whose clone/build steps succeeded and whose push step
 * succeeded (or is still running when $pushSucceeded is false), leaving
 * the deployment in `pushing`.
 */
/**
 * @param  array<string, mixed>|null  $jobAttributes
 */
function completeTestReadyJob(TestCase $test, Worker $worker, string $secret, bool $pushSucceeded = true, ?array $jobAttributes = null): WorkerJob
{
    $job = WorkerJob::factory()->leasedBy($worker)->create($jobAttributes ?? []);

    workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/'.$job->id.'/start',
        (string) json_encode(['lease_token' => $job->lease_token]),
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    )->assertNoContent();

    completeTestReportStep($test, $job, $worker, $secret, 'clone', 'succeeded')->assertNoContent();
    completeTestReportStep($test, $job, $worker, $secret, 'build', 'running')->assertNoContent();
    completeTestReportStep($test, $job, $worker, $secret, 'build', 'succeeded')->assertNoContent();
    completeTestReportStep($test, $job, $worker, $secret, 'push', 'running')->assertNoContent();

    if ($pushSucceeded) {
        completeTestReportStep($test, $job, $worker, $secret, 'push', 'succeeded')->assertNoContent();
    }

    return $job;
}

function completeTestDeployment(WorkerJob $job): Deployment
{
    useTenant(Organization::query()->findOrFail($job->organization_id));

    return Deployment::query()->findOrFail($job->deployment_id);
}

function completeTestStep(WorkerJob $job, DeploymentStepName $name): DeploymentStep
{
    return DeploymentStep::query()
        ->where('deployment_id', $job->deployment_id)
        ->where('attempt', $job->attempts)
        ->where('name', $name->value)
        ->firstOrFail();
}

it('completes a verified build, persists the artifact, and moves to deploying', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);
    $digest = completeTestDigest('a');
    $fake->setDigest(completeTestImageUri($digest), $digest);

    $cloneFinishedAt = completeTestStep($job, DeploymentStepName::Clone)->finished_at?->toIso8601String();
    $pushFinishedAt = completeTestStep($job, DeploymentStepName::Push)->finished_at?->toIso8601String();

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))->assertNoContent();

    $deployment = completeTestDeployment($job);
    $job->refresh();

    // Deployment rows are tenant-scoped; the deploy-job absence check
    // goes through the (already tenant-bound) query below.
    $deployJobs = WorkerJob::query()
        ->where('deployment_id', $job->deployment_id)
        ->where('job_type', WorkerJobType::Deploy->value)
        ->count();

    expect($deployment->status)->toBe(DeploymentStatus::Deploying)
        ->and($deployment->image_uri)->toBe(completeTestImageUri($digest))
        ->and($deployment->image_digest)->toBe($digest)
        ->and($deployment->failure_code)->toBeNull()
        ->and($job->status)->toBe(WorkerJobStatus::Completed)
        ->and($job->lease_token)->toBeNull()
        ->and($job->lease_expires_at)->toBeNull()
        ->and($job->last_error_code)->toBeNull()
        ->and($deployJobs)->toBe(0)
        ->and(completeTestStep($job, DeploymentStepName::Clone)->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(completeTestStep($job, DeploymentStepName::Clone)->finished_at?->toIso8601String())->toBe($cloneFinishedAt)
        ->and(completeTestStep($job, DeploymentStepName::Build)->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(completeTestStep($job, DeploymentStepName::Push)->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(completeTestStep($job, DeploymentStepName::Push)->finished_at?->toIso8601String())->toBe($pushFinishedAt)
        ->and(completeTestStep($job, DeploymentStepName::Push)->error_code)->toBeNull();
});

it('completes when the push step is still running and stamps it succeeded', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret, pushSucceeded: false);
    $digest = completeTestDigest('a');
    $fake->setDigest($digest, $digest);

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))->assertNoContent();

    expect(completeTestDeployment($job)->status)->toBe(DeploymentStatus::Deploying)
        ->and(completeTestStep($job, DeploymentStepName::Push)->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(completeTestStep($job, DeploymentStepName::Push)->finished_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00');
});

it('treats an identical replay after completion as an idempotent 204', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);
    $digest = completeTestDigest('a');
    $fake->setDigest(completeTestImageUri($digest), $digest);
    $leaseToken = $job->lease_token;

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))->assertNoContent();

    $deployment = completeTestDeployment($job);
    $job->refresh();
    $push = completeTestStep($job, DeploymentStepName::Push);
    $pushFinishedAt = $push->finished_at?->toIso8601String();
    $deploymentUpdatedAt = $deployment->updated_at?->toIso8601String();
    $callsAfterFirstCompletion = count($fake->calls);

    $this->travel(30)->seconds();

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job, [
        'lease_token' => $leaseToken,
    ]))->assertNoContent();

    // The replay is answered from the completed state: the registry
    // must not be consulted again.
    expect($fake->calls)->toHaveCount($callsAfterFirstCompletion);

    $after = completeTestDeployment($job);
    $job->refresh();

    expect($after->status)->toBe(DeploymentStatus::Deploying)
        ->and($after->image_digest)->toBe($digest)
        ->and($after->updated_at?->toIso8601String())->toBe($deploymentUpdatedAt)
        ->and($job->status)->toBe(WorkerJobStatus::Completed)
        ->and(completeTestStep($job, DeploymentStepName::Push)->finished_at?->toIso8601String())->toBe($pushFinishedAt);
});

it('rejects a completed job replayed with a different digest as STATE_CONFLICT', function (): void {
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);
    $digest = completeTestDigest('a');
    $otherDigest = completeTestDigest('b');
    $fake->setDigest(completeTestImageUri($digest), $digest);
    $leaseToken = $job->lease_token;

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))->assertNoContent();

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job, [
        'lease_token' => $leaseToken,
        'image_uri' => completeTestImageUri($otherDigest),
        'image_digest' => $otherDigest,
    ]))->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect(completeTestDeployment($job)->image_digest)->toBe($digest);
});

it('rejects completion for a wrong worker, wrong token, and expired lease', function (): void {
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);
    [$other, $otherSecret] = completeTestWorkerWithCredential();

    postJobComplete($this, $other, $otherSecret, $job->id, completeTestPayload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job, [
        'lease_token' => (string) Str::uuid(),
    ]))->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    useTenant(Organization::query()->findOrFail($job->organization_id));
    $job->update(['lease_expires_at' => now()->subMinute()]);

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    $deployment = completeTestDeployment($job);
    $job->refresh();

    expect($deployment->status)->toBe(DeploymentStatus::Pushing)
        ->and($deployment->image_digest)->toBeNull()
        ->and($deployment->failure_code)->toBeNull()
        ->and($job->status)->toBe(WorkerJobStatus::Running)
        ->and(completeTestStep($job, DeploymentStepName::Push)->status)->toBe(DeploymentStepStatus::Succeeded)
        // Lease pre-check runs before verification: no registry call
        // may be triggered by requests that fail lease validation.
        ->and($fake->calls)->toHaveCount(0);
});

it('fails the deployment with DIGEST_MISMATCH when the registry resolves a different digest', function (): void {
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);
    $fake->setDigest(completeTestImageUri(completeTestDigest('a')), completeTestDigest('b'));

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))->assertNoContent();

    $deployment = completeTestDeployment($job);
    $job->refresh();

    $deployJobs = WorkerJob::query()
        ->where('deployment_id', $job->deployment_id)
        ->where('job_type', WorkerJobType::Deploy->value)
        ->count();

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_code)->toBe('DIGEST_MISMATCH')
        ->and($deployment->image_digest)->toBeNull()
        ->and($job->status)->toBe(WorkerJobStatus::Failed)
        ->and($job->last_error_code)->toBe('DIGEST_MISMATCH')
        ->and($job->lease_token)->toBeNull()
        ->and($deployJobs)->toBe(0)
        ->and(completeTestStep($job, DeploymentStepName::Push)->status)->toBe(DeploymentStepStatus::Failed)
        ->and(completeTestStep($job, DeploymentStepName::Push)->error_code)->toBe('DIGEST_MISMATCH')
        ->and(completeTestStep($job, DeploymentStepName::Clone)->status)->toBe(DeploymentStepStatus::Succeeded);

    // FT-02 (DF-031): verification failures audit deployment.failed.
    expect(DB::table('audit_logs')->where('action', 'deployment.failed')->where('resource_id', $job->deployment_id)->count())->toBe(1)
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'deployment.failed')->where('resource_id', $job->deployment_id)->value('metadata'), true))->toMatchArray([
            'failure_code' => 'DIGEST_MISMATCH',
            'source' => 'registry_verification',
        ]);
});

it('fails with DIGEST_MISMATCH when manifest_sha256 disagrees with the resolved digest', function (): void {
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);
    $fake->setDigest(completeTestImageUri(completeTestDigest('a')), completeTestDigest('a'));

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job, [
        'manifest_sha256' => completeTestDigest('b'),
    ]))->assertNoContent();

    $deployment = completeTestDeployment($job);

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_code)->toBe('DIGEST_MISMATCH')
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Failed);
});

it('fails with DIGEST_MISMATCH when the manifest is missing from the registry', function (): void {
    completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);

    // No entry in the fake: the manifest resolves to null (404).
    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))->assertNoContent();

    $deployment = completeTestDeployment($job);

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_code)->toBe('DIGEST_MISMATCH')
        ->and(completeTestStep($job, DeploymentStepName::Push)->status)->toBe(DeploymentStepStatus::Failed);
});

it('fails with REGISTRY_AUTH_FAILED when the registry rejects credentials', function (): void {
    $fake = completeTestBindFake();
    $fake->failWithAuth();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))->assertNoContent();

    expect(completeTestDeployment($job)->failure_code)->toBe('REGISTRY_AUTH_FAILED')
        ->and(completeTestDeployment($job)->status)->toBe(DeploymentStatus::Failed)
        ->and($job->fresh()->last_error_code)->toBe('REGISTRY_AUTH_FAILED')
        ->and(completeTestStep($job, DeploymentStepName::Push)->error_code)->toBe('REGISTRY_AUTH_FAILED');
});

it('fails with REGISTRY_UNAVAILABLE when the registry cannot be reached', function (): void {
    $fake = completeTestBindFake();
    $fake->failWithUnavailable();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))->assertNoContent();

    expect(completeTestDeployment($job)->failure_code)->toBe('REGISTRY_UNAVAILABLE')
        ->and($job->fresh()->last_error_code)->toBe('REGISTRY_UNAVAILABLE')
        ->and(completeTestStep($job, DeploymentStepName::Push)->error_code)->toBe('REGISTRY_UNAVAILABLE')
        // Bounded retry exhausted: exactly 3 resolve attempts.
        ->and($fake->calls)->toHaveCount(3);
});

it('rejects a non-allowlisted registry host without changing state', function (): void {
    completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);
    $digest = completeTestDigest('a');

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job, [
        'image_uri' => completeTestImageUri($digest, 'evil.example.com'),
    ]))->assertStatus(422)
        ->assertJsonPath('error.code', 'REGISTRY_NOT_ALLOWED');

    $deployment = completeTestDeployment($job);

    expect($deployment->status)->toBe(DeploymentStatus::Pushing)
        ->and($deployment->failure_code)->toBeNull()
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Running)
        ->and(completeTestStep($job, DeploymentStepName::Push)->status)->toBe(DeploymentStepStatus::Succeeded);
});

it('rejects a URI digest that differs from image_digest as IMAGE_REFERENCE_INVALID', function (): void {
    completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job, [
        // image_digest stays sha256:aaa…; the URI pins a different digest.
        'image_uri' => completeTestImageUri(completeTestDigest('b')),
    ]))->assertStatus(422)
        ->assertJsonPath('error.code', 'IMAGE_REFERENCE_INVALID');

    $deployment = completeTestDeployment($job);

    expect($deployment->status)->toBe(DeploymentStatus::Pushing)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Running);
});

it('rejects an incomplete reported step set with STATE_CONFLICT', function (): void {
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);
    $fake->setDigest(completeTestImageUri(completeTestDigest('a')), completeTestDigest('a'));

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job, [
        'steps' => [
            ['name' => 'clone', 'status' => 'succeeded'],
            ['name' => 'build', 'status' => 'succeeded'],
        ],
    ]))->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect(completeTestDeployment($job)->status)->toBe(DeploymentStatus::Pushing)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Running);
});

it('rejects completion when the database push step has not run', function (): void {
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();

    $job = WorkerJob::factory()->leasedBy($worker)->create();
    workerSignedCall(
        $this,
        'POST',
        '/internal/jobs/'.$job->id.'/start',
        (string) json_encode(['lease_token' => $job->lease_token]),
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    )->assertNoContent();
    completeTestReportStep($this, $job, $worker, $secret, 'clone', 'succeeded')->assertNoContent();
    completeTestReportStep($this, $job, $worker, $secret, 'build', 'running')->assertNoContent();
    completeTestReportStep($this, $job, $worker, $secret, 'build', 'succeeded')->assertNoContent();

    $fake->setDigest(completeTestImageUri(completeTestDigest('a')), completeTestDigest('a'));

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect(completeTestDeployment($job)->status)->toBe(DeploymentStatus::Building)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Running);
});

it('rejects completion for a job that has not started with STATE_CONFLICT', function (): void {
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create();
    $fake->setDigest(completeTestImageUri(completeTestDigest('a')), completeTestDigest('a'));

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Leased);
});

it('validates the completion payload', function (): void {
    completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);

    $invalidPayloads = [
        completeTestPayload($job, ['unexpected' => true]),
        completeTestPayload($job, ['lease_token' => 'not-a-uuid']),
        completeTestPayload($job, ['image_digest' => 'sha256:abc']),
        completeTestPayload($job, ['image_uri' => 'registry.local:5000/deployflow/app']),
        // SEC-18 (DF-033): a mutable tag where a digest is required.
        completeTestPayload($job, ['image_uri' => 'registry.local:5000/deployflow/app:v1.2.3']),
        completeTestPayload($job, ['manifest_sha256' => 'not-a-digest']),
        completeTestPayload($job, [
            'steps' => [
                ['name' => 'clone', 'status' => 'running'],
                ['name' => 'build', 'status' => 'succeeded'],
                ['name' => 'push', 'status' => 'succeeded'],
            ],
        ]),
        completeTestPayload($job, [
            'steps' => [
                ['name' => 'clone', 'status' => 'succeeded'],
                ['name' => 'clone', 'status' => 'succeeded'],
                ['name' => 'push', 'status' => 'succeeded'],
            ],
        ]),
        completeTestPayload($job, [
            'steps' => [
                ['name' => 'clone', 'status' => 'succeeded', 'surprise' => true],
                ['name' => 'build', 'status' => 'succeeded'],
                ['name' => 'push', 'status' => 'succeeded'],
            ],
        ]),
        completeTestPayload($job, ['steps' => []]),
    ];

    foreach ($invalidPayloads as $payload) {
        postJobComplete($this, $worker, $secret, $job->id, $payload)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    expect(completeTestDeployment($job)->status)->toBe(DeploymentStatus::Pushing)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Running);
});

it('succeeds when the registry is unavailable once and then verifies', function (): void {
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);
    $digest = completeTestDigest('a');
    $fake->setDigest(completeTestImageUri($digest), $digest);
    $fake->failUnavailableTimes(1);

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))->assertNoContent();

    expect(completeTestDeployment($job)->status)->toBe(DeploymentStatus::Deploying)
        ->and(completeTestDeployment($job)->image_digest)->toBe($digest)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Completed)
        ->and($fake->calls)->toHaveCount(2);
});

it('rejects a reported image that does not match the job payload image', function (): void {
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    // Factory payload binds image.registry=registry.local:5000 and
    // image.repository=acme/api; reporting a different (allowlisted,
    // verifiable) repository must be rejected before verification.
    $job = completeTestReadyJob($this, $worker, $secret);
    $digest = completeTestDigest('a');
    $reportedUri = completeTestImageUri($digest, repository: 'other/repo');
    $fake->setDigest($reportedUri, $digest);

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job, [
        'image_uri' => $reportedUri,
    ]))->assertStatus(422)
        ->assertJsonPath('error.code', 'IMAGE_REFERENCE_INVALID');

    $deployment = completeTestDeployment($job);

    expect($deployment->status)->toBe(DeploymentStatus::Pushing)
        ->and($deployment->image_digest)->toBeNull()
        ->and($deployment->image_uri)->toBeNull()
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Running)
        ->and($fake->calls)->toHaveCount(0);
});

it('skips payload binding when the job payload has no image entry', function (): void {
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret, jobAttributes: ['payload' => []]);
    $digest = completeTestDigest('a');
    $reportedUri = completeTestImageUri($digest, repository: 'deployflow/app');
    $fake->setDigest($reportedUri, $digest);

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job, [
        'image_uri' => $reportedUri,
    ]))->assertNoContent();

    expect(completeTestDeployment($job)->status)->toBe(DeploymentStatus::Deploying)
        ->and(completeTestDeployment($job)->image_digest)->toBe($digest);
});

it('rejects a verified completion when the deployment is already deploying', function (): void {
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);
    $digest = completeTestDigest('a');
    $existingDigest = completeTestDigest('b');
    $fake->setDigest(completeTestImageUri($digest), $digest);

    useTenant(Organization::query()->findOrFail($job->organization_id));
    $job->deployment()->firstOrFail()->update([
        'status' => DeploymentStatus::Deploying,
        'image_digest' => $existingDigest,
        'image_uri' => completeTestImageUri($existingDigest),
    ]);

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    $deployment = completeTestDeployment($job);

    expect($deployment->status)->toBe(DeploymentStatus::Deploying)
        ->and($deployment->image_digest)->toBe($existingDigest)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Running);
});

it('writes the deploy_requested outbox row and status event on verified completion, once (DF-021)', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);
    $digest = completeTestDigest('a');
    $fake->setDigest(completeTestImageUri($digest), $digest);

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))->assertNoContent();

    $row = DB::table('outbox_messages')
        ->where('aggregate_id', $job->deployment_id)
        ->where('event_type', 'deployment.deploy_requested')
        ->first();

    expect($row)->not->toBeNull()
        ->and($row->aggregate_type)->toBe('Deployment')
        ->and($row->status)->toBe('pending');

    $payload = json_decode((string) $row->payload, true);

    expect($payload)->toMatchArray([
        'deployment_id' => $job->deployment_id,
        'organization_id' => $job->organization_id,
        'image_uri' => completeTestImageUri($digest),
        'image_digest' => $digest,
    ]);

    $event = DB::table('deployment_events')
        ->where('deployment_id', $job->deployment_id)
        ->where('message', 'pushing → deploying')
        ->first();

    expect($event)->not->toBeNull()
        ->and($event->type)->toBe('status_changed');

    // Idempotent replay writes no second outbox row.
    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))->assertNoContent();

    expect(DB::table('outbox_messages')
        ->where('aggregate_id', $job->deployment_id)
        ->where('event_type', 'deployment.deploy_requested')
        ->count())->toBe(1);
});

it('writes no deploy_requested outbox row on digest mismatch (DF-021)', function (): void {
    $fake = completeTestBindFake();
    [$worker, $secret] = completeTestWorkerWithCredential();
    $job = completeTestReadyJob($this, $worker, $secret);
    $digest = completeTestDigest('a');
    $fake->setDigest(completeTestImageUri($digest), completeTestDigest('b'));

    postJobComplete($this, $worker, $secret, $job->id, completeTestPayload($job))->assertNoContent();

    expect(completeTestDeployment($job)->status)->toBe(DeploymentStatus::Failed)
        ->and(DB::table('outbox_messages')
            ->where('aggregate_id', $job->deployment_id)
            ->where('event_type', 'deployment.deploy_requested')
            ->count())->toBe(0);
});
