<?php

declare(strict_types=1);

namespace App\Infrastructure\Queue;

use App\Jobs\HandleDeploymentCancelRequested;
use App\Jobs\HandleDeploymentDeployRequested;
use App\Jobs\HandleDeploymentQueued;
use App\Jobs\ProcessGithubWebhook;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;

/**
 * Transactional-outbox relay (ADR-011). Claims pending rows with
 * `SELECT ... FOR UPDATE SKIP LOCKED`, dispatches the consumer job for
 * the row's event type, then marks `dispatched`. Queue replay is safe;
 * consumers are idempotent on outbox id. Unknown event types are left
 * untouched (still pending) for a future consumer.
 *
 * After DF-021 the relay serves, in addition to the original
 * `ProcessGithubWebhook` rows (kept for back-compat):
 *   deployment.queued          -> HandleDeploymentQueued
 *   deployment.deploy_requested-> HandleDeploymentDeployRequested
 *   deployment.cancel_requested-> HandleDeploymentCancelRequested
 * Deployment event rows carry aggregate_type='Deployment' and
 * aggregate_id=deployment id, which both consumers take as their
 * deploymentId constructor argument.
 */
final class OutboxRelay
{
    public const string PROCESS_GITHUB_WEBHOOK = 'ProcessGithubWebhook';

    public const string DEPLOYMENT_QUEUED = 'deployment.queued';

    public const string DEPLOYMENT_DEPLOY_REQUESTED = 'deployment.deploy_requested';

    public const string DEPLOYMENT_CANCEL_REQUESTED = 'deployment.cancel_requested';

    /**
     * @var array<string, class-string>
     */
    private const JOB_FOR_EVENT = [
        self::PROCESS_GITHUB_WEBHOOK => ProcessGithubWebhook::class,
        self::DEPLOYMENT_QUEUED => HandleDeploymentQueued::class,
        self::DEPLOYMENT_DEPLOY_REQUESTED => HandleDeploymentDeployRequested::class,
        self::DEPLOYMENT_CANCEL_REQUESTED => HandleDeploymentCancelRequested::class,
    ];

    public function __construct(
        private readonly Dispatcher $dispatcher,
    ) {}

    /**
     * Relay up to `$limit` pending known-event messages.
     *
     * @return int Number of messages dispatched + marked dispatched.
     */
    public function relayPending(int $limit = 100): int
    {
        $limit = max(1, min($limit, 500));
        $relayed = 0;
        $now = Carbon::now();

        DB::transaction(function () use ($limit, $now, &$relayed): void {
            /** @var array<int, object{id: string, aggregate_id: string, event_type: string, payload: string|null}> $messages */
            $messages = DB::table('outbox_messages')
                ->where('status', 'pending')
                ->where('available_at', '<=', $now)
                ->whereIn('event_type', array_keys(self::JOB_FOR_EVENT))
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit($limit)
                ->lock('for update skip locked')
                ->get(['id', 'aggregate_id', 'event_type', 'payload'])
                ->all();

            foreach ($messages as $message) {
                $outboxId = (string) $message->id;
                $jobClass = self::JOB_FOR_EVENT[$message->event_type];

                $organizationId = $this->organizationIdFor($message);

                $job = match ($jobClass) {
                    ProcessGithubWebhook::class => new ProcessGithubWebhook(
                        eventId: $this->eventIdFor($message),
                        outboxId: $outboxId,
                    ),
                    HandleDeploymentQueued::class => new HandleDeploymentQueued(
                        deploymentId: (string) $message->aggregate_id,
                        outboxId: $outboxId,
                        organizationId: $organizationId,
                    ),
                    HandleDeploymentDeployRequested::class => new HandleDeploymentDeployRequested(
                        deploymentId: (string) $message->aggregate_id,
                        outboxId: $outboxId,
                        organizationId: $organizationId,
                    ),
                    default => new HandleDeploymentCancelRequested(
                        deploymentId: (string) $message->aggregate_id,
                        outboxId: $outboxId,
                        organizationId: $organizationId,
                    ),
                };

                $this->dispatcher->dispatch($job);

                DB::table('outbox_messages')
                    ->where('id', $outboxId)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'dispatched',
                        'dispatched_at' => $now,
                        'last_error' => null,
                        'updated_at' => Carbon::now(),
                    ]);

                $relayed++;
            }
        });

        return $relayed;
    }

    /**
     * organization_id from the deployment outbox payload, so consumers
     * can establish the tenant context before any tenant-owned query.
     * Returns null for payloads without one (legacy rows); consumers
     * then fall back to discovery.
     *
     * @param  object{payload: string|null}  $message
     */
    private function organizationIdFor(object $message): ?string
    {
        if (! is_string($message->payload) || $message->payload === '') {
            return null;
        }

        try {
            /** @var mixed $payload */
            $payload = json_decode($message->payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (is_array($payload) && isset($payload['organization_id']) && is_string($payload['organization_id']) && $payload['organization_id'] !== '') {
            return $payload['organization_id'];
        }

        return null;
    }

    /**
     * @param  object{aggregate_id: string, payload: string|null}  $message
     */
    private function eventIdFor(object $message): string
    {
        $eventId = (string) $message->aggregate_id;

        if ($eventId !== '') {
            return $eventId;
        }

        // `RecordGitHubWebhookEvent` sets aggregate_id. Payload fallback is for
        // contract completeness; never accept event ids from GitHub payload itself.
        try {
            /** @var mixed $payload */
            $payload = json_decode((string) $message->payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Outbox payload is not valid JSON.');
        }

        if (is_array($payload) && isset($payload['event_id']) && is_string($payload['event_id'])) {
            return $payload['event_id'];
        }

        throw new RuntimeException('Outbox message has no event id.');
    }
}
