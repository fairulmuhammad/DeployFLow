<?php

declare(strict_types=1);

namespace App\Infrastructure\Registry\Exceptions;

use RuntimeException;

/**
 * The image reference is malformed or internally inconsistent (e.g. the
 * digest pinned in the URI differs from the reported digest).
 * Rendered centrally as 422 IMAGE_REFERENCE_INVALID on internal/* routes.
 */
final class ImageReferenceInvalid extends RuntimeException
{
    public const FAILURE_CODE = 'IMAGE_REFERENCE_INVALID';

    public function __construct(string $message = 'The image reference is invalid.')
    {
        parent::__construct($message);
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
