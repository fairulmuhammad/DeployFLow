<?php

declare(strict_types=1);

namespace App\Application\DTOs\Secrets;

/**
 * One write-only variable entry in an upsert request.
 *
 * Contains plaintext by design; never serialize or log this object (I-4).
 */
final readonly class UpsertEnvironmentVariableData
{
    public function __construct(
        public string $key,
        public string $value,
        public bool $isSecret,
    ) {}
}
