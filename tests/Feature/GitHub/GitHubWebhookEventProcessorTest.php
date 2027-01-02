<?php

declare(strict_types=1);

use App\Domain\GitHub\Actions\GitHubWebhookEventProcessor;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Infrastructure\GitHub\GitHubAppClient;
use App\Infrastructure\GitHub\GitHubAppClientAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakeGitHubAppClient;

uses(RefreshDatabase::class);

/**
 * @return array{organization: Organization, installation: GitHubInstallation, repository: Repository}
 */
function githubWebhookRepoContext(int $installationExternalId = 4242, int $repositoryExternalId = 9001): array
{
    $owner = User::factory()->create();
    $organization = Organization::factory()->ownedBy($owner)->create();
    useTenant($organization);

    $installation = GitHubInstallation::query()->create([
        'organization_id' => $organization->getKey(),
        'installation_id' => $installationExternalId,
        'account_login' => 'acme',
        'account_type' => 'Organization',
        'status' => 'active',
    ]);

    $repository = Repository::query()->create([
        'organization_id' => $organization->getKey(),
        'github_installation_id' => $installation->getKey(),
        'external_id' => $repositoryExternalId,
        'full_name' => 'acme/api',
        'default_branch' => 'main',
        'is_private' => true,
        'is_archived' => false,
    ]);

    return ['organization' => $organization, 'installation' => $installation, 'repository' => $repository];
}

/**
 * @param  array<string, mixed>  $payload
 */
function processGithubEvent(
    string $eventType,
    array $payload,
    ?int $installationExternalId = 4242,
    ?int $repositoryExternalId = 9001,
): string {
    $eventId = (string) Str::uuid7();

    DB::table('github_webhook_events')->insert([
        'id' => $eventId,
        'delivery_id' => (string) Str::uuid7(),
        'event_type' => $eventType,
        'action' => isset($payload['action']) && is_string($payload['action']) ? $payload['action'] : null,
        'organization_id' => null,
        'installation_external_id' => $installationExternalId,
        'repository_external_id' => $repositoryExternalId,
        'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        'payload_sha256' => str_repeat('a', 64),
        'status' => 'received',
        'received_at' => Carbon::now(),
    ]);

    app(GitHubWebhookEventProcessor::class)->process($eventId);

    return $eventId;
}

function webhookEventStatus(string $eventId): string
{
    return (string) DB::table('github_webhook_events')->where('id', $eventId)->value('status');
}

it('processes push only when active installation id + repository id match and commit sha is usable', function (): void {
    githubWebhookRepoContext();

    $eventId = processGithubEvent('push', [
        'ref' => 'refs/heads/main',
        'after' => str_repeat('a', 40),
        'repository' => [
            'id' => 9001,
            'full_name' => 'renamed/api',
            'default_branch' => 'trunk',
            'private' => true,
            'archived' => false,
        ],
        'installation' => ['id' => 4242],
    ]);

    $repo = Repository::query()->where('external_id', 9001)->firstOrFail();

    expect(webhookEventStatus($eventId))->toBe('processed')
        ->and(DB::table('github_webhook_events')->where('id', $eventId)->value('organization_id'))->not->toBeNull()
        ->and($repo->full_name)->toBe('renamed/api')
        ->and($repo->default_branch)->toBe('trunk');
});

it('marks push for wrong installation repo id event payload mismatch malformed commit or repo as ignored SEC-07', function (): void {
    githubWebhookRepoContext();

    $wrongInstallation = processGithubEvent('push', [
        'ref' => 'refs/heads/main',
        'after' => str_repeat('a', 40),
        'repository' => ['id' => 9001],
        'installation' => ['id' => 9999],
    ], 9999, 9001);

    $wrongRepo = processGithubEvent('push', [
        'ref' => 'refs/heads/main',
        'after' => str_repeat('a', 40),
        'repository' => ['id' => 9002],
        'installation' => ['id' => 4242],
    ], 4242, 9002);

    $mismatch = processGithubEvent('push', [
        'ref' => 'refs/heads/main',
        'after' => str_repeat('a', 40),
        'repository' => ['id' => 9002],
        'installation' => ['id' => 4242],
    ], 4242, 9001);

    $nameOnly = processGithubEvent('push', [
        'ref' => 'refs/heads/main',
        'after' => str_repeat('a', 40),
        'repository' => ['full_name' => 'acme/api'],
        'installation' => ['id' => 4242],
    ], 4242, null);

    $badSha = processGithubEvent('push', [
        'ref' => 'refs/heads/main',
        'after' => 'not-a-commit-sha',
        'repository' => ['id' => 9001],
        'installation' => ['id' => 4242],
    ], 4242, 9001);

    expect(webhookEventStatus($wrongInstallation))->toBe('ignored')
        ->and(webhookEventStatus($wrongRepo))->toBe('ignored')
        ->and(webhookEventStatus($mismatch))->toBe('ignored')
        ->and(webhookEventStatus($nameOnly))->toBe('ignored')
        ->and(webhookEventStatus($badSha))->toBe('ignored');
});

it('blocks active access when installation is revoked suspended repo archived or repo unavailable', function (): void {
    ['installation' => $installation, 'repository' => $repository] = githubWebhookRepoContext();

    $installation->forceFill(['status' => 'revoked', 'revoked_at' => Carbon::now()])->save();
    expect(app(GitHubAppClientAdapter::class)->isRepositoryInstalled(4242, 9001))->toBeFalse();

    $revokedEvent = processGithubEvent('push', [
        'ref' => 'refs/heads/main',
        'after' => str_repeat('a', 40),
        'repository' => ['id' => 9001],
        'installation' => ['id' => 4242],
    ]);

    expect(webhookEventStatus($revokedEvent))->toBe('ignored');

    $installation->forceFill(['status' => 'active', 'revoked_at' => null])->save();
    $repository->forceFill(['is_archived' => true])->save();

    expect(app(GitHubAppClientAdapter::class)->isRepositoryInstalled(4242, 9001))->toBeFalse();

    $repository->forceFill(['is_archived' => false])->save();
    expect(app(GitHubAppClientAdapter::class)->isRepositoryInstalled(4242, 9001))->toBeTrue();

    $installation->forceFill(['status' => 'suspended', 'suspended_at' => Carbon::now()])->save();
    expect(app(GitHubAppClientAdapter::class)->isRepositoryInstalled(4242, 9001))->toBeFalse();
});

it('processes repository renamed archived unarchived transferred + metadata with id matching not name', function (): void {
    ['repository' => $repository] = githubWebhookRepoContext();

    $renamed = processGithubEvent('repository', [
        'action' => 'renamed',
        'repository' => ['id' => 9001, 'full_name' => 'acme/renamed', 'name' => 'not-trusted-name'],
        'installation' => ['id' => 4242],
    ]);

    expect(webhookEventStatus($renamed))->toBe('processed')
        ->and($repository->fresh()?->full_name)->toBe('acme/renamed');

    $archived = processGithubEvent('repository', [
        'action' => 'archived',
        'repository' => ['id' => 9001, 'full_name' => 'acme/renamed', 'archived' => true],
        'installation' => ['id' => 4242],
    ]);
    expect(webhookEventStatus($archived))->toBe('processed')
        ->and($repository->fresh()?->is_archived)->toBeTrue();

    $unarchived = processGithubEvent('repository', [
        'action' => 'unarchived',
        'repository' => ['id' => 9001, 'full_name' => 'acme/renamed', 'archived' => false],
        'installation' => ['id' => 4242],
    ]);
    expect(webhookEventStatus($unarchived))->toBe('processed')
        ->and($repository->fresh()?->is_archived)->toBeFalse();

    $transferred = processGithubEvent('repository', [
        'action' => 'transferred',
        'repository' => ['id' => 9001, 'full_name' => 'new-org/api'],
        'installation' => ['id' => 4242],
    ]);
    expect(webhookEventStatus($transferred))->toBe('processed')
        ->and($repository->fresh()?->full_name)->toBe('new-org/api');

    $wrongRepoName = processGithubEvent('repository', [
        'action' => 'renamed',
        'repository' => ['id' => 9002, 'full_name' => 'acme/api'], // full_name matching name must not rescue wrong id
        'installation' => ['id' => 4242],
    ], 4242, 9002);

    expect(webhookEventStatus($wrongRepoName))->toBe('ignored');
});

it('handles installation created suspended unsuspended revoked + cached token repo cache invalidation', function (): void {
    ['installation' => $installation] = githubWebhookRepoContext();

    app()->instance(GitHubAppClient::class, new FakeGitHubAppClient);

    Cache::put('github_installation_token_4242', 'cached-token', 300);
    Cache::put('github_installation_4242_repositories', [['id' => 1]], 300);

    $suspended = processGithubEvent('installation', [
        'action' => 'suspended',
        'installation' => ['id' => 4242],
    ], 4242, null);

    expect(webhookEventStatus($suspended))->toBe('processed')
        ->and($installation->fresh()?->status)->toBe('suspended')
        ->and($installation->fresh()?->suspended_at)->not->toBeNull()
        ->and(Cache::has('github_installation_token_4242'))->toBeFalse()
        ->and(Cache::has('github_installation_4242_repositories'))->toBeFalse();

    $unsuspended = processGithubEvent('installation', [
        'action' => 'unsuspended',
        'installation' => ['id' => 4242],
    ], 4242, null);

    expect(webhookEventStatus($unsuspended))->toBe('processed')
        ->and($installation->fresh()?->status)->toBe('active')
        ->and($installation->fresh()?->suspended_at)->toBeNull();

    Cache::put('github_installation_token_4242', 'cached-token', 300);
    $deleted = processGithubEvent('installation', [
        'action' => 'deleted',
        'installation' => ['id' => 4242],
    ], 4242, null);

    expect(webhookEventStatus($deleted))->toBe('processed')
        ->and($installation->fresh()?->status)->toBe('revoked')
        ->and($installation->fresh()?->revoked_at)->not->toBeNull()
        ->and(Cache::has('github_installation_token_4242'))->toBeFalse();

    $created = processGithubEvent('installation', [
        'action' => 'created',
        'installation' => ['id' => 4242],
    ], 4242, null);

    expect(webhookEventStatus($created))->toBe('processed')
        ->and($installation->fresh()?->status)->toBe('active')
        ->and($installation->fresh()?->revoked_at)->toBeNull()
        ->and($installation->fresh()?->suspended_at)->toBeNull();
});

it('handles installation repositories added + removed by numeric repository id', function (): void {
    ['installation' => $installation] = githubWebhookRepoContext();

    $fake = (new FakeGitHubAppClient)->withRepositories(4242, [
        [
            'external_id' => 9001,
            'full_name' => 'acme/api',
            'default_branch' => 'main',
            'is_private' => true,
            'is_archived' => false,
        ],
        [
            'external_id' => 9002,
            'full_name' => 'acme/web',
            'default_branch' => 'main',
            'is_private' => true,
            'is_archived' => false,
        ],
    ]);
    app()->instance(GitHubAppClient::class, $fake);

    $added = processGithubEvent('installation_repositories', [
        'action' => 'added',
        'installation' => ['id' => 4242],
        'repositories_added' => [['id' => 9002, 'full_name' => 'totally-different-name']],
    ], 4242, null);

    expect(webhookEventStatus($added))->toBe('processed')
        ->and(Repository::query()->where('external_id', 9002)->exists())->toBeTrue()
        ->and(Repository::query()->where('full_name', 'acme/web')->exists())->toBeTrue();

    $removed = processGithubEvent('installation_repositories', [
        'action' => 'removed',
        'installation' => ['id' => 4242],
        'repositories_removed' => [['id' => 9002, 'full_name' => 'acme/api']], // name doesn't rescue wrong id
    ], 4242, null);

    expect(webhookEventStatus($removed))->toBe('processed')
        ->and(Repository::query()->where('external_id', 9002)->exists())->toBeFalse()
        ->and(Repository::query()->where('external_id', 9001)->exists())->toBeTrue()
        ->and($installation->fresh())->not->toBeNull();
});
