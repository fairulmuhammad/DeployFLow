<?php

declare(strict_types=1);

namespace App\Domain\Workers\Actions;

use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Tenancy\BelongsToOrganizationScope;
use App\Domain\Workers\Enums\WorkerFailureCode;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Models\WorkerJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Lease reaper (STATE-MACHINES §3/§8 lease slice): expired leased/running
 * jobs with attempts remaining requeue with backoff; exhausted jobs fail
 * with WORKER_LOST and fail their deployment. Idempotent; batch-limited
 * per run. Full reconciliation (stuck deployments, releases) is DF-021.
 */
final class ReapExpiredLeases
{
    public function execute(int $limit = 100): int
    {
        return DB::transaction(function () use ($limit): int {
            $now = CarbonImmutable::now();

            $jobs = WorkerJob::query()
                ->withoutGlobalScope(BelongsToOrganizationScope::class)
                ->whereIn('status', [WorkerJobStatus::Leased->value, WorkerJobStatus::Running->value])
                ->where('lease_expires_at', '<=', $now)
                ->orderBy('lease_expires_at')
                ->orderBy('id')
                ->limit($limit)
                ->lock('for update skip locked')
                ->get();

            $transitioned = 0;

            foreach ($jobs as $job) {
                if ($job->attempts < $job->max_attempts) {
                    $job->status = WorkerJobStatus::Queued;
                    $job->worker_id = null;
                    $job->lease_token = null;
                    $job->lease_expires_at = null;
                    $job->available_at = $now->addSeconds(WorkerJob::backoffSecondsFor($job->attempts));
                    $job->last_error_code = WorkerFailureCode::LeaseExpired->value;
                } else {
                    $job->status = WorkerJobStatus::Failed;
                    $job->lease_token = null;
                    $job->lease_expires_at = null;
                    $job->last_error_code = WorkerFailureCode::WorkerLost->value;

                    $this->failDeployment($job, $now);
                }

                $job->save();
                $transitioned++;
            }

            return $transitioned;
        });
    }

    private function failDeployment(WorkerJob $job, CarbonImmutable $now): void
    {
        DB::table('deployments')
            ->where('id', $job->deployment_id)
            ->whereNotIn('status', [
                DeploymentStatus::Succeeded->value,
                DeploymentStatus::Failed->value,
                DeploymentStatus::Cancelled->value,
            ])
            ->update([
                'status' => DeploymentStatus::Failed->value,
                'failure_code' => WorkerFailureCode::WorkerLost->value,
                'failure_reason' => 'Worker lease expired after maximum attempts.',
                'finished_at' => $now,
                'updated_at' => $now,
            ]);
    }
}
