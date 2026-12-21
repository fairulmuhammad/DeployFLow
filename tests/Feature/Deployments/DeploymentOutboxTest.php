<?php

declare(strict_types=1);

use App\Application\DTOs\Workers\ClaimJobData;
use App\Domain\Deployments\Actions\CancelDeployment;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Exceptions\CannotCancelAfterActivation;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Deployments\PayloadBuilders\BuildJobPayloadBuilder;
use App\Domain\Deployments\PayloadBuilders\DeployJobPayloadBuilder;
use App\Domain\Deployments\StateMachine\DeploymentStateMachine;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Secrets\Models\EnvironmentVariable;
use App\Domain\Tenancy\BelongsToOrganizationScope;
use App\Domain\Workers\Actions\ClaimJob;
use App\Domain\Workers\Actions\ReapExpiredLeases;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerCredential;
use App\Domain\Workers\Models\WorkerJob;
use App\Infrastructure\Queue\OutboxRelay;
use App\Jobs\HandleDeploymentCancelRequested;
use App\Jobs\HandleDeploymentDeployRequested;
use App\Jobs\HandleDeploymentQueued;
use Carbon\CarbonImmutable;
use Database\Factories\WorkerCredentialFactory;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Resolvers\SchemaResolver;
use Opis\JsonSchema\SchemaLoader;
use Opis\JsonSchema\Validator;

uses(RefreshDatabase::class);

/**
 * Self-contained contract validator (same loader pattern as
 * WorkerContractTest, duplicated here so this file runs standalone).
 */
function df021ContractValidator(): Validator
{
    $resolver = new SchemaResolver;
    $resolver->registerProtocolDir('https', 'deployflow.internal', base_path('workers'));

    return new Validator(new SchemaLoader(new SchemaParser, $resolver));
}

function df021ContractSchema(string $file): stdClass
{
    $decoded = json_decode((string) file_get_contents(base_path('workers/contracts/'.$file)));

    if (! $decoded instanceof stdClass) {
        throw new UnexpectedValueException("Schema {$file} is not a JSON object.");
    }

    return $decoded;
}

/**
 * @return array{0: Worker, 1: string}
 */
function df021WorkerWithCredential(): array
{
    $worker = Worker::factory()->create();
    WorkerCredential::factory()->create(['worker_id' => $worker->id]);

    return [$worker, WorkerCredentialFactory::FAKE_SECRET];
}

function df021Deployment(array $attributes = []): Deployment
{
    $deployment = Deployment::factory()->create($attributes);

    useTenant(Organization::query()->findOrFail($deployment->organization_id));

    return $deployment;
}

/**
 * Synthesize the claim envelope the way ClaimJob does (minus the
 * control-plane-only outbox_id, which ClaimJob strips) so the stored
 * job-specific payload can be contract-validated.
 *
 * @param  array<string, mixed>  $stored
 * @return array<string, mixed>
 */
function df021Enveloped(array $stored, Deployment $deployment, string $jobType, int $maxAttempts): array
{
    unset($stored['outbox_id']);

    return array_merge($stored, [
        'job_id' => (string) Str::uuid(),
        'job_type' => $jobType,
        'contract_version' => 1,
        'lease_token' => (string) Str::uuid(),
        'lease_expires_at' => CarbonImmutable::now()->addSeconds(90)->toIso8601String(),
        'deployment_id' => $deployment->id,
        'organization_id' => $deployment->organization_id,
        'attempt' => 1,
        'max_attempts' => $maxAttempts,
    ]);
}

it('builds a build payload that validates against the build-job contract', function (): void {
    $deployment = df021Deployment();
    $outboxId = (string) Str::uuid7();

    $payload = app(BuildJobPayloadBuilder::class)->build($deployment, $outboxId);

    expect($payload['outbox_id'])->toBe($outboxId)
        ->and($payload['source']['repository'])->toContain('/')
        ->and($payload['source']['ref'])->toBe('refs/heads/main')
        ->and($payload['build']['dockerfile_path'])->toBe('Dockerfile')
        ->and($payload['build']['build_args'])->toEqual((object) [])
        ->and($payload['image']['registry'])->toBe('registry.local:5000')
        ->and($payload['image']['tag'])->toStartWith('df-'.substr($deployment->id, 0, 8).'-'.substr($deployment->commit_sha, 0, 7));

    $enveloped = df021Enveloped($payload, $deployment, 'build', 3);
    $result = df021ContractValidator()->validate(
        json_decode((string) json_encode($enveloped)),
        df021ContractSchema('build-job.schema.json'),
    );

    expect($result->isValid())->toBeTrue();
});

it('builds a deploy payload with env key names only that validates against the deploy-job contract', function (): void {
    $digest = 'sha256:'.str_repeat('a', 64);
    $deployment = df021Deployment([
        'status' => DeploymentStatus::Deploying,
        'image_uri' => 'registry.local:5000/deployflow/app@'.$digest,
        'image_digest' => $digest,
    ]);

    EnvironmentVariable::query()->create([
        'organization_id' => $deployment->organization_id,
        'environment_id' => $deployment->environment_id,
        'key' => 'DATABASE_URL',
        'encrypted_value' => 'super-secret-value',
        'is_secret' => true,
    ]);
    EnvironmentVariable::query()->create([
        'organization_id' => $deployment->organization_id,
        'environment_id' => $deployment->environment_id,
        'key' => 'APP_ENV',
        'encrypted_value' => 'production',
        'is_secret' => false,
    ]);

    $payload = app(DeployJobPayloadBuilder::class)->build($deployment, (string) Str::uuid7());

    expect($payload['runtime']['env_keys'])->toBe(['APP_ENV', 'DATABASE_URL'])
        ->and(json_encode($payload))->not->toContain('super-secret-value')
        ->and($payload['image']['digest'])->toBe($digest)
        ->and($payload['runtime']['container_port'])->toBe(8080)
        ->and($payload['health']['path'])->toBe('/health')
        ->and($payload['strategy']['previous_release'])->toBeNull();

    // The builder must never have selected the encrypted column into
    // the payload; also assert the raw stored payload of a created
    // deploy job (below in the consumer test) stays secret-free.
    $enveloped = df021Enveloped($payload, $deployment, 'deploy', 2);
    $result = df021ContractValidator()->validate(
        json_decode((string) json_encode($enveloped)),
        df021ContractSchema('deploy-job.schema.json'),
    );

    expect($result->isValid())->toBeTrue();
});

it('HandleDeploymentQueued creates exactly one build job and dedupes redelivery', function (): void {
    $deployment = df021Deployment();
    $outboxId = (string) Str::uuid7();
    $job = new HandleDeploymentQueued($deployment->id, $outboxId);

    $job->handle(app(BuildJobPayloadBuilder::class));
    $job->handle(app(BuildJobPayloadBuilder::class));

    $jobs = WorkerJob::query()->where('deployment_id', $deployment->id)->get();

    expect($jobs)->toHaveCount(1)
        ->and($jobs[0]->job_type->value)->toBe('build')
        ->and($jobs[0]->status)->toBe(WorkerJobStatus::Queued)
        ->and($jobs[0]->payload['outbox_id'])->toBe($outboxId);
});

it('HandleDeploymentDeployRequested creates one deploy job and skips without a digest', function (): void {
    $digest = 'sha256:'.str_repeat('b', 64);
    $deployment = df021Deployment([
        'status' => DeploymentStatus::Deploying,
        'image_uri' => 'registry.local:5000/deployflow/app@'.$digest,
        'image_digest' => $digest,
    ]);
    $noDigest = df021Deployment(['status' => DeploymentStatus::Deploying]);

    $consumer = new HandleDeploymentDeployRequested($deployment->id, (string) Str::uuid7());
    $consumer->handle(app(DeployJobPayloadBuilder::class));
    $consumer->handle(app(DeployJobPayloadBuilder::class));

    (new HandleDeploymentDeployRequested($noDigest->id, (string) Str::uuid7()))
        ->handle(app(DeployJobPayloadBuilder::class));

    $jobs = WorkerJob::query()->withoutGlobalScope(BelongsToOrganizationScope::class)
        ->where('deployment_id', $deployment->id)->get();

    expect($jobs)->toHaveCount(1)
        ->and($jobs[0]->job_type->value)->toBe('deploy')
        ->and($jobs[0]->payload['image']['uri'])->toContain('@'.$digest)
        ->and(DB::table('worker_jobs')->where('deployment_id', $noDigest->id)->count())->toBe(0);
});

it('HandleDeploymentCancelRequested cancels queued and leased jobs and transitions the deployment when no live job remains (review M1)', function (): void {
    $deployment = df021Deployment([
        'status' => DeploymentStatus::Deploying,
        'cancellation_requested_at' => CarbonImmutable::now(),
    ]);
    $queued = WorkerJob::factory()->deployJob()->create(['deployment_id' => $deployment->id]);
    $leased = WorkerJob::factory()->leasedBy(
        Worker::factory()->create(),
    )->create(['deployment_id' => $deployment->id]);

    $cloneStep = DeploymentStep::query()->create([
        'deployment_id' => $deployment->id,
        'name' => DeploymentStepName::Deploy,
        'attempt' => 1,
        'status' => DeploymentStepStatus::Running,
        'metadata' => [],
    ]);

    (new HandleDeploymentCancelRequested($deployment->id, (string) Str::uuid7(), $deployment->organization_id))
        ->handle(app(DeploymentStateMachine::class));

    expect($queued->fresh()->status)->toBe(WorkerJobStatus::Cancelled)
        ->and($leased->fresh()->status)->toBe(WorkerJobStatus::Cancelled)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Cancelled)
        ->and($deployment->fresh()->finished_at)->not->toBeNull()
        ->and($cloneStep->fresh()->status)->toBe(DeploymentStepStatus::Skipped)
        ->and($cloneStep->fresh()->finished_at)->toBeNull()
        ->and(DB::table('deployment_events')->where('deployment_id', $deployment->id)
            ->where('message', 'deploying → cancelled')->exists())->toBeTrue();
});

it('HandleDeploymentCancelRequested leaves the deployment untouched while a job is running (review M1)', function (): void {
    $deployment = df021Deployment([
        'status' => DeploymentStatus::Building,
        'cancellation_requested_at' => CarbonImmutable::now(),
    ]);
    $running = WorkerJob::factory()->create([
        'deployment_id' => $deployment->id,
        'status' => WorkerJobStatus::Running,
        'worker_id' => Worker::factory()->create()->id,
        'attempts' => 1,
    ]);

    (new HandleDeploymentCancelRequested($deployment->id, (string) Str::uuid7(), $deployment->organization_id))
        ->handle(app(DeploymentStateMachine::class));

    expect($running->fresh()->status)->toBe(WorkerJobStatus::Running)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Building);
});

it('relay dispatches the deployment event types and leaves unknown types pending', function (): void {
    Bus::fake();
    $deployment = df021Deployment();
    $now = CarbonImmutable::now();

    $ids = [];
    foreach (['deployment.queued', 'deployment.deploy_requested', 'deployment.cancel_requested', 'deployment.unknown_future'] as $type) {
        $id = (string) Str::uuid7();
        $ids[$type] = $id;
        DB::table('outbox_messages')->insert([
            'id' => $id,
            'aggregate_type' => 'Deployment',
            'aggregate_id' => $deployment->id,
            'event_type' => $type,
            'payload' => json_encode(['deployment_id' => $deployment->id, 'organization_id' => $deployment->organization_id], JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    expect((new OutboxRelay(app(Dispatcher::class)))->relayPending())->toBe(3);

    Bus::assertDispatched(HandleDeploymentQueued::class, fn (HandleDeploymentQueued $job): bool => $job->deploymentId === $deployment->id && $job->outboxId === $ids['deployment.queued'] && $job->organizationId === $deployment->organization_id);
    Bus::assertDispatched(HandleDeploymentDeployRequested::class);
    Bus::assertDispatched(HandleDeploymentCancelRequested::class);

    expect(DB::table('outbox_messages')->where('id', $ids['deployment.queued'])->value('status'))->toBe('dispatched')
        ->and(DB::table('outbox_messages')->where('id', $ids['deployment.unknown_future'])->value('status'))->toBe('pending');
});

it('CancelDeployment cancels a queued deployment immediately, cancels queued+leased jobs, and skips live steps (review M1/M2)', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));
    $deployment = df021Deployment();
    $job = WorkerJob::factory()->create(['deployment_id' => $deployment->id]);
    $leasedJob = WorkerJob::factory()->leasedBy(Worker::factory()->create())->create([
        'deployment_id' => $deployment->id,
    ]);
    $queuedStep = DeploymentStep::query()->create([
        'deployment_id' => $deployment->id,
        'name' => DeploymentStepName::Clone,
        'attempt' => 1,
        'status' => DeploymentStepStatus::Queued,
        'metadata' => [],
    ]);
    $succeededStep = DeploymentStep::query()->create([
        'deployment_id' => $deployment->id,
        'name' => DeploymentStepName::Build,
        'attempt' => 1,
        'status' => DeploymentStepStatus::Succeeded,
        'metadata' => [],
    ]);

    $result = app(CancelDeployment::class)->execute($deployment, null);

    expect($result->status)->toBe(DeploymentStatus::Cancelled)
        ->and($result->finished_at)->not->toBeNull()
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Cancelled)
        ->and($leasedJob->fresh()->status)->toBe(WorkerJobStatus::Cancelled)
        ->and($queuedStep->fresh()->status)->toBe(DeploymentStepStatus::Skipped)
        ->and($queuedStep->fresh()->finished_at)->toBeNull()
        ->and($succeededStep->fresh()->status)->toBe(DeploymentStepStatus::Succeeded);

    $event = DB::table('deployment_events')->where('deployment_id', $deployment->id)
        ->where('type', 'status_changed')->first();

    expect($event)->not->toBeNull()
        ->and($event->message)->toBe('queued → cancelled');
});

it('CancelDeployment on a running deployment only records the request once', function (): void {
    $deployment = df021Deployment(['status' => DeploymentStatus::Building]);

    $result = app(CancelDeployment::class)->execute($deployment, null);

    expect($result->status)->toBe(DeploymentStatus::Building)
        ->and($result->cancellation_requested_at)->not->toBeNull();

    $event = DB::table('deployment_events')->where('deployment_id', $deployment->id)
        ->where('type', 'cancellation_requested')->first();

    expect($event)->not->toBeNull()
        ->and(json_decode((string) $event->metadata, true))->toBe(['status' => 'building'])
        ->and(DB::table('outbox_messages')->where('event_type', 'deployment.cancel_requested')->count())->toBe(1)
        ->and(DB::table('deployment_events')->where('deployment_id', $deployment->id)->where('type', 'status_changed')->count())->toBe(0);

    app(CancelDeployment::class)->execute($result->fresh(), null);

    expect(DB::table('outbox_messages')->where('event_type', 'deployment.cancel_requested')->count())->toBe(1)
        ->and(DB::table('deployment_events')->where('deployment_id', $deployment->id)->where('type', 'cancellation_requested')->count())->toBe(1);
});

it('CancelDeployment rejects succeeded and returns failed unchanged', function (): void {
    // finished_at must be after the factory-stamped created_at even when
    // the attribute evaluates in an earlier second (check constraint).
    $succeeded = df021Deployment(['status' => DeploymentStatus::Succeeded, 'finished_at' => CarbonImmutable::now()->addMinute()]);

    expect(fn () => app(CancelDeployment::class)->execute($succeeded, null))
        ->toThrow(CannotCancelAfterActivation::class);

    $failed = df021Deployment([
        'status' => DeploymentStatus::Failed,
        'failure_code' => 'BUILD_FAILED',
        'finished_at' => CarbonImmutable::now()->addMinute(),
    ]);

    $result = app(CancelDeployment::class)->execute($failed, null);

    expect($result->status)->toBe(DeploymentStatus::Failed)
        ->and($result->failure_code)->toBe('BUILD_FAILED');
});

it('reaper cancels an exhausted deployment that had cancellation requested', function (): void {
    [$worker] = df021WorkerWithCredential();
    $deployment = df021Deployment([
        'status' => DeploymentStatus::Cloning,
        'cancellation_requested_at' => CarbonImmutable::now(),
    ]);
    $job = WorkerJob::factory()->leasedBy($worker)->expiredLease()->create([
        'deployment_id' => $deployment->id,
        'attempts' => 3,
        'max_attempts' => 3,
    ]);

    expect(app(ReapExpiredLeases::class)->execute())->toBe(1);

    $stored = DB::table('deployments')->where('id', $deployment->id)->first();

    expect($stored->status)->toBe('cancelled')
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Failed)
        ->and(DB::table('deployment_events')->where('deployment_id', $deployment->id)
            ->where('type', 'status_changed')->value('message'))->toBe('cloning → cancelled');
});

it('claim round-trip keeps empty build_args an object and validates against the build-job contract (review H1)', function (): void {
    $deployment = df021Deployment();
    $outboxId = (string) Str::uuid7();

    (new HandleDeploymentQueued($deployment->id, $outboxId, $deployment->organization_id))
        ->handle(app(BuildJobPayloadBuilder::class));

    [$worker] = df021WorkerWithCredential();

    $payload = app(ClaimJob::class)->execute(
        $worker,
        new ClaimJobData([WorkerJobType::Build], 1),
    );

    expect($payload)->not->toBeNull();

    // Wire round-trip: encode like the claim controller, decode
    // non-associatively so {} vs [] is observable.
    $wire = json_decode((string) json_encode($payload));

    expect($wire)->toBeInstanceOf(stdClass::class)
        ->and($wire->build->build_args)->toBeInstanceOf(stdClass::class)
        ->and($wire->outbox_id ?? null)->toBeNull();

    $result = df021ContractValidator()->validate($wire, df021ContractSchema('build-job.schema.json'));

    expect($result->isValid())->toBeTrue();
});

it('claim skips and cancels jobs whose deployment has cancellation requested (review M1c)', function (): void {
    $deployment = df021Deployment([
        'status' => DeploymentStatus::Building,
        'cancellation_requested_at' => CarbonImmutable::now(),
    ]);
    $job = WorkerJob::factory()->create(['deployment_id' => $deployment->id]);
    $other = df021Deployment();
    $otherJob = WorkerJob::factory()->create(['deployment_id' => $other->id]);

    [$worker] = df021WorkerWithCredential();

    $payload = app(ClaimJob::class)->execute(
        $worker,
        new ClaimJobData([WorkerJobType::Build], 1),
    );

    expect($payload)->not->toBeNull()
        ->and($payload['deployment_id'])->toBe($other->id)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Cancelled)
        ->and($otherJob->fresh()->status)->toBe(WorkerJobStatus::Leased);
});

it('HandleDeploymentQueued dedupes redelivery when outbox id is null (DF-030, FT-13)', function (): void {
    $deployment = df021Deployment();
    $builder = app(BuildJobPayloadBuilder::class);

    // First delivery carries no outbox id (builder stores ''), the
    // redelivery with null must still be a no-op — previously the
    // "" === null comparison missed and created a second job.
    (new HandleDeploymentQueued($deployment->id))->handle($builder);
    (new HandleDeploymentQueued($deployment->id))->handle($builder);

    // And a later redelivery that DOES carry an id must not duplicate
    // either: deployment.queued fires exactly once per deployment.
    (new HandleDeploymentQueued($deployment->id, (string) Str::uuid7()))->handle($builder);

    expect(WorkerJob::query()->where('deployment_id', $deployment->id)->count())->toBe(1);
});

it('HandleDeploymentCancelRequested redelivery transitions exactly once (DF-030, FT-13)', function (): void {
    $deployment = df021Deployment([
        'status' => DeploymentStatus::Deploying,
        'cancellation_requested_at' => CarbonImmutable::now(),
    ]);
    WorkerJob::factory()->deployJob()->create(['deployment_id' => $deployment->id]);

    $consumer = new HandleDeploymentCancelRequested($deployment->id, (string) Str::uuid7(), $deployment->organization_id);
    $consumer->handle(app(DeploymentStateMachine::class));
    $firstFinishedAt = $deployment->fresh()->finished_at;

    $consumer->handle(app(DeploymentStateMachine::class));

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Cancelled)
        ->and($deployment->fresh()->finished_at)->toEqual($firstFinishedAt)
        ->and(DB::table('deployment_events')->where('deployment_id', $deployment->id)
            ->where('message', 'deploying → cancelled')->count())->toBe(1);
});

it('outbox relay crash after dispatch replays to exactly one side effect (DF-030, FT-19)', function (): void {
    // Two deployments, one queued row each, in a single relay batch.
    // The second row closing the batch makes the relay transaction's
    // rollback observable: the FIRST row's dispatched-mark must also
    // roll back when the second dispatch crashes — not explainable
    // by "update never ran".
    $deployments = [df021Deployment(), df021Deployment()];
    $now = CarbonImmutable::now();
    $ids = [(string) Str::uuid7(), (string) Str::uuid7()];

    foreach ($deployments as $index => $deployment) {
        DB::table('outbox_messages')->insert([
            'id' => $ids[$index],
            'aggregate_type' => 'Deployment',
            'aggregate_id' => $deployment->id,
            'event_type' => 'deployment.queued',
            'payload' => json_encode(['deployment_id' => $deployment->id, 'organization_id' => $deployment->organization_id], JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $now,
            'created_at' => $now->addSeconds($index),
            'updated_at' => $now,
        ]);
    }

    // Crash after publishing the SECOND job, before marking dispatched:
    // the whole relay transaction rolls back.
    $crashing = new Df030RecordingDispatcher(crashOnCall: 2);

    try {
        (new OutboxRelay($crashing))->relayPending();
        $this->fail('expected the injected crash to propagate');
    } catch (RuntimeException) {
        // expected
    }

    foreach ($ids as $outboxId) {
        expect(DB::table('outbox_messages')->where('id', $outboxId)->value('status'))->toBe('pending');
    }

    expect($crashing->dispatched)->toHaveCount(2);

    // Next relay run redispatches both outbox ids; every published
    // delivery is handled, but the consumer dedupes (FT-13).
    $recording = new Df030RecordingDispatcher;
    expect((new OutboxRelay($recording))->relayPending())->toBe(2)
        ->and($recording->dispatched)->toHaveCount(2);

    foreach ($ids as $outboxId) {
        expect(DB::table('outbox_messages')->where('id', $outboxId)->value('status'))->toBe('dispatched');
    }

    $published = array_merge($crashing->dispatched, $recording->dispatched);

    foreach ($published as $job) {
        if (! $job instanceof HandleDeploymentQueued) {
            throw new UnexpectedValueException('Relay published an unexpected job type.');
        }

        $job->handle(app(BuildJobPayloadBuilder::class));
    }

    foreach ($deployments as $deployment) {
        // DB::table: the two deployments belong to different tenants
        // and WorkerJob::query() is tenant-scoped to the last handled.
        expect(DB::table('worker_jobs')->where('deployment_id', $deployment->id)->count())->toBe(1);
    }
});

/**
 * Recording Dispatcher for FT-19: captures published jobs and
 * optionally crashes (throws) after publishing, simulating a relay
 * process dying between dispatch and the dispatched mark.
 */
final class Df030RecordingDispatcher implements Dispatcher
{
    /**
     * @var array<int, object>
     */
    public array $dispatched = [];

    private int $calls = 0;

    public function __construct(
        private readonly ?int $crashOnCall = null,
    ) {}

    public function dispatch($job, $handler = null)
    {
        $this->dispatched[] = $job;
        $this->calls++;

        if ($this->crashOnCall !== null && $this->calls >= $this->crashOnCall) {
            throw new RuntimeException('Simulated relay crash after publish.');
        }

        return null;
    }

    public function dispatchNow($job, $handler = null)
    {
        return $this->dispatch($job, $handler);
    }

    public function dispatchAfterResponse($job, $handler = null)
    {
        $this->dispatch($job, $handler);
    }

    public function dispatchSync($job, $handler = null)
    {
        return $job;
    }

    public function dispatchToQueue($job, $queue = null)
    {
        return $this->dispatch($job);
    }

    public function chain($jobs = null)
    {
        return $this;
    }

    public function hasCommandHandler($command)
    {
        return false;
    }

    public function getCommandHandler($command)
    {
        return null;
    }

    public function pipeThrough(array $pipes)
    {
        return $this;
    }

    public function map(array $map)
    {
        return $this;
    }
}
