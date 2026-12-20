<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Deployments\Enums\ReleaseSlot;
use App\Domain\Deployments\Enums\ReleaseStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\Release;
use App\Domain\Organizations\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * @extends Factory<Release>
 */
class ReleaseFactory extends Factory
{
    /**
     * The model this factory builds.
     *
     * @var class-string<Release>
     */
    protected $model = Release::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $digest = 'sha256:'.fake()->sha256();

        return [
            'organization_id' => Organization::factory(),
            'deployment_id' => Deployment::factory(),
            'environment_id' => null,
            'image_uri' => 'registry.local:5000/deployflow/app@'.$digest,
            'image_digest' => $digest,
            'slot' => ReleaseSlot::Green,
            'status' => ReleaseStatus::Inactive,
            'activated_at' => null,
            'deactivated_at' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Release $release): void {
            // Keep the composite FK triple coherent with the deployment.
            // Query builder (not Eloquent) avoids the tenant global scope.
            $deployment = DB::table('deployments')
                ->where('id', $release->deployment_id)
                ->first(['organization_id', 'environment_id', 'image_uri', 'image_digest']);

            if ($deployment !== null) {
                $release->organization_id = $deployment->organization_id;
                $release->environment_id = $deployment->environment_id;

                if (is_string($deployment->image_uri) && $deployment->image_uri !== ''
                    && is_string($deployment->image_digest) && $deployment->image_digest !== '') {
                    $release->image_uri = $deployment->image_uri;
                    $release->image_digest = $deployment->image_digest;
                }
            }
        });
    }

    public function active(ReleaseSlot $slot = ReleaseSlot::Green): static
    {
        return $this->state(fn (array $attributes): array => [
            'slot' => $slot,
            'status' => ReleaseStatus::Active,
            'activated_at' => now(),
            'deactivated_at' => null,
        ]);
    }
}
