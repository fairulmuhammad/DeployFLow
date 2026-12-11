<?php

declare(strict_types=1);

namespace App\Domain\Environments\ValueObjects;

use App\Domain\Applications\Models\Application;
use Illuminate\Validation\ValidationException;

/**
 * Routing authority for an environment: a lowercase DNS name under
 * `DEPLOY_BASE_DOMAIN` (docs/DATA-MODEL.md §6, docs/CONFIGURATION.md).
 */
final readonly class PublicHost
{
    public const MAX_LENGTH = 253;

    public static function validate(string $host): string
    {
        $host = trim($host);
        $base = self::baseDomain();

        if ($base === '' || $host === '' || strlen($host) > self::MAX_LENGTH) {
            throw self::invalid();
        }

        if ($host !== strtolower($host) || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            throw self::invalid();
        }

        foreach (explode('.', $host) as $label) {
            if (
                $label === ''
                || strlen($label) > 63
                || preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $label) !== 1
            ) {
                throw self::invalid();
            }
        }

        if ($host === $base || ! str_ends_with($host, '.'.$base)) {
            throw self::invalid();
        }

        return $host;
    }

    public static function suggest(Application $application, string $environmentName): string
    {
        $base = self::baseDomain();

        if ($base === '') {
            throw self::invalid();
        }

        return $environmentName.'.'.$application->slug.'.'.$base;
    }

    public static function baseDomain(): string
    {
        return strtolower(trim((string) config('deployflow.deploy.base_domain', 'apps.deployflow.test'), '.'));
    }

    private static function invalid(): ValidationException
    {
        return ValidationException::withMessages([
            'public_host' => ['The public host must be a lowercase DNS name under the configured base domain.'],
        ]);
    }
}
