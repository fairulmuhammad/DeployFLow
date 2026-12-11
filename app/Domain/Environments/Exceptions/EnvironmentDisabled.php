<?php

declare(strict_types=1);

namespace App\Domain\Environments\Exceptions;

use RuntimeException;

final class EnvironmentDisabled extends RuntimeException
{
    public const FAILURE_CODE = 'ENVIRONMENT_DISABLED';

    public function __construct()
    {
        parent::__construct('Environment is disabled. Enable it before creating a deployment.');
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
