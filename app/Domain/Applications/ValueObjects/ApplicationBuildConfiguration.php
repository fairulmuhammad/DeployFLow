<?php

declare(strict_types=1);

namespace App\Domain\Applications\ValueObjects;

use Illuminate\Validation\ValidationException;

/**
 * Safe application build configuration for the DF-012 contract.
 *
 * Only repository-relative Dockerfile/context paths + container port are
 * accepted. No build args, environment-derived values, shell snippets, secrets,
 * absolute paths, or parent traversal are permitted.
 */
final readonly class ApplicationBuildConfiguration
{
    /** @var array<int, string> */
    private const ALLOWED_KEYS = ['dockerfile_path', 'context', 'container_port'];

    /**
     * @param  array<string, mixed>  $configuration
     * @return array<string, mixed>
     */
    public static function validate(array $configuration): array
    {
        $unknownKeys = array_diff(array_keys($configuration), self::ALLOWED_KEYS);

        if ($unknownKeys !== []) {
            throw ValidationException::withMessages([
                'build_configuration' => ['Unsupported build configuration fields: '.implode(', ', $unknownKeys).'.'],
            ]);
        }

        if (array_key_exists('dockerfile_path', $configuration)) {
            self::validateRelativePath(
                value: $configuration['dockerfile_path'],
                field: 'build_configuration.dockerfile_path',
                allowDot: false,
            );
        }

        if (array_key_exists('context', $configuration)) {
            self::validateRelativePath(
                value: $configuration['context'],
                field: 'build_configuration.context',
                allowDot: true,
            );
        }

        if (array_key_exists('container_port', $configuration)) {
            $port = $configuration['container_port'];

            if (! is_int($port) || $port < 1 || $port > 65535) {
                throw ValidationException::withMessages([
                    'build_configuration.container_port' => ['The build configuration.container port field must be an integer between 1 and 65535.'],
                ]);
            }
        }

        return $configuration;
    }

    private static function validateRelativePath(mixed $value, string $field, bool $allowDot): void
    {
        if (! is_string($value) || trim($value) === '' || str_contains($value, "\0")) {
            throw ValidationException::withMessages([$field => ['The field must be a non-empty repository-relative path.']]);
        }

        if ($value === '.') {
            if ($allowDot) {
                return;
            }

            throw ValidationException::withMessages([$field => ['The field must name a file inside the repository.']]);
        }

        if (
            str_starts_with($value, '/')
            || str_starts_with($value, '~')
            || str_starts_with($value, '\\')
            || str_contains($value, '\\')
            || preg_match('/^[A-Za-z]:/', $value) === 1
            || in_array('..', explode('/', $value), true)
        ) {
            throw ValidationException::withMessages([$field => ['The field must be a safe repository-relative path without parent traversal or absolute paths.']]);
        }
    }
}
