<?php

declare(strict_types=1);

use App\Domain\Deployments\Actions\CancelDeployment;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * DF-031 failure-injection closure for control-plane callback
 * resilience (FT-14 CP chain, FT-18 CP half): the worker halves of
 * both rows are proven in the Node suites (build-worker runner
 * cancel/timeout cases; DF-031 retry wrapper cases).
 */

/**
 * @return array{0: Worker, 1: string, 2: WorkerJob}
 */
function fi031StartedBuildJob(TestCase $test): array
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

it('FT-18: a callback during database unavailability fails cleanly and the retry succeeds idempotently', function (): void {
    [$worker, $secret, $job] = fi031StartedBuildJob($this);

    $payload = (string) json_encode([
        'lease_token' => $job->lease_token,
        'step' => 'clone',
        'status' => 'succeeded',
        'attempt' => $job->attempts,
    ]);

    $realConnection = (string) config('database.default');

    /** @var array<string, mixed> $pgsql */
    $pgsql = config('database.connections.'.$realConnection);
    // Closed local port: connection-refused is immediate and
    // deterministic (no DNS resolver variance in CI).
    config(['database.connections.df031_down' => array_merge($pgsql, [
        'host' => '127.0.0.1',
        'port' => 1,
    ])]);

    DB::setDefaultConnection('df031_down');

    try {
        workerSignedCall(
            $this,
            'POST',
            '/internal/jobs/'.$job->id.'/step',
            $payload,
            $worker->id,
            $secret,
            timestamp: (string) CarbonImmutable::now()->getTimestamp(),
        )->assertStatus(500);
    } finally {
        DB::setDefaultConnection($realConnection);
        DB::purge('df031_down');
    }

    // Nothing was recorded during the outage: the clone step is
    // still in its seeded running state, not finished.
    useTenant(Organization::query()->findOrFail($job->organization_id));

    $cloneStep = $job->deployment->steps()
        ->where('name', 'clone')
        ->where('attempt', $job->attempts)
        ->firstOrFail();

    expect($cloneStep->status->value)->toBe('running')
        ->and($cloneStep->finished_at)->toBeNull();

    // The identical retry (new nonce/signature, same body) now
    // succeeds and transitions the step exactly once.
    workerSignedCall(
        $this,
        'POST',
        '/internal/jobs/'.$job->id.'/step',
        $payload,
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    )->assertNoContent();

    useTenant(Organization::query()->findOrFail($job->organization_id));

    $cloneSteps = $job->deployment->steps()
        ->where('name', 'clone')
        ->where('attempt', $job->attempts)
        ->count();

    // The retry is what transitioned the step (DF-031 review): it is
    // now succeeded+finished, still exactly one clone row, job running.
    expect($cloneSteps)->toBe(1)
        ->and($cloneStep->fresh()->status->value)->toBe('succeeded')
        ->and($cloneStep->fresh()->finished_at)->not->toBeNull()
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Running);
});

it('FT-14: HTTP cancel chains through heartbeat notification to a cancelled deployment', function (): void {
    [$worker, $secret, $job] = fi031StartedBuildJob($this);

    useTenant(Organization::query()->findOrFail($job->organization_id));

    /** @var Deployment $deployment */
    $deployment = $job->deployment;

    // Cancel through the real action (the same entry the HTTP
    // endpoint uses) while the deployment is cloning post-/start —
    // a common real cancel window, no state-machine bypass.
    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Cloning);

    app(CancelDeployment::class)->execute($deployment, null);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Cloning)
        ->and($deployment->fresh()->cancellation_requested_at)->not->toBeNull();

    // The worker learns about the cancellation via its job-heartbeat
    // lease renewal (signed, same as production).
    workerSignedCall(
        $this,
        'POST',
        '/internal/jobs/'.$job->id.'/heartbeat',
        (string) json_encode(['lease_token' => $job->lease_token]),
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    )->assertOk()
        ->assertJsonPath('data.cancel_requested', true);

    // The worker aborts and reports CANCELLED (worker-side abort +
    // workspace cleanup are proven in the build-worker suite).
    workerSignedCall(
        $this,
        'POST',
        '/internal/jobs/'.$job->id.'/fail',
        (string) json_encode([
            'lease_token' => $job->lease_token,
            'code' => 'CANCELLED',
            'message' => 'Build cancelled by user request.',
            'step' => 'build',
            'retriable' => false,
        ]),
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    )->assertNoContent();

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Cancelled)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Failed)
        ->and($job->fresh()->last_error_code)->toBe('CANCELLED')
        // FT-02 funnel (DF-031 review): the cancelled branch never
        // writes a deployment.failed audit row.
        ->and(DB::table('audit_logs')->where('action', 'deployment.failed')->where('resource_id', $deployment->id)->count())->toBe(0);
});
