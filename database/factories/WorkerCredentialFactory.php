<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerCredential;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WorkerCredential>
 */
class WorkerCredentialFactory extends Factory
{
    /**
     * The model this factory builds.
     *
     * @var class-string<WorkerCredential>
     */
    protected $model = WorkerCredential::class;

    /**
     * Fixed fake secret so tests can sign requests deterministically.
     */
    public const FAKE_SECRET = 'dfw_fixtureWorkerSecretValue00';

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'worker_id' => Worker::factory(),
            // Unique per row; tests sign with FAKE_SECRET regardless of prefix.
            'prefix' => 'dfw_'.Str::lower(Str::random(8)),
            'secret_encrypted' => self::FAKE_SECRET,
            'expires_at' => now()->addDays(180),
            'revoked_at' => null,
            'last_used_at' => null,
        ];
    }

    public function revoked(): static
    {
        return $this->state(fn (array $attributes): array => [
            'revoked_at' => now(),
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes): array => [
            'expires_at' => now()->subDay(),
        ]);
    }
}
