<?php

declare(strict_types=1);

namespace App\Application\DTOs\Workers;

use App\Domain\Deployments\Enums\ReleaseSlot;

final readonly class CompleteJobData
{
    /**
     * Union of the build-complete and deploy-complete shapes
     * (WORKER-CONTRACTS §5/§6). Exactly one shape is populated:
     * build sets imageUri/imageDigest/steps; deploy sets slot/
     * containerId/healthAttempts. CompleteJob branches on slot.
     *
     * @param  list<string>  $stepNames  reported succeeded step names (clone|build|push)
     */
    public function __construct(
        public string $leaseToken,
        public ?string $imageUri,
        public ?string $imageDigest,
        public ?string $manifestSha256,
        public array $stepNames,
        public ?ReleaseSlot $slot = null,
        public ?string $containerId = null,
        public ?int $healthAttempts = null,
    ) {}
}
