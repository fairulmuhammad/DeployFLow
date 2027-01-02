<?php

declare(strict_types=1);

use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Enums\DeploymentTrigger;
use App\Domain\Deployments\Enums\ReleaseSlot;
use App\Domain\Deployments\Enums\ReleaseStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentEvent;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Deployments\Models\Release;
use App\Domain\Environments\Enums\EnvironmentStatus;
use App\Domain\Environments\Models\Environment;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Enums\MemberRole;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/**
 * @return array{0: User, 1: Organization, 2: Application, 3: Environment, 4: Environment}
 */
function history026Context(string $role = 'owner', int $seed = 1): array
{
    $user = User::factory()->create();

    $organization = Organization::factory()
        ->ownedBy($user)
        ->slug('acme-'.$seed)
        ->create();

    if ($role !== 'owner') {
        app(TenantContext::class)->for($organization->getKey());

        $organization->members()
            ->where('user_id', $user->getKey())
            ->update(['role' => $role]);

        app(TenantContext::class)->clear();
    }

    $installation = GitHubInstallation::query()->create([
        'organization_id' => $organization->getKey(),
        'installation_id' => 5150 + $seed,
        'account_login' => 'acme-org-'.$seed,
        'account_type' => 'Organization',
        'status' => 'active',
    ]);

    $repository = Repository::query()->create([
        'organization_id' => $organization->getKey(),
        'github_installation_id' => $installation->getKey(),
        'external_id' => 9100 + $seed,
        'full_name' => 'acme/api-'.$seed,
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ]);

    useTenant($organization);

    /** @var Application $application */
    $application = Application::query()->create([
        'organization_id' => $organization->getKey(),
        'repository_id' => $repository->getKey(),
        'name' => 'Acme API '.$seed,
        'slug' => 'acme-api-'.$seed,
        'build_configuration' => ['dockerfile_path' => 'Dockerfile', 'context' => '.', 'container_port' => 8080],
        'health_check_path' => '/health',
        'created_by' => $user->getKey(),
    ]);

    /** @var Environment $staging */
    $staging = Environment::query()->create([
        'organization_id' => $organization->getKey(),
        'application_id' => $application->getKey(),
        'name' => 'staging',
        'branch' => 'main',
        'status' => EnvironmentStatus::Active,
        'public_host' => 'staging.acme-api-'.$seed.'.apps.deployflow.test',
    ]);

    /** @var Environment $production */
    $production = Environment::query()->create([
        'organization_id' => $organization->getKey(),
        'application_id' => $application->getKey(),
        'name' => 'production',
        'branch' => 'main',
        'status' => EnvironmentStatus::Active,
        'public_host' => 'production.acme-api-'.$seed.'.apps.deployflow.test',
    ]);

    return [$user, $organization, $application, $staging, $production];
}

function history026Member(Organization $organization, MemberRole $role): User
{
    $user = User::factory()->create();

    useTenant($organization);

    $organization->members()->create([
        'user_id' => $user->getKey(),
        'role' => $role->value,
    ]);

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function history026Deployment(Organization $organization, Application $application, Environment $environment, array $overrides = []): Deployment
{
    useTenant($organization);

    /** @var Deployment $deployment */
    $deployment = Deployment::query()->create(array_merge([
        'organization_id' => $organization->getKey(),
        'application_id' => $application->getKey(),
        'environment_id' => $environment->getKey(),
        'triggered_by' => null,
        'trigger_type' => DeploymentTrigger::Manual,
        'commit_sha' => str_repeat('a', 40),
        'branch' => 'main',
        'status' => DeploymentStatus::Queued,
    ], $overrides));

    if (isset($overrides['created_at'])) {
        DB::table('deployments')->where('id', $deployment->getKey())
            ->update(['created_at' => $overrides['created_at']]);
        $deployment->refresh();
    }

    return $deployment;
}

it('lists deployments newest-first with pagination and summary shape', function (): void {
    [$owner, $organization, $application, $staging, $production] = history026Context();

    $ids = [];

    for ($i = 1; $i <= 21; $i++) {
        $deployment = history026Deployment($organization, $application, $i % 2 === 0 ? $production : $staging, [
            'commit_sha' => str_pad((string) $i, 40, '0'),
            'triggered_by' => $owner->getKey(),
            'created_at' => now()->subMinutes(30 - $i),
        ]);
        $ids[] = $deployment->getKey();
    }

    $this->actingAs($owner)
        ->get(route('deployments.index', ['application' => $application->getKey()]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Deployments/Index')
            ->where('application.id', $application->getKey())
            ->where('application.slug', 'acme-api-1')
            ->has('environments', 2)
            ->where('deployments.total', 21)
            ->where('deployments.current_page', 1)
            ->where('deployments.last_page', 2)
            ->where('deployments.per_page', 20)
            ->has('deployments.data', 20)
            ->where('deployments.data.0.id', $ids[20])
            ->where('deployments.data.0.status', 'queued')
            ->where('deployments.data.0.commit_sha', str_pad('21', 40, '0'))
            ->where('deployments.data.0.trigger_type', 'manual')
            ->where('deployments.data.0.actor.id', $owner->getKey())
            ->where('deployments.data.0.actor.name', $owner->name)
            ->where('deployments.data.0.failure_code', null)
            ->missing('deployments.data.0.failure_reason')
            ->etc());

    $this->actingAs($owner)
        ->get(route('deployments.index', ['application' => $application->getKey(), 'page' => 2]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Deployments/Index')
            ->where('deployments.current_page', 2)
            ->has('deployments.data', 1)
            ->where('deployments.data.0.id', $ids[0])
            ->etc());
});

it('filters history by status and environment and echoes the filters', function (): void {
    [$owner, $organization, $application, $staging, $production] = history026Context();

    history026Deployment($organization, $application, $staging, [
        'status' => DeploymentStatus::Failed,
        'failure_code' => 'BUILD_FAILED',
        'commit_sha' => str_repeat('b', 40),
        'created_at' => now()->subMinute(),
    ]);
    history026Deployment($organization, $application, $production, [
        'status' => DeploymentStatus::Failed,
        'commit_sha' => str_repeat('c', 40),
        'created_at' => now()->subMinutes(2),
    ]);
    history026Deployment($organization, $application, $staging, [
        'status' => DeploymentStatus::Succeeded,
        'commit_sha' => str_repeat('d', 40),
    ]);

    $this->actingAs($owner)
        ->get(route('deployments.index', ['application' => $application->getKey(), 'status' => 'failed']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Deployments/Index')
            ->where('filters.status', 'failed')
            ->where('filters.environment_id', null)
            ->where('deployments.total', 2)
            ->where('deployments.data.0.failure_code', 'BUILD_FAILED')
            ->etc());

    $this->actingAs($owner)
        ->get(route('deployments.index', ['application' => $application->getKey(), 'environment_id' => $production->getKey()]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Deployments/Index')
            ->where('filters.environment_id', $production->getKey())
            ->where('deployments.total', 1)
            ->where('deployments.data.0.commit_sha', str_repeat('c', 40))
            ->etc());
});

it('rejects an invalid status filter with 422', function (): void {
    [$owner, , $application] = history026Context();

    $this->actingAs($owner)
        ->getJson(route('deployments.index', ['application' => $application->getKey(), 'status' => 'bogus']))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonPath('error.details.status.0', fn (string $message): bool => $message !== '');
});

it('does not list or resolve another tenant\'s deployments', function (): void {
    [$owner, $organization, $application, $staging] = history026Context(seed: 1);
    history026Deployment($organization, $application, $staging);

    [, $otherOrganization, $otherApplication, $otherStaging] = history026Context(seed: 2);
    $foreign = history026Deployment($otherOrganization, $otherApplication, $otherStaging);

    $this->actingAs($owner)
        ->get(route('deployments.index', ['application' => $application->getKey()]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Deployments/Index')
            ->where('deployments.total', 1)
            ->etc());

    $this->actingAs($owner)
        ->get(route('deployments.index', ['application' => $otherApplication->getKey()]))
        ->assertNotFound();

    $this->actingAs($owner)
        ->get(route('deployments.show', ['deployment' => $foreign->getKey()]))
        ->assertNotFound();
});

it('allows a viewer to read history and detail', function (): void {
    [, $organization, $application, $staging] = history026Context();
    $viewer = history026Member($organization, MemberRole::Viewer);
    $deployment = history026Deployment($organization, $application, $staging);

    $this->actingAs($viewer)
        ->get(route('deployments.index', ['application' => $application->getKey()]))
        ->assertOk();

    $this->actingAs($viewer)
        ->get(route('deployments.show', ['deployment' => $deployment->getKey()]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Deployments/Show')
            ->where('can.cancel', false)
            ->where('can.rollback', false)
            ->etc());
});

it('shows only the latest attempt steps, ordered, without metadata, plus events, release and duration', function (): void {
    [$owner, $organization, $application, $staging] = history026Context();

    $startedAt = now()->subMinutes(5);
    $deployment = history026Deployment($organization, $application, $staging, [
        'status' => DeploymentStatus::Succeeded,
        'triggered_by' => $owner->getKey(),
        'image_digest' => 'sha256:'.str_repeat('e', 64),
        'image_uri' => 'registry.local:5000/deployflow/app@sha256:'.str_repeat('e', 64),
    ]);

    // Backdate lifecycle timestamps after insert (created_at first, so
    // the finished_after_created check passes at every step).
    DB::table('deployments')->where('id', $deployment->getKey())
        ->update(['created_at' => $startedAt->copy()->subMinute()]);
    DB::table('deployments')->where('id', $deployment->getKey())
        ->update([
            'started_at' => $startedAt,
            'finished_at' => $startedAt->copy()->addSeconds(90),
        ]);
    $deployment->refresh();

    // Attempt 1 rows must not appear; attempt 2 inserted out of order.
    foreach ([DeploymentStepName::Clone, DeploymentStepName::Build] as $name) {
        DeploymentStep::query()->create([
            'deployment_id' => $deployment->getKey(),
            'name' => $name,
            'attempt' => 1,
            'status' => DeploymentStepStatus::Succeeded,
            'metadata' => [],
        ]);
    }

    foreach ([DeploymentStepName::Push, DeploymentStepName::Clone, DeploymentStepName::Build] as $name) {
        DeploymentStep::query()->create([
            'deployment_id' => $deployment->getKey(),
            'name' => $name,
            'attempt' => 2,
            'status' => DeploymentStepStatus::Succeeded,
            'metadata' => ['output_file' => '/host/secret/path/image.oci.tar'],
        ]);
    }

    // Events inserted seq 2 before seq 1; detail orders by sequence.
    DeploymentEvent::query()->create([
        'deployment_id' => $deployment->getKey(),
        'sequence' => 2,
        'type' => 'status_changed',
        'message' => 'building → pushing',
        'metadata' => ['from' => 'building', 'to' => 'pushing'],
        'created_at' => now(),
    ]);
    DeploymentEvent::query()->create([
        'deployment_id' => $deployment->getKey(),
        'sequence' => 1,
        'type' => 'status_changed',
        'message' => 'none → queued',
        'metadata' => ['from' => null, 'to' => 'queued'],
        'created_at' => now()->subMinute(),
    ]);

    Release::query()->create([
        'organization_id' => $organization->getKey(),
        'deployment_id' => $deployment->getKey(),
        'environment_id' => $staging->getKey(),
        'image_uri' => 'registry.local:5000/deployflow/app@sha256:'.str_repeat('e', 64),
        'image_digest' => 'sha256:'.str_repeat('e', 64),
        'slot' => ReleaseSlot::Blue,
        'status' => ReleaseStatus::Active,
        'activated_at' => now(),
    ]);

    $developer = history026Member($organization, MemberRole::Developer);

    $this->actingAs($developer)
        ->get(route('deployments.show', ['deployment' => $deployment->getKey()]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Deployments/Show')
            ->where('deployment.id', $deployment->getKey())
            ->where('deployment.status', 'succeeded')
            ->where('deployment.duration_seconds', 90)
            ->where('deployment.actor.id', $owner->getKey())
            ->where('deployment.environment.name', 'staging')
            ->where('deployment.environment.public_host', 'staging.acme-api-1.apps.deployflow.test')
            ->where('deployment.application.slug', 'acme-api-1')
            ->where('deployment.image_digest', 'sha256:'.str_repeat('e', 64))
            ->has('steps', 3)
            ->where('steps.0.name', 'clone')
            ->where('steps.0.attempt', 2)
            ->where('steps.1.name', 'build')
            ->where('steps.2.name', 'push')
            ->missing('steps.0.metadata')
            ->has('events', 2)
            ->where('events.0.sequence', 1)
            ->where('events.1.sequence', 2)
            ->where('events.1.type', 'status_changed')
            ->where('release.slot', 'blue')
            ->where('release.status', 'active')
            ->where('release.image_digest', 'sha256:'.str_repeat('e', 64))
            ->where('can.cancel', false)
            ->where('can.rollback', true)
            ->etc());
});

it('flags can_cancel only for developer+ on non-terminal deployments', function (): void {
    [, $organization, $application, $staging] = history026Context();
    $developer = history026Member($organization, MemberRole::Developer);

    $queued = history026Deployment($organization, $application, $staging, [
        'status' => DeploymentStatus::Queued,
        'commit_sha' => str_repeat('1', 40),
    ]);
    $failed = history026Deployment($organization, $application, $staging, [
        'status' => DeploymentStatus::Failed,
        'commit_sha' => str_repeat('2', 40),
    ]);

    $this->actingAs($developer)
        ->get(route('deployments.show', ['deployment' => $queued->getKey()]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Deployments/Show')
            ->where('can.cancel', true)
            ->where('deployment.duration_seconds', null)
            ->etc());

    $this->actingAs($developer)
        ->get(route('deployments.show', ['deployment' => $failed->getKey()]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Deployments/Show')
            ->where('can.cancel', false)
            ->etc());
});

it('redirects unauthenticated history and detail requests to login', function (): void {
    [, $organization, $application, $staging] = history026Context();
    $deployment = history026Deployment($organization, $application, $staging);

    $this->get(route('deployments.index', ['application' => $application->getKey()]))
        ->assertRedirect(route('login'));

    $this->get(route('deployments.show', ['deployment' => $deployment->getKey()]))
        ->assertRedirect(route('login'));
});

it('creates a deployment with 202 shape, persists actor/outbox, and replays idempotently', function (): void {
    [$owner, $organization, $application, $staging] = history026Context();
    $developer = history026Member($organization, MemberRole::Developer);
    useTenant($organization);

    $sha = str_repeat('a', 40);

    $response = $this->actingAs($developer)
        ->withHeader('Idempotency-Key', 'history-create-1')
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => $sha,
        ]);

    $response->assertStatus(202)
        ->assertJsonPath('data.status', 'queued')
        ->assertJsonPath('data.commit_sha', $sha)
        ->assertJsonPath('data.environment_id', $staging->getKey())
        ->assertJsonPath('data.branch', 'main')
        ->assertHeaderMissing('Idempotency-Replayed');

    $deploymentId = (string) $response->json('data.id');

    $deployment = Deployment::query()->findOrFail($deploymentId);

    expect($deployment->triggered_by)->toBe($developer->getKey())
        ->and($deployment->trigger_type)->toBe(DeploymentTrigger::Manual)
        ->and($deployment->organization_id)->toBe($organization->getKey())
        ->and($deployment->application_id)->toBe($application->getKey())
        ->and(DB::table('outbox_messages')->where('aggregate_id', $deploymentId)->where('event_type', 'deployment.queued')->where('status', 'pending')->exists())->toBeTrue();

    // Replay: same key + body returns the same deployment flagged replayed.
    $this->actingAs($developer)
        ->withHeader('Idempotency-Key', 'history-create-1')
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => $sha,
        ])
        ->assertStatus(202)
        ->assertJsonPath('data.id', $deploymentId)
        ->assertHeader('Idempotency-Replayed', 'true');

    useTenant($organization);

    expect(Deployment::query()->where('environment_id', $staging->getKey())->count())->toBe(1);

    // Same key, different body → 409 IDEMPOTENCY_KEY_REUSED.
    $this->actingAs($developer)
        ->withHeader('Idempotency-Key', 'history-create-1')
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => str_repeat('b', 40),
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
});

it('rejects deployment creation by a viewer with 403', function (): void {
    [, $organization, , $staging] = history026Context();
    $viewer = history026Member($organization, MemberRole::Viewer);
    useTenant($organization);

    $this->actingAs($viewer)
        ->withHeader('Idempotency-Key', 'viewer-create-1')
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => str_repeat('a', 40),
        ])
        ->assertForbidden();

    expect(Deployment::query()->count())->toBe(0);
});

it('requires a 40-hex commit_sha and rejects unknown fields with 422', function (): void {
    [$owner, , , $staging] = history026Context();

    $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'invalid-sha-1')
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => 'not-a-sha',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonPath('error.details.commit_sha.0', fn (string $message): bool => $message !== '');

    $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'invalid-sha-2')
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [])
        ->assertUnprocessable()
        ->assertJsonPath('error.details.commit_sha.0', fn (string $message): bool => $message !== '');

    $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'invalid-sha-3')
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => str_repeat('a', 40),
            'trigger_type' => 'manual',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.details.trigger_type.0', fn (string $message): bool => $message !== '');
});

it('returns existing 409 codes for archived app, disabled env and already-running deployments', function (): void {
    [$owner, $organization, $application, $staging, $production] = history026Context();

    DB::table('applications')->where('id', $application->getKey())->update(['archived_at' => now()]);

    $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'conflict-archived-1')
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => str_repeat('a', 40),
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'APPLICATION_ARCHIVED');

    DB::table('applications')->where('id', $application->getKey())->update(['archived_at' => null]);
    DB::table('environments')->where('id', $production->getKey())->update(['status' => EnvironmentStatus::Disabled->value]);

    $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'conflict-disabled-1')
        ->postJson(route('deployments.store', ['environment' => $production->getKey()]), [
            'commit_sha' => str_repeat('a', 40),
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'ENVIRONMENT_DISABLED');

    $running = history026Deployment($organization, $application, $staging, [
        'status' => DeploymentStatus::Building,
        'commit_sha' => str_repeat('c', 40),
    ]);

    $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'conflict-running-1')
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => str_repeat('a', 40),
        ])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'DEPLOYMENT_ALREADY_RUNNING')
        ->assertJsonPath('error.details.deployment_id', $running->getKey());
});

it('cancels a queued deployment immediately with 202', function (): void {
    [, $organization, $application, $staging] = history026Context();
    $developer = history026Member($organization, MemberRole::Developer);
    $deployment = history026Deployment($organization, $application, $staging);

    $this->actingAs($developer)
        ->postJson(route('deployments.cancel', ['deployment' => $deployment->getKey()]))
        ->assertStatus(202)
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancellation_requested_at', null);

    useTenant($organization);

    expect(Deployment::query()->findOrFail($deployment->getKey())->status)->toBe(DeploymentStatus::Cancelled);
});

it('requests cancellation of a running deployment without changing its status', function (): void {
    [, $organization, $application, $staging] = history026Context();
    $developer = history026Member($organization, MemberRole::Developer);
    $deployment = history026Deployment($organization, $application, $staging, [
        'status' => DeploymentStatus::Building,
    ]);

    $this->actingAs($developer)
        ->postJson(route('deployments.cancel', ['deployment' => $deployment->getKey()]))
        ->assertStatus(202)
        ->assertJsonPath('data.status', 'building')
        ->assertJsonPath('data.cancellation_requested_at', fn (?string $value): bool => $value !== null && $value !== '');

    useTenant($organization);

    $fresh = Deployment::query()->findOrFail($deployment->getKey());

    expect($fresh->status)->toBe(DeploymentStatus::Building)
        ->and($fresh->cancellation_requested_at)->not->toBeNull();
});

it('rejects cancelling a succeeded deployment with 409 CANNOT_CANCEL_AFTER_ACTIVATION', function (): void {
    [, $organization, $application, $staging] = history026Context();
    $developer = history026Member($organization, MemberRole::Developer);
    $deployment = history026Deployment($organization, $application, $staging, [
        'status' => DeploymentStatus::Succeeded,
    ]);

    // FT-15 (DF-031): the active release must be unchanged by the 409.
    $digest = 'sha256:'.str_repeat('a', 64);
    $release = Release::query()->create([
        'organization_id' => $organization->getKey(),
        'deployment_id' => $deployment->getKey(),
        'environment_id' => $staging->getKey(),
        'image_uri' => 'registry.local:5000/deployflow/app@'.$digest,
        'image_digest' => $digest,
        'slot' => ReleaseSlot::Green,
        'status' => ReleaseStatus::Active,
        'activated_at' => now(),
    ]);

    $this->actingAs($developer)
        ->postJson(route('deployments.cancel', ['deployment' => $deployment->getKey()]))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'CANNOT_CANCEL_AFTER_ACTIVATION');

    expect($release->fresh()->status)->toBe(ReleaseStatus::Active)
        ->and($release->fresh()->slot)->toBe(ReleaseSlot::Green)
        ->and($release->fresh()->image_digest)->toBe($digest)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded);
});

it('returns the current state with 202 when cancelling a terminal failed deployment', function (): void {
    [, $organization, $application, $staging] = history026Context();
    $developer = history026Member($organization, MemberRole::Developer);
    $deployment = history026Deployment($organization, $application, $staging, [
        'status' => DeploymentStatus::Failed,
        'failure_code' => 'BUILD_FAILED',
    ]);

    $this->actingAs($developer)
        ->postJson(route('deployments.cancel', ['deployment' => $deployment->getKey()]))
        ->assertStatus(202)
        ->assertJsonPath('data.status', 'failed');
});

it('rejects cancellation by a viewer with 403 and cross-tenant with 404', function (): void {
    [, $organization, $application, $staging] = history026Context();
    $viewer = history026Member($organization, MemberRole::Viewer);
    $deployment = history026Deployment($organization, $application, $staging);

    $this->actingAs($viewer)
        ->postJson(route('deployments.cancel', ['deployment' => $deployment->getKey()]))
        ->assertForbidden();

    [, $otherOrganization, $otherApplication, $otherStaging] = history026Context(seed: 2);
    $foreign = history026Deployment($otherOrganization, $otherApplication, $otherStaging);
    $developer = history026Member($organization, MemberRole::Developer);

    $this->actingAs($developer)
        ->postJson(route('deployments.cancel', ['deployment' => $foreign->getKey()]))
        ->assertNotFound();
});

it('keeps the history index query count bounded (no N+1)', function (): void {
    [$owner, $organization, $application, $staging] = history026Context();

    for ($i = 0; $i < 20; $i++) {
        history026Deployment($organization, $application, $staging, [
            'triggered_by' => $owner->getKey(),
            'commit_sha' => str_pad((string) $i, 40, '0'),
        ]);
    }

    $count = 0;
    $counting = true;
    $listener = static function (QueryExecuted $query) use (&$count, &$counting): void {
        if (! $counting) {
            return;
        }

        // Count only deployment-history table traffic: the paginator
        // count + select, the eager environment/user loads, and the
        // environments prop list. Auth/policy/binding queries on other
        // tables are excluded.
        if (str_contains($query->sql, '"deployments"')
            || str_contains($query->sql, '"environments"')
            || str_contains($query->sql, '"users"')) {
            $count++;
        }
    };

    DB::listen($listener);

    try {
        $this->actingAs($owner)
            ->get(route('deployments.index', ['application' => $application->getKey()]))
            ->assertOk();
    } finally {
        $counting = false;
    }

    // Measured for a full page of 20: exactly 5 history-table queries
    // (paginator count + select, eager environment + actor loads,
    // environments prop list). Bound pinned at 6 to catch N+1
    // regressions (per-row lazy loads would push this to 40+).
    expect($count)->toBeLessThanOrEqual(6);
});

it('rate-limits deployment creation to 10/min per environment', function (): void {
    [$owner, $organization, $application, $staging] = history026Context();
    $developer = history026Member($organization, MemberRole::Developer);

    $lastStatus = null;

    foreach (range(1, 11) as $index) {
        $response = $this->actingAs($developer)
            ->withHeader('Idempotency-Key', 'throttle-'.$index)
            ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
                'commit_sha' => str_repeat('b', 40),
            ]);
        $lastStatus = $response->getStatusCode();
    }

    expect($lastStatus)->toBe(429);
});

it('rejects creation without a usable Idempotency-Key with 422 IDEMPOTENCY_KEY_MISSING and creates nothing', function (): void {
    [$owner, $organization, , $staging] = history026Context();

    // Absent header.
    $this->actingAs($owner)
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => str_repeat('a', 40),
        ])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_MISSING');

    // Whitespace-only header trims to empty → same code.
    $this->actingAs($owner)
        ->withHeader('Idempotency-Key', '   ')
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => str_repeat('a', 40),
        ])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_MISSING');

    // Oversized key (>128 chars, the column limit — DF-030) is also
    // rejected with the same code rather than truncated.
    $this->actingAs($owner)
        ->withHeader('Idempotency-Key', str_repeat('k', 256))
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => str_repeat('a', 40),
        ])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_MISSING');

    useTenant($organization);

    expect(Deployment::query()->count())->toBe(0);
});

it('accepts a 128-char Idempotency-Key and rejects 129 chars (DF-030 boundary)', function (): void {
    [$owner, $organization, , $staging] = history026Context();

    $this->actingAs($owner)
        ->withHeader('Idempotency-Key', str_repeat('k', 128))
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => str_repeat('a', 40),
        ])
        ->assertStatus(202);

    $this->actingAs($owner)
        ->withHeader('Idempotency-Key', str_repeat('k', 129))
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => str_repeat('a', 40),
        ])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_MISSING');

    useTenant($organization);

    expect(Deployment::query()->count())->toBe(1);
});

it('normalizes an uppercase commit_sha to lowercase and validates branch as a git ref', function (): void {
    [$owner, $organization, , $staging] = history026Context();

    $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'bad-branch-1')
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => str_repeat('A', 40),
            'branch' => 'bad branch',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonPath('error.details.branch.0', fn (string $message): bool => $message !== '');

    $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'prefixed-ref-branch-1')
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => str_repeat('A', 40),
            'branch' => 'refs/heads/main',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonPath('error.details.branch.0', fn (string $message): bool => str_contains($message, 'short branch name'));

    $response = $this->actingAs($owner)
        ->withHeader('Idempotency-Key', 'uppercase-sha-1')
        ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
            'commit_sha' => str_repeat('A', 40),
            'branch' => 'develop',
        ]);

    $response->assertStatus(202)
        ->assertJsonPath('data.commit_sha', str_repeat('a', 40))
        ->assertJsonPath('data.branch', 'develop');

    useTenant($organization);

    $deployment = Deployment::query()->findOrFail((string) $response->json('data.id'));

    expect($deployment->commit_sha)->toBe(str_repeat('a', 40))
        ->and($deployment->branch)->toBe('develop');
});

it('exposes can_deploy on the environment page by role', function (): void {
    [$owner, $organization, , $staging] = history026Context();
    $viewer = history026Member($organization, MemberRole::Viewer);

    $this->actingAs($owner)
        ->get(route('environments.show', ['environment' => $staging->getKey()]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Environments/Show')
            ->where('can_deploy', true)
            ->etc());

    $this->actingAs($viewer)
        ->get(route('environments.show', ['environment' => $staging->getKey()]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Environments/Show')
            ->where('can_deploy', false)
            ->etc());
});

it('rate-limits cancellation to 10/min per deployment', function (): void {
    [, $organization, $application, $staging] = history026Context();
    $developer = history026Member($organization, MemberRole::Developer);
    $deployment = history026Deployment($organization, $application, $staging);

    $statuses = [];

    foreach (range(1, 11) as $index) {
        $statuses[] = $this->actingAs($developer)
            ->postJson(route('deployments.cancel', ['deployment' => $deployment->getKey()]))
            ->getStatusCode();
    }

    // First cancel transitions queued→cancelled; the next nine are
    // idempotent 202s (terminal unchanged) and still count against
    // the bucket, so the 11th attempt is throttled.
    expect($statuses)->toBe([202, 202, 202, 202, 202, 202, 202, 202, 202, 202, 429]);
});

it('keeps the deployment-creation throttle bucket per environment', function (): void {
    [$owner, $organization, , $staging, $production] = history026Context();
    $developer = history026Member($organization, MemberRole::Developer);

    $lastStatus = null;

    foreach (range(1, 11) as $index) {
        $lastStatus = $this->actingAs($developer)
            ->withHeader('Idempotency-Key', 'env-isolation-'.$index)
            ->postJson(route('deployments.store', ['environment' => $staging->getKey()]), [
                'commit_sha' => str_repeat('b', 40),
            ])
            ->getStatusCode();
    }

    expect($lastStatus)->toBe(429);

    // The second environment has its own bucket and no running
    // deployment, so creation still succeeds there.
    $this->actingAs($developer)
        ->withHeader('Idempotency-Key', 'env-isolation-other')
        ->postJson(route('deployments.store', ['environment' => $production->getKey()]), [
            'commit_sha' => str_repeat('b', 40),
        ])
        ->assertStatus(202)
        ->assertJsonPath('data.environment_id', $production->getKey());
});
