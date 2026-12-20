<?php

declare(strict_types=1);

use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Models\DeploymentLog;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Workers\Actions\PruneOldDeploymentLogs;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerCredential;
use App\Domain\Workers\Models\WorkerJob;
use App\Infrastructure\Storage\FakeLogStore;
use App\Infrastructure\Storage\LogStore;
use Carbon\CarbonImmutable;
use Database\Factories\WorkerCredentialFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

function logTestFakeStore(): FakeLogStore
{
    $fake = new FakeLogStore;

    app()->instance(LogStore::class, $fake);

    return $fake;
}

/**
 * Self-contained credential helper (the shared workerWithCredential()
 * lives in WorkerHeartbeatTest.php and is only loaded when that file is
 * in the run).
 *
 * @return array{0: Worker, 1: string}
 */
function logTestWorkerWithCredential(): array
{
    $worker = Worker::factory()->create();
    WorkerCredential::factory()->create(['worker_id' => $worker->id]);

    return [$worker, WorkerCredentialFactory::FAKE_SECRET];
}

/**
 * @return array{0: Worker, 1: string, 2: WorkerJob}
 */
function logTestStartedBuildJob(TestCase $test): array
{
    [$worker, $secret] = logTestWorkerWithCredential();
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

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function logTestPayload(WorkerJob $job, array $extra = []): array
{
    return array_merge([
        'lease_token' => $job->lease_token,
        'sequence' => 1,
        'step' => 'build',
        'stream' => 'stdout',
        'content' => "building...\n",
        'truncated' => false,
    ], $extra);
}

function postJobLog(
    TestCase $test,
    Worker $worker,
    string $secret,
    string $jobId,
    array $payload,
): TestResponse {
    return workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/'.$jobId.'/logs',
        (string) json_encode($payload),
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    );
}

it('stores a redacted log chunk at the pinned storage key with its step', function (): void {
    $fake = logTestFakeStore();
    [$worker, $secret, $job] = logTestStartedBuildJob($this);

    $token = 'ghp_12345678901234567890';
    $content = 'cloning with '.$token.' password=hunter2 done';

    postJobLog($this, $worker, $secret, $job->id, logTestPayload($job, [
        'step' => 'clone',
        'content' => $content,
    ]))->assertNoContent();

    $expectedKey = 'org/'.$job->organization_id.'/deployments/'.$job->deployment_id.'/clone/1.log';

    $log = DeploymentLog::query()
        ->where('deployment_id', $job->deployment_id)
        ->where('sequence', 1)
        ->firstOrFail();

    $cloneStep = DeploymentStep::query()
        ->where('deployment_id', $job->deployment_id)
        ->where('name', DeploymentStepName::Clone->value)
        ->where('attempt', $job->attempts)
        ->firstOrFail();

    $stored = $fake->get($expectedKey);

    expect($log->storage_key)->toBe($expectedKey)
        ->and($log->step_id)->toBe($cloneStep->id)
        ->and($stored)->not->toBeNull()
        ->and($stored)->toContain('[REDACTED]')
        ->and($stored)->not->toContain($token)
        ->and($stored)->not->toContain('hunter2')
        ->and($log->size_bytes)->toBe(strlen((string) $stored))
        ->and($fake->count())->toBe(1);
});

it('treats an identical duplicate upload as a 204 no-op', function (): void {
    $fake = logTestFakeStore();
    [$worker, $secret, $job] = logTestStartedBuildJob($this);

    $payload = logTestPayload($job);

    postJobLog($this, $worker, $secret, $job->id, $payload)->assertNoContent();
    postJobLog($this, $worker, $secret, $job->id, $payload)->assertNoContent();

    expect(DeploymentLog::query()->where('deployment_id', $job->deployment_id)->count())->toBe(1)
        ->and($fake->count())->toBe(1)
        ->and($fake->get('org/'.$job->organization_id.'/deployments/'.$job->deployment_id.'/build/1.log'))
        ->toBe("building...\n");
});

it('rejects the same sequence with different content as LOG_SEQUENCE_CONFLICT', function (): void {
    $fake = logTestFakeStore();
    [$worker, $secret, $job] = logTestStartedBuildJob($this);

    postJobLog($this, $worker, $secret, $job->id, logTestPayload($job))->assertNoContent();

    postJobLog($this, $worker, $secret, $job->id, logTestPayload($job, [
        'content' => "tampered\n",
    ]))->assertStatus(409)
        ->assertJsonPath('error.code', 'LOG_SEQUENCE_CONFLICT');

    $key = 'org/'.$job->organization_id.'/deployments/'.$job->deployment_id.'/build/1.log';

    expect(DeploymentLog::query()->where('deployment_id', $job->deployment_id)->count())->toBe(1)
        ->and($fake->get($key))->toBe("building...\n");
});

it('rejects content over the byte limit, counting bytes not characters', function (): void {
    $fake = logTestFakeStore();
    [$worker, $secret, $job] = logTestStartedBuildJob($this);

    // 40,000 two-byte characters = 80,000 bytes > 65,536 byte limit,
    // but only 40,000 characters (a char-counting max would pass).
    $response = postJobLog($this, $worker, $secret, $job->id, logTestPayload($job, [
        'content' => str_repeat('é', 40000),
    ]))->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');

    expect($response->json('error.details.content.0'))->toContain('bytes');

    // 422 leak check (review F3): the response body must not echo the
    // submitted content back (validation errors + dontFlash('content')).
    expect((string) $response->getContent())->not->toContain(str_repeat('é', 50));

    expect($fake->count())->toBe(0)
        ->and(DeploymentLog::query()->count())->toBe(0);
});

it('rejects uploads from the wrong worker, wrong token, or expired lease (LEASE_LOST)', function (): void {
    $fake = logTestFakeStore();
    [$worker, $secret, $job] = logTestStartedBuildJob($this);
    [$other, $otherSecret] = logTestWorkerWithCredential();

    postJobLog($this, $other, $otherSecret, $job->id, logTestPayload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    postJobLog($this, $worker, $secret, $job->id, logTestPayload($job, [
        'lease_token' => (string) Str::uuid(),
    ]))->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    useTenant(Organization::query()->findOrFail($job->organization_id));
    $job->update(['lease_expires_at' => now()->subMinute()]);

    postJobLog($this, $worker, $secret, $job->id, logTestPayload($job))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    expect($fake->count())->toBe(0)
        ->and(DeploymentLog::query()->count())->toBe(0);
});

it('rejects steps that are not initialized for the attempt and jobs that have not started', function (): void {
    $fake = logTestFakeStore();
    [$worker, $secret, $job] = logTestStartedBuildJob($this);

    // `deploy` is never seeded for a build job attempt.
    postJobLog($this, $worker, $secret, $job->id, logTestPayload($job, [
        'step' => 'deploy',
    ]))->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    // A leased (not yet started) job may not upload logs.
    [$leasedWorker, $leasedSecret] = logTestWorkerWithCredential();
    $leasedJob = WorkerJob::factory()->leasedBy($leasedWorker)->create();

    postJobLog($this, $leasedWorker, $leasedSecret, $leasedJob->id, logTestPayload($leasedJob))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect($fake->count())->toBe(0)
        ->and(DeploymentLog::query()->count())->toBe(0);
});

it('never logs uploaded content or secrets', function (): void {
    $fake = logTestFakeStore();
    [$worker, $secret, $job] = logTestStartedBuildJob($this);

    $logged = [];

    Log::listen(function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.(string) json_encode($event->context);
    });

    $token = 'ghp_12345678901234567890';
    $content = 'leaked '.$token.' password=hunter2';

    postJobLog($this, $worker, $secret, $job->id, logTestPayload($job, [
        'content' => $content,
    ]))->assertNoContent();

    $records = implode("\n", $logged);

    expect($records)->not->toContain($token)
        ->and($records)->not->toContain('hunter2')
        ->and($records)->not->toContain($content);
});

it('validates the log chunk payload against the contract shape', function (): void {
    $fake = logTestFakeStore();
    [$worker, $secret, $job] = logTestStartedBuildJob($this);

    $invalidPayloads = [
        [],
        logTestPayload($job, ['sequence' => -1]),
        logTestPayload($job, ['step' => 'restart']),
        logTestPayload($job, ['stream' => 'stdin']),
        logTestPayload($job, ['unexpected' => true]),
    ];

    foreach ($invalidPayloads as $payload) {
        postJobLog($this, $worker, $secret, $job->id, $payload)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    expect($fake->count())->toBe(0);
});

it('prunes objects and rows past the retention window and keeps fresh logs', function (): void {
    $fake = logTestFakeStore();
    [$worker, $secret, $job] = logTestStartedBuildJob($this);

    postJobLog($this, $worker, $secret, $job->id, logTestPayload($job, ['sequence' => 1]))->assertNoContent();

    $old = DeploymentLog::factory()->create([
        'deployment_id' => $job->deployment_id,
        'sequence' => 99,
        'storage_key' => 'org/'.$job->organization_id.'/deployments/'.$job->deployment_id.'/build/99.log',
        'size_bytes' => 4,
        'created_at' => now()->subDays((int) config('deployflow.logs.retention_days', 30) + 1),
    ]);

    $fake->put($old->storage_key, 'old!');

    $deleted = app(PruneOldDeploymentLogs::class)->execute();

    expect($deleted)->toBe(1)
        ->and($fake->has($old->storage_key))->toBeFalse()
        ->and(DeploymentLog::query()->whereKey($old->id)->exists())->toBeFalse()
        ->and(DeploymentLog::query()->where('deployment_id', $job->deployment_id)->count())->toBe(1)
        ->and($fake->count())->toBe(1);
});

it('keeps the failing row and object when a storage delete throws mid-prune (review F6)', function (): void {
    $fake = logTestFakeStore();
    [$worker, $secret, $job] = logTestStartedBuildJob($this);

    // 501 expired rows: the first 500 fill one prune chunk exactly, so the
    // failing key sits alone in the second chunk. i=0 is the oldest.
    $retentionDays = (int) config('deployflow.logs.retention_days', 30);
    $base = now()->subDays($retentionDays + 1);
    $rows = [];
    $failingKey = null;

    for ($i = 0; $i <= 500; $i++) {
        $key = 'org/'.$job->organization_id.'/deployments/'.$job->deployment_id.'/build/'.$i.'.log';

        if ($i === 500) {
            $failingKey = $key;
        }

        $fake->put($key, 'x');
        $rows[] = [
            'id' => (string) Str::uuid(),
            'deployment_id' => $job->deployment_id,
            'step_id' => null,
            'sequence' => $i,
            'storage_key' => $key,
            'size_bytes' => 1,
            'created_at' => $base->copy()->subMinutes(500 - $i),
        ];
    }

    DB::table('deployment_logs')->insert($rows);

    $fake->failDeleteForKey = $failingKey;

    // Pinned behavior: the delete failure propagates (the scheduled job
    // fails visibly and the next run retries); rows are only deleted after
    // their objects, so the failing row and object both survive.
    expect(fn (): int => app(PruneOldDeploymentLogs::class)->execute())
        ->toThrow(RuntimeException::class);

    expect(DeploymentLog::query()->where('deployment_id', $job->deployment_id)->count())->toBe(1)
        ->and(DeploymentLog::query()->where('storage_key', $failingKey)->exists())->toBeTrue()
        ->and($fake->has((string) $failingKey))->toBeTrue()
        ->and($fake->count())->toBe(1);

    // Clearing the failure lets a second run finish the remaining key.
    $fake->failDeleteForKey = null;

    expect(app(PruneOldDeploymentLogs::class)->execute())->toBe(1)
        ->and(DeploymentLog::query()->where('deployment_id', $job->deployment_id)->count())->toBe(0)
        ->and($fake->count())->toBe(0);
});

it('lets attempt-strided sequences from two attempts coexist without conflict', function (): void {
    $fake = logTestFakeStore();
    [$worker, $secret, $job] = logTestStartedBuildJob($this);

    // Attempt 1: local sequences 0..2.
    foreach ([0, 1, 2] as $sequence) {
        postJobLog($this, $worker, $secret, $job->id, logTestPayload($job, [
            'sequence' => $sequence,
            'content' => 'attempt-1 chunk '.$sequence,
        ]))->assertNoContent();
    }

    // Simulate reclaim as attempt 2 (same pattern as JobStepTest's retry):
    // new worker + token, attempts=2, then /start seeds attempt-2 steps.
    [$retryWorker, $retrySecret] = logTestWorkerWithCredential();
    $retryToken = (string) Str::uuid();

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

    // Attempt 2 worker uses attempt-strided sequences: (2-1)*1_000_000 + local.
    foreach ([1_000_000, 1_000_001] as $sequence) {
        postJobLog($this, $retryWorker, $retrySecret, $retryJob->id, logTestPayload($retryJob, [
            'sequence' => $sequence,
            'content' => 'attempt-2 chunk '.$sequence,
        ]))->assertNoContent();
    }

    $logs = DeploymentLog::query()
        ->where('deployment_id', $job->deployment_id)
        ->orderBy('sequence')
        ->get();

    $attemptTwoBuildStep = DeploymentStep::query()
        ->where('deployment_id', $job->deployment_id)
        ->where('attempt', 2)
        ->where('name', DeploymentStepName::Build->value)
        ->firstOrFail();

    expect($logs)->toHaveCount(5)
        ->and($logs->modelKeys())->not->toBe([])
        ->and($logs->pluck('sequence')->all())->toBe([0, 1, 2, 1_000_000, 1_000_001])
        ->and($logs->where('sequence', 1_000_000)->first()?->step_id)->toBe($attemptTwoBuildStep->id)
        ->and($logs->where('sequence', 1_000_001)->first()?->step_id)->toBe($attemptTwoBuildStep->id)
        ->and($fake->has('org/'.$job->organization_id.'/deployments/'.$job->deployment_id.'/build/1000000.log'))->toBeTrue()
        ->and($fake->count())->toBe(5);
});
