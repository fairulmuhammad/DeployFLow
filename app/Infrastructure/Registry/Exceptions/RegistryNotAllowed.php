<?php

declare(strict_types=1);

namespace App\Infrastructure\Registry\Exceptions;

use RuntimeException;

/**
 * The image reference host is not in the configured registry allow-list.
 * Rendered centrally as 422 REGISTRY_NOT_ALLOWED on internal/* routes.
 */
final class RegistryNotAllowed extends RuntimeException
{
    public const FAILURE_CODE = 'REGISTRY_NOT_ALLOWED';

    public function __construct(string $message = 'The registry host is not allowed.')
    {
        parent::__construct($message);
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
