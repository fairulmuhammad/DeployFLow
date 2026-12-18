<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Workers\Enums\WorkerStatus;
use App\Domain\Workers\Enums\WorkerType;
use App\Domain\Workers\Models\Worker;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Worker>
 */
class WorkerFactory extends Factory
{
    /**
     * The model this factory builds.
     *
     * @var class-string<Worker>
     */
    protected $model = Worker::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'build-'.Str::lower(Str::random(8)),
            'type' => WorkerType::Build,
            'status' => WorkerStatus::Online,
            'version' => '0.1.0',
            'capabilities' => ['buildkit' => 'rootless', 'platforms' => ['linux/amd64']],
            'labels' => [],
            'max_concurrency' => 1,
            'last_heartbeat_at' => now(),
        ];
    }

    public function deploy(): static
    {
        return $this->state(fn (array $attributes): array => [
            'name' => 'deploy-'.Str::lower(Str::random(8)),
            'type' => WorkerType::Deploy,
            'capabilities' => [],
        ]);
    }

    public function offline(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => WorkerStatus::Offline,
        ]);
    }

    public function draining(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => WorkerStatus::Draining,
        ]);
    }

    public function staleHeartbeat(): static
    {
        return $this->state(fn (array $attributes): array => [
            'last_heartbeat_at' => now()->subMinutes(5),
        ]);
    }
}
