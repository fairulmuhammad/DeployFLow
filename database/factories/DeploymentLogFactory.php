<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeploymentLog>
 */
class DeploymentLogFactory extends Factory
{
    /**
     * The model this factory builds.
     *
     * @var class-string<DeploymentLog>
     */
    protected $model = DeploymentLog::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $sequence = fake()->unique()->numberBetween(0, 1_000_000);

        return [
            'deployment_id' => Deployment::factory(),
            'step_id' => null,
            'sequence' => $sequence,
            'storage_key' => 'org/factory/deployments/factory/build/'.$sequence.'.log',
            'size_bytes' => fake()->numberBetween(0, 65536),
            'created_at' => now(),
        ];
    }
}
