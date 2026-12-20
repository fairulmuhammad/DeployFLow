<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Enums;

/**
 * Release lifecycle (STATE-MACHINES §5): at most one `active` release
 * per environment (partial unique index in the migration).
 */
enum ReleaseStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';

    public function isActive(): bool
    {
        return $this === self::Active;
    }
}
