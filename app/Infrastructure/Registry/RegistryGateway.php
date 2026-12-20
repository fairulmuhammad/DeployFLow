<?php

declare(strict_types=1);

namespace App\Infrastructure\Registry;

use App\Infrastructure\Registry\Exceptions\ImageReferenceInvalid;
use App\Infrastructure\Registry\Exceptions\RegistryAuthFailed;
use App\Infrastructure\Registry\Exceptions\RegistryNotAllowed;
use App\Infrastructure\Registry\Exceptions\RegistryUnavailable;

/**
 * Verifies that a pushed image manifest exists in the registry (DF-019).
 * The control plane never trusts a worker-reported digest alone (I-5):
 * the registry-reported manifest digest must equal the reported digest
 * before a deployment may move pushing -> deploying.
 */
interface RegistryGateway
{
    /**
     * Resolve the registry-reported manifest digest for a reference.
     *
     * @param  string  $imageReference  digest-pinned image_uri or host/repository:tag
     * @return string|null manifest digest (sha256:...), or null when the manifest does not exist (404)
     *
     * @throws ImageReferenceInvalid malformed reference
     * @throws RegistryNotAllowed host not in the allow-list
     * @throws RegistryAuthFailed registry rejected credentials (401/403)
     * @throws RegistryUnavailable network failure / 5xx / other
     */
    public function resolveDigest(string $imageReference): ?string;
}
