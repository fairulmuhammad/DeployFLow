<?php

declare(strict_types=1);

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Secrets\Models\EnvironmentVariable;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerCredential;
use App\Domain\Workers\Models\WorkerJob;
use Carbon\CarbonImmutable;
use Database\Factories\WorkerCredentialFactory;
use Database\Factories\WorkerJobFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * @return array{0: Worker, 1: string}
 */
function configAccessWorker(): array
{
    $worker = Worker::factory()->deploy()->create();
    WorkerCredential::factory()->create(['worker_id' => $worker->id]);

    return [$worker, WorkerCredentialFactory::FAKE_SECRET];
}

function getJobConfig(
    TestCase $test,
    Worker $worker,
    string $secret,
    string $jobId,
): TestResponse {
    // A GET carries no lease_token body; possession is proven by the
    // signed worker identity plus the live lease (WORKER-CONTRACTS §7).
    return workerSignedCall(
        $test,
        'GET',
        '/internal/jobs/'.$jobId.'/config',
        '',
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    );
}

/**
 * Seed env vars on the job deployment's environment. Returns the
 * environment id.
 */
function seedConfigAccessEnvVars(WorkerJob $job, array $valuesByKey): string
{
    $organization = Organization::query()->findOrFail($job->organization_id);
    useTenant($organization);

    $deployment = Deployment::query()
        ->withoutGlobalScopes()
        ->findOrFail($job->deployment_id);

    foreach ($valuesByKey as $key => $value) {
        EnvironmentVariable::query()->create([
            'organization_id' => $job->organization_id,
            'environment_id' => $deployment->environment_id,
            'key' => $key,
            'encrypted_value' => $value,
            'is_secret' => true,
        ]);
    }

    return $deployment->environment_id;
}

function configAccessAuditRows(WorkerJob $job): Collection
{
    useTenant(Organization::query()->findOrFail($job->organization_id));

    return AuditLog::query()
        ->where('action', AuditAction::WorkerConfigAccess->value)
        ->where('resource_id', $job->id)
        ->get();
}

it('returns decrypted env values filtered by payload env_keys, health and container_port, with no-store and a keys-only audit row', function (): void {
    [$worker, $secret] = configAccessWorker();
    $job = WorkerJob::factory()->deployJob()->leasedBy($worker)->create();

    seedConfigAccessEnvVars($job, [
        'APP_ENV' => 'staging-plain-value',
        'DATABASE_URL' => 'postgres://user:db-secret-value@db.invalid:5432/app',
        'UNLISTED_KEY' => 'unlisted-secret-value',
    ]);

    // The factory deploy payload lists APP_ENV + DATABASE_URL only.
    $configResponse = getJobConfig($this, $worker, $secret, $job->id)
        ->assertOk()
        ->assertJsonPath('data.env.APP_ENV', 'staging-plain-value')
        ->assertJsonPath('data.env.DATABASE_URL', 'postgres://user:db-secret-value@db.invalid:5432/app')
        ->assertJsonMissingPath('data.env.UNLISTED_KEY')
        ->assertJsonPath('data.health.path', '/health')
        ->assertJsonPath('data.health.port', 8080)
        ->assertJsonPath('data.container_port', 8080);

    // Symfony may append `private`; the contract requirement is no-store.
    expect($configResponse->headers->get('Cache-Control'))->toContain('no-store');

    $rows = configAccessAuditRows($job);

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->resource_type)->toBe('WorkerJob')
        ->and($rows->first()->metadata['env_keys'])->toBe(['APP_ENV', 'DATABASE_URL'])
        ->and($rows->first()->metadata['job_type'])->toBe('deploy');

    $serialized = (string) json_encode($rows->first()->getAttributes());

    expect($serialized)
        ->not->toContain('db-secret-value')
        ->not->toContain('staging-plain-value')
        ->not->toContain('unlisted-secret-value');
});

it('fails closed with empty env when payload env_keys is empty and silently omits missing keys', function (): void {
    [$worker, $secret] = configAccessWorker();

    $payload = WorkerJobFactory::deployPayload();
    $payload['runtime']['env_keys'] = [];

    $job = WorkerJob::factory()->deployJob()->leasedBy($worker)->create([
        'payload' => $payload,
    ]);

    seedConfigAccessEnvVars($job, [
        'APP_ENV' => 'staging-plain-value',
        'DATABASE_URL' => 'postgres://user:db-secret-value@db.invalid:5432/app',
        'UNLISTED_KEY' => 'unlisted-secret-value',
    ]);

    // Fail-closed (DF-022 review): an empty env_keys snapshot returns NO
    // values, never "all variables".
    $emptyEnvResponse = getJobConfig($this, $worker, $secret, $job->id)
        ->assertOk()
        ->assertJsonPath('data.env', []);

    // Raw JSON must encode env as an object ({}), not an array ([]):
    // agents validate env as a JSON object (DF-025 E2E).
    expect($emptyEnvResponse->getContent())->toContain('"env":{}');

    expect(configAccessAuditRows($job)->first()->metadata['env_keys'])->toBe([]);
    expect(configAccessAuditRows($job)->first()->metadata['worker_id'])->toBe($worker->id);

    // A listed-but-missing key is silently absent. (Reuse the same job
    // row: a second live deploy lease for one deployment violates the
    // one-live-lease partial unique index.)
    $payload['runtime']['env_keys'] = ['APP_ENV', 'MISSING_KEY'];
    $job->update(['payload' => $payload]);

    getJobConfig($this, $worker, $secret, $job->id)
        ->assertOk()
        ->assertJsonPath('data.env.APP_ENV', 'staging-plain-value')
        ->assertJsonMissingPath('data.env.MISSING_KEY')
        ->assertJsonMissingPath('data.env.DATABASE_URL');
});

it('accepts a rollback job and rejects a build job with STATE_CONFLICT and no audit row', function (): void {
    [$worker, $secret] = configAccessWorker();

    $rollback = WorkerJob::factory()->leasedBy($worker)->create([
        'job_type' => WorkerJobType::Rollback,
        'payload' => WorkerJobFactory::deployPayload(),
        'max_attempts' => 2,
    ]);

    seedConfigAccessEnvVars($rollback, ['APP_ENV' => 'staging-plain-value']);

    getJobConfig($this, $worker, $secret, $rollback->id)
        ->assertOk()
        ->assertJsonPath('data.env.APP_ENV', 'staging-plain-value');

    $buildJob = WorkerJob::factory()->leasedBy($worker)->create();

    getJobConfig($this, $worker, $secret, $buildJob->id)
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');

    expect(configAccessAuditRows($buildJob))->toHaveCount(0);
});

it('rejects wrong worker, expired lease, completed job, and unknown job with LEASE_LOST and no audit row', function (): void {
    [$worker, $secret] = configAccessWorker();
    [$other, $otherSecret] = configAccessWorker();
    $job = WorkerJob::factory()->deployJob()->leasedBy($worker)->create();

    seedConfigAccessEnvVars($job, ['APP_ENV' => 'staging-plain-value']);

    // Wrong worker.
    getJobConfig($this, $other, $otherSecret, $job->id)
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    // Expired lease (same job row mutated: a second live deploy lease
    // for one deployment would violate the one-live-lease index).
    $job->update(['lease_expires_at' => now()->subMinute()]);

    getJobConfig($this, $worker, $secret, $job->id)
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    // Completed job: no live lease remains.
    $job->update([
        'status' => WorkerJobStatus::Completed,
        'lease_expires_at' => now()->addMinute(),
    ]);

    getJobConfig($this, $worker, $secret, $job->id)
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    // Unknown and malformed job ids.
    getJobConfig($this, $worker, $secret, (string) Str::uuid())
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    getJobConfig($this, $worker, $secret, 'not-a-uuid')
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'LEASE_LOST');

    expect(configAccessAuditRows($job))->toHaveCount(0);
});

it('accepts a running deploy job (live lease covers leased and running)', function (): void {
    [$worker, $secret] = configAccessWorker();
    $job = WorkerJob::factory()->deployJob()->leasedBy($worker)->create([
        'status' => WorkerJobStatus::Running,
    ]);

    seedConfigAccessEnvVars($job, ['APP_ENV' => 'staging-plain-value']);

    getJobConfig($this, $worker, $secret, $job->id)
        ->assertOk()
        ->assertJsonPath('data.env.APP_ENV', 'staging-plain-value');
});

it('ignores malformed env_keys entries and returns only usable listed keys', function (): void {
    [$worker, $secret] = configAccessWorker();

    $payload = WorkerJobFactory::deployPayload();
    $payload['runtime']['env_keys'] = ['APP_ENV', 42, null, ''];

    $job = WorkerJob::factory()->deployJob()->leasedBy($worker)->create([
        'payload' => $payload,
    ]);

    seedConfigAccessEnvVars($job, [
        'APP_ENV' => 'staging-plain-value',
        'DATABASE_URL' => 'postgres://user:db-secret-value@db.invalid:5432/app',
    ]);

    getJobConfig($this, $worker, $secret, $job->id)
        ->assertOk()
        ->assertJsonPath('data.env.APP_ENV', 'staging-plain-value')
        ->assertJsonMissingPath('data.env.DATABASE_URL');
});

it('fails closed with no audit row when a stored value cannot be decrypted', function (): void {
    [$worker, $secret] = configAccessWorker();
    $job = WorkerJob::factory()->deployJob()->leasedBy($worker)->create();

    seedConfigAccessEnvVars($job, ['APP_ENV' => 'staging-plain-value']);

    // Corrupt the ciphertext at rest (bypass the encrypted cast).
    DB::table('environment_variables')
        ->where('environment_id', $job->deployment->environment_id)
        ->where('key', 'APP_ENV')
        ->update(['encrypted_value' => 'not-valid-ciphertext']);

    try {
        $status = getJobConfig($this, $worker, $secret, $job->id)->getStatusCode();
    } catch (Throwable) {
        $status = 500;
    }

    expect($status)->toBe(500)
        ->and(configAccessAuditRows($job))->toHaveCount(0);
});
