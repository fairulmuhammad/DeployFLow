<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Enums;

enum DeploymentTrigger: string
{
    case Manual = 'manual';
    case Webhook = 'webhook';
    case Rollback = 'rollback';
    case Retry = 'retry';
}
