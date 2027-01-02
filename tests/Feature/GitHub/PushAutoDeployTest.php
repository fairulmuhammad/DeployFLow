<?php

declare(strict_types=1);

use App\Application\DTOs\GitHub\GitHubWebhookEventData;
use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentTrigger;
use App\Domain\Environments\Models\Environment;
use App\Domain\GitHub\Actions\GitHubWebhookEventProcessor;
use App\Domain\GitHub\Actions\RecordGitHubWebhookEvent;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Infrastructure\Queue\OutboxRelay;
use App\Jobs\ProcessGithubWebhook;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase as PhpunitTestCase;

uses(RefreshDatabase::class);

/**
 * DF-035 push webhook auto-deploy suite (FR-009).
 *
 * Sequential tests run inside RefreshDatabase. The concurrency test commits
 * its fixtures, forks real worker processes, and deletes them in finally.
 */

/**
 * @param  array<string, mixed>  $repositoryOverrides
 * @return array{owner: User, organization: Organization, installation: GitHubInstallation, repository: Repository}
 */
function df035Tenant(int $installationExternalId = 4242, int $repositoryExternalId = 9001, array $repositoryOverrides = []): array
{
    $owner = User::factory()->create();
    $organization = Organization::factory()->ownedBy($owner)->create();
    useTenant($organization);

    $installation = GitHubInstallation::query()->create([
        'organization_id' => $organization->getKey(),
        'installation_id' => $installationExternalId,
        'account_login' => 'df035-acme-'.$installationExternalId,
        'account_type' => 'Organization',
        'status' => 'active',
    ]);

    $repository = Repository::query()->create(array_merge([
        'organization_id' => $organization->getKey(),
        'github_installation_id' => $installation->getKey(),
        'external_id' => $repositoryExternalId,
        'full_name' => 'acme/api',
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ], $repositoryOverrides));

    return [
        'owner' => $owner,
        'organization' => $organization,
        'installation' => $installation,
        'repository' => $repository,
    ];
}

/**
 * @param  array{owner: User, organization: Organization, installation: GitHubInstallation, repository: Repository}  $tenant
 * @param  array<string, mixed>  $overrides
 */
function df035Application(array $tenant, string $name = 'API', array $overrides = []): Application
{
    useTenant($tenant['organization']);

    return Application::query()->create(array_merge([
        'organization_id' => $tenant['organization']->getKey(),
        'repository_id' => $tenant['repository']->getKey(),
        'name' => $name,
        'slug' => 'app-'.Str::lower(Str::random(10)),
        'build_configuration' => ['dockerfile_path' => 'Dockerfile', 'context' => '.', 'container_port' => 8080],
        'health_check_path' => '/health',
        'created_by' => $tenant['owner']->getKey(),
    ], $overrides));
}

/**
 * @param  array{owner: User, organization: Organization, installation: GitHubInstallation, repository: Repository}  $tenant
 * @param  array<string, mixed>  $overrides
 */
function df035Environment(array $tenant, Application $application, string $name = 'production', array $overrides = []): Environment
{
    useTenant($tenant['organization']);

    return Environment::query()->create(array_merge([
        'organization_id' => $tenant['organization']->getKey(),
        'application_id' => $application->getKey(),
        'name' => $name,
        'branch' => 'main',
        'is_auto_deploy' => true,
        'status' => 'active',
        'deployment_strategy' => 'blue_green',
        'public_host' => Str::lower(Str::random(12)).'.apps.deployflow.test',
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $payload
 * @return array{id: string, delivery_id: string}
 */
function df035InsertEvent(
    array $payload,
    ?string $deliveryId = null,
    ?int $installationExternalId = 4242,
    ?int $repositoryExternalId = 9001,
    string $eventType = 'push',
): array {
    $eventId = (string) Str::uuid7();
    $deliveryId ??= 'df035-'.Str::uuid7();

    DB::table('github_webhook_events')->insert([
        'id' => $eventId,
        'delivery_id' => $deliveryId,
        'event_type' => $eventType,
        'action' => null,
        'organization_id' => null,
        'installation_external_id' => $installationExternalId,
        'repository_external_id' => $repositoryExternalId,
        'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        'payload_sha256' => str_repeat('a', 64),
        'status' => 'received',
        'error' => null,
        'received_at' => Carbon::now(),
        'processed_at' => null,
    ]);

    return ['id' => $eventId, 'delivery_id' => $deliveryId];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function df035PushPayload(?string $sha = null, array $overrides = []): array
{
    return array_replace([
        'ref' => 'refs/heads/main',
        'after' => $sha ?? str_repeat('a', 40),
        'deleted' => false,
        'repository' => ['id' => 9001],
        'installation' => ['id' => 4242],
    ], $overrides);
}

/**
 * @param  array{id: string, delivery_id: string}  $event
 */
function df035Process(array $event): void
{
    app(GitHubWebhookEventProcessor::class)->process($event['id']);
}

/**
 * @return array<string, mixed>
 */
function df035EventRow(string $eventId): array
{
    $row = DB::table('github_webhook_events')->where('id', $eventId)->first();

    if ($row === null) {
        throw new RuntimeException('Webhook event row not found: '.$eventId);
    }

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode((string) json_encode($row), true, 512, JSON_THROW_ON_ERROR);

    return $decoded;
}

/**
 * Capture `webhook.push.*` log events recorded after registration.
 *
 * @return ArrayObject<int, array{message: string, context: array<string, mixed>}>
 */
function df035LogCollector(): ArrayObject
{
    $captured = new ArrayObject;

    Log::listen(function (MessageLogged $event) use ($captured): void {
        if (str_starts_with($event->message, 'webhook.push.')) {
            $captured->append([
                'message' => $event->message,
                'context' => $event->context,
            ]);
        }
    });

    return $captured;
}

/**
 * @param  ArrayObject<int, array{message: string, context: array<string, mixed>}>  $captured
 * @return list<array{message: string, context: array<string, mixed>}>
 */
function df035LogsByMessage(ArrayObject $captured, string $message): array
{
    return array_values(array_filter(
        $captured->getArrayCopy(),
        static fn (array $entry): bool => $entry['message'] === $message,
    ));
}

/**
 * @param  array{owner: User, organization: Organization, installation: GitHubInstallation, repository: Repository}  $tenant
 * @param  array<string, mixed>  $overrides
 */
function df035InsertDeployment(array $tenant, Application $application, Environment $environment, array $overrides = []): string
{
    $id = (string) Str::uuid7();
    $now = Carbon::now();

    DB::table('deployments')->insert(array_merge([
        'id' => $id,
        'organization_id' => $tenant['organization']->getKey(),
        'application_id' => $application->getKey(),
        'environment_id' => $environment->getKey(),
        'triggered_by' => null,
        'trigger_type' => DeploymentTrigger::Manual->value,
        'source_event_id' => null,
        'rollback_of_deployment_id' => null,
        'commit_sha' => str_repeat('b', 40),
        'branch' => 'main',
        'image_uri' => null,
        'image_digest' => null,
        'status' => DeploymentStatus::Queued->value,
        'failure_code' => null,
        'failure_reason' => null,
        'idempotency_key' => null,
        'request_hash' => null,
        'cancellation_requested_at' => null,
        'started_at' => null,
        'finished_at' => null,
        'created_at' => $now,
        'updated_at' => $now,
    ], $overrides));

    return $id;
}

/**
 * Raw PDO connection to the test database (separate session from the app).
 */
function df035RawPdo(): PDO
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
 * Fork a child that processes one event on its own reconnected connection and
 * writes a JSON outcome (including captured push logs) to `$resultFile`.
 */
function df035ForkProcessEvent(string $eventId, string $resultFile): int
{
    $pid = pcntl_fork();

    if ($pid === 0) {
        DB::purge();

        $captured = new ArrayObject;
        Log::listen(function (MessageLogged $event) use ($captured): void {
            if (str_starts_with($event->message, 'webhook.push.')) {
                $captured->append([
                    'message' => $event->message,
                    'context' => $event->context,
                ]);
            }
        });

        try {
            app(GitHubWebhookEventProcessor::class)->process($eventId);
            $payload = ['ok' => true, 'logs' => $captured->getArrayCopy()];
        } catch (Throwable $exception) {
            $payload = [
                'ok' => false,
                'error' => $exception::class,
                'message' => $exception->getMessage(),
                'logs' => $captured->getArrayCopy(),
            ];
        }

        file_put_contents($resultFile, (string) json_encode($payload, JSON_THROW_ON_ERROR));

        // SIGKILL: skip inherited destructors/shutdown handlers.
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }

    return $pid;
}

/**
 * Backends in this test database blocked on a lock (excluding the probe).
 */
function df035LockWaiterCount(PDO $raw): int
{
    // Row-lock waiters show up as transactionid locks (database is NULL on
    // PostgreSQL 17), so match the df030 barrier query: all ungranted locks.
    $statement = $raw->query(
        'SELECT count(*) FROM pg_locks WHERE NOT granted AND pid <> pg_backend_pid()'
    );

    return $statement === false ? 0 : (int) $statement->fetchColumn();
}

function df035RequireFork(): void
{
    if (! function_exists('pcntl_fork')) {
        PhpunitTestCase::markTestSkipped('pcntl_fork unavailable in this PHP build');
    }
}

/**
 * @return array<string, mixed>
 */
function df035ReadOutcome(string $resultFile): array
{
    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) file_get_contents($resultFile), true, 512, JSON_THROW_ON_ERROR);

    return $payload;
}

/**
 * @param  array<int, string>  $eventIds
 */
function df035CleanupCommitted(string $organizationId, array $eventIds = []): void
{
    $deploymentIds = DB::table('deployments')->where('organization_id', $organizationId)->pluck('id')->all();

    if ($deploymentIds !== []) {
        DB::table('outbox_messages')
            ->where('aggregate_type', 'Deployment')
            ->whereIn('aggregate_id', $deploymentIds)
            ->delete();
    }

    if ($eventIds !== []) {
        DB::table('outbox_messages')
            ->where('aggregate_type', 'github_webhook_event')
            ->whereIn('aggregate_id', $eventIds)
            ->delete();
    }

    DB::table('audit_logs')->where('organization_id', $organizationId)->delete();
    DB::table('organizations')->where('id', $organizationId)->delete();

    if ($eventIds !== []) {
        DB::table('github_webhook_events')->whereIn('id', $eventIds)->delete();
    }
}

it('creates one queued webhook deployment for the matching environment and processes the event', function (): void {
    $tenant = df035Tenant();
    $application = df035Application($tenant);
    $environment = df035Environment($tenant, $application);

    $logs = df035LogCollector();
    $sha = str_repeat('a', 40);

    $event = df035InsertEvent(df035PushPayload($sha, [
        'repository' => [
            'id' => 9001,
            'full_name' => 'acme/renamed',
            'default_branch' => 'trunk',
            'private' => false,
            'archived' => false,
        ],
    ]));

    df035Process($event);

    $organizationId = (string) $tenant['organization']->getKey();
    $eventRow = df035EventRow($event['id']);

    expect($eventRow['status'])->toBe('processed')
        ->and($eventRow['organization_id'])->toBe($organizationId)
        ->and($eventRow['processed_at'])->not->toBeNull()
        ->and($eventRow['error'])->toBeNull();

    $deployments = DB::table('deployments')->where('organization_id', $organizationId)->get();
    expect($deployments)->toHaveCount(1);

    /** @var object $deployment */
    $deployment = $deployments->first();
    $deploymentId = (string) $deployment->id;
    $expectedKey = 'webhook:'.$event['delivery_id'].':'.$environment->getKey();

    expect($expectedKey === 'webhook:'.$event['delivery_id'].':'.$environment->getKey())->toBeTrue()
        ->and(strlen($expectedKey) <= 128)->toBeTrue()
        ->and($deployment->application_id)->toBe($application->getKey())
        ->and($deployment->environment_id)->toBe($environment->getKey())
        ->and($deployment->triggered_by)->toBeNull()
        ->and($deployment->trigger_type)->toBe('webhook')
        ->and($deployment->source_event_id)->toBe($event['id'])
        ->and($deployment->commit_sha)->toBe($sha)
        ->and($deployment->branch)->toBe('main')
        ->and($deployment->status)->toBe('queued')
        ->and($deployment->idempotency_key)->toBe($expectedKey)
        ->and($deployment->request_hash)->toMatch('/\A[0-9a-f]{64}\z/');

    $steps = DB::table('deployment_steps')
        ->where('deployment_id', $deploymentId)
        ->pluck('name')
        ->all();
    sort($steps);

    expect($steps)->toBe(['activate', 'build', 'clone', 'deploy', 'health_check', 'pull', 'push'])
        ->and(DB::table('deployment_steps')->where('deployment_id', $deploymentId)->where('status', 'queued')->count())->toBe(7)
        ->and(DB::table('deployment_steps')->where('deployment_id', $deploymentId)->where('attempt', 1)->count())->toBe(7);

    $deploymentEvent = DB::table('deployment_events')->where('deployment_id', $deploymentId)->first();
    expect($deploymentEvent)->not->toBeNull()
        ->and((int) $deploymentEvent->sequence)->toBe(1)
        ->and($deploymentEvent->type)->toBe('status_changed')
        ->and($deploymentEvent->message)->toBe('none → queued')
        ->and(json_decode((string) $deploymentEvent->metadata, true))->toEqual(['from' => null, 'to' => 'queued']);

    $outbox = DB::table('outbox_messages')
        ->where('aggregate_type', 'Deployment')
        ->where('aggregate_id', $deploymentId)
        ->get();
    expect($outbox)->toHaveCount(1);
    /** @var object $queued */
    $queued = $outbox->first();
    expect($queued->event_type)->toBe('deployment.queued')
        ->and($queued->status)->toBe('pending')
        ->and(json_decode((string) $queued->payload, true))->toMatchArray([
            'deployment_id' => $deploymentId,
            'organization_id' => $organizationId,
            'application_id' => $application->getKey(),
            'environment_id' => $environment->getKey(),
            'commit_sha' => $sha,
            'branch' => 'main',
            'trigger_type' => 'webhook',
        ]);

    $audit = DB::table('audit_logs')
        ->where('action', 'deployment.created')
        ->where('resource_id', $deploymentId)
        ->first();
    expect($audit)->not->toBeNull()
        ->and($audit->organization_id)->toBe($organizationId)
        ->and($audit->actor_type)->toBe('system')
        ->and($audit->actor_id)->toBeNull()
        ->and($audit->resource_type)->toBe('Deployment');

    /** @var array<string, mixed> $metadata */
    $metadata = json_decode((string) $audit->metadata, true);
    expect($metadata)->toMatchArray([
        'environment_id' => $environment->getKey(),
        'application_id' => $application->getKey(),
        'commit_sha' => $sha,
        'trigger_type' => 'webhook',
        'source_event_id' => $event['id'],
        'webhook_delivery_id' => $event['delivery_id'],
    ]);
    expect(array_key_exists('rollback_of_deployment_id', $metadata))->toBeFalse()
        ->and(array_key_exists('target_release_id', $metadata))->toBeFalse();

    $repository = DB::table('repositories')->where('id', $tenant['repository']->getKey())->first();
    expect($repository->full_name)->toBe('acme/renamed')
        ->and($repository->default_branch)->toBe('trunk')
        ->and($repository->is_private)->toBeFalse()
        ->and($repository->is_archived)->toBeFalse();

    $deployedLogs = df035LogsByMessage($logs, 'webhook.push.deployed');
    expect($deployedLogs)->toHaveCount(1)
        ->and($deployedLogs[0]['context'])->toMatchArray([
            'event_id' => $event['id'],
            'delivery_id' => $event['delivery_id'],
            'organization_id' => $organizationId,
            'application_id' => $application->getKey(),
            'environment_id' => $environment->getKey(),
            'deployment_id' => $deploymentId,
            'branch' => 'main',
            'commit_sha' => $sha,
            'replayed' => false,
        ]);

    $processedLogs = df035LogsByMessage($logs, 'webhook.push.processed');
    expect($processedLogs)->toHaveCount(1)
        ->and($processedLogs[0]['context'])->toMatchArray([
            'event_id' => $event['id'],
            'delivery_id' => $event['delivery_id'],
            'organization_id' => $organizationId,
            'repository_id' => $tenant['repository']->getKey(),
            'branch' => 'main',
            'commit_sha' => $sha,
            'matched' => 1,
            'deployed' => 1,
            'replayed' => 0,
            'skipped' => 0,
        ]);
});

it('deploys every matching environment across multiple applications sharing a repository', function (): void {
    $tenant = df035Tenant();
    $organizationId = (string) $tenant['organization']->getKey();

    $applicationOne = df035Application($tenant, 'One');
    $production = df035Environment($tenant, $applicationOne, 'production', ['branch' => 'main']);
    $staging = df035Environment($tenant, $applicationOne, 'staging', ['branch' => 'main']);
    $development = df035Environment($tenant, $applicationOne, 'development', ['branch' => 'develop']);

    $applicationTwo = df035Application($tenant, 'Two');
    $preview = df035Environment($tenant, $applicationTwo, 'preview', ['branch' => 'main']);

    useTenant($tenant['organization']);
    $otherRepository = Repository::query()->create([
        'organization_id' => $organizationId,
        'github_installation_id' => $tenant['installation']->getKey(),
        'external_id' => 9002,
        'full_name' => 'acme/other',
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ]);
    $applicationThree = df035Application($tenant, 'Three', ['repository_id' => $otherRepository->getKey()]);
    $otherEnvironment = df035Environment($tenant, $applicationThree, 'production', ['branch' => 'main']);

    $logs = df035LogCollector();
    $event = df035InsertEvent(df035PushPayload());
    df035Process($event);

    $deployments = DB::table('deployments')->where('organization_id', $organizationId)->get();
    expect($deployments)->toHaveCount(3);

    $environmentIds = $deployments->pluck('environment_id')->all();
    sort($environmentIds);
    $expectedEnvironmentIds = [$production->getKey(), $staging->getKey(), $preview->getKey()];
    sort($expectedEnvironmentIds);

    expect($environmentIds)->toBe($expectedEnvironmentIds);

    foreach ($deployments as $deployment) {
        expect($deployment->trigger_type)->toBe('webhook')
            ->and($deployment->triggered_by)->toBeNull()
            ->and($deployment->source_event_id)->toBe($event['id'])
            ->and($deployment->idempotency_key)->toBe('webhook:'.$event['delivery_id'].':'.$deployment->environment_id)
            ->and($deployment->status)->toBe('queued');
    }

    expect(DB::table('deployments')->where('environment_id', $development->getKey())->count())->toBe(0)
        ->and(DB::table('deployments')->where('environment_id', $otherEnvironment->getKey())->count())->toBe(0)
        ->and(DB::table('deployments')->where('environment_id', $production->getKey())->value('application_id'))->toBe($applicationOne->getKey())
        ->and(DB::table('deployments')->where('environment_id', $staging->getKey())->value('application_id'))->toBe($applicationOne->getKey())
        ->and(DB::table('deployments')->where('environment_id', $preview->getKey())->value('application_id'))->toBe($applicationTwo->getKey());

    expect(DB::table('deployment_steps')->count())->toBe(21)
        ->and(DB::table('deployment_events')->count())->toBe(3)
        ->and(DB::table('outbox_messages')->where('aggregate_type', 'Deployment')->where('event_type', 'deployment.queued')->count())->toBe(3)
        ->and(DB::table('audit_logs')->where('organization_id', $organizationId)->where('action', 'deployment.created')->count())->toBe(3);
    expect(df035LogsByMessage($logs, 'webhook.push.deployed'))->toHaveCount(3);
    $processedLogs = df035LogsByMessage($logs, 'webhook.push.processed');
    expect($processedLogs)->toHaveCount(1)
        ->and($processedLogs[0]['context'])->toMatchArray(['matched' => 3, 'deployed' => 3, 'replayed' => 0, 'skipped' => 0]);
});

it('marks the event processed with zero deployments when the pushed branch matches no environment', function (): void {
    $tenant = df035Tenant();
    $application = df035Application($tenant);
    df035Environment($tenant, $application, 'production', ['branch' => 'main']);

    $logs = df035LogCollector();
    $event = df035InsertEvent(df035PushPayload(null, [
        'ref' => 'refs/heads/release',
        'repository' => ['id' => 9001, 'full_name' => 'acme/released', 'default_branch' => 'release'],
    ]));
    df035Process($event);

    $eventRow = df035EventRow($event['id']);
    expect($eventRow['status'])->toBe('processed')
        ->and($eventRow['organization_id'])->toBe($tenant['organization']->getKey())
        ->and(DB::table('deployments')->where('organization_id', $tenant['organization']->getKey())->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('organization_id', $tenant['organization']->getKey())->count())->toBe(0)
        ->and(DB::table('repositories')->where('id', $tenant['repository']->getKey())->value('full_name'))->toBe('acme/released')
        ->and(DB::table('repositories')->where('id', $tenant['repository']->getKey())->value('default_branch'))->toBe('release');

    expect(df035LogsByMessage($logs, 'webhook.push.deployed'))->toHaveCount(0)
        ->and(df035LogsByMessage($logs, 'webhook.push.skipped'))->toHaveCount(0);
    $processedLogs = df035LogsByMessage($logs, 'webhook.push.processed');
    expect($processedLogs)->toHaveCount(1)
        ->and($processedLogs[0]['context'])->toMatchArray(['matched' => 0, 'deployed' => 0, 'replayed' => 0, 'skipped' => 0]);
});

it('skips environments with auto-deploy disabled without creating deployments', function (): void {
    $tenant = df035Tenant();
    $application = df035Application($tenant);
    df035Environment($tenant, $application, 'production', ['is_auto_deploy' => false]);

    $logs = df035LogCollector();
    $event = df035InsertEvent(df035PushPayload());
    df035Process($event);

    expect((string) df035EventRow($event['id'])['status'])->toBe('processed')
        ->and(DB::table('deployments')->where('organization_id', $tenant['organization']->getKey())->count())->toBe(0)
        ->and(df035LogsByMessage($logs, 'webhook.push.deployed'))->toHaveCount(0)
        ->and(df035LogsByMessage($logs, 'webhook.push.skipped'))->toHaveCount(0);
    $processedLogs = df035LogsByMessage($logs, 'webhook.push.processed');
    expect($processedLogs)->toHaveCount(1)
        ->and($processedLogs[0]['context'])->toMatchArray(['matched' => 0, 'deployed' => 0, 'skipped' => 0]);
});

it('skips a disabled environment while deploying its sibling', function (): void {
    $tenant = df035Tenant();
    $application = df035Application($tenant);
    $active = df035Environment($tenant, $application, 'production');
    $disabled = df035Environment($tenant, $application, 'disabled', ['status' => 'disabled']);

    $logs = df035LogCollector();
    $sha = str_repeat('a', 40);
    $event = df035InsertEvent(df035PushPayload($sha));
    df035Process($event);

    expect((string) df035EventRow($event['id'])['status'])->toBe('processed')
        ->and(DB::table('deployments')->where('environment_id', $active->getKey())->count())->toBe(1)
        ->and(DB::table('deployments')->where('environment_id', $disabled->getKey())->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('organization_id', $tenant['organization']->getKey())->where('action', 'deployment.created')->count())->toBe(1);

    $skippedLogs = df035LogsByMessage($logs, 'webhook.push.skipped');
    expect($skippedLogs)->toHaveCount(1)
        ->and($skippedLogs[0]['context'])->toMatchArray([
            'event_id' => $event['id'],
            'delivery_id' => $event['delivery_id'],
            'organization_id' => $tenant['organization']->getKey(),
            'application_id' => $application->getKey(),
            'environment_id' => $disabled->getKey(),
            'branch' => 'main',
            'commit_sha' => $sha,
            'reason' => 'ENVIRONMENT_DISABLED',
            'detail' => null,
        ]);
    expect(df035LogsByMessage($logs, 'webhook.push.deployed'))->toHaveCount(1);
    $processedLogs = df035LogsByMessage($logs, 'webhook.push.processed');
    expect($processedLogs)->toHaveCount(1)
        ->and($processedLogs[0]['context'])->toMatchArray(['matched' => 2, 'deployed' => 1, 'replayed' => 0, 'skipped' => 1]);
});

it('skips an archived application while deploying its sibling', function (): void {
    $tenant = df035Tenant();
    $activeApplication = df035Application($tenant, 'Active');
    $active = df035Environment($tenant, $activeApplication, 'production');

    $archivedApplication = df035Application($tenant, 'Archived', ['archived_at' => Carbon::now()]);
    $archived = df035Environment($tenant, $archivedApplication, 'production');

    $logs = df035LogCollector();
    $event = df035InsertEvent(df035PushPayload());
    df035Process($event);

    expect((string) df035EventRow($event['id'])['status'])->toBe('processed')
        ->and(DB::table('deployments')->where('environment_id', $active->getKey())->count())->toBe(1)
        ->and(DB::table('deployments')->where('environment_id', $archived->getKey())->count())->toBe(0)
        ->and(DB::table('deployments')->where('application_id', $archivedApplication->getKey())->count())->toBe(0);

    $skippedLogs = df035LogsByMessage($logs, 'webhook.push.skipped');
    expect($skippedLogs)->toHaveCount(1)
        ->and($skippedLogs[0]['context'])->toMatchArray([
            'application_id' => $archivedApplication->getKey(),
            'environment_id' => $archived->getKey(),
            'reason' => 'APPLICATION_ARCHIVED',
            'detail' => null,
        ]);
    $processedLogs = df035LogsByMessage($logs, 'webhook.push.processed');
    expect($processedLogs)->toHaveCount(1)
        ->and($processedLogs[0]['context'])->toMatchArray(['matched' => 2, 'deployed' => 1, 'replayed' => 0, 'skipped' => 1]);
});

it('skips an archived repository with REPOSITORY_UNAVAILABLE detail archived', function (): void {
    $tenant = df035Tenant(4242, 9001, ['is_archived' => true]);
    $application = df035Application($tenant);
    $environment = df035Environment($tenant, $application);

    $logs = df035LogCollector();
    $event = df035InsertEvent(df035PushPayload());
    df035Process($event);

    expect((string) df035EventRow($event['id'])['status'])->toBe('processed')
        ->and(DB::table('deployments')->where('environment_id', $environment->getKey())->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('organization_id', $tenant['organization']->getKey())->count())->toBe(0);

    $skippedLogs = df035LogsByMessage($logs, 'webhook.push.skipped');
    expect($skippedLogs)->toHaveCount(1)
        ->and($skippedLogs[0]['context'])->toMatchArray([
            'environment_id' => $environment->getKey(),
            'reason' => 'REPOSITORY_UNAVAILABLE',
            'detail' => 'archived',
        ]);
    $processedLogs = df035LogsByMessage($logs, 'webhook.push.processed');
    expect($processedLogs)->toHaveCount(1)
        ->and($processedLogs[0]['context'])->toMatchArray(['matched' => 1, 'deployed' => 0, 'replayed' => 0, 'skipped' => 1]);
});

it('ignores pushes for revoked suspended or unknown installations without refreshing metadata', function (): void {
    $tenant = df035Tenant();
    $application = df035Application($tenant);
    $environment = df035Environment($tenant, $application);
    $organizationId = (string) $tenant['organization']->getKey();

    $logs = df035LogCollector();
    $payload = df035PushPayload(null, [
        'repository' => [
            'id' => 9001,
            'full_name' => 'acme/hijacked',
            'default_branch' => 'evil',
            'private' => false,
            'archived' => false,
        ],
    ]);

    $statuses = [
        ['revoked', ['status' => 'revoked', 'revoked_at' => Carbon::now(), 'suspended_at' => null]],
        ['suspended', ['status' => 'suspended', 'suspended_at' => Carbon::now(), 'revoked_at' => null]],
    ];

    foreach ($statuses as [$label, $attributes]) {
        DB::table('github_installations')->where('id', $tenant['installation']->getKey())->update($attributes);
        $logs->exchangeArray([]);

        $event = df035InsertEvent($payload);
        df035Process($event);

        $eventRow = df035EventRow($event['id']);
        expect($eventRow['status'] === 'ignored')->toBeTrue($label.' push should be ignored')
            ->and($eventRow['organization_id'])->toBeNull();

        $captured = $logs->getArrayCopy();
        expect(count($captured) === 1)->toBeTrue($label.' should emit exactly one log')
            ->and($captured[0]['message'])->toBe('webhook.push.ignored');

        $context = $captured[0]['context'];
        ksort($context);
        $expectedContext = [
            'delivery_id' => $event['delivery_id'],
            'event_id' => $event['id'],
            'reason' => 'inactive_or_unknown_installation',
        ];
        ksort($expectedContext);
        expect($context === $expectedContext)->toBeTrue($label.' ignored log contract');
    }

    DB::table('github_installations')->where('id', $tenant['installation']->getKey())->update([
        'status' => 'active',
        'revoked_at' => null,
        'suspended_at' => null,
    ]);

    $logs->exchangeArray([]);
    $unknownEvent = df035InsertEvent(df035PushPayload(null, [
        'repository' => ['id' => 9001, 'full_name' => 'acme/hijacked'],
        'installation' => ['id' => 9999],
    ]), null, 9999, 9001);
    df035Process($unknownEvent);

    expect((string) df035EventRow($unknownEvent['id'])['status'])->toBe('ignored')
        ->and(DB::table('deployments')->where('organization_id', $organizationId)->count())->toBe(0)
        ->and(DB::table('repositories')->where('id', $tenant['repository']->getKey())->value('full_name'))->toBe('acme/api')
        ->and(DB::table('repositories')->where('id', $tenant['repository']->getKey())->value('default_branch'))->toBe('main');
    expect(df035LogsByMessage($logs, 'webhook.push.ignored'))->toHaveCount(1)
        ->and(df035LogsByMessage($logs, 'webhook.push.processed'))->toHaveCount(0);
});

it('skips a busy environment with DEPLOYMENT_ALREADY_RUNNING while a sibling deploys and the existing deployment is untouched', function (): void {
    $tenant = df035Tenant();
    $application = df035Application($tenant);
    $environmentOne = df035Environment($tenant, $application, 'one');
    $environmentTwo = df035Environment($tenant, $application, 'two');

    $sorted = [
        ['id' => (string) $environmentOne->getKey(), 'environment' => $environmentOne],
        ['id' => (string) $environmentTwo->getKey(), 'environment' => $environmentTwo],
    ];
    usort($sorted, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
    $freeEnvironment = $sorted[0]['environment'];
    $busyEnvironment = $sorted[1]['environment'];

    $existingId = df035InsertDeployment($tenant, $application, $busyEnvironment, [
        'commit_sha' => str_repeat('c', 40),
        'idempotency_key' => 'existing-running-key',
        'request_hash' => str_repeat('1', 64),
    ]);
    $existingSnapshot = (array) DB::table('deployments')->where('id', $existingId)->first();

    $logs = df035LogCollector();
    $event = df035InsertEvent(df035PushPayload());
    df035Process($event);

    $deployments = DB::table('deployments')->where('organization_id', $tenant['organization']->getKey())->get();
    expect($deployments)->toHaveCount(2)
        ->and(DB::table('deployments')->where('environment_id', $freeEnvironment->getKey())->count())->toBe(1)
        ->and(DB::table('deployments')->where('environment_id', $busyEnvironment->getKey())->count())->toBe(1);

    $newDeploymentId = (string) DB::table('deployments')
        ->where('environment_id', $freeEnvironment->getKey())
        ->where('source_event_id', $event['id'])
        ->value('id');
    expect($newDeploymentId)->not->toBe('');

    expect((array) DB::table('deployments')->where('id', $existingId)->first())->toBe($existingSnapshot);

    $skippedLogs = df035LogsByMessage($logs, 'webhook.push.skipped');
    expect($skippedLogs)->toHaveCount(1)
        ->and($skippedLogs[0]['context'])->toMatchArray([
            'environment_id' => $busyEnvironment->getKey(),
            'reason' => 'DEPLOYMENT_ALREADY_RUNNING',
            'detail' => $existingId,
        ]);
    expect(df035LogsByMessage($logs, 'webhook.push.deployed'))->toHaveCount(1)
        ->and(df035LogsByMessage($logs, 'webhook.push.deployed')[0]['context']['deployment_id'])->toBe($newDeploymentId);

    $processedLogs = df035LogsByMessage($logs, 'webhook.push.processed');
    expect($processedLogs)->toHaveCount(1)
        ->and($processedLogs[0]['context'])->toMatchArray(['matched' => 2, 'deployed' => 1, 'replayed' => 0, 'skipped' => 1]);

    $audit = DB::table('audit_logs')->where('organization_id', $tenant['organization']->getKey())->where('action', 'deployment.created')->get();
    expect($audit)->toHaveCount(1)
        ->and($audit->first()->resource_id)->toBe($newDeploymentId);
});

it('handles duplicate deliveries idempotently through the outbox relay and job replay', function (): void {
    $tenant = df035Tenant();
    $application = df035Application($tenant);
    $environment = df035Environment($tenant, $application);

    Bus::fake();

    $sha = str_repeat('d', 40);
    $deliveryId = 'df035-dup-delivery-1';
    $eventData = new GitHubWebhookEventData(
        deliveryId: $deliveryId,
        eventType: 'push',
        action: null,
        installationExternalId: 4242,
        repositoryExternalId: 9001,
        payload: df035PushPayload($sha),
        payloadSha256: str_repeat('a', 64),
        receivedAt: Carbon::now(),
    );

    $recorder = app(RecordGitHubWebhookEvent::class);
    expect($recorder->execute($eventData))->toBeTrue()
        ->and($recorder->execute($eventData))->toBeFalse();

    expect(DB::table('github_webhook_events')->where('delivery_id', $deliveryId)->count())->toBe(1)
        ->and(DB::table('outbox_messages')->where('event_type', 'ProcessGithubWebhook')->count())->toBe(1);

    $relay = new OutboxRelay(app(Dispatcher::class));
    expect($relay->relayPending())->toBe(1)
        ->and($relay->relayPending())->toBe(0);
    Bus::assertDispatched(ProcessGithubWebhook::class, 1);

    /** @var object $eventRow */
    $eventRow = DB::table('github_webhook_events')->where('delivery_id', $deliveryId)->first();
    /** @var object $outboxRow */
    $outboxRow = DB::table('outbox_messages')
        ->where('aggregate_type', 'github_webhook_event')
        ->where('aggregate_id', $eventRow->id)
        ->first();
    expect($outboxRow->event_type)->toBe('ProcessGithubWebhook')
        ->and($outboxRow->status)->toBe('dispatched');

    $logs = df035LogCollector();
    $processor = app(GitHubWebhookEventProcessor::class);
    $job = new ProcessGithubWebhook((string) $eventRow->id, (string) $outboxRow->id);

    $job->handle($processor);

    $logsAfterFirstRun = $logs->getArrayCopy();
    $deployment = DB::table('deployments')->where('environment_id', $environment->getKey())->first();
    $auditCount = DB::table('audit_logs')->where('action', 'deployment.created')->count();
    $deploymentOutboxCount = DB::table('outbox_messages')->where('aggregate_type', 'Deployment')->count();

    $job->handle($processor);

    $logsAfterSecondRun = $logs->getArrayCopy();
    $eventAfter = df035EventRow((string) $eventRow->id);

    expect($deployment)->not->toBeNull()
        ->and($deployment->trigger_type)->toBe('webhook')
        ->and($deployment->source_event_id)->toBe((string) $eventRow->id)
        ->and($deployment->idempotency_key)->toBe('webhook:'.$deliveryId.':'.$environment->getKey())
        ->and($eventAfter['status'])->toBe('processed')
        ->and($eventAfter['organization_id'])->toBe($tenant['organization']->getKey())
        ->and(DB::table('deployments')->where('environment_id', $environment->getKey())->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'deployment.created')->count())->toBe(1)
        ->and(DB::table('outbox_messages')->where('aggregate_type', 'Deployment')->count())->toBe(1)
        ->and(DB::table('github_webhook_events')->where('delivery_id', $deliveryId)->count())->toBe(1)
        ->and(DB::table('outbox_messages')->where('aggregate_type', 'github_webhook_event')->count())->toBe(1)
        ->and($auditCount)->toBe(1)
        ->and($deploymentOutboxCount)->toBe(1)
        ->and($logsAfterSecondRun)->toBe($logsAfterFirstRun)
        ->and(df035LogsByMessage($logs, 'webhook.push.deployed'))->toHaveCount(1)
        ->and(df035LogsByMessage($logs, 'webhook.push.processed'))->toHaveCount(1);
});

it('serializes concurrent pushes on the environment lock so only one deployment is created', function (): void {
    df035RequireFork();

    $tenant = df035Tenant();
    $application = df035Application($tenant);
    $environment = df035Environment($tenant, $application);
    $organizationId = (string) $tenant['organization']->getKey();
    $environmentId = (string) $environment->getKey();

    // Minimal payload: no repository metadata fields, so no repository row
    // UPDATE happens before the environment lock (keeps the barrier precise).
    $payload = [
        'ref' => 'refs/heads/main',
        'after' => str_repeat('e', 40),
        'deleted' => false,
        'repository' => ['id' => 9001],
        'installation' => ['id' => 4242],
    ];
    $eventA = df035InsertEvent($payload);
    $eventB = df035InsertEvent($payload);

    // Children run on separate connections and must see committed fixtures.
    DB::commit();

    $raw = df035RawPdo();
    $fileA = tempnam(sys_get_temp_dir(), 'df035-race-a-');
    $fileB = tempnam(sys_get_temp_dir(), 'df035-race-b-');
    $outcomes = [];
    $deployments = collect();
    $eventRows = collect();
    $sawBarrier = false;

    try {
        $raw->beginTransaction();
        $raw->prepare('SELECT id FROM environments WHERE id = :env FOR UPDATE')
            ->execute(['env' => $environmentId]);

        $pidA = df035ForkProcessEvent($eventA['id'], (string) $fileA);
        $pidB = df035ForkProcessEvent($eventB['id'], (string) $fileB);

        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            if (df035LockWaiterCount($raw) >= 2) {
                $sawBarrier = true;
                break;
            }

            usleep(25_000);
        }

        $raw->commit();

        pcntl_waitpid($pidA, $statusA);
        pcntl_waitpid($pidB, $statusB);

        $outcomes = [
            df035ReadOutcome((string) $fileA),
            df035ReadOutcome((string) $fileB),
        ];
        $deployments = DB::table('deployments')->where('environment_id', $environmentId)->get();
        $eventRows = DB::table('github_webhook_events')
            ->whereIn('id', [$eventA['id'], $eventB['id']])
            ->orderBy('id')
            ->get();
    } finally {
        if ($raw->inTransaction()) {
            $raw->rollBack();
        }

        df035CleanupCommitted($organizationId, [$eventA['id'], $eventB['id']]);
        @unlink((string) $fileA);
        @unlink((string) $fileB);
    }

    expect($sawBarrier)->toBeTrue('both children never queued on the environment lock')
        ->and($outcomes)->toHaveCount(2)
        ->and($outcomes[0]['ok'] ?? null)->toBeTrue()
        ->and($outcomes[1]['ok'] ?? null)->toBeTrue()
        ->and($deployments)->toHaveCount(1);

    /** @var object $deployment */
    $deployment = $deployments->first();
    $winnerId = (string) $deployment->id;

    expect($eventRows)->toHaveCount(2);
    foreach ($eventRows as $row) {
        expect($row->status)->toBe('processed')
            ->and($row->organization_id)->toBe($organizationId);
    }

    /** @var list<array{message: string, context: array<string, mixed>}> $childLogs */
    $childLogs = array_merge(
        is_array($outcomes[0]['logs'] ?? null) ? $outcomes[0]['logs'] : [],
        is_array($outcomes[1]['logs'] ?? null) ? $outcomes[1]['logs'] : [],
    );
    $collected = new ArrayObject($childLogs);

    $deployedLogs = df035LogsByMessage($collected, 'webhook.push.deployed');
    $skippedLogs = df035LogsByMessage($collected, 'webhook.push.skipped');
    $processedLogs = df035LogsByMessage($collected, 'webhook.push.processed');

    expect($deployedLogs)->toHaveCount(1)
        ->and($deployedLogs[0]['context']['deployment_id'])->toBe($winnerId)
        ->and($deployedLogs[0]['context']['replayed'])->toBeFalse()
        ->and($skippedLogs)->toHaveCount(1)
        ->and($skippedLogs[0]['context']['reason'])->toBe('DEPLOYMENT_ALREADY_RUNNING')
        ->and($skippedLogs[0]['context']['detail'])->toBe($winnerId)
        ->and($processedLogs)->toHaveCount(2);

    $deployedSum = 0;
    $skippedSum = 0;
    foreach ($processedLogs as $log) {
        expect($log['context']['matched'])->toBe(1);
        $deployedSum += (int) $log['context']['deployed'];
        $skippedSum += (int) $log['context']['skipped'];
        expect($log['context']['replayed'])->toBe(0);
    }

    expect($deployedSum)->toBe(1)
        ->and($skippedSum)->toBe(1)
        ->and($deployment->trigger_type)->toBe('webhook')
        ->and($deployment->status)->toBe('queued');

    $winnerEvent = $deployment->source_event_id === $eventA['id'] ? $eventA : $eventB;
    expect($deployment->idempotency_key)->toBe('webhook:'.$winnerEvent['delivery_id'].':'.$environmentId);
});

it('ignores unusable push payloads with the coded reason and without side effects', function (): void {
    $tenant = df035Tenant();
    $application = df035Application($tenant);
    df035Environment($tenant, $application, 'production', ['branch' => 'main']);
    $organizationId = (string) $tenant['organization']->getKey();

    $sha = str_repeat('a', 40);
    $base = [
        'ref' => 'refs/heads/main',
        'after' => $sha,
        'deleted' => false,
        'repository' => ['id' => 9001, 'full_name' => 'acme/hijacked', 'default_branch' => 'evil'],
        'installation' => ['id' => 4242],
    ];

    $cases = [
        ['tag ref', array_replace($base, ['ref' => 'refs/tags/v1']), 4242, 9001, 'unsupported_ref'],
        ['pull ref', array_replace($base, ['ref' => 'refs/pull/1/head']), 4242, 9001, 'unsupported_ref'],
        ['non-string ref', array_replace($base, ['ref' => 42]), 4242, 9001, 'unsupported_ref'],
        ['missing ref', Arr::except($base, ['ref']), 4242, 9001, 'unsupported_ref'],
        ['empty branch', array_replace($base, ['ref' => 'refs/heads/']), 4242, 9001, 'invalid_branch'],
        ['leading dash', array_replace($base, ['ref' => 'refs/heads/-bad']), 4242, 9001, 'invalid_branch'],
        ['leading slash', array_replace($base, ['ref' => 'refs/heads//bad']), 4242, 9001, 'invalid_branch'],
        ['trailing slash', array_replace($base, ['ref' => 'refs/heads/bad/']), 4242, 9001, 'invalid_branch'],
        ['trailing dot lock', array_replace($base, ['ref' => 'refs/heads/bad.lock']), 4242, 9001, 'invalid_branch'],
        ['double dot', array_replace($base, ['ref' => 'refs/heads/feat..ure']), 4242, 9001, 'invalid_branch'],
        ['double slash', array_replace($base, ['ref' => 'refs/heads/feat//ure']), 4242, 9001, 'invalid_branch'],
        ['space', array_replace($base, ['ref' => 'refs/heads/bad branch']), 4242, 9001, 'invalid_branch'],
        ['tilde', array_replace($base, ['ref' => 'refs/heads/bad~1']), 4242, 9001, 'invalid_branch'],
        ['caret', array_replace($base, ['ref' => 'refs/heads/bad^1']), 4242, 9001, 'invalid_branch'],
        ['colon', array_replace($base, ['ref' => 'refs/heads/bad:1']), 4242, 9001, 'invalid_branch'],
        ['question', array_replace($base, ['ref' => 'refs/heads/bad?1']), 4242, 9001, 'invalid_branch'],
        ['asterisk', array_replace($base, ['ref' => 'refs/heads/bad*1']), 4242, 9001, 'invalid_branch'],
        ['open bracket', array_replace($base, ['ref' => 'refs/heads/bad[1']), 4242, 9001, 'invalid_branch'],
        ['backslash', array_replace($base, ['ref' => 'refs/heads/bad\\1']), 4242, 9001, 'invalid_branch'],
        ['control char', array_replace($base, ['ref' => "refs/heads/bad\x01name"]), 4242, 9001, 'invalid_branch'],
        ['over 255 bytes', array_replace($base, ['ref' => 'refs/heads/'.str_repeat('a', 256)]), 4242, 9001, 'invalid_branch'],
        ['deleted ref', array_replace($base, ['deleted' => true]), 4242, 9001, 'deleted_ref'],
        ['deleted ref before sha check', Arr::except(array_replace($base, ['deleted' => true]), ['after']), 4242, 9001, 'deleted_ref'],
        ['missing sha', Arr::except($base, ['after']), 4242, 9001, 'missing_sha'],
        ['empty-string after does not fall back to head_commit', array_replace($base, ['after' => '', 'head_commit' => ['id' => $sha]]), 4242, 9001, 'missing_sha'],
        ['non-string after without head_commit', array_replace($base, ['after' => null]), 4242, 9001, 'missing_sha'],
        ['short sha', array_replace($base, ['after' => str_repeat('a', 39)]), 4242, 9001, 'malformed_sha'],
        ['long sha', array_replace($base, ['after' => str_repeat('a', 41)]), 4242, 9001, 'malformed_sha'],
        ['non-hex sha', array_replace($base, ['after' => str_repeat('g', 40)]), 4242, 9001, 'malformed_sha'],
        ['zero sha ignores usable head_commit', array_replace($base, ['after' => str_repeat('0', 40), 'head_commit' => ['id' => $sha]]), 4242, 9001, 'zero_sha'],
        ['repo id mismatch before ref validation', ['ref' => 'refs/tags/v1', 'after' => $sha, 'deleted' => false, 'repository' => ['id' => 9002, 'full_name' => 'acme/hijacked'], 'installation' => ['id' => 4242]], 4242, 9001, 'repository_mismatch'],
        ['payload repository without numeric id', ['ref' => 'refs/heads/main', 'after' => $sha, 'deleted' => false, 'repository' => ['full_name' => 'acme/hijacked'], 'installation' => ['id' => 4242]], 4242, null, 'unknown_repository'],
        ['repository not granted to installation', array_replace($base, ['repository' => ['id' => 7777, 'full_name' => 'acme/hijacked'], 'installation' => ['id' => 4242]]), 4242, 7777, 'unknown_repository'],
    ];

    $logs = df035LogCollector();

    foreach ($cases as [$label, $payload, $installationExternalId, $repositoryExternalId, $expectedReason]) {
        $logs->exchangeArray([]);
        $event = df035InsertEvent($payload, null, $installationExternalId, $repositoryExternalId);

        df035Process($event);

        $eventRow = df035EventRow($event['id']);
        expect($eventRow['status'] === 'ignored')->toBeTrue($label.' should be ignored, got '.$eventRow['status']);

        $captured = $logs->getArrayCopy();
        expect(count($captured) === 1)->toBeTrue($label.' should emit exactly one log');
        expect($captured[0]['message'] === 'webhook.push.ignored')->toBeTrue($label.' log message');

        $context = $captured[0]['context'];
        ksort($context);
        $expectedContext = [
            'delivery_id' => $event['delivery_id'],
            'event_id' => $event['id'],
            'reason' => $expectedReason,
        ];
        ksort($expectedContext);
        expect($context === $expectedContext)->toBeTrue($label.' log context mismatch: '.json_encode($context));
    }

    expect(DB::table('deployments')->where('organization_id', $organizationId)->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('organization_id', $organizationId)->count())->toBe(0)
        ->and(DB::table('repositories')->where('id', $tenant['repository']->getKey())->value('full_name'))->toBe('acme/api')
        ->and(DB::table('repositories')->where('id', $tenant['repository']->getKey())->value('default_branch'))->toBe('main');
});

it('skips an environment whose deterministic key was already used by a different deployment request', function (): void {
    $tenant = df035Tenant();
    $application = df035Application($tenant);
    $environment = df035Environment($tenant, $application);
    $environmentId = (string) $environment->getKey();

    $deliveryId = 'df035-key-collision';
    $key = 'webhook:'.$deliveryId.':'.$environmentId;
    expect(strlen($key))->toBeLessThanOrEqual(128);

    $manualId = df035InsertDeployment($tenant, $application, $environment, [
        'commit_sha' => str_repeat('c', 40),
        'idempotency_key' => $key,
        'request_hash' => str_repeat('f', 64),
    ]);
    $before = (array) DB::table('deployments')->where('id', $manualId)->first();

    $logs = df035LogCollector();
    $event = df035InsertEvent(df035PushPayload(), $deliveryId);
    df035Process($event);

    expect((string) df035EventRow($event['id'])['status'])->toBe('processed')
        ->and(DB::table('deployments')->where('environment_id', $environmentId)->count())->toBe(1)
        ->and((array) DB::table('deployments')->where('id', $manualId)->first())->toBe($before);

    $skippedLogs = df035LogsByMessage($logs, 'webhook.push.skipped');
    expect($skippedLogs)->toHaveCount(1)
        ->and($skippedLogs[0]['context'])->toMatchArray([
            'environment_id' => $environmentId,
            'reason' => 'IDEMPOTENCY_KEY_REUSED',
            'detail' => null,
        ]);
    $processedLogs = df035LogsByMessage($logs, 'webhook.push.processed');
    expect($processedLogs)->toHaveCount(1)
        ->and($processedLogs[0]['context'])->toMatchArray(['matched' => 1, 'deployed' => 0, 'replayed' => 0, 'skipped' => 1]);
});

it('ignores oversized repository metadata fields in a push payload without failing the deployment', function (): void {
    $tenant = df035Tenant();
    $application = df035Application($tenant);
    $environment = df035Environment($tenant, $application);

    $oversized = str_repeat('x', 300);
    $logs = df035LogCollector();
    $event = df035InsertEvent(df035PushPayload(null, [
        'repository' => [
            'id' => 9001,
            'full_name' => $oversized,
            'default_branch' => $oversized,
            'private' => false,
        ],
    ]));
    df035Process($event);

    $repository = Repository::query()->whereKey($tenant['repository']->getKey())->firstOrFail();

    expect((string) df035EventRow($event['id'])['status'])->toBe('processed')
        ->and(DB::table('deployments')->where('environment_id', $environment->getKey())->count())->toBe(1)
        ->and($repository->full_name)->toBe('acme/api')
        ->and($repository->default_branch)->toBe('main')
        ->and($repository->is_private)->toBeFalse();
    expect(df035LogsByMessage($logs, 'webhook.push.deployed'))->toHaveCount(1);
});

it('rolls back the whole event transaction on an unexpected failure and succeeds on retry', function (): void {
    $tenant = df035Tenant();
    $organizationId = (string) $tenant['organization']->getKey();
    $application = df035Application($tenant);
    $environmentOne = df035Environment($tenant, $application, 'one');
    $environmentTwo = df035Environment($tenant, $application, 'two');

    $sortedIds = [(string) $environmentOne->getKey(), (string) $environmentTwo->getKey()];
    sort($sortedIds);
    $secondEnvironmentId = $sortedIds[1];

    $logs = df035LogCollector();
    $event = df035InsertEvent(df035PushPayload());

    $armed = true;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$armed, $secondEnvironmentId): void {
        if (! $armed) {
            return;
        }

        if (str_contains($query, 'insert into "deployments"')
            && in_array($secondEnvironmentId, $bindings, true)) {
            $armed = false;
            throw new RuntimeException('DF-035 injected crash on second candidate');
        }
    });

    $caught = null;
    try {
        df035Process($event);
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    $armed = false;

    expect($caught)->not->toBeNull();

    $eventAfterCrash = df035EventRow($event['id']);
    expect($eventAfterCrash['status'])->toBe('received')
        ->and($eventAfterCrash['organization_id'])->toBeNull()
        ->and(DB::table('deployments')->where('organization_id', $organizationId)->count())->toBe(0)
        ->and(DB::table('deployment_steps')->count())->toBe(0)
        ->and(DB::table('deployment_events')->count())->toBe(0)
        ->and(DB::table('outbox_messages')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('organization_id', $organizationId)->count())->toBe(0)
        ->and($logs->getArrayCopy())->toBe([]);

    $logs->exchangeArray([]);
    df035Process($event);

    $deployments = DB::table('deployments')->where('organization_id', $organizationId)->get();
    $eventAfterRetry = df035EventRow($event['id']);

    expect($eventAfterRetry['status'])->toBe('processed')
        ->and($eventAfterRetry['organization_id'])->toBe($organizationId)
        ->and($deployments)->toHaveCount(2);

    $environmentIds = $deployments->pluck('environment_id')->all();
    sort($environmentIds);
    $expectedIds = [(string) $environmentOne->getKey(), (string) $environmentTwo->getKey()];
    sort($expectedIds);
    expect($environmentIds)->toBe($expectedIds);

    expect(DB::table('deployment_steps')->count())->toBe(14)
        ->and(DB::table('deployment_events')->count())->toBe(2)
        ->and(DB::table('outbox_messages')->where('aggregate_type', 'Deployment')->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('organization_id', $organizationId)->count())->toBe(2);

    $processedLogs = df035LogsByMessage($logs, 'webhook.push.processed');
    expect(df035LogsByMessage($logs, 'webhook.push.deployed'))->toHaveCount(2)
        ->and($processedLogs)->toHaveCount(1)
        ->and($processedLogs[0]['context'])->toMatchArray(['matched' => 2, 'deployed' => 2, 'replayed' => 0, 'skipped' => 0]);
});

it('normalizes an uppercase commit sha to lowercase', function (): void {
    $tenant = df035Tenant();
    $application = df035Application($tenant);
    $environment = df035Environment($tenant, $application);

    $uppercase = strtoupper(str_repeat('ab12', 10));
    $expected = strtolower($uppercase);
    expect(strlen($uppercase))->toBe(40);

    $logs = df035LogCollector();
    $event = df035InsertEvent(df035PushPayload($uppercase));
    df035Process($event);

    $deployment = DB::table('deployments')->where('environment_id', $environment->getKey())->first();
    expect($deployment)->not->toBeNull()
        ->and($deployment->commit_sha)->toBe($expected)
        ->and((string) df035EventRow($event['id'])['status'])->toBe('processed')
        ->and(df035LogsByMessage($logs, 'webhook.push.deployed')[0]['context']['commit_sha'])->toBe($expected)
        ->and(df035LogsByMessage($logs, 'webhook.push.processed')[0]['context']['commit_sha'])->toBe($expected);
});

it('falls back to head_commit.id and accepts a valid nested branch name', function (): void {
    $tenant = df035Tenant();
    $application = df035Application($tenant);
    $environment = df035Environment($tenant, $application, 'production', ['branch' => 'feature/DF-035']);

    $headSha = strtoupper(str_repeat('c0de', 10));

    $logs = df035LogCollector();
    $event = df035InsertEvent([
        'ref' => 'refs/heads/feature/DF-035',
        'deleted' => false,
        'head_commit' => ['id' => $headSha],
        'repository' => ['id' => 9001],
        'installation' => ['id' => 4242],
    ]);
    df035Process($event);

    $deployment = DB::table('deployments')->where('environment_id', $environment->getKey())->first();
    expect($deployment)->not->toBeNull()
        ->and($deployment->commit_sha)->toBe(strtolower($headSha))
        ->and($deployment->branch)->toBe('feature/DF-035')
        ->and((string) df035EventRow($event['id'])['status'])->toBe('processed')
        ->and(df035LogsByMessage($logs, 'webhook.push.deployed'))->toHaveCount(1);
});

it('deploys only the tenant that owns the installation and repository', function (): void {
    $tenantA = df035Tenant(4242, 9001);
    $appA = df035Application($tenantA, 'Alpha');
    $envA = df035Environment($tenantA, $appA);

    $tenantB = df035Tenant(4243, 9001, ['full_name' => 'beta/api']);
    $appB = df035Application($tenantB, 'Beta');
    $envB = df035Environment($tenantB, $appB);

    $organizationA = (string) $tenantA['organization']->getKey();
    $organizationB = (string) $tenantB['organization']->getKey();

    $logs = df035LogCollector();

    $eventA = df035InsertEvent(df035PushPayload(null, [
        'repository' => ['id' => 9001, 'full_name' => 'alpha/renamed'],
        'installation' => ['id' => 4242],
    ]));
    df035Process($eventA);

    expect(DB::table('deployments')->where('environment_id', $envA->getKey())->count())->toBe(1)
        ->and(DB::table('deployments')->where('environment_id', $envB->getKey())->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('organization_id', $organizationA)->where('action', 'deployment.created')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('organization_id', $organizationB)->count())->toBe(0)
        ->and(DB::table('repositories')->where('id', $tenantA['repository']->getKey())->value('full_name'))->toBe('alpha/renamed')
        ->and(DB::table('repositories')->where('id', $tenantB['repository']->getKey())->value('full_name'))->toBe('beta/api');

    $processedA = df035LogsByMessage($logs, 'webhook.push.processed');
    expect($processedA[0]['context']['organization_id'])->toBe($organizationA);

    $logs->exchangeArray([]);
    $eventB = df035InsertEvent(df035PushPayload(null, [
        'repository' => ['id' => 9001, 'full_name' => 'beta/renamed'],
        'installation' => ['id' => 4243],
    ]), null, 4243, 9001);
    df035Process($eventB);

    expect(DB::table('deployments')->where('environment_id', $envA->getKey())->count())->toBe(1)
        ->and(DB::table('deployments')->where('environment_id', $envB->getKey())->count())->toBe(1)
        ->and(DB::table('repositories')->where('id', $tenantB['repository']->getKey())->value('full_name'))->toBe('beta/renamed')
        ->and(DB::table('repositories')->where('id', $tenantA['repository']->getKey())->value('full_name'))->toBe('alpha/renamed');

    $processedB = df035LogsByMessage($logs, 'webhook.push.processed');
    expect($processedB[0]['context']['organization_id'])->toBe($organizationB);
});

it('emits the structured push log contract and never logs secret payload data', function (): void {
    $tenant = df035Tenant();
    $application = df035Application($tenant);
    $deployedEnvironment = df035Environment($tenant, $application, 'deployed');
    $disabledEnvironment = df035Environment($tenant, $application, 'disabled', ['status' => 'disabled']);
    $busyEnvironment = df035Environment($tenant, $application, 'busy');
    $existingId = df035InsertDeployment($tenant, $application, $busyEnvironment);

    $sentinel = 'DF035_SECRET_SENTINEL_9f4b2c';
    $sha = str_repeat('f', 40);

    $logs = df035LogCollector();
    $event = df035InsertEvent(df035PushPayload($sha, [
        'repository' => [
            'id' => 9001,
            'full_name' => 'acme/renamed',
            'default_branch' => 'main',
            'private' => true,
            'archived' => false,
        ],
        'head_commit' => [
            'message' => 'do not log '.$sentinel,
            'author' => ['email' => $sentinel.'@example.test'],
        ],
        'df035_secret' => $sentinel,
    ]));
    df035Process($event);

    $captured = $logs->getArrayCopy();
    expect($captured)->toHaveCount(4);

    $deployed = df035LogsByMessage($logs, 'webhook.push.deployed');
    $skipped = df035LogsByMessage($logs, 'webhook.push.skipped');
    $processed = df035LogsByMessage($logs, 'webhook.push.processed');

    expect($deployed)->toHaveCount(1)
        ->and($skipped)->toHaveCount(2)
        ->and($processed)->toHaveCount(1);

    $deployedContext = $deployed[0]['context'];
    $expectedDeployedKeys = ['application_id', 'branch', 'commit_sha', 'delivery_id', 'deployment_id', 'environment_id', 'event_id', 'organization_id', 'replayed'];
    $actualDeployedKeys = array_keys($deployedContext);
    sort($expectedDeployedKeys);
    sort($actualDeployedKeys);
    expect($actualDeployedKeys === $expectedDeployedKeys)->toBeTrue('deployed log keys: '.json_encode($actualDeployedKeys));

    $deploymentId = (string) DB::table('deployments')->where('environment_id', $deployedEnvironment->getKey())->value('id');
    expect($deployedContext)->toMatchArray([
        'event_id' => $event['id'],
        'delivery_id' => $event['delivery_id'],
        'organization_id' => $tenant['organization']->getKey(),
        'application_id' => $application->getKey(),
        'environment_id' => $deployedEnvironment->getKey(),
        'deployment_id' => $deploymentId,
        'branch' => 'main',
        'commit_sha' => $sha,
        'replayed' => false,
    ]);

    $skippedByEnvironment = [];
    foreach ($skipped as $entry) {
        $skippedByEnvironment[$entry['context']['environment_id']] = $entry['context'];
    }
    expect(array_keys($skippedByEnvironment))->toHaveCount(2);

    $expectedSkippedKeys = ['application_id', 'branch', 'commit_sha', 'delivery_id', 'detail', 'environment_id', 'event_id', 'organization_id', 'reason'];

    $disabledContext = $skippedByEnvironment[$disabledEnvironment->getKey()];
    $actualSkippedKeys = array_keys($disabledContext);
    sort($expectedSkippedKeys);
    sort($actualSkippedKeys);
    expect($actualSkippedKeys === $expectedSkippedKeys)->toBeTrue('skipped log keys: '.json_encode($actualSkippedKeys));
    expect($disabledContext)->toMatchArray([
        'event_id' => $event['id'],
        'delivery_id' => $event['delivery_id'],
        'organization_id' => $tenant['organization']->getKey(),
        'application_id' => $application->getKey(),
        'environment_id' => $disabledEnvironment->getKey(),
        'branch' => 'main',
        'commit_sha' => $sha,
        'reason' => 'ENVIRONMENT_DISABLED',
        'detail' => null,
    ]);

    $busyContext = $skippedByEnvironment[$busyEnvironment->getKey()];
    expect($busyContext)->toMatchArray([
        'environment_id' => $busyEnvironment->getKey(),
        'reason' => 'DEPLOYMENT_ALREADY_RUNNING',
        'detail' => $existingId,
    ]);

    $expectedProcessedKeys = ['branch', 'commit_sha', 'deployed', 'delivery_id', 'event_id', 'matched', 'organization_id', 'replayed', 'repository_id', 'skipped'];
    $actualProcessedKeys = array_keys($processed[0]['context']);
    sort($expectedProcessedKeys);
    sort($actualProcessedKeys);
    expect($actualProcessedKeys === $expectedProcessedKeys)->toBeTrue('processed log keys: '.json_encode($actualProcessedKeys));
    expect($processed[0]['context'])->toMatchArray([
        'event_id' => $event['id'],
        'delivery_id' => $event['delivery_id'],
        'organization_id' => $tenant['organization']->getKey(),
        'repository_id' => $tenant['repository']->getKey(),
        'branch' => 'main',
        'commit_sha' => $sha,
        'matched' => 3,
        'deployed' => 1,
        'replayed' => 0,
        'skipped' => 2,
    ]);

    $organizationId = (string) $tenant['organization']->getKey();
    $auditMetadata = DB::table('audit_logs')->where('organization_id', $organizationId)->pluck('metadata')->implode("\n");
    $outboxPayloads = DB::table('outbox_messages')->where('aggregate_type', 'Deployment')->pluck('payload')->implode("\n");
    $deploymentsJson = (string) json_encode(DB::table('deployments')->where('organization_id', $organizationId)->get()->all());
    $logJson = (string) json_encode($captured);

    foreach (['logs' => $logJson, 'audit' => $auditMetadata, 'outbox' => $outboxPayloads, 'deployments' => $deploymentsJson] as $source => $haystack) {
        expect(str_contains($haystack, $sentinel))->toBeFalse('secret sentinel leaked into '.$source);
    }
});
