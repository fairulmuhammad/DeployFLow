<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentStep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeploymentStep>
 */
class DeploymentStepFactory extends Factory
{
    /**
     * The model this factory builds.
     *
     * @var class-string<DeploymentStep>
     */
    protected $model = DeploymentStep::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'deployment_id' => Deployment::factory(),
            'name' => DeploymentStepName::Clone,
            'attempt' => 1,
            'status' => DeploymentStepStatus::Queued,
            'started_at' => null,
            'finished_at' => null,
            'error_code' => null,
            'metadata' => [],
        ];
    }
}
