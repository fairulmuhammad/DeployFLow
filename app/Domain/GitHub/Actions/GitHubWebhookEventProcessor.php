<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Actions;

use App\Application\DTOs\GitHub\PushProcessingResult;
use App\Application\DTOs\GitHub\PushTriggerData;
use App\Domain\Environments\ValueObjects\EnvironmentBranch;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Tenancy\TenantContext;
use App\Infrastructure\GitHub\InstallationTokenProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
        private readonly TriggerPushDeployments $triggers,
    ) {}

    public function process(string $eventId): void
    {
        $pushResult = DB::transaction(function () use ($eventId): ?PushProcessingResult {
            $event = DB::table('github_webhook_events')
                ->where('id', $eventId)
                ->lock('for update')
                ->first();

            if ($event === null) {
                return null; // unknown replay; no side effects
            }

            if (in_array((string) $event->status, [self::PROCESSED, self::IGNORED, 'failed'], true)) {
                return null; // terminal replay; no second side effects
            }

            if ((string) $event->status !== 'received') {
                return null;
            }

            $eventType = (string) $event->event_type;

            if (! in_array($eventType, self::SUPPORTED_EVENTS, true)) {
                $this->markIgnored($eventId); // unknown event; no processing

                return null;
            }

            /** @var array<string, mixed> $payload */
            $payload = $this->payloadFor($event->payload);

            if ($eventType === 'push') {
                $result = $this->processPush($eventId, (string) $event->delivery_id, $payload);

                if ($result->isIgnored()) {
                    $this->markIgnored($eventId);
                } else {
                    $this->markProcessed($eventId);
                }

                return $result;
            }

            $processed = match ($eventType) {
                'repository' => $this->processRepository($eventId, $payload),
                'installation' => $this->processInstallation($eventId, $payload),
                'installation_repositories' => $this->processInstallationRepositories($eventId, $payload),
            };

            if ($processed) {
                $this->markProcessed($eventId);
            } else {
                $this->markIgnored($eventId);
            }

            return null;
        });

        if ($pushResult instanceof PushProcessingResult) {
            $this->logPushResult($pushResult);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function processPush(string $eventId, string $deliveryId, array $payload): PushProcessingResult
    {
        $installation = $this->activeInstallation($eventId, $payload);
        if ($installation === null) {
            return PushProcessingResult::ignored($eventId, $deliveryId, 'inactive_or_unknown_installation');
        }

        // Repo id agreement: the persisted event row and the payload must not
        // disagree. A missing id on both sides is not a mismatch; it simply
        // cannot resolve a known repository below.
        $resolvedRepositoryId = $this->repositoryExternalIdFor($eventId, $payload);
        if ($resolvedRepositoryId['mismatch']) {
            return PushProcessingResult::ignored($eventId, $deliveryId, 'repository_mismatch');
        }

        $repositoryExternalId = $resolvedRepositoryId['id'];
        if ($repositoryExternalId === null) {
            return PushProcessingResult::ignored($eventId, $deliveryId, 'unknown_repository');
        }

        $repository = $this->repositoryFor($installation, $repositoryExternalId);
        if ($repository === null) {
            return PushProcessingResult::ignored($eventId, $deliveryId, 'unknown_repository');
        }

        $ref = $payload['ref'] ?? null;
        if (! is_string($ref) || ! str_starts_with($ref, 'refs/heads/')) {
            return PushProcessingResult::ignored($eventId, $deliveryId, 'unsupported_ref');
        }

        $branch = substr($ref, strlen('refs/heads/'));
        if (! $this->isValidBranch($branch)) {
            return PushProcessingResult::ignored($eventId, $deliveryId, 'invalid_branch');
        }

        if (($payload['deleted'] ?? null) === true) {
            return PushProcessingResult::ignored($eventId, $deliveryId, 'deleted_ref');
        }

        // Commit SHA is read only as immutable input; a deployment must pin a
        // full commit SHA, never a mutable tag. `after` wins when it is a
        // string (an empty string is unusable, not a fallback); otherwise
        // `head_commit.id` is used when present.
        $commitSha = $payload['after'] ?? null;
        if (! is_string($commitSha)) {
            $headCommit = $payload['head_commit'] ?? null;
            $commitSha = is_array($headCommit) && isset($headCommit['id']) && is_string($headCommit['id'])
                ? $headCommit['id']
                : null;
        }

        if ($commitSha === null || $commitSha === '') {
            return PushProcessingResult::ignored($eventId, $deliveryId, 'missing_sha');
        }

        if (preg_match('/^[0-9a-f]{40}$/i', $commitSha) !== 1) {
            return PushProcessingResult::ignored($eventId, $deliveryId, 'malformed_sha');
        }

        $commitSha = strtolower($commitSha);

        if ($commitSha === str_repeat('0', 40)) {
            return PushProcessingResult::ignored($eventId, $deliveryId, 'zero_sha');
        }

        // Safe metadata refresh when present. Repository matching used `id`.
        $repoPayload = $payload['repository'] ?? null;
        if (is_array($repoPayload)) {
            $this->updateRepositoryMetadata($installation, $repositoryExternalId, $repoPayload);
        }

        return $this->triggers->execute(new PushTriggerData(
            eventId: $eventId,
            deliveryId: $deliveryId,
            organizationId: (string) $installation->organization_id,
            repositoryId: (string) $repository->getKey(),
            branch: $branch,
            commitSha: $commitSha,
        ));
    }

    private function isValidBranch(string $branch): bool
    {
        if ($branch === '' || strlen($branch) > EnvironmentBranch::MAX_LENGTH) {
            return false;
        }

        if (
            str_starts_with($branch, '-')
            || str_starts_with($branch, '/')
            || str_ends_with($branch, '/')
            || str_ends_with($branch, '.lock')
            || str_contains($branch, '..')
            || str_contains($branch, '//')
            || preg_match('/[\x00-\x20\x7F~^:?*\[\\\\]/', $branch) === 1
        ) {
            return false;
        }

        foreach (explode('/', $branch) as $segment) {
            if ($segment === '' || str_starts_with($segment, '.')) {
                return false;
            }
        }

        return true;
    }

    private function logPushResult(PushProcessingResult $result): void
    {
        if ($result->isIgnored()) {
            Log::info('webhook.push.ignored', [
                'event_id' => $result->eventId,
                'delivery_id' => $result->deliveryId,
                'reason' => $result->ignoredReason,
            ]);

            return;
        }

        $trigger = $result->trigger;
        if ($trigger === null) {
            return;
        }

        foreach ($result->outcomes as $outcome) {
            if ($outcome->isSkipped()) {
                Log::info('webhook.push.skipped', [
                    'event_id' => $trigger->eventId,
                    'delivery_id' => $trigger->deliveryId,
                    'organization_id' => $trigger->organizationId,
                    'application_id' => $outcome->applicationId,
                    'environment_id' => $outcome->environmentId,
                    'branch' => $trigger->branch,
                    'commit_sha' => $trigger->commitSha,
                    'reason' => $outcome->skipReason,
                    'detail' => $outcome->skipDetail,
                ]);

                continue;
            }

            Log::info('webhook.push.deployed', [
                'event_id' => $trigger->eventId,
                'delivery_id' => $trigger->deliveryId,
                'organization_id' => $trigger->organizationId,
                'application_id' => $outcome->applicationId,
                'environment_id' => $outcome->environmentId,
                'deployment_id' => $outcome->deploymentId,
                'branch' => $trigger->branch,
                'commit_sha' => $trigger->commitSha,
                'replayed' => $outcome->replayed,
            ]);
        }

        Log::info('webhook.push.processed', [
            'event_id' => $trigger->eventId,
            'delivery_id' => $trigger->deliveryId,
            'organization_id' => $trigger->organizationId,
            'repository_id' => $trigger->repositoryId,
            'branch' => $trigger->branch,
            'commit_sha' => $trigger->commitSha,
            'matched' => $result->matched(),
            'deployed' => $result->deployedCount(),
            'replayed' => $result->replayedCount(),
            'skipped' => $result->skippedCount(),
        ]);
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

        $resolvedRepositoryId = $this->repositoryExternalIdFor($eventId, $payload);
        $repositoryExternalId = $resolvedRepositoryId['id'];
        if ($resolvedRepositoryId['mismatch'] || $repositoryExternalId === null
            || ! $this->repositoryMatches($installation, $repositoryExternalId)) {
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
        $attributes = $this->repositoryMetadataAttributes($repoPayload);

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
     * Resolve the numeric repository id from the persisted event row and the
     * payload. When both sides carry an id they must agree; `mismatch` marks
     * that disagreement separately from an absent/unresolvable id.
     *
     * @param  array<string, mixed>  $payload
     * @return array{id: ?int, mismatch: bool}
     */
    private function repositoryExternalIdFor(string $eventId, array $payload): array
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
            return ['id' => null, 'mismatch' => true];
        }

        return ['id' => $eventRepositoryId ?? $payloadRepositoryId, 'mismatch' => false];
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

        $attributes = $this->repositoryMetadataAttributes($repoPayload);

        if (isset($repoPayload['archived']) && is_bool($repoPayload['archived'])) {
            $attributes['is_archived'] = $repoPayload['archived'];
        }

        if ($attributes !== []) {
            $repo->forceFill($attributes)->save();
        }
    }

    /**
     * Safe, bounded repository metadata from an untrusted webhook payload.
     * `full_name` must look like `owner/repo` and fit the varchar(255)
     * column; `default_branch` must be a valid branch ref within the
     * EnvironmentBranch length limit. Invalid fields are skipped so a
     * malformed value can never abort the event with a database error.
     *
     * @param  array<string, mixed>  $repoPayload
     * @return array<string, mixed>
     */
    private function repositoryMetadataAttributes(array $repoPayload): array
    {
        $attributes = [];

        $fullName = $repoPayload['full_name'] ?? null;
        if (is_string($fullName)
            && $fullName !== ''
            && mb_strlen($fullName) <= 255
            && preg_match('#^[A-Za-z0-9-]+/[A-Za-z0-9._-]+$#', $fullName) === 1
        ) {
            $attributes['full_name'] = $fullName;
        }

        $defaultBranch = $repoPayload['default_branch'] ?? null;
        if (is_string($defaultBranch) && $defaultBranch !== '' && $this->isValidBranch($defaultBranch)) {
            $attributes['default_branch'] = $defaultBranch;
        }

        if (isset($repoPayload['private']) && is_bool($repoPayload['private'])) {
            $attributes['is_private'] = $repoPayload['private'];
        }

        return $attributes;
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
