<?php

declare(strict_types=1);

namespace App\Domain\Environments\Enums;

/**
 * v1 exposes a single deployment strategy. The column exists so the worker
 * contract does not change when another strategy is introduced.
 */
enum DeploymentStrategy: string
{
    case BlueGreen = 'blue_green';
}
