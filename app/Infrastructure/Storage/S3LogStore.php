<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use DateTimeInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * LogStore backed by a Laravel Storage disk (default `s3`, selected via
 * `deployflow.logs.disk` / LOG_DISK).
 *
 * temporaryUrl() requires a disk that supports signed URLs (s3); a local
 * disk will raise from the underlying adapter, which is intentional —
 * production log reads must never fall back to unsigned URLs.
 */
final class S3LogStore implements LogStore
{
    public function __construct(
        private readonly string $disk = 's3',
    ) {}

    public function put(string $key, string $content): void
    {
        $this->filesystem()->put($key, $content);
    }

    public function get(string $key): ?string
    {
        return $this->filesystem()->get($key);
    }

    public function delete(string $key): void
    {
        $this->filesystem()->delete($key);
    }

    public function temporaryUrl(string $key, DateTimeInterface $expiresAt): string
    {
        return $this->filesystem()->temporaryUrl($key, $expiresAt);
    }

    private function filesystem(): Filesystem
    {
        return Storage::disk($this->disk);
    }
}
