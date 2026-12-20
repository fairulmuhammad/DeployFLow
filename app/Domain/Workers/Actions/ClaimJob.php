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

            // Claim loop (DF-021 review M1c): a candidate whose
            // deployment is terminal or has cancellation requested is
            // marked cancelled instead of leased, and claiming continues
            // with the next candidate.
            $job = null;

            while (true) {
                $candidate = WorkerJob::query()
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

                if ($candidate === null) {
                    return null;
                }

                $deployment = DB::table('deployments')
                    ->where('id', $candidate->deployment_id)
                    ->lockForUpdate()
                    ->first(['status', 'cancellation_requested_at']);

                $terminalStatuses = ['succeeded', 'failed', 'cancelled'];

                if ($deployment === null
                    || in_array($deployment->status, $terminalStatuses, true)
                    || $deployment->cancellation_requested_at !== null) {
                    if ($candidate->status === WorkerJobStatus::Queued || $candidate->status === WorkerJobStatus::Leased) {
                        $candidate->status = WorkerJobStatus::Cancelled;
                        $candidate->lease_token = null;
                        $candidate->lease_expires_at = null;
                        $candidate->save();
                    }

                    continue;
                }

                $job = $candidate;

                break;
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

            // outbox_id is control-plane dedupe bookkeeping stored in
            // the job payload (DF-021); the contract schemas are
            // additionalProperties:false, so it never leaves the server.
            unset($payload['outbox_id']);

            // The 'array' cast on WorkerJob.payload decodes a stored
            // empty JSON object (build_args:{}) to PHP [], which would
            // re-encode as a JSON array and fail the contract. Restore
            // the object form for build jobs (the only empty-object
            // field in the v1 payloads).
            if ($job->job_type === WorkerJobType::Build
                && is_array($payload['build'] ?? null)
                && ($payload['build']['build_args'] ?? null) === []) {
                $payload['build']['build_args'] = (object) [];
            }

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
