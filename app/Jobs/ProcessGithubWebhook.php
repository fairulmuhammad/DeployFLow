<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Async consumer for one persisted GitHub webhook event.
 *
 * Dispatch id / replay key is `$outboxId`. Consumer claims `received` events
 * atomically with `SELECT ... FOR UPDATE`, then checks terminal states; safe
 * to retry replay. Event-type processing + revalidation hooks land in DF-010
 * Chunk 7. No raw body / signature payload is added to exception messages.
 */
final class ProcessGithubWebhook implements ShouldQueue
{
    use Queueable;

    /** @var array<int, string> */
    private const array TERMINAL_STATUSES = ['processed', 'ignored', 'failed'];

    public int $tries = 5;

    public int $backoff = 30;

    public function __construct(
        public readonly string $eventId,
        public readonly ?string $outboxId = null,
    ) {}

    public function handle(): void
    {
        DB::transaction(function (): void {
            $event = DB::table('github_webhook_events')
                ->where('id', $this->eventId)
                ->lock('for update')
                ->first(['id', 'event_type', 'status']);

            if ($event === null) {
                return; // unknown replay; no side effects
            }

            $status = (string) $event->status;

            if (in_array($status, self::TERMINAL_STATUSES, true)) {
                return; // replay-safe
            }

            if ($status !== 'received') {
                return;
            }

            // Event-type processing + installation/repository validation are
            // applied by Chunk 7. Claim/lock + replay checks are in place; this
            // chunk adds transport relay, not silently marking work processed.
        });
    }

    public function failed(?\Throwable $exception): void
    {
        // Sanitized `error`; never expose raw payload, signature, secrets, or
        // exception message (which could contain untrusted GitHub content).
        $error = $exception === null
            ? 'Processing failed.'
            : 'Processing failed: '.$exception::class;

        DB::table('github_webhook_events')
            ->where('id', $this->eventId)
            ->whereIn('status', ['received'])
            ->update([
                'status' => 'failed',
                'processed_at' => Carbon::now(),
                'error' => mb_substr($error, 0, 1000),
            ]);
    }
}
