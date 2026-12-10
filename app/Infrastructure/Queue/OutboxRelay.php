<?php

declare(strict_types=1);

namespace App\Infrastructure\Queue;

use App\Jobs\ProcessGithubWebhook;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;

/**
 * Transactional-outbox relay (ADR-011). Claims pending rows with
 * `SELECT ... FOR UPDATE SKIP LOCKED`, dispatches `ProcessGithubWebhook`, then
 * marks `dispatched`. Queue replay is safe; consumers are idempotent on outbox id.
 */
final class OutboxRelay
{
    public const string PROCESS_GITHUB_WEBHOOK = 'ProcessGithubWebhook';

    public function __construct(
        private readonly Dispatcher $dispatcher,
    ) {}

    /**
     * Relay up to `$limit` pending `ProcessGithubWebhook` messages.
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
                ->where('event_type', self::PROCESS_GITHUB_WEBHOOK)
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit($limit)
                ->lock('for update skip locked')
                ->get(['id', 'aggregate_id', 'event_type', 'payload'])
                ->all();

            foreach ($messages as $message) {
                $eventId = $this->eventIdFor($message);
                $outboxId = (string) $message->id;

                $this->dispatcher->dispatch(new ProcessGithubWebhook(
                    eventId: $eventId,
                    outboxId: $outboxId,
                ));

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
