<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Exceptions;

use RuntimeException;

/**
 * The GitHub App integration is missing the credentials it needs to work.
 *
 * The message never contains host paths or key material (I-4, ERROR-CODES §3).
 */
final class IntegrationNotConfigured extends RuntimeException
{
    public const FAILURE_CODE = 'INTEGRATION_NOT_CONFIGURED';

    public function __construct()
    {
        parent::__construct(
            'GitHub App is not configured. Set GITHUB_APP_ID and GITHUB_APP_SLUG, then mount the App private key.',
        );
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
