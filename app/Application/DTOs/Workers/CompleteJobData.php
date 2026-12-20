<?php

declare(strict_types=1);

namespace App\Application\DTOs\Workers;

final readonly class CompleteJobData
{
    /**
     * @param  list<string>  $stepNames  reported succeeded step names (clone|build|push)
     */
    public function __construct(
        public string $leaseToken,
        public string $imageUri,
        public string $imageDigest,
        public ?string $manifestSha256,
        public array $stepNames,
    ) {}
}
