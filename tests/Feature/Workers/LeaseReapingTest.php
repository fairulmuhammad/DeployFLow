<?php

declare(strict_types=1);

use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Workers\Actions\ReapExpiredLeases;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Models\WorkerJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

it('requeues expired leases with backoff and leaves live leases alone', function (): void {
    [$worker] = workerWithCredential();

    $expired = WorkerJob::factory()->leasedBy($worker)->expiredLease()->create();
    $live = WorkerJob::factory()->leasedBy($worker)->create();
    $queued = WorkerJob::factory()->create();

    $count = app(ReapExpiredLeases::class)->execute();

    useTenant(Organization::query()->findOrFail($expired->organization_id));

    expect($count)->toBe(1)
        ->and($expired->fresh()->status)->toBe(WorkerJobStatus::Queued)
        ->and($expired->fresh()->worker_id)->toBeNull()
        ->and($expired->fresh()->lease_token)->toBeNull()
        ->and($expired->fresh()->last_error_code)->toBe('LEASE_EXPIRED')
        ->and($expired->fresh()->available_at->greaterThan(now()))->toBeTrue()
        ->and($live->fresh()->status)->toBe(WorkerJobStatus::Leased)
        ->and($queued->fresh()->status)->toBe(WorkerJobStatus::Queued);
});

it('fails exhausted jobs and their deployments with WORKER_LOST', function (): void {
    [$worker] = workerWithCredential();

    $job = WorkerJob::factory()->leasedBy($worker)->expiredLease()->create([
        'attempts' => 3,
        'max_attempts' => 3,
    ]);

    $count = app(ReapExpiredLeases::class)->execute();

    useTenant(Organization::query()->findOrFail($job->organization_id));

    expect($count)->toBe(1)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Failed)
        ->and($job->fresh()->last_error_code)->toBe('WORKER_LOST')
        ->and($job->deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($job->deployment->fresh()->failure_code)->toBe('WORKER_LOST')
        ->and($job->deployment->fresh()->finished_at)->not->toBeNull();
});

it('fails the exhausted job but leaves a terminal deployment untouched', function (): void {
    [$worker] = workerWithCredential();

    $job = WorkerJob::factory()->leasedBy($worker)->expiredLease()->create([
        'attempts' => 3,
        'max_attempts' => 3,
    ]);

    useTenant(Organization::query()->findOrFail($job->organization_id));
    $job->deployment->update([
        'status' => DeploymentStatus::Succeeded,
        'finished_at' => now(),
    ]);

    expect(app(ReapExpiredLeases::class)->execute())->toBe(1);

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Failed)
        ->and($job->deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($job->deployment->fresh()->failure_code)->toBeNull();
});

it('cancels instead of requeueing when cancellation was requested (DF-021 review residual)', function (): void {
    [$worker] = workerWithCredential();

    $job = WorkerJob::factory()->leasedBy($worker)->expiredLease()->create([
        'status' => WorkerJobStatus::Running,
        'attempts' => 1,
        'max_attempts' => 3,
    ]);

    useTenant(Organization::query()->findOrFail($job->organization_id));
    $deployment = $job->deployment->fresh();
    $deployment->update([
        'status' => DeploymentStatus::Building,
        'cancellation_requested_at' => now(),
    ]);
    $step = DeploymentStep::factory()->create([
        'deployment_id' => $deployment->id,
        'name' => DeploymentStepName::Build,
        'attempt' => 1,
        'status' => DeploymentStepStatus::Running,
    ]);

    expect(app(ReapExpiredLeases::class)->execute())->toBe(1);

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Cancelled)
        ->and($job->fresh()->last_error_code)->toBe('CANCELLED')
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Cancelled)
        ->and($deployment->fresh()->finished_at)->not->toBeNull()
        ->and($step->fresh()->status)->toBe(DeploymentStepStatus::Skipped);
});

it('skips live steps when an exhausted cancel-requested deployment is cancelled by the reaper', function (): void {
    [$worker] = workerWithCredential();

    $job = WorkerJob::factory()->leasedBy($worker)->expiredLease()->create([
        'attempts' => 3,
        'max_attempts' => 3,
    ]);

    useTenant(Organization::query()->findOrFail($job->organization_id));
    $deployment = $job->deployment->fresh();
    $deployment->update([
        'status' => DeploymentStatus::Building,
        'cancellation_requested_at' => now(),
    ]);
    $step = DeploymentStep::factory()->create([
        'deployment_id' => $deployment->id,
        'name' => DeploymentStepName::Build,
        'attempt' => 1,
        'status' => DeploymentStepStatus::Running,
    ]);

    expect(app(ReapExpiredLeases::class)->execute())->toBe(1);

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Failed)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Cancelled)
        ->and($step->fresh()->status)->toBe(DeploymentStepStatus::Skipped);
});

it('reaps expired running jobs as well as leased ones', function (): void {
    [$worker] = workerWithCredential();

    $job = WorkerJob::factory()->leasedBy($worker)->expiredLease()->create([
        'status' => WorkerJobStatus::Running,
    ]);

    expect(app(ReapExpiredLeases::class)->execute())->toBe(1);

    useTenant(Organization::query()->findOrFail($job->organization_id));

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Queued);
});

it('recovers a crashed build job across workers, then fails it at max attempts (FT-11)', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    [$workerA, $secretA] = workerWithCredential();
    [$workerB, $secretB] = workerWithCredential();

    $job = WorkerJob::factory()->create();
    useTenant(Organization::query()->findOrFail($job->organization_id));

    $sign = fn ($worker, string $secret): TestResponse => workerSignedCall(
        $this,
        'POST',
        '/internal/jobs/claim',
        '{"types":["build"],"capacity":1}',
        $worker->id,
        $secret,
        (string) now()->timestamp,
    );

    // Worker A claims, then crashes (lease lapses with no renewal).
    $sign($workerA, $secretA)->assertOk()->assertJsonPath('data.job_id', $job->id);

    $this->travel(91)->seconds();

    expect(app(ReapExpiredLeases::class)->execute())->toBe(1);

    // HTTP middleware clears tenant context per request; restore for reads.
    useTenant(Organization::query()->findOrFail($job->organization_id));

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Queued)
        ->and($job->fresh()->available_at->toIso8601String())
        ->toBe(now()->addSeconds(30)->toIso8601String());

    // Backoff has not elapsed: B cannot claim yet.
    $sign($workerB, $secretB)->assertNoContent();

    $this->travel(31)->seconds();

    // Worker B recovers the crashed job on attempt 2.
    $sign($workerB, $secretB)->assertOk()
        ->assertJsonPath('data.job_id', $job->id)
        ->assertJsonPath('data.attempt', 2);

    // B crashes too; attempt 2 requeues with 60s backoff, A claims attempt 3.
    $this->travel(91)->seconds();
    expect(app(ReapExpiredLeases::class)->execute())->toBe(1);

    $this->travel(61)->seconds();
    $sign($workerA, $secretA)->assertOk()->assertJsonPath('data.attempt', 3);

    // Third crash exhausts attempts: job and deployment fail WORKER_LOST.
    $this->travel(91)->seconds();
    expect(app(ReapExpiredLeases::class)->execute())->toBe(1);

    useTenant(Organization::query()->findOrFail($job->organization_id));

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Failed)
        ->and($job->fresh()->last_error_code)->toBe('WORKER_LOST')
        ->and($job->deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($job->deployment->fresh()->failure_code)->toBe('WORKER_LOST');

    // FT-02 (DF-031): lease-expiry exhaustion audits deployment.failed.
    expect(DB::table('audit_logs')->where('action', 'deployment.failed')->where('resource_id', $job->deployment_id)->count())->toBe(1)
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'deployment.failed')->where('resource_id', $job->deployment_id)->value('metadata'), true))->toMatchArray([
            'failure_code' => 'WORKER_LOST',
            'source' => 'lease_expired',
        ]);
});
