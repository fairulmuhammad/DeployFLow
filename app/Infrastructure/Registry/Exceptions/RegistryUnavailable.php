<?php

declare(strict_types=1);

namespace App\Infrastructure\Registry\Exceptions;

use RuntimeException;

/**
 * The registry could not be reached or returned an unexpected error
 * (network failure, 5xx, malformed token response). Carries the
 * REGISTRY_UNAVAILABLE failure code written to the failed deployment.
 */
final class RegistryUnavailable extends RuntimeException
{
    public const FAILURE_CODE = 'REGISTRY_UNAVAILABLE';

    public function __construct(string $message = 'Registry is unavailable.', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
