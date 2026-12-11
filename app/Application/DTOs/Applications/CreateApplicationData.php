<?php

declare(strict_types=1);

namespace App\Application\DTOs\Applications;

/**
 * Input for creating an application.
 */
final readonly class CreateApplicationData
{
    /**
     * @param  array<string, mixed>  $buildConfiguration
     */
    public function __construct(
        public string $repositoryId,
        public string $name,
        public ?string $slug = null,
        public ?string $description = null,
        public ?string $framework = null,
        public array $buildConfiguration = [],
        public string $healthCheckPath = '/health',
        public ?int $healthCheckPort = null,
    ) {}
}
