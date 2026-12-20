<?php

declare(strict_types=1);

namespace App\Domain\Workers\Exceptions;

use RuntimeException;

/**
 * A log chunk was uploaded for a (deployment, sequence) that already
 * exists with different content. Rendered centrally as
 * 409 LOG_SEQUENCE_CONFLICT. Identical re-uploads are no-ops (204) and
 * never reach this exception. The conflicting content is never included
 * in the message.
 */
final class LogSequenceConflict extends RuntimeException
{
    public const FAILURE_CODE = 'LOG_SEQUENCE_CONFLICT';

    public function __construct()
    {
        parent::__construct('A different log chunk already exists for this sequence.');
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
