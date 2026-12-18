<?php

declare(strict_types=1);

namespace App\Domain\Workers\Actions;

use App\Application\DTOs\Workers\HeartbeatWorkerData;
use App\Domain\Workers\Enums\WorkerStatus;
use App\Domain\Workers\Models\Worker;
use Carbon\CarbonImmutable;

/**
 * Apply a worker liveness heartbeat (WORKER-CONTRACTS §2): stamps
 * last_heartbeat_at, refreshes any provided registration fields, and
 * returns an offline worker to online. Draining workers stay draining.
 */
final class HeartbeatWorker
{
    public function execute(Worker $worker, HeartbeatWorkerData $data): Worker
    {
        if ($data->version !== null) {
            $worker->version = $data->version;
        }

        if ($data->capabilities !== null) {
            $worker->capabilities = $data->capabilities;
        }

        if ($data->labels !== null) {
            $worker->labels = $data->labels;
        }

        if ($data->maxConcurrency !== null) {
            $worker->max_concurrency = $data->maxConcurrency;
        }

        $worker->last_heartbeat_at = CarbonImmutable::now();

        if ($worker->status === WorkerStatus::Offline) {
            $worker->status = WorkerStatus::Online;
        }

        $worker->save();

        return $worker;
    }
}
