<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Enums;

/**
 * Blue-green slot a release occupies (DATA-MODEL §releases, ADR-009).
 */
enum ReleaseSlot: string
{
    case Blue = 'blue';
    case Green = 'green';

    public function opposite(): self
    {
        return $this === self::Blue ? self::Green : self::Blue;
    }
}
