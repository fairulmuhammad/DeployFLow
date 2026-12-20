<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Identity\Models\User;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Organizations\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Notification>
 */
class NotificationFactory extends Factory
{
    /**
     * The model this factory builds.
     *
     * @var class-string<Notification>
     */
    protected $model = Notification::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'user_id' => User::factory(),
            'type' => 'deployment.failed',
            'data' => [
                'deployment_id' => (string) Str::uuid7(),
                'environment_id' => (string) Str::uuid7(),
                'application_id' => (string) Str::uuid7(),
                'status' => 'failed',
                'failure_code' => 'BUILD_FAILED',
            ],
            'read_at' => null,
        ];
    }

    public function forUser(User $user): static
    {
        return $this->state(['user_id' => $user->getKey()]);
    }

    public function read(): static
    {
        return $this->state(['read_at' => now()]);
    }
}
