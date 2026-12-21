<?php

declare(strict_types=1);

namespace App\Domain\Audit\Actions;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Organizations\Models\Organization;
use App\Infrastructure\Audit\AuditRecorder;

/**
 * FT-02 (DF-031): exactly one `deployment.failed` audit row per
 * deployment failure, written inside the caller's failure
 * transaction next to the DF-029 notification funnel (worker /fail,
 * lease-expiry exhaustion, registry verification failure).
 *
 * Metadata carries ids and the failure code only — never the
 * worker-reported reason (free text, redacted elsewhere but not
 * audit-safe). Actor is system: the worker identity that reported
 * the failure is recorded in metadata (`worker_job_id`); the
 * `worker` actor_type gap is tracked for DF-032/033.
 */
final class AuditDeploymentFailed
{
    public function __construct(
        private readonly AuditRecorder $audits,
    ) {}

    public function execute(Deployment $deployment, string $failureCode, string $source, ?string $workerJobId = null): void
    {
        // Fail-closed (DF-031 review): withTrashed + findOrFail matches
        // the deployment.succeeded path in CompleteJob. A plain find()
        // returned null for soft-deleted organizations and silently
        // dropped the audit row while the failure committed.
        $organization = Organization::query()->withTrashed()->findOrFail($deployment->organization_id);

        $this->audits->record(
            $organization,
            null,
            AuditAction::DeploymentFailed,
            'Deployment',
            (string) $deployment->getKey(),
            [
                'failure_code' => $failureCode,
                'trigger_type' => $deployment->trigger_type->value,
                'source' => $source,
                'worker_job_id' => $workerJobId,
            ],
        );
    }
}
