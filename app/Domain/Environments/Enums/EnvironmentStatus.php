<?php

declare(strict_types=1);

namespace App\Domain\Environments\Enums;

enum EnvironmentStatus: string
{
    case Active = 'active';
    case Disabled = 'disabled';

    public function isDisabled(): bool
    {
        return $this === self::Disabled;
    }
}
