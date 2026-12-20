<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeploymentEvent>
 */
class DeploymentEventFactory extends Factory
{
    /**
     * @var class-string<DeploymentEvent>
     */
    protected $model = DeploymentEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'deployment_id' => Deployment::factory(),
            'sequence' => fake()->unique()->numberBetween(1, 1_000_000),
            'type' => 'status_changed',
            'message' => 'queued → cloning',
            'metadata' => ['from' => 'queued', 'to' => 'cloning'],
            'created_at' => now(),
        ];
    }
}
