<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Deployments\Models\Deployment;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerJob;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @extends Factory<WorkerJob>
 */
class WorkerJobFactory extends Factory
{
    /**
     * The model this factory builds.
     *
     * @var class-string<WorkerJob>
     */
    protected $model = WorkerJob::class;

    /**
     * Job-specific build payload from the DF-015 claim-build fixture
     * (envelope fields are synthesized at claim time).
     *
     * @return array<string, mixed>
     */
    public static function buildPayload(): array
    {
        return [
            'source' => [
                'provider' => 'github',
                'installation_id' => 12345678,
                'repository' => 'acme/api',
                'commit_sha' => '0123456789abcdef0123456789abcdef01234567',
                'ref' => 'refs/heads/main',
            ],
            'build' => [
                'dockerfile_path' => 'Dockerfile',
                'context' => '.',
                'target' => null,
                'platforms' => ['linux/amd64'],
                'build_args' => ['NODE_ENV' => 'production'],
                'cache' => ['enabled' => true, 'scope' => 'app-0192e000'],
            ],
            'image' => [
                'registry' => 'registry.local:5000',
                'repository' => 'acme/api',
                'tag' => 'df-0192f101-0123456',
            ],
            'limits' => [
                'cpu' => 2,
                'memory_mb' => 2048,
                'disk_mb' => 10240,
                'timeout_seconds' => 1200,
            ],
            'callback' => ['base_url' => 'https://deployflow.internal'],
        ];
    }

    /**
     * Job-specific deploy payload from the DF-015 claim-deploy fixture.
     *
     * @return array<string, mixed>
     */
    public static function deployPayload(): array
    {
        return [
            'environment' => [
                'id' => '0192e100-0005-4005-8005-000000000005',
                'name' => 'staging',
                'public_host' => 'api.staging.apps.deployflow.test',
            ],
            'image' => [
                'uri' => 'registry.local:5000/acme/api@sha256:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef',
                'digest' => 'sha256:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef',
            ],
            'runtime' => [
                'container_port' => 8080,
                'env_keys' => ['APP_ENV', 'DATABASE_URL'],
                'resources' => ['cpu' => 1.0, 'memory_mb' => 512, 'pids' => 256],
                'read_only_rootfs' => false,
                'user' => '10001:10001',
            ],
            'health' => [
                'path' => '/health',
                'port' => 8080,
                'interval_seconds' => 5,
                'timeout_seconds' => 2,
                'retries' => 12,
                'startup_grace_seconds' => 10,
                'success_statuses' => [200, 204],
            ],
            'strategy' => [
                'type' => 'blue_green',
                'slots' => ['blue', 'green'],
                'previous_release' => null,
            ],
            'callback' => ['base_url' => 'https://deployflow.internal'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'deployment_id' => Deployment::factory(),
            'worker_id' => null,
            'job_type' => WorkerJobType::Build,
            'status' => WorkerJobStatus::Queued,
            'payload' => self::buildPayload(),
            'attempts' => 0,
            'max_attempts' => 3,
            'available_at' => now(),
            'lease_expires_at' => null,
            'lease_token' => null,
            'last_error_code' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (WorkerJob $job): void {
            // Keep the composite FK pair coherent with the deployment.
            // Query builder (not Eloquent) avoids the tenant global scope.
            $organizationId = DB::table('deployments')
                ->where('id', $job->deployment_id)
                ->value('organization_id');

            if (is_string($organizationId)) {
                $job->organization_id = $organizationId;
            }
        });
    }

    public function deployJob(): static
    {
        return $this->state(fn (array $attributes): array => [
            'job_type' => WorkerJobType::Deploy,
            'payload' => self::deployPayload(),
            'max_attempts' => 2,
        ]);
    }

    public function leasedBy(Worker $worker, ?string $leaseToken = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => WorkerJobStatus::Leased,
            'worker_id' => $worker->id,
            'lease_token' => $leaseToken ?? (string) Str::uuid(),
            'lease_expires_at' => now()->addSeconds(90),
            'attempts' => 1,
        ]);
    }

    public function expiredLease(): static
    {
        return $this->state(fn (array $attributes): array => [
            'lease_expires_at' => now()->subMinute(),
        ]);
    }
}
