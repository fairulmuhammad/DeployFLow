<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Exceptions;

use RuntimeException;

/**
 * The Idempotency-Key header is absent, empty, or longer than 128
 * characters (docs/ERROR-CODES.md IDEMPOTENCY_KEY_MISSING, I-8; the
 * 128 limit matches the deployments.idempotency_key column, DF-030).
 * Manual deployment creation always requires a usable key so a
 * retry can never create a duplicate deployment (DF-026 review M1).
 * Rendered centrally as 422.
 */
final class IdempotencyKeyMissing extends RuntimeException
{
    public const FAILURE_CODE = 'IDEMPOTENCY_KEY_MISSING';

    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? 'An Idempotency-Key header is required to create a deployment.');
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
