<?php

declare(strict_types=1);

namespace App\Domain\Workers\Actions;

use App\Application\DTOs\Workers\ClaimJobData;
use App\Domain\Tenancy\BelongsToOrganizationScope;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Enums\WorkerStatus;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Atomically lease the oldest claimable job (WORKER-CONTRACTS §4,
 * STATE-MACHINES §3): transactional `FOR UPDATE SKIP LOCKED` over queued,
 * available jobs whose type the worker declared AND is eligible for
 * (build workers: build; deploy workers: deploy/rollback), bounded by
 * min(claim capacity, worker max_concurrency) minus live leases. Draining
 * workers and exhausted capacity claim nothing (204 at the controller).
 *
 * Platform-scoped by design: the tenant global scope is bypassed and
 * ownership is enforced here (worker_id + fresh lease token), never by
 * tenant context.
 */
final class ClaimJob
{
    /**
     * @return array<string, mixed>|null The composed contract payload, or null when nothing is claimable.
     */
    public function execute(Worker $worker, ClaimJobData $data): ?array
    {
        if ($worker->status === WorkerStatus::Draining) {
            return null;
        }

        $eligible = array_values(array_filter(
            $data->types,
            static fn (WorkerJobType $type): bool => in_array($type, WorkerJobType::forWorkerType($worker->type), true),
        ));

        if ($eligible === []) {
            return null;
        }

        return DB::transaction(function () use ($worker, $data, $eligible): ?array {
            // Serialize same-worker claims: lock the worker row so the
            // capacity count below cannot race a concurrent claim by the
            // same worker (different workers are already serialized by
            // SKIP LOCKED on the job rows). Re-read draining/max_concurrency
            // from the locked row, not the middleware-time snapshot.
            $lockedWorker = Worker::query()->whereKey($worker->id)->lockForUpdate()->first();

            if ($lockedWorker === null || $lockedWorker->status === WorkerStatus::Draining) {
                return null;
            }

            $worker = $lockedWorker;

            $activeLeases = WorkerJob::query()
                ->withoutGlobalScope(BelongsToOrganizationScope::class)
                ->where('worker_id', $worker->id)
                ->whereIn('status', [WorkerJobStatus::Leased->value, WorkerJobStatus::Running->value])
                ->count();

            $slots = min($data->capacity, $worker->max_concurrency) - $activeLeases;

            if ($slots <= 0) {
                return null;
            }

            $now = CarbonImmutable::now();

            $job = WorkerJob::query()
                ->withoutGlobalScope(BelongsToOrganizationScope::class)
                ->where('status', WorkerJobStatus::Queued->value)
                ->where('available_at', '<=', $now)
                ->whereColumn('attempts', '<', 'max_attempts')
                ->whereIn('job_type', array_map(static fn (WorkerJobType $type): string => $type->value, $eligible))
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit(1)
                ->lock('for update skip locked')
                ->first();

            if ($job === null) {
                return null;
            }

            $token = (string) Str::uuid();
            $expiresAt = $now->addSeconds((int) config('deployflow.workers.lease_seconds', 90));

            $job->status = WorkerJobStatus::Leased;
            $job->worker_id = $worker->id;
            $job->lease_token = $token;
            $job->lease_expires_at = $expiresAt;
            $job->attempts += 1;
            $job->save();

            $payload = array_merge($job->payload, [
                'job_id' => $job->id,
                'job_type' => $job->job_type->value,
                'contract_version' => 1,
                'lease_token' => $token,
                'lease_expires_at' => $expiresAt->toIso8601String(),
                'deployment_id' => $job->deployment_id,
                'organization_id' => $job->organization_id,
                'attempt' => $job->attempts,
                'max_attempts' => $job->max_attempts,
            ]);

            if ($job->job_type === WorkerJobType::Rollback) {
                // Authoritative envelope field from the deployment row, not
                // whatever the stored payload happens to carry.
                $rollbackOf = DB::table('deployments')
                    ->where('id', $job->deployment_id)
                    ->value('rollback_of_deployment_id');

                if (is_string($rollbackOf) && $rollbackOf !== '') {
                    $payload['rollback_of_deployment_id'] = $rollbackOf;
                }
            }

            return $payload;
        });
    }
}
