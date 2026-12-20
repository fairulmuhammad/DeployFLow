<?php

declare(strict_types=1);

use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Identity\Models\User;
use App\Domain\Notifications\Actions\NotifyDeploymentFailed;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Workers\Actions\ReapExpiredLeases;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerCredential;
use App\Domain\Workers\Models\WorkerJob;
use App\Infrastructure\Registry\FakeRegistryGateway;
use App\Infrastructure\Registry\RegistryGateway;
use Carbon\CarbonImmutable;
use Database\Factories\WorkerCredentialFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * Add a second member (viewer — notification recipients are every
 * member regardless of role) to the organization a factory-built job
 * already carries its owner member for. Returns the new member.
 */
function notificationTestAddSecondMember(Organization $organization): User
{
    $user = User::factory()->create();

    useTenant($organization);
    $organization->members()->create([
        'user_id' => $user->getKey(),
        'role' => 'viewer',
    ]);

    return $user;
}

/**
 * @return Collection<int, Notification>
 */
function notificationTestRowsForOrganization(Organization $organization): Collection
{
    useTenant($organization);

    return Notification::query()
        ->where('organization_id', $organization->getKey())
        ->orderBy('user_id')
        ->get();
}

/**
 * Self-contained worker/fail/complete plumbing (mirrors the helpers in
 * JobFailureTest/JobCompleteTest under this file's own prefix so this
 * file also runs standalone).
 *
 * @return array{0: Worker, 1: string}
 */
function notificationTestWorkerWithCredential(): array
{
    $worker = Worker::factory()->create();
    WorkerCredential::factory()->create(['worker_id' => $worker->getKey()]);

    return [$worker, WorkerCredentialFactory::FAKE_SECRET];
}

function notificationTestStartedJob(TestCase $test, Worker $worker, string $secret): WorkerJob
{
    $job = WorkerJob::factory()->leasedBy($worker)->create();

    workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/'.$job->getKey().'/start',
        (string) json_encode(['lease_token' => $job->lease_token]),
        $worker->getKey(),
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    )->assertNoContent();

    return $job;
}

function notificationTestDeployment(WorkerJob $job): Deployment
{
    useTenant(Organization::query()->findOrFail($job->organization_id));

    return Deployment::query()->findOrFail($job->deployment_id);
}

/**
 * @param  array<string, mixed>  $payload
 */
function notificationTestPostFail(TestCase $test, Worker $worker, string $secret, string $jobId, array $payload): TestResponse
{
    return workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/'.$jobId.'/fail',
        (string) json_encode($payload),
        $worker->getKey(),
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    );
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function notificationTestFailPayload(WorkerJob $job, array $overrides = []): array
{
    return array_merge([
        'lease_token' => $job->lease_token,
        'code' => 'BUILD_FAILED',
        'message' => 'Build process exited with code 1.',
        'step' => 'build',
        'retriable' => false,
    ], $overrides);
}

function notificationTestBindFake(): FakeRegistryGateway
{
    config(['deployflow.registry.allowed_hosts' => ['registry.local:5000', 'ghcr.io']]);

    $fake = new FakeRegistryGateway;
    app()->instance(RegistryGateway::class, $fake);

    return $fake;
}

function notificationTestDigest(string $char = 'a'): string
{
    return 'sha256:'.str_repeat($char, 64);
}

function notificationTestImageUri(string $digest): string
{
    return 'registry.local:5000/acme/api@'.$digest;
}

function notificationTestReportStep(TestCase $test, WorkerJob $job, Worker $worker, string $secret, string $step, string $status): void
{
    workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/'.$job->getKey().'/step',
        (string) json_encode([
            'lease_token' => $job->lease_token,
            'step' => $step,
            'status' => $status,
            'attempt' => $job->attempts,
        ]),
        $worker->getKey(),
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    )->assertNoContent();
}

function notificationTestReadyCompleteJob(TestCase $test, Worker $worker, string $secret): WorkerJob
{
    $job = notificationTestStartedJob($test, $worker, $secret);

    notificationTestReportStep($test, $job, $worker, $secret, 'clone', 'succeeded');
    notificationTestReportStep($test, $job, $worker, $secret, 'build', 'running');
    notificationTestReportStep($test, $job, $worker, $secret, 'build', 'succeeded');
    notificationTestReportStep($test, $job, $worker, $secret, 'push', 'running');
    notificationTestReportStep($test, $job, $worker, $secret, 'push', 'succeeded');

    return $job;
}

/**
 * @return array<string, mixed>
 */
function notificationTestCompletePayload(WorkerJob $job): array
{
    $digest = notificationTestDigest('a');

    return [
        'lease_token' => $job->lease_token,
        'image_uri' => notificationTestImageUri($digest),
        'image_digest' => $digest,
        'steps' => [
            ['name' => 'clone', 'status' => 'succeeded'],
            ['name' => 'build', 'status' => 'succeeded'],
            ['name' => 'push', 'status' => 'succeeded'],
        ],
    ];
}

/**
 * @param  array<string, mixed>  $payload
 */
function notificationTestPostComplete(TestCase $test, Worker $worker, string $secret, string $jobId, array $payload): TestResponse
{
    return workerSignedCall(
        $test,
        'POST',
        '/internal/jobs/'.$jobId.'/complete',
        (string) json_encode($payload),
        $worker->getKey(),
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    );
}

it('notifies every organization member exactly once when FailJob fails a deployment (DF-029)', function (): void {
    [$worker, $secret] = notificationTestWorkerWithCredential();
    $job = notificationTestStartedJob($this, $worker, $secret);

    $organization = Organization::query()->findOrFail($job->organization_id);
    $secondMember = notificationTestAddSecondMember($organization);

    notificationTestPostFail($this, $worker, $secret, $job->getKey(), notificationTestFailPayload($job))->assertNoContent();

    $deployment = notificationTestDeployment($job);
    $rows = notificationTestRowsForOrganization($organization);

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($rows)->toHaveCount(2)
        ->and($rows->pluck('user_id')->all())->toEqualCanonicalizing([
            $organization->owner_id,
            $secondMember->getKey(),
        ]);

    foreach ($rows as $row) {
        expect($row->type)->toBe('deployment.failed')
            ->and($row->organization_id)->toBe($organization->getKey())
            ->and($row->read_at)->toBeNull()
            ->and($row->data)->toMatchArray([
                'deployment_id' => $job->deployment_id,
                'environment_id' => $deployment->environment_id,
                'application_id' => $deployment->application_id,
                'status' => 'failed',
                'failure_code' => 'BUILD_FAILED',
            ])->and($row->data)->toHaveCount(5);
    }

    // Payload carries ids/codes only: no failure_reason, message, or secrets.
    $encoded = (string) json_encode($rows->pluck('data')->all());

    expect($encoded)->not->toContain('failure_reason')
        ->and($encoded)->not->toContain('Build process exited with code 1.');
});

it('deduplicates notifications per (user, type, deployment) when the funnel runs twice', function (): void {
    $deployment = Deployment::factory()->create([
        'status' => DeploymentStatus::Failed,
        'failure_code' => 'BUILD_FAILED',
        'failure_reason' => 'Some human readable reason with a secret-looking value.',
    ]);

    // The factory-created organization has exactly its owner as a member.
    $funnel = app(NotifyDeploymentFailed::class);

    DB::transaction(static function () use ($funnel, $deployment): void {
        $funnel->execute($deployment);
        $funnel->execute($deployment);
    });

    $rows = DB::table('notifications')->where('organization_id', $deployment->organization_id)->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->user_id)->toBe(
            Organization::query()->findOrFail($deployment->organization_id)->owner_id,
        );

    $data = json_decode((string) $rows->first()->data, true);

    expect($data)->toMatchArray([
        'deployment_id' => $deployment->id,
        'environment_id' => $deployment->environment_id,
        'application_id' => $deployment->application_id,
        'status' => 'failed',
        'failure_code' => 'BUILD_FAILED',
    ])->and($data)->toHaveCount(5)
        ->and(json_encode($data))->not->toContain('secret-looking');
});

it('does not notify when a requested cancellation completes through FailJob', function (): void {
    [$worker, $secret] = notificationTestWorkerWithCredential();
    $job = notificationTestStartedJob($this, $worker, $secret);

    $organization = Organization::query()->findOrFail($job->organization_id);
    notificationTestAddSecondMember($organization);

    $deployment = notificationTestDeployment($job);
    DB::table('deployments')->where('id', $deployment->id)->update([
        'cancellation_requested_at' => CarbonImmutable::now(),
    ]);

    notificationTestPostFail($this, $worker, $secret, $job->getKey(), notificationTestFailPayload($job, [
        'code' => 'CANCELLED',
        'message' => 'Deployment cancelled by user.',
        'step' => 'clone',
    ]))->assertNoContent();

    expect(notificationTestDeployment($job)->status)->toBe(DeploymentStatus::Cancelled)
        ->and(DB::table('notifications')->where('organization_id', $organization->getKey())->count())->toBe(0);
});

it('notifies every member when the reaper exhausts a lease (DF-029)', function (): void {
    [$worker] = notificationTestWorkerWithCredential();

    $job = WorkerJob::factory()->leasedBy($worker)->expiredLease()->create([
        'attempts' => 3,
        'max_attempts' => 3,
    ]);

    $organization = Organization::query()->findOrFail($job->organization_id);
    $secondMember = notificationTestAddSecondMember($organization);

    expect(app(ReapExpiredLeases::class)->execute())->toBe(1);

    $rows = notificationTestRowsForOrganization($organization);

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('user_id')->all())->toEqualCanonicalizing([
            $organization->owner_id,
            $secondMember->getKey(),
        ]);

    foreach ($rows as $row) {
        expect($row->data['failure_code'])->toBe('WORKER_LOST')
            ->and($row->data['deployment_id'])->toBe($job->deployment_id);
    }
});

it('notifies every member when CompleteJob verification fails with DIGEST_MISMATCH (DF-029)', function (): void {
    $fake = notificationTestBindFake();
    [$worker, $secret] = notificationTestWorkerWithCredential();
    $job = notificationTestReadyCompleteJob($this, $worker, $secret);

    $organization = Organization::query()->findOrFail($job->organization_id);
    $secondMember = notificationTestAddSecondMember($organization);

    $fake->setDigest(notificationTestImageUri(notificationTestDigest('a')), notificationTestDigest('b'));

    notificationTestPostComplete($this, $worker, $secret, $job->getKey(), notificationTestCompletePayload($job))->assertNoContent();

    expect(notificationTestDeployment($job)->failure_code)->toBe('DIGEST_MISMATCH');

    $rows = notificationTestRowsForOrganization($organization);

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('user_id')->all())->toEqualCanonicalizing([
            $organization->owner_id,
            $secondMember->getKey(),
        ]);

    foreach ($rows as $row) {
        expect($row->type)->toBe('deployment.failed')
            ->and($row->data['failure_code'])->toBe('DIGEST_MISMATCH')
            ->and($row->data['deployment_id'])->toBe($job->deployment_id);
    }
});

it('isolates a per-user delivery failure: others notified, deployment still failed, warning without secrets (DF-029)', function (): void {
    // Deterministic failure injection: a `creating` listener throws for
    // one specific user. The funnel's per-user savepoint must roll back
    // only that user's insert, log a warning carrying ids + exception
    // class only (never message/content), and let the FailJob failure
    // transaction commit for everyone else.
    [$worker, $secret] = notificationTestWorkerWithCredential();
    $job = notificationTestStartedJob($this, $worker, $secret);

    $organization = Organization::query()->findOrFail($job->organization_id);
    $secondMember = notificationTestAddSecondMember($organization);
    $marker = 'delivery-marker-must-never-be-logged';

    Notification::creating(static function (Notification $notification) use ($secondMember, $marker): void {
        if ($notification->user_id === $secondMember->getKey()) {
            throw new RuntimeException($marker);
        }
    });

    $logged = [];
    Log::listen(static function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.(string) json_encode($event->context);
    });

    notificationTestPostFail($this, $worker, $secret, $job->getKey(), notificationTestFailPayload($job))->assertNoContent();

    expect(notificationTestDeployment($job)->status)->toBe(DeploymentStatus::Failed);

    $rows = notificationTestRowsForOrganization($organization);

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->user_id)->toBe($organization->owner_id);

    $records = implode("\n", $logged);

    expect($records)->toContain('notification.delivery_failed')
        ->and($records)->toContain($secondMember->getKey())
        ->and($records)->toContain('RuntimeException')
        ->and($records)->not->toContain($marker)
        ->and($records)->not->toContain('Build process exited with code 1.');
});

it('lists only the authenticated user\'s notifications with unreadCount and the shared bell count', function (): void {
    $user = User::factory()->create();
    $organization = Organization::factory()->ownedBy($user)->create();

    $otherUser = User::factory()->create();
    $otherOrganization = Organization::factory()->ownedBy($otherUser)->create();

    $older = Notification::factory()->forUser($user)->create([
        'organization_id' => $organization->getKey(),
        'created_at' => now()->subMinutes(2),
    ]);
    $newer = Notification::factory()->forUser($user)->read()->create([
        'organization_id' => $organization->getKey(),
        'created_at' => now()->subMinute(),
    ]);
    // Another tenant's row for another user must never leak into this inbox.
    Notification::factory()->forUser($otherUser)->create([
        'organization_id' => $otherOrganization->getKey(),
    ]);

    $this->actingAs($user)
        ->get('/notifications')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Notifications/Index')
            ->where('notificationUnreadCount', 1)
            ->where('unreadCount', 1)
            ->where('notifications.total', 2)
            ->where('notifications.per_page', 20)
            ->where('notifications.current_page', 1)
            ->where('notifications.last_page', 1)
            ->has('notifications.data', 2)
            ->where('notifications.data.0.id', $newer->getKey())
            ->where('notifications.data.0.type', 'deployment.failed')
            ->where('notifications.data.0.read_at', $newer->read_at?->toIso8601String())
            ->where('notifications.data.0.data.deployment_id', $newer->data['deployment_id'])
            ->where('notifications.data.0.data.failure_code', 'BUILD_FAILED')
            ->where('notifications.data.1.id', $older->getKey())
            ->where('notifications.data.1.read_at', null)
            ->etc());

    // Cross-tenant: the other user sees exactly their own single row.
    $this->actingAs($otherUser)
        ->get('/notifications')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Notifications/Index')
            ->where('notificationUnreadCount', 1)
            ->where('notifications.total', 1)
            ->etc());
});

it('marks a notification read idempotently and 404s for another user\'s row', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    $user = User::factory()->create();
    $organization = Organization::factory()->ownedBy($user)->create();
    $notification = Notification::factory()->forUser($user)->create([
        'organization_id' => $organization->getKey(),
    ]);

    $otherUser = User::factory()->create();
    $otherOrganization = Organization::factory()->ownedBy($otherUser)->create();
    $otherNotification = Notification::factory()->forUser($otherUser)->create([
        'organization_id' => $otherOrganization->getKey(),
    ]);

    $this->actingAs($user)
        ->from('/notifications')
        ->post('/notifications/'.$notification->getKey().'/read')
        ->assertStatus(302);

    $readAt = DB::table('notifications')->where('id', $notification->getKey())->value('read_at');

    expect($readAt)->not->toBeNull();

    // Second mark is a no-op: read_at is unchanged.
    $this->travel(60)->seconds();

    $this->actingAs($user)
        ->from('/notifications')
        ->post('/notifications/'.$notification->getKey().'/read')
        ->assertStatus(302);

    expect(DB::table('notifications')->where('id', $notification->getKey())->value('read_at'))->toBe($readAt);

    // Another user's (other tenant's) row is indistinguishable from missing.
    $this->actingAs($user)
        ->post('/notifications/'.$otherNotification->getKey().'/read')
        ->assertNotFound();

    expect(DB::table('notifications')->where('id', $otherNotification->getKey())->value('read_at'))->toBeNull();
});

it('marks all of the user\'s unread notifications read without touching other users', function (): void {
    $user = User::factory()->create();
    $organization = Organization::factory()->ownedBy($user)->create();

    Notification::factory()->forUser($user)->create(['organization_id' => $organization->getKey()]);
    Notification::factory()->forUser($user)->create(['organization_id' => $organization->getKey()]);
    Notification::factory()->forUser($user)->read()->create(['organization_id' => $organization->getKey()]);

    $otherUser = User::factory()->create();
    $otherOrganization = Organization::factory()->ownedBy($otherUser)->create();
    $otherNotification = Notification::factory()->forUser($otherUser)->create([
        'organization_id' => $otherOrganization->getKey(),
    ]);

    $this->actingAs($user)
        ->from('/notifications')
        ->post('/notifications/read-all')
        ->assertStatus(302);

    expect(DB::table('notifications')->where('user_id', $user->getKey())->whereNull('read_at')->count())->toBe(0)
        ->and(DB::table('notifications')->where('user_id', $user->getKey())->count())->toBe(3)
        ->and(DB::table('notifications')->where('id', $otherNotification->getKey())->value('read_at'))->toBeNull();

    $this->actingAs($user)
        ->get('/notifications')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Notifications/Index')
            ->where('notificationUnreadCount', 0)
            ->where('unreadCount', 0)
            ->etc());
});

it('redirects unauthenticated notification requests to login', function (): void {
    $this->get('/notifications')->assertRedirect(route('login'));
    $this->post('/notifications/read-all')->assertRedirect(route('login'));
    $this->post('/notifications/'.(string) Str::uuid().'/read')->assertRedirect(route('login'));
});

it('enforces the dedupe backstop at the database level', function (): void {
    [$worker, $secret] = notificationTestWorkerWithCredential();
    $job = notificationTestStartedJob($this, $worker, $secret);
    $organization = Organization::query()->findOrFail($job->organization_id);
    $userId = $organization->owner_id;
    $data = ['deployment_id' => (string) Str::uuid(), 'failure_code' => 'BUILD_FAILED'];

    app(TenantContext::class)->for($organization->getKey());

    Notification::query()->create([
        'organization_id' => $organization->getKey(),
        'user_id' => $userId,
        'type' => 'deployment.failed',
        'data' => $data,
    ]);

    expect(fn () => Notification::query()->create([
        'organization_id' => $organization->getKey(),
        'user_id' => $userId,
        'type' => 'deployment.failed',
        'data' => $data,
    ]))->toThrow(QueryException::class);
});
