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
use App\Infrastructure\Secrets\Redactor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

function postJobFail(
    TestCase $test,
    Worker $worker,
    string $secret,
    string $jobId,
    array $payload,
): TestResponse {
    return workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/'.$jobId.'/fail',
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
function failTestPayload(WorkerJob $job, array $overrides = []): array
{
    return array_merge([
        'lease_token' => $job->lease_token,
        'code' => 'BUILD_FAILED',
        'message' => 'Build process exited with code 1.',
        'step' => 'build',
        'retriable' => false,
    ], $overrides);
}

function failTestStartedJob(TestCase $test, ?Worker $worker = null, ?string $secret = null): WorkerJob
{
    if ($worker === null || $secret === null) {
        [$worker, $secret] = workerWithCredential();
    }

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

    return $job;
}

function failTestReportStep(
    TestCase $test,
    WorkerJob $job,
    Worker $worker,
    string $secret,
    string $step,
    string $status,
    array $extra = [],
): TestResponse {
    return workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/'.$job->id.'/step',
        (string) json_encode(array_merge([
            'lease_token' => $job->lease_token,
            'step' => $step,
            'status' => $status,
            'attempt' => $job->attempts,
        ], $extra)),
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    );
}

function failTestDeployment(WorkerJob $job): Deployment
{
    useTenant(Organization::query()->findOrFail($job->organization_id));

    return Deployment::query()->findOrFail($job->deployment_id);
}

function failTestStep(WorkerJob $job, DeploymentStepName $name): DeploymentStep
{
    return DeploymentStep::query()
        ->where('deployment_id', $job->deployment_id)
        ->where('attempt', $job->attempts)
        ->where('name', $name->value)
        ->firstOrFail();
}

it('fails a running job, its deployment, and its remaining steps', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);

    failTestReportStep($this, $job, $worker, $secret, 'clone', 'succeeded')->assertNoContent();
    failTestReportStep($this, $job, $worker, $secret, 'build', 'running')->assertNoContent();

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job))->assertNoContent();

    $deployment = failTestDeployment($job);

    useTenant(Organization::query()->findOrFail($job->organization_id));
    $job->refresh();

    $clone = failTestStep($job, DeploymentStepName::Clone);
    $build = failTestStep($job, DeploymentStepName::Build);
    $push = failTestStep($job, DeploymentStepName::Push);

    expect($job->status)->toBe(WorkerJobStatus::Failed)
        ->and($job->last_error_code)->toBe('BUILD_FAILED')
        ->and($job->lease_token)->toBeNull()
        ->and($job->lease_expires_at)->toBeNull()
        ->and($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_code)->toBe('BUILD_FAILED')
        ->and($deployment->failure_reason)->toBe('Build process exited with code 1.')
        ->and($deployment->finished_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00')
        ->and($clone->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and($build->status)->toBe(DeploymentStepStatus::Failed)
        ->and($build->error_code)->toBe('BUILD_FAILED')
        ->and($build->finished_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00')
        ->and($push->status)->toBe(DeploymentStepStatus::Skipped)
        ->and($push->finished_at)->toBeNull();
});

it('writes one deployment.failed audit row on worker fail without leaking the message (FT-02)', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job, [
        'code' => 'GIT_AUTH_FAILED',
        'message' => 'Installation token rejected: SECRET_SENTINEL',
        'step' => 'clone',
    ]))->assertNoContent();

    $audit = DB::table('audit_logs')
        ->where('action', 'deployment.failed')
        ->where('resource_id', $job->deployment_id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->actor_type)->toBe('system')
        ->and(json_decode((string) $audit->metadata, true))->toMatchArray([
            'failure_code' => 'GIT_AUTH_FAILED',
            'source' => 'worker_fail',
            'worker_job_id' => $job->id,
        ])
        ->and((string) $audit->metadata)->not->toContain('SECRET_SENTINEL')
        ->and(DB::table('audit_logs')->where('action', 'deployment.failed')->where('resource_id', $job->deployment_id)->count())->toBe(1);
});

it('still audits deployment.failed when the organization is soft-deleted (FT-02 review)', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);

    Organization::query()->findOrFail($job->organization_id)->delete();

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job))->assertNoContent();

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Failed)
        ->and(DB::table('audit_logs')->where('action', 'deployment.failed')->where('resource_id', $job->deployment_id)->count())->toBe(1);
});

it('fails from cloning and skips the remaining build steps', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job, [
        'code' => 'GIT_CLONE_FAILED',
        'message' => 'Repository clone failed.',
        'step' => 'clone',
    ]))->assertNoContent();

    $deployment = failTestDeployment($job);
    $clone = failTestStep($job, DeploymentStepName::Clone);
    $build = failTestStep($job, DeploymentStepName::Build);
    $push = failTestStep($job, DeploymentStepName::Push);

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_code)->toBe('GIT_CLONE_FAILED')
        ->and($clone->status)->toBe(DeploymentStepStatus::Failed)
        ->and($clone->error_code)->toBe('GIT_CLONE_FAILED')
        ->and($build->status)->toBe(DeploymentStepStatus::Skipped)
        ->and($push->status)->toBe(DeploymentStepStatus::Skipped);
});

it('treats repeated failure reports from the holding worker as idempotent 204', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job))->assertNoContent();

    $deployment = failTestDeployment($job);
    $finishedAt = $deployment->finished_at?->toIso8601String();

    $this->travel(30)->seconds();

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job, [
        'code' => 'BUILD_TIMEOUT',
        'message' => 'A different later report.',
        'retriable' => true,
    ]))->assertNoContent();

    $after = failTestDeployment($job);
    $job->refresh();

    expect($after->status)->toBe(DeploymentStatus::Failed)
        ->and($after->failure_code)->toBe('BUILD_FAILED')
        ->and($after->failure_reason)->toBe('Build process exited with code 1.')
        ->and($after->finished_at?->toIso8601String())->toBe($finishedAt)
        ->and($job->status)->toBe(WorkerJobStatus::Failed)
        ->and($job->last_error_code)->toBe('BUILD_FAILED')
        ->and(failTestStep($job, DeploymentStepName::Clone)->status)->toBe(DeploymentStepStatus::Skipped)
        ->and(failTestStep($job, DeploymentStepName::Build)->status)->toBe(DeploymentStepStatus::Failed)
        ->and(failTestStep($job, DeploymentStepName::Push)->status)->toBe(DeploymentStepStatus::Skipped)
        // FT-02/FT-18 (DF-031 review): the replayed report writes no
        // second deployment.failed audit row.
        ->and(DB::table('audit_logs')->where('action', 'deployment.failed')->where('resource_id', $job->deployment_id)->count())->toBe(1);
});

it('rejects failure reports from a different worker after the job already failed', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job))->assertNoContent();

    [$other, $otherSecret] = workerWithCredential();

    postJobFail($this, $other, $otherSecret, $job->id, failTestPayload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    $deployment = failTestDeployment($job);

    expect($deployment->failure_code)->toBe('BUILD_FAILED');
});

it('is a no-op when the deployment is already terminal', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);

    useTenant(Organization::query()->findOrFail($job->organization_id));
    $job->deployment()->firstOrFail()->update([
        'status' => DeploymentStatus::Succeeded,
        'finished_at' => now(),
    ]);

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job))->assertNoContent();

    $deployment = failTestDeployment($job);
    $job->refresh();

    expect($deployment->status)->toBe(DeploymentStatus::Succeeded)
        ->and($deployment->failure_code)->toBeNull()
        ->and($job->status)->toBe(WorkerJobStatus::Running)
        ->and($job->lease_token)->not->toBeNull()
        ->and(failTestStep($job, DeploymentStepName::Clone)->status)->toBe(DeploymentStepStatus::Running);
});

it('replaces unknown and out-of-stage codes with INTERNAL_ERROR without logging the message', function (): void {
    $logged = [];

    Log::listen(function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });

    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);

    $rawToken = 'ghp_'.str_repeat('a', 24);
    $message = 'Clone failed with '.$rawToken.' contact support';

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job, [
        'code' => 'NOPE_FAILED',
        'message' => $message,
        'step' => 'clone',
    ]))->assertNoContent();

    $deployment = failTestDeployment($job);
    $job->refresh();
    $clone = failTestStep($job, DeploymentStepName::Clone);

    expect($deployment->failure_code)->toBe('INTERNAL_ERROR')
        ->and($deployment->failure_reason)->toContain(Redactor::MASK)
        ->and($deployment->failure_reason)->not->toContain($rawToken)
        ->and($deployment->failure_reason)->toBe('Clone failed with '.Redactor::MASK.' contact support')
        ->and($job->last_error_code)->toBe('INTERNAL_ERROR')
        ->and($clone->status)->toBe(DeploymentStepStatus::Failed)
        ->and($clone->error_code)->toBe('INTERNAL_ERROR');

    $records = implode("\n", $logged);

    expect($records)->toContain('NOPE_FAILED')
        ->and($records)->toContain('clone')
        ->and($records)->not->toContain('contact support')
        ->and($records)->not->toContain($rawToken);

    [$secondWorker, $secondSecret] = workerWithCredential();
    $secondJob = failTestStartedJob($this, $secondWorker, $secondSecret);

    postJobFail($this, $secondWorker, $secondSecret, $secondJob->id, failTestPayload($secondJob, [
        'code' => 'BUILD_FAILED',
        'message' => 'Out-of-stage code.',
        'step' => 'clone',
    ]))->assertNoContent();

    $secondDeployment = failTestDeployment($secondJob);

    expect($secondDeployment->failure_code)->toBe('INTERNAL_ERROR')
        ->and(failTestStep($secondJob, DeploymentStepName::Clone)->error_code)->toBe('INTERNAL_ERROR');
});

it('rejects failures for wrong worker, wrong token, expired lease, and unknown jobs (SEC-10/SEC-12)', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);
    [$other, $otherSecret] = workerWithCredential();

    postJobFail($this, $other, $otherSecret, $job->id, failTestPayload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job, [
        'lease_token' => (string) Str::uuid(),
    ]))->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    postJobFail($this, $worker, $secret, (string) Str::uuid(), failTestPayload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    postJobFail($this, $worker, $secret, 'not-a-uuid', failTestPayload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    useTenant(Organization::query()->findOrFail($job->organization_id));
    $job->update(['lease_expires_at' => now()->subMinute()]);

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    $deployment = failTestDeployment($job);
    $job->refresh();

    expect($deployment->status)->toBe(DeploymentStatus::Cloning)
        ->and($deployment->failure_code)->toBeNull()
        ->and($job->status)->toBe(WorkerJobStatus::Running)
        ->and(failTestStep($job, DeploymentStepName::Clone)->status)->toBe(DeploymentStepStatus::Running);
});

it('rejects failure reports for a leased job that has not started with STATE_CONFLICT', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create();

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job, [
        'step' => 'clone',
        'code' => 'GIT_CLONE_FAILED',
    ]))->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    $deployment = failTestDeployment($job);
    $job->refresh();

    expect($deployment->status)->toBe(DeploymentStatus::Queued)
        ->and($job->status)->toBe(WorkerJobStatus::Leased)
        ->and($job->lease_token)->not->toBeNull()
        ->and(DeploymentStep::query()->where('deployment_id', $job->deployment_id)->count())->toBe(0);
});

it('fails a still-queued deployment when a running job reports failure (queued -> failed is legal in DF-021)', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($worker)->create([
        'status' => WorkerJobStatus::Running,
    ]);

    // DF-018 rejected queued -> failed; DF-021 formalizes it (the
    // reaper-exhausted path), so the report now applies.
    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job))
        ->assertNoContent();

    $deployment = failTestDeployment($job);
    $job->refresh();

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_code)->toBe('BUILD_FAILED')
        ->and($job->status)->toBe(WorkerJobStatus::Failed)
        ->and($job->last_error_code)->toBe('BUILD_FAILED')
        ->and($job->lease_token)->toBeNull()
        ->and(failTestStep($job, DeploymentStepName::Build)->status)->toBe(DeploymentStepStatus::Failed);
});

it('does not let a foreign worker fail another tenant job', function (): void {
    [$foreignWorker, $foreignSecret] = workerWithCredential();
    [$attacker, $attackerSecret] = workerWithCredential();
    $job = WorkerJob::factory()->leasedBy($foreignWorker)->create();

    postJobFail($this, $attacker, $attackerSecret, $job->id, failTestPayload($job, [
        'code' => 'GIT_CLONE_FAILED',
        'step' => 'clone',
    ]))->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST')
        ->assertJsonMissingPath('data');

    $deployment = failTestDeployment($job);

    useTenant(Organization::query()->findOrFail($job->organization_id));
    $job->refresh();

    expect($job->status)->toBe(WorkerJobStatus::Leased)
        ->and($deployment->status)->toBe(DeploymentStatus::Queued)
        ->and(DeploymentStep::query()->where('deployment_id', $job->deployment_id)->count())->toBe(0);
});

it('maps a requested CANCELLED report to a cancelled deployment and skips live steps (DF-021 review M3)', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);

    $deployment = failTestDeployment($job);
    DB::table('deployments')->where('id', $deployment->id)->update([
        'cancellation_requested_at' => CarbonImmutable::now(),
    ]);

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job, [
        'code' => 'CANCELLED',
        'message' => 'Deployment cancelled by user.',
        'step' => 'clone',
    ]))->assertNoContent();

    $deployment = failTestDeployment($job);
    $job->refresh();
    $clone = failTestStep($job, DeploymentStepName::Clone);
    $build = failTestStep($job, DeploymentStepName::Build);

    expect($deployment->status)->toBe(DeploymentStatus::Cancelled)
        ->and($deployment->failure_code)->toBe('CANCELLED')
        ->and($deployment->failure_reason)->toBe('Deployment cancelled by user.')
        ->and($deployment->finished_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00')
        ->and($job->status)->toBe(WorkerJobStatus::Failed)
        ->and($job->last_error_code)->toBe('CANCELLED')
        ->and($job->lease_token)->toBeNull()
        // M2/M3: on the cancelled path live steps are skipped, not failed.
        ->and($clone->status)->toBe(DeploymentStepStatus::Skipped)
        ->and($clone->error_code)->toBeNull()
        ->and($clone->finished_at)->toBeNull()
        ->and($build->status)->toBe(DeploymentStepStatus::Skipped)
        ->and($build->finished_at)->toBeNull();
});

it('treats an unrequested worker-reported CANCELLED as a terminal failed deployment (DF-018 semantics)', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);
    $leaseToken = $job->lease_token;

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job, [
        'code' => 'CANCELLED',
        'message' => 'Deployment cancelled by user.',
        'step' => 'clone',
    ]))->assertNoContent();

    $deployment = failTestDeployment($job);
    $job->refresh();
    $clone = failTestStep($job, DeploymentStepName::Clone);
    $build = failTestStep($job, DeploymentStepName::Build);

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_code)->toBe('CANCELLED')
        ->and($deployment->failure_reason)->toBe('Deployment cancelled by user.')
        ->and($deployment->finished_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00')
        ->and($job->status)->toBe(WorkerJobStatus::Failed)
        ->and($job->last_error_code)->toBe('CANCELLED')
        ->and($job->lease_token)->toBeNull()
        ->and($clone->status)->toBe(DeploymentStepStatus::Failed)
        ->and($clone->error_code)->toBe('CANCELLED')
        ->and($clone->finished_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00')
        ->and($build->status)->toBe(DeploymentStepStatus::Skipped)
        ->and($build->finished_at)->toBeNull();

    // Repeat from the same worker is an idempotent 204 and changes nothing.
    $this->travel(30)->seconds();

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job, [
        'lease_token' => $leaseToken,
        'code' => 'CANCELLED',
        'message' => 'Later cancellation report.',
        'step' => 'clone',
    ]))->assertNoContent();

    $after = failTestDeployment($job);

    expect($after->status)->toBe(DeploymentStatus::Failed)
        ->and($after->failure_code)->toBe('CANCELLED')
        ->and($after->failure_reason)->toBe('Deployment cancelled by user.')
        ->and($after->finished_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00')
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Failed)
        ->and(failTestStep($job, DeploymentStepName::Clone)->error_code)->toBe('CANCELLED')
        ->and(failTestStep($job, DeploymentStepName::Build)->status)->toBe(DeploymentStepStatus::Skipped);
});

it('keeps a succeeded reported step succeeded and fails the next queued build step instead', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);

    failTestReportStep($this, $job, $worker, $secret, 'clone', 'succeeded')->assertNoContent();

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job, [
        'code' => 'GIT_CLONE_FAILED',
        'message' => 'Late clone failure after clone succeeded.',
        'step' => 'clone',
    ]))->assertNoContent();

    $deployment = failTestDeployment($job);
    $clone = failTestStep($job, DeploymentStepName::Clone);
    $build = failTestStep($job, DeploymentStepName::Build);
    $push = failTestStep($job, DeploymentStepName::Push);

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_code)->toBe('GIT_CLONE_FAILED')
        ->and($clone->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and($clone->error_code)->toBeNull()
        ->and($clone->finished_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00')
        ->and($build->status)->toBe(DeploymentStepStatus::Failed)
        ->and($build->error_code)->toBe('GIT_CLONE_FAILED')
        ->and($build->finished_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00')
        ->and($push->status)->toBe(DeploymentStepStatus::Skipped)
        ->and($push->finished_at)->toBeNull();
});

it('prefers a running next step over a queued one when the reported step already succeeded', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);

    failTestReportStep($this, $job, $worker, $secret, 'clone', 'succeeded')->assertNoContent();
    failTestReportStep($this, $job, $worker, $secret, 'build', 'running')->assertNoContent();

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job, [
        'code' => 'GIT_CLONE_FAILED',
        'message' => 'Late clone failure while build is running.',
        'step' => 'clone',
    ]))->assertNoContent();

    expect(failTestStep($job, DeploymentStepName::Clone)->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(failTestStep($job, DeploymentStepName::Build)->status)->toBe(DeploymentStepStatus::Failed)
        ->and(failTestStep($job, DeploymentStepName::Build)->error_code)->toBe('GIT_CLONE_FAILED')
        ->and(failTestStep($job, DeploymentStepName::Build)->started_at)->not->toBeNull()
        ->and(failTestStep($job, DeploymentStepName::Push)->status)->toBe(DeploymentStepStatus::Skipped);
});

it('leaves all succeeded steps untouched when the reported step has no later build step', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);

    failTestReportStep($this, $job, $worker, $secret, 'clone', 'succeeded')->assertNoContent();
    failTestReportStep($this, $job, $worker, $secret, 'build', 'running')->assertNoContent();
    failTestReportStep($this, $job, $worker, $secret, 'build', 'succeeded')->assertNoContent();
    failTestReportStep($this, $job, $worker, $secret, 'push', 'running')->assertNoContent();
    failTestReportStep($this, $job, $worker, $secret, 'push', 'succeeded')->assertNoContent();

    postJobFail($this, $worker, $secret, $job->id, failTestPayload($job, [
        'code' => 'PUSH_FAILED',
        'message' => 'Late push failure after push succeeded.',
        'step' => 'push',
    ]))->assertNoContent();

    $deployment = failTestDeployment($job);

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_code)->toBe('PUSH_FAILED')
        ->and(failTestStep($job, DeploymentStepName::Clone)->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(failTestStep($job, DeploymentStepName::Build)->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(failTestStep($job, DeploymentStepName::Push)->status)->toBe(DeploymentStepStatus::Succeeded)
        ->and(failTestStep($job, DeploymentStepName::Push)->error_code)->toBeNull();
});

it('validates the failure payload', function (): void {
    [$worker, $secret] = workerWithCredential();
    $job = failTestStartedJob($this, $worker, $secret);

    $invalidPayloads = [
        [],
        failTestPayload($job, ['lease_token' => 'not-a-uuid']),
        failTestPayload($job, ['code' => 'build_failed']),
        failTestPayload($job, ['code' => 'A'.str_repeat('B', 64)]),
        failTestPayload($job, ['message' => '']),
        failTestPayload($job, ['message' => str_repeat('a', 201)]),
        failTestPayload($job, ['step' => 'restart']),
        failTestPayload($job, ['retriable' => 'no']),
        failTestPayload($job, ['unexpected' => true]),
    ];

    foreach ($invalidPayloads as $payload) {
        postJobFail($this, $worker, $secret, $job->id, $payload)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    $deployment = failTestDeployment($job);
    $job->refresh();

    expect($deployment->status)->toBe(DeploymentStatus::Cloning)
        ->and($deployment->failure_code)->toBeNull()
        ->and($job->status)->toBe(WorkerJobStatus::Running);
});
