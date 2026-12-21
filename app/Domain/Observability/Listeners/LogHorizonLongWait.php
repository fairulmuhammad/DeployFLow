<?php

declare(strict_types=1);

namespace App\Domain\Observability\Listeners;

use Illuminate\Support\Facades\Log;
use Laravel\Horizon\Events\LongWaitDetected;

/**
 * DF-032: structured warning when Horizon's LongWaitDetected fires
 * (queue wait beyond the configured threshold). Feeds the
 * queue-backlog alert path (docs/OPERATIONS.md §2); threshold tuning
 * stays in config/horizon.php.
 */
final class LogHorizonLongWait
{
    public function handle(LongWaitDetected $event): void
    {
        Log::warning('horizon.long_wait_detected', [
            'connection' => $event->connection,
            'queue' => $event->queue,
            'wait_seconds' => $event->seconds,
        ]);
    }
}
