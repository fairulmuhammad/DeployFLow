<?php

declare(strict_types=1);

use App\Application\DTOs\Deployments\CreateDeploymentData;
use App\Domain\Applications\Exceptions\ApplicationArchived;
use App\Domain\Deployments\Actions\CreateDeployment;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentTrigger;
use App\Domain\Deployments\Exceptions\DeploymentAlreadyRunning;
use App\Domain\Deployments\Exceptions\IdempotencyKeyReused;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Environments\Enums\EnvironmentStatus;
use App\Domain\Environments\Exceptions\EnvironmentDisabled;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Workers\Exceptions\StateConflict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * Coherent org/app/env ids from a factory deployment, whose own row is
 * removed so the environment is free for the action under test.
 *
 * @return array{organization_id: string, application_id: string, environment_id: string}
 */
function createDeploymentTestContext(): array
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
 * @param  array{organization_id: string, application_id: string, environment_id: string}  $context
 * @param  array<string, mixed>  $overrides
 */
function createDeploymentTestData(array $context, array $overrides = []): CreateDeploymentData
{
    return new CreateDeploymentData(
        organizationId: $context['organization_id'],
        applicationId: $context['application_id'],
        environmentId: $context['environment_id'],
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

it('creates a queued deployment with seeded steps, seq-1 event, pending outbox and audit', function (): void {
    $context = createDeploymentTestContext();

    $result = app(CreateDeployment::class)->execute(createDeploymentTestData($context, [
        'idempotencyKey' => 'create-1',
    ]));

    $deployment = $result->deployment;

    expect($result->replayed)->toBeFalse()
        ->and($deployment->status)->toBe(DeploymentStatus::Queued)
        ->and($deployment->organization_id)->toBe($context['organization_id']);

    $steps = DB::table('deployment_steps')->where('deployment_id', $deployment->id)
        ->orderByRaw('CASE name WHEN \'clone\' THEN 1 WHEN \'build\' THEN 2 WHEN \'push\' THEN 3 WHEN \'pull\' THEN 4 WHEN \'deploy\' THEN 5 WHEN \'health_check\' THEN 6 WHEN \'activate\' THEN 7 END')
        ->pluck('name')->all();

    expect($steps)->toBe(['clone', 'build', 'push', 'pull', 'deploy', 'health_check', 'activate'])
        ->and(DB::table('deployment_steps')->where('deployment_id', $deployment->id)->where('status', 'queued')->count())->toBe(7)
        ->and(DB::table('deployment_steps')->where('deployment_id', $deployment->id)->where('attempt', 1)->count())->toBe(7);

    $event = DB::table('deployment_events')->where('deployment_id', $deployment->id)->first();

    expect($event)->not->toBeNull()
        ->and((int) $event->sequence)->toBe(1)
        ->and($event->type)->toBe('status_changed')
        ->and($event->message)->toBe('none → queued')
        ->and(json_decode((string) $event->metadata, true))->toMatchArray(['from' => null, 'to' => 'queued']);

    $outbox = DB::table('outbox_messages')->where('aggregate_id', $deployment->id)->first();

    expect($outbox)->not->toBeNull()
        ->and($outbox->aggregate_type)->toBe('Deployment')
        ->and($outbox->event_type)->toBe('deployment.queued')
        ->and($outbox->status)->toBe('pending')
        ->and(json_decode((string) $outbox->payload, true))->toMatchArray([
            'deployment_id' => $deployment->id,
            'organization_id' => $context['organization_id'],
            'application_id' => $context['application_id'],
            'environment_id' => $context['environment_id'],
            'commit_sha' => str_repeat('a', 40),
            'branch' => 'main',
            'trigger_type' => 'manual',
        ]);

    expect(DB::table('audit_logs')->where('action', 'deployment.created')->where('resource_id', $deployment->id)->count())->toBe(1);
});

it('records webhook source event and delivery in audit metadata but omits them for manual creates', function (): void {
    $context = createDeploymentTestContext();
    $eventId = (string) Str::uuid7();
    $deliveryId = 'create-deployment-delivery-1';

    DB::table('github_webhook_events')->insert([
        'id' => $eventId,
        'delivery_id' => $deliveryId,
        'event_type' => 'push',
        'payload' => json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR),
        'payload_sha256' => str_repeat('a', 64),
        'status' => 'received',
        'received_at' => now(),
    ]);

    $webhook = app(CreateDeployment::class)->execute(createDeploymentTestData($context, [
        'idempotencyKey' => 'webhook-meta-1',
        'sourceEventId' => $eventId,
        'sourceEventDeliveryId' => $deliveryId,
    ]));

    $webhookAudit = DB::table('audit_logs')
        ->where('action', 'deployment.created')
        ->where('resource_id', $webhook->deployment->id)
        ->firstOrFail();
    $webhookMetadata = json_decode((string) $webhookAudit->metadata, true, 512, JSON_THROW_ON_ERROR);

    expect($webhookAudit->actor_id)->toBeNull()
        ->and((string) $webhookAudit->actor_type)->toBe('system')
        ->and($webhookMetadata)->toMatchArray([
            'environment_id' => $context['environment_id'],
            'application_id' => $context['application_id'],
            'source_event_id' => $eventId,
            'webhook_delivery_id' => $deliveryId,
        ]);

    $manualContext = createDeploymentTestContext();
    $manual = app(CreateDeployment::class)->execute(createDeploymentTestData($manualContext, [
        'idempotencyKey' => 'manual-meta-1',
    ]));

    $manualAudit = DB::table('audit_logs')
        ->where('action', 'deployment.created')
        ->where('resource_id', $manual->deployment->id)
        ->firstOrFail();
    $manualMetadata = json_decode((string) $manualAudit->metadata, true, 512, JSON_THROW_ON_ERROR);

    expect($manualMetadata)->not->toHaveKey('source_event_id')
        ->and($manualMetadata)->not->toHaveKey('webhook_delivery_id')
        ->and($manualAudit->actor_id)->toBeNull()
        ->and((string) $manualAudit->actor_type)->toBe('system');
});

it('replays an idempotent create without duplicating rows or outbox', function (): void {
    $context = createDeploymentTestContext();
    $data = createDeploymentTestData($context, ['idempotencyKey' => 'replay-1']);
    $action = app(CreateDeployment::class);

    $first = $action->execute($data);
    $second = $action->execute($data);

    expect($second->replayed)->toBeTrue()
        ->and($second->deployment->id)->toBe($first->deployment->id)
        ->and(DB::table('deployments')->where('environment_id', $context['environment_id'])->count())->toBe(1)
        ->and(DB::table('outbox_messages')->where('aggregate_id', $first->deployment->id)->count())->toBe(1)
        ->and(DB::table('deployment_steps')->where('deployment_id', $first->deployment->id)->count())->toBe(7)
        ->and(DB::table('deployment_events')->where('deployment_id', $first->deployment->id)->count())->toBe(1);
});

it('rejects the same idempotency key with a different commit', function (): void {
    $context = createDeploymentTestContext();
    $action = app(CreateDeployment::class);

    $action->execute(createDeploymentTestData($context, ['idempotencyKey' => 'reuse-1']));

    expect(fn () => $action->execute(createDeploymentTestData($context, [
        'idempotencyKey' => 'reuse-1',
        'commitSha' => str_repeat('b', 40),
    ])))->toThrow(IdempotencyKeyReused::class);

    expect(DB::table('deployments')->where('environment_id', $context['environment_id'])->count())->toBe(1);
});

it('rejects creation for an archived application', function (): void {
    $context = createDeploymentTestContext();
    DB::table('applications')->where('id', $context['application_id'])->update(['archived_at' => now()]);

    expect(fn () => app(CreateDeployment::class)->execute(createDeploymentTestData($context)))
        ->toThrow(ApplicationArchived::class);

    expect(DB::table('deployments')->count())->toBe(0);
});

it('rejects creation for a disabled environment', function (): void {
    $context = createDeploymentTestContext();
    DB::table('environments')->where('id', $context['environment_id'])->update(['status' => EnvironmentStatus::Disabled->value]);

    expect(fn () => app(CreateDeployment::class)->execute(createDeploymentTestData($context)))
        ->toThrow(EnvironmentDisabled::class);

    expect(DB::table('deployments')->count())->toBe(0);
});

it('rejects creation while another deployment is active for the environment', function (): void {
    $context = createDeploymentTestContext();
    $action = app(CreateDeployment::class);

    $action->execute(createDeploymentTestData($context));

    expect(fn () => $action->execute(createDeploymentTestData($context, [
        'commitSha' => str_repeat('c', 40),
    ])))->toThrow(DeploymentAlreadyRunning::class);
});

it('rejects rollback-trigger creations without a target deployment (DF-028)', function (): void {
    $context = createDeploymentTestContext();

    expect(fn () => app(CreateDeployment::class)->execute(createDeploymentTestData($context, [
        'triggerType' => DeploymentTrigger::Rollback,
    ])))->toThrow(StateConflict::class, 'Rollback deployments require a source deployment.');

    expect(DB::table('deployments')->count())->toBe(0);
});

it('rejects a same-key replay with a different branch (review L1)', function (): void {
    $context = createDeploymentTestContext();
    $action = app(CreateDeployment::class);

    $action->execute(createDeploymentTestData($context, ['idempotencyKey' => 'branch-1']));

    expect(fn () => $action->execute(createDeploymentTestData($context, [
        'idempotencyKey' => 'branch-1',
        'branch' => 'develop',
    ])))->toThrow(IdempotencyKeyReused::class);
});

it('denies a cross-organization idempotent replay (review H3)', function (): void {
    $contextA = createDeploymentTestContext();
    $sha = str_repeat('a', 40);
    $action = app(CreateDeployment::class);

    $action->execute(createDeploymentTestData($contextA, [
        'idempotencyKey' => 'cross-org-1',
        'commitSha' => $sha,
    ]));

    // Same env id + key + sha, but presented under another organization:
    // coherence validation must reject before any replay lookup.
    $contextB = createDeploymentTestContext();

    expect(fn () => $action->execute(new CreateDeploymentData(
        organizationId: $contextB['organization_id'],
        applicationId: $contextA['application_id'],
        environmentId: $contextA['environment_id'],
        commitSha: $sha,
        branch: 'main',
        triggerType: DeploymentTrigger::Manual,
        idempotencyKey: 'cross-org-1',
    )))->toThrow(StateConflict::class);

    expect(DB::table('deployments')->where('organization_id', $contextB['organization_id'])->count())->toBe(0);
});
