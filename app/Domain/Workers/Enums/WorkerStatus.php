<?php

declare(strict_types=1);

namespace App\Domain\Workers\Enums;

/**
 * Worker liveness status (STATE-MACHINES worker lifecycle).
 *
 * online -> offline when no heartbeat arrives within
 * `deployflow.workers.offline_after_seconds`; offline -> online on the next
 * heartbeat. Draining is operator-set (DF-016 does not transition into or
 * out of it; heartbeats never clear it).
 */
enum WorkerStatus: string
{
    case Online = 'online';
    case Offline = 'offline';
    case Draining = 'draining';
}
