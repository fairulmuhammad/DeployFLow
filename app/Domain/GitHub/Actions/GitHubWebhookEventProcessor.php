<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Actions;

use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Tenancy\TenantContext;
use App\Infrastructure\GitHub\InstallationTokenProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;

/**
 * Process one verified GitHub webhook event. Revalidate installation + repo IDs;
 * never trust repository name / full_name for matching. Wrong installation or
 * repo → `ignored`; revoked/suspended installation blocks access; replay-safe.
 */
final class GitHubWebhookEventProcessor
{
    /** @var array<int, string> */
    private const array SUPPORTED_EVENTS = [
        'push',
        'installation',
        'installation_repositories',
        'repository',
    ];

    private const string PROCESSED = 'processed';

    private const string IGNORED = 'ignored';

    public function __construct(
        private readonly InstallationActions $actions,
        private readonly InstallationTokenProvider $tokens,
    ) {}

    public function process(string $eventId): void
    {
        DB::transaction(function () use ($eventId): void {
            $event = DB::table('github_webhook_events')
                ->where('id', $eventId)
                ->lock('for update')
                ->first();

            if ($event === null) {
                return; // unknown replay; no side effects
            }

            if (in_array((string) $event->status, [self::PROCESSED, self::IGNORED, 'failed'], true)) {
                return; // terminal replay; no second side effects
            }

            if ((string) $event->status !== 'received') {
                return;
            }

            $eventType = (string) $event->event_type;

            if (! in_array($eventType, self::SUPPORTED_EVENTS, true)) {
                $this->markIgnored($eventId); // unknown event; no processing

                return;
            }

            /** @var array<string, mixed> $payload */
            $payload = $this->payloadFor($event->payload);

            $processed = match ($eventType) {
                'push' => $this->processPush($eventId, $payload),
                'repository' => $this->processRepository($eventId, $payload),
                'installation' => $this->processInstallation($eventId, $payload),
                'installation_repositories' => $this->processInstallationRepositories($eventId, $payload),
            };

            if ($processed) {
                $this->markProcessed($eventId);
            } else {
                $this->markIgnored($eventId);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function processPush(string $eventId, array $payload): bool
    {
        $installation = $this->activeInstallation($eventId, $payload);
        if ($installation === null) {
            return false;
        }

        $repositoryExternalId = $this->eventRepositoryExternalId($eventId, $payload);
        if ($repositoryExternalId === null || ! $this->repositoryMatches($installation, $repositoryExternalId)) {
            return false;
        }

        // Commit SHA is read only as immutable input; DF-010 itself creates no
        // deployment. Later deployment triggering must pin a full commit SHA,
        // never a mutable tag. `after` / `head_commit.id`, when present, is not
        // rewritten or inferred from repository name/branch.
        $commitSha = $payload['after'] ?? null;
        if (! is_string($commitSha)) {
            $headCommit = $payload['head_commit'] ?? null;
            $commitSha = is_array($headCommit) && isset($headCommit['id']) && is_string($headCommit['id'])
                ? $headCommit['id']
                : null;
        }

        if (is_string($commitSha) && $commitSha !== '' && preg_match('/^[0-9a-f]{40}$/i', $commitSha) !== 1) {
            // Invalid/malformed commit SHA cannot create work. But repository
            // access itself is verified; no silent rewriting. Chunk-level
            // `push` processing marks `ignored` for unusable commit input.
            return false;
        }

        // Safe metadata refresh when present. Repository matching used `id`.
        $repo = $payload['repository'] ?? null;
        if (is_array($repo)) {
            $this->updateRepositoryMetadata($installation, $repositoryExternalId, $repo);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function processRepository(string $eventId, array $payload): bool
    {
        $installation = $this->activeInstallation($eventId, $payload);
        if ($installation === null) {
            return false;
        }

        $repositoryExternalId = $this->eventRepositoryExternalId($eventId, $payload);
        if ($repositoryExternalId === null || ! $this->repositoryMatches($installation, $repositoryExternalId)) {
            return false;
        }

        $repoPayload = $payload['repository'] ?? null;
        if (! is_array($repoPayload)) {
            return false;
        }

        $repo = $this->repositoryFor($installation, $repositoryExternalId);
        if ($repo === null) {
            return false;
        }

        $action = isset($payload['action']) && is_string($payload['action']) ? $payload['action'] : '';
        $attributes = [];

        if (isset($repoPayload['full_name']) && is_string($repoPayload['full_name']) && $repoPayload['full_name'] !== '') {
            $attributes['full_name'] = $repoPayload['full_name'];
        }

        if (isset($repoPayload['default_branch']) && is_string($repoPayload['default_branch']) && $repoPayload['default_branch'] !== '') {
            $attributes['default_branch'] = $repoPayload['default_branch'];
        }

        if (isset($repoPayload['private']) && is_bool($repoPayload['private'])) {
            $attributes['is_private'] = $repoPayload['private'];
        }

        match ($action) {
            'archived' => $attributes['is_archived'] = true,
            'unarchived' => $attributes['is_archived'] = false,
            'renamed', 'transferred', 'edited', 'privatized', 'publicized' => null,
            default => null,
        };

        // `archived` flag in payload, when explicitly present, is safe metadata.
        if (isset($repoPayload['archived']) && is_bool($repoPayload['archived'])) {
            $attributes['is_archived'] = $repoPayload['archived'];
        }

        if ($attributes !== []) {
            $repo->forceFill($attributes)->save();
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function processInstallation(string $eventId, array $payload): bool
    {
        $installation = $this->resolveInstallation($eventId, $payload);
        if ($installation === null) {
            return false; // no known organization/installation; nothing to mutate
        }

        $organizationId = (string) $installation->organization_id;
        app(TenantContext::class)->for($organizationId);
        $this->rememberEventOrganization($eventId, $organizationId);

        $installationModel = GitHubInstallation::query()->whereKey($installation->id)->firstOrFail();
        $action = isset($payload['action']) && is_string($payload['action']) ? $payload['action'] : '';
        $installationExternalId = (int) $installation->installation_id;

        if (in_array($action, ['deleted', 'revoked'], true)) {
            $this->actions->revoke($installationModel);

            return true;
        }

        if ($action === 'suspended') {
            $this->actions->suspend($installationModel);

            return true;
        }

        if ($action === 'unsuspended') {
            $installationModel->forceFill([
                'status' => 'active',
                'suspended_at' => null,
            ])->save();

            $this->tokens->invalidate($installationExternalId);
            $this->actions->syncRepositories($installationModel);

            return true;
        }

        if (in_array($action, ['created', 'new_permissions_accepted'], true)) {
            $installationModel->forceFill(['status' => 'active', 'revoked_at' => null, 'suspended_at' => null])->save();
            $this->tokens->invalidate($installationExternalId);
            $this->actions->syncRepositories($installationModel);

            return true;
        }

        // Other installation actions are accepted but need no lifecycle change.
        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function processInstallationRepositories(string $eventId, array $payload): bool
    {
        $installation = $this->activeInstallation($eventId, $payload);
        if ($installation === null) {
            return false;
        }

        $organizationId = (string) $installation->organization_id;
        app(TenantContext::class)->for($organizationId);

        $installationModel = GitHubInstallation::query()->whereKey($installation->id)->firstOrFail();
        $installationExternalId = (int) $installation->installation_id;
        $action = isset($payload['action']) && is_string($payload['action']) ? $payload['action'] : '';

        $this->tokens->invalidate($installationExternalId);

        if ($action === 'removed') {
            $removedIds = $this->repositoryIds($payload['repositories_removed'] ?? []);

            if ($removedIds !== []) {
                Repository::query()
                    ->where('github_installation_id', $installation->id)
                    ->whereIn('external_id', $removedIds)
                    ->delete();
            }

            return true;
        }

        if ($action === 'added') {
            // Re-fetch + reconcile granted repos; matching uses numeric IDs, not names.
            $this->actions->syncRepositories($installationModel);

            return true;
        }

        // Unknown `installation_repositories` actions are accepted; no untrusted mutation.
        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return object{id: string, organization_id: string, installation_id: int, status: string}|null
     */
    private function activeInstallation(string $eventId, array $payload): ?object
    {
        $installation = $this->resolveInstallation($eventId, $payload);
        if ($installation === null || (string) $installation->status !== 'active') {
            return null; // revoked / suspended / missing; no access
        }

        app(TenantContext::class)->for((string) $installation->organization_id);
        $this->rememberEventOrganization($eventId, (string) $installation->organization_id);

        return $installation;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return object{id: string, organization_id: string, installation_id: int, status: string}|null
     */
    private function resolveInstallation(string $eventId, array $payload): ?object
    {
        $eventInstallationId = null;
        // Event classifier stores `installation_external_id`; payload fallback is only validation.
        $eventRow = DB::table('github_webhook_events')->where('id', $eventId)->first(['installation_external_id']);
        if ($eventRow !== null && $eventRow->installation_external_id !== null) {
            $eventInstallationId = (int) $eventRow->installation_external_id;
        }

        $installationPayload = $payload['installation'] ?? null;
        $payloadInstallationId = is_array($installationPayload) && isset($installationPayload['id'])
            ? $this->positiveInteger($installationPayload['id'])
            : null;

        $installationExternalId = $eventInstallationId ?? $payloadInstallationId;

        if ($installationExternalId === null || $installationExternalId <= 0) {
            return null;
        }

        // Require event id + payload installation id to agree when both exist.
        if ($eventInstallationId !== null && $payloadInstallationId !== null && $eventInstallationId !== $payloadInstallationId) {
            return null;
        }

        /** @var object{id: string, organization_id: string, installation_id: int, status: string}|null $installation */
        $installation = DB::table('github_installations')
            ->where('installation_id', $installationExternalId)
            ->first(['id', 'organization_id', 'installation_id', 'status']);

        return $installation;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function eventRepositoryExternalId(string $eventId, array $payload): ?int
    {
        $eventRow = DB::table('github_webhook_events')->where('id', $eventId)->first(['repository_external_id']);
        $fromEvent = $eventRow?->repository_external_id;
        $eventRepositoryId = $fromEvent === null ? null : (int) $fromEvent;

        $repoPayload = $payload['repository'] ?? null;
        $payloadRepositoryId = is_array($repoPayload) && isset($repoPayload['id'])
            ? $this->positiveInteger($repoPayload['id'])
            : null;

        // Require event id + payload repository id to agree when both exist.
        if ($eventRepositoryId !== null && $payloadRepositoryId !== null && $eventRepositoryId !== $payloadRepositoryId) {
            return null;
        }

        return $eventRepositoryId ?? $payloadRepositoryId;
    }

    /**
     * @param  object{id: string, organization_id: string, installation_id: int, status: string}  $installation
     */
    private function repositoryMatches(object $installation, int $repositoryExternalId): bool
    {
        return $this->repositoryFor($installation, $repositoryExternalId) !== null;
    }

    /**
     * @param  object{id: string, organization_id: string, installation_id: int, status: string}  $installation
     */
    private function repositoryFor(object $installation, int $repositoryExternalId): ?Repository
    {
        return Repository::query()
            ->where('github_installation_id', $installation->id)
            ->where('external_id', $repositoryExternalId)
            ->first();
    }

    /**
     * @param  object{id: string, organization_id: string, installation_id: int, status: string}  $installation
     * @param  array<string, mixed>  $repoPayload
     */
    private function updateRepositoryMetadata(object $installation, int $repositoryExternalId, array $repoPayload): void
    {
        $repo = $this->repositoryFor($installation, $repositoryExternalId);
        if ($repo === null) {
            return;
        }

        $attributes = [];

        if (isset($repoPayload['full_name']) && is_string($repoPayload['full_name']) && $repoPayload['full_name'] !== '') {
            $attributes['full_name'] = $repoPayload['full_name'];
        }

        if (isset($repoPayload['default_branch']) && is_string($repoPayload['default_branch']) && $repoPayload['default_branch'] !== '') {
            $attributes['default_branch'] = $repoPayload['default_branch'];
        }

        if (isset($repoPayload['private']) && is_bool($repoPayload['private'])) {
            $attributes['is_private'] = $repoPayload['private'];
        }

        if (isset($repoPayload['archived']) && is_bool($repoPayload['archived'])) {
            $attributes['is_archived'] = $repoPayload['archived'];
        }

        if ($attributes !== []) {
            $repo->forceFill($attributes)->save();
        }
    }

    /**
     * @return array<int, int>
     */
    private function repositoryIds(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $ids = [];
        foreach ($value as $item) {
            if (! is_array($item)) {
                continue;
            }

            $id = $this->positiveInteger($item['id'] ?? null);
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function positiveInteger(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadFor(mixed $payload): array
    {
        if (is_array($payload)) {
            return $payload; // test/driver hydration; JSONb from PostgreSQL is JSON string
        }

        if (! is_string($payload)) {
            throw new RuntimeException('Webhook payload is not valid JSON.');
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Webhook payload is not valid JSON.', 0); // no payload in message
        }

        if (! is_array($decoded)) {
            throw new RuntimeException('Webhook payload is not a JSON object.');
        }

        return $decoded;
    }

    private function rememberEventOrganization(string $eventId, string $organizationId): void
    {
        DB::table('github_webhook_events')
            ->where('id', $eventId)
            ->update(['organization_id' => $organizationId]);
    }

    private function markProcessed(string $eventId): void
    {
        DB::table('github_webhook_events')->where('id', $eventId)->update([
            'status' => self::PROCESSED,
            'processed_at' => Carbon::now(),
            'error' => null,
        ]);
    }

    private function markIgnored(string $eventId): void
    {
        DB::table('github_webhook_events')->where('id', $eventId)->update([
            'status' => self::IGNORED,
            'processed_at' => Carbon::now(),
            'error' => null,
        ]);
    }
}
