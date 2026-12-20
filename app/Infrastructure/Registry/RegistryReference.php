<?php

declare(strict_types=1);

namespace App\Infrastructure\Registry;

use App\Infrastructure\Registry\Exceptions\ImageReferenceInvalid;
use App\Infrastructure\Registry\Exceptions\RegistryNotAllowed;

/**
 * Parsed image reference: host, repository, and either a pinned digest
 * (`host/repo@sha256:<64hex>`) or a tag (`host/repo:<tag>`).
 *
 * The host must be in the configured allow-list (config
 * deployflow.registry.allowed_hosts); anything else is rejected before
 * any network call so a worker cannot make the control plane contact
 * arbitrary registries.
 */
final readonly class RegistryReference
{
    /**
     * @param  string|null  $digest  full `sha256:<64hex>` when digest-pinned, else null
     * @param  string|null  $tag  tag when tag-pinned, else null
     */
    public function __construct(
        public string $host,
        public string $repository,
        public ?string $digest,
        public ?string $tag,
    ) {}

    /**
     * The reference segment used in the registry manifests API
     * (`/v2/{repository}/manifests/{reference}`).
     */
    public function reference(): string
    {
        return $this->digest ?? $this->tag ?? '';
    }

    /**
     * @param  list<string>  $allowedHosts
     */
    public static function parse(string $reference, array $allowedHosts): self
    {
        $matched = preg_match(
            '#^([^@\s/]+)/([a-z0-9]+(?:[._/-]+[a-z0-9]+)*)(?:@sha256:([0-9a-f]{64})|:([A-Za-z0-9_][A-Za-z0-9._-]{0,127}))$#',
            $reference,
            $matches,
        );

        if ($matched !== 1) {
            throw new ImageReferenceInvalid('The image reference is malformed.');
        }

        $host = $matches[1];
        $repository = $matches[2];
        $digestHex = ($matches[3] ?? '') !== '' ? $matches[3] : null;
        $tag = ($matches[4] ?? '') !== '' ? $matches[4] : null;

        if (preg_match('/^[A-Za-z0-9.-]+(:[0-9]+)?$/', $host) !== 1) {
            throw new ImageReferenceInvalid('The image reference host is malformed.');
        }

        $normalizedHost = strtolower($host);
        $allowed = array_map(
            static fn (string $allowedHost): string => strtolower(trim($allowedHost)),
            $allowedHosts,
        );

        if (! in_array($normalizedHost, $allowed, true)) {
            throw new RegistryNotAllowed('The registry host is not allowed.');
        }

        return new self(
            host: $normalizedHost,
            repository: $repository,
            digest: $digestHex !== null ? 'sha256:'.$digestHex : null,
            tag: $tag,
        );
    }
}
