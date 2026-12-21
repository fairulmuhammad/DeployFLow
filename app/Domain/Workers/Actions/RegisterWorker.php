<?php

declare(strict_types=1);

namespace App\Domain\Workers\Actions;

use App\Application\DTOs\Workers\RegisterWorkerData;
use App\Application\DTOs\Workers\RegisterWorkerResult;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Workers\Enums\WorkerStatus;
use App\Domain\Workers\Exceptions\WorkerNameTaken;
use App\Domain\Workers\Models\Worker;
use App\Infrastructure\Audit\AuditRecorder;
use App\Infrastructure\Execution\WorkerSecretGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Register a worker (WORKER-CONTRACTS §2): creates the worker row and its
 * first credential in one transaction and returns the plaintext secret
 * exactly once. A name with an active credential cannot re-register; a name
 * whose credentials are all revoked/expired rotates to a fresh secret.
 * `type` is immutable across rotations.
 */
final class RegisterWorker
{
    public function __construct(
        private readonly WorkerSecretGenerator $secrets,
        private readonly AuditRecorder $audits,
    ) {}

    public function execute(RegisterWorkerData $data): RegisterWorkerResult
    {
        // Bounded retry only for prefix collisions (astronomically rare);
        // name collisions fail immediately as WORKER_NAME_TAKEN.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return $this->registerOnce($data);
            } catch (QueryException $exception) {
                $message = $exception->getMessage();

                if ((string) $exception->getCode() !== '23505') {
                    throw $exception;
                }

                if (str_contains($message, 'workers_name_unique')) {
                    throw new WorkerNameTaken;
                }

                if (! str_contains($message, 'worker_credentials_prefix_unique')) {
                    throw $exception;
                }
            }
        }

        throw new WorkerNameTaken;
    }

    private function registerOnce(RegisterWorkerData $data): RegisterWorkerResult
    {
        return DB::transaction(function () use ($data): RegisterWorkerResult {
            $worker = Worker::query()
                ->where('name', $data->name)
                ->lockForUpdate()
                ->first();

            $rotated = $worker !== null;

            if ($worker !== null) {
                if ($worker->currentCredential() !== null) {
                    throw new WorkerNameTaken;
                }

                if ($worker->type !== $data->type) {
                    throw new WorkerNameTaken('Worker name is registered with a different type.');
                }

                $worker->credentials()
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => CarbonImmutable::now()]);
            } else {
                $worker = new Worker;
                $worker->name = $data->name;
                $worker->type = $data->type;
            }

            $now = CarbonImmutable::now();

            // Rotation must not silently cancel an operator drain.
            if ($worker->status !== WorkerStatus::Draining) {
                $worker->status = WorkerStatus::Online;
            }
            $worker->version = $data->version;
            $worker->capabilities = $data->capabilities;
            $worker->labels = $data->labels;
            $worker->max_concurrency = $data->maxConcurrency;
            $worker->last_heartbeat_at = $now;
            $worker->save();

            $secret = $this->secrets->generate();
            $expiresAt = $now->addDays((int) config('deployflow.workers.secret_ttl_days', 180));

            $worker->credentials()->create([
                'prefix' => $this->secrets->prefixFor($secret),
                'secret_encrypted' => $secret,
                'expires_at' => $expiresAt,
            ]);

            // DF-033: platform-level registration audit (no organization,
            // no secret material — ids, name, type, rotation flag only).
            $this->audits->record(
                organization: null,
                actor: null,
                action: AuditAction::WorkerRegistered,
                resourceType: 'worker',
                resourceId: (string) $worker->getKey(),
                metadata: [
                    'worker_name' => $worker->name,
                    'worker_type' => $worker->type->value,
                    'rotated' => $rotated,
                ],
            );

            return new RegisterWorkerResult($worker, $secret, $expiresAt);
        });
    }
}
