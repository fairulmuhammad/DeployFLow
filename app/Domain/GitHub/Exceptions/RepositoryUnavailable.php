<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Exceptions;

use RuntimeException;

/**
 * Repository cannot be used for new work.
 */
final class RepositoryUnavailable extends RuntimeException
{
    public const FAILURE_CODE = 'REPOSITORY_UNAVAILABLE';

    public function __construct(
        public readonly string $reason = 'unavailable',
    ) {
        parent::__construct('Repository is unavailable. Reconnect GitHub or choose another repository.');
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
