<?php

declare(strict_types=1);

namespace App\Domain\Workers\Enums;

/**
 * Worker job lifecycle (STATE-MACHINES §3). A job row is never deleted.
 */
enum WorkerJobStatus: string
{
    case Queued = 'queued';
    case Leased = 'leased';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Completed, self::Failed, self::Cancelled => true,
            default => false,
        };
    }

    public function hasLiveLease(): bool
    {
        return $this === self::Leased || $this === self::Running;
    }
}
