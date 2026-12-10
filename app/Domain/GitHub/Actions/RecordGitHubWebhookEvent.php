<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Actions;

use App\Application\DTOs\GitHub\GitHubWebhookEventData;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;

/**
 * Persist a unique webhook event + pending `ProcessGithubWebhook` outbox row
 * atomically. Returns false for an already-persisted `X-GitHub-Delivery`.
 *
 * No raw request body or signature is stored beyond the size-capped, validated
 * payload + payload SHA-256. No webhook processing happens synchronously.
 */
final class RecordGitHubWebhookEvent
{
    public const string PROCESS_EVENT_TYPE = 'ProcessGithubWebhook';

    /**
     * @throws JsonException
     */
    public function execute(GitHubWebhookEventData $event): bool
    {
        $eventId = (string) Str::uuid7();
        $outboxId = (string) Str::uuid7();
        $now = Carbon::now();

        return DB::transaction(function () use ($event, $eventId, $outboxId, $now): bool {
            $inserted = DB::table('github_webhook_events')->insertOrIgnore([
                'id' => $eventId,
                'delivery_id' => $event->deliveryId,
                'event_type' => $event->eventType,
                'action' => $event->action,
                'organization_id' => null,
                'installation_external_id' => $event->installationExternalId,
                'repository_external_id' => $event->repositoryExternalId,
                'payload' => json_encode($event->payload, JSON_THROW_ON_ERROR),
                'payload_sha256' => $event->payloadSha256,
                'status' => 'received',
                'error' => null,
                'received_at' => $event->receivedAt,
                'processed_at' => null,
            ]);

            if ($inserted === 0) {
                return false; // already persisted; don't create a second dispatch
            }

            DB::table('outbox_messages')->insert([
                'id' => $outboxId,
                'aggregate_type' => 'github_webhook_event',
                'aggregate_id' => $eventId,
                'event_type' => self::PROCESS_EVENT_TYPE,
                'payload' => json_encode([
                    'event_id' => $eventId,
                    'delivery_id' => $event->deliveryId,
                    'event_type' => $event->eventType,
                ], JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => $now,
                'dispatched_at' => null,
                'last_error' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return true;
        });
    }
}
