<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\GitHub\Actions\GitHubWebhookEventProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Async consumer for one persisted GitHub webhook event.
 *
 * Dispatch id / replay key is `$outboxId`. Consumer claims `received` events
 * atomically with `SELECT ... FOR UPDATE`, then checks terminal states; safe
 * to retry replay. `GitHubWebhookEventProcessor` revalidates + processes event
 * type + installation/repository IDs + lifecycle. No raw body / signature payload
 * or unsanitized exception message is added to exception output.
 */
final class ProcessGithubWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $backoff = 30;

    public function __construct(
        public readonly string $eventId,
        public readonly ?string $outboxId = null,
    ) {}

    public function handle(GitHubWebhookEventProcessor $processor): void
    {
        try {
            $processor->process($this->eventId);
        } catch (\Throwable $exception) {
            // Never propagate raw GitHub payload / DB values / secrets in
            // exception messages. `failed()` stores only sanitized class name.
            throw new \RuntimeException('Processing failed: '.$exception::class);
        }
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
