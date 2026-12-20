<?php

declare(strict_types=1);

namespace App\Domain\Deployments\PayloadBuilders;

use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Enums\ReleaseStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\Release;
use App\Domain\Environments\Models\Environment;
use App\Domain\Secrets\Models\EnvironmentVariable;
use App\Domain\Workers\Exceptions\StateConflict;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * Builds the stored job-specific deploy payload (workers/contracts
 * deploy-job shape; the claim envelope is synthesized by ClaimJob).
 *
 * Resolution (WORKER-CONTRACTS §5/§6, DATA-MODEL §6):
 *  - container_port: application build_configuration.container_port,
 *    else application health_check_port, else 8080.
 *  - health port: environment health_check_port, else application
 *    health_check_port, else the container port.
 *  - health path: environment health_check_path, else application
 *    health_check_path, else '/health'.
 *  - env_keys: NAMES ONLY of this environment's variables, ordered by
 *    key. Values are never selected (I-4) and arrive later via the
 *    config fetch.
 *  - health timings from deployflow.health; success_statuses [200, 204].
 *  - strategy blue_green with previous_release resolved from the
 *    environment's active release (DF-025), or null when none exists.
 *
 * The payload also carries top-level outbox_id for consumer dedupe;
 * ClaimJob strips it before dispatch (see BuildJobPayloadBuilder).
 */
final class DeployJobPayloadBuilder
{
    public function __construct(
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Deployment $deployment, string $outboxId): array
    {
        if ($deployment->image_uri === null || $deployment->image_uri === ''
            || $deployment->image_digest === null || $deployment->image_digest === '') {
            throw new StateConflict('A deploy job requires a persisted image uri and digest.');
        }

        $application = Application::query()
            ->whereKey($deployment->application_id)
            ->where('organization_id', $deployment->organization_id)
            ->firstOrFail();

        $environment = Environment::query()
            ->whereKey($deployment->environment_id)
            ->where('organization_id', $deployment->organization_id)
            ->firstOrFail();

        $configuredPort = $application->build_configuration['container_port'] ?? null;
        $containerPort = is_int($configuredPort) && $configuredPort >= 1 && $configuredPort <= 65535
            ? $configuredPort
            : ($application->health_check_port ?? 8080);

        $healthPort = $environment->health_check_port ?? $application->health_check_port ?? $containerPort;
        $healthPath = $environment->health_check_path ?? $application->health_check_path ?? '/health';

        if ($healthPath === '') {
            $healthPath = '/health';
        }

        $activeRelease = Release::query()
            ->where('organization_id', $deployment->organization_id)
            ->where('environment_id', $environment->id)
            ->where('status', ReleaseStatus::Active->value)
            ->first();

        /** @var list<string> $envKeys */
        $envKeys = EnvironmentVariable::query()
            ->where('organization_id', $deployment->organization_id)
            ->where('environment_id', $environment->id)
            ->orderBy('key')
            ->pluck('key')
            ->all();

        return [
            'outbox_id' => $outboxId,
            'environment' => [
                'id' => $environment->id,
                'name' => $environment->name,
                'public_host' => $environment->public_host ?? $environment->name,
            ],
            'image' => [
                'uri' => $deployment->image_uri,
                'digest' => $deployment->image_digest,
            ],
            'runtime' => [
                'container_port' => $containerPort,
                'env_keys' => $envKeys,
                'resources' => ['cpu' => 1.0, 'memory_mb' => 512, 'pids' => 256],
                'read_only_rootfs' => false,
                'user' => '10001:10001',
            ],
            'health' => [
                'path' => $healthPath,
                'port' => $healthPort,
                'interval_seconds' => (int) $this->config->get('deployflow.health.interval_seconds', 5),
                'timeout_seconds' => (int) $this->config->get('deployflow.health.timeout_seconds', 2),
                'retries' => (int) $this->config->get('deployflow.health.retries', 12),
                'startup_grace_seconds' => (int) $this->config->get('deployflow.health.startup_grace_seconds', 10),
                'success_statuses' => [200, 204],
            ],
            'strategy' => [
                'type' => 'blue_green',
                'slots' => ['blue', 'green'],
                'previous_release' => $activeRelease === null ? null : [
                    'release_id' => $activeRelease->id,
                    'slot' => $activeRelease->slot->value,
                    'image_uri' => $activeRelease->image_uri,
                ],
            ],
            'callback' => [
                'base_url' => (string) $this->config->get('app.url', 'http://localhost'),
            ],
        ];
    }
}
