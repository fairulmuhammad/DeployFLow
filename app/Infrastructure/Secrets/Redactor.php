<?php

declare(strict_types=1);

namespace App\Infrastructure\Secrets;

/**
 * Control-plane redaction for log lines and structured context.
 *
 * Exact values from the current environment are replaced first, then known
 * token shapes from docs/SECURITY.md §5. The worker applies the same rules
 * before upload (DF-015+); this class is the control-plane half.
 */
final class Redactor
{
    public const MASK = '[REDACTED]';

    /**
     * @param  array<int, string>  $exactValues
     */
    public function redact(string $text, array $exactValues = []): string
    {
        $redacted = $text;

        // Longer values first so a shorter value that is a prefix of a longer
        // one cannot leave the longer value's tail in the output.
        $values = array_values(array_unique(array_filter(
            $exactValues,
            static fn (string $value): bool => $value !== '',
        )));
        usort($values, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($values as $value) {
            $redacted = str_replace($value, self::MASK, $redacted);
        }

        $redacted = (string) preg_replace(
            '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?-----END [A-Z0-9 ]*PRIVATE KEY-----/s',
            self::MASK,
            $redacted,
        );

        $redacted = (string) preg_replace(
            '/\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{20,}\b/',
            self::MASK,
            $redacted,
        );

        $redacted = (string) preg_replace(
            '/\bgithub_pat_[A-Za-z0-9_]{20,}\b/',
            self::MASK,
            $redacted,
        );

        $redacted = (string) preg_replace(
            '/\bAKIA[0-9A-Z]{16}\b/',
            self::MASK,
            $redacted,
        );

        $redacted = (string) preg_replace(
            '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/',
            self::MASK,
            $redacted,
        );

        $redacted = (string) preg_replace(
            '/Bearer\s+[A-Za-z0-9\-._~+\/=]{8,}/i',
            'Bearer '.self::MASK,
            $redacted,
        );

        return (string) preg_replace_callback(
            '/((?:password|passwd|secret|token|api[_-]?key|authorization)\s*[=:]\s*)([^\s,;&"\']+)/i',
            static fn (array $matches): string => $matches[1].self::MASK,
            $redacted,
        );
    }

    /**
     * Recursively redact string values in a structured log context.
     *
     * @param  array<string, mixed>  $context
     * @param  array<int, string>  $exactValues
     * @return array<string, mixed>
     */
    public function redactArray(array $context, array $exactValues = []): array
    {
        foreach ($context as $key => $value) {
            if (is_string($value)) {
                $context[$key] = $this->redact($value, $exactValues);
            } elseif (is_array($value)) {
                /** @var array<string, mixed> $value */
                $context[$key] = $this->redactArray($value, $exactValues);
            }
        }

        return $context;
    }
}
