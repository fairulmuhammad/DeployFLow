<?php

declare(strict_types=1);

use App\Application\DTOs\Deployments\CreateDeploymentData;
use App\Domain\Deployments\Actions\CreateDeployment;
use App\Domain\Deployments\Enums\DeploymentTrigger;
use App\Domain\Deployments\Exceptions\DeploymentAlreadyRunning;
use App\Domain\Deployments\Exceptions\IdempotencyKeyMissing;
use App\Domain\Deployments\Exceptions\IdempotencyKeyReused;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase as PhpunitTestCase;

uses(RefreshDatabase::class);

/**
 * DF-030 idempotency suite (SEC-08/09, FT-13/19/20; ADR-016).
 *
 * Sequential replay/hash tests run inside RefreshDatabase. The
 * concurrency tests commit their seed rows (children on separate PDO
 * connections cannot see the test transaction), fork real worker
 * processes, and delete the organization in a finally block.
 */

/**
 * @return array{organization_id: string, application_id: string, environment_id: string}
 */
function df030Context(): array
{
    $factoryDeployment = Deployment::factory()->create();

    $context = [
        'organization_id' => $factoryDeployment->organization_id,
        'application_id' => $factoryDeployment->application_id,
        'environment_id' => $factoryDeployment->environment_id,
    ];

    DB::table('deployments')->where('id', $factoryDeployment->id)->delete();

    useTenant(Organization::query()->findOrFail($context['organization_id']));

    return $context;
}

/**
 * Same context, but committed so forked children (separate connections)
 * can see the seed. Caller must delete the organization afterwards.
 *
 * @return array{organization_id: string, application_id: string, environment_id: string}
 */
function df030CommittedContext(): array
{
    $context = df030Context();

    DB::commit();

    return $context;
}

function df030CleanupCommitted(string $organizationId): void
{
    DB::table('organizations')->where('id', $organizationId)->delete();
}

/**
 * @param  array{organization_id: string, application_id: string, environment_id: string}  $context
 * @param  array<string, mixed>  $overrides
 */
function df030Data(array $context, array $overrides = []): CreateDeploymentData
{
    return new CreateDeploymentData(
        organizationId: $context['organization_id'],
        applicationId: $context['application_id'],
        environmentId: $overrides['environmentId'] ?? $context['environment_id'],
        commitSha: $overrides['commitSha'] ?? str_repeat('a', 40),
        branch: $overrides['branch'] ?? 'main',
        triggerType: $overrides['triggerType'] ?? DeploymentTrigger::Manual,
        triggeredBy: $overrides['triggeredBy'] ?? null,
        idempotencyKey: $overrides['idempotencyKey'] ?? null,
        sourceEventId: $overrides['sourceEventId'] ?? null,
        sourceDeploymentId: $overrides['sourceDeploymentId'] ?? null,
        sourceEventDeliveryId: $overrides['sourceEventDeliveryId'] ?? null,
    );
}

/**
 * Raw PDO to the test database (separate connection/session from the
 * application's), for held locks / uncommitted inserts.
 */
function df030RawPdo(): PDO
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $config */
    $config = config('database.connections.pgsql');

    return new PDO(
        "pgsql:host={$config['host']};port={$config['port']};dbname={$config['database']}",
        (string) $config['username'],
        (string) $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

/**
 * Fork a child that runs one CreateDeployment on its own reconnected
 * connection and writes a JSON outcome file. Returns the child pid.
 */
function df030ForkCreate(CreateDeploymentData $data, string $resultFile): int
{
    $pid = pcntl_fork();

    if ($pid === 0) {
        // Child: drop inherited PDO (fresh connection), run, report.
        DB::purge();

        try {
            $result = app(CreateDeployment::class)->execute($data);
            $payload = [
                'ok' => true,
                'replayed' => $result->replayed,
                'deployment_id' => (string) $result->deployment->getKey(),
            ];
        } catch (Throwable $exception) {
            $payload = [
                'ok' => false,
                'error' => $exception::class,
                'message' => $exception->getMessage(),
            ];
        }

        file_put_contents($resultFile, (string) json_encode($payload));

        // SIGKILL: skip inherited destructors/shutdown handlers.
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }

    return $pid;
}

/**
 * Backends blocked on locks (excluding the probing connection).
 * pg_locks is used because the app role cannot see other backends'
 * wait events in pg_stat_activity.
 */
function df030LockWaiterCount(PDO $raw): int
{
    $statement = $raw->query(
        'SELECT count(*) FROM pg_locks WHERE NOT granted AND pid <> pg_backend_pid()'
    );

    return $statement === false ? 0 : (int) $statement->fetchColumn();
}

function df030RequireFork(): void
{
    if (! function_exists('pcntl_fork')) {
        PhpunitTestCase::markTestSkipped('pcntl_fork unavailable in this PHP build');
    }
}

/**
 * @return array<string, mixed>
 */
function df030ReadOutcome(string $resultFile): array
{
    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) file_get_contents($resultFile), true, 512, JSON_THROW_ON_ERROR);

    return $payload;
}

it('stores a request_hash and replays the same key+body through the hash path (SEC-08)', function (): void {
    $context = df030Context();
    $data = df030Data($context, ['idempotencyKey' => 'hash-1']);
    $action = app(CreateDeployment::class);

    $first = $action->execute($data);
    $second = $action->execute($data);

    expect($first->replayed)->toBeFalse()
        ->and($second->replayed)->toBeTrue()
        ->and($second->deployment->id)->toBe($first->deployment->id)
        ->and($first->deployment->request_hash)->toMatch('/\A[0-9a-f]{64}\z/')
        ->and(DB::table('deployments')->where('environment_id', $context['environment_id'])->count())->toBe(1)
        ->and(DB::table('outbox_messages')->where('aggregate_id', $first->deployment->id)->count())->toBe(1);
});

it('excludes webhook source event and delivery id from request hash identity (DF-035)', function (): void {
    $context = df030Context();
    $action = app(CreateDeployment::class);
    $eventA = (string) Str::uuid7();
    $eventB = (string) Str::uuid7();

    foreach ([$eventA => 'df030-delivery-a', $eventB => 'df030-delivery-b'] as $eventId => $deliveryId) {
        DB::table('github_webhook_events')->insert([
            'id' => $eventId,
            'delivery_id' => $deliveryId,
            'event_type' => 'push',
            'payload' => json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR),
            'payload_sha256' => str_repeat('a', 64),
            'status' => 'received',
            'received_at' => now(),
        ]);
    }

    $first = $action->execute(df030Data($context, [
        'idempotencyKey' => 'hash-webhook-1',
        'sourceEventId' => $eventA,
        'sourceEventDeliveryId' => 'df030-delivery-a',
    ]));

    $second = $action->execute(df030Data($context, [
        'idempotencyKey' => 'hash-webhook-1',
        'sourceEventId' => $eventB,
        'sourceEventDeliveryId' => 'df030-delivery-b',
    ]));

    $audit = DB::table('audit_logs')
        ->where('action', 'deployment.created')
        ->where('resource_id', $first->deployment->id)
        ->firstOrFail();
    $auditMetadata = json_decode((string) $audit->metadata, true, 512, JSON_THROW_ON_ERROR);

    expect($second->replayed)->toBeTrue()
        ->and($second->deployment->id)->toBe($first->deployment->id)
        ->and($second->deployment->source_event_id)->toBe($eventA)
        ->and(DB::table('deployments')->where('environment_id', $context['environment_id'])->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'deployment.created')->where('resource_id', $first->deployment->id)->count())->toBe(1)
        ->and($auditMetadata['source_event_id'] ?? null)->toBe($eventA)
        ->and($auditMetadata['webhook_delivery_id'] ?? null)->toBe('df030-delivery-a');
});

it('rejects the same key with a different body through the hash path (SEC-09)', function (): void {
    $context = df030Context();
    $action = app(CreateDeployment::class);

    $action->execute(df030Data($context, ['idempotencyKey' => 'hash-2']));

    expect(fn (): mixed => $action->execute(df030Data($context, [
        'idempotencyKey' => 'hash-2',
        'commitSha' => str_repeat('b', 40),
    ])))->toThrow(IdempotencyKeyReused::class);

    expect(DB::table('deployments')->where('environment_id', $context['environment_id'])->count())->toBe(1);
});

it('replays the same key+body from a different actor (actor is not request identity)', function (): void {
    $context = df030Context();
    $action = app(CreateDeployment::class);
    $firstUser = (string) User::factory()->create()->getKey();
    $secondUser = (string) User::factory()->create()->getKey();

    $first = $action->execute(df030Data($context, [
        'idempotencyKey' => 'hash-actor',
        'triggeredBy' => $firstUser,
    ]));
    $second = $action->execute(df030Data($context, [
        'idempotencyKey' => 'hash-actor',
        'triggeredBy' => $secondUser,
    ]));

    expect($second->replayed)->toBeTrue()
        ->and($second->deployment->id)->toBe($first->deployment->id)
        ->and($second->deployment->triggered_by)->toBe($firstUser);
});

it('scopes the key per environment: same key in another environment is allowed (SEC-08)', function (): void {
    $context = df030Context();
    $action = app(CreateDeployment::class);

    $otherEnvironment = DB::table('environments')->insertGetId([
        'id' => (string) Str::uuid7(),
        'organization_id' => $context['organization_id'],
        'application_id' => $context['application_id'],
        'name' => 'df030-second',
        'branch' => 'main',
        'status' => 'active',
        'deployment_strategy' => 'blue_green',
        'public_host' => 'df030-second.df030.apps.deployflow.test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $first = $action->execute(df030Data($context, ['idempotencyKey' => 'shared-key']));
    $second = $action->execute(df030Data($context, [
        'environmentId' => $otherEnvironment,
        'idempotencyKey' => 'shared-key',
    ]));

    expect($first->replayed)->toBeFalse()
        ->and($second->replayed)->toBeFalse()
        ->and($second->deployment->id)->not->toBe($first->deployment->id)
        ->and(DB::table('deployments')->where('idempotency_key', 'shared-key')->count())->toBe(2);
});

it('falls back to field equality for legacy rows without a request_hash (SEC-09)', function (): void {
    $context = df030Context();
    $action = app(CreateDeployment::class);

    $first = $action->execute(df030Data($context, ['idempotencyKey' => 'legacy-1']));

    DB::table('deployments')->where('id', $first->deployment->id)->update(['request_hash' => null]);

    $replay = $action->execute(df030Data($context, ['idempotencyKey' => 'legacy-1']));

    expect($replay->replayed)->toBeTrue()
        ->and($replay->deployment->id)->toBe($first->deployment->id);

    expect(fn (): mixed => $action->execute(df030Data($context, [
        'idempotencyKey' => 'legacy-1',
        'branch' => 'release',
    ])))->toThrow(IdempotencyKeyReused::class);
});

it('rejects an oversized idempotency key at the action boundary, not as a 500 (DF-030)', function (): void {
    $context = df030Context();

    expect(fn (): mixed => app(CreateDeployment::class)->execute(df030Data($context, [
        'idempotencyKey' => str_repeat('k', 129),
    ])))->toThrow(IdempotencyKeyMissing::class)
        ->and(DB::table('deployments')->where('environment_id', $context['environment_id'])->count())->toBe(0);
});

it('serializes concurrent creates on the environment row lock (FT-20 mechanism)', function (): void {
    $context = df030CommittedContext();
    $raw = df030RawPdo();
    $caught = null;

    try {
        // Hold the environment row lock on a separate connection. The
        // action's lockForUpdate must block (statement_timeout fires);
        // without that lock the create would proceed immediately.
        $raw->beginTransaction();
        $raw->prepare('SELECT id FROM environments WHERE id = :env FOR UPDATE')
            ->execute(['env' => $context['environment_id']]);

        DB::statement("SET SESSION statement_timeout = '2000'");

        try {
            app(CreateDeployment::class)->execute(df030Data($context, ['idempotencyKey' => 'lock-1']));
        } catch (QueryException $exception) {
            $caught = $exception;
        } finally {
            DB::statement('RESET statement_timeout');
        }

        $raw->commit();

        // Lock released: the same create now succeeds exactly once.
        $result = app(CreateDeployment::class)->execute(df030Data($context, ['idempotencyKey' => 'lock-1']));

        expect($caught)->not->toBeNull()
            ->and($caught !== null && (str_contains($caught->getMessage(), '57014') || (string) $caught->getCode() === '57014'))->toBeTrue('expected a lock-wait statement timeout (57014)')
            ->and($result->replayed)->toBeFalse()
            ->and(DB::table('deployments')->where('environment_id', $context['environment_id'])->count())->toBe(1);
    } finally {
        if ($raw->inTransaction()) {
            $raw->rollBack();
        }

        df030CleanupCommitted($context['organization_id']);
    }
});

it('accepts exactly one of two concurrent creates for the same environment (FT-20)', function (): void {
    df030RequireFork();

    $context = df030CommittedContext();
    $fileA = tempnam(sys_get_temp_dir(), 'df030-race-a-');
    $fileB = tempnam(sys_get_temp_dir(), 'df030-race-b-');
    $raw = df030RawPdo();
    $outcomes = [];
    $sawBarrier = false;

    try {
        // Barrier (DF-030 review): hold the environment row lock
        // BEFORE forking so both children genuinely contend for it,
        // then release only once both are queued on the lock. Without
        // this the test could pass purely sequentially.
        $raw->beginTransaction();
        $raw->prepare('SELECT id FROM environments WHERE id = :env FOR UPDATE')
            ->execute(['env' => $context['environment_id']]);

        $pidA = df030ForkCreate(df030Data($context, ['idempotencyKey' => 'race-a']), $fileA);
        $pidB = df030ForkCreate(df030Data($context, ['idempotencyKey' => 'race-b']), $fileB);

        $deadline = microtime(true) + 10.0;

        while (microtime(true) < $deadline) {
            if (df030LockWaiterCount($raw) >= 2) {
                $sawBarrier = true;
                break;
            }

            usleep(25_000);
        }

        $raw->commit();

        pcntl_waitpid($pidA, $statusA);
        pcntl_waitpid($pidB, $statusB);

        $outcomes = [df030ReadOutcome($fileA), df030ReadOutcome($fileB)];
        $deployments = DB::table('deployments')->where('environment_id', $context['environment_id'])->count();
    } finally {
        if ($raw->inTransaction()) {
            $raw->rollBack();
        }

        df030CleanupCommitted($context['organization_id']);
        @unlink($fileA);
        @unlink($fileB);
    }

    $winners = array_values(array_filter($outcomes, fn (array $outcome): bool => ($outcome['ok'] ?? false) === true));
    $losers = array_values(array_filter($outcomes, fn (array $outcome): bool => ($outcome['ok'] ?? true) === false));

    expect($sawBarrier)->toBeTrue('both children never queued on the environment lock')
        ->and($deployments)->toBe(1)
        ->and($winners)->toHaveCount(1)
        ->and($winners[0]['replayed'] ?? null)->toBeFalse()
        ->and($losers)->toHaveCount(1)
        ->and($losers[0]['error'] ?? null)->toBe(DeploymentAlreadyRunning::class);
});

it('replays a concurrent create through the raced re-check after the winner commits (SEC-08)', function (): void {
    df030RequireFork();

    $context = df030CommittedContext();
    $resultFile = tempnam(sys_get_temp_dir(), 'df030-seccatch-');
    $winnerId = (string) Str::uuid7();
    $raw = df030RawPdo();
    $outcome = null;

    try {
        // Winner: uncommitted insert holding the (environment_id, key)
        // unique slot, on a separate connection.
        $raw->beginTransaction();
        $raw->prepare(
            'INSERT INTO deployments (
                id, organization_id, application_id, environment_id, triggered_by,
                trigger_type, source_event_id, rollback_of_deployment_id, commit_sha,
                branch, image_uri, image_digest, status, failure_code, failure_reason,
                idempotency_key, request_hash, cancellation_requested_at, started_at,
                finished_at, created_at, updated_at
            ) VALUES (
                :id, :org, :app, :env, NULL,
                :trigger, NULL, NULL, :commit,
                :branch, NULL, NULL, :status, NULL, NULL,
                :key, NULL, NULL, NULL,
                NULL, :created_at, :updated_at
            )'
        )->execute([
            'id' => $winnerId,
            'org' => $context['organization_id'],
            'app' => $context['application_id'],
            'env' => $context['environment_id'],
            'trigger' => 'manual',
            'commit' => str_repeat('c', 40),
            'branch' => 'main',
            'status' => 'queued',
            'key' => 'race-catch-1',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // Loser: real action create with the same key+body in a child
        // process. It passes its lookups (winner invisible), then its
        // environment lockForUpdate blocks on the winner's FK KEY
        // SHARE lock. After the winner commits, the loser's
        // in-transaction raced re-check finds the winner and replays;
        // the QueryException catch stays defense-in-depth (the env
        // lock serializes before any insert race can occur).
        $pid = df030ForkCreate(df030Data($context, [
            'commitSha' => str_repeat('c', 40),
            'idempotencyKey' => 'race-catch-1',
        ]), $resultFile);

        // Wait until the child is actually blocked on the lock, then
        // commit the winner so the raced re-check can replay it.
        $deadline = microtime(true) + 10.0;
        $sawWaiter = false;

        while (microtime(true) < $deadline) {
            if (df030LockWaiterCount($raw) > 0) {
                $sawWaiter = true;
                break;
            }

            usleep(25_000);
        }

        $raw->commit();
        pcntl_waitpid($pid, $status);

        $outcome = df030ReadOutcome($resultFile);
        $keyRows = DB::table('deployments')
            ->where('environment_id', $context['environment_id'])
            ->where('idempotency_key', 'race-catch-1')
            ->count();

        expect($sawWaiter)->toBeTrue('child never blocked on the environment lock');
    } finally {
        if ($raw->inTransaction()) {
            $raw->rollBack();
        }

        df030CleanupCommitted($context['organization_id']);
        @unlink($resultFile);
    }

    expect($outcome)->not->toBeNull()
        ->and($outcome['ok'] ?? null)->toBeTrue()
        ->and($outcome['replayed'] ?? null)->toBeTrue()
        ->and($outcome['deployment_id'] ?? null)->toBe($winnerId)
        ->and($keyRows)->toBe(1);
});
