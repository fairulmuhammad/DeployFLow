<?php

declare(strict_types=1);

namespace App\Domain\Workers\Actions;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Secrets\Models\EnvironmentVariable;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Exceptions\StateConflict;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Support\LeaseGuard;
use App\Infrastructure\Audit\AuditRecorder;
use Illuminate\Support\Facades\DB;

/**
 * GET /internal/jobs/{job}/config (WORKER-CONTRACTS §7, DF-022).
 *
 * Deploy/rollback jobs only; the authenticated worker must hold the
 * job's live lease (uniform 409 LEASE_LOST). A GET carries no lease
 * token body/header in the contract, so holding is verified as:
 * signature-authenticated worker id == job.worker_id, job in a
 * live-lease status, and lease_expires_at in the future
 * (LeaseGuard::assertLiveLeaseHolder).
 *
 * Returns decrypted runtime env values (restricted to the payload's
 * runtime.env_keys when present), the payload health block, and the
 * container port. Values are returned to the lease holder only, never
 * logged; the access is audited with env KEYS only
 * (worker.config_access). The response carries Cache-Control: no-store
 * (set by the controller).
 *
 * @return array{env: object, health: array<string, mixed>, container_port: int}
 */
final class GetJobConfig
{
    public function __construct(
        private readonly LeaseGuard $leaseGuard,
        private readonly AuditRecorder $auditRecorder,
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * @return array{env: object, health: array<string, mixed>, container_port: int}
     */
    public function execute(Worker $worker, string $jobId): array
    {
        return DB::transaction(function () use ($worker, $jobId): array {
            $job = $this->leaseGuard->lockJob($jobId);
            $this->leaseGuard->assertLiveLeaseHolder($worker, $job);

            if ($job->job_type !== WorkerJobType::Deploy && $job->job_type !== WorkerJobType::Rollback) {
                throw new StateConflict('Runtime config is only available for deploy jobs.');
            }

            $deployment = $this->leaseGuard->lockDeployment($job);
            $payload = $job->payload;

            // Fail closed on malformed payloads instead of emitting a
            // schema-invalid response (config-response requires port ≥ 1
            // and a health block).
            $health = $payload['health'] ?? null;

            if (! is_array($health) || $health === []) {
                throw new StateConflict('The job payload has no valid health configuration.');
            }

            $containerPort = $payload['runtime']['container_port'] ?? null;

            if (! is_int($containerPort) || $containerPort < 1 || $containerPort > 65535) {
                throw new StateConflict('The job payload has no valid container port.');
            }

            // Tenant scope for the read + audit, restored afterwards
            // (worker callbacks are platform-scoped; the scoped instance
            // must not leak if this action is ever invoked off-request).
            return $this->tenantContext->run($deployment->organization_id, function () use ($job, $deployment, $payload, $health, $containerPort): array {
                $allowedKeys = $this->envKeysFilter($payload);

                /** @var array<string, string> $env */
                $env = [];

                if ($allowedKeys !== []) {
                    $variables = EnvironmentVariable::query()
                        ->where('organization_id', $deployment->organization_id)
                        ->where('environment_id', $deployment->environment_id)
                        ->orderBy('key')
                        ->get();

                    foreach ($variables as $variable) {
                        if (! in_array($variable->key, $allowedKeys, true)) {
                            continue;
                        }

                        $env[$variable->key] = $variable->plainValue();
                    }
                }

                $organization = Organization::query()->findOrFail($deployment->organization_id);
                $this->auditRecorder->record(
                    $organization,
                    null,
                    AuditAction::WorkerConfigAccess,
                    'WorkerJob',
                    $job->id,
                    [
                        'env_keys' => array_keys($env),
                        'job_type' => $job->job_type->value,
                        'worker_id' => $job->worker_id,
                    ],
                );

                return [
                    // (object): an empty env must encode as JSON {} not []
                    // (config-response contract: env is an object).
                    'env' => (object) $env,
                    'health' => $health,
                    'container_port' => $containerPort,
                ];
            });
        });
    }

    /**
     * Fail-closed env filter: only a non-empty list of usable key names
     * widens the response. Missing/malformed/empty env_keys (including a
     * payload built when the environment had zero variables) yields NO
     * secrets — never "all variables" (DF-022 review).
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function envKeysFilter(array $payload): array
    {
        $keys = $payload['runtime']['env_keys'] ?? null;

        if (! is_array($keys)) {
            return [];
        }

        $filter = [];

        foreach ($keys as $key) {
            if (is_string($key) && $key !== '') {
                $filter[] = $key;
            }
        }

        return $filter;
    }
}
