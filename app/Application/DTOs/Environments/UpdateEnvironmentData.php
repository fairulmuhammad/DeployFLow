<?php

declare(strict_types=1);

namespace App\Application\DTOs\Environments;

final readonly class UpdateEnvironmentData
{
    public function __construct(
        public string $name,
        public string $branch,
        public bool $isAutoDeploy,
        public string $status,
        public ?string $publicHost = null,
        public ?string $healthCheckPath = null,
        public ?int $healthCheckPort = null,
    ) {}
}
