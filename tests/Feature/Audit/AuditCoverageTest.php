<?php

declare(strict_types=1);

use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentTrigger;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Environments\Models\Environment;
use App\Domain\GitHub\Actions\InstallationActions;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * DF-033 audit completion (SECURITY §14): application/environment
 * lifecycle, deployment cancellation, installation suspension, and
 * platform-level login events all write audit rows.
 *
 * @return array{0: User, 1: Organization, 2: Repository, 3: GitHubInstallation}
 */
function df033Context(): array
{
    $user = User::factory()->create();

    $organization = Organization::factory()
        ->ownedBy($user)
        ->slug('acme-audit')
        ->create();

    $installation = GitHubInstallation::query()->create([
        'organization_id' => $organization->getKey(),
        'installation_id' => 9191,
        'account_login' => 'acme-audit',
        'account_type' => 'Organization',
        'status' => 'active',
    ]);

    $repository = Repository::query()->create([
        'organization_id' => $organization->getKey(),
        'github_installation_id' => $installation->getKey(),
        'external_id' => 9401,
        'full_name' => 'acme/audit',
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ]);

    useTenant($organization);

    return [$user, $organization, $repository, $installation];
}

/**
 * @return array<string, mixed>
 */
function df033ApplicationPayload(Repository $repository): array
{
    return [
        'repository_id' => $repository->getKey(),
        'name' => 'Acme API',
        'slug' => 'acme-api',
        'description' => 'Internal API service',
        'framework' => 'Laravel',
        'build_configuration' => [
            'dockerfile_path' => 'Dockerfile',
            'context' => '.',
            'container_port' => 8080,
        ],
        'health_check_path' => '/health',
        'health_check_port' => 8080,
    ];
}

/**
 * @return array<string, mixed>|null
 */
function df033AuditRow(string $action, string $resourceId): ?array
{
    $row = DB::table('audit_logs')
        ->where('action', $action)
        ->where('resource_id', $resourceId)
        ->first();

    return $row === null ? null : (array) $row;
}

it('audits application create/update/archive/restore with the acting user (DF-033)', function (): void {
    [$user, $organization, $repository] = df033Context();

    $this->actingAs($user)->postJson(
        route('applications.store', ['organization' => $organization->slug]),
        df033ApplicationPayload($repository),
    );

    /** @var Application $application */
    $application = Application::query()->firstOrFail();
    $created = df033AuditRow('application.created', (string) $application->getKey());

    expect($created)->not->toBeNull()
        ->and($created['actor_id'])->toBe($user->getKey())
        ->and($created['organization_id'])->toBe($organization->getKey())
        ->and($created['ip_address'])->not->toBeNull();

    $this->actingAs($user)->patchJson(
        route('applications.update', ['application' => $application->getKey()]),
        df033ApplicationPayload($repository),
    );

    expect(df033AuditRow('application.updated', (string) $application->getKey()))->not->toBeNull();

    $this->actingAs($user)->delete(
        route('applications.archive', ['application' => $application->getKey()]),
    );

    $archived = df033AuditRow('application.archived', (string) $application->getKey());

    expect($archived)->not->toBeNull()
        ->and($archived['actor_id'])->toBe($user->getKey());

    // Idempotent repeat archive writes no second row.
    $this->actingAs($user)->delete(
        route('applications.archive', ['application' => $application->getKey()]),
    );

    expect(DB::table('audit_logs')->where('action', 'application.archived')->count())->toBe(1);

    $this->actingAs($user)->post(
        route('applications.restore', ['application' => $application->getKey()]),
    );

    expect(df033AuditRow('application.restored', (string) $application->getKey()))->not->toBeNull();

    // Idempotent repeat restore writes no second row (DF-033 review).
    $this->actingAs($user)->post(
        route('applications.restore', ['application' => $application->getKey()]),
    );

    expect(DB::table('audit_logs')->where('action', 'application.restored')->count())->toBe(1);
});

it('audits environment create/update with the acting user (DF-033)', function (): void {
    [$user, $organization, $repository] = df033Context();

    $this->actingAs($user)->postJson(
        route('applications.store', ['organization' => $organization->slug]),
        df033ApplicationPayload($repository),
    );

    /** @var Application $application */
    $application = Application::query()->firstOrFail();

    $this->actingAs($user)->postJson(
        route('environments.store', ['application' => $application->getKey()]),
        ['name' => 'staging', 'branch' => 'main', 'is_auto_deploy' => false],
    );

    /** @var Environment $environment */
    $environment = Environment::query()->firstOrFail();
    $created = df033AuditRow('environment.created', (string) $environment->getKey());

    expect($created)->not->toBeNull()
        ->and($created['actor_id'])->toBe($user->getKey())
        ->and($created['organization_id'])->toBe($organization->getKey());

    $this->actingAs($user)->patchJson(
        route('environments.update', ['environment' => $environment->getKey()]),
        ['name' => 'staging', 'branch' => 'release', 'is_auto_deploy' => true, 'status' => 'active'],
    );

    $updated = df033AuditRow('environment.updated', (string) $environment->getKey());

    expect($updated)->not->toBeNull()
        ->and($updated['actor_id'])->toBe($user->getKey());
});

it('audits deployment cancellation exactly once (DF-033)', function (): void {
    [$user, $organization, $repository] = df033Context();

    $this->actingAs($user)->postJson(
        route('applications.store', ['organization' => $organization->slug]),
        df033ApplicationPayload($repository),
    );

    /** @var Application $application */
    $application = Application::query()->firstOrFail();

    $this->actingAs($user)->postJson(
        route('environments.store', ['application' => $application->getKey()]),
        ['name' => 'staging', 'branch' => 'main', 'is_auto_deploy' => false],
    );

    /** @var Environment $environment */
    $environment = Environment::query()->firstOrFail();

    $deployment = Deployment::query()->create([
        'organization_id' => $organization->getKey(),
        'application_id' => $application->getKey(),
        'environment_id' => $environment->getKey(),
        'triggered_by' => $user->getKey(),
        'trigger_type' => DeploymentTrigger::Manual,
        'commit_sha' => str_repeat('a', 40),
        'branch' => 'main',
        'status' => DeploymentStatus::Queued,
    ]);

    $this->actingAs($user)->postJson(
        route('deployments.cancel', ['deployment' => $deployment->getKey()]),
    )->assertStatus(202);

    $audit = df033AuditRow('deployment.cancellation_requested', (string) $deployment->getKey());

    expect($audit)->not->toBeNull()
        ->and($audit['actor_id'])->toBe($user->getKey());

    $this->actingAs($user)->postJson(
        route('deployments.cancel', ['deployment' => $deployment->getKey()]),
    )->assertStatus(202);

    expect(DB::table('audit_logs')
        ->where('action', 'deployment.cancellation_requested')
        ->where('resource_id', $deployment->getKey())
        ->count())->toBe(1);
});

it('audits installation suspension exactly once (DF-033)', function (): void {
    [, $organization, , $installation] = df033Context();

    app(InstallationActions::class)->suspend($installation);
    app(InstallationActions::class)->suspend($installation->fresh());

    $audit = df033AuditRow('github_installation.suspended', (string) $installation->getKey());

    expect($audit)->not->toBeNull()
        ->and($audit['organization_id'])->toBe($organization->getKey())
        ->and($installation->fresh()->status)->toBe('suspended')
        ->and(DB::table('audit_logs')->where('action', 'github_installation.suspended')->count())->toBe(1);
});

it('audits a running deployment cancellation request (DF-033)', function (): void {
    [$user, $organization, $repository] = df033Context();

    $this->actingAs($user)->postJson(
        route('applications.store', ['organization' => $organization->slug]),
        df033ApplicationPayload($repository),
    );

    /** @var Application $application */
    $application = Application::query()->firstOrFail();

    $this->actingAs($user)->postJson(
        route('environments.store', ['application' => $application->getKey()]),
        ['name' => 'staging', 'branch' => 'main', 'is_auto_deploy' => false],
    );

    /** @var Environment $environment */
    $environment = Environment::query()->firstOrFail();

    $deployment = Deployment::query()->create([
        'organization_id' => $organization->getKey(),
        'application_id' => $application->getKey(),
        'environment_id' => $environment->getKey(),
        'triggered_by' => $user->getKey(),
        'trigger_type' => DeploymentTrigger::Manual,
        'commit_sha' => str_repeat('b', 40),
        'branch' => 'main',
        'status' => DeploymentStatus::Building,
    ]);

    $this->actingAs($user)->postJson(
        route('deployments.cancel', ['deployment' => $deployment->getKey()]),
    )->assertStatus(202);

    $audit = df033AuditRow('deployment.cancellation_requested', (string) $deployment->getKey());
    $metadata = json_decode((string) ($audit['metadata'] ?? '{}'), true);

    expect($audit)->not->toBeNull()
        ->and($audit['actor_id'])->toBe($user->getKey())
        ->and($metadata['status'] ?? null)->toBe('building');
});

it('audits successful logins at platform level (DF-033)', function (): void {
    $user = User::factory()->create();

    $this->post('/login', ['email' => $user->email, 'password' => 'password']);

    $audit = DB::table('audit_logs')
        ->where('action', 'auth.login_succeeded')
        ->where('actor_id', $user->getKey())
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->organization_id)->toBeNull()
        ->and($audit->actor_type)->toBe('user');
});

it('audits failed logins with an email hash only (DF-033)', function (): void {
    $this->post('/login', ['email' => 'Nobody@Example.test', 'password' => 'not-the-password']);

    $row = DB::table('audit_logs')->where('action', 'auth.login_failed')->first();

    expect($row)->not->toBeNull()
        ->and($row->organization_id)->toBeNull();

    $metadata = json_decode((string) $row->metadata, true);

    expect($metadata['email_hash'] ?? null)->toBe(hash_hmac('sha256', 'nobody@example.test', (string) config('app.key')))
        ->and((string) $row->metadata)->not->toContain('Nobody@Example.test')
        ->and((string) $row->metadata)->not->toContain('not-the-password');
});
