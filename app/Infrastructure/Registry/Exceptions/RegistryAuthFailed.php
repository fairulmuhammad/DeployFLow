<?php

declare(strict_types=1);

namespace App\Infrastructure\Registry\Exceptions;

use RuntimeException;

/**
 * The registry rejected the pull credentials (401/403). Carries the
 * REGISTRY_AUTH_FAILED failure code written to the failed deployment.
 */
final class RegistryAuthFailed extends RuntimeException
{
    public const FAILURE_CODE = 'REGISTRY_AUTH_FAILED';

    public function __construct(string $message = 'Registry authentication failed.', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
