<?php

declare(strict_types=1);

use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

function postJobStart(
    TestCase $test,
    Worker $worker,
    string $secret,
    string $jobId,
    array $payload,
): TestResponse {
    return workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/'.$jobId.'/start',
        (string) json_encode($payload),
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    );
}

it('starts a leased build job: running, deployment cloning, build steps seeded', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create();

    postJobStart($this, $worker, $secret, $job->id, ['lease_token' => $job->lease_token])
        ->assertNoContent();

    $organization = Organization::query()->findOrFail($job->organization_id);
    useTenant($organization);

    $job->refresh();
    $deployment = $job->deployment()->firstOrFail();

    expect($job->status)->toBe(WorkerJobStatus::Running)
        ->and($deployment->status)->toBe(DeploymentStatus::Cloning)
        ->and($deployment->started_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00');

    $steps = DeploymentStep::query()
        ->where('deployment_id', $deployment->id)
        ->where('attempt', 1)
        ->get()
        ->keyBy(static fn (DeploymentStep $step): string => $step->name->value);

    expect($steps->keys()->sort()->values()->all())
        ->toBe([DeploymentStepName::Build->value, DeploymentStepName::Clone->value, DeploymentStepName::Push->value])
        ->and($steps[DeploymentStepName::Clone->value]->status)->toBe(DeploymentStepStatus::Running)
        ->and($steps[DeploymentStepName::Clone->value]->started_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00')
        ->and($steps[DeploymentStepName::Build->value]->status)->toBe(DeploymentStepStatus::Queued)
        ->and($steps[DeploymentStepName::Build->value]->started_at)->toBeNull()
        ->and($steps[DeploymentStepName::Push->value]->status)->toBe(DeploymentStepStatus::Queued)
        ->and($steps[DeploymentStepName::Push->value]->started_at)->toBeNull();
});

it('is idempotent when start is repeated for a running job', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create();

    postJobStart($this, $worker, $secret, $job->id, ['lease_token' => $job->lease_token])
        ->assertNoContent();

    $this->travel(15)->seconds();

    postJobStart($this, $worker, $secret, $job->id, ['lease_token' => $job->lease_token])
        ->assertNoContent();

    $organization = Organization::query()->findOrFail($job->organization_id);
    useTenant($organization);

    $deployment = $job->deployment()->firstOrFail();
    $steps = DeploymentStep::query()->where('deployment_id', $deployment->id)->get();

    expect($deployment->status)->toBe(DeploymentStatus::Cloning)
        ->and($deployment->started_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00')
        ->and($steps)->toHaveCount(3);

    $clone = DeploymentStep::query()
        ->where('deployment_id', $deployment->id)
        ->where('name', DeploymentStepName::Clone->value)
        ->firstOrFail();

    expect($clone->started_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00');
});

it('rejects start for the wrong worker, wrong token, expired lease, and unknown jobs (SEC-10/SEC-12)', function (): void {
    [$worker, $secret] = workerWithCredential();
    [$other, $otherSecret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create();

    // Wrong worker with the real token.
    postJobStart($this, $other, $otherSecret, $job->id, ['lease_token' => $job->lease_token])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    // Holding worker with a wrong token.
    postJobStart($this, $worker, $secret, $job->id, ['lease_token' => (string) Str::uuid()])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    // Expired lease.
    $expired = WorkerJob::factory()->leasedBy($worker)->expiredLease()->create();

    postJobStart($this, $worker, $secret, $expired->id, ['lease_token' => $expired->lease_token])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    // Unknown and malformed job ids.
    postJobStart($this, $worker, $secret, (string) Str::uuid(), ['lease_token' => (string) Str::uuid()])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    postJobStart($this, $worker, $secret, 'not-a-uuid', ['lease_token' => (string) Str::uuid()])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    $organization = Organization::query()->findOrFail($job->organization_id);
    useTenant($organization);
    $job->refresh();

    expect($job->status)->toBe(WorkerJobStatus::Leased)
        ->and($job->deployment()->firstOrFail()->status)->toBe(DeploymentStatus::Queued);
});

it('does not change a terminal deployment on start (STATE_CONFLICT)', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create();

    $organization = Organization::query()->findOrFail($job->organization_id);
    useTenant($organization);

    $job->deployment()->firstOrFail()->update([
        'status' => DeploymentStatus::Succeeded,
        'finished_at' => now(),
    ]);

    postJobStart($this, $worker, $secret, $job->id, ['lease_token' => $job->lease_token])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    useTenant($organization);

    expect($job->deployment()->firstOrFail()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Leased);
});

it('does not leak a foreign-tenant job on start', function (): void {
    [$foreignWorker, $foreignSecret] = workerWithCredential();
    [$attacker, $attackerSecret] = workerWithCredential();

    $job = WorkerJob::factory()->leasedBy($foreignWorker)->create();

    postJobStart($this, $attacker, $attackerSecret, $job->id, ['lease_token' => $job->lease_token])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST')
        ->assertJsonMissingPath('data');

    $organization = Organization::query()->findOrFail($job->organization_id);
    useTenant($organization);

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Leased);
});

it('rejects start for a non-build job with STATE_CONFLICT', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->deployJob()->leasedBy($worker)->create();

    postJobStart($this, $worker, $secret, $job->id, ['lease_token' => $job->lease_token])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    $organization = Organization::query()->findOrFail($job->organization_id);
    useTenant($organization);

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Leased)
        ->and($job->deployment()->firstOrFail()->status)->toBe(DeploymentStatus::Queued)
        ->and(DeploymentStep::query()->where('deployment_id', $job->deployment_id)->count())->toBe(0);
});

it('validates the start payload', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create();

    postJobStart($this, $worker, $secret, $job->id, [])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');

    postJobStart($this, $worker, $secret, $job->id, ['lease_token' => 'not-a-uuid'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');

    postJobStart($this, $worker, $secret, $job->id, [
        'lease_token' => $job->lease_token,
        'extra' => true,
    ])->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
});
