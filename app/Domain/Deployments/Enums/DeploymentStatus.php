<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Enums;

/**
 * Deployment lifecycle states (STATE-MACHINES §1). Status changes only
 * through DeploymentStateMachine (DF-021); terminal states are immutable.
 */
enum DeploymentStatus: string
{
    case Queued = 'queued';
    case Cloning = 'cloning';
    case Building = 'building';
    case Pushing = 'pushing';
    case Deploying = 'deploying';
    case HealthChecking = 'health_checking';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Succeeded, self::Failed, self::Cancelled => true,
            default => false,
        };
    }
}
