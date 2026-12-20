<?php

declare(strict_types=1);

namespace App\Infrastructure\Registry;

use App\Infrastructure\Registry\Exceptions\RegistryAuthFailed;
use App\Infrastructure\Registry\Exceptions\RegistryUnavailable;

/**
 * Test fake for RegistryGateway. Bind with
 * `app->instance(RegistryGateway::class, $fake)` in tests.
 *
 * Usage:
 *   $fake = new FakeRegistryGateway();
 *   $fake->setDigest($imageUri, 'sha256:...');   // full URI, digest, or tag reference as key
 *   $fake->setDigest('sha256:...', null);        // manifest missing (404)
 *   $fake->failWithAuth();                       // resolveDigest throws RegistryAuthFailed
 *   $fake->failWithUnavailable();                // resolveDigest throws RegistryUnavailable
 *   $fake->failUnavailableTimes(2);              // next 2 calls throw unavailable, then normal resolution
 *   $fake->clearFailure();
 *
 * Lookups try, in order: the exact reference string, the digest pinned in
 * the reference, and the repository:tag / repository@digest tail. Unknown
 * references resolve to null (manifest missing).
 */
final class FakeRegistryGateway implements RegistryGateway
{
    /** @var array<string, string|null> */
    private array $digests = [];

    private ?string $failureMode = null;

    private int $unavailableCountdown = 0;

    /** @var list<string> */
    public array $calls = [];

    public ?string $lastReference = null;

    /**
     * @param  array<string, string|null>  $digests
     */
    public function __construct(array $digests = [])
    {
        $this->digests = $digests;
    }

    public function setDigest(string $reference, ?string $digest): void
    {
        $this->digests[$reference] = $digest;
    }

    /** Alias kept short for test setup. */
    public function set(string $reference, ?string $digest): void
    {
        $this->setDigest($reference, $digest);
    }

    public function failWithAuth(): void
    {
        $this->failureMode = 'auth';
    }

    public function failWithUnavailable(): void
    {
        $this->failureMode = 'unavailable';
    }

    /**
     * Queue transient RegistryUnavailable failures: the next $times
     * resolveDigest calls throw, subsequent calls resolve normally.
     * Used to exercise the CompleteJob bounded-retry path.
     */
    public function failUnavailableTimes(int $times): void
    {
        $this->unavailableCountdown = max(0, $times);
    }

    public function clearFailure(): void
    {
        $this->failureMode = null;
        $this->unavailableCountdown = 0;
    }

    public function resolveDigest(string $imageReference): ?string
    {
        $this->calls[] = $imageReference;
        $this->lastReference = $imageReference;

        if ($this->unavailableCountdown > 0) {
            $this->unavailableCountdown--;

            throw new RegistryUnavailable;
        }

        if ($this->failureMode === 'auth') {
            throw new RegistryAuthFailed;
        }

        if ($this->failureMode === 'unavailable') {
            throw new RegistryUnavailable;
        }

        if (array_key_exists($imageReference, $this->digests)) {
            return $this->digests[$imageReference];
        }

        // Digest-pinned URI: allow keying by the bare digest or repo tail.
        if (preg_match('/@?(sha256:[0-9a-f]{64})$/', $imageReference, $matches) === 1) {
            $digest = $matches[1];

            if (array_key_exists($digest, $this->digests)) {
                return $this->digests[$digest];
            }

            $atPos = strpos($imageReference, '@');

            if ($atPos !== false) {
                $tail = substr($imageReference, $atPos + 1);

                if (array_key_exists($tail, $this->digests)) {
                    return $this->digests[$tail];
                }
            }
        }

        return null;
    }
}
