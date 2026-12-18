<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Enums;

/**
 * Deployment step lifecycle (STATE-MACHINES §4): queued → running →
 * succeeded | failed | skipped.
 */
enum DeploymentStepStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Skipped = 'skipped';

    public function isTerminal(): bool
    {
        return $this === self::Succeeded || $this === self::Failed || $this === self::Skipped;
    }
}
