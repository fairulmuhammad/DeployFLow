<?php

declare(strict_types=1);

namespace App\Application\DTOs\Applications;

/**
 * Full replacement fields for an application update. Optional slugs and
 * descriptions are explicitly represented; repository + created_by are
 * immutable. `null` clears nullable description/framework/health port fields.
 */
final readonly class UpdateApplicationData
{
    /**
     * @param  array<string, mixed>  $buildConfiguration
     */
    public function __construct(
        public string $name,
        public string $slug,
        public ?string $description = null,
        public ?string $framework = null,
        public array $buildConfiguration = [],
        public string $healthCheckPath = '/health',
        public ?int $healthCheckPort = null,
    ) {}
}
