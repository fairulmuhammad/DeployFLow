<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use DateTimeInterface;
use RuntimeException;

/**
 * In-memory LogStore for tests. Bind with
 * `app->instance(LogStore::class, $fake)` in tests.
 *
 * temporaryUrl() returns a deterministic fake signed URL embedding the
 * key and expiry so tests can assert the TTL wiring without S3.
 */
final class FakeLogStore implements LogStore
{
    /** @var array<string, string> */
    public array $objects = [];

    /**
     * Test rig: when set, delete() of this exact key throws, simulating a
     * storage outage mid-prune. Set back to null to clear the failure.
     */
    public ?string $failDeleteForKey = null;

    public function put(string $key, string $content): void
    {
        $this->objects[$key] = $content;
    }

    public function get(string $key): ?string
    {
        return $this->objects[$key] ?? null;
    }

    public function delete(string $key): void
    {
        if ($this->failDeleteForKey === $key) {
            throw new RuntimeException('Simulated storage delete failure.');
        }

        unset($this->objects[$key]);
    }

    public function temporaryUrl(string $key, DateTimeInterface $expiresAt): string
    {
        return 'https://logs.test/'.$key.'?expires='.$expiresAt->getTimestamp().'&signature=fake';
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->objects);
    }

    public function count(): int
    {
        return count($this->objects);
    }
}
