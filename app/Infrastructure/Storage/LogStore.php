<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use App\Domain\Deployments\Models\DeploymentLog;
use DateTimeInterface;

/**
 * Object storage for deployment log chunks (DF-020). PostgreSQL stores
 * only the chunk index ({@see DeploymentLog});
 * content lives behind this interface on the configured disk
 * (`deployflow.logs.disk`, default `s3`).
 *
 * Implementations must never log content passed to put().
 */
interface LogStore
{
    public function put(string $key, string $content): void;

    public function get(string $key): ?string;

    public function delete(string $key): void;

    public function temporaryUrl(string $key, DateTimeInterface $expiresAt): string;
}
