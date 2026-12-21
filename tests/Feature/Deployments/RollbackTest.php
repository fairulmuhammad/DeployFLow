<?php

declare(strict_types=1);

use App\Application\DTOs\Deployments\CreateDeploymentData;
use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Actions\CreateDeployment;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentTrigger;
use App\Domain\Deployments\Enums\ReleaseSlot;
use App\Domain\Deployments\Enums\ReleaseStatus;
use App\Domain\Deployments\Exceptions\IdempotencyKeyReused;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\Release;
use App\Domain\Deployments\PayloadBuilders\BuildJobPayloadBuilder;
use App\Domain\Deployments\PayloadBuilders\DeployJobPayloadBuilder;
use App\Domain\Environments\Enums\EnvironmentStatus;
use App\Domain\Environments\Models\Environment;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Enums\MemberRole;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Workers\Actions\ReapExpiredLeases;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Enums\WorkerType;
use App\Domain\Workers\Exceptions\StateConflict;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerCredential;
use App\Domain\Workers\Models\WorkerJob;
use App\Jobs\HandleDeploymentQueued;
use Carbon\CarbonImmutable;
use Database\Factories\WorkerCredentialFactory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * @return array{0: User, 1: Organization, 2: Application, 3: Environment, 4: Environment}
 */
function rb028Context(string $role = 'owner', int $seed = 1): array
{
    $user = User::factory()->create();

    $organization = Organization::factory()
        ->ownedBy($user)
        ->slug('rb-acme-'.$seed)
        ->create();

    if ($role !== 'owner') {
        app(TenantContext::class)->for($organization->getKey());
        $organization->members()->where('user_id', $user->getKey())->update(['role' => $role]);
        app(TenantContext::class)->clear();
    }

    $installation = GitHubInstallation::query()->create([
        'organization_id' => $organization->getKey(),
        'installation_id' => 6160 + $seed,
        'account_login' => 'rb-acme-org-'.$seed,
        'account_type' => 'Organization',
        'status' => 'active',
    ]);

    $repository = Repository::query()->create([
        'organization_id' => $organization->getKey(),
        'github_installation_id' => $installation->getKey(),
        'external_id' => 9200 + $seed,
        'full_name' => 'rb-acme/api-'.$seed,
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ]);

    useTenant($organization);

    /** @var Application $application */
    $application = Application::query()->create([
        'organization_id' => $organization->getKey(),
        'repository_id' => $repository->getKey(),
        'name' => 'Rb Acme API '.$seed,
        'slug' => 'rb-acme-api-'.$seed,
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
        'public_host' => 'staging.rb-acme-api-'.$seed.'.apps.deployflow.test',
    ]);

    /** @var Environment $production */
    $production = Environment::query()->create([
        'organization_id' => $organization->getKey(),
        'application_id' => $application->getKey(),
        'name' => 'production',
        'branch' => 'main',
        'status' => EnvironmentStatus::Active,
        'public_host' => 'production.rb-acme-api-'.$seed.'.apps.deployflow.test',
    ]);

    return [$user, $organization, $application, $staging, $production];
}

function rb028Member(Organization $organization, MemberRole $role): User
{
    $user = User::factory()->create();

    useTenant($organization);

    $organization->members()->create([
        'user_id' => $user->getKey(),
        'role' => $role->value,
    ]);

    return $user;
}

function rb028Digest(string $char): string
{
    return 'sha256:'.str_repeat($char, 64);
}

function rb028ImageUri(string $digest): string
{
    return 'registry.local:5000/deployflow/app@'.$digest;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function rb028Deployment(Organization $organization, Application $application, Environment $environment, string $char, array $overrides = []): Deployment
{
    useTenant($organization);

    $digest = rb028Digest($char);

    /** @var Deployment $deployment */
    $deployment = Deployment::query()->create(array_merge([
        'organization_id' => $organization->getKey(),
        'application_id' => $application->getKey(),
        'environment_id' => $environment->getKey(),
        'triggered_by' => null,
        'trigger_type' => DeploymentTrigger::Manual,
        'commit_sha' => str_repeat($char, 40),
        'branch' => 'main',
        'image_uri' => rb028ImageUri($digest),
        'image_digest' => $digest,
        'status' => DeploymentStatus::Succeeded,
    ], $overrides));

    return $deployment;
}

function rb028Release(Organization $organization, Environment $environment, Deployment $deployment, ReleaseSlot $slot, ReleaseStatus $status, CarbonImmutable $activatedAt): Release
{
    useTenant($organization);

    /** @var Release $release */
    $release = Release::query()->create([
        'organization_id' => $organization->getKey(),
        'deployment_id' => $deployment->getKey(),
        'environment_id' => $environment->getKey(),
        'image_uri' => rb028ImageUri($deployment->image_digest),
        'image_digest' => $deployment->image_digest,
        'slot' => $slot,
        'status' => $status,
        'activated_at' => $activatedAt,
        'deactivated_at' => $status === ReleaseStatus::Inactive ? $activatedAt->copy()->addMinutes(10) : null,
    ]);

    return $release;
}

/**
 * A (older, inactive, green) and B (newer, active, blue) succeeded
 * deployments with releases in staging.
 *
 * @return array{0: Deployment, 1: Deployment, 2: Release, 3: Release}
 */
function rb028History(Organization $organization, Application $application, Environment $staging): array
{
    $a = rb028Deployment($organization, $application, $staging, 'a');
    $b = rb028Deployment($organization, $application, $staging, 'b');

    $releaseA = rb028Release($organization, $staging, $a, ReleaseSlot::Green, ReleaseStatus::Inactive, CarbonImmutable::now()->subDays(2));
    $releaseB = rb028Release($organization, $staging, $b, ReleaseSlot::Blue, ReleaseStatus::Active, CarbonImmutable::now()->subDay());

    return [$a, $b, $releaseA, $releaseB];
}

function rb028Data(Organization $organization, Application $application, Environment $environment, array $overrides = []): CreateDeploymentData
{
    return new CreateDeploymentData(
        organizationId: $organization->getKey(),
        applicationId: $application->getKey(),
        environmentId: $environment->getKey(),
        commitSha: $overrides['commitSha'] ?? str_repeat('f', 40),
        branch: $overrides['branch'] ?? 'main',
        triggerType: $overrides['triggerType'] ?? DeploymentTrigger::Rollback,
        triggeredBy: $overrides['triggeredBy'] ?? null,
        idempotencyKey: $overrides['idempotencyKey'] ?? null,
        sourceDeploymentId: $overrides['sourceDeploymentId'] ?? null,
        targetReleaseId: $overrides['targetReleaseId'] ?? null,
    );
}

function rb028Consume(string $newId, Organization $organization): WorkerJob
{
    useTenant($organization);

    $outboxId = (string) DB::table('outbox_messages')
        ->where('aggregate_id', $newId)
        ->where('event_type', 'deployment.queued')
        ->value('id');

    (new HandleDeploymentQueued($newId, $outboxId, $organization->getKey()))
        ->handle(app(BuildJobPayloadBuilder::class), app(DeployJobPayloadBuilder::class));

    return WorkerJob::query()->where('deployment_id', $newId)->firstOrFail();
}

function rb028CompleteRollbackJob(TestCase $test, WorkerJob $job, string $newId, Organization $organization, string $slot): void
{
    $worker = Worker::factory()->create();
    WorkerCredential::factory()->create(['worker_id' => $worker->id]);

    DB::table('worker_jobs')->where('id', $job->getKey())->update([
        'worker_id' => $worker->getKey(),
        'status' => WorkerJobStatus::Running->value,
        'attempts' => 1,
        'lease_token' => (string) Str::uuid(),
        'lease_expires_at' => CarbonImmutable::now()->addMinutes(5),
    ]);
    DB::table('deployment_steps')->where('deployment_id', $newId)->update([
        'status' => 'succeeded',
        'finished_at' => CarbonImmutable::now(),
    ]);
    DB::table('deployments')->where('id', $newId)->update(['status' => DeploymentStatus::HealthChecking->value]);

    $job->refresh();

    workerSignedCall($test, 'POST', '/internal/jobs/'.$job->getKey().'/complete', (string) json_encode([
        'lease_token' => $job->lease_token,
        'slot' => $slot,
        'container_id' => 'container-'.$slot,
        'health' => ['status' => 'succeeded', 'attempts' => 2],
    ]), $worker->getKey(), WorkerCredentialFactory::FAKE_SECRET, timestamp: (string) CarbonImmutable::now()->getTimestamp())
        ->assertNoContent();

    app(TenantContext::class)->for($organization->getKey());
}

it('rolls back by default to the most recent release excluding the source deployment own release', function (): void {
    [$owner, $organization, $application, $staging] = rb028Context();
    [$a, $b, $releaseA] = rb028History($organization, $application, $staging);
    $developer = rb028Member($organization, MemberRole::Developer);

    $response = $this->actingAs($developer)
        ->postJson(route('deployments.rollback', ['deployment' => $b->getKey()]), []);

    $response->assertStatus(202)
        ->assertJsonPath('data.status', 'queued')
        ->assertJsonPath('data.environment_id', $staging->getKey())
        ->assertJsonPath('data.rollback_of_deployment_id', $a->getKey())
        ->assertJsonPath('data.target_release_id', $releaseA->getKey());

    $newId = (string) $response->json('data.id');

    useTenant($organization);

    $created = Deployment::query()->findOrFail($newId);

    expect($created->trigger_type)->toBe(DeploymentTrigger::Rollback)
        ->and($created->rollback_of_deployment_id)->toBe($a->getKey())
        ->and($created->commit_sha)->toBe($a->commit_sha)
        ->and($created->image_digest)->toBe($a->image_digest)
        ->and($created->image_uri)->toBe($a->image_uri)
        ->and($created->triggered_by)->toBe($developer->getKey())
        ->and(DB::table('deployment_steps')->where('deployment_id', $newId)->orderByRaw("CASE name WHEN 'pull' THEN 1 WHEN 'deploy' THEN 2 WHEN 'health_check' THEN 3 WHEN 'activate' THEN 4 END")->pluck('name')->all())
        ->toBe(['pull', 'deploy', 'health_check', 'activate']);

    $audit = DB::table('audit_logs')->where('action', 'deployment.created')->where('resource_id', $newId)->first();

    expect($audit)->not->toBeNull();

    $metadata = json_decode((string) $audit->metadata, true);

    expect($metadata['rollback_of_deployment_id'])->toBe($a->getKey())
        ->and($metadata['target_release_id'])->toBe($releaseA->getKey())
        ->and($metadata['trigger_type'])->toBe('rollback');
});

it('rolls back to an explicit inactive release_id', function (): void {
    [$owner, $organization, $application, $staging] = rb028Context();
    [$a, $b, $releaseA] = rb028History($organization, $application, $staging);

    $this->actingAs($owner)
        ->postJson(route('deployments.rollback', ['deployment' => $b->getKey()]), [
            'release_id' => $releaseA->getKey(),
        ])
        ->assertStatus(202)
        ->assertJsonPath('data.rollback_of_deployment_id', $a->getKey())
        ->assertJsonPath('data.target_release_id', $releaseA->getKey());
});

it('rejects an explicit release from another environment and unknown release ids with 404', function (): void {
    [$owner, $organization, $application, $staging, $production] = rb028Context();
    [, $b, , $releaseB] = rb028History($organization, $application, $staging);

    $foreignDeployment = rb028Deployment($organization, $application, $production, 'c');
    $foreignRelease = rb028Release($organization, $production, $foreignDeployment, ReleaseSlot::Green, ReleaseStatus::Active, CarbonImmutable::now());

    $this->actingAs($owner)
        ->postJson(route('deployments.rollback', ['deployment' => $b->getKey()]), [
            'release_id' => $foreignRelease->getKey(),
        ])->assertNotFound();

    $this->actingAs($owner)
        ->postJson(route('deployments.rollback', ['deployment' => $b->getKey()]), [
            'release_id' => (string) Str::uuid(),
        ])->assertNotFound();

    // FT-16 (DF-031): the active release is unchanged by the
    // rejections, and no rollback deployment was created.
    expect($releaseB->fresh()->status)->toBe(ReleaseStatus::Active)
        ->and(Deployment::query()->where('trigger_type', DeploymentTrigger::Rollback->value)->count())->toBe(0);
});

it('returns 409 when no rollback target is available by default', function (): void {
    [$owner, $organization, $application, $staging] = rb028Context();
    $only = rb028Deployment($organization, $application, $staging, 'a');
    rb028Release($organization, $staging, $only, ReleaseSlot::Green, ReleaseStatus::Active, CarbonImmutable::now());

    $this->actingAs($owner)
        ->postJson(route('deployments.rollback', ['deployment' => $only->getKey()]), [])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'STATE_CONFLICT');
});

it('rejects rollback by a viewer with 403, cross-tenant with 404, and unknown fields with 422', function (): void {
    [$owner, $organization, $application, $staging] = rb028Context();
    [, $b] = rb028History($organization, $application, $staging);
    $viewer = rb028Member($organization, MemberRole::Viewer);

    $this->actingAs($viewer)
        ->postJson(route('deployments.rollback', ['deployment' => $b->getKey()]), [])
        ->assertForbidden();

    $this->actingAs($owner)
        ->postJson(route('deployments.rollback', ['deployment' => $b->getKey()]), ['bogus' => 'x'])
        ->assertUnprocessable()
        ->assertJsonPath('error.details.bogus.0', fn (string $message): bool => $message !== '');

    [, $otherOrganization, $otherApplication, $otherStaging] = rb028Context(seed: 2);
    [, $foreign] = rb028History($otherOrganization, $otherApplication, $otherStaging);
    $developer = rb028Member($organization, MemberRole::Developer);

    $this->actingAs($developer)
        ->postJson(route('deployments.rollback', ['deployment' => $foreign->getKey()]), [])
        ->assertNotFound();
});

it('consumer creates exactly one rollback job with the target digest and current active previous release, and no build job', function (): void {
    [$owner, $organization, $application, $staging] = rb028Context();
    [$a, $b, $releaseA, $releaseB] = rb028History($organization, $application, $staging);

    $response = $this->actingAs($owner)
        ->postJson(route('deployments.rollback', ['deployment' => $b->getKey()]), [
            'release_id' => $releaseA->getKey(),
        ])
        ->assertStatus(202);

    $newId = (string) $response->json('data.id');

    useTenant($organization);

    $outboxId = (string) DB::table('outbox_messages')
        ->where('aggregate_id', $newId)
        ->where('event_type', 'deployment.queued')
        ->value('id');

    $consumer = new HandleDeploymentQueued($newId, $outboxId, $organization->getKey());
    $consumer->handle(app(BuildJobPayloadBuilder::class), app(DeployJobPayloadBuilder::class));
    $consumer->handle(app(BuildJobPayloadBuilder::class), app(DeployJobPayloadBuilder::class));

    $jobs = WorkerJob::query()->where('deployment_id', $newId)->get();

    expect($jobs)->toHaveCount(1)
        ->and($jobs[0]->job_type)->toBe(WorkerJobType::Rollback)
        ->and($jobs[0]->status)->toBe(WorkerJobStatus::Queued)
        ->and($jobs[0]->payload['image']['digest'])->toBe($a->image_digest)
        ->and($jobs[0]->payload['image']['uri'])->toBe($a->image_uri)
        ->and($jobs[0]->payload['strategy']['previous_release']['release_id'])->toBe($releaseB->getKey())
        ->and($jobs[0]->payload['strategy']['previous_release']['slot'])->toBe('blue')
        ->and($jobs[0]->payload['strategy']['previous_release']['image_uri'])->toBe($b->image_uri)
        ->and(WorkerJob::query()->where('deployment_id', $newId)->where('job_type', WorkerJobType::Build->value)->count())->toBe(0);
});

it('activates the rollback target through the deploy-complete path with a flipped slot', function (): void {
    [$owner, $organization, $application, $staging] = rb028Context();
    [$a, $b, $releaseA, $releaseB] = rb028History($organization, $application, $staging);

    $response = $this->actingAs($owner)
        ->postJson(route('deployments.rollback', ['deployment' => $b->getKey()]), [
            'release_id' => $releaseA->getKey(),
        ])
        ->assertStatus(202);

    $newId = (string) $response->json('data.id');

    useTenant($organization);

    $outboxId = (string) DB::table('outbox_messages')
        ->where('aggregate_id', $newId)
        ->where('event_type', 'deployment.queued')
        ->value('id');

    (new HandleDeploymentQueued($newId, $outboxId, $organization->getKey()))
        ->handle(app(BuildJobPayloadBuilder::class), app(DeployJobPayloadBuilder::class));

    $job = WorkerJob::query()->where('deployment_id', $newId)->firstOrFail();

    $worker = Worker::factory()->create();
    WorkerCredential::factory()->create(['worker_id' => $worker->id]);
    $secret = WorkerCredentialFactory::FAKE_SECRET;

    // Drive the seeded rollback job to a completable state (the
    // DeployCompleteTest pattern): leased+running job, every deploy
    // step succeeded, deployment health_checking.
    DB::table('worker_jobs')->where('id', $job->getKey())->update([
        'worker_id' => $worker->getKey(),
        'status' => WorkerJobStatus::Running->value,
        'attempts' => 1,
        'lease_token' => (string) Str::uuid(),
        'lease_expires_at' => CarbonImmutable::now()->addMinutes(5),
    ]);
    DB::table('deployment_steps')->where('deployment_id', $newId)->update([
        'status' => 'succeeded',
        'finished_at' => CarbonImmutable::now(),
    ]);
    DB::table('deployments')->where('id', $newId)->update(['status' => DeploymentStatus::HealthChecking->value]);

    $job->refresh();

    $payload = (string) json_encode([
        'lease_token' => $job->lease_token,
        'slot' => 'green',
        'container_id' => 'container-rollback-1',
        'health' => ['status' => 'succeeded', 'attempts' => 2],
    ]);

    $complete = workerSignedCall($this, 'POST', '/internal/jobs/'.$job->getKey().'/complete', $payload, $worker->getKey(), $secret, timestamp: (string) CarbonImmutable::now()->getTimestamp());

    $complete->assertNoContent();

    app(TenantContext::class)->for($organization->getKey());

    $newRelease = Release::query()->where('deployment_id', $newId)->firstOrFail();

    expect($newRelease->status)->toBe(ReleaseStatus::Active)
        ->and($newRelease->slot)->toBe(ReleaseSlot::Green)
        ->and($newRelease->image_digest)->toBe($a->image_digest)
        ->and(Release::query()->whereKey($releaseB->getKey())->firstOrFail()->status)->toBe(ReleaseStatus::Inactive)
        ->and(Release::query()->whereKey($releaseA->getKey())->firstOrFail()->status)->toBe(ReleaseStatus::Inactive)
        ->and(Deployment::query()->findOrFail($newId)->status)->toBe(DeploymentStatus::Succeeded)
        ->and($job->fresh()->status)->toBe(WorkerJobStatus::Completed);
});

it('exposes releases and can.rollback on the deployment detail', function (): void {
    [$owner, $organization, $application, $staging] = rb028Context();
    [$a, $b, $releaseA, $releaseB] = rb028History($organization, $application, $staging);
    $developer = rb028Member($organization, MemberRole::Developer);

    $this->actingAs($developer)
        ->get(route('deployments.show', ['deployment' => $b->getKey()]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Deployments/Show')
            ->where('can.rollback', true)
            ->has('releases', 2)
            ->where('releases.0.id', $releaseB->getKey())
            ->where('releases.0.deployment_id', $b->getKey())
            ->where('releases.0.is_current_source', true)
            ->where('releases.0.slot', 'blue')
            ->where('releases.1.id', $releaseA->getKey())
            ->where('releases.1.deployment_id', $a->getKey())
            ->where('releases.1.is_current_source', false)
            ->etc());
});

it('CreateDeployment rejects rollback without a source, with a source in another environment, and with no available target release', function (): void {
    [$owner, $organization, $application, $staging, $production] = rb028Context();
    $action = app(CreateDeployment::class);

    // No source (sourceDeploymentId) at all.
    expect(fn () => $action->execute(rb028Data($organization, $application, $staging)))
        ->toThrow(StateConflict::class);

    // Source in another environment than the DTO environment.
    $foreign = rb028Deployment($organization, $application, $production, 'c');

    expect(fn () => $action->execute(rb028Data($organization, $application, $staging, [
        'sourceDeploymentId' => $foreign->getKey(),
    ])))->toThrow(StateConflict::class);

    // Source in staging but the environment has no releases at all:
    // no default target is available.
    $noRelease = rb028Deployment($organization, $application, $staging, 'd');

    expect(fn () => $action->execute(rb028Data($organization, $application, $staging, [
        'sourceDeploymentId' => $noRelease->getKey(),
    ])))->toThrow(StateConflict::class, 'No rollback target available.');

    // Explicit target release from another environment: scoped
    // lookup in the action renders 404 (ModelNotFoundException).
    $foreignRelease = rb028Release($organization, $production, $foreign, ReleaseSlot::Green, ReleaseStatus::Active, CarbonImmutable::now());

    expect(fn () => $action->execute(rb028Data($organization, $application, $staging, [
        'sourceDeploymentId' => $noRelease->getKey(),
        'targetReleaseId' => $foreignRelease->getKey(),
    ])))->toThrow(ModelNotFoundException::class);

    useTenant($organization);

    expect(DB::table('deployments')->where('trigger_type', 'rollback')->count())->toBe(0);
});

it('rolls back explicitly to the active release end-to-end through activation', function (): void {
    [$owner, $organization, $application, $staging] = rb028Context();
    [$a, $b, $releaseA, $releaseB] = rb028History($organization, $application, $staging);

    $response = $this->actingAs($owner)
        ->postJson(route('deployments.rollback', ['deployment' => $b->getKey()]), [
            'release_id' => $releaseB->getKey(),
        ])
        ->assertStatus(202)
        ->assertJsonPath('data.rollback_of_deployment_id', $b->getKey())
        ->assertJsonPath('data.target_release_id', $releaseB->getKey());

    $newId = (string) $response->json('data.id');
    $job = rb028Consume($newId, $organization);

    rb028CompleteRollbackJob($this, $job, $newId, $organization, 'green');

    $newRelease = Release::query()->where('deployment_id', $newId)->firstOrFail();

    expect($newRelease->status)->toBe(ReleaseStatus::Active)
        ->and($newRelease->slot)->toBe(ReleaseSlot::Green)
        ->and($newRelease->image_digest)->toBe($b->image_digest)
        ->and(Release::query()->whereKey($releaseB->getKey())->firstOrFail()->status)->toBe(ReleaseStatus::Inactive)
        ->and(Release::query()->where('environment_id', $staging->getKey())->where('status', ReleaseStatus::Active->value)->count())->toBe(1)
        ->and(Deployment::query()->findOrFail($newId)->status)->toBe(DeploymentStatus::Succeeded);
});

it('rejects rollback while another deployment is running in the environment with 409', function (): void {
    [$owner, $organization, $application, $staging] = rb028Context();
    [, $b] = rb028History($organization, $application, $staging);

    rb028Deployment($organization, $application, $staging, 'c', [
        'status' => DeploymentStatus::Building,
    ]);

    $this->actingAs($owner)
        ->postJson(route('deployments.rollback', ['deployment' => $b->getKey()]), [])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'DEPLOYMENT_ALREADY_RUNNING');
});

it('allows rollback from a failed source deployment with no own release to the current active release', function (): void {
    [$owner, $organization, $application, $staging] = rb028Context();
    $developer = rb028Member($organization, MemberRole::Developer);

    $current = rb028Deployment($organization, $application, $staging, 'c');
    $releaseCurrent = rb028Release($organization, $staging, $current, ReleaseSlot::Green, ReleaseStatus::Active, CarbonImmutable::now()->subDay());

    $failed = rb028Deployment($organization, $application, $staging, 'f', [
        'status' => DeploymentStatus::Failed,
        'failure_code' => 'BUILD_FAILED',
        'image_uri' => null,
        'image_digest' => null,
    ]);

    $this->actingAs($developer)
        ->get(route('deployments.show', ['deployment' => $failed->getKey()]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Deployments/Show')
            ->where('can.rollback', true)
            ->etc());

    $response = $this->actingAs($developer)
        ->postJson(route('deployments.rollback', ['deployment' => $failed->getKey()]), [])
        ->assertStatus(202)
        ->assertJsonPath('data.rollback_of_deployment_id', $current->getKey())
        ->assertJsonPath('data.target_release_id', $releaseCurrent->getKey());

    useTenant($organization);

    $created = Deployment::query()->findOrFail((string) $response->json('data.id'));

    expect($created->trigger_type)->toBe(DeploymentTrigger::Rollback)
        ->and($created->commit_sha)->toBe($current->commit_sha)
        ->and($created->image_digest)->toBe($current->image_digest);
});

it('replays a rollback create with the same idempotency key and target, and rejects the same key with a different target release', function (): void {
    // The endpoint sends no Idempotency-Key by design; replay is an
    // action-level contract exercised here directly.
    [$owner, $organization, $application, $staging] = rb028Context();
    [$a, $b, $releaseA, $releaseB] = rb028History($organization, $application, $staging);
    $action = app(CreateDeployment::class);

    $data = rb028Data($organization, $application, $staging, [
        'sourceDeploymentId' => $b->getKey(),
        'targetReleaseId' => $releaseA->getKey(),
        'idempotencyKey' => 'rb028-replay-1',
    ]);

    $first = $action->execute($data);
    $second = $action->execute($data);

    expect($first->replayed)->toBeFalse()
        ->and($first->targetReleaseId)->toBe($releaseA->getKey())
        ->and($second->replayed)->toBeTrue()
        ->and($second->deployment->id)->toBe($first->deployment->id)
        ->and($second->targetReleaseId)->toBe($releaseA->getKey())
        ->and(DB::table('outbox_messages')->where('aggregate_id', $first->deployment->id)->count())->toBe(1);

    useTenant($organization);

    expect(Deployment::query()->where('trigger_type', DeploymentTrigger::Rollback->value)->count())->toBe(1);

    expect(fn () => $action->execute(rb028Data($organization, $application, $staging, [
        'sourceDeploymentId' => $b->getKey(),
        'targetReleaseId' => $releaseB->getKey(),
        'idempotencyKey' => 'rb028-replay-1',
    ])))->toThrow(IdempotencyKeyReused::class);
});

it('replays an unpinned keyed rollback after activation changes the default target (DF-030)', function (): void {
    // Default-target resolution at replay time would pick the
    // rollback's own (newest) release after activation and break
    // replay identity; the stored target must be used instead.
    [$owner, $organization, $application, $staging] = rb028Context();
    [$a, $b, $releaseA, $releaseB] = rb028History($organization, $application, $staging);
    $action = app(CreateDeployment::class);

    $data = rb028Data($organization, $application, $staging, [
        'sourceDeploymentId' => $b->getKey(),
        'idempotencyKey' => 'rb028-unpinned-1',
    ]);

    $first = $action->execute($data);

    expect($first->replayed)->toBeFalse()
        ->and($first->targetReleaseId)->toBe($releaseA->getKey());

    // Simulate activation: the rollback deployment now owns the most
    // recent release. Status is irrelevant to default resolution
    // (it orders by activated_at); Inactive avoids the
    // one-active-release-per-environment partial unique.
    rb028Release($organization, $staging, $first->deployment, ReleaseSlot::Green, ReleaseStatus::Inactive, CarbonImmutable::now());

    $second = $action->execute($data);

    expect($second->replayed)->toBeTrue()
        ->and($second->deployment->id)->toBe($first->deployment->id)
        ->and($second->targetReleaseId)->toBe($releaseA->getKey());

    useTenant($organization);

    expect(Deployment::query()->where('trigger_type', DeploymentTrigger::Rollback->value)->count())->toBe(1);
});

it('derives ROLLBACK_FAILED for a failed rollback job while preserving step evidence (FT-17)', function (): void {
    [$owner, $organization, $application, $staging] = rb028Context();
    [$a, $b, $releaseA, $releaseB] = rb028History($organization, $application, $staging);

    $response = $this->actingAs($owner)
        ->postJson(route('deployments.rollback', ['deployment' => $b->getKey()]), [
            'release_id' => $releaseA->getKey(),
        ])
        ->assertStatus(202);

    $newId = (string) $response->json('data.id');
    $job = rb028Consume($newId, $organization);

    $worker = Worker::factory()->create();
    WorkerCredential::factory()->create(['worker_id' => $worker->id]);

    DB::table('worker_jobs')->where('id', $job->getKey())->update([
        'worker_id' => $worker->getKey(),
        'status' => WorkerJobStatus::Running->value,
        'attempts' => 1,
        'lease_token' => (string) Str::uuid(),
        'lease_expires_at' => CarbonImmutable::now()->addMinutes(5),
    ]);

    $job->refresh();

    workerSignedCall($this, 'POST', '/internal/jobs/'.$job->getKey().'/fail', (string) json_encode([
        'lease_token' => $job->lease_token,
        'code' => 'HEALTH_CHECK_FAILED',
        'message' => 'Health endpoint returned 500.',
        'step' => 'health_check',
        'retriable' => false,
    ]), $worker->getKey(), WorkerCredentialFactory::FAKE_SECRET, timestamp: (string) CarbonImmutable::now()->getTimestamp())
        ->assertNoContent();

    app(TenantContext::class)->for($organization->getKey());

    $fresh = Deployment::query()->findOrFail($newId);
    $freshJob = $job->fresh();

    expect($fresh->status)->toBe(DeploymentStatus::Failed)
        ->and($fresh->failure_code)->toBe('ROLLBACK_FAILED')
        ->and($fresh->failure_reason)->toStartWith('Rollback failed at health_check (HEALTH_CHECK_FAILED):')
        ->and($freshJob->status)->toBe(WorkerJobStatus::Failed)
        ->and($freshJob->last_error_code)->toBe('HEALTH_CHECK_FAILED')
        ->and(DB::table('deployment_steps')->where('deployment_id', $newId)->where('name', 'health_check')->value('error_code'))->toBe('HEALTH_CHECK_FAILED')
        ->and(Release::query()->whereKey($releaseB->getKey())->firstOrFail()->status)->toBe(ReleaseStatus::Active)
        ->and(Release::query()->whereKey($releaseA->getKey())->firstOrFail()->status)->toBe(ReleaseStatus::Inactive);
});

it('derives ROLLBACK_FAILED when an exhausted rollback job is reaped', function (): void {
    [$owner, $organization, $application, $staging] = rb028Context();
    [$a, $b] = rb028History($organization, $application, $staging);
    [$worker] = workerWithCredential(['type' => WorkerType::Deploy]);

    useTenant($organization);
    $rollback = rb028Deployment($organization, $application, $staging, '9', [
        'trigger_type' => DeploymentTrigger::Rollback,
        'rollback_of_deployment_id' => $a->getKey(),
        'status' => DeploymentStatus::Deploying,
        'image_uri' => $a->image_uri,
        'image_digest' => $a->image_digest,
    ]);

    $job = WorkerJob::factory()->leasedBy($worker)->expiredLease()->create([
        'organization_id' => $organization->getKey(),
        'deployment_id' => $rollback->getKey(),
        'job_type' => WorkerJobType::Rollback,
        'attempts' => 2,
        'max_attempts' => 2,
    ]);

    expect(app(ReapExpiredLeases::class)->execute())->toBe(1);

    expect($job->fresh()->status)->toBe(WorkerJobStatus::Failed)
        ->and($job->fresh()->last_error_code)->toBe('WORKER_LOST')
        ->and($rollback->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($rollback->fresh()->failure_code)->toBe('ROLLBACK_FAILED');
});
