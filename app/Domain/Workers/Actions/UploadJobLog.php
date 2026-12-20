<?php

declare(strict_types=1);

namespace App\Domain\Workers\Actions;

use App\Application\DTOs\Workers\UploadJobLogData;
use App\Domain\Deployments\Models\DeploymentLog;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Exceptions\LogSequenceConflict;
use App\Domain\Workers\Exceptions\StateConflict;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Support\LeaseGuard;
use App\Infrastructure\Secrets\Redactor;
use App\Infrastructure\Storage\LogStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * POST /internal/jobs/{job}/logs (WORKER-CONTRACTS §9, DF-020 slice).
 *
 * Build jobs only in this slice: a non-build job, a non-running job, or
 * a step that has not been initialized for the job's current attempt is
 * 409 STATE_CONFLICT. Lease failures are the uniform 409 LEASE_LOST
 * (I-12). Content is redacted (pattern-based only — build jobs carry no
 * exact environment values to substitute) before storage and is never
 * logged.
 *
 * storage_key = org/{organization_id}/deployments/{deployment_id}/{step}/{sequence}.log
 *
 * Idempotency: an existing (deployment_id, sequence) row whose stored
 * object is byte-identical to the redacted incoming content is a 204
 * no-op; different content is 409 LOG_SEQUENCE_CONFLICT and the stored
 * object is untouched. A unique-violation race on insert re-reads the
 * winner and applies the same compare.
 *
 * Sequence gaps and out-of-order delivery are allowed: the worker
 * guarantees monotonic sequences, the server does not enforce ordering
 * against the stored maximum.
 *
 * Orphan lifecycle (review F2): the object is put before its index row
 * commits, so any failure after the put best-effort deletes the object
 * again when no committed row owns that key. Cleanup failures are
 * swallowed and never mask the original exception. A periodic orphan
 * sweep for objects whose cleanup itself failed is out of scope.
 */
final class UploadJobLog
{
    public function __construct(
        private readonly LeaseGuard $leaseGuard,
        private readonly LogStore $logStore,
        private readonly Redactor $redactor,
    ) {}

    public function execute(Worker $worker, string $jobId, UploadJobLogData $data): void
    {
        $redacted = $this->redactor->redact($data->content);
        $orphanKey = null;

        try {
            DB::transaction(function () use ($worker, $jobId, $data, $redacted, &$orphanKey): void {
                $job = $this->leaseGuard->lockLiveLease($worker, $jobId, $data->leaseToken);

                if ($job->status !== WorkerJobStatus::Running) {
                    throw new StateConflict('The job has not been started.');
                }

                if ($job->job_type !== WorkerJobType::Build) {
                    throw new StateConflict('Log upload is not supported for this job type.');
                }

                $deployment = $this->leaseGuard->lockDeployment($job);

                $step = DeploymentStep::query()
                    ->where('deployment_id', $deployment->id)
                    ->where('attempt', $job->attempts)
                    ->where('name', $data->step->value)
                    ->first();

                if (! $step instanceof DeploymentStep) {
                    throw new StateConflict('The step has not been initialized for this attempt.');
                }

                $existing = DeploymentLog::query()
                    ->where('deployment_id', $deployment->id)
                    ->where('sequence', $data->sequence)
                    ->first();

                if ($existing !== null) {
                    $this->assertIdentical($existing, $redacted);

                    return;
                }

                $storageKey = 'org/'.$deployment->organization_id
                    .'/deployments/'.$deployment->id
                    .'/'.$data->step->value
                    .'/'.$data->sequence.'.log';

                $orphanKey = $storageKey;
                $this->logStore->put($storageKey, $redacted);

                DeploymentLog::query()->create([
                    'deployment_id' => $deployment->id,
                    'step_id' => $step->id,
                    'sequence' => $data->sequence,
                    'storage_key' => $storageKey,
                    'size_bytes' => strlen($redacted),
                    'created_at' => CarbonImmutable::now(),
                ]);
            });
        } catch (QueryException $exception) {
            // Unique-violation race: a concurrent upload for the same
            // (deployment, sequence) won between our check and insert.
            // The transaction is rolled back; re-read the winner outside
            // any transaction and apply the same compare logic. If there
            // is no winner row this was some other query failure — clean
            // up the orphan object and rethrow.
            $existing = DeploymentLog::query()
                ->where('deployment_id', $this->deploymentIdForJob($jobId))
                ->where('sequence', $data->sequence)
                ->first();

            if ($existing === null) {
                $this->cleanupOrphanKey($orphanKey);

                throw $exception;
            }

            try {
                $this->assertIdentical($existing, $redacted);
            } catch (LogSequenceConflict $conflict) {
                // Remove our losing object when it lives under a
                // different key than the winner's (different step).
                // Same-key races are serialized by the job row lock in
                // practice; the winner's object is never touched here.
                $this->cleanupOrphanKey($orphanKey);

                throw $conflict;
            }

            // Identical-content race: our put may have written under a
            // different step key than the winner's row; drop that orphan.
            $this->cleanupOrphanKey($orphanKey);
        } catch (Throwable $exception) {
            // Any other failure after the put (or before it — then there
            // is no orphan): delete the object when no committed row owns
            // that key, then let the original exception propagate.
            $this->cleanupOrphanKey($orphanKey);

            throw $exception;
        }
    }

    /**
     * Best-effort deletion of an object written by a transaction that did
     * not commit. Never deletes a key owned by a committed deployment_logs
     * row, and never throws: cleanup failure must not mask the original
     * error (a later periodic sweep is out of scope, review F2).
     */
    private function cleanupOrphanKey(?string $orphanKey): void
    {
        if ($orphanKey === null) {
            return;
        }

        try {
            $owned = DeploymentLog::query()
                ->where('storage_key', $orphanKey)
                ->exists();

            if (! $owned) {
                $this->logStore->delete($orphanKey);
            }
        } catch (Throwable) {
            // Best-effort only; the original exception wins.
        }
    }

    /**
     * Identical stored bytes make a replay a no-op; anything else —
     * including a missing object, which can never be byte-identical —
     * is a sequence conflict. The original object is never touched.
     */
    private function assertIdentical(DeploymentLog $existing, string $redacted): void
    {
        $stored = $this->logStore->get($existing->storage_key);

        if ($stored !== $redacted) {
            throw new LogSequenceConflict;
        }
    }

    private function deploymentIdForJob(string $jobId): string
    {
        $deploymentId = DB::table('worker_jobs')->where('id', $jobId)->value('deployment_id');

        return is_string($deploymentId) ? $deploymentId : '';
    }
}
