<?php

declare(strict_types=1);

namespace App\Infrastructure\GitHub;

/**
 * Verify GitHub webhook `X-Hub-Signature-256` over the raw request body.
 *
 * Never log or persist the signature or raw body. A missing/empty app secret,
 * malformed signature, or body mutation fails closed.
 */
final class WebhookVerifier
{
    private const string SIGNATURE_PREFIX = 'sha256=';

    public function verify(string $rawBody, ?string $signature): bool
    {
        $secret = (string) config('deployflow.github.webhook_secret', '');

        if ($secret === '' || ! is_string($signature) || ! str_starts_with($signature, self::SIGNATURE_PREFIX)) {
            return false;
        }

        $expected = self::SIGNATURE_PREFIX.hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expected, $signature);
    }
}
