<?php

declare(strict_types=1);

namespace App\Infrastructure\Execution;

/**
 * Generates per-worker HMAC secrets (SECURITY §Worker authentication):
 * 32 random bytes, base64url-encoded, `dfw_` prefixed. The plaintext is
 * returned exactly once at registration; only the encrypted cast copy and
 * the 12-char lookup prefix are stored.
 */
final class WorkerSecretGenerator
{
    public function generate(): string
    {
        return 'dfw_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public function prefixFor(string $secret): string
    {
        return substr($secret, 0, 12);
    }
}
