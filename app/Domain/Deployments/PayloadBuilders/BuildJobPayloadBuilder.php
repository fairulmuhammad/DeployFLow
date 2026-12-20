<?php

declare(strict_types=1);

namespace App\Domain\Deployments\PayloadBuilders;

use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Workers\Exceptions\StateConflict;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * Builds the stored job-specific build payload (workers/contracts
 * build-job shape; the claim envelope is synthesized by ClaimJob).
 *
 * Deterministic defaults (WORKER-CONTRACTS §5): dockerfile_path/context
 * from the application's build_configuration (Dockerfile / '.' when
 * unset), target null, platforms ['linux/amd64'], build_args {} (never
 * environment-derived, SEC-14), cache scope "{application slug}-{first
 * 8 chars of organization id}" (fixture-style, deterministic per org),
 * limits cpu 2 / memory 2048 / disk 10240 / timeout from
 * deployflow.limits.build_timeout_seconds clamped to the contract max.
 * Image repository is the configured registry repository_prefix +
 * '/' + application slug; tag is df-{deployment short}-{commit short}.
 *
 * The payload also carries top-level outbox_id (the outbox row that
 * dispatched this job) so consumers dedupe on it; ClaimJob strips it
 * before the payload leaves the control plane (the contract schema is
 * additionalProperties:false at the top level).
 */
final class BuildJobPayloadBuilder
{
    public function __construct(
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Deployment $deployment, string $outboxId): array
    {
        $application = Application::query()
            ->whereKey($deployment->application_id)
            ->where('organization_id', $deployment->organization_id)
            ->firstOrFail();

        $repository = Repository::query()
            ->whereKey($application->repository_id)
            ->where('organization_id', $deployment->organization_id)
            ->firstOrFail();

        $installation = GitHubInstallation::query()
            ->whereKey($repository->github_installation_id)
            ->where('organization_id', $deployment->organization_id)
            ->first();

        if ($installation === null) {
            throw new StateConflict('The application repository has no GitHub installation.');
        }

        $buildConfiguration = $application->build_configuration;
        $dockerfilePath = $buildConfiguration['dockerfile_path'] ?? null;
        $context = $buildConfiguration['context'] ?? null;
        $prefix = trim((string) $this->config->get('deployflow.registry.repository_prefix', 'deployflow'), '/');
        $timeout = (int) $this->config->get('deployflow.limits.build_timeout_seconds', 1200);
        $maxTimeout = (int) $this->config->get('deployflow.limits.build_max_timeout_seconds', 3600);

        return [
            'outbox_id' => $outboxId,
            'source' => [
                'provider' => 'github',
                'installation_id' => (int) $installation->installation_id,
                'repository' => $repository->full_name,
                'commit_sha' => $deployment->commit_sha,
                'ref' => 'refs/heads/'.$deployment->branch,
            ],
            'build' => [
                'dockerfile_path' => is_string($dockerfilePath) && $dockerfilePath !== '' ? $dockerfilePath : 'Dockerfile',
                'context' => is_string($context) && $context !== '' ? $context : '.',
                'target' => null,
                'platforms' => ['linux/amd64'],
                'build_args' => (object) [],
                'cache' => [
                    'enabled' => true,
                    'scope' => $application->slug.'-'.substr($deployment->organization_id, 0, 8),
                ],
            ],
            'image' => [
                'registry' => (string) $this->config->get('deployflow.registry.host', 'registry.local:5000'),
                'repository' => $prefix === '' ? $application->slug : $prefix.'/'.$application->slug,
                'tag' => 'df-'.substr($deployment->id, 0, 8).'-'.substr($deployment->commit_sha, 0, 7),
            ],
            'limits' => [
                'cpu' => 2,
                'memory_mb' => 2048,
                'disk_mb' => 10240,
                'timeout_seconds' => max(1, min($timeout, max(1, $maxTimeout))),
            ],
            'callback' => [
                'base_url' => (string) $this->config->get('app.url', 'http://localhost'),
            ],
        ];
    }
}
